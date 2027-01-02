# Versions

Les versions de ce niveau. [DocsConsistencyTest](../tests/Docs/DocsConsistencyTest.php) compare ce document à [composer.lock](../composer.lock), au [Dockerfile](../Dockerfile), aux fichiers Compose et à [ci.yml](../.github/workflows/ci.yml) : il échoue si une version ne correspond plus. Une seule lui échappe, celle de Caddy, relevée à la main dans l'image.

Pour lire une contrainte comme `8.2.*` ou `^3.8`, voir [la fiche sur Composer](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/02-composer-et-flex.md).

## Socle

| Élément | Version | Rôle |
|---|---|---|
| PHP | 8.5.14 | Le langage. Version de l'image. `composer.json` exige 8.5.12 au minimum |
| Symfony | 8.2.* | Le framework |
| FrankenPHP | 1.14.3 | Le serveur web et PHP |
| Caddy | 2.11.9 | Le serveur web à l'intérieur de FrankenPHP (`frankenphp version`, non comparée par le test) |
| Extension opentelemetry | 1.5.0 | Les traces ([fiche 6](formations/06-traces.md)). Absente de votre machine sans doute, présente dans l'image |

**Un paquet du système n'a pas de version figée : `linux-libc-dev`.** Il vient de l'image de base et contient des fichiers du noyau Linux, utiles à la compilation. Des failles y ont été corrigées après la construction de cette image. L'étape `production` installe donc la version la plus récente, celle du jour de la construction. La ligne est à retirer quand une image de base plus récente contient la correction.

**Des failles connues restent dans les images de PostgreSQL, Caddy, Grafana, Loki, Tempo, Alloy et Prometheus.** Relevé du 2 janvier 2027, avec Trivy : des failles graves y sont signalées, alors que ce sont les versions les plus récentes de ces images. Pour PostgreSQL, presque toutes viennent de `gosu`, un petit outil qui ne sert qu'au démarrage. Il faut attendre que leurs auteurs publient une image corrigée, puis la mettre à jour ici.

## Images épinglées par digest

Une étiquette comme `postgres:16-alpine` peut être repoussée par ses auteurs : le même nom donnerait une autre image. Un **digest** (`sha256:…`) désigne une image précise, pour toujours. Le tableau donne le début de chacun.

| Étiquette d'origine | Début du digest | Rôle | Où |
|---|---|---|---|
| `dunglas/frankenphp:1.14.3-php8.5.14-trixie` | `844173728f93` | La base du site | [Dockerfile](../Dockerfile) |
| `postgres:16-alpine` | `e7642ac3e515` | La base de données | [compose.yaml](../compose.yaml), [compose.prod.yaml](../compose.prod.yaml), [ci.yml](../.github/workflows/ci.yml) |
| `prom/prometheus:v3.17.0` | `a6f2ddb4d32d` | Les mesures | [compose.observabilite.yaml](../compose.observabilite.yaml) |
| `grafana/loki:3.7.11` | `4c86f2ad5003` | Les journaux | le même |
| `grafana/tempo:3.1.2` | `9864b014568a` | Les traces | le même |
| `grafana/alloy:v1.23.0` | `b209f37fad44` | La collecte | le même |
| `caddy:2.11.9-alpine` | `003a97808e78` | Le gardien des sources | le même |
| `grafana/grafana:13.4.1` | `5733544633c2` | Le tableau de bord | le même |
| `httpd:2.4.72-alpine` | `5f1037c652ae` | L'outil `ab`, pour mesurer la vitesse | [tests/comparer-modes.sh](../tests/comparer-modes.sh) |

Mettre à jour Grafana demande une attention de plus : la liste des adresses permises dans [observabilite/Caddyfile](../observabilite/Caddyfile) vient de la version 13.4.1.

Les actions de la CI sont épinglées de la même façon, par l'empreinte de leur commit : `actions/checkout` v7.0.1, `shivammathur/setup-php` 2.40.0, `actions/cache` v6.1.0, `actions/upload-artifact` v7.0.2, `actions/download-artifact` v8.0.2.

## Ce qui est nouveau, et ce qui ne l'est pas

Chaque ligne a été contrôlée dans le `CHANGELOG.md` du paquet, dans `vendor/`.

### Nouveau en Symfony 8.2

| Nouveauté | Paquet | Dans ce projet |
|---|---|---|
| Une erreur 4xx est notée `warning` au journal, et non plus `error` | HttpKernel | [La fiche 5](formations/05-journaux.md#le-niveau--ce-qui-mérite-dêtre-lu) |
| `cache.default_provider` : une adresse pour tout le cache de l'application | Cache | Essayé, puis **écarté** : [la fiche 2](formations/02-configurer-par-l-environnement.md#une-nouveauté-essayée-puis-écartée) |
| Certaines variables d'environnement sont lues à la construction du cache, et non au démarrage | DependencyInjection, FrameworkBundle | Une valeur de construction aurait pu rester dans l'image. L'étape 7 de [verifier-image.sh](../tests/verifier-image.sh) le contrôle |
| Chaque composant se règle à sa propre racine (`cache:`, `rate_limiter:`, `asset_mapper:`) | Cache, RateLimiter, AssetMapper | [cache.yaml](../config/packages/cache.yaml), [rate_limiter.yaml](../config/packages/rate_limiter.yaml), [asset_mapper.yaml](../config/packages/asset_mapper.yaml) |
| `asset_mapper.minimum_release_age` et `importmap_integrity_algorithms` | AssetMapper | [asset_mapper.yaml](../config/packages/asset_mapper.yaml) |
| `user_checker_on_refresh` et `session.isolate_attributes` | SecurityBundle, FrameworkBundle | Posés par les recettes, dans [security.yaml](../config/packages/security.yaml) et [framework.yaml](../config/packages/framework.yaml) |

### Pas nouveau en 8.2, à ne pas confondre

| Élément | Depuis | Dans ce projet |
|---|---|---|
| L'attribut `#[RateLimit]` | HttpKernel 8.1 | La limite de création, dans [LinkController](../src/Controller/LinkController.php) |
| Le mode worker de FrankenPHP reconnu tout seul | Runtime 7.4 | [La fiche 3](formations/03-classique-ou-worker.md) |
| `SYMFONY_TRUSTED_PROXIES` lue sans réglage | FrameworkBundle 7.2 | [docker.md](docker.md#derrière-un-proxy-https) |
| Les jetons CSRF sans état | FrameworkBundle 7.2 | [csrf_protection.yaml](../config/packages/csrf_protection.yaml) |

## Paquets de production (`require`)

| Paquet | Version | Rôle |
|---|---|---|
| `doctrine/doctrine-bundle` | 3.4.2 | Doctrine dans Symfony |
| `doctrine/doctrine-migrations-bundle` | 4.0.1 | Les migrations |
| `doctrine/orm` | 3.8.0 | Les entités |
| `nyholm/psr7` | 1.8.3 | Des objets HTTP standard, dont l'envoi des traces a besoin |
| `open-telemetry/exporter-otlp` | 1.8.0 | L'envoi des traces, au format OTLP |
| `open-telemetry/opentelemetry-auto-pdo` | 0.6.0 | Chronomètre les appels à la base |
| `open-telemetry/opentelemetry-auto-symfony` | 1.7.3 | Chronomètre les requêtes |
| `open-telemetry/sdk` | 1.21.0 | La bibliothèque d'OpenTelemetry |
| `symfony/asset-mapper` | v8.2.3 | Les fichiers CSS et JavaScript |
| `symfony/clock` | v8.2.3 | L'heure, remplaçable dans un test |
| `symfony/console` | v8.2.3 | `bin/console` |
| `symfony/dotenv` | v8.2.3 | La lecture de `.env` |
| `symfony/flex` | v2.12.0 | Les recettes à l'installation d'un paquet |
| `symfony/form` | v8.2.3 | Le formulaire de création |
| `symfony/framework-bundle` | v8.2.3 | Le cœur du framework |
| `symfony/http-client` | v8.2.3 | Le client qui envoie les traces, et celui de l'audit JavaScript |
| `symfony/monolog-bundle` | v4.1.0 | Les journaux |
| `symfony/rate-limiter` | v8.2.3 | Les limites |
| `symfony/runtime` | v8.2.1 | Le lancement, en mode classique ou worker |
| `symfony/security-bundle` | v8.2.3 | La connexion |
| `symfony/translation` | v8.2.3 | Les messages de Symfony en français |
| `symfony/twig-bundle` | v8.2.3 | Les pages |
| `symfony/validator` | v8.2.3 | La vérification des adresses |
| `symfony/yaml` | v8.2.3 | La lecture de la configuration |
| `twig/extra-bundle` | v3.32.0 | Regroupe les extensions de Twig |
| `twig/intl-extra` | v3.32.0 | Les dates en français |

## Paquets de développement (`require-dev`)

| Paquet | Version | Rôle |
|---|---|---|
| `dama/doctrine-test-bundle` | v8.8.0 | Annule après chaque test ce qu'il a écrit en base |
| `dbrekelmans/bdi` | 1.4.1 | Installe le `chromedriver` |
| `doctrine/doctrine-fixtures-bundle` | 4.3.1 | Les données de démonstration |
| `friendsofphp/php-cs-fixer` | v3.96.2 | Le style du code |
| `phpstan/extension-installer` | 1.4.4 | Branche les extensions de PHPStan |
| `phpstan/phpstan` | 2.4.1 | Cherche des erreurs sans exécuter le code |
| `phpstan/phpstan-doctrine` | 2.1.10 | PHPStan et Doctrine |
| `phpstan/phpstan-symfony` | 2.1.3 | PHPStan et Symfony |
| `phpunit/phpunit` | 13.5.7 | Les tests |
| `symfony/browser-kit` | v8.2.3 | Simule un navigateur dans un test |
| `symfony/css-selector` | v8.2.3 | Trouve un élément d'une page dans un test |
| `symfony/maker-bundle` | 1.68.0 | Les générateurs de code |
| `symfony/panther` | v2.4.0 | Pilote un vrai Chrome |
| `symfony/phpunit-bridge` | v8.2.1 | Les outils de test de Symfony |
