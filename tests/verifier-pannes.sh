#!/usr/bin/env bash
# Usage : bash tests/verifier-pannes.sh <image>      (par exemple : docker build -t nv5-prod . && bash tests/verifier-pannes.sh nv5-prod)
#
# La preuve du tableau de bord : le site et ses outils d'observabilité sont lancés, de vraies pannes sont provoquées, et le script regarde si le
# tableau de bord les montre, jusqu'à leur cause. Il lit les expressions DANS observabilite/grafana/exploitation.json et interroge
# Prometheus, Loki et Tempo à travers Grafana, comme le fait une page du tableau de bord.
#
# Projet Compose, ports et volumes à lui ; secrets tirés au hasard. Quatre workers, pour qu'une panne les prenne tous.
#
# Dans l'ordre :
#   1. au repos : débit, temps de réponse et durée par route supérieurs à 0, quatre workers ; les panneaux des pannes à 0 ; Grafana sert bien le
#      fichier du dépôt ;
#   2. 200 codes inconnus : des 404, et un taux d'erreur qui reste à 0 ;
#   3. base arrêtée : taux d'erreur supérieur à 0 ; en partant de la réponse, du journal du tableau et d'un point de la courbe des durées, une
#      trace en erreur avec son étape SQL, puis son journal par trace_id ;
#   4. base redémarrée sous des workers connectés : 60 redirections, aucune 500, sans redémarrer le site ;
#   5. base figée plus de 30 secondes : workers tous occupés, file d'attente, erreurs, plantages de workers et requêtes lentes visibles ; retour
#      seul ensuite ;
#   6. Alloy arrêté, DNS muet, puis Alloy figé : 200 redirections toutes en 302, en moins d'une seconde chacune ; les traces
#      et les journaux reviennent ;
#   7. rien du visiteur dans Loki ni dans Tempo : des valeurs repérables, envoyées par le script à toutes les étapes, y sont cherchées.
#
# Chaque panneau est vu au moins une fois avec une valeur qu'une mesure inexistante ne donnerait pas : presque toutes les expressions finissent par
# « or vector(0) », un 0 seul ne prouve donc rien.
#
# Une attente dure 60 secondes au plus, et dit ce qui manque. Le premier écart arrête le script (code 1).
#
# Variables : VERIF_PROJET (junior-plus-plus-nv5-pannes et un suffixe), VERIF_ETAPES et VERIF_GARDER, décrites dans tests/commun.sh. Chaque étape
# peut se jouer seule.
# Compatible bash 3.2 (macOS) et bash 5. Demande docker compose 2.24 ou plus, curl, jq, awk, od, pkill.

cd "$(dirname "$0")/.." || exit 1
# shellcheck source=tests/commun.sh
. tests/commun.sh
preparer_lancement junior-plus-plus-nv5-pannes 7 "${1:-}"
projets="$projet"
fichiers_compose=(-f compose.prod.yaml -f compose.observabilite.yaml)
tableau=observabilite/grafana/exploitation.json
workers=4

dc() {
  docker compose -p "$projet" "${fichiers_compose[@]}" "$@" < /dev/null
}

journaux_echec() {
  echo "--- état des conteneurs"
  dc ps -a --format '{{.Service}} {{.Status}}'
  echo "--- journaux du site (dernières lignes)"
  dc logs --no-color --no-log-prefix --tail 10 app migrate 2>&1 | cut -c1-600
}

exiger_outils docker curl jq awk od pkill seq xargs

# --- Le tableau de bord ------------------------------------------------------------------------------------------------------------------

# expression <titre du panneau> <lettre de la requête> : l'expression du tableau de bord, prête à être envoyée. Les variables de Grafana prennent
# les valeurs de la vue par défaut (15 minutes). À appeler avec « || exit 1 » : un échec dans $(...) n'arrête pas le script.
expression() {
  texte="$(jq -r --arg titre "$1" --arg lettre "$2" \
    '.panels[] | select(.title == $titre) | .targets[] | select(.refId == $lettre) | .expr // .query // empty' "$tableau")" \
    || echec "$tableau est illisible."
  [ -n "$texte" ] || echec "le panneau « $1 » (requête $2) a disparu de $tableau."
  texte="$(printf '%s' "$texte" | sed -e 's/\$__rate_interval/20s/g' -e 's/\$__interval/10s/g')"
  if printf '%s' "$texte" | grep -q -E '\$[A-Za-z_{]|\[\['; then
    echec "le panneau « $1 » contient une variable que ce script ne connaît pas" "$texte"
  fi
  printf '%s' "$texte"
}

# maximum <titre> <lettre> <depuis> : la plus haute valeur de la courbe depuis cette heure (secondes), un point toutes les 5 secondes.
maximum() {
  requete="$(expression "$1" "$2")" || exit 1
  reponse="$(grafana prometheus api/v1/query_range "query=$requete" "start=$3" "end=$(date +%s)" step=5)" || echec "Prometheus ne répond pas pour « $1 »."
  valeur="$(printf '%s' "$reponse" | jq -r '[.data.result[].values[][1] | tonumber] | max // empty')"
  [ -n "$valeur" ] || echec "le panneau « $1 » (requête $2) n'a aucun point."
  printf '%s' "$valeur"
}

# derniere <titre> <lettre> : la valeur du moment.
derniere() {
  requete="$(expression "$1" "$2")" || exit 1
  reponse="$(grafana prometheus api/v1/query "query=$requete")" || echec "Prometheus ne répond pas pour « $1 »."
  valeur="$(printf '%s' "$reponse" | jq -r '.data.result[0].value[1] // empty')"
  [ -n "$valeur" ] || echec "le panneau « $1 » (requête $2) n'a aucune valeur."
  printf '%s' "$valeur"
}

# Pour « attendre » : le panneau a dépassé un seuil depuis une heure ; le panneau vaut exactement une valeur en ce moment.
panneau_depasse() {
  vu="$(maximum "$1" "$2" "$3")" || exit 1
  awk -v valeur="$vu" -v seuil="$4" 'BEGIN { exit !(valeur + 0 > seuil + 0) }'
}

panneau_vaut() {
  vu="$(derniere "$1" "$2")" || exit 1
  awk -v valeur="$vu" -v attendue="$3" 'BEGIN { exit !(valeur + 0 == attendue + 0) }'
}

# route_mesuree <route> <depuis> : la courbe de cette route existe et dépasse 0. Sans trace, le panneau dessine « aucune trace » à 0.
route_mesuree() {
  requete="$(expression 'Durée par route (p95)' A)" || exit 1
  grafana prometheus api/v1/query_range "query=$requete" "start=$2" "end=$(date +%s)" step=5 > "$dossier/routes.json" || return 1
  vu="$(jq -r '[.data.result[].metric.span_name] | unique | join(", ")' "$dossier/routes.json")"
  jq -e --arg route "$1" 'any(.data.result[]; .metric.span_name == $route and any(.values[]; (.[1] | tonumber) > 0))' "$dossier/routes.json" > /dev/null
}

# Le panneau « Requêtes lentes (traces) » montre-t-il l'une de ces traces, avec la durée annoncée ? requete_lente_visible <fichier d'identifiants> <ms>
requete_lente_visible() {
  requete="$(expression 'Requêtes lentes (traces)' A)" || exit 1
  grafana tempo api/search "q=$requete" limit=20 "start=$debut_etape" "end=$(($(date +%s) + 5))" > "$dossier/lentes.json" || return 1
  vu="$(jq -r '.traces // [] | length' "$dossier/lentes.json") trace(s) dans le panneau, aucune de ces requêtes"
  duree="$(sed 's/^0*//' "$1" | jq -R . | jq -s -r --slurpfile panneau "$dossier/lentes.json" \
    '. as $attendues | [$panneau[0].traces // [] | .[] | select(.traceID as $trace | $attendues | any(. == ($trace | ltrimstr("0") ))) | .durationMs] | max // empty')"
  [ -n "$duree" ] && [ "$duree" -ge "$2" ]
}

# Les réponses d'un code HTTP déjà comptées par Prometheus : dit que les mesures d'un envoi sont arrivées. Ce n'est pas un panneau.
reponses_mesurees() {
  vu="$(grafana prometheus api/v1/query "query=sum(caddy_http_request_duration_seconds_count{handler=\"php\", code=\"$1\"}) or vector(0)" | jq -r '.data.result[0].value[1]')"
  [ "${vu:-0}" -ge "$2" ]
}

# journal <requête LogQL> <depuis> : les lignes de Loki, brutes.
journal() {
  grafana loki loki/api/v1/query_range "query=$1" "start=${2}000000000" limit=1000 | jq -r '.data.result[].values[][1]'
}

# --- Les visiteurs -----------------------------------------------------------------------------------------------------------------------

# visite <chemin> : une requête d'un visiteur reconnaissable. Pose $statut et $identifiant, l'en-tête X-Trace-Id que le visiteur reçoit.
visite() {
  statut="$(curl --silent --max-time 15 "${curl_options[@]}" "${visiteur[@]}" --dump-header "$dossier/entetes" --output /dev/null --write-out '%{http_code}' "$site$1")"
  noter_trace
}

# redirections <nombre> <fichier> : des visites du lien, à huit de front ; une ligne « code durée » par réponse.
redirections() {
  seq 1 "$1" | xargs -P 8 -I{} curl --silent --max-time 10 "${curl_options[@]}" "${visiteur[@]}" --output /dev/null \
    --write-out '%{http_code} %{time_total}\n' "$site/$code_lien?q=$marque_requete" > "$dossier/$2"
}

# Les redirections d'une panne de la collecte : toutes en 302, en moins d'une seconde, et des envois vraiment tentés pendant ce temps (sinon la
# rapidité ne prouverait rien). redirections_rapides <description> <commande qui affiche le journal du site>
redirections_rapides() {
  panne="$1"
  shift
  envois_avant="$("$@" 2>&1 | grep -c "$envoi_impossible")"
  borne 60 redirections 200 rapides
  apres_borne $? "$panne : l'envoi de 200 redirections (l'export des traces retient le site)" 60
  verifier "$panne : redirections réussies sur 200, à 8 de front" 200 "$(grep -c '^302 ' "$dossier/rapides")"
  plus_lente="$(awk '$2 > maximum { maximum = $2 } END { print maximum }' "$dossier/rapides")"
  verifier "$panne : réponses en une seconde ou plus (la plus lente : $plus_lente s)" 0 "$(awk '$2 >= 1' "$dossier/rapides" | wc -l | tr -d ' ')"
  envois="$(($("$@" 2>&1 | grep -c "$envoi_impossible") - envois_avant))"
  [ "$envois" -ge 1 ] || echec "$panne : aucun envoi de trace n'a été tenté pendant ces redirections, l'essai ne prouve rien."
  echo "OK : $panne : $envois envois tentés et abandonnés, au journal du site"
}

# --- Les traces --------------------------------------------------------------------------------------------------------------------------

# Combien de ces traces sont dans Tempo ? traces_presentes <fichier d'identifiants>
traces_presentes() {
  awk -v base="$grafana/api/datasources/proxy/uid/tempo/api/traces/" '{ print "url = \"" base $1 "\"\noutput = \"/dev/null\"" }' "$1" > "$dossier/lectures"
  curl --silent --max-time 20 --config "$dossier/lectures" --write-out '%{http_code}\n' | grep -c '^200$'
}

# Quarante visites à huit de front, donc sur tous les workers : au moins 36 traces dans Tempo. Une trace peut se perdre de temps en temps
# (l'envoi est abandonné au bout de 0,2 seconde), pas toutes celles d'un worker.
traces_revenues() {
  rm -f "$dossier"/retour-*
  seq 1 40 | xargs -P 8 -I{} curl --silent --max-time 10 "${curl_options[@]}" "${visiteur[@]}" --output /dev/null --dump-header "$dossier/retour-{}" "$site/$code_lien"
  cat "$dossier"/retour-* | tr -d '\r' | awk 'tolower($1) == "x-trace-id:" { print $2 }' > "$dossier/retours"
  sleep 1
  vu="$(traces_presentes "$dossier/retours") traces sur 40"
  [ "${vu%% *}" -ge 36 ]
}

# Une visite faite maintenant arrive-t-elle dans Loki ? (2 à 3 secondes, mesuré)
journal_revenu() {
  marque_retour="retour$(aleatoire 6)"
  visite "/$marque_retour"
  sleep 4
  vu="aucune ligne pour /$marque_retour"
  journal "{service_name=\"raccourcisseur\"} |= \"$marque_retour\"" "$debut_essai" | grep -q .
}

# La trace est-elle dans Tempo, en erreur, avec une étape SQL en erreur ? trace_en_erreur <identifiant>
trace_en_erreur() {
  grafana tempo "api/traces/$1" > "$dossier/trace.json" 2> /dev/null || { vu="trace $1 absente de Tempo"; return 1; }
  vu="$(jq -r '[.batches[].scopeSpans[].spans[] | "\(.name) (\(.status.code // "sans erreur"))"] | join(", ")' "$dossier/trace.json")"
  jq -e '[.batches[].scopeSpans[].spans[] | select(.status.code == "STATUS_CODE_ERROR")]
    | any(.kind == "SPAN_KIND_SERVER") and any(.name | startswith("PDO"))' "$dossier/trace.json" > /dev/null
}

# Le journal de Symfony de cette trace, par le lien « trace vers journaux » de Grafana. journal_de_la_trace <identifiant>
journal_de_la_trace() {
  requete="$(sed -n "s/^ *query: '\(.*\)'\$/\1/p" observabilite/grafana/sources.yaml | sed "s/[$]*{__trace[.]traceId}/$1/")"
  case "$requete" in
    *"$1"*) ;;
    *) echec "le lien de la trace vers les journaux a changé dans observabilite/grafana/sources.yaml." ;;
  esac
  lignes="$(journal "$requete" "$debut_etape")"
  vu="$(printf '%s' "$lignes" | grep -c .) ligne(s) de journal pour la trace $1, sans l'erreur de Symfony"
  printf '%s\n' "$lignes" | grep -E '"level_name":"(ERROR|CRITICAL)"' | grep -q 'SQLSTATE'
}

# Une trace ou une ligne de journal peut se perdre en route (envoi abandonné à 0,2 seconde, UDP) : chaque départ donne donc plusieurs identifiants
# possibles dans $candidats, relus à chaque essai, et il suffit que l'un d'eux mène jusqu'à la cause.

# La réponse que reçoit un visiteur : une nouvelle visite à chaque essai.
candidats=""
candidats_de_la_reponse() {
  visite "/$code_lien"
  [ "$statut" = 500 ] || { vu="une réponse $statut au lieu de 500"; return 1; }
  [ -n "$identifiant" ] || { vu="une réponse sans X-Trace-Id"; return 1; }
  candidats="$identifiant $candidats"
  # Le temps que le journal arrive (2 à 3 secondes, mesuré).
  sleep 3
}

# Ce qu'on lit dans le panneau « Dernières erreurs » : les erreurs de Symfony, et l'identifiant de leur ligne, celui sur lequel on clique.
candidats_du_journal() {
  requete="$(expression 'Dernières erreurs (journaux)' A)" || exit 1
  grafana loki loki/api/v1/query_range "query=$requete" "start=${debut_etape}000000000" limit=100 > "$dossier/erreurs.json" || return 1
  vu="$(jq -r '[.data.result[].values[]] | length' "$dossier/erreurs.json") ligne(s) dans le panneau, aucune erreur de Symfony avec son trace_id"
  candidats="$(jq -r '[.data.result[] | select(any(.values[]; .[1] | contains("\"level_name\""))) | .stream.trace_id // empty] | unique | .[:5] | join(" ")' "$dossier/erreurs.json")"
}

# Les losanges de la courbe « Durée par route » : les traces en erreur. Tempo en retire les zéros du début.
candidats_de_la_courbe() {
  requete="$(expression 'Durée par route (p95)' A)" || exit 1
  grafana prometheus api/v1/query_exemplars "query=$requete" "start=$debut_etape" "end=$(($(date +%s) + 5))" > "$dossier/points.json" || return 1
  vu="$(jq -r '[.data[].exemplars[]] | length' "$dossier/points.json") point(s) sur la courbe, aucun pour une redirection en erreur"
  candidats=""
  for point in $(jq -r '[.data[] | select(.seriesLabels.span_name == "GET app_redirect" and .seriesLabels.status_code == "STATUS_CODE_ERROR") | .exemplars[].labels.traceID] | unique | .[:5] | .[]' "$dossier/points.json"); do
    candidats="$candidats $(printf '%32s' "$point" | tr ' ' 0)"
  done
}

# Le panneau « Dernières erreurs » affiche-t-il une ligne avec ce texte ? erreur_affichee <texte>
erreur_affichee() {
  requete="$(expression 'Dernières erreurs (journaux)' A)" || exit 1
  lignes="$(journal "$requete" "$debut_etape")"
  vu="$(printf '%s' "$lignes" | grep -c .) ligne(s) dans le panneau, aucune avec « $1 »"
  printf '%s\n' "$lignes" | grep -q -F "$1"
}

piste_complete() {
  "$1" || return 1
  for candidat in $candidats; do
    trace_en_erreur "$candidat" || continue
    etapes_de_la_trace="$vu"
    journal_de_la_trace "$candidat" && return 0
  done
  return 1
}

# De ce qu'une personne a sous les yeux à la cause de la panne. remonter <point de départ> <fonction qui pose $candidats>
remonter() {
  candidats=""
  attendre "$1 : la trace en erreur, son étape SQL en erreur, puis le journal de l'erreur dans Loki par trace_id" piste_complete "$2"
  echo "     $etapes_de_la_trace"
}

demarrage_du_site() {
  docker inspect -f '{{.State.StartedAt}} {{.RestartCount}} {{.Id}}' "$(dc ps -q app)"
}

# Le site est revenu seul : le même conteneur, jamais relancé depuis la préparation.
meme_site() {
  [ "$(demarrage_du_site)" = "$demarrage" ] || echec "le site a été redémarré" "avant : $demarrage" "après : $(demarrage_du_site)"
  echo "OK : le site n'a pas été redémarré"
}

# ============================================================================================================
echo "== Préparation (image : $image) =="
debut=$SECONDS
docker image inspect "$image" > /dev/null 2>&1 || echec "l'image « $image » n'existe pas : construisez-la (docker build -t $image .)."
# Chaque panneau dont le script se sert existe, avec des variables connues : à vérifier avant d'attendre des conteneurs.
while IFS='|' read -r titre lettre; do
  expression "$titre" "$lettre" > /dev/null || exit 1
done << 'FIN'
Requêtes/s|A
% d'erreurs 5xx|A
Temps de réponse p50, p95|A
Temps de réponse p50, p95|B
Workers occupés / total|A
Workers occupés / total|B
File d'attente|A
Plantages de workers|A
Durée par route (p95)|A
Dernières erreurs (journaux)|A
Requêtes lentes (traces)|A
FIN
APP_PORT="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
GRAFANA_PORT="$APP_PORT"
while [ "$GRAFANA_PORT" = "$APP_PORT" ]; do
  GRAFANA_PORT="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
done
SYSLOG_PORT="$(port_udp_libre)" || echec "aucun port UDP libre entre 18000 et 18999."
APP_SECRET="$(aleatoire 32)"
POSTGRES_PASSWORD="$(aleatoire 12)"
MEMBER_PASSWORD="$(aleatoire 12)"
FRANKENPHP_CONFIG="worker ./public/index.php $workers"
# Le proxy de confiance fait de l'adresse envoyée dans X-Forwarded-For celle du visiteur, pour Symfony aussi : le cas le plus exposé.
SYMFONY_TRUSTED_PROXIES=private_ranges
export IMAGE="$image" APP_PORT GRAFANA_PORT SYSLOG_PORT APP_SECRET POSTGRES_PASSWORD FRANKENPHP_CONFIG SYMFONY_TRUSTED_PROXIES
unset PROD_DATABASE_URL SITE_URL
site="http://127.0.0.1:$APP_PORT"
grafana="http://127.0.0.1:$GRAFANA_PORT"
debut_essai="$(date +%s)"
envoi_impossible='Envoi des traces impossible'

# Le visiteur : chaque donnée porte une valeur tirée au hasard, qu'aucune autre donnée ne contient. Étape 7.
marque_navigateur="navigateur$(aleatoire 6)"
marque_referer="referer$(aleatoire 6)"
marque_cookie="cookie$(aleatoire 6)"
marque_requete="requete$(aleatoire 6)"
marque_email="email$(aleatoire 6)"
marque_destination="destination$(aleatoire 6)"
marque_temoin="temoin$(aleatoire 6)"
ip_visiteur=203.0.113.77
email="$marque_email@example.com"
curl_options=(--user-agent "$marque_navigateur" --referer "https://$marque_referer.example/" --header "X-Forwarded-For: $ip_visiteur")
# Sans compte, le visiteur a son propre cookie (avec une session, curl gère les siens).
visiteur=(--cookie "marque=$marque_cookie")
fichier_traces="$dossier/identifiants"
: > "$fichier_traces"

demarre=oui
borne 300 dc up -d --wait > "$dossier/up" 2>&1 || { code_borne=$?; tail -n 20 "$dossier/up" >&2; apres_borne "$code_borne" "docker compose up" 300; echec "docker compose up a échoué (code $code_borne)."; }
echo "OK : le site et les six outils sont sains (en $((SECONDS - debut)) s)"
sortie="$(dc exec -T -e "MEMBER_PASSWORD=$MEMBER_PASSWORD" app php bin/console app:member:create "$email" Pannes --no-interaction 2>&1)" \
  || echec "app:member:create a échoué" "$sortie"
connecter "$dossier/session" "$email" "$MEMBER_PASSWORD"
verifier "connexion du membre" 302 "$statut"
get "$dossier/session" /liens
cible="https://example.org/$marque_destination"
post "$dossier/session" /liens "link[target]=$cible" "link[_token]=$(champ 'link[_token]')"
verifier "création du lien" 302 "$statut"
code_lien="$(sql "SELECT code FROM link WHERE target = '$cible'")"
[ -n "$code_lien" ] || echec "le lien créé est introuvable dans la base."
visite "/$code_lien"
verifier "la redirection" 302 "$statut"
[ -n "$identifiant" ] || echec "la réponse n'a pas d'en-tête X-Trace-Id : les traces ne sont pas actives."
demarrage="$(demarrage_du_site)"
fin_phase "préparation" "$debut"

# ---------------------------------------------------------------------------------------------------------- 1
if etape_jouee 1; then
  echo "== 1. Au repos =="
  debut=$SECONDS
  # Grafana affiche-t-il bien ce que le script lit ? Les mêmes panneaux et les mêmes requêtes, relus par son API.
  resume='[.panels[] | [.id, .title, [.targets[] | [.refId, .expr // .query]]]]'
  curl --silent --show-error --fail --max-time 15 "$grafana/api/dashboards/uid/exploitation" | jq -c ".dashboard | $resume" > "$dossier/servi"
  jq -c "$resume" "$tableau" > "$dossier/depot"
  cmp -s "$dossier/depot" "$dossier/servi" || echec "les panneaux servis par Grafana ne sont pas ceux de $tableau." "$(diff "$dossier/depot" "$dossier/servi" | cut -c1-600)"
  echo "OK : les $(jq '.panels | length' "$tableau") panneaux servis par Grafana sont ceux du dépôt"
  attendre "« Requêtes/s » supérieur à 0" panneau_depasse 'Requêtes/s' A "$debut_essai" 0
  attendre "« Temps de réponse p50, p95 » : p50 supérieur à 0" panneau_depasse 'Temps de réponse p50, p95' A "$debut_essai" 0
  attendre "« Temps de réponse p50, p95 » : p95 supérieur à 0" panneau_depasse 'Temps de réponse p50, p95' B "$debut_essai" 0
  attendre "« Durée par route (p95) » supérieure à 0 pour le contrôle de santé" route_mesuree 'GET app_health_alive' "$debut_essai"
  attendre "« Workers occupés / total » : un total de $workers" panneau_vaut 'Workers occupés / total' B "$workers"
  # Un 0 ne prouve pas ces trois panneaux, seulement qu'ils sont calmes : les étapes 3 et 5 les font monter.
  for panneau in "% d'erreurs 5xx" "File d'attente" 'Plantages de workers'; do
    valeur_max="$(maximum "$panneau" A "$debut_essai")" || exit 1
    verifier "« $panneau » : rien au repos (le panneau est prouvé par une panne, étape 3 ou 5)" 0 "$valeur_max"
  done
  fin_phase "1 au repos" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 2
if etape_jouee 2; then
  echo "== 2. 200 codes inconnus =="
  debut=$SECONDS
  debut_etape="$(date +%s)"
  deja="$(grafana prometheus api/v1/query 'query=sum(caddy_http_request_duration_seconds_count{handler="php", code="404"}) or vector(0)' | jq -r '.data.result[0].value[1]')"
  # Des codes possibles (7 caractères de l'alphabet des liens), tous différents.
  awk 'BEGIN { srand(); a = "23456789abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ"
    while (n < 200) { code = ""; for (i = 0; i < 7; i++) code = code substr(a, int(rand() * length(a)) + 1, 1); if (!(code in vus)) { vus[code]; print code; n++ } } }' > "$dossier/codes"
  xargs -P 8 -I{} curl --silent --max-time 10 "${curl_options[@]}" "${visiteur[@]}" --output /dev/null --write-out '%{http_code}\n' "$site/{}" < "$dossier/codes" > "$dossier/inconnus"
  verifier "200 codes au hasard : réponses 404" 200 "$(grep -c '^404$' "$dossier/inconnus")"
  attendre "les 200 réponses 404 dans les mesures" reponses_mesurees 404 "$((deja + 200))"
  attendre "ces requêtes dans le panneau du débit" panneau_depasse 'Requêtes/s' A "$debut_etape" 2
  valeur_max="$(maximum "% d'erreurs 5xx" A "$debut_etape")" || exit 1
  verifier "taux d'erreur, la plus haute valeur pendant ces 404" 0 "$valeur_max"
  fin_phase "2 codes inconnus" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 3
if etape_jouee 3; then
  echo "== 3. Base arrêtée : de l'erreur à sa cause =="
  debut=$SECONDS
  debut_etape="$(date +%s)"
  dc stop database > /dev/null 2>&1 || echec "docker compose stop database a échoué."
  redirections 40 arretee
  verifier "base arrêtée : redirections en 500 sur 40" 40 "$(grep -c '^500 ' "$dossier/arretee")"
  attendre "« % d'erreurs 5xx » supérieur à 0" panneau_depasse "% d'erreurs 5xx" A "$debut_etape" 0
  echo "     au plus haut : $(awk -v v="$vu" 'BEGIN { printf "%d", v * 100 }') %"
  remonter "depuis l'en-tête X-Trace-Id d'une réponse 500" candidats_de_la_reponse
  remonter "depuis le panneau « Dernières erreurs (journaux) »" candidats_du_journal
  remonter "depuis un point de « Durée par route (p95) »" candidats_de_la_courbe
  attendre "« Dernières erreurs (journaux) » : l'erreur vue par Caddy" erreur_affichee '"logger":"http.log.access"'
  dc start database > /dev/null 2>&1 || echec "docker compose start database a échoué."
  attendre_base 60
  fin_phase "3 base arrêtée" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 4
if etape_jouee 4; then
  echo "== 4. Base redémarrée sous des workers connectés =="
  debut=$SECONDS
  # Chaque worker ouvre sa connexion : c'est elle que le redémarrage de la base va tuer.
  redirections 80 chauffe
  connexions="$(connexions_du_site)"
  [ "$connexions" -ge 2 ] || echec "les workers n'ont pas ouvert de connexions à la base : l'essai ne prouverait rien" "connexions : $connexions"
  dc restart database > "$dossier/restart" 2>&1 || { cat "$dossier/restart" >&2; echec "docker compose restart database a échoué."; }
  attendre_base 60
  verifier "les $connexions connexions des workers sont mortes : connexions ouvertes avant l'essai" 0 "$(connexions_du_site)"
  redirections 60 apres
  verifier "base redémarrée : redirections en 302 sur 60" 60 "$(grep -c '^302 ' "$dossier/apres")"
  meme_site
  attendre "le taux d'erreur revenu à 0" panneau_vaut "% d'erreurs 5xx" A 0
  fin_phase "4 base redémarrée" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 5
if etape_jouee 5; then
  echo "== 5. Base figée =="
  debut=$SECONDS
  # La base est redémarrée juste avant : les workers doivent ouvrir une connexion, et PHP abandonne une ouverture au bout de 30 secondes, base
  # toujours figée. Le worker est alors arrêté par PHP, puis relancé : un plantage à coup sûr. Une connexion déjà ouverte attendrait la base.
  dc restart database > "$dossier/restart" 2>&1 || { cat "$dossier/restart" >&2; echec "docker compose restart database a échoué."; }
  attendre_base 60
  verifier "connexions des workers ouvertes avant le gel" 0 "$(connexions_du_site)"
  debut_etape="$(date +%s)"
  dc pause database > /dev/null 2>&1 || echec "docker compose pause database a échoué."
  # Douze visiteurs à la fois, trois vagues : quatre tiennent les workers, les autres attendent cinq secondes puis reçoivent une 503.
  : > "$dossier/figee"
  for vague in 1 2 3; do
    seq 1 12 | xargs -P 12 -I{} curl --silent --max-time 6 "${curl_options[@]}" "${visiteur[@]}" --output /dev/null --write-out '%{http_code}\n' "$site/$code_lien?q=$marque_requete" >> "$dossier/figee"
  done
  verifier "base figée : redirections réussies sur 36" 0 "$(grep -c '^302$' "$dossier/figee")"
  [ "$(grep -c '^503$' "$dossier/figee")" -ge 8 ] || echec "base figée : la file d'attente n'a pas répondu 503" "$(sort "$dossier/figee" | uniq -c)"
  echo "OK : base figée : $(grep -c '^503$' "$dossier/figee") réponses 503 (file d'attente), $(grep -c '^000$' "$dossier/figee") visiteurs sans réponse au bout de 6 secondes"
  attendre "« Workers occupés / total » : $workers occupés sur $workers" panneau_vaut 'Workers occupés / total' A "$workers"
  attendre "« File d'attente » supérieure à 0" panneau_depasse "File d'attente" A "$debut_etape" 0
  echo "     au plus haut : $vu"
  attendre "« % d'erreurs 5xx » supérieur à 0" panneau_depasse "% d'erreurs 5xx" A "$debut_etape" 0
  attendre "« Plantages de workers » supérieur à 0, base encore figée" panneau_depasse 'Plantages de workers' A "$debut_etape" 0
  # Quatre visiteurs sur les workers relancés : la base est rendue deux secondes plus tard, ils ont leur redirection, lente.
  seq 1 "$workers" | xargs -P "$workers" -I{} curl --silent --max-time 15 "${curl_options[@]}" "${visiteur[@]}" --output /dev/null \
    --dump-header "$dossier/lente-{}" --write-out '%{http_code}\n' "$site/$code_lien?q=$marque_requete" > "$dossier/lentes" &
  lentes=$!
  sleep 2
  dc unpause database > /dev/null 2>&1 || echec "docker compose unpause database a échoué."
  wait "$lentes"
  verifier "base rendue : redirections lentes en 302 sur $workers" "$workers" "$(grep -c '^302$' "$dossier/lentes")"
  cat "$dossier"/lente-* | tr -d '\r' | awk 'tolower($1) == "x-trace-id:" { print $2 }' > "$dossier/traces-lentes"
  cat "$dossier/traces-lentes" >> "$fichier_traces"
  attendre "« Requêtes lentes (traces) » : l'une de ces redirections, avec plus d'une seconde" requete_lente_visible "$dossier/traces-lentes" 1000
  echo "     durée affichée : $duree ms"
  attendre "les workers libérés" panneau_vaut 'Workers occupés / total' A 0
  attendre "la file d'attente vide" panneau_vaut "File d'attente" A 0
  redirections 20 retour
  verifier "base rendue : redirections en 302 sur 20" 20 "$(grep -c '^302 ' "$dossier/retour")"
  meme_site
  attendre "le taux d'erreur revenu à 0" panneau_vaut "% d'erreurs 5xx" A 0
  fin_phase "5 base figée" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 6
if etape_jouee 6; then
  echo "== 6. Collecte des traces en panne =="
  debut=$SECONDS
  debut_etape="$(date +%s)"
  attendre "les traces dans Tempo avant la panne" traces_revenues
  dc stop alloy > /dev/null 2>&1 || echec "docker compose stop alloy a échoué."
  redirections_rapides "Alloy arrêté" dc logs --no-color --no-log-prefix app

  # Alloy arrêté et DNS muet, ce qui arrive hors ligne : le nom « alloy » n'existe plus, et le DNS interrogé (192.0.2.1, adresse réservée à la
  # documentation) ne répond jamais. Un second conteneur du site, avec les mêmes variables, car le DNS se choisit au démarrage.
  docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$(dc ps -q app)" > "$dossier/env-muet" || echec "docker inspect du site a échoué."
  port_muet="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
  docker run -d --name "$prefixe_run-muet" --label "$etiquette_run" --network "${projet}_default" --env-file "$dossier/env-muet" --dns 192.0.2.1 \
    -p "127.0.0.1:$port_muet:8080" "$image" > "$dossier/muet" 2>&1 || { cat "$dossier/muet" >&2; echec "le conteneur au DNS muet n'a pas démarré."; }
  site_principal="$site"
  site="http://127.0.0.1:$port_muet"
  attendre "la réponse du conteneur au DNS muet" curl --silent --fail --max-time 10 --output /dev/null "$site/sante/vivant"
  borne 2 docker exec "$prefixe_run-muet" getent hosts alloy > /dev/null 2>&1
  verifier "le contrôle : dans ce conteneur, chercher le nom « alloy » ne finit pas en 2 secondes (code de « borne »)" 124 "$?"
  redirections_rapides "DNS muet" docker logs "$prefixe_run-muet"
  docker rm -f "$prefixe_run-muet" > /dev/null 2>&1
  site="$site_principal"

  dc start alloy > /dev/null 2>&1 || echec "docker compose start alloy a échoué."
  # Chaque worker attend 30 secondes avant de renvoyer ses traces. Il faut l'attendre : pendant cette pause, Alloy figé ne coûterait rien.
  attendre "les traces revenues après l'arrêt d'Alloy" traces_revenues
  # Les journaux aussi. Docker les envoie en UDP depuis un même port, sans pause (le contrôle de santé suffit). Docker Desktop garde parfois
  # pour ce port une route qui ne mène plus à Alloy, apprise pendant l'arrêt : les journaux ne reviennent alors qu'en recréant le site.
  # Ce défaut n'est admis que là, et le remède est vérifié. « docker compose logs » n'est pas touché.
  delai=60
  bureau="$(docker info --format '{{.OperatingSystem}}')"
  [ "$bureau" != "Docker Desktop" ] || delai=15
  fin=$((SECONDS + delai))
  until journal_revenu; do
    if [ "$SECONDS" -ge "$fin" ]; then
      [ "$bureau" = "Docker Desktop" ] || echec "après $delai secondes, il manque : les journaux dans Loki après le retour d'Alloy"
      echo "LIMITE CONNUE (Docker Desktop) : les journaux ne reviennent pas après l'arrêt d'Alloy ; le site est recréé, c'est le remède."
      borne 120 dc up -d --wait --force-recreate app > "$dossier/up" 2>&1 || { cat "$dossier/up" >&2; echec "le site n'a pas pu être recréé."; }
      demarrage="$(demarrage_du_site)"
      attendre "les journaux dans Loki, une fois le site recréé" journal_revenu
      break
    fi
    sleep 1
  done
  echo "OK : les journaux arrivent de nouveau dans Loki"
  dc pause alloy > /dev/null 2>&1 || echec "docker compose pause alloy a échoué."
  redirections_rapides "Alloy figé" dc logs --no-color --no-log-prefix app
  dc unpause alloy > /dev/null 2>&1 || echec "docker compose unpause alloy a échoué."
  attendre "les traces revenues après le gel d'Alloy" traces_revenues
  meme_site
  attendre "les journaux revenus dans Loki après le gel d'Alloy" journal_revenu
  # La troisième sorte d'erreurs du panneau, avec celles de Symfony (étape 3) et de Caddy : les envois abandonnés au début du gel. Leurs lignes ont
  # attendu Alloy dans la mémoire du noyau.
  attendre "« Dernières erreurs (journaux) » : un envoi de traces impossible" erreur_affichee "$envoi_impossible"
  fin_phase "6 collecte en panne" "$debut"
fi

# ---------------------------------------------------------------------------------------------------------- 7
if etape_jouee 7; then
  echo "== 7. Rien du visiteur dans Loki ni dans Tempo =="
  debut=$SECONDS
  # Le parcours complet d'un visiteur et d'un membre, avec toutes les données repérables. Le témoin est dans les mêmes visites qu'elles : une valeur
  # écrite dans l'adresse demandée, que le journal et la trace gardent. Il est cherché comme les autres.
  parcours() {
    visite "/$code_lien?q=$marque_requete"
    visite "/$marque_temoin?q=$marque_requete"
    [ "$statut" = 404 ] || echec "le témoin : une adresse inconnue" "attendu : 404" "reçu    : $statut"
    # Une connexion refusée avec le même email : le mauvais mot de passe, ou la limite de cinq essais si le parcours est refait.
    connecter "$dossier/refusee" "$email" mauvais-mot-de-passe
    grep -q -e 'Identifiants invalides' -e 'Trop de tentatives' "$dossier/corps" || echec "la connexion avec un mauvais mot de passe n'a pas été refusée."
    get "$dossier/session" /liens
    post "$dossier/session" /liens "link[target]=$cible" "link[_token]=$(champ 'link[_token]')"
    verifier "le membre crée un lien" 302 "$statut"
    get "$dossier/session" "/liens/$code_lien/statistiques"
    get "$dossier/session" "/liens?page=99"
  }

  # Un parcours dont CHAQUE réponse a sa trace dans Tempo et ses lignes dans Loki : ce qui suit examine donc bien les visites qui portent les
  # données. Une trace ou une ligne peut se perdre en route ; dans ce cas, un nouveau parcours est fait.
  parcours_recu() {
    tous="$fichier_traces"
    fichier_traces="$dossier/parcours"
    : > "$fichier_traces"
    parcours
    fichier_traces="$tous"
    cat "$dossier/parcours" >> "$tous"
    reponses="$(wc -l < "$dossier/parcours" | tr -d ' ')"
    [ "$reponses" -ge 9 ] || { vu="$reponses réponses avec X-Trace-Id, 9 attendues"; return 1; }
    motif="$(tr '\n' '|' < "$dossier/parcours" | sed 's/|$//')"
    for _ in 1 2 3 4; do
      sleep 2
      dans_tempo="$(traces_presentes "$dossier/parcours")"
      dans_loki="$(grafana loki loki/api/v1/query "query=count(sum by (trace_id) (count_over_time({service_name=\"raccourcisseur\"} | trace_id=~\"$motif\" [5m])))" | jq -r '.data.result[0].value[1] // 0')"
      vu="$dans_tempo traces dans Tempo et $dans_loki dans Loki, pour $reponses réponses"
      [ "$dans_tempo" != "$reponses" ] || [ "$dans_loki" != "$reponses" ] || return 0
    done
    return 1
  }
  attendre "un parcours complet retrouvé, réponse par réponse, dans Tempo et dans Loki" parcours_recu
  echo "     $vu"
  cookie_session="$(awk '$6 == "PHPSESSID" { print $7 }' "$dossier/session")"
  [ -n "$cookie_session" ] || echec "le cookie de session du membre est introuvable."

  # chercher_loki <texte> : le nombre de lignes de journal qui le contiennent, majuscules ou non, depuis le début de l'essai.
  chercher_loki() {
    grafana loki loki/api/v1/query "query=sum(count_over_time({service_name=\"raccourcisseur\"} |~ \"(?i)$1\" [$(($(date +%s) - debut_essai + 10))s]))" \
      > "$dossier/compte.json" || { echo "aucune réponse de Loki"; return; }
    jq -r '.data.result[0].value[1] // "0"' "$dossier/compte.json"
  }
  temoin_dans_loki() {
    vu="$(chercher_loki "$marque_temoin") ligne"
    [ "${vu%% *}" -ge 1 ] 2> /dev/null
  }
  attendre "le témoin trouvé dans Loki" temoin_dans_loki

  # Toutes les traces de l'essai, entières : celles que Tempo connaît, et celles que le visiteur a reçues (dont le dernier parcours, complet).
  traces_connues() {
    grafana tempo api/search 'q={}' limit=5000 "start=$debut_essai" "end=$(($(date +%s) + 5))" | jq -r '.traces // [] | .[].traceID' > "$dossier/toutes" || return 1
    vu="$(wc -l < "$dossier/toutes" | tr -d ' ') trace(s)"
    [ "${vu%% *}" -ge "$reponses" ]
  }
  attendre "la liste des traces de Tempo" traces_connues
  connues="$(wc -l < "$dossier/toutes" | tr -d ' ')"
  [ "$connues" -lt 5000 ] || echec "la recherche de Tempo est pleine (5000 traces) : des traces ne seraient pas lues."
  grep . "$dossier/identifiants" >> "$dossier/toutes"
  sort -u "$dossier/toutes" | awk -v base="$grafana/api/datasources/proxy/uid/tempo/api/traces/" '{ print "url = \"" base $1 "\"" }' > "$dossier/lectures"
  curl --silent --max-time 60 --header 'Accept: application/json' --config "$dossier/lectures" > "$dossier/traces"
  lues="$(jq -s '[.[] | select(.batches)] | length' "$dossier/traces" 2> /dev/null)"
  [ "${lues:-0}" -ge "$connues" ] || echec "des traces n'ont pas été lues" "connues : $connues" "lues    : ${lues:-0}"
  verifier_contient "le témoin dans les $lues traces lues" "$marque_temoin" "$(grep -o "$marque_temoin" "$dossier/traces" | head -n 1)"

  # L'adresse que voit le site quand personne ne la remplace : la passerelle du réseau de Docker.
  passerelle="$(docker inspect -f "{{(index .NetworkSettings.Networks \"${projet}_default\").Gateway}}" "$(dc ps -q app)")"
  [ -n "$passerelle" ] || echec "l'adresse de la passerelle Docker est introuvable."
  while IFS='|' read -r nom valeur; do
    # Une adresse IP : ses points sont de vrais points, et 172.18.0.1 n'est pas 172.18.0.10.
    motif="$(printf '%s' "$valeur" | sed 's/[.]/[.]/g')"
    case "$nom" in adresse*) motif="$motif([^0-9]|\$)" ;; esac
    verifier "$nom : lignes dans Loki" 0 "$(chercher_loki "$motif")"
    verifier "$nom : occurrences dans Tempo" 0 "$(grep -o -i -E "$motif" "$dossier/traces" | wc -l | tr -d ' ')"
  done << FIN
adresse IP du visiteur|$ip_visiteur
adresse IP de la connexion|$passerelle
navigateur|$marque_navigateur
email|$marque_email
destination|$marque_destination
cookie|$marque_cookie
cookie de session|$cookie_session
Referer|$marque_referer
chaîne de requête|$marque_requete
mot de passe|$MEMBER_PASSWORD
FIN
  # Un second témoin, après les recherches : Loki répondait encore.
  verifier "le témoin est toujours trouvé dans Loki" oui "$(temoin_dans_loki && echo oui || echo non)"
  fin_phase "7 vie privée" "$debut"
fi

afficher_durees
echo "TOUT EST OK : l'image $image a passé les $nombre_etapes étapes jouées ($etapes)."
