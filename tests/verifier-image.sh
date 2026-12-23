#!/usr/bin/env bash
# Usage : bash tests/verifier-image.sh <image>      (par exemple : docker build -t nv5-prod . && bash tests/verifier-image.sh nv5-prod)
#
# La preuve de l'image de production : l'image telle qu'elle est construite, lancée par compose.prod.yaml (lecture seule, sans capacité,
# sans nouvelle élévation de privilèges), devant une vraie base PostgreSQL, en mode worker.
#
# Le script a son projet Compose, au nom unique à chaque lancement (« junior-plus-plus-nv5-verif-<numéro> » : deux lancements en même temps ne se
# détruisent pas ; jamais « junior-plus-plus-nv5 » du développement ni « junior-plus-plus-nv5-prod » du fichier), ses volumes et un port libre
# de 127.0.0.1 : rien d'autre n'est touché. APP_SECRET et le mot
# de passe de la base sont tirés au hasard à chaque lancement, jamais écrits dans un fichier.
#
# Dans l'ordre :
#   1. l'utilisateur n'est pas root (UID 10001) ; ni composer, ni tests/, ni vendor/phpunit, ni src/DataFixtures, ni .env non vide ;
#      rien de /app n'est modifiable par le groupe ou par tous ; l'exporteur de traces « protected » est connu du SDK ;
#   2. sans APP_SECRET, puis avec la valeur du dépôt : refus, message clair, valeur non répétée ;
#   3. démarre avec les seules variables documentées ; migration faite une fois, relancée sans effet ; seul le port 8080 est publié ;
#   4. un compte créé par la commande, la connexion, un lien créé, la redirection (302, sans cookie, clic compté, HEAD sans clic) ;
#   5. le conteneur « app » supprimé puis recréé : la session et les compteurs de la limite de connexion sont gardés ;
#   6. un essai en root, sans lecture seule, rejoue le parcours (connexion, liste, statistiques, redirection) : ce que l'application écrit dans
#      /app (docker diff) est exactement la liste connue (var/cache/prod/pools/system) ; écriture dans /app impossible dans le vrai conteneur ;
#      capacités vides, NoNewPrivs à 1, UID 10001 dans /proc/1/status ; aucune dépréciation (comptées avant la suppression de « app » à l'étape 5,
#      puis ici) ;
#   7. le cache compilé ne contient aucune valeur factice de la construction (« construction-nv5 ») ;
#   8. un mot de passe de base avec « @ », « ; » et « % » : refus expliqué si DATABASE_URL n'est pas encodée, sans le citer ; démarrage si elle l'est ;
#   9. base arrêtée, puis vraiment redémarrée (docker compose restart database), toujours en mode worker : « vivant » reste 200,
#      « prêt » passe à 503, puis 60 redirections à 8 de front sont toutes en 302, sans redémarrer « app » ; deux autres redémarrages : la
#      limite de connexion et celle des créations de liens refusent toujours, sur des workers dont la connexion est morte.
#  10. derrière un proxy (DEFAULT_URI en https) : refus de démarrer sans SYMFONY_TRUSTED_PROXIES (étape 2) ; avec un proxy de confiance, le
#      cookie de session est Secure et la limite de connexion distingue deux visiteurs (X-Forwarded-For) ; la même requête venue d'une
#      adresse qui n'est pas de confiance ne choisit pas son adresse IP : les deux visiteurs partagent une seule limite.
#  11. les journaux : du JSON, une 404 en « warning » ; ni adresse IP, ni navigateur, ni Referer, ni cookie, ni email, ni mot de passe, ni
#      destination, ni chaîne de requête du visiteur ; aucun avertissement du cache, sauf quand son
#      stockage échoue ; traces coupées par défaut : pas de X-Trace-Id ni de trace_id ;
#  12. traces actives : avec une collecte qui reçoit, la trace de chaque réponse lui parvient et rien du Referer n'y est ; avec une collecte au
#      nom inconnu et un DNS qui ne répond pas, 200 redirections sans une erreur, en moins d'une seconde chacune.
#
# Chaque contrôle est affiché. Le premier écart arrête le script (code 1) avec la valeur attendue et la valeur reçue. À la fin, même après
# un échec ou Ctrl+C, il supprime ses conteneurs, ses volumes et ses réseaux, puis vérifie qu'il n'en reste rien.
#
# Variables : VERIF_PROJET (junior-plus-plus-nv5-verif, éventuellement suivi de -[a-z0-9]+ ; par défaut un nom unique), VERIF_ETAPES (les
# étapes à jouer, au moins une, par exemple « 1 2 » ; toutes par défaut ; les étapes 4 à 12 demandent la 3, les 6, 9, 11 et 12 aussi la 4),
# VERIF_GARDER=1 (ne supprime rien, pour enquêter).
# Compatible bash 3.2 (macOS) et bash 5. Demande docker compose 2.24 ou plus, curl, awk, od, openssl.
set -u
# Copie de la sortie d'erreur d'origine : le nettoyage y écrit même si un signal tombe pendant une commande redirigée.
exec 3>&2
export LC_ALL=C

cd "$(dirname "$0")/.." || exit 1

image="${1:-}"
projet="${VERIF_PROJET:-junior-plus-plus-nv5-verif-$$$RANDOM}"
projet_mdp="$projet-mdp"
etapes="${VERIF_ETAPES:-1 2 3 4 5 6 7 8 9 10 11 12}"

if [ -z "$image" ]; then
  echo "Usage : bash tests/verifier-image.sh <image>" >&2
  exit 2
fi
# Le script efface des volumes : il n'accepte que son propre nom, avec au plus un suffixe.
if ! [[ "$projet" =~ ^junior-plus-plus-nv5-verif(-[a-z0-9]+)?$ ]]; then
  echo "ÉCHEC : le projet « $projet » n'est pas à ce script : seul junior-plus-plus-nv5-verif, éventuellement suivi de -[a-z0-9]+, est accepté." >&2
  exit 1
fi
nombre_etapes=0
for etape in $etapes; do
  case "$etape" in
    [1-9] | 1[0-2]) nombre_etapes=$((nombre_etapes + 1)) ;;
    *) echo "ÉCHEC : VERIF_ETAPES ne contient que des numéros de 1 à 12, reçu « $etapes »." >&2; exit 1 ;;
  esac
done
if [ "$nombre_etapes" -eq 0 ]; then
  echo "ÉCHEC : VERIF_ETAPES ne contient aucune étape (reçu « $etapes ») : rien ne serait vérifié." >&2
  exit 1
fi

dossier="$(mktemp -d)" || { echo "ÉCHEC : mktemp a échoué." >&2; exit 1; }
demarre=non
debut_script=$SECONDS
durees=""

echec() {
  echo "ÉCHEC : $1" >&2
  shift
  for ligne in "$@"; do
    echo "  $ligne" >&2
  done
  exit 1
}

verifier() {
  [ "$3" = "$2" ] || echec "$1" "attendu : $2" "reçu    : $3"
  echo "OK : $1 -> $2"
}

# Le texte contient-il la phrase ? verifier_contient <description> <phrase> <texte>
verifier_contient() {
  case "$3" in
    *"$2"*) echo "OK : $1 -> contient « $2 »" ;;
    *) echec "$1" "attendu : « $2 »" "reçu    : $3" ;;
  esac
}

# Le texte ne contient pas la phrase ? verifier_sans <description> <phrase> <texte>
verifier_sans() {
  case "$3" in
    *"$2"*) echec "$1" "ne devait pas contenir cette valeur (non affichée)." ;;
    *) echo "OK : $1 -> absent" ;;
  esac
}

# Les conteneurs lancés par « docker run » portent ce préfixe : le nettoyage les retrouve.
prefixe_run="nv5verif-$$"
# Le nom ne sert pas à retrouver les conteneurs : « --filter name= » cherche une sous-chaîne (le lancement 123 verrait ceux du lancement 1234).
# Une étiquette à la valeur exacte, propre au lancement (le projet est unique, le numéro de processus s'y ajoute), les désigne.
etiquette_run="nv5-verif-lancement=$projet-$$"

dc() {
  docker compose -p "$projet" -f compose.prod.yaml "$@" < /dev/null
}

# Le projet du mot de passe spécial (étape 8) : son mot de passe et ses adresses ne passent que par cette fonction, jamais par l'environnement
# du script, qui garde ceux du projet principal. mdp_env : des « NOM=valeur » ajoutés après le premier essai.
mdp=""
mdp_env=()
dc_mdp() {
  env "POSTGRES_PASSWORD=$mdp" ${mdp_env[@]+"${mdp_env[@]}"} docker compose -p "$projet_mdp" -f compose.prod.yaml "$@" < /dev/null
}

# Ce qui reste des deux projets et des conteneurs de « docker run » : vide si tout est supprimé.
restes() {
  for p in "$projet" "$projet_mdp"; do
    filtre="label=com.docker.compose.project=$p"
    docker ps -a --filter "$filtre" --format 'conteneur {{.Names}}' || return 1
    docker volume ls --filter "$filtre" --format 'volume {{.Name}}' || return 1
    docker network ls --filter "$filtre" --format 'réseau {{.Name}}' || return 1
  done
  docker ps -a --filter "label=$etiquette_run" --format 'conteneur {{.Names}}' || return 1
}

supprimer_projets() {
  docker ps -aq --filter "label=$etiquette_run" | while read -r conteneur; do docker rm -f "$conteneur" > /dev/null 2>&1; done
  for projet_a_supprimer in "$projet" "$projet_mdp"; do
    docker compose -p "$projet_a_supprimer" -f compose.prod.yaml unpause > /dev/null 2>&1 < /dev/null
    docker compose -p "$projet_a_supprimer" -f compose.prod.yaml down -v --remove-orphans > "$dossier/arret" 2>&1 < /dev/null \
      || { cat "$dossier/arret" >&2; return 1; }
  done
  reste="$(restes)" || { echo "docker n'a pas répondu : impossible de vérifier ce qui reste." >&2; return 1; }
  [ -z "$reste" ] || { echo "$reste" >&2; return 1; }
}

nettoyer() {
  code=$?
  exec >&3 2>&3
  trap '' INT TERM HUP
  trap - EXIT
  # Aucune garde de « borne » ne survit au script (elle tuerait, à l'échéance, un processus qui aurait repris son numéro).
  if [ -f "$dossier/gardes" ]; then
    while read -r garde; do
      pkill -P "$garde" 2> /dev/null
      kill "$garde" 2> /dev/null
    done < "$dossier/gardes"
  fi
  if [ "$demarre" = oui ]; then
    if [ "$code" -ne 0 ]; then
      echo "--- journaux du site (dernières lignes)" >&2
      dc logs --no-color --no-log-prefix --tail 25 app migrate >&2 2>&1
    fi
    if [ "${VERIF_GARDER:-}" = 1 ]; then
      echo "VERIF_GARDER=1 : les projets « $projet » et « $projet_mdp » sont gardés. Pour tout supprimer :" >&2
      echo "  docker compose -p $projet -f compose.prod.yaml down -v --remove-orphans ; docker compose -p $projet_mdp -f compose.prod.yaml down -v --remove-orphans" >&2
    else
      supprimer_projets \
        || { echo "ÉCHEC : il reste des éléments des projets « $projet » (listés ci-dessus)." >&2; [ "$code" -ne 0 ] || code=1; }
    fi
  fi
  rm -rf "$dossier"
  exit "$code"
}
trap nettoyer EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

for outil in docker curl awk od openssl pkill; do
  command -v "$outil" > /dev/null || echec "« $outil » est introuvable : installez-le."
done

aleatoire() {
  od -An -N"${1:-16}" -tx1 /dev/urandom | tr -d ' \n'
}

port_libre() {
  for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
    candidat=$((18000 + $(od -An -N2 -tu2 /dev/urandom | tr -d ' ') % 1000))
    if ! (exec 4<> "/dev/tcp/127.0.0.1/$candidat") 2> /dev/null; then
      echo "$candidat"
      return 0
    fi
  done
  return 1
}

fin_phase() {
  durees="$durees$1;$((SECONDS - $2))
"
}

etape_jouee() {
  case " $etapes " in
    *" $1 "*) return 0 ;;
    *) return 1 ;;
  esac
}

# Une commande qui ne dépasse pas N secondes : borne <secondes> <commande...>. Code 124 si elle a été interrompue.
borne() {
  limite="$1"
  shift
  "$@" &
  borne_pid=$!
  ( sleep "$limite"; pkill -P "$borne_pid" 2> /dev/null; kill "$borne_pid" 2> /dev/null; touch "$dossier/borne-$borne_pid" ) &
  borne_garde=$!
  # Les gardes sont listées dans un fichier (borne peut tourner dans un « $(...) ») : « nettoyer » tue celles qui restent.
  echo "$borne_garde" >> "$dossier/gardes"
  wait "$borne_pid"
  borne_code=$?
  pkill -P "$borne_garde" 2> /dev/null
  kill "$borne_garde" 2> /dev/null
  wait "$borne_garde" 2> /dev/null
  if [ -e "$dossier/borne-$borne_pid" ]; then
    return 124
  fi
  return "$borne_code"
}

# Après une commande bornée : apres_borne <code> <description> <secondes>. Le dépassement est nommé.
apres_borne() {
  [ "$1" -ne 124 ] || echec "$2 a dépassé $3 secondes (interrompu)."
}

sql() {
  dc exec -T database psql -U app -d app -v ON_ERROR_STOP=1 -qtA -c "$1"
}

# Attend qu'un service Compose soit « healthy » : attendre_sain <dc ou dc_mdp> <service> <secondes>
attendre_sain() {
  depart=$SECONDS
  while :; do
    identifiant="$("$1" ps -q "$2")"
    etat=""
    [ -z "$identifiant" ] || etat="$(docker inspect -f '{{.State.Health.Status}}' "$identifiant" 2> /dev/null)"
    [ "$etat" != healthy ] || return 0
    # Un conteneur arrêté ne deviendra jamais sain : inutile d'attendre la fin du délai.
    if [ -n "$identifiant" ]; then
      arret="$(docker inspect -f '{{.State.Status}}' "$identifiant" 2> /dev/null)"
      case "$arret" in
        exited | dead) echec "le service $2 ($1) s'est arrêté (code $(docker inspect -f '{{.State.ExitCode}}' "$identifiant"))" ;;
      esac
    fi
    [ $((SECONDS - depart)) -lt "$3" ] || echec "le service $2 ($1) n'est pas devenu sain en $3 secondes" "dernier état : ${etat:-aucun conteneur}"
    sleep 1
  done
}

# -- HTTP : curl avec un fichier de cookies par session. $statut, et les fichiers « entetes » et « corps » du dossier de travail.
get() {
  jar="$1"
  statut="$(curl --silent --show-error --max-time 15 --cookie "$jar" --cookie-jar "$jar" --dump-header "$dossier/entetes" \
    --output "$dossier/corps" --write-out '%{http_code}' "$site$2")" || echec "GET $2 : curl a échoué (code $?)."
}

post() {
  jar="$1"
  chemin="$2"
  shift 2
  arguments=()
  for champ in "$@"; do
    arguments+=(--data-urlencode "$champ")
  done
  statut="$(curl --silent --show-error --max-time 15 --cookie "$jar" --cookie-jar "$jar" --header "Origin: $site" \
    --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code}' "${arguments[@]}" "$site$chemin")" \
    || echec "POST $chemin : curl a échoué (code $?)."
}

# La valeur d'un champ caché de la dernière page lue.
champ() {
  sed -n 's/.*name="'"$(printf '%s' "$1" | sed 's/[][]/\\&/g')"'"[^>]*value="\([^"]*\)".*/\1/p' "$dossier/corps" | head -n 1
}

# La valeur d'un en-tête de la dernière réponse (le nom sans tenir compte de la casse) : vide s'il est absent.
entete() {
  tr -d '\r' < "$dossier/entetes" | awk -F': ' -v nom="$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]')" 'tolower($1) == nom { print substr($0, length($1) + 3); exit }'
}

emplacement() {
  entete Location
}

# connecter <jar> <email> <mot de passe> -> $statut de la réponse au formulaire ; si la connexion échoue, Symfony renvoie vers
# /connexion, dont la page (avec le message d'erreur) est lue : elle reste dans le fichier « corps ».
connecter() {
  rm -f "$1"
  get "$1" /connexion
  [ "$statut" = 200 ] || echec "page de connexion" "attendu : 200" "reçu    : $statut"
  jeton="$(champ _csrf_token)"
  [ -n "$jeton" ] || echec "le jeton de la page de connexion est introuvable."
  post "$1" /connexion "_username=$2" "_password=$3" "_csrf_token=$jeton"
  statut_connexion="$statut"
  case "$(emplacement)" in
    */connexion) get "$1" /connexion ;;
  esac
  statut="$statut_connexion"
}

# Un échec de connexion venu « derrière un proxy » : tentative_proxy <email> <adresse du visiteur dans X-Forwarded-For>.
# Le cookie de session posé par la réponse est renvoyé à la main (curl ne rend pas un cookie Secure sur une connexion http).
# Résultat : $cookie_pose (l'en-tête Set-Cookie de la réponse au formulaire), et la page de connexion qui suit dans le fichier « corps ».
tentative_proxy() {
  rm -f "$dossier/corps"
  curl --silent --max-time 15 --header 'X-Forwarded-Proto: https' --header "X-Forwarded-For: $2" --output "$dossier/corps" "$site/connexion" \
    || echec "GET /connexion derrière un proxy : curl a échoué."
  jeton="$(champ _csrf_token)"
  [ -n "$jeton" ] || echec "le jeton de la page de connexion est introuvable."
  curl --silent --max-time 15 --header 'X-Forwarded-Proto: https' --header "X-Forwarded-For: $2" --header "Origin: $site" \
    --dump-header "$dossier/entetes" --output /dev/null --data-urlencode "_username=$1" --data-urlencode "_password=mauvais" \
    --data-urlencode "_csrf_token=$jeton" "$site/connexion" || echec "POST /connexion derrière un proxy : curl a échoué."
  cookie_pose="$(entete Set-Cookie)"
  curl --silent --max-time 15 --header 'X-Forwarded-Proto: https' --header "X-Forwarded-For: $2" --header "Cookie: ${cookie_pose%%;*}" \
    --output "$dossier/corps" "$site/connexion" || echec "GET /connexion derrière un proxy : curl a échoué."
}

# Un essai de connexion avec un mauvais mot de passe, qui peut tourner à côté d'autres : ses fichiers portent son numéro. Résultat dans
# essai-<n>.resultat : « refus » (limite atteinte), « échec » (identifiants invalides) ou les codes HTTP reçus. essai_connexion <n> <email>
essai_connexion() {
  base_essai="$dossier/essai-$1"
  rm -f "$base_essai".*
  codes="$(curl --silent --max-time 15 --cookie-jar "$base_essai.jar" --output "$base_essai.page" --write-out '%{http_code}' "$site/connexion")"
  jeton_essai="$(sed -n 's/.*name="_csrf_token"[^>]*value="\([^"]*\)".*/\1/p' "$base_essai.page" | head -n 1)"
  codes="$codes $(curl --silent --max-time 15 --cookie "$base_essai.jar" --cookie-jar "$base_essai.jar" --header "Origin: $site" --output /dev/null \
    --write-out '%{http_code}' --data-urlencode "_username=$2" --data-urlencode "_password=mauvais" --data-urlencode "_csrf_token=$jeton_essai" "$site/connexion")"
  codes="$codes $(curl --silent --max-time 15 --cookie "$base_essai.jar" --output "$base_essai.page" --write-out '%{http_code}' "$site/connexion")"
  if grep -q 'Trop de tentatives de connexion échouées' "$base_essai.page"; then
    codes=refus
  elif grep -q 'Identifiants invalides' "$base_essai.page"; then
    codes=échec
  fi
  echo "$codes" > "$base_essai.resultat"
}

# Les mêmes, le numéro en dernier : pour huit_de_front.
essai_connexion_vers() {
  essai_connexion "$2" "$1"
}

essai_connexion_de() {
  essai_connexion "$2" "$1-$2@example.com"
}

# Une session du membre et le jeton de son formulaire de lien, prêts pour un seul envoi. ouvrir_session <n>
ouvrir_session() {
  base_session="$dossier/session-$1"
  rm -f "$base_session".*
  curl --silent --max-time 15 --cookie-jar "$base_session.jar" --output "$base_session.page" "$site/connexion"
  jeton_session="$(sed -n 's/.*name="_csrf_token"[^>]*value="\([^"]*\)".*/\1/p' "$base_session.page" | head -n 1)"
  curl --silent --max-time 15 --cookie "$base_session.jar" --cookie-jar "$base_session.jar" --header "Origin: $site" --output /dev/null \
    --data-urlencode "_username=$email" --data-urlencode "_password=$MEMBER_PASSWORD" --data-urlencode "_csrf_token=$jeton_session" "$site/connexion"
  curl --silent --max-time 15 --cookie "$base_session.jar" --output "$base_session.page" "$site/liens"
  sed -n 's/.*name="link\[_token\]"[^>]*value="\([^"]*\)".*/\1/p' "$base_session.page" | head -n 1 > "$base_session.jeton"
}

# Un envoi du formulaire de lien par la session <n> : le code HTTP va dans creation-<n>. essai_creation <n>
essai_creation() {
  curl --silent --max-time 15 --cookie "$dossier/session-$1.jar" --header "Origin: $site" --output /dev/null --write-out '%{http_code}\n' \
    --data-urlencode "link[target]=https://example.org/apres-la-panne-$1" --data-urlencode "link[_token]=$(cat "$dossier/session-$1.jeton")" \
    "$site/liens" > "$dossier/creation-$1"
}

# huit_de_front <nombre> <commande...> : lance « commande <n> » pour n de 1 à nombre, par lots de huit.
huit_de_front() {
  nombre="$1"
  shift
  lances=""
  for numero in $(seq 1 "$nombre"); do
    "$@" "$numero" &
    lances="$lances $!"
    if [ $((numero % 8)) -eq 0 ] || [ "$numero" -eq "$nombre" ]; then
      # shellcheck disable=SC2086
      wait $lances
      lances=""
    fi
  done
}

# Chaque worker ouvre sa connexion à la base (240 redirections), puis la base redémarre : toutes ces connexions sont mortes, et aucune requête
# n'est encore passée. couper_les_connexions <code d'un lien>
couper_les_connexions() {
  seq 1 240 | xargs -P 8 -I{} curl --silent --max-time 15 --output /dev/null "$site/$1"
  ouvertes="$(sql "SELECT count(*) FROM pg_stat_activity WHERE datname = 'app' AND usename = 'app' AND pid <> pg_backend_pid()")"
  [ "$ouvertes" -ge 8 ] || echec "les workers n'ont pas ouvert assez de connexions à la base" "connexions : $ouvertes"
  dc restart database > "$dossier/restart" 2>&1 || { cat "$dossier/restart" >&2; echec "docker compose restart database a échoué."; }
  depart=$SECONDS
  until dc exec -T database pg_isready -U app -d app > /dev/null 2>&1; do
    [ $((SECONDS - depart)) -lt 60 ] || echec "la base n'a pas repris en 60 secondes."
    sleep 0.5
  done
  verifier "base redémarrée sous des workers vivants ($ouvertes connexions ouvertes avant) : connexions rouvertes avant l'essai" 0 \
    "$(sql "SELECT count(*) FROM pg_stat_activity WHERE datname = 'app' AND usename = 'app' AND pid <> pg_backend_pid()")"
}

# Les dépréciations dans les journaux de « app » et de « migrate » : 0 attendu. Le contrôle : les journaux existent (ils ne sont pas vides),
# sans quoi un compte à zéro ne prouverait rien. compter_depreciations <description>
compter_depreciations() {
  journaux="$(dc logs --no-color app migrate 2>&1)"
  lignes="$(printf '%s\n' "$journaux" | grep -c .)"
  [ "$lignes" -ge 3 ] || echec "$1 : les journaux sont vides ou introuvables ($lignes lignes), le compte ne prouverait rien."
  verifier "dépréciations $1 ($lignes lignes de journal lues)" 0 "$(printf '%s\n' "$journaux" | grep -ci 'deprecat')"
}

# run_image <arguments de docker run> : « docker run » sans Compose ; la sortie va dans $sortie, le code dans $code_run.
run_image() {
  nom="$prefixe_run-$(aleatoire 4)"
  sortie="$(docker run --rm --name "$nom" --label "$etiquette_run" "$@" 2>&1 < /dev/null)"
  code_run=$?
}

# ============================================================================================================
echo "== Préparation (image : $image) =="
docker image inspect "$image" > /dev/null 2>&1 || echec "l'image « $image » n'existe pas : construisez-la (docker build -t $image .)."
APP_PORT="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
APP_SECRET="$(aleatoire 32)"
POSTGRES_PASSWORD="$(aleatoire 12)"
MEMBER_PASSWORD="$(aleatoire 12)"
export IMAGE="$image" APP_SECRET POSTGRES_PASSWORD APP_PORT
unset PROD_DATABASE_URL SITE_URL FRANKENPHP_CONFIG SYMFONY_TRUSTED_PROXIES
site="http://127.0.0.1:$APP_PORT"
# Les variables de Compose sont posées : le nettoyage peut décrire le projet. Dès ici, même une interruption pendant les étapes 1 et 2
# (docker run) passe par lui.
demarre=oui
valeur_du_depot="$(sed -n 's/^APP_SECRET=\([0-9a-f]\{32\}\)$/\1/p' .env.dev | head -n 1)"
[ -n "$valeur_du_depot" ] || echec "le APP_SECRET de .env.dev est introuvable : le contrôle 2 n'aurait rien à refuser."
# Compose ne doit jamais lire de valeur de production dans le .env du dépôt : on le vérifie sur ce qu'il en fait.
configuration="$(dc config 2>&1)" || echec "docker compose config a échoué sur compose.prod.yaml" "$configuration"
case "$configuration" in
  *"name: $projet"*) ;;
  *) echec "docker compose config ne décrit pas le projet attendu ($projet)." ;;
esac
case "$configuration" in
  *"127.0.0.1:5499"*) echec "compose.prod.yaml a repris une valeur du .env de développement." ;;
esac

# ---------------------------------------------------------------------------------------------------------- 1
if etape_jouee 1; then
  echo "== 1. Utilisateur et contenu de l'image =="
  debut=$SECONDS
  run_image --entrypoint id "$image" -u
  verifier "l'utilisateur de l'image (UID)" 10001 "$sortie"
  [ "$sortie" != 0 ] || echec "l'image tourne en root."
  run_image --entrypoint sh "$image" -c '
    for chemin in tests vendor/phpunit src/DataFixtures vendor/bin/phpunit .git .env.local .env.dev .env.test; do
      [ ! -e "/app/$chemin" ] || echo "présent : $chemin"
    done
    command -v composer > /dev/null && echo "présent : composer"
    [ ! -s /app/.env ] || echo "présent : .env non vide"
    # Rien de modifiable par le groupe ou par tous (les recettes de Symfony laissent config/reference.php en 0666). Le contrôle : le même
    # « find » voit bien les fichiers lisibles par le propriétaire (il n est pas vide).
    [ -n "$(find /app/config -maxdepth 1 -type f -perm -400 | head -n 1)" ] || echo "contrôle : find ne voit aucun fichier de config"
    modifiables="$(find /app ! -type l \( -perm -020 -o -perm -002 \) | head -n 3)"
    [ -z "$modifiables" ] || echo "modifiable par le groupe ou par tous : $modifiables"
    # Le contrôle a bien eu lieu : le shell a vu le site, et le fichier .env existe (vide, Symfony en veut un).
    [ -f /app/.env ] && [ -d /app/src ] && [ -d /app/vendor/symfony ] && echo "vu : site complet"
  '
  verifier "rien de ce qui n'a rien à faire en production (tests, phpunit, fixtures, composer, .env)" "vu : site complet" "$sortie"
  # Le greffon Composer tbachert/spi écrit la liste des extensions du SDK pendant la construction. Sans elle, aucune trace ne partirait, et le
  # site resterait rapide : rien d'autre ne le montrerait.
  run_image --entrypoint php "$image" -r 'require "/app/vendor/autoload.php"; echo OpenTelemetry\SDK\Registry::spanExporterFactory(getenv("OTEL_TRACES_EXPORTER"))::class;'
  verifier "l'exporteur de traces de l'image (OTEL_TRACES_EXPORTER)" 'App\Telemetry\ProtectedSpanExporterFactory' "$sortie"
  fin_phase "1 contenu de l'image" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 2
if etape_jouee 2; then
  echo "== 2. Refus de démarrer avec un secret absent ou public =="
  debut=$SECONDS
  run_image -e "DATABASE_URL=postgresql://app:motdepasse@database:5432/app" \
    -e "DEFAULT_URI=http://127.0.0.1:8080" "$image" php -v
  verifier "sans APP_SECRET : code de sortie" 1 "$code_run"
  verifier_contient "sans APP_SECRET : message" "APP_SECRET" "$sortie"
  run_image -e "APP_SECRET=$valeur_du_depot" -e "DATABASE_URL=postgresql://app:motdepasse@database:5432/app" \
    -e "DEFAULT_URI=http://127.0.0.1:8080" "$image" php -v
  verifier "avec la valeur du dépôt : code de sortie" 1 "$code_run"
  verifier_contient "avec la valeur du dépôt : message" "dépôt" "$sortie"
  verifier_sans "avec la valeur du dépôt : la valeur n'est pas répétée" "$valeur_du_depot" "$sortie"
  run_image -e "APP_SECRET=$APP_SECRET" -e "DATABASE_URL=postgresql://app:motdepasse@database:5432/app" \
    -e "DEFAULT_URI=https://court.example" "$image" php -v
  verifier "DEFAULT_URI en https sans SYMFONY_TRUSTED_PROXIES : code de sortie" 1 "$code_run"
  verifier_contient "DEFAULT_URI en https sans proxy déclaré : message" "adresse ou le sous-réseau exact du proxy" "$sortie"
  run_image -e "APP_SECRET=$APP_SECRET" -e "DATABASE_URL=postgresql://app:motdepasse@database:5432/app" -e "SYMFONY_TRUSTED_PROXIES=10.0.0.0/8" \
    -e "DEFAULT_URI=https://court.example" "$image" php -r 'echo "ok";'
  verifier "DEFAULT_URI en https avec un proxy déclaré : démarre" "ok" "$sortie"
  # Le contrôle : avec une bonne valeur, la même commande démarre (le refus venait donc bien du secret).
  run_image -e "APP_SECRET=$APP_SECRET" -e "DATABASE_URL=postgresql://app:motdepasse@database:5432/app" \
    -e "DEFAULT_URI=http://127.0.0.1:8080" "$image" php -r 'echo "php lancé par l entrée";'
  verifier "avec une bonne valeur : la commande donnée à l'entrée est lancée" "php lancé par l entrée" "$sortie"
  fin_phase "2 refus du secret" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 3
if etape_jouee 3; then
  echo "== 3. Démarrage avec les seules variables documentées, migration =="
  debut=$SECONDS
  demarre=oui
  borne 240 dc up -d > "$dossier/up" 2>&1 || { code_borne=$?; cat "$dossier/up" >&2; apres_borne "$code_borne" "docker compose up" 240; echec "docker compose up a échoué (code $code_borne)."; }
  attendre_sain dc app 120
  echo "OK : app est sain"
  verifier "la migration s'est terminée sans erreur (code de sortie de « migrate »)" 0 "$(docker inspect -f '{{.State.ExitCode}}' "$(dc ps -a -q migrate)")"
  attendus="$(ls src/Migrations/Version*.php | wc -l | tr -d ' ')"
  verifier "migrations enregistrées" "$attendus" "$(sql 'SELECT count(*) FROM doctrine_migration_versions')"
  verifier "tables sessions et cache_items créées par la migration" "2" "$(sql "SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name IN ('sessions', 'cache_items')")"
  borne 120 dc run --rm --no-deps migrate > "$dossier/migration2" 2>&1 || { code_borne=$?; cat "$dossier/migration2" >&2; apres_borne "$code_borne" "la migration relancée" 120; echec "la migration relancée a échoué (code $code_borne)."; }
  verifier_contient "migration relancée : rien à faire" "Already at the latest version" "$(cat "$dossier/migration2")"
  verifier "migrations enregistrées après la relance" "$attendus" "$(sql 'SELECT count(*) FROM doctrine_migration_versions')"
  get "$dossier/jar0" /sante/vivant
  verifier "/sante/vivant" 200 "$statut"
  get "$dossier/jar0" /sante/pret
  verifier "/sante/pret" 200 "$statut"
  verifier "/sante/pret : Cache-Control" "no-store, private" "$(entete Cache-Control)"
  verifier "aucun cookie sur les contrôles de santé" "" "$(entete Set-Cookie)"
  verifier "les ports publiés : seul 8080 (conteneur), sur 127.0.0.1" "127.0.0.1:$APP_PORT" "$(dc port app 8080)"
  if dc port app 9180 > /dev/null 2>&1; then
    echec "le port 9180 (mesures) est publié sur la machine : $(dc port app 9180)"
  fi
  echo "OK : le port 9180 n'est pas publié"
  mesures="$(dc exec -T app curl --silent --max-time 5 http://127.0.0.1:9180/metrics)"
  verifier_contient "les mesures de FrankenPHP sur le port interne 9180 (administration coupée)" "frankenphp_total_workers" "$mesures"
  verifier_contient "le site tourne en mode worker" 'frankenphp_total_workers{worker="/app/public/index.php"}' "$mesures"
  verifier "le port 9180 ne sert que /metrics" 404 "$(dc exec -T app curl --silent --output /dev/null --write-out '%{http_code}' --max-time 5 http://127.0.0.1:9180/sante/vivant)"
  verifier "/metrics n'existe pas sur le port du site" 404 "$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 5 "$site/metrics")"
  get "$dossier/jar0" /connexion
  verifier "pas d'en-tête X-Powered-By" "" "$(entete X-Powered-By)"
  fin_phase "3 démarrage et migration" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 4
if etape_jouee 4; then
  echo "== 4. Compte, connexion, lien, redirection =="
  debut=$SECONDS
  email="verif@example.com"
  sortie="$(dc run --rm --no-deps -e "MEMBER_PASSWORD=$MEMBER_PASSWORD" app php bin/console app:member:create "$email" Verif --no-interaction 2>&1)" \
    || echec "app:member:create a échoué" "$sortie"
  echo "OK : app:member:create"
  connecter "$dossier/session" "$email" "$MEMBER_PASSWORD"
  verifier "connexion : statut" 302 "$statut"
  verifier "connexion : redirection vers la liste des liens" "/liens" "$(emplacement | sed "s|^$site||")"
  get "$dossier/session" /liens
  verifier "la liste des liens, connecté" 200 "$statut"
  jeton="$(champ 'link[_token]')"
  [ -n "$jeton" ] || echec "le jeton du formulaire de lien est introuvable."
  cible="https://example.org/verification-de-l-image"
  post "$dossier/session" /liens "link[target]=$cible" "link[_token]=$jeton"
  verifier "création du lien : statut" 302 "$statut"
  code_lien="$(sql "SELECT code FROM link WHERE target = '$cible'")"
  verifier "le code du lien : 7 caractères" 7 "${#code_lien}"
  # La redirection : publique (aucun cookie envoyé), 302, jamais mise en cache, sans cookie.
  statut="$(curl --silent --max-time 15 --dump-header "$dossier/entetes" --output /dev/null --write-out '%{http_code}' "$site/$code_lien")"
  verifier "la redirection : statut" 302 "$statut"
  verifier "la redirection : Location" "$cible" "$(emplacement)"
  verifier_contient "la redirection : Cache-Control" "no-store" "$(entete Cache-Control)"
  verifier "la redirection : aucun cookie" "" "$(entete Set-Cookie)"
  verifier "un clic compté" 1 "$(sql "SELECT COALESCE(sum(clicks), 0) FROM daily_click")"
  statut="$(curl --silent --max-time 15 --head --dump-header "$dossier/entetes" --output /dev/null --write-out '%{http_code}' "$site/$code_lien")"
  verifier "HEAD : redirige comme GET" 302 "$statut"
  verifier "HEAD : aucun clic compté de plus" 1 "$(sql "SELECT COALESCE(sum(clicks), 0) FROM daily_click")"
  get "$dossier/session" "/liens/$code_lien/statistiques"
  verifier "la page des statistiques du lien" 200 "$statut"
  verifier "un code inconnu : 404" 404 "$(curl --silent --max-time 15 --output /dev/null --write-out '%{http_code}' "$site/zzzzzzz")"
  fin_phase "4 compte, lien, redirection" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 5
if etape_jouee 5; then
  echo "== 5. Conteneur « app » supprimé puis recréé : session et compteurs gardés =="
  debut=$SECONDS
  # Cinq échecs de connexion pour une adresse : la limite est atteinte, le sixième essai est refusé même avec un bon mot de passe.
  for essai in 1 2 3 4 5; do
    connecter "$dossier/anonyme" "limite@example.com" "mauvais-mot-de-passe-$essai"
  done
  verifier_sans "avant la recréation : le cinquième échec n'est pas encore un refus de limite" "Trop de tentatives" "$(cat "$dossier/corps")"
  # L'adresse que Symfony déduit de la requête : sans proxy de confiance, l'en-tête X-Forwarded-Proto est ignoré (http), puis le conteneur
  # recréé reçoit SYMFONY_TRUSTED_PROXIES : la valeur est lue au démarrage, elle n'est pas figée dans le cache compilé à la construction.
  verifier "sans proxy de confiance, X-Forwarded-Proto est ignoré" "http://127.0.0.1:$APP_PORT/connexion" \
    "$(curl --silent --max-time 15 --dump-header /dev/stdout --output /dev/null --header 'X-Forwarded-Proto: https' "$site/liens" | tr -d '\r' | sed -n 's/^[Ll]ocation: //p')"
  # Les journaux de « app » disparaissent avec le conteneur : les dépréciations du parcours des étapes 3 et 4 se comptent ICI, avant la suppression.
  compter_depreciations "avant la suppression de « app » (démarrage, migration, connexion, création, redirection, statistiques)"
  avant="$(dc ps -q app)"
  dc rm -sf app > "$dossier/rm" 2>&1 || { cat "$dossier/rm" >&2; echec "docker compose rm a échoué."; }
  verifier "le conteneur « app » est supprimé" "" "$(dc ps -aq app)"
  SYMFONY_TRUSTED_PROXIES=private_ranges borne 240 dc up -d app > "$dossier/up" 2>&1 || { code_borne=$?; cat "$dossier/up" >&2; apres_borne "$code_borne" "docker compose up app" 240; echec "docker compose up app a échoué (code $code_borne)."; }
  attendre_sain dc app 120
  verifier "avec SYMFONY_TRUSTED_PROXIES donnée au démarrage, X-Forwarded-Proto est suivi" "https://127.0.0.1:$APP_PORT/connexion" \
    "$(curl --silent --max-time 15 --dump-header /dev/stdout --output /dev/null --header 'X-Forwarded-Proto: https' "$site/liens" | tr -d '\r' | sed -n 's/^[Ll]ocation: //p')"
  apres="$(dc ps -q app)"
  [ "$avant" != "$apres" ] || echec "le conteneur « app » n'a pas été recréé (même identifiant)."
  echo "OK : le conteneur « app » est un autre conteneur (recréé)"
  get "$dossier/session" /liens
  verifier "la session d'avant la recréation est encore valable" 200 "$statut"
  connecter "$dossier/anonyme" "limite@example.com" "mauvais-mot-de-passe-6"
  verifier_contient "le compteur de la limite de connexion est gardé" "Trop de tentatives de connexion échouées" "$(cat "$dossier/corps")"
  fin_phase "5 recréation de app" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 6
if etape_jouee 6; then
  echo "== 6. Lecture seule, capacités =="
  debut=$SECONDS
  [ -n "${email:-}" ] || echec "l'étape 6 demande l'étape 4 (le compte et le lien de l'étape 4 servent au parcours)."
  # -- Ce que l'application écrit vraiment : un essai en root, SANS lecture seule, sur la même base et les mêmes variables, rejoue le parcours.
  # « docker diff » liste ce qui a changé dans le système de fichiers du conteneur. Le journal ne dit rien des écritures refusées : Symfony les
  # ignore sans bruit (un cache qui ne s'écrit pas est un cache absent). Sans lecture seule, le même parcours les montre.
  docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$(dc ps -q app)" > "$dossier/env-essai" \
    || echec "docker inspect du conteneur « app » a échoué."
  port_essai="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
  nom_essai="$prefixe_run-essai"
  docker run -d --user 0 --name "$nom_essai" --label "$etiquette_run" --network "${projet}_default" --env-file "$dossier/env-essai" \
    -p "127.0.0.1:$port_essai:8080" "$image" > "$dossier/essai" 2>&1 || { cat "$dossier/essai" >&2; echec "le conteneur d'essai (root, sans lecture seule) n'a pas démarré."; }
  site_principal="$site"
  site="http://127.0.0.1:$port_essai"
  depart=$SECONDS
  until curl --silent --fail --max-time 3 --output /dev/null "$site/sante/vivant"; do
    [ $((SECONDS - depart)) -lt 60 ] || echec "le conteneur d'essai ne répond pas en 60 secondes."
    sleep 1
  done
  connecter "$dossier/essai-session" "$email" "$MEMBER_PASSWORD"
  verifier "l'essai en root : connexion" 302 "$statut"
  get "$dossier/essai-session" /liens
  verifier "l'essai en root : la liste des liens" 200 "$statut"
  get "$dossier/essai-session" "/liens/$code_lien/statistiques"
  verifier "l'essai en root : les statistiques du lien" 200 "$statut"
  verifier "l'essai en root : la redirection" 302 "$(curl --silent --max-time 15 --output /dev/null --write-out '%{http_code}' "$site/$code_lien")"
  verifier "l'essai en root : un code inconnu" 404 "$(curl --silent --max-time 15 --output /dev/null --write-out '%{http_code}' "$site/zzzzzzz")"
  site="$site_principal"
  # Les écritures attendues : le cache des analyses DQL des pages d'un membre (des fichiers nouveaux sous var/cache/prod/pools/system), et les dossiers qui le portent.
  ecritures="$(docker diff "$nom_essai" | awk '$2 ~ /^\/app(\/|$)/ { print $1 " " $2 }' | sort)"
  attendues="A /app/var/cache/prod/pools/system/"
  inattendues="$(printf '%s\n' "$ecritures" | grep -v -F -x -e '' | awk '
    $2 == "/app" || $2 == "/app/var" || $2 == "/app/var/cache" || $2 == "/app/var/cache/prod" || $2 == "/app/var/cache/prod/pools" { next }
    $2 ~ /^\/app\/var\/cache\/prod\/pools\/system(\/|$)/ { next }
    { print }')"
  # Le contrôle : l'essai a bien écrit, et ce qu'il écrit est la liste connue (sans lui, « rien d'inattendu » ne prouverait rien).
  case "$ecritures" in
    *"$attendues"*) echo "OK : l'essai en root a écrit des fichiers sous ${attendues#A } (le contrôle voit les écritures)" ;;
    *) echec "l'essai en root n'a écrit aucun fichier dans /app/var/cache/prod/pools/system : le contrôle ne verrait rien." "docker diff (/app) :" "$ecritures" ;;
  esac
  [ -z "${VERIF_DIFF:-}" ] || { echo "docker diff :"; docker diff "$nom_essai" | sed "s/^/    /"; }
  verifier "écritures de l'application dans /app, hors la liste connue" "" "$inattendues"
  verifier "dépréciations dans le journal de l'essai (même parcours, en root)" 0 "$(docker logs "$nom_essai" 2>&1 | grep -ci 'deprecat')"
  docker rm -f "$nom_essai" > /dev/null 2>&1
  # -- Le vrai conteneur : lecture seule, sauf /tmp et le dossier où l'essai a écrit, tous deux en mémoire.
  verifier "écriture dans /app" "refusée" "$(dc exec -T app sh -c 'touch /app/ecrit 2> /dev/null && echo écrite || echo refusée')"
  verifier "écriture dans /app/public" "refusée" "$(dc exec -T app sh -c 'touch /app/public/ecrit 2> /dev/null && echo écrite || echo refusée')"
  verifier "écriture dans /app/var/cache/prod" "refusée" "$(dc exec -T app sh -c 'touch /app/var/cache/prod/ecrit 2> /dev/null && echo écrite || echo refusée')"
  verifier "écriture dans /app/var/cache/prod/pools (en mémoire, là où l'essai a écrit)" "écrite" "$(dc exec -T app sh -c 'touch /app/var/cache/prod/pools/ecrit 2> /dev/null && echo écrite || echo refusée')"
  verifier "écriture dans /tmp (en mémoire)" "écrite" "$(dc exec -T app sh -c 'touch /tmp/ecrit 2> /dev/null && echo écrite || echo refusée')"
  etat="$(dc exec -T app grep -E '^(CapInh|CapPrm|CapEff|CapBnd|CapAmb|NoNewPrivs|Uid|Gid):' /proc/1/status | tr -s '\t ' ' ')"
  for ligne in CapInh CapPrm CapEff CapBnd CapAmb; do
    verifier "/proc/1/status : $ligne" "$ligne: 0000000000000000" "$(printf '%s\n' "$etat" | grep "^$ligne:")"
  done
  verifier "/proc/1/status : NoNewPrivs" "NoNewPrivs: 1" "$(printf '%s\n' "$etat" | grep '^NoNewPrivs:')"
  verifier "/proc/1/status : Uid" "Uid: 10001 10001 10001 10001" "$(printf '%s\n' "$etat" | grep '^Uid:')"
  verifier "le processus 1 est le serveur" "frankenphp" "$(dc exec -T app cat /proc/1/comm)"
  # Les journaux du site recréé (étape 5) et de la migration : le compte d'avant la suppression est à l'étape 5.
  compter_depreciations "dans les journaux du site recréé et de la migration"
  fin_phase "6 lecture seule et capacités" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 7
if etape_jouee 7; then
  echo "== 7. Aucune valeur factice de la construction dans le cache =="
  debut=$SECONDS
  # Les valeurs de construction contiennent toutes « construction-nv5 » (Dockerfile). Le contrôle regarde aussi des fichiers qui doivent s'y trouver.
  fichiers="$(dc exec -T app sh -c 'find /app/var -type f | wc -l' | tr -d ' \r')"
  [ "$fichiers" -gt 50 ] || echec "le cache compilé est introuvable" "fichiers trouvés : $fichiers"
  echo "OK : $fichiers fichiers examinés dans var/"
  compiles="$(dc exec -T app sh -c 'grep -rl HealthController /app/var/cache | wc -l' | tr -d ' \r')"
  [ "$compiles" -ge 1 ] || echec "le cache examiné n'est pas celui du site (le contrôleur de santé n'y est pas compilé)"
  echo "OK : le cache examiné est celui du site ($compiles fichiers y citent le contrôleur de santé)"
  trouves="$(dc exec -T app sh -c 'grep -rl construction-nv5 /app 2> /dev/null; true')"
  verifier "fichiers de /app qui contiennent une valeur de construction" "" "$trouves"
  fin_phase "7 valeurs factices" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 8
if etape_jouee 8; then
  echo "== 8. Mot de passe de base avec « @ », « ; » et « % » =="
  debut=$SECONDS
  demarre=oui
  suffixe="$(aleatoire 6)"
  # Un mot de passe avec @ ; % et l'adresse de la base donnée à part.
  mdp="p@ss;w%rd-$suffixe"
  mdp_url="p%40ss%3Bw%25rd-$suffixe"
  # Sans encodage : le conteneur refuse de démarrer et dit quoi faire.
  sortie="$(borne 120 dc_mdp run --rm --no-deps migrate 2>&1)"
  code_run=$?
  apres_borne "$code_run" "migrate (DATABASE_URL non encodée)" 120
  verifier "DATABASE_URL non encodée : code de sortie de « migrate »" 1 "$code_run"
  verifier_contient "DATABASE_URL non encodée : le message dit quoi faire" "Un caractère spécial du mot de passe doit être encodé, par exemple %40 pour @." "$sortie"
  verifier_sans "DATABASE_URL non encodée : le mot de passe n'est pas répété" "$mdp" "$sortie"
  # Encodé. Son propre port (le projet principal garde le sien), et « site » le désigne le temps de l'étape.
  port_mdp="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
  site_principal="$site"
  site="http://127.0.0.1:$port_mdp"
  mdp_env=("APP_PORT=$port_mdp" "PROD_DATABASE_URL=postgresql://app:$mdp_url@database:5432/app?serverVersion=16&charset=utf8")
  borne 240 dc_mdp up -d > "$dossier/up" 2>&1 || { code_borne=$?; sed "s/$mdp//g" "$dossier/up" >&2; apres_borne "$code_borne" "docker compose up (mot de passe spécial)" 240; echec "le projet au mot de passe spécial n'a pas démarré (code $code_borne)."; }
  attendre_sain dc_mdp app 120
  echo "OK : app démarre avec un mot de passe de base contenant @ ; %"
  verifier "migration terminée avec ce mot de passe" 0 "$(docker inspect -f '{{.State.ExitCode}}' "$(dc_mdp ps -a -q migrate)")"
  get "$dossier/jar8" /sante/pret
  verifier "/sante/pret (la base répond avec ce mot de passe)" 200 "$statut"
  sortie="$(dc_mdp run --rm --no-deps -e "MEMBER_PASSWORD=$MEMBER_PASSWORD" app php bin/console app:member:create verif8@example.com Verif --no-interaction 2>&1)" \
    || echec "app:member:create a échoué avec ce mot de passe de base"
  connecter "$dossier/jar8" verif8@example.com "$MEMBER_PASSWORD"
  verifier "connexion (session écrite en base par DATABASE_URL encodée)" 302 "$statut"
  get "$dossier/jar8" /liens
  verifier "la session est relue de la base" 200 "$statut"
  verifier "la session est une ligne de la table sessions" 1 "$(dc_mdp exec -T database psql -U app -d app -qtA -c 'SELECT count(*) FROM sessions')"
  connecter "$dossier/anonyme8" nobody@example.com "mauvais"
  verifier_sans "(avant le contrôle suivant) pas de refus de limite après un seul échec" "Trop de tentatives" "$(cat "$dossier/corps")"
  verifier "le compteur de limite est écrit dans cache_items" "1" \
    "$(dc_mdp exec -T database psql -U app -d app -qtA -c 'SELECT CASE WHEN count(*) > 0 THEN 1 ELSE 0 END FROM cache_items')"
  site="$site_principal"
  fin_phase "8 mot de passe spécial" "$debut"
  # Le projet du mot de passe spécial a fait son travail : ses conteneurs sont supprimés tout de suite, ce qui libère de la mémoire.
  dc_mdp down -v --remove-orphans > /dev/null 2>&1
fi

# ---------------------------------------------------------------------------------------------------------- 9
if etape_jouee 9; then
  echo "== 9. Base arrêtée, puis redémarrée, en mode worker =="
  debut=$SECONDS
  [ -n "$(dc ps -q app)" ] || echec "l'étape 9 demande l'étape 3 (le projet n'est pas démarré)."
  attendre_sain dc app 60
  # Un lien et son code, pour des redirections : créé en base, sans passer par la page.
  cible9="https://example.org/redemarrage-de-la-base"
  code9="Zz9Zz9Z"
  sql "INSERT INTO member (password, email, display_name) SELECT 'x', 'etape9@example.com', 'x' WHERE NOT EXISTS (SELECT 1 FROM member)" > /dev/null
  sql "INSERT INTO link (code, target, active, owner_id, created_at) SELECT '$code9', '$cible9', true, id, now() FROM member ORDER BY id LIMIT 1" > /dev/null \
    || echec "l'insertion du lien de l'étape 9 a échoué."
  # Chauffer les workers : chacun ouvre sa connexion à la base. Les connexions vivantes sont celles qu'un redémarrage de la base tue.
  seq 1 240 | xargs -P 8 -I{} curl --silent --max-time 15 --output /dev/null --write-out '%{http_code}\n' "$site/$code9" > "$dossier/chauffe"
  verifier "240 redirections de chauffe à 8 de front : codes différents de 302" 0 "$(grep -vc '^302$' "$dossier/chauffe")"
  demarre_app="$(docker inspect -f '{{.State.StartedAt}} {{.RestartCount}} {{.Id}}' "$(dc ps -q app)")"

  # -- La base arrêtée : « vivant » répond, « prêt » dit 503, la page d'erreur des visiteurs marche sans base ni session.
  dc stop database > /dev/null 2>&1 || echec "docker compose stop database a échoué."
  statut="$(curl --silent --max-time 15 --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code}' "$site/sante/vivant")"
  verifier "base arrêtée : /sante/vivant" 200 "$statut"
  statut="$(curl --silent --max-time 15 --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code}' "$site/sante/pret")"
  verifier "base arrêtée : /sante/pret" 503 "$statut"
  verifier "base arrêtée : /sante/pret n'a aucun détail dans le corps" "" "$(cat "$dossier/corps")"
  statut="$(curl --silent --max-time 15 --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code}' "$site/$code9")"
  verifier "base arrêtée : une redirection donne une erreur 500 (pas d'attente sans fin)" 500 "$statut"
  verifier_contient "base arrêtée : la page d'erreur est celle des visiteurs" "<html" "$(cat "$dossier/corps")"
  verifier "base arrêtée : la page d'erreur n'ouvre aucune session" "" "$(entete Set-Cookie)"
  verifier_sans "base arrêtée : la page d'erreur ne montre ni serveur ni mot de passe" "$POSTGRES_PASSWORD" "$(cat "$dossier/corps")"

  # -- La base vraiment redémarrée (docker compose restart) : tous les workers ont une connexion morte.
  dc start database > /dev/null 2>&1 || echec "docker compose start database a échoué."
  depart=$SECONDS
  until dc exec -T database pg_isready -U app -d app > /dev/null 2>&1; do
    [ $((SECONDS - depart)) -lt 60 ] || echec "la base n'a pas repris en 60 secondes."
    sleep 1
  done
  # Une nouvelle chauffe : chaque worker rouvre sa connexion. Ce sont elles que le redémarrage de la base va tuer.
  seq 1 240 | xargs -P 8 -I{} curl --silent --max-time 15 --output /dev/null "$site/$code9"
  anciennes="$(sql "SELECT count(*) FROM pg_stat_activity WHERE datname = 'app' AND usename = 'app' AND pid <> pg_backend_pid()")"
  [ "$anciennes" -gt 1 ] || echec "les workers n'ont pas ouvert de connexions à la base" "connexions : $anciennes"
  echo "OK : $anciennes connexions de workers ouvertes juste avant le redémarrage de la base"
  dc restart database > "$dossier/restart" 2>&1 || { cat "$dossier/restart" >&2; echec "docker compose restart database a échoué."; }
  depart=$SECONDS
  until dc exec -T database pg_isready -U app -d app > /dev/null 2>&1; do
    [ $((SECONDS - depart)) -lt 60 ] || echec "la base n'a pas repris en 60 secondes."
    sleep 0.5
  done
  echo "OK : la base a redémarré (docker compose restart database)"
  seq 1 60 | xargs -P 8 -I{} curl --silent --max-time 15 --output /dev/null --write-out '%{http_code}\n' "$site/$code9" > "$dossier/apres"
  verifier "60 redirections à 8 de front juste après le redémarrage : nombre de réponses" 60 "$(wc -l < "$dossier/apres" | tr -d ' ')"
  verifier "60 redirections à 8 de front juste après le redémarrage : réponses 302" 60 "$(grep -c '^302$' "$dossier/apres")"
  verifier "le conteneur « app » n'a pas été redémarré" "$demarre_app" "$(docker inspect -f '{{.State.StartedAt}} {{.RestartCount}} {{.Id}}' "$(dc ps -q app)")"
  nouvelles="$(sql "SELECT count(*) FROM pg_stat_activity WHERE datname = 'app' AND usename = 'app' AND pid <> pg_backend_pid()")"
  [ "$nouvelles" -ge 1 ] || echec "aucune connexion de worker après le redémarrage : les redirections n'ont pas utilisé la base."
  echo "OK : $nouvelles connexions de workers rouvertes après le redémarrage (les $anciennes d'avant étaient mortes)"
  verifier "tous les clics sont comptés (240 + 240 + 60, sauf la panne)" 540 "$(sql "SELECT COALESCE(sum(clicks), 0) FROM daily_click d JOIN link l ON l.id = d.link_id WHERE l.code = '$code9'")"
  get "$dossier/jar9" /sante/pret
  verifier "après le redémarrage : /sante/pret" 200 "$statut"

  # -- Les limites après un redémarrage de la base, sur des workers vivants : elles refusent toujours. Un cache qui garderait sa connexion morte
  # lirait « aucun essai » sans rien dire. Limite de connexion d'abord : cinq échecs par email. Les compteurs partent de zéro.
  [ -n "${email:-}" ] || echec "l'étape 9 demande l'étape 4 (le membre de l'étape 4 crée des liens)."
  sql "DELETE FROM cache_items" > /dev/null
  huit_de_front 8 essai_connexion_de autre9 # Un essai par worker, pour d'autres emails : le cache de chacun a servi avant la panne.
  sql "DELETE FROM cache_items" > /dev/null
  for essai in 1 2 3 4 5; do
    essai_connexion "$essai" panne9@example.com
    verifier "avant la panne : échec $essai" "échec" "$(cat "$dossier/essai-$essai.resultat")"
  done
  essai_connexion 6 panne9@example.com
  verifier "avant la panne : sixième essai" "refus" "$(cat "$dossier/essai-6.resultat")"
  couper_les_connexions "$code9"
  # Seize essais et pas plus : avec les six d'avant, on reste sous la limite par adresse IP (25), qui refuserait aussi et cacherait un défaut.
  huit_de_front 16 essai_connexion_vers panne9@example.com
  verifier "après la panne : essais refusés sur 16, à 8 de front" "16 refus" "$(cat "$dossier"/essai-*.resultat | sort | uniq -c | sed 's/^ *//')"

  # Le contrôle : des workers avaient bien une connexion morte au moment de lire un compteur, et le journal le dit.
  pannes_cache="$(dc logs --no-color --no-log-prefix app 2>&1 | grep '"channel":"cache"' | grep -c 'terminating connection')"
  [ "$pannes_cache" -ge 1 ] || echec "aucun compteur n'a été lu sur une connexion morte : l'essai ne prouverait rien, ou le journal cache la panne."
  echo "OK : $pannes_cache lectures de compteurs sur une connexion morte, au journal (canal cache)"

  # La limite de création : vingt liens par heure et par membre.
  sql "DELETE FROM cache_items" > /dev/null
  connecter "$dossier/jar9l" "$email" "$MEMBER_PASSWORD"
  verifier "création de liens : connexion du membre" 302 "$statut"
  get "$dossier/jar9l" /liens
  jeton9="$(champ 'link[_token]')"
  for essai in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
    post "$dossier/jar9l" /liens "link[target]=https://example.org/limite-$essai" "link[_token]=$jeton9"
    [ "$statut" = 302 ] || echec "création du lien $essai sur 20" "attendu : 302" "reçu    : $statut"
  done
  post "$dossier/jar9l" /liens "link[target]=https://example.org/limite-21" "link[_token]=$jeton9"
  verifier "avant la panne : la vingt et unième création est refusée" 429 "$statut"
  # Seize sessions, une par envoi : la première requête d'un worker à la connexion morte donne une erreur 500 et déconnecte le membre (il est relu
  # de la base), donc une seule session ne montrerait plus rien ensuite.
  huit_de_front 16 ouvrir_session
  verifier "seize sessions du membre, avec leur jeton de formulaire" 16 "$(cat "$dossier"/session-*.jeton | grep -c .)"
  liens_avant="$(sql "SELECT count(*) FROM link")"
  couper_les_connexions "$code9"
  huit_de_front 16 essai_creation
  verifier "après la panne : liens créés par 16 envois, à 8 de front" 0 "$(($(sql "SELECT count(*) FROM link") - liens_avant))"
  verifier "après la panne : réponses autres que 429 (refus) et 500 (connexion morte)" "" "$(cat "$dossier"/creation-* | grep -v -e '^429$' -e '^500$')"
  # Le contrôle : des workers avaient bien une connexion morte, et la limite a bien été consultée.
  for code in 429 500; do
    [ "$(cat "$dossier"/creation-* | grep -c "^$code$")" -ge 1 ] || echec "aucune réponse $code après la panne : l'essai ne prouverait rien." "$(cat "$dossier"/creation-* | sort | uniq -c)"
  done
  echo "OK : après la panne, $(cat "$dossier"/creation-* | grep -c '^429$') refus (429) et $(cat "$dossier"/creation-* | grep -c '^500$') erreurs de connexion morte (500)"
  fin_phase "9 base arrêtée et redémarrée" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 10
if etape_jouee 10; then
  echo "== 10. Derrière un proxy : cookie Secure, adresse du visiteur =="
  debut=$SECONDS
  [ -n "$(dc ps -q app)" ] || echec "l'étape 10 demande l'étape 3 (le projet n'est pas démarré)."
  # a. Proxy de confiance (les sous-réseaux privés, dont celui de Docker) : X-Forwarded-For fait foi.
  SITE_URL=https://court.example SYMFONY_TRUSTED_PROXIES=private_ranges borne 240 dc up -d --force-recreate app > "$dossier/up" 2>&1 \
    || { code_borne=$?; cat "$dossier/up" >&2; apres_borne "$code_borne" "docker compose up app" 240; echec "docker compose up app a échoué (code $code_borne)."; }
  attendre_sain dc app 120
  for essai in 1 2 3 4 5; do
    tentative_proxy "proxy-a@example.com" 203.0.113.7
  done
  verifier_contient "proxy de confiance : le cookie de session est Secure" "; secure" "$(printf '%s' "$cookie_pose" | tr '[:upper:]' '[:lower:]')"
  verifier_sans "proxy de confiance : cinq échecs du visiteur A, pas encore de refus" "Trop de tentatives" "$(cat "$dossier/corps")"
  tentative_proxy "proxy-a@example.com" 203.0.113.7
  verifier_contient "proxy de confiance : le visiteur A est refusé au sixième essai" "Trop de tentatives de connexion échouées" "$(cat "$dossier/corps")"
  tentative_proxy "proxy-a@example.com" 203.0.113.8
  verifier_sans "proxy de confiance : le visiteur B (autre adresse, même email) n'est pas refusé" "Trop de tentatives" "$(cat "$dossier/corps")"
  # b. Une adresse qui n'est pas de confiance (le proxy déclaré n'est pas celui qui parle) : X-Forwarded-For est ignoré.
  SITE_URL=https://court.example SYMFONY_TRUSTED_PROXIES=203.0.113.1 borne 240 dc up -d --force-recreate app > "$dossier/up" 2>&1 \
    || { code_borne=$?; cat "$dossier/up" >&2; apres_borne "$code_borne" "docker compose up app" 240; echec "docker compose up app a échoué (code $code_borne)."; }
  attendre_sain dc app 120
  for essai in 1 2 3 4 5; do
    tentative_proxy "proxy-b@example.com" 203.0.113.7
  done
  verifier_sans "sans confiance : le cookie de session n'est pas Secure (X-Forwarded-Proto ignoré)" "; secure" "$(printf '%s' "$cookie_pose" | tr '[:upper:]' '[:lower:]')"
  tentative_proxy "proxy-b@example.com" 198.51.100.9
  verifier_contient "sans confiance : un autre X-Forwarded-For ne contourne pas la limite (même adresse vue)" "Trop de tentatives de connexion échouées" "$(cat "$dossier/corps")"
  fin_phase "10 derrière un proxy" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 11
if etape_jouee 11; then
  echo "== 11. Journaux : du JSON, rien du visiteur =="
  debut=$SECONDS
  [ -n "${email:-}" ] || echec "l'étape 11 demande l'étape 4 (le compte et le lien de l'étape 4 servent au parcours)."
  borne 240 dc up -d --force-recreate app > "$dossier/up" 2>&1 || { code_borne=$?; cat "$dossier/up" >&2; apres_borne "$code_borne" "docker compose up app" 240; echec "docker compose up app a échoué (code $code_borne)."; }
  attendre_sain dc app 120
  connecter "$dossier/jar11" "$email" "$MEMBER_PASSWORD"
  verifier "connexion" 302 "$statut"
  get "$dossier/jar11" /liens
  verifier "la liste des liens" 200 "$statut"
  # Un visiteur dont chaque donnée est reconnaissable. L'adresse inconnue : Symfony écrit le Referer dans le message de la 404.
  for chemin in "/$code_lien" /adresse/inconnue-du-site; do
    curl --silent --max-time 15 --user-agent MARQUE-NAVIGATEUR --referer https://marque-referer.example/ --header 'X-Forwarded-For: 203.0.113.77' \
      --cookie MARQUE-COOKIE=1 --dump-header "$dossier/entetes" --output /dev/null "$site$chemin?q=MARQUE-REQUETE" || echec "GET $chemin : curl a échoué."
    verifier "$chemin : pas d'en-tête X-Trace-Id, les traces sont coupées par défaut" "" "$(entete X-Trace-Id)"
  done
  # Le même Referer dans un POST sans Origin : Caddy ne le laisse passer que pour les adresses des formulaires qui en ont besoin, à la lettre près.
  for chemin in /adresse/envoi-inconnu /CONNEXION //connexion /connexion/ /liens/; do
    curl --silent --max-time 15 --path-as-is --referer https://marque-referer.example/ --data x=1 --output /dev/null "$site$chemin" || echec "POST $chemin : curl a échoué."
  done
  for referer in "$site/connexion" https://marque-referer.example/; do
    curl --silent --max-time 15 --cookie-jar "$dossier/jar-referer" --output "$dossier/corps" "$site/connexion"
    curl --silent --max-time 15 --cookie "$dossier/jar-referer" --cookie-jar "$dossier/jar-referer" --referer "$referer" --output /dev/null \
      --data-urlencode "_username=referer11@example.com" --data-urlencode "_password=mauvais" --data-urlencode "_csrf_token=$(champ _csrf_token)" "$site/connexion"
    curl --silent --max-time 15 --cookie "$dossier/jar-referer" --output "$dossier/corps" "$site/connexion"
    if [ "$referer" = "$site/connexion" ]; then
      verifier_contient "connexion sans Origin, Referer du site : le formulaire est lu" "Identifiants invalides" "$(cat "$dossier/corps")"
    else
      verifier_contient "connexion sans Origin, Referer d'un autre site : le jeton est refusé" "Jeton CSRF invalide" "$(cat "$dossier/corps")"
    fi
  done
  # La création d'un lien, dans les mêmes conditions, par le membre connecté. L'étape 9 a épuisé ses vingt créations : les compteurs repartent de zéro.
  sql "DELETE FROM cache_items" > /dev/null
  get "$dossier/jar11" /liens
  jeton="$(champ 'link[_token]')"
  creer_sans_origin() {
    curl --silent --max-time 15 --cookie "$dossier/jar11" --referer "$1" --output /dev/null --write-out '%{http_code}' \
      --data-urlencode "link[target]=https://example.org/$2" --data-urlencode "link[_token]=$jeton" "$site/liens"
  }
  verifier "création sans Origin, Referer d'un autre site : refusée" 422 "$(creer_sans_origin https://marque-referer.example/ referer-etranger)"
  verifier "création sans Origin, Referer du site : acceptée" 302 "$(creer_sans_origin "$site/liens?page=2" referer-du-site)"
  verifier "liens créés par ces deux envois" 1 "$(sql "SELECT count(*) FROM link WHERE target LIKE 'https://example.org/referer-%'")"
  journaux="$(dc logs --no-color --no-log-prefix app 2>&1)"
  verifier "les cinq POST sans Origin vers une adresse inconnue sont au journal de Symfony" 5 "$(printf '%s\n' "$journaux" | grep '"channel":"request"' | grep -c '\\"POST http')"
  verifier "lignes du journal qui ne sont pas du JSON" 0 "$(printf '%s\n' "$journaux" | grep -cv '^{.*}$')"
  # Les contrôles : les deux requêtes sont bien au journal, sans quoi l'absence des marques ne prouverait rien.
  verifier "le journal d'accès garde l'adresse demandée, sans ce qui suit « ? »" 1 "$(printf '%s\n' "$journaux" | grep '"logger":"http.log.access"' | grep -c "\"uri\":\"/$code_lien\"")"
  verifier "la 404 est au journal de Symfony, en « warning »" 1 "$(printf '%s\n' "$journaux" | grep '"level_name":"WARNING"' | grep -c 'inconnue-du-site')"
  for marque in MARQUE-NAVIGATEUR marque-referer MARQUE-COOKIE MARQUE-REQUETE 203.0.113.77 PHPSESSID "$email" "$MEMBER_PASSWORD" "${cible##*/}" remote_ip client_ip trace_id; do
    verifier_sans "« $([ "$marque" = "$MEMBER_PASSWORD" ] && echo "le mot de passe du membre" || echo "$marque") » dans les journaux" "$marque" "$journaux"
  done
  verifier "avertissements du cache après ce parcours normal" 0 "$(printf '%s\n' "$journaux" | grep -c '"channel":"cache"')"
  # Le stockage des compteurs refuse d'écrire : la limite ne compte plus, le journal doit le dire (sans l'email).
  sql "CREATE FUNCTION refuser() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'écriture refusée'; END \$\$; CREATE TRIGGER refuser BEFORE INSERT OR UPDATE ON cache_items FOR EACH ROW EXECUTE FUNCTION refuser()" \
    || echec "le déclencheur qui refuse les écritures n'a pas été créé."
  essai_connexion 1 panne11@example.com
  sql "DROP TRIGGER refuser ON cache_items; DROP FUNCTION refuser()"
  journaux="$(dc logs --no-color --no-log-prefix app 2>&1)"
  [ "$(printf '%s\n' "$journaux" | grep '"channel":"cache"' | grep -c '"level_name":"WARNING"')" -ge 1 ] || echec "un compteur qui ne s'écrit pas ne laisse rien au journal."
  echo "OK : un compteur qui ne s'écrit pas est au journal, en « warning »"
  verifier_sans "l'email de cet essai dans les journaux" "panne11@example.com" "$journaux"
  fin_phase "11 journaux" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 12
if etape_jouee 12; then
  echo "== 12. Traces actives : collecte qui reçoit, puis DNS muet =="
  debut=$SECONDS
  [ -n "${code_lien:-}" ] || echec "l'étape 12 demande l'étape 4 (son lien sert aux redirections)."
  docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$(dc ps -q app)" > "$dossier/env-traces" || echec "docker inspect du conteneur « app » a échoué."
  site_principal="$site"
  # site_trace <nom> <collecte> [<option de docker run>...] : un conteneur du site, traces actives, quatre workers, sur la base du projet.
  site_trace() {
    nom_trace="$prefixe_run-$1"
    collecte="$2"
    shift 2
    port_trace="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
    docker run -d --name "$nom_trace" --label "$etiquette_run" --network "${projet}_default" --env-file "$dossier/env-traces" \
      -e OTEL_PHP_AUTOLOAD_ENABLED=true -e "OTEL_EXPORTER_OTLP_ENDPOINT=$collecte" -e "FRANKENPHP_CONFIG=worker ./public/index.php 4" \
      -p "127.0.0.1:$port_trace:8080" "$@" "$image" > "$dossier/trace" 2>&1 || { cat "$dossier/trace" >&2; echec "le conteneur « $nom_trace » n'a pas démarré."; }
    site="http://127.0.0.1:$port_trace"
    depart=$SECONDS
    until curl --silent --fail --max-time 10 --output /dev/null "$site/sante/vivant"; do
      [ $((SECONDS - depart)) -lt 60 ] || echec "le conteneur « $nom_trace » ne répond pas en 60 secondes."
      sleep 1
    done
  }
  # a. Une collecte qui reçoit : tests/Telemetry/collector.php, lancé par le PHP de l'image. Il écrit le contenu reçu en hexadécimal.
  docker run -d --name "$prefixe_run-collecte" --label "$etiquette_run" --network "${projet}_default" --network-alias collecte \
    -v "$PWD/tests/Telemetry/collector.php:/collector.php:ro" --entrypoint php "$image" /collector.php 200 0.0.0.0:4318 > "$dossier/trace" 2>&1 \
    || { cat "$dossier/trace" >&2; echec "la fausse collecte n'a pas démarré."; }
  site_trace traces http://collecte:4318
  : > "$dossier/identifiants"
  for essai in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19; do
    curl --silent --max-time 15 --header 'traceparent: 00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-00' --dump-header "$dossier/entetes" --output /dev/null "$site/$code_lien"
    entete X-Trace-Id >> "$dossier/identifiants"
  done
  curl --silent --max-time 15 --referer https://marque-referer.example/ --data x=1 --dump-header "$dossier/entetes" --output /dev/null "$site/adresse/envoi-inconnu"
  identifiant_404="$(entete X-Trace-Id)"
  echo "$identifiant_404" >> "$dossier/identifiants"
  verifier "réponses avec leur propre X-Trace-Id (celui du visiteur est ignoré)" 20 "$(grep -v a\\{32\\} "$dossier/identifiants" | grep -E '^[0-9a-f]{32}$' | sort -u | wc -l | tr -d ' ')"
  sleep 2
  recu="$(docker logs "$prefixe_run-collecte" 2>&1)"
  arrivees=0
  while read -r identifiant; do
    case "$recu" in *"$identifiant"*) arrivees=$((arrivees + 1)) ;; esac
  done < "$dossier/identifiants"
  verifier "traces reçues par la collecte, deux secondes après la dernière requête" 20 "$arrivees"
  hexa() {
    printf '%s' "$1" | od -An -v -tx1 | tr -d ' \n'
  }
  verifier_contient "la trace de la 404 porte l'adresse demandée (contrôle de la recherche)" "$(hexa envoi-inconnu)" "$recu"
  verifier_sans "le Referer dans les traces" "$(hexa marque-referer)" "$recu"
  verifier_sans "la destination dans les traces" "$(hexa "${cible##*/}")" "$recu"
  journaux="$(docker logs "$nom_trace" 2>&1)"
  verifier "la 404 est au journal avec l'identifiant de sa trace" 1 "$(printf '%s\n' "$journaux" | grep '"level_name":"WARNING"' | grep -c "\"trace_id\":\"$identifiant_404\"")"
  verifier "messages d'OpenTelemetry avec une collecte qui reçoit" 0 "$(printf '%s\n' "$journaux" | grep -c 'OpenTelemetry')"

  # b. Le nom de la collecte n'existe pas et le DNS ne répond pas (192.0.2.1, adresse réservée à la documentation) : c'est ce qui arrive hors ligne
  # quand le conteneur de la collecte est arrêté. curl attendrait la fin de la recherche du nom, bien au-delà du délai de l'envoi.
  site_trace muet http://collecte-inconnue:4318 --dns 192.0.2.1
  borne 2 docker exec "$nom_trace" getent hosts collecte-inconnue > /dev/null 2>&1
  verifier "le contrôle : dans ce conteneur, une recherche de nom ne finit pas en 2 secondes (code de « borne »)" 124 "$?"
  seq 1 200 | xargs -P 8 -I{} curl --silent --max-time 30 --output /dev/null --write-out '%{http_code} %{time_total}\n' "$site/$code_lien" > "$dossier/muet"
  verifier "DNS muet : redirections réussies sur 200, à 8 de front" 200 "$(grep -c '^302 ' "$dossier/muet")"
  verifier "DNS muet : réponses en une seconde ou plus" 0 "$(awk '$2 >= 1' "$dossier/muet" | wc -l | tr -d ' ')"
  echo "OK : la plus lente en $(awk '{ print $2 }' "$dossier/muet" | sort -n | tail -n 1) s"
  tentatives="$(docker logs "$nom_trace" 2>&1 | grep -c -E 'Envoi des traces impossible \((Timeout|Transport)Exception\)')"
  [ "$tentatives" -ge 1 ] || echec "aucun envoi n'a été tenté : la rapidité ne prouverait rien."
  echo "OK : $tentatives envois tentés et abandonnés, avec leur cause au journal"
  site="$site_principal"
  fin_phase "12 traces actives" "$debut"
fi

echo
echo "== Durées =="
printf '%s' "$durees" | awk -F';' 'NF == 2 { printf "  %-34s %4d s%s\n", $1, $2, ($2 > 60 ? "  (plus d une minute)" : "") }'
echo "Total : $((SECONDS - debut_script)) s"
echo "TOUT EST OK : l'image $image a passé les $nombre_etapes étapes jouées ($etapes)."
