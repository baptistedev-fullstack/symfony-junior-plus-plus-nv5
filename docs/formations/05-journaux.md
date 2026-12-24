# 5. Les journaux

## Le besoin

Les mesures disent : « 30 % d'erreurs depuis 14 h 05 ». Elles ne disent pas **pourquoi**. La raison est dans un message : « le serveur de base est introuvable », « mot de passe refusé ».

Un **journal** (log en anglais) est une suite de lignes datées, écrites par le programme quand il se passe quelque chose.

## Une ligne, un objet JSON

Un message écrit pour un humain (« Erreur sur /abc le 23/12 ») se lit bien et se cherche mal. Le site écrit donc du **JSON** : chaque information a un nom. Demandez une page qui n'existe pas, puis lisez les deux dernières lignes :

```bash
curl -s -o /dev/null http://127.0.0.1:8080/page-inconnue
docker compose logs --no-log-prefix --tail 2 app
```

Il y en a deux, car deux programmes écrivent :

| Qui | Ce qu'il écrit | Extrait |
|---|---|---|
| Caddy | Une ligne par requête : le **journal d'accès** | `"uri":"/page-inconnue"`, `"status":404`, `"duration":0.021` |
| Symfony, par **Monolog** | Ce que le code signale | `"message":"Uncaught PHP Exception…"`, `"level_name":"WARNING"` |

Tout part sur la **sortie d'erreur** du programme, jamais dans un fichier. Un fichier dans un conteneur en lecture seule est impossible, et disparaîtrait avec lui. C'est Docker qui reçoit les lignes et décide où elles vont.

## Le niveau : ce qui mérite d'être lu

Chaque ligne a un niveau. Le réglage de production, dans [monolog.yaml](../../config/packages/monolog.yaml), garde ce qui est au moins `warning` (avertissement).

**Nouveau en Symfony 8.2 : une erreur 4xx est notée `warning`, et non plus `error`.** Une adresse inconnue n'est pas une panne du site. Avant, chaque robot remplissait le journal des erreurs, et les vraies s'y noyaient. Le panneau « Dernières erreurs (journaux) » montre les lignes de Symfony à partir de `ERROR`, les erreurs de Caddy et les envois de traces impossibles. Les 404 n'y sont pas.

Un piège rencontré ici : exclure un canal trop bavard. Le cache écrivait un avertissement à chaque page. Il avait d'abord été coupé du journal, ce qui cachait aussi les vraies pannes du cache, dont celle de [la fiche 2](02-configurer-par-l-environnement.md#une-nouveauté-essayée-puis-écartée). La bonne correction était de supprimer la **cause** des avertissements, pas les avertissements.

## L'identifiant qui relie tout

À chaque requête tracée, un identifiant est tiré au hasard : le `trace_id`. Il est à trois endroits :

- dans la réponse, par l'en-tête `X-Trace-Id` ([TraceIdHeaderListener](../../src/Telemetry/TraceIdHeaderListener.php)) ;
- dans les lignes de Symfony, au champ `trace_id` ([TraceIdProcessor](../../src/Telemetry/TraceIdProcessor.php)) ;
- dans la ligne de Caddy, qui recopie les en-têtes de la réponse.

```bash
curl -s -o /dev/null -D - http://127.0.0.1:8080/page-inconnue | grep -i x-trace-id
```

Avec cet identifiant, on retrouve toutes les lignes d'**une** requête parmi des milliers. Dans Grafana, un clic suffit : la ligne de journal ouvre sa trace, et la trace ouvre ses lignes.

## Le chemin jusqu'à Grafana

```text
site → sortie d'erreur → Docker → syslog (UDP) → Alloy → Loki → Grafana
```

- **syslog** est un vieux protocole d'envoi de journaux, que Docker sait parler.
- **Alloy** reçoit les lignes, y lit le `trace_id` et les range.
- **Loki** les garde 24 heures et répond aux recherches.

`docker compose logs app` marche toujours : Docker garde aussi sa copie.

Pourquoi ne pas laisser Alloy lire les journaux directement dans Docker ? C'est l'usage courant, et c'est dangereux : voir [la fiche 7](07-surveiller-sans-casser.md#pourquoi-pas-le-socket-de-docker).

Trois détails dans [config.alloy](../../observabilite/config.alloy) :

- **Les longues lignes.** Docker coupe une ligne tous les 16 Kio. Or le `trace_id` est à la fin. Alloy recolle les morceaux avant de le chercher.
- **Une étiquette, une seule.** Loki range les lignes par étiquettes. Mettre le `trace_id` en étiquette créerait un rangement par requête, et l'étoufferait. Il est gardé à côté, dans les métadonnées de la ligne.
- **UDP n'attend pas de réponse.** Le site n'est donc jamais ralenti par Alloy. En échange, une ligne peut se perdre, et celles écrites pendant un arrêt d'Alloy manqueront dans Loki.

## Ce qu'on n'écrit jamais

Un journal est copié, gardé, lu par beaucoup de monde. Tout ce qu'on y met devient difficile à protéger. Le site n'y écrit **rien qui vienne du visiteur**, sauf l'adresse demandée :

| Jamais | Où c'est retiré |
|---|---|
| Adresse IP, navigateur, cookies, tous les en-têtes reçus | [docker/Caddyfile](../../docker/Caddyfile), filtre du journal |
| Ce qui suit « ? » dans l'adresse | le même filtre |
| La destination du lien (en-tête `Location`) | le même filtre |
| Le `Referer`, la page d'où vient le visiteur | Caddy le retire **avant** PHP, car Symfony le recopie dans le message d'une 404 |
| L'email d'un membre | Monolog ne garde du canal `security` que les erreurs, qui n'en contiennent pas |
| Un mot de passe, la valeur d'un réglage fautif | [docker/verifier-environnement.php](../../docker/verifier-environnement.php) ne les répète pas |

Le `Referer` montre que ces fuites sont indirectes : personne n'avait demandé à l'écrire. D'où une preuve automatique. La dernière étape de [tests/verifier-pannes.sh](../../tests/verifier-pannes.sh) envoie un visiteur aux données reconnaissables (un navigateur, un email, un cookie tirés au hasard), puis cherche chacune dans Loki et dans Tempo. Elle cherche aussi un **témoin**, qui doit s'y trouver : sinon, « rien trouvé » pourrait vouloir dire « rien cherché ».

Le nom du serveur de base, lui, peut apparaître dans un message d'erreur. Ce n'est pas une donnée de visiteur, et c'est utile pour réparer.

## Où le voir

| Ce que vous cherchez | Où |
|---|---|
| Ce que Symfony écrit, et à partir de quel niveau | [config/packages/monolog.yaml](../../config/packages/monolog.yaml) |
| Le journal d'accès et ses filtres | [docker/Caddyfile](../../docker/Caddyfile) |
| L'envoi en syslog | [compose.observabilite.yaml](../../compose.observabilite.yaml) |
| La réception, les longues lignes, l'identifiant | [observabilite/config.alloy](../../observabilite/config.alloy) |

## À retenir

- Du JSON sur la sortie d'erreur, jamais un fichier dans le conteneur.
- Un identifiant par requête, dans la réponse, le journal et la trace.
- Une 404 n'est pas une panne : `warning`, depuis Symfony 8.2.
- Ce qui n'est pas écrit ne peut pas fuir. Prouvez-le avec un témoin.
