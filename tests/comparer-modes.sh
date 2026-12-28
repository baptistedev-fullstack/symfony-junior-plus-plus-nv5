#!/usr/bin/env bash
# Usage : bash tests/comparer-modes.sh <image>      (par exemple : docker build -t nv5-prod . && bash tests/comparer-modes.sh nv5-prod)
#
# Mesure la vitesse des redirections de l'image de production : FrankenPHP en mode classique et en mode worker, sans et avec les traces.
# Huit fils PHP dans les deux modes, 3 000 redirections à huit de front par passage (ab), après un échauffement ; trois passages, dont la médiane
# est gardée. L'ordre des quatre cas change d'un passage à l'autre : une machine qui ralentit peu à peu ne pénalise pas toujours le même. Le
# résultat est un tableau Markdown, avec la machine et les versions. Compter cinq à six minutes.
#
# Les chiffres ne valent que pour la machine qui les donne : ce script n'est pas dans la CI et ne fixe aucun seuil.
#
# Ce qui rend la mesure honnête, vérifié à chaque passage :
#   - chaque réponse est une 302 : compté par le serveur, car ab ne distingue pas une 302 d'une 500 ;
#   - avec les traces, elles arrivent vraiment dans Tempo ; sans elles, il n'en arrive aucune ;
#   - le nombre de fils PHP est celui que FrankenPHP annonce.
# Les outils d'observabilité tournent dans les quatre cas, et le journal du site part au même endroit : seules les traces changent. ab tourne dans
# un conteneur du même réseau : ni le port publié de Docker Desktop, ni la version d'ab de la machine n'entrent dans la mesure. Le lien est écrit
# directement en base : les limites de l'application (connexion, création de liens) n'interviennent pas, et la redirection n'en a aucune.
#
# Variables : VERIF_PROJET (junior-plus-plus-nv5-modes et un suffixe) et VERIF_GARDER, décrites dans tests/commun.sh.
# Compatible bash 3.2 (macOS) et bash 5. Demande docker compose 2.24 ou plus, curl, jq, awk, od, pkill.

cd "$(dirname "$0")/.." || exit 1
# shellcheck source=tests/commun.sh
. tests/commun.sh
preparer_lancement junior-plus-plus-nv5-modes 1 "${1:-}"
projets="$projet"
fichiers_compose=(-f compose.prod.yaml -f compose.observabilite.yaml)
# httpd:2.4.72-alpine, pour ab
image_ab=httpd@sha256:5f1037c652aeef1cba075073b478cccb3427c3926acf939f838f3eba33425b34
fils=8
requetes=3000
code_lien=Mesure2

dc() {
  docker compose -p "$projet" "${fichiers_compose[@]}" -f "$dossier/traces.yaml" "$@" < /dev/null
}

journaux_echec() {
  echo "--- journaux du site (dernières lignes)"
  dc logs --no-color --no-log-prefix --tail 10 app migrate 2>&1 | cut -c1-600
}

exiger_outils docker curl jq awk od pkill

# lancer_ab <nombre> : des redirections à huit de front. La sortie d'ab va dans le fichier « ab ».
lancer_ab() {
  docker run --rm --label "$etiquette_run" --network "${projet}_default" "$image_ab" \
    ab -q -n "$1" -c "$fils" -H 'Host: 127.0.0.1' "http://app:8080/$code_lien" > "$dossier/ab" 2>&1 < /dev/null || echec "ab a échoué" "$(tail -n 3 "$dossier/ab")"
}

# Une mesure de FrankenPHP ou de Caddy, lue dans le conteneur : mesure <début de la ligne, expression régulière d'awk>. Somme des lignes.
mesure() {
  dc exec -T app curl --silent --max-time 5 http://127.0.0.1:9180/metrics | awk -v debut="^$1" '$0 ~ debut { somme += $NF; vue = 1 } END { print (vue ? somme : "absente") }'
}

# Les réponses de PHP : « 302 autres ». Le contrôle de santé de Compose (200) est à part.
reponses() {
  dc exec -T app curl --silent --max-time 5 http://127.0.0.1:9180/metrics | awk '
    /^caddy_http_request_duration_seconds_count\{/ && /handler="php"/ { if (/code="302"/) redirections += $NF; else if (!/code="200"/) autres += $NF }
    END { print redirections + 0, autres + 0 }'
}

# Les traces de redirections reçues par Tempo depuis le début.
traces_recues() {
  grafana prometheus api/v1/query 'query=sum(traces_spanmetrics_calls_total{span_name="GET app_redirect"}) or vector(0)' | jq -r '.data.result[0].value[1]'
}

# Pour « attendre » : toutes les traces annoncées ; ou au moins 95 % si plus aucune n'arrive en dix secondes, car l'envoi est abandonné au bout de
# 0,2 seconde et une trace peut se perdre. S'arrêter dès 95 % laisserait les dernières arriver pendant la mesure suivante, et y être comptées.
traces_arrivees() {
  recues="$(($(traces_recues) - traces_avant))"
  vu="$recues traces sur $1"
  [ "$recues" -lt "$1" ] || return 0
  if [ "$recues" -ge $(($1 * 95 / 100)) ]; then
    sleep 10
    [ "$(($(traces_recues) - traces_avant))" -ne "$recues" ] || return 0
  fi
  return 1
}

# mesurer <passage> <mode> <traces : oui ou non> : un passage. Résultats dans les fichiers passages-<mode>-<traces> et traces-<mode>-<traces>.
mesurer() {
  passage="$1"
  mode="$2"
  traces="$3"
  echo "== Passage $passage : mode $mode, traces : $traces =="
  if [ "$mode" = worker ]; then
    FRANKENPHP_CONFIG="worker ./public/index.php $fils"
  else
    FRANKENPHP_CONFIG="num_threads $fils"
  fi
  export FRANKENPHP_CONFIG
  printf 'services: {app: {environment: {OTEL_PHP_AUTOLOAD_ENABLED: "%s"}}}\n' "$([ "$traces" = oui ] && echo true || echo false)" > "$dossier/traces.yaml"
  monter_pile
  if [ "$(sql "SELECT count(*) FROM link")" = 0 ]; then
    sql "INSERT INTO member (password, email, display_name) VALUES ('x', 'mesure@example.com', 'x');
      INSERT INTO link (code, target, active, owner_id, created_at) SELECT '$code_lien', 'https://example.org/mesure', true, id, now() FROM member" || echec "l'insertion du lien a échoué."
  fi

  # Les fils qui répondent : tous en mode classique ; les workers en mode worker (FrankenPHP garde un fil de plus, qui ne sert aucune requête ici).
  if [ "$mode" = worker ]; then
    verifier "workers annoncés par FrankenPHP" "$fils" "$(mesure 'frankenphp_total_workers')"
  else
    verifier "fils PHP annoncés par FrankenPHP" "$fils" "$(mesure 'frankenphp_total_threads')"
    verifier "aucun worker en mode classique" absente "$(mesure 'frankenphp_total_workers')"
  fi

  traces_avant="$(traces_recues)"
  identifiant="$(curl --silent --max-time 15 --dump-header "$dossier/entetes" --output /dev/null "$site/$code_lien"; entete X-Trace-Id)"
  [ "$traces" = oui ] && attendu=oui || attendu=non
  verifier "les réponses portent un X-Trace-Id" "$attendu" "$([ -n "$identifiant" ] && echo oui || echo non)"

  lancer_ab 1000
  avant="$(reponses)"
  lancer_ab "$requetes"
  apres="$(reponses)"
  verifier "réponses 302 comptées par le serveur" "$requetes" "$((${apres% *} - ${avant% *}))"
  verifier "réponses autres que 302" 0 "$((${apres#* } - ${avant#* }))"
  verifier "échecs vus par ab" 0 "$(awk '/^Failed requests:/ { print $3 }' "$dossier/ab")"
  awk '/^Requests per second:/ { debit = $4 } $1 == "50%" { p50 = $2 } $1 == "95%" { p95 = $2 } END { print debit, p50, p95 }' "$dossier/ab" >> "$dossier/passages-$mode-$traces"
  echo "OK : $(tail -n 1 "$dossier/passages-$mode-$traces" | awk '{ print $1 " redirections par seconde, p50 " $2 " ms, p95 " $3 " ms" }')"

  envoyees=$((1 + 1000 + requetes))
  if [ "$traces" = oui ]; then
    attendre "les traces de ces redirections dans Tempo (95 % au moins)" traces_arrivees "$envoyees"
    echo "     $vu"
    echo "${vu%% *} $envoyees" >> "$dossier/traces-$mode-$traces"
  else
    # Le temps qu'une trace mettrait à arriver dans les mesures (10 secondes au plus, mesuré).
    sleep 12
    verifier "traces reçues par Tempo" 0 "$(($(traces_recues) - traces_avant))"
  fi
}

# ligne <mode> <traces> : la ligne du tableau. La médiane des trois passages, avec les durées de ce passage-là.
ligne() {
  part=aucune
  [ "$2" = non ] || part="$(awk '{ recues += $1; envoyees += $2 } END { printf "%.1f %%", recues * 100 / envoyees }' "$dossier/traces-$1-$2")"
  tous="$(awk '{ printf "%s%.0f", (NR > 1 ? ", " : ""), $1 }' "$dossier/passages-$1-$2")"
  sort -n "$dossier/passages-$1-$2" | sed -n 2p | awk -v mode="$1" -v traces="$2" -v part="$part" -v tous="$tous" \
    '{ printf "| %s | %s | **%.0f** | %s | %s ms | %s ms | %s |\n", mode, traces, $1, tous, $2, $3, part }'
}

# ============================================================================================================
echo "== Préparation (image : $image) =="
docker image inspect "$image" > /dev/null 2>&1 || echec "l'image « $image » n'existe pas : construisez-la (docker build -t $image .)."
APP_PORT="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
GRAFANA_PORT="$APP_PORT"
while [ "$GRAFANA_PORT" = "$APP_PORT" ]; do
  GRAFANA_PORT="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
done
APP_SECRET="$(aleatoire 32)"
POSTGRES_PASSWORD="$(aleatoire 12)"
export IMAGE="$image" APP_PORT GRAFANA_PORT APP_SECRET POSTGRES_PASSWORD
unset PROD_DATABASE_URL SITE_URL SYSLOG_SUBNET_PREFIX SYMFONY_TRUSTED_PROXIES
site="http://127.0.0.1:$APP_PORT"
grafana="http://127.0.0.1:$GRAFANA_PORT"
echo 'services: {}' > "$dossier/traces.yaml"
demarre=oui

# Quatre cas, dans un ordre différent à chaque passage. Jamais deux fois le même de suite : le site est donc recréé avant chaque mesure.
while read -r passage mode traces; do
  mesurer "$passage" "$mode" "$traces"
done << 'FIN'
1 classique non
1 classique oui
1 worker non
1 worker oui
2 classique oui
2 classique non
2 worker oui
2 worker non
3 worker oui
3 worker non
3 classique oui
3 classique non
FIN

# La machine : ce qui explique les chiffres, rien qui la désigne (ni son nom, ni celui de l'utilisateur).
processeur="$(sysctl -n machdep.cpu.brand_string 2> /dev/null || sed -n 's/^model name[[:space:]]*: //p' /proc/cpuinfo 2> /dev/null | head -n 1)"
version_php="$(dc exec -T app php -r 'require "/app/vendor/autoload.php"; echo PHP_VERSION, ", Symfony ", Symfony\Component\HttpKernel\Kernel::VERSION;')"
version_frankenphp="$(dc exec -T app frankenphp version | awk '{ print $1 " " $2; exit }')"

echo
echo "### Redirections par seconde, le $(date +%Y-%m-%d)"
echo
echo "| Mode | Traces | Redirections/s (médiane) | Les trois passages | p50 | p95 | Traces reçues |"
echo "|---|---|---|---|---|---|---|"
ligne classique non
ligne classique oui
ligne worker non
ligne worker oui
echo
echo "- Mesure : $requetes redirections par passage, $fils à la fois, $fils fils PHP dans les deux modes, après 1 000 redirections d'échauffement ; ordre des cas changé à chaque passage."
echo "- Machine : ${processeur:-processeur inconnu}, $(uname -sm) ; Docker $(docker version --format '{{.Server.Version}}'), $(docker info --format '{{.NCPU}}') processeurs et $(docker info --format '{{.MemTotal}}' | awk '{ printf "%.1f", $1 / 1024 / 1024 / 1024 }') Gio de mémoire pour les conteneurs."
echo "- Versions : $version_frankenphp, PHP $version_php, PostgreSQL $(sql 'SHOW server_version'), ab $(docker run --rm --label "$etiquette_run" "$image_ab" ab -V | sed -n 's/.*Version \([0-9.]*\).*/\1/p')."
echo
echo "Durée : $((SECONDS - debut_script)) s"
