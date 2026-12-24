#!/usr/bin/env bash
# Ce que partagent verifier-image.sh, verifier-pannes.sh et comparer-modes.sh. Ne se lance pas : chaque script le lit avec « source ».
#
# Un script appelle « preparer_lancement », puis définit :
#   projets             ses projets Compose, séparés par des espaces : le nettoyage les supprime tous, volumes compris ;
#   fichiers_compose    les options « -f … » de docker compose ;
#   journaux_echec      la fonction qui affiche les journaux utiles après un échec ;
#   demarre=oui         dès que quelque chose a pu être lancé.
#
# À la fin, même après un échec ou Ctrl+C, le nettoyage supprime conteneurs, volumes et réseaux, puis vérifie qu'il n'en reste rien.
# Variables communes :
#   VERIF_PROJET    le nom du projet Compose : celui du script, éventuellement suivi de -[a-z0-9]+ (par défaut, un nom unique) ;
#   VERIF_ETAPES    les étapes à jouer, au moins une, par exemple « 1 2 » (toutes par défaut) ;
#   VERIF_GARDER=1  ne supprime rien, pour enquêter ;
#   VERIF_JOURNAUX  un dossier : après un échec, le journal entier de chaque conteneur y est écrit avant le nettoyage (la CI en fait un artefact).
# Compatible bash 3.2 (macOS) et bash 5, outils BSD et GNU.
set -u
# Copie de la sortie d'erreur d'origine : le nettoyage y écrit même si un signal tombe pendant une commande redirigée.
exec 3>&2
export LC_ALL=C

# Les secrets du lancement sont remplacés par « [masqué] » : en CI, le message de « echec » et les journaux gardés sont publics. Ils ne valent plus rien
# une fois les conteneurs supprimés, mais un journal ne doit pas apprendre à en publier. Comparaison à la lettre, sans expression régulière.
masquer() {
  MASQUES="${APP_SECRET:-}
${POSTGRES_PASSWORD:-}
${MEMBER_PASSWORD:-}
${mdp:-}
${mdp_url:-}" awk '
    BEGIN { nombre = split(ENVIRON["MASQUES"], secrets, "\n") }
    {
      ligne = $0
      for (i = 1; i <= nombre; i++) {
        if (secrets[i] == "") continue
        debut = ""
        while (position = index(ligne, secrets[i])) {
          debut = debut substr(ligne, 1, position - 1) "[masqué]"
          ligne = substr(ligne, position + length(secrets[i]))
        }
        ligne = debut ligne
      }
      gsub(/PHPSESSID=[A-Za-z0-9,%-]+/, "PHPSESSID=[masqué]", ligne)
      print ligne
    }'
}

echec() {
  {
    echo "ÉCHEC : $1"
    shift
    for ligne in "$@"; do
      echo "  $ligne"
    done
  } | masquer >&2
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

# preparer_lancement <nom de projet propre au script> <nombre d'étapes> <image> : lit les variables communes, crée le dossier de travail et
# arme le nettoyage. Pose $image, $projet, $etapes, $nombre_etapes, $dossier, $prefixe_run et $etiquette_run.
preparer_lancement() {
  image="$3"
  if [ -z "$image" ]; then
    echo "Usage : bash $0 <image>" >&2
    exit 2
  fi
  projet="${VERIF_PROJET:-$1-$$$RANDOM}"
  # Le script efface des volumes : il n'accepte que son propre nom, avec au plus un suffixe.
  regle_projet="^$1(-[a-z0-9]+)?\$"
  if ! [[ "$projet" =~ $regle_projet ]]; then
    echo "ÉCHEC : le projet « $projet » n'est pas à ce script : seul $1, éventuellement suivi de -[a-z0-9]+, est accepté." >&2
    exit 1
  fi
  etapes="${VERIF_ETAPES:-$(seq -s ' ' 1 "$2" | sed 's/ $//')}"
  nombre_etapes=0
  for etape in $etapes; do
    case " $(seq 1 "$2" | tr '\n' ' ')" in
      *" $etape "*) nombre_etapes=$((nombre_etapes + 1)) ;;
      *) echo "ÉCHEC : VERIF_ETAPES ne contient que des numéros de 1 à $2, reçu « $etapes »." >&2; exit 1 ;;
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
  # Les conteneurs lancés par « docker run » portent ce préfixe, qui les rend lisibles dans « docker ps ».
  prefixe_run="nv5verif-$$"
  # Le nom ne sert pas à les retrouver : « --filter name= » cherche une sous-chaîne (le lancement 123 verrait ceux du lancement 1234).
  # Une étiquette à la valeur exacte, propre au lancement (le projet est unique, le numéro de processus s'y ajoute), les désigne.
  etiquette_run="nv5-verif-lancement=$projet-$$"
  trap nettoyer EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  trap 'exit 129' HUP
}

# exiger_outils <commande...>
exiger_outils() {
  for outil in "$@"; do
    command -v "$outil" > /dev/null || echec "« $outil » est introuvable : installez-le."
  done
}

# Ce qui reste des projets et des conteneurs de « docker run » : vide si tout est supprimé.
restes() {
  for p in $projets; do
    filtre="label=com.docker.compose.project=$p"
    docker ps -a --filter "$filtre" --format 'conteneur {{.Names}}' || return 1
    docker volume ls --filter "$filtre" --format 'volume {{.Name}}' || return 1
    docker network ls --filter "$filtre" --format 'réseau {{.Name}}' || return 1
  done
  docker ps -a --filter "label=$etiquette_run" --format 'conteneur {{.Names}}' || return 1
}

supprimer_projets() {
  docker ps -aq --filter "label=$etiquette_run" | while read -r conteneur; do docker rm -f "$conteneur" > /dev/null 2>&1; done
  for projet_a_supprimer in $projets; do
    docker compose -p "$projet_a_supprimer" "${fichiers_compose[@]}" unpause > /dev/null 2>&1 < /dev/null
    docker compose -p "$projet_a_supprimer" "${fichiers_compose[@]}" down -v --remove-orphans > "$dossier/arret" 2>&1 < /dev/null \
      || { cat "$dossier/arret" >&2; return 1; }
  done
  reste="$(restes)" || { echo "docker n'a pas répondu : impossible de vérifier ce qui reste." >&2; return 1; }
  [ -z "$reste" ] || { echo "$reste" >&2; return 1; }
}

garder_journaux() {
  for projet_a_garder in $projets; do
    docker ps -a --filter "label=com.docker.compose.project=$projet_a_garder" --format '{{.Names}}'
  done > "$dossier/a-garder"
  docker ps -a --filter "label=$etiquette_run" --format '{{.Names}}' >> "$dossier/a-garder"
  mkdir -p "$VERIF_JOURNAUX/$projet" || return 1
  while read -r conteneur; do
    docker logs "$conteneur" 2>&1 < /dev/null | masquer > "$VERIF_JOURNAUX/$projet/$conteneur.log"
  done < "$dossier/a-garder"
  echo "Journaux de $(wc -l < "$dossier/a-garder" | tr -d ' ') conteneurs gardés dans $VERIF_JOURNAUX/$projet."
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
      journaux_echec 2>&1 | masquer >&2
      [ -z "${VERIF_JOURNAUX:-}" ] || garder_journaux >&2
    fi
    if [ "${VERIF_GARDER:-}" = 1 ]; then
      echo "VERIF_GARDER=1 : tout est gardé. Pour tout supprimer :" >&2
      # À copier telles quelles : Compose exige les deux secrets même pour supprimer, mais n'en fait rien.
      echo "  cd '$PWD' && export APP_SECRET=x POSTGRES_PASSWORD=x" >&2
      gardes="$(docker ps -aq --filter "label=$etiquette_run" | tr '\n' ' ')"
      [ -z "$gardes" ] || echo "  docker rm -f $gardes" >&2
      for p in $projets; do
        echo "  docker compose -p $p ${fichiers_compose[*]} unpause ; docker compose -p $p ${fichiers_compose[*]} down -v --remove-orphans" >&2
      done
    else
      supprimer_projets \
        || { echo "ÉCHEC : il reste des éléments de « $projets » (listés ci-dessus)." >&2; [ "$code" -ne 0 ] || code=1; }
    fi
  fi
  rm -rf "$dossier"
  exit "$code"
}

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

# monter_pile : « docker compose up » avec l'observabilité. Au premier appel, tire le petit réseau des journaux (SYSLOG_SUBNET_PREFIX). C'est Docker qui
# départage : il refuse un sous-réseau déjà pris, même par un lancement parti au même instant, et un autre est alors tiré.
monter_pile() {
  for _ in 1 2 3 4 5; do
    if [ -z "${SYSLOG_SUBNET_PREFIX:-}" ]; then
      # 10.200 à 10.249 : loin des réseaux de Docker (172.17 à 172.31, 192.168) et des premiers 10.x, souvent pris par la machine ou un VPN.
      SYSLOG_SUBNET_PREFIX="10.$((200 + $(od -An -N1 -tu1 /dev/urandom | tr -d ' ') % 50)).$(od -An -N1 -tu1 /dev/urandom | tr -d ' ')"
      export SYSLOG_SUBNET_PREFIX
    fi
    borne 300 dc up -d --wait > "$dossier/up" 2>&1
    code_borne=$?
    [ "$code_borne" -ne 0 ] || return 0
    grep -q -i 'overlap' "$dossier/up" || break
    echo "Le sous-réseau $SYSLOG_SUBNET_PREFIX.0/29 est déjà pris : un autre est tiré."
    SYSLOG_SUBNET_PREFIX=""
  done
  tail -n 20 "$dossier/up" >&2
  apres_borne "$code_borne" "docker compose up" 300
  echec "docker compose up a échoué (code $code_borne)."
}

afficher_durees() {
  echo
  echo "== Durées =="
  printf '%s' "$durees" | awk -F';' 'NF == 2 { printf "  %-34s %4d s%s\n", $1, $2, ($2 > 60 ? "  (plus d une minute)" : "") }'
  echo "Total : $((SECONDS - debut_script)) s"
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
  ( sleep "$limite"; touch "$dossier/borne-$borne_pid"; pkill -P "$borne_pid"; kill "$borne_pid" ) 2> /dev/null &
  borne_garde=$!
  # Le dépassement est noté avant l'arrêt de la commande : après, « wait » pourrait rendre la main avant la note. La sortie d'erreur est
  # coupée : bash y écrirait « Terminated » à chaque fin normale. Les gardes sont listées dans un fichier (borne peut tourner dans un
  # « $(...) ») : « nettoyer » tue celles qui restent.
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

# Ce que pg_isready voit par le réseau : attendre_base <secondes>. Par le socket, il répondrait avant l'ouverture du port.
attendre_base() {
  depart=$SECONDS
  until dc exec -T database pg_isready -h 127.0.0.1 -U app -d app > /dev/null 2>&1; do
    [ $((SECONDS - depart)) -lt "$1" ] || echec "la base n'a pas repris en $1 secondes."
    sleep 0.5
  done
}

# Les connexions ouvertes à la base par le site.
connexions_du_site() {
  sql "SELECT count(*) FROM pg_stat_activity WHERE datname = 'app' AND usename = 'app' AND application_name <> 'psql'"
}

# attendre_compte <nombre> <ce qui manque> <requête SQL> : la requête compte au moins ce nombre, dix secondes au plus.
attendre_compte() {
  depart=$SECONDS
  until compte="$(sql "$3")" && [ "$compte" -ge "$1" ]; do
    [ $((SECONDS - depart)) -lt 10 ] || echec "après 10 secondes, il manque : $2" "attendu : $1" "reçu    : ${compte:-rien}"
  done
}

# ouvrir_connexions <nombre> <adresse d'un lien> : autant de workers ont une connexion ouverte à la base. Pose $ouvertes.
# Un verrou sur les liens retient les visiteurs jusqu'à ce que la base les voie tous attendre : chacun occupe alors son propre worker, que la machine
# soit lente ou rapide. Sans lui, sous Linux, trois à cinq workers suffisaient à servir des centaines de redirections à huit de front.
ouvrir_connexions() {
  le_verrou="FROM pg_locks WHERE relation = 'link'::regclass AND mode = 'AccessExclusiveLock' AND granted"
  sql "BEGIN; LOCK TABLE link; SELECT pg_sleep(60)" > /dev/null 2>&1 &
  verrou=$!
  attendre_compte 1 "le verrou sur les liens" "SELECT count(*) $le_verrou"
  seq 1 "$1" | xargs -P "$1" -I{} curl --silent --max-time 15 ${curl_options[@]+"${curl_options[@]}"} --output /dev/null "$2" &
  visiteurs=$!
  attendre_compte "$1" "$1 workers retenus par le verrou, chacun avec sa connexion (FrankenPHP lance deux workers par processeur)" \
    "SELECT count(*) FROM pg_stat_activity WHERE wait_event_type = 'Lock' AND application_name <> 'psql'"
  # Fermer la session qui dort rend le verrou. Elle finit donc toujours en erreur.
  sql "SELECT pg_terminate_backend(pid) $le_verrou" > /dev/null || echec "le verrou sur les liens n'a pas pu être rendu."
  wait "$verrou"
  wait "$visiteurs" || echec "des visiteurs retenus par le verrou n'ont pas eu de réponse."
  ouvertes="$(connexions_du_site)"
  [ "$ouvertes" -ge "$1" ] || echec "les workers n'ont pas gardé leur connexion à la base" "attendu : $1" "reçu    : $ouvertes"
}

# -- HTTP : curl avec un fichier de cookies par session. $statut, et les fichiers « entetes » et « corps » du dossier de travail.
# Un script peut ajouter des options à chaque appel dans le tableau « curl_options ».
# S'il pose « fichier_traces », l'identifiant de trace de chaque réponse y est ajouté.
curl_options=()
fichier_traces=""
noter_trace() {
  identifiant="$(entete X-Trace-Id)"
  [ -z "$fichier_traces" ] || [ -z "$identifiant" ] || echo "$identifiant" >> "$fichier_traces"
}

get() {
  jar="$1"
  statut="$(curl --silent --show-error --max-time 15 ${curl_options[@]+"${curl_options[@]}"} --cookie "$jar" --cookie-jar "$jar" --dump-header "$dossier/entetes" \
    --output "$dossier/corps" --write-out '%{http_code}' "$site$2")" || echec "GET $2 : curl a échoué (code $?)."
  noter_trace
}

post() {
  jar="$1"
  chemin="$2"
  shift 2
  arguments=()
  for champ in "$@"; do
    arguments+=(--data-urlencode "$champ")
  done
  statut="$(curl --silent --show-error --max-time 15 ${curl_options[@]+"${curl_options[@]}"} --cookie "$jar" --cookie-jar "$jar" --header "Origin: $site" \
    --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code}' "${arguments[@]}" "$site$chemin")" \
    || echec "POST $chemin : curl a échoué (code $?)."
  noter_trace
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

# attendre <ce qui manque> <commande...> : essaie la commande jusqu'à ce qu'elle réussisse, 60 secondes au plus. La commande peut noter dans
# $vu ce qu'elle a trouvé à la place.
attendre() {
  manque="$1"
  shift
  vu=""
  debut_attente=$SECONDS
  until "$@"; do
    [ $((SECONDS - debut_attente)) -lt 60 ] || echec "après 60 secondes, il manque : $manque" "vu à la place : ${vu:-rien}"
    sleep 1
  done
  echo "OK : $manque (en $((SECONDS - debut_attente)) s)"
}

# grafana <source> <chemin> [<paramètre>=<valeur>...] : une lecture par le proxy de Grafana, le seul chemin vers les sources.
grafana() {
  chemin_source="$grafana/api/datasources/proxy/uid/$1/$2"
  shift 2
  parametres=()
  for parametre in "$@"; do
    parametres+=(--data-urlencode "$parametre")
  done
  curl --silent --show-error --fail --max-time 15 --get --header 'Accept: application/json' ${parametres[@]+"${parametres[@]}"} "$chemin_source"
}
