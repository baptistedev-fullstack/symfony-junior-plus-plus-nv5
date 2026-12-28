# Arborescence

Chaque fichier suivi par Git a un rôle. Les dossiers `vendor/`, `var/`, `drivers/`, `public/assets/` et les fichiers `.env.local*` n'en font pas partie ([.gitignore](../.gitignore)). Un test vérifie qu'aucun fichier n'est oublié ici ; les fiches et leurs captures sont listées par [le guide](formations/index.md).

Trois dossiers portent le sujet de ce niveau : `docker/`, `observabilite/` et `src/Telemetry/`.

## La racine

| Fichier | Rôle |
|---|---|
| [README.md](../README.md) | Démarrer, routes, limites, bilan du palier |
| [Dockerfile](../Dockerfile), [.dockerignore](../.dockerignore) | L'image, en quatre étapes, et ce que Docker ne doit pas lire ([fiche 1](formations/01-une-image-de-production.md)) |
| [compose.prod.yaml](../compose.prod.yaml) | La production : base, migration, site |
| [compose.observabilite.yaml](../compose.observabilite.yaml) | Les outils de surveillance |
| [compose.yaml](../compose.yaml), [compose.override.yaml](../compose.override.yaml) | Le développement ([docker.md](docker.md)) |
| [composer.json](../composer.json), [composer.lock](../composer.lock), [symfony.lock](../symfony.lock) | Les paquets, leurs versions exactes, les recettes appliquées |
| [importmap.php](../importmap.php) | Le point d'entrée JavaScript. Aucun paquet extérieur |
| [.env](../.env), [.env.dev](../.env.dev), [.env.test](../.env.test) | Les valeurs de développement et de test. Publiques, refusées en production |
| [phpunit.dist.xml](../phpunit.dist.xml), [phpstan.dist.neon](../phpstan.dist.neon), [.php-cs-fixer.dist.php](../.php-cs-fixer.dist.php) | Les réglages des tests, de l'analyse et du style |
| [.github/workflows/ci.yml](../.github/workflows/ci.yml) | La CI ([ci-cd.md](ci-cd.md)) |
| [.symfony.local.yaml](../.symfony.local.yaml), [.editorconfig](../.editorconfig), [.gitignore](../.gitignore) | Le serveur local, l'éditeur, les fichiers ignorés |
| [AGENTS.md](../AGENTS.md) | Les consignes de Symfony pour les assistants de code |
| [LICENSE](../LICENSE) | La licence MIT |

## `docker/` : ce qui entre dans l'image

| Fichier | Rôle |
|---|---|
| [Caddyfile](../docker/Caddyfile) | Le serveur : port du site, port des mesures, journal filtré, en-têtes de protection, attente d'un worker |
| [entrypoint.sh](../docker/entrypoint.sh) | L'entrée du conteneur : contrôle, puis lance |
| [verifier-environnement.php](../docker/verifier-environnement.php) | Refuse de démarrer si un réglage est dangereux ([fiche 2](formations/02-configurer-par-l-environnement.md)) |
| [php-prod.ini](../docker/php-prod.ini) | Les réglages de PHP |

## `observabilite/` : les outils

| Fichier | Rôle |
|---|---|
| [prometheus.yaml](../observabilite/prometheus.yaml) | Quelles mesures lire, et quand ([fiche 4](formations/04-mesures.md)) |
| [loki.yaml](../observabilite/loki.yaml) | Le rangement des journaux |
| [tempo.yaml](../observabilite/tempo.yaml) | Le rangement des traces, les durées par route |
| [config.alloy](../observabilite/config.alloy) | Recevoir, nettoyer, ranger ([fiche 5](formations/05-journaux.md)) |
| [Caddyfile](../observabilite/Caddyfile) | Le gardien entre Grafana et les données ([fiche 7](formations/07-surveiller-sans-casser.md)) |
| [grafana/exploitation.json](../observabilite/grafana/exploitation.json) | Le tableau de bord |
| [grafana/sources.yaml](../observabilite/grafana/sources.yaml), [grafana/tableaux.yaml](../observabilite/grafana/tableaux.yaml) | Les sources et leurs liens ; où trouver le tableau |

## `exploitation/`

| Fichier | Rôle |
|---|---|
| [base.sh](../exploitation/base.sh) | Sauvegarder, restaurer, reprendre ou effacer la base de production ([exploitation.md](exploitation.md#sauvegarder-la-base)) |

## `src/` : l'application

| Fichier | Rôle |
|---|---|
| [Kernel.php](../src/Kernel.php) | Le noyau. Fixe l'heure en UTC, force l'envoi des traces |
| [Controller/RedirectController.php](../src/Controller/RedirectController.php) | La redirection : le cœur du site |
| [Controller/LinkController.php](../src/Controller/LinkController.php) | La liste, la création, les statistiques, la désactivation |
| [Controller/SecurityController.php](../src/Controller/SecurityController.php) | La connexion et la déconnexion |
| [Controller/HealthController.php](../src/Controller/HealthController.php) | « Vivant » et « prêt » |
| [Command/CreateMemberCommand.php](../src/Command/CreateMemberCommand.php) | Crée un compte |
| [Entity/Member.php](../src/Entity/Member.php), [Entity/Link.php](../src/Entity/Link.php), [Entity/DailyClick.php](../src/Entity/DailyClick.php) | Un membre, un lien, les clics d'un jour ([base-de-donnees.md](base-de-donnees.md)) |
| [Repository/LinkRepository.php](../src/Repository/LinkRepository.php), [Repository/MemberRepository.php](../src/Repository/MemberRepository.php) | Leurs lectures, et la création d'un lien |
| [Http/HostPattern.php](../src/Http/HostPattern.php) | L'hôte accepté, tiré de `DEFAULT_URI` ([docker.md](docker.md#lhôte-est-contrôlé)) |
| [Link/CodeGenerator.php](../src/Link/CodeGenerator.php), [Link/ShortUrl.php](../src/Link/ShortUrl.php) | Tire un code ; écrit l'adresse courte |
| [Link/LinkResolver.php](../src/Link/LinkResolver.php), [Link/ResolvedLink.php](../src/Link/ResolvedLink.php) | Trouve la destination d'un code, avec un nouvel essai si la connexion est morte |
| [Link/ClickCounter.php](../src/Link/ClickCounter.php), [Link/LinkStatistics.php](../src/Link/LinkStatistics.php) | Compte un clic ; relit les totaux |
| [Link/TargetNormalizer.php](../src/Link/TargetNormalizer.php) | Met une adresse avec accents sous sa forme technique |
| [Validator/SafeTarget.php](../src/Validator/SafeTarget.php), [Validator/SafeTargetValidator.php](../src/Validator/SafeTargetValidator.php) | Refuse une destination dangereuse |
| [Form/LinkType.php](../src/Form/LinkType.php) | Le formulaire de création |
| [Telemetry/ProtectedSpanExporter.php](../src/Telemetry/ProtectedSpanExporter.php), [Telemetry/ProtectedSpanExporterFactory.php](../src/Telemetry/ProtectedSpanExporterFactory.php) | L'envoi des traces, avec délai et pause ([fiche 7](formations/07-surveiller-sans-casser.md)) |
| [Telemetry/LastExportError.php](../src/Telemetry/LastExportError.php) | Retient la cause du dernier échec d'envoi |
| [Telemetry/TelemetryRegistrar.php](../src/Telemetry/TelemetryRegistrar.php) | Fait connaître cet envoi à OpenTelemetry |
| [Telemetry/MissingExtensionResolver.php](../src/Telemetry/MissingExtensionResolver.php) | Coupe les traces quand l'extension PHP est absente |
| [Telemetry/TraceIdHeaderListener.php](../src/Telemetry/TraceIdHeaderListener.php), [Telemetry/TraceIdProcessor.php](../src/Telemetry/TraceIdProcessor.php) | L'identifiant de trace, dans la réponse et dans le journal |
| [DataFixtures/AppFixtures.php](../src/DataFixtures/AppFixtures.php) | Les données de démonstration, absentes de l'image |
| [Migrations/Version20261223105505.php](../src/Migrations/Version20261223105505.php), [Migrations/Version20261223111311.php](../src/Migrations/Version20261223111311.php) | La création des tables |

## `config/`

| Fichier | Rôle |
|---|---|
| [services.yaml](../config/services.yaml) | Les services, dont le stockage des sessions, et les remplacements pour les tests |
| [packages/cache.yaml](../config/packages/cache.yaml), [packages/framework.yaml](../config/packages/framework.yaml) | Le cache et les sessions dans PostgreSQL |
| [packages/monolog.yaml](../config/packages/monolog.yaml) | Les journaux ([fiche 5](formations/05-journaux.md)) |
| [packages/security.yaml](../config/packages/security.yaml), [packages/rate_limiter.yaml](../config/packages/rate_limiter.yaml) | La connexion, les limites |
| [packages/csrf_protection.yaml](../config/packages/csrf_protection.yaml), [packages/form.yaml](../config/packages/form.yaml) | Les jetons des formulaires |
| [packages/doctrine.yaml](../config/packages/doctrine.yaml), [packages/doctrine_migrations.yaml](../config/packages/doctrine_migrations.yaml) | La base, les migrations |
| [packages/asset_mapper.yaml](../config/packages/asset_mapper.yaml), [packages/http_client.yaml](../config/packages/http_client.yaml) | Les fichiers CSS et JavaScript, le client de leur audit |
| [packages/http_discovery.yaml](../config/packages/http_discovery.yaml), [packages/routing.yaml](../config/packages/routing.yaml), [packages/translation.yaml](../config/packages/translation.yaml), [packages/twig.yaml](../config/packages/twig.yaml), [packages/validator.yaml](../config/packages/validator.yaml) | Un fichier par composant, posé par sa recette |
| [routes.yaml](../config/routes.yaml), [routes/framework.yaml](../config/routes/framework.yaml), [routes/security.yaml](../config/routes/security.yaml) | Les routes viennent des attributs des contrôleurs |
| [bundles.php](../config/bundles.php), [preload.php](../config/preload.php) | Les bundles actifs, le préchargement |
| [reference.php](../config/reference.php), [schema.json](../config/schema.json) | La description de toutes les options, écrite par Symfony |

## `templates/`, `assets/`, `public/`, `bin/`

| Fichier | Rôle |
|---|---|
| [base.html.twig](../templates/base.html.twig) | Le cadre des pages |
| [link/index.html.twig](../templates/link/index.html.twig), [link/statistics.html.twig](../templates/link/statistics.html.twig), [security/login.html.twig](../templates/security/login.html.twig) | La liste, les statistiques, la connexion |
| [error404.html.twig](../templates/bundles/TwigBundle/Exception/error404.html.twig), [error.html.twig](../templates/bundles/TwigBundle/Exception/error.html.twig) | Les pages d'erreur. Elles ne lisent ni session ni base : elles doivent marcher quand tout le reste est cassé |
| [app.js](../assets/app.js), [app.css](../assets/styles/app.css) | Le style. Le site n'a pas besoin de JavaScript |
| [index.php](../public/index.php) | Le point d'entrée web |
| [console](../bin/console), [phpunit](../bin/phpunit) | Les deux commandes |

## `tests/`

| Fichier | Ce qu'il vérifie |
|---|---|
| [verifier-image.sh](../tests/verifier-image.sh), [verifier-pannes.sh](../tests/verifier-pannes.sh) | L'image, puis le tableau de bord pendant de vraies pannes ([ci-cd.md](ci-cd.md#docker--limage-essayée-sous-toutes-ses-coutures)) |
| [comparer-modes.sh](../tests/comparer-modes.sh) | La vitesse des deux modes ([fiche 3](formations/03-classique-ou-worker.md)) |
| [commun.sh](../tests/commun.sh) | Ce que partagent ces trois scripts |
| [envoyer-image.sh](../tests/envoyer-image.sh), [verifier-envoi.sh](../tests/verifier-envoi.sh) | L'envoi d'une image, et son essai |
| [verifier-couverture.php](../tests/verifier-couverture.php) | Le seuil de couverture |
| [LinkJourneyTest](../tests/E2E/LinkJourneyTest.php), [E2ETestCase](../tests/E2E/E2ETestCase.php), [ProductionSite](../tests/E2E/ProductionSite.php) | Le parcours d'un membre dans un vrai Chrome |
| [CiWorkflowTest](../tests/Docker/CiWorkflowTest.php), [DockerSetupTest](../tests/Docker/DockerSetupTest.php), [ObservabilityConfigTest](../tests/Docker/ObservabilityConfigTest.php), [VerifyEnvironmentTest](../tests/Docker/VerifyEnvironmentTest.php), [ProductionDatabaseScriptTest](../tests/Docker/ProductionDatabaseScriptTest.php) | La CI, l'image, les outils, le refus de démarrer, les refus de `base.sh` |
| [ProtectedSpanExporterTest](../tests/Telemetry/ProtectedSpanExporterTest.php), [TelemetryRegistrarTest](../tests/Telemetry/TelemetryRegistrarTest.php), [TraceIdTest](../tests/Telemetry/TraceIdTest.php), [collector.php](../tests/Telemetry/collector.php) | Les traces, et une fausse collecte |
| [RedirectTest](../tests/Controller/RedirectTest.php), [LinkPagesTest](../tests/Controller/LinkPagesTest.php), [StatisticsPageTest](../tests/Controller/StatisticsPageTest.php), [LoginTest](../tests/Controller/LoginTest.php), [HealthTest](../tests/Controller/HealthTest.php), [HealthDatabaseDownTest](../tests/Controller/HealthDatabaseDownTest.php) | Les pages |
| [ClickCounterTest](../tests/Link/ClickCounterTest.php), [ClickCounterConcurrencyTest](../tests/Link/ClickCounterConcurrencyTest.php), [count-in-process.php](../tests/Link/count-in-process.php) | Le comptage, dont huit processus en même temps |
| [CodeGeneratorTest](../tests/Link/CodeGeneratorTest.php), [LinkResolverTest](../tests/Link/LinkResolverTest.php), [LinkStatisticsTest](../tests/Link/LinkStatisticsTest.php), [ShortUrlTest](../tests/Link/ShortUrlTest.php), [TargetNormalizerTest](../tests/Link/TargetNormalizerTest.php), [SafeTargetValidatorTest](../tests/Validator/SafeTargetValidatorTest.php) | Les règles des liens |
| [CreateMemberCommandTest](../tests/Command/CreateMemberCommandTest.php), [LinkRepositoryTest](../tests/Repository/LinkRepositoryTest.php), [AppFixturesTest](../tests/DataFixtures/AppFixturesTest.php), [MigrationsTest](../tests/Migrations/MigrationsTest.php), [MappingDeprecationTest](../tests/Entity/MappingDeprecationTest.php) | La commande, la base, les migrations dans les deux sens |
| [StorageTest](../tests/Config/StorageTest.php), [MonologConfigTest](../tests/Config/MonologConfigTest.php), [DatabaseUrlTest](../tests/Config/DatabaseUrlTest.php), [StatelessTokenRefererTest](../tests/Config/StatelessTokenRefererTest.php), [AssetMapperTokenTest](../tests/Config/AssetMapperTokenTest.php) | La configuration |
| [TrustedHostsTest](../tests/Http/TrustedHostsTest.php) | Le refus d'un hôte étranger |
| [DocsConsistencyTest](../tests/Docs/DocsConsistencyTest.php) | Cette documentation |
| [bootstrap.php](../tests/bootstrap.php), [object-manager.php](../tests/object-manager.php) | La préparation de PHPUnit et de PHPStan |
| [FlakyConnection](../tests/Support/FlakyConnection.php), [LinkServiceTestCase](../tests/Support/LinkServiceTestCase.php), [LinkWebTestCase](../tests/Support/LinkWebTestCase.php), [QueryLogger](../tests/Support/QueryLogger.php), [RecordingHttpClient](../tests/Support/RecordingHttpClient.php), [RecordingLogWriter](../tests/Support/RecordingLogWriter.php), [TestSessionHandlerFactory](../tests/Support/TestSessionHandlerFactory.php), [VisitorErrorPageListener](../tests/Support/VisitorErrorPageListener.php) | Les outils que ces tests partagent |

## `docs/`

| Fichier | Rôle |
|---|---|
| [formations/index.md](formations/index.md) | Le guide et l'ordre des huit fiches |
| [exploitation.md](exploitation.md), [docker.md](docker.md), [ci-cd.md](ci-cd.md), [base-de-donnees.md](base-de-donnees.md), [versions.md](versions.md) | Les références |
| `docs/formations/captures/` | Les captures d'écran de Grafana, prises en suivant la fiche 8 |
