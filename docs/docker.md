# Docker

## Les quatre fichiers Compose

| Fichier | Projet | Rôle |
|---|---|---|
| [compose.yaml](../compose.yaml) | `junior-plus-plus-nv5` | Le développement : la base, et l'image de test |
| [compose.override.yaml](../compose.override.yaml) | le même | Lu en plus, tout seul : publie la base sur un port libre de `127.0.0.1` |
| [compose.prod.yaml](../compose.prod.yaml) | `junior-plus-plus-nv5-prod` | La production : la base, la migration, le site |
| [compose.observabilite.yaml](../compose.observabilite.yaml) | le même | Par-dessus la production : les outils de surveillance |

Les deux projets ont des noms différents, donc des volumes différents : vider la base de développement ne touche pas l'autre. Le dossier du dépôt peut contenir un `+`, que Compose refuse dans un nom de projet : le nom est donc écrit dans chaque fichier.

Comment les lancer : [exploitation.md](exploitation.md). Comment l'image est faite : [la fiche 1](formations/01-une-image-de-production.md).

## La production

| Service | Image | Rôle | Port publié |
|---|---|---|---|
| `database` | PostgreSQL 16 | La base, dans le volume `database_data` | aucun |
| `migrate` | celle du site | Lance les migrations, puis s'arrête | aucun |
| `app` | celle du site | Le site | `127.0.0.1:8080` |

L'ordre est écrit dans le fichier : `migrate` attend que la base soit `healthy`, `app` attend que `migrate` ait réussi. `app` et `database` se relancent seuls après un arrêt imprévu ; `migrate`, non.

La base est contrôlée **par le réseau** (`pg_isready -h 127.0.0.1`). Pendant sa toute première initialisation, PostgreSQL répond déjà par un fichier local alors que son port est encore fermé : sans cette option, la migration partirait trop tôt.

## Les outils d'observabilité

| Service | Rôle | Données gardées |
|---|---|---|
| `prometheus` | Lit et garde les mesures ([fiche 4](formations/04-mesures.md)) | 24 heures, ou 1 Go |
| `loki` | Garde les journaux ([fiche 5](formations/05-journaux.md)) | 24 heures |
| `tempo` | Garde les traces, calcule les durées par route ([fiche 6](formations/06-traces.md)) | 24 heures |
| `alloy` | Reçoit journaux et traces, les nettoie, les range | rien |
| `sources` | Le gardien : entre Grafana et les trois précédents, ne laisse passer que des lectures ([fiche 7](formations/07-surveiller-sans-casser.md#le-gardien-entre-grafana-et-les-données)) | rien |
| `grafana` | Affiche le tableau de bord, sur `127.0.0.1:3000` | son propre état |

Les six sont en lecture seule, sans `root`, sans capacité, comme le site. Aucun n'a besoin d'Internet une fois son image téléchargée, et aucun n'envoie de statistiques à son éditeur.

Au premier démarrage, Loki et Tempo écrivent quelques lignes de niveau `error` (« empty ring », « no jobs found »). Elles sont sans effet : ils n'ont simplement encore rien à ranger.

### Grafana sans compte

Aucun mot de passe, aucun compte : on arrive, on regarde. C'est acceptable **parce que** le port n'est ouvert que sur `127.0.0.1`, donc à votre machine seule. Ne le publiez pas autrement.

- Le visiteur a le rôle `Viewer` : il lit, et ne change ni les tableaux ni les sources.
- Une option, `GF_USERS_VIEWERS_CAN_EDIT`, lui ouvre la page « Explorer », où s'affichent les traces. Grafana la dit dépréciée : elle sera à revoir à sa prochaine version majeure.
- Grafana refuse tout autre nom que `127.0.0.1`. Sinon, une page web pourrait faire pointer son propre nom vers votre machine et lire vos journaux (c'est le « rebinding DNS »). `http://localhost:3000` renvoie donc vers `http://127.0.0.1:3000`.

## Les réseaux

| Réseau | Qui | Pourquoi |
|---|---|---|
| `default` | Tout le monde, sauf Grafana | Le réseau de la production, que l'observabilité ne modifie pas |
| `grafana` | `grafana` et `sources` | Grafana ne peut joindre aucune donnée sans passer par le gardien |
| `journaux` | `alloy`, seul | Lui donner une adresse fixe |

**Pourquoi une adresse fixe ?** Les journaux sont envoyés par Docker lui-même, et non par un conteneur. Docker ne connaît pas le nom `alloy` : il lui faut une adresse. La première idée était de publier un port sur `127.0.0.1`. Avec Docker Desktop, après un arrêt d'Alloy, tous les journaux suivants se perdaient.

**Pourquoi un réseau à part ?** Fixer une adresse oblige à choisir les adresses du réseau. Le faire sur `default` obligeait Compose à recréer celui de la production : essayé, le site tombait et y restait.

Ce petit réseau utilise `10.213.87.0/29`. Trois limites :

- Si Docker répond « Pool overlaps with other one », ces adresses servent déjà. Choisissez-en d'autres avec `SYSLOG_SUBNET_PREFIX`, par exemple `10.214.88`.
- Si elles servent à un **VPN**, Docker ne le voit pas et ne dit rien : changez-les aussi.
- Docker sans privilèges (« rootless ») n'a pas été essayé.

## Les variables de Compose

À écrire dans `../raccourcisseur.env`. Un test compare ce tableau aux deux fichiers de production.

| Variable | Valeur par défaut | Rôle |
|---|---|---|
| `APP_SECRET` | **obligatoire** | Le secret de Symfony : `openssl rand -hex 32` |
| `POSTGRES_PASSWORD` | **obligatoire** | Le mot de passe de la base : `openssl rand -hex 24` |
| `IMAGE` | `ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv5:latest` | L'image du site |
| `APP_PORT` | `8080` | Le port du site sur `127.0.0.1` |
| `SITE_URL` | `http://127.0.0.1:${APP_PORT:-8080}` | L'adresse publique du site, sans barre finale. Tout autre hôte est refusé, sauf les deux adresses locales |
| `PROD_DATABASE_URL` | `postgresql://app:${POSTGRES_PASSWORD}@database:5432/app?serverVersion=16&charset=utf8` | L'adresse complète de la base, si elle est ailleurs ou si son mot de passe contient un caractère spécial |
| `SYMFONY_TRUSTED_PROXIES` | aucun | L'adresse du proxy, obligatoire si `SITE_URL` est en `https` |
| `FRANKENPHP_CONFIG` | `worker ./public/index.php` | Le mode et le nombre de workers ([fiche 3](formations/03-classique-ou-worker.md#le-réglage)) |
| `GRAFANA_PORT` | `3000` | Le port de Grafana sur `127.0.0.1` |
| `SYSLOG_SUBNET_PREFIX` | `10.213.87` | Les trois premiers nombres du réseau `journaux` |

**Un caractère spécial dans le mot de passe de la base.** `POSTGRES_PASSWORD` est recopié tel quel dans l'adresse. Avec `@`, `%`, `/`, `?` ou `#`, donnez aussi `PROD_DATABASE_URL`, où il est encodé (`%40` pour `@`). Le plus simple est de l'éviter : des lettres et des chiffres suffisent.

**Jamais de `$` dans `../raccourcisseur.env`.** Compose y lit le nom d'une variable : `ab$cd` devient `ab`, avec un simple avertissement (« The "cd" variable is not set »).

**Changer `POSTGRES_PASSWORD` après coup ne marche pas** : PostgreSQL ne le lit qu'à la création de la base. Il faut aussi le changer dans PostgreSQL.

## Les variables du conteneur

Ce que lit le conteneur du site, si vous le lancez sans Compose. [docker/verifier-environnement.php](../docker/verifier-environnement.php) les contrôle au démarrage. Un test compare ce tableau au [Dockerfile](../Dockerfile).

| Variable | Valeur par défaut | Rôle |
|---|---|---|
| `APP_SECRET` | **obligatoire** | 32 octets au moins, et pas une valeur du dépôt |
| `DATABASE_URL` | **obligatoire** | L'adresse de la base. Gardez `serverVersion` à la fin : Doctrine en a besoin |
| `DEFAULT_URI` | **obligatoire** | L'adresse publique du site |
| `SYMFONY_TRUSTED_PROXIES` | aucun | L'adresse du proxy |
| `FRANKENPHP_CONFIG` | `worker ./public/index.php` | Vide : mode classique |
| `APP_ENV` | `prod` | Ne pas changer : l'image ne contient que la production |
| `APP_DEBUG` | `0` | Ne pas changer |
| `APP_SHARE_DIR` | `var/share` | Un dossier que Symfony veut connaître. Ce projet n'y écrit rien |
| `OTEL_PHP_AUTOLOAD_ENABLED` | `false` | `true` pour envoyer des traces ([fiche 6](formations/06-traces.md)) |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | aucun | Où les envoyer : `http://alloy:4318` avec les outils |
| `OTEL_TRACES_EXPORTER` | `protected` | L'envoi qui ne ralentit pas le site ([fiche 7](formations/07-surveiller-sans-casser.md)) |
| `OTEL_TRACES_SAMPLER` | `parentbased_traceidratio` | Comment choisir les requêtes tracées : au hasard, selon la part ci-dessous |
| `OTEL_TRACES_SAMPLER_ARG` | `1` | La part des requêtes tracées, de 0 à 1 |
| `OTEL_PROPAGATORS` | `none` | Ignore un identifiant de trace envoyé par le visiteur |
| `OTEL_METRICS_EXPORTER` | `none` | Les mesures viennent de Caddy, pas de PHP |
| `OTEL_LOGS_EXPORTER` | `none` | Les journaux passent par Docker |
| `OTEL_SERVICE_NAME` | `raccourcisseur` | Le nom du site dans les traces |

## L'hôte est contrôlé

Le site n'écoute que sur votre machine (`127.0.0.1`). On pourrait croire que cela suffit. Non : **votre navigateur est aussi sur votre machine**, et il ouvre des pages venues d'ailleurs.

L'attaque s'appelle le ***DNS rebinding***, ou « changement d'adresse ». Le DNS est l'annuaire qui donne l'adresse d'un nom.

1. Vous ouvrez une page piégée, sur `pirate.example:8080`, le même port que votre site.
2. Son auteur change l'annuaire : `pirate.example` désigne maintenant `127.0.0.1`.
3. Pour le navigateur, rien n'a changé : même nom, donc même site. La page a le droit de lire les réponses.
4. Ces réponses viennent maintenant de votre raccourcisseur.

La protection contre les formulaires d'un autre site n'y voit rien : l'origine annoncée et l'hôte demandé portent le même nom, `pirate.example`.

Le navigateur écrit dans l'en-tête `Host` le nom qu'il croit visiter. [framework.yaml](../config/packages/framework.yaml) n'accepte que celui de `SITE_URL` et les deux adresses locales :

```yaml
trusted_hosts: ['%env(host_pattern:DEFAULT_URI)%', '^127\.0\.0\.1$', '^localhost$']
```

Tout autre nom reçoit une erreur 400. Pour voir la différence :

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/sante/pret
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: pirate.example' http://127.0.0.1:8080/sante/pret
```

La première ligne répond `200`, la seconde `400`.

- **Un site servi sous deux noms** doit déclarer le second dans `config/packages/framework.yaml` : `SITE_URL` n'en porte qu'un.
- **Les fichiers de `public/`, comme les styles, répondent à tous les hôtes.** Caddy les sert sans passer par Symfony. Ils sont publics, il n'y a rien à y lire.

## Derrière un proxy HTTPS

L'image parle HTTP. Sur Internet, un **proxy** (un serveur placé devant) reçoit le HTTPS, puis transmet en HTTP. Il ajoute l'adresse du visiteur dans des en-têtes `X-Forwarded-*`. Symfony ne les croit que si le proxy est déclaré :

```text
SITE_URL=https://court.example
SYMFONY_TRUSTED_PROXIES=172.18.0.1
```

Sans la seconde ligne, le conteneur **refuse de démarrer**. Il aurait sinon marché, avec deux défauts invisibles : tous les visiteurs auraient partagé la même adresse IP, donc la même limite de connexion ; et le cookie de session serait parti sans la marque `Secure`, qui le réserve au HTTPS.

- Donnez l'adresse **que le conteneur voit**. Pour un proxy installé sur la machine, c'est la passerelle du réseau Docker : `docker network inspect junior-plus-plus-nv5-prod_default --format '{{(index .IPAM.Config 0).Gateway}}'`.
- Jamais `0.0.0.0/0` : n'importe qui pourrait alors choisir l'adresse IP qu'il déclare. Le conteneur refuse cette valeur.
- Le proxy doit **remplacer** les en-têtes `X-Forwarded-*` reçus du visiteur, pas les compléter.
- Le proxy doit **transmettre l'en-tête `Host` tel quel** : un autre nom serait refusé par une erreur 400.

**Pourquoi `X-Forwarded-Host` est-il ignoré ?** Certains proxys y écrivent l'hôte d'origine. Si Symfony le croyait, il le contrôlerait à la place de `Host`. Or une page piégée peut écrire cet en-tête elle-même, si le proxy le laisse passer.

Le comportement derrière un proxy est essayé par l'étape 10 de [tests/verifier-image.sh](../tests/verifier-image.sh), avec des en-têtes envoyés par `curl`. La connexion, la création d'un lien et la redirection ont aussi été essayées à la main derrière un vrai proxy HTTPS ; la CI ne rejoue pas cet essai.

## Les en-têtes de protection

Le [Caddyfile](../docker/Caddyfile) ajoute trois consignes pour le navigateur à toutes les réponses du site :

| En-tête | Ce qu'il évite |
|---|---|
| `X-Content-Type-Options: nosniff` | Un fichier pris pour un autre type que le sien, un script par exemple |
| `X-Frame-Options: DENY` | Une page étrangère qui affiche le site dans un cadre, pour faire cliquer à l'aveugle |
| `Referrer-Policy: strict-origin-when-cross-origin` | L'adresse complète d'une page de membre envoyée au site suivant : il ne reçoit que le nom du raccourcisseur |

**Limite** : pas de politique de contenu (`Content-Security-Policy`), qui dirait quels scripts ont le droit de tourner. Les scripts écrits dans la page par AssetMapper demandent un réglage à part.

## Le développement

`docker compose up -d --wait database` ne lance que la base. Le port est choisi par Docker : jamais 5432, souvent déjà pris par un autre projet.

Le service `app` de [compose.yaml](../compose.yaml) est l'image de test, l'étape `dev` du Dockerfile. Il n'est lancé que sur demande :

```bash
docker compose build app
docker compose run --rm app php bin/console doctrine:database:create --env=test --if-not-exists
docker compose run --rm app php bin/console doctrine:migrations:migrate --env=test --no-interaction
docker compose run --rm app php bin/phpunit
```

Les tests y tournent avec le PHP et l'extension `opentelemetry` de la production, que votre machine n'a sans doute pas.
