<?php

namespace App\Tests\Docker;

use App\Tests\E2E\ProductionSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * La CI, lue dans .github/workflows/ci.yml : l'image publiée est celle qui a été testée, les droits sont minimaux, aucun échec n'est masqué.
 *
 * Deux sortes de tests :
 * - des listes fermées (étapes, conditions, actions, commandes…) : tout ajout fait échouer un test, même un ajout auquel personne n'avait pensé.
 *   Si le changement est voulu, corrigez aussi la liste, après vous être demandé ce qu'il permet ;
 * - les étapes qui protègent la publication, exécutées ici avec de faux « docker » et « git ».
 *
 * Le workflow entier ne tourne que sur GitHub.
 */
class CiWorkflowTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';
    private const string FILE = self::ROOT.'/.github/workflows/ci.yml';
    private const string ONLY_AFTER_A_PUSH_ON_MAIN = "github.event_name == 'push' && github.ref == 'refs/heads/main'";
    private const string AFTER_A_FAILURE = 'failure() || cancelled()';
    private const string CLOSED_LIST = 'Liste fermée : si ce changement est voulu, corrigez aussi la liste de ce test.';
    private const string TESTED = 'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OTHER = 'sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string COMMIT = '0123456789abcdef0123456789abcdef01234567';

    /** @var array<string, mixed> */
    private array $workflow;
    private string $directory;

    protected function setUp(): void
    {
        $this->workflow = Yaml::parseFile(self::FILE);
        $this->directory = sys_get_temp_dir().'/nv5-ci-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    // --- Des listes fermées.

    public function testThereIsOnlyOneWorkflow(): void
    {
        // Un second fichier aurait ses propres droits, et aucune des règles vérifiées ici.
        $files = array_values(array_diff(scandir(\dirname(self::FILE)) ?: [], ['.', '..']));

        $this->assertSame(['ci.yml'], $files, self::CLOSED_LIST);
    }

    public function testTheWorkflowAndItsJobsHaveNoOtherSetting(): void
    {
        $this->assertSame(['name', 'on', 'permissions', 'concurrency', 'defaults', 'jobs'], array_keys($this->workflow), self::CLOSED_LIST);
        $this->assertSame(['push' => ['branches' => ['main']], 'pull_request' => null], $this->workflow['on']);
        // Sur main, jamais deux exécutions à la fois, et jamais d'arrêt au milieu d'un envoi.
        $this->assertSame(['group' => 'ci-${{ github.ref }}', 'cancel-in-progress' => "\${{ github.event_name == 'pull_request' }}"], $this->workflow['concurrency']);
        // bash -eo pipefail : un échec au milieu d'un tube compte.
        $this->assertSame(['run' => ['shell' => 'bash']], $this->workflow['defaults']);

        $settings = array_map(array_keys(...), $this->workflow['jobs']);
        $this->assertSame([
            'quality' => ['runs-on', 'timeout-minutes', 'services', 'env', 'steps'],
            'docker' => ['runs-on', 'timeout-minutes', 'outputs', 'env', 'steps'],
            'publish' => ['if', 'needs', 'runs-on', 'timeout-minutes', 'permissions', 'env', 'steps'],
        ], $settings, self::CLOSED_LIST);
        // Une machine de GitHub, neuve à chaque job : pas un runner à soi, où un autre travail aurait pu laisser quelque chose.
        $this->assertSame(['quality' => 'ubuntu-24.04', 'docker' => 'ubuntu-24.04', 'publish' => 'ubuntu-24.04'], array_map(static fn (array $job): string => $job['runs-on'], $this->workflow['jobs']), self::CLOSED_LIST);
    }

    /** Une étape sautée est verte : une condition ajoutée à un essai publierait une image non essayée. */
    public function testOnlyTheseStepsHaveACondition(): void
    {
        $conditions = [];
        foreach ($this->namedSteps() as $name => $step) {
            // Ni « shell » ni « continue-on-error » : l'un change ce qui compte comme un échec, l'autre le cache.
            $this->assertSame([], array_diff(array_keys($step), ['name', 'id', 'if', 'uses', 'with', 'env', 'run']), "$name : ".self::CLOSED_LIST);
            if (isset($step['if'])) {
                $conditions[$name] = $step['if'];
            }
        }

        $this->assertSame([
            'docker : Exporter l\'image testée' => self::ONLY_AFTER_A_PUSH_ON_MAIN,
            'docker : Confier l\'image testée au job publish' => self::ONLY_AFTER_A_PUSH_ON_MAIN,
            'docker : Garder les journaux du développement' => self::AFTER_A_FAILURE,
            'docker : Garder les journaux et les captures' => self::AFTER_A_FAILURE,
            'publish : Se déconnecter de GHCR' => 'always()',
        ], $conditions, self::CLOSED_LIST);
    }

    /** VERIF_ETAPES=1, par exemple, ne jouerait qu'une étape sur treize. */
    public function testOnlyTheseVariablesAreSet(): void
    {
        $variables = [];
        foreach ($this->workflow['jobs'] as $job => $settings) {
            $variables[$job] = $settings['env'];
        }
        foreach ($this->namedSteps() as $name => $step) {
            if (isset($step['env'])) {
                $variables[$name] = $step['env'];
            }
        }

        $this->assertSame([
            'quality' => ['DATABASE_URL' => 'postgresql://app:!ChangeMe!@127.0.0.1:5432/app?serverVersion=16&charset=utf8'],
            'docker' => ['PANTHER_NO_SANDBOX' => '1', 'VERIF_JOURNAUX' => 'var/journaux'],
            'publish' => ['IMAGE' => 'ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv5'],
            'quality : Chauffer le cache de test' => ['APP_ENV' => 'test'],
            // La variable ne suffit pas : c'est config/services.yaml qui donne le client à jeton à AssetMapper (AssetMapperTokenTest le prouve).
            'quality : Auditer les dépendances JavaScript' => ['GITHUB_TOKEN' => '${{ github.token }}'],
            'quality : Compiler les assets comme en production' => ['APP_ENV' => 'prod', 'APP_DEBUG' => '0'],
            'docker : Télécharger les images de la base et des outils' => ['APP_SECRET' => 'inutile', 'POSTGRES_PASSWORD' => 'inutile'],
            'docker : Lancer la suite de navigateur (e2e)' => ['E2E_IMAGE' => 'nv5-prod'],
            'docker : Exporter l\'image testée' => ['TESTED_ID' => '${{ steps.image.outputs.id }}'],
            'publish : Charger l\'image et vérifier que c\'est celle qui a été testée' => ['TESTED_ID' => '${{ needs.docker.outputs.image-id }}'],
            'publish : Se connecter à GHCR' => ['GITHUB_TOKEN' => '${{ secrets.GITHUB_TOKEN }}'],
            'publish : Envoyer latest si le commit est la tête de main' => ['GIT_TERMINAL_PROMPT' => '0'],
        ], $variables, self::CLOSED_LIST);
        // L'autre moyen de donner une variable aux étapes suivantes.
        $this->assertStringNotContainsString('GITHUB_ENV', $this->text());
        $this->assertStringNotContainsString('GITHUB_PATH', $this->text());
    }

    /** « ${{ … }} » donne accès aux secrets et à des textes choisis par un tiers, comme un nom de branche. */
    public function testOnlyTheseExpressionsAreUsed(): void
    {
        preg_match_all('/\$\{\{\s*(.*?)\s*\}\}/s', $this->text(), $matches);
        $expressions = array_values(array_unique($matches[1]));
        sort($expressions);

        $this->assertSame([
            "github.event_name == 'pull_request'",
            'github.ref',
            'github.token',
            "hashFiles('composer.lock')",
            'needs.docker.outputs.image-id',
            'runner.os',
            'runner.temp',
            'secrets.GITHUB_TOKEN',
            'steps.composer-cache.outputs.dir',
            'steps.image.outputs.id',
        ], $expressions, self::CLOSED_LIST);
        // GitHub remplace l'expression AVANT de lancer bash : dans une commande, un nom de branche deviendrait du code.
        foreach ($this->namedSteps() as $name => $step) {
            $this->assertStringNotContainsString('${{', $step['run'] ?? '', $name);
        }
    }

    public function testOnlyTheseActionsAreUsed(): void
    {
        $actions = [];
        foreach ($this->workflow['jobs'] as $job => $settings) {
            $actions[$job] = array_map(static fn (string $action): string => explode('@', $action)[0], array_column($settings['steps'], 'uses'));
        }

        $this->assertSame([
            'quality' => ['actions/checkout', 'shivammathur/setup-php', 'actions/cache'],
            'docker' => ['actions/checkout', 'shivammathur/setup-php', 'actions/cache', 'actions/upload-artifact', 'actions/upload-artifact'],
            'publish' => ['actions/checkout', 'actions/download-artifact'],
        ], $actions, self::CLOSED_LIST);
    }

    /** Chaque contrôle d'une seule commande, à la lettre : « || exit 0 », « | tee » ou une option de moins se voient. */
    public function testEveryCheckRunsExactlyThisCommand(): void
    {
        $this->assertSame([
            'Valider composer.json' => 'composer validate --strict',
            'Installer les dépendances' => 'composer install --no-interaction --prefer-dist',
            'Installer les paquets JavaScript' => 'php bin/console importmap:install',
            'Linter la configuration YAML' => 'php bin/console lint:yaml config --parse-tags',
            'Linter les gabarits Twig' => 'php bin/console lint:twig templates',
            'Linter le conteneur' => 'php bin/console lint:container',
            'Vérifier le style du code' => 'vendor/bin/php-cs-fixer fix --dry-run --diff',
            'Chauffer le cache de test' => 'php bin/console cache:warmup',
            'Analyser le code avec PHPStan' => 'vendor/bin/phpstan analyse --no-progress --memory-limit=512M',
            'Créer la base de test' => 'php bin/console doctrine:database:create --env=test --if-not-exists',
            'Appliquer les migrations' => 'php bin/console doctrine:migrations:migrate --env=test --no-interaction',
            'Valider le schéma contre PostgreSQL' => 'php bin/console doctrine:schema:validate --env=test',
            'Lancer les tests avec la couverture' => 'php bin/phpunit --coverage-clover var/coverage/clover.xml',
            'Vérifier le seuil de couverture' => 'php tests/verifier-couverture.php var/coverage/clover.xml 90',
            'Essayer la boucle d\'envoi de l\'image' => 'bash tests/verifier-envoi.sh',
            'Auditer les dépendances PHP' => 'composer audit',
            'Auditer les dépendances JavaScript' => 'php bin/console importmap:audit',
            'Compiler les assets comme en production' => 'php bin/console asset-map:compile',
        ], $this->singleCommands('quality'), self::CLOSED_LIST);

        // L'ordre compte : les scripts et le navigateur essaient l'image construite plus haut, avant qu'elle soit exportée.
        $this->assertSame([
            'Construire l\'image de développement' => 'docker compose build app',
            'Lancer les tests dans l\'image de développement' => 'docker compose run --rm -T app php bin/phpunit',
            'Vérifier l\'image de production' => 'timeout --kill-after=2m 15m bash tests/verifier-image.sh nv5-prod',
            'Vérifier les pannes dans le tableau de bord' => 'timeout --kill-after=2m 15m bash tests/verifier-pannes.sh nv5-prod',
            'Installer les dépendances' => 'composer install --no-interaction --prefer-dist',
            'Lancer la suite de navigateur (e2e)' => 'php bin/phpunit --testsuite e2e',
        ], $this->singleCommands('docker'), self::CLOSED_LIST);
    }

    /** Les autres étapes ont plusieurs lignes. */
    public function testOnlyTheseStepsAreScripts(): void
    {
        $scripts = [];
        foreach ($this->namedSteps() as $name => $step) {
            if (str_contains($step['run'] ?? '', "\n")) {
                $scripts[] = $name;
                // Après « || », un message d'erreur et un code 1, ou la boucle continue : jamais un échec avalé.
                $this->assertSame(0, preg_match('/\|\|(?! \{ echo "::error::[^\n]*; exit 1; \}$)/m', $step['run']), "$name : un échec est peut-être avalé.");
                $this->assertDoesNotMatchRegularExpression('/\bset [+-]|\bexit 0\b|\btrap\b/', $step['run'], $name);
            }
        }

        $this->assertSame([
            'quality : Vérifier les extensions chargées',
            'quality : Repérer le cache Composer',
            'quality : Contrôler les assets compilés',
            'docker : Télécharger les images de la base et des outils',
            'docker : Construire l\'image de production',
            'docker : Préparer la base de test',
            'docker : Repérer le cache Composer',
            'docker : Installer le chromedriver de la version de Chrome du runner',
            'docker : Exporter l\'image testée',
            'docker : Garder les journaux du développement',
            'publish : Charger l\'image et vérifier que c\'est celle qui a été testée',
            'publish : Envoyer latest si le commit est la tête de main',
        ], $scripts, self::CLOSED_LIST);
    }

    /** Ces étapes à la lettre, commentaires à part : un contrôle retiré, un « if ! commande » ou une option de construction en plus se voient. */
    public function testEveryScriptOfQualityAndDockerRunsExactlyTheseLines(): void
    {
        $scripts = [];
        foreach ($this->namedSteps('quality') + $this->namedSteps('docker') as $name => $step) {
            if (str_contains($step['run'] ?? '', "\n")) {
                $scripts[$name] = implode("\n", array_filter(explode("\n", $step['run']), static fn (string $line): bool => 1 !== preg_match('/^\s*(#|$)/', $line)));
            }
        }

        $this->assertSame([
            'quality : Vérifier les extensions chargées' => <<<'BASH'
                php -m | sort > "$RUNNER_TEMP/extensions.txt"
                cat "$RUNNER_TEMP/extensions.txt"
                if grep -Eqx 'redis|apcu|memcached|xdebug|opentelemetry' "$RUNNER_TEMP/extensions.txt"; then
                  echo "::error::une extension qui n'est pas dans la liste est chargée"
                  exit 1
                fi
                [ "$(php -r 'echo ini_get("zend.assertions");')" = "1" ] || { echo "::error::zend.assertions ne vaut pas 1"; exit 1; }
                for extension in pcov pdo_pgsql intl; do
                  grep -qx "$extension" "$RUNNER_TEMP/extensions.txt" || { echo "::error::l'extension $extension manque"; exit 1; }
                done
                BASH,
            'quality : Repérer le cache Composer' => <<<'BASH'
                dir=$(composer config cache-files-dir)
                echo "dir=$dir" >> "$GITHUB_OUTPUT"
                BASH,
            'quality : Contrôler les assets compilés' => <<<'BASH'
                test -n "$(find public/assets -name 'app-*.js' -size +0)" || { echo "::error::app.js n'est pas compilé"; exit 1; }
                test -n "$(find public/assets/styles -name '*.css' -size +0)" || { echo "::error::la feuille de style n'est pas compilée"; exit 1; }
                BASH,
            'docker : Télécharger les images de la base et des outils' => <<<'BASH'
                docker compose -f compose.prod.yaml -f compose.observabilite.yaml config --images | grep '@sha256:' | sort -u > "$RUNNER_TEMP/images.txt"
                cat "$RUNNER_TEMP/images.txt"
                while read -r image; do
                  for essai in 1 2 3; do
                    docker pull --quiet "$image" && break
                    [ "$essai" -lt 3 ] || { echo "::error::$image n'a pas pu être téléchargée en trois essais"; exit 1; }
                    sleep 15
                  done
                done < "$RUNNER_TEMP/images.txt"
                BASH,
            'docker : Construire l\'image de production' => <<<'BASH'
                docker build \
                  --target production \
                  --provenance=false \
                  --label "org.opencontainers.image.source=$GITHUB_SERVER_URL/$GITHUB_REPOSITORY" \
                  --label "org.opencontainers.image.url=$GITHUB_SERVER_URL/$GITHUB_REPOSITORY" \
                  --label "org.opencontainers.image.revision=$GITHUB_SHA" \
                  --label "org.opencontainers.image.version=sha-${GITHUB_SHA::7}" \
                  --label "org.opencontainers.image.created=$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
                  --label "org.opencontainers.image.title=symfony-junior-plus-plus-nv5" \
                  --label "org.opencontainers.image.description=Raccourcisseur d'URL Symfony 8.2, image de production (formation)" \
                  --label "org.opencontainers.image.vendor=$GITHUB_REPOSITORY_OWNER" \
                  --tag nv5-prod \
                  .
                id="$(docker image inspect --format '{{.Id}}' nv5-prod)"
                echo "Image construite : $id"
                echo "id=$id" >> "$GITHUB_OUTPUT"
                BASH,
            'docker : Préparer la base de test' => <<<'BASH'
                docker compose up -d --wait --wait-timeout 120 database
                docker compose run --rm -T app php bin/console doctrine:database:create --env=test --if-not-exists
                docker compose run --rm -T app php bin/console doctrine:migrations:migrate --env=test --no-interaction
                BASH,
            'docker : Repérer le cache Composer' => <<<'BASH'
                dir=$(composer config cache-files-dir)
                echo "dir=$dir" >> "$GITHUB_OUTPUT"
                BASH,
            'docker : Installer le chromedriver de la version de Chrome du runner' => <<<'BASH'
                chrome="$(google-chrome --version)" || { echo "::error::google-chrome n'est pas installé sur ce runner : la suite e2e n'a pas de navigateur."; exit 1; }
                echo "$chrome"
                vendor/bin/bdi browser:google-chrome --os=linux drivers || { echo "::error::bdi n'a pas pu installer le chromedriver de $chrome (voir son message plus haut)."; exit 1; }
                driver="$(drivers/chromedriver --version)" || { echo "::error::drivers/chromedriver ne démarre pas."; exit 1; }
                echo "$driver"
                chrome_major="$(printf '%s' "$chrome" | grep -oE '[0-9]+' | head -n 1)"
                driver_major="$(printf '%s' "$driver" | grep -oE '[0-9]+' | head -n 1)"
                [ "$chrome_major" = "$driver_major" ] || { echo "::error::Chrome $chrome_major, chromedriver $driver_major : les versions majeures diffèrent."; exit 1; }
                BASH,
            'docker : Exporter l\'image testée' => <<<'BASH'
                id="$(docker image inspect --format '{{.Id}}' nv5-prod)"
                [ "$id" = "$TESTED_ID" ] || { echo "::error::nv5-prod désigne $id, et non l'image testée $TESTED_ID"; exit 1; }
                docker save nv5-prod | gzip -1 > "$RUNNER_TEMP/nv5-prod.tar.gz"
                ls -lh "$RUNNER_TEMP/nv5-prod.tar.gz"
                BASH,
            'docker : Garder les journaux du développement' => <<<'BASH'
                mkdir -p "$VERIF_JOURNAUX"
                docker compose --profile app logs --no-color > "$VERIF_JOURNAUX/developpement.log"
                BASH,
        ], $scripts, self::CLOSED_LIST);
    }

    // --- L'image publiée est l'image testée.

    public function testTheProductionImageIsBuiltOnceInTheDockerJob(): void
    {
        // Aucune autre construction : testEveryCheckRunsExactlyThisCommand et testEveryScriptOfQualityAndDockerRunsExactlyTheseLines.
        $this->runStep($this->step('docker', 'Construire l\'image de production'), ['FAKE_ID' => self::TESTED]);
        $calls = $this->dockerCalls();
        $this->assertCount(2, $calls, 'Une construction, puis la lecture de l\'identifiant.');
        $this->assertStringStartsWith('build --target production --provenance=false --label ', $calls[0]);
        $this->assertStringEndsWith(' --tag nv5-prod .', $calls[0]);
    }

    public function testPublishNeverBuilds(): void
    {
        $this->assertSame([
            'actions/checkout',
            'Récupérer l\'image testée',
            'Charger l\'image et vérifier que c\'est celle qui a été testée',
            'Se connecter à GHCR',
            'Envoyer l\'image du commit',
            'Envoyer latest si le commit est la tête de main',
            'Se déconnecter de GHCR',
        ], array_map(static fn (string $name): string => explode(' : ', $name)[1], array_keys($this->namedSteps('publish'))), self::CLOSED_LIST);
        // Toutes les lignes du job : une autre image pourrait venir d'un « docker pull », d'un script ou d'un autre outil.
        $this->assertSame([
            '[[ "$TESTED_ID" =~ ^sha256:[0-9a-f]{64}$ ]] || { echo "::error::identifiant de l\'image testée absent ou illisible : « $TESTED_ID »"; exit 1; }',
            'docker load --input "$RUNNER_TEMP/nv5-prod.tar.gz"',
            'id="$(docker image inspect --format \'{{.Id}}\' nv5-prod)" || { echo "::error::l\'artefact ne contient pas nv5-prod"; exit 1; }',
            '[ "$id" = "$TESTED_ID" ] || { echo "::error::image chargée : $id ; image testée : $TESTED_ID ; magasin : $(docker info --format \'{{.Driver}}\')"; exit 1; }',
            'echo "Image testée retrouvée : $id"',
            'docker tag "$TESTED_ID" "$IMAGE:sha-${GITHUB_SHA::7}"',
            'printf \'%s\' "$GITHUB_TOKEN" | docker login ghcr.io --username "$GITHUB_ACTOR" --password-stdin',
            'bash tests/envoyer-image.sh "$IMAGE:sha-${GITHUB_SHA::7}"',
            'head="$(git ls-remote "$GITHUB_SERVER_URL/$GITHUB_REPOSITORY.git" refs/heads/main | cut -f 1)" || { echo "::error::la tête de main n\'a pas pu être lue"; exit 1; }',
            '[[ "$head" =~ ^[0-9a-f]{40}$ ]] || { echo "::error::la tête de main est illisible : « $head »"; exit 1; }',
            'if [ "$head" = "$GITHUB_SHA" ]; then',
            'docker tag "$IMAGE:sha-${GITHUB_SHA::7}" "$IMAGE:latest"',
            'bash tests/envoyer-image.sh "$IMAGE:latest"',
            'else',
            'echo "::notice::main est à $head : latest n\'est pas envoyée pour $GITHUB_SHA"',
            'fi',
            'docker logout ghcr.io',
        ], $this->commandLines('publish'), self::CLOSED_LIST);
    }

    public function testTheImageIdGoesFromTheBuildToPublish(): void
    {
        $this->assertSame(['image-id' => '${{ steps.image.outputs.id }}'], $this->job('docker')['outputs']);
        $build = $this->step('docker', 'Construire l\'image de production');
        $this->assertSame('image', $build['id']);

        $this->assertSame(0, $this->runStep($build, ['FAKE_ID' => self::TESTED])->getExitCode());
        $this->assertSame('id='.self::TESTED."\n", file_get_contents($this->directory.'/output'));
        // Les variables qui le transportent : testOnlyTheseVariablesAreSet.
    }

    public function testTheExportRefusesAnotherImageUnderTheSameName(): void
    {
        $export = $this->step('docker', 'Exporter l\'image testée');

        $this->assertSame(0, $this->runStep($export, ['TESTED_ID' => self::TESTED, 'FAKE_ID' => self::TESTED])->getExitCode());
        $this->assertContains('save nv5-prod', $this->dockerCalls());

        $this->assertSame(1, $this->runStep($export, ['TESTED_ID' => self::TESTED, 'FAKE_ID' => self::OTHER])->getExitCode());
        $this->assertNotContains('save nv5-prod', $this->dockerCalls());
    }

    public function testTheTestedImageIsKeptOneDay(): void
    {
        $upload = $this->step('docker', 'Confier l\'image testée au job publish');

        $this->assertSame('${{ runner.temp }}/nv5-prod.tar.gz', $upload['with']['path']);
        $this->assertSame('error', $upload['with']['if-no-files-found']);
        $this->assertSame(1, $upload['with']['retention-days']);
        // Le même artefact, de la même exécution : aucune autre source n'est donnée.
        $this->assertSame(['name' => $upload['with']['name'], 'path' => '${{ runner.temp }}'], $this->step('publish', 'Récupérer l\'image testée')['with']);
    }

    public function testPublishChecksTheTestedImageId(): void
    {
        $load = $this->step('publish', 'Charger l\'image et vérifier que c\'est celle qui a été testée');
        $image = $this->job('publish')['env']['IMAGE'];
        $loaded = "load --input $this->directory/nv5-prod.tar.gz";

        $this->assertSame(0, $this->runStep($load, ['TESTED_ID' => self::TESTED, 'FAKE_ID' => self::TESTED])->getExitCode());
        $this->assertSame([$loaded, 'tag '.self::TESTED." $image:sha-0123456"], array_values(array_filter($this->dockerCalls(), static fn (string $call): bool => !str_starts_with($call, 'image inspect'))));

        // Une autre image, un identifiant vide (la sortie du job docker a disparu), une image absente de l'artefact : rien n'est étiqueté.
        foreach ([
            ['TESTED_ID' => self::TESTED, 'FAKE_ID' => self::OTHER],
            ['TESTED_ID' => '', 'FAKE_ID' => ''],
            ['TESTED_ID' => self::TESTED, 'FAKE_ID' => ''],
        ] as $case) {
            $process = $this->runStep($load, $case);
            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('::error::', $process->getOutput());
            $this->assertSame([], preg_grep('/^tag /', $this->dockerCalls()));
        }
    }

    public function testLatestOnlyFollowsTheHeadOfMain(): void
    {
        $step = $this->step('publish', 'Envoyer latest si le commit est la tête de main');
        $image = $this->job('publish')['env']['IMAGE'];

        // Le commit est la tête de main.
        $process = $this->runStep($step, ['FAKE_HEAD' => self::COMMIT]);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(["tag $image:sha-0123456 $image:latest", "push $image:latest"], $this->dockerCalls());
        $this->assertSame("ls-remote https://github.example/exemple/depot.git refs/heads/main\n", file_get_contents($this->directory.'/git-calls'));

        // Une ancienne exécution relancée : rien n'échoue, latest ne bouge pas.
        $process = $this->runStep($step, ['FAKE_HEAD' => str_repeat('f', 40)]);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame([], $this->dockerCalls());
        $this->assertStringContainsString('latest n\'est pas envoyée', $process->getOutput());

        // La tête ne peut pas être lue : git échoue, ou ne répond rien.
        foreach ([['FAKE_HEAD' => self::COMMIT, 'FAKE_GIT_CODE' => '128'], ['FAKE_HEAD' => '']] as $case) {
            $process = $this->runStep($step, $case);
            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('::error::la tête de main', $process->getOutput());
            $this->assertSame([], $this->dockerCalls());
        }
    }

    // --- Les droits.

    public function testPublishWaitsForTheTwoOtherJobsAndAPushOnMain(): void
    {
        $this->assertSame(['quality', 'docker'], $this->job('publish')['needs']);
        $this->assertSame(self::ONLY_AFTER_A_PUSH_ON_MAIN, $this->job('publish')['if']);
    }

    public function testOnlyPublishCanWritePackages(): void
    {
        $this->assertSame(['contents' => 'read'], $this->workflow['permissions']);
        // quality et docker n'ont pas de droits à eux (testTheWorkflowAndItsJobsHaveNoOtherSetting) : ils gardent la lecture seule du workflow.
        $this->assertSame(['contents' => 'read', 'packages' => 'write'], $this->job('publish')['permissions']);
    }

    public function testEveryActionIsPinnedBySha(): void
    {
        $uses = array_column($this->steps(), 'uses');

        $this->assertNotSame([], $uses);
        foreach ($uses as $action) {
            $this->assertMatchesRegularExpression('/^[\w.-]+\/[\w.-]+@[0-9a-f]{40}$/', $action);
        }
        // Le commentaire dit la version, pour qu'un humain sache quoi mettre à jour.
        $this->assertSame(\count($uses), preg_match_all('/uses: \S+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/m', $this->text()));
        foreach ($this->workflow['jobs'] as $job) {
            foreach ($job['services'] ?? [] as $service) {
                $this->assertMatchesRegularExpression('/^\w+@sha256:[0-9a-f]{64}$/', $service['image']);
            }
        }
    }

    public function testEveryCheckoutForgetsTheCredentials(): void
    {
        $checkouts = array_filter($this->steps(), static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout@'));

        $this->assertCount(3, $checkouts, 'Un checkout par job.');
        foreach ($checkouts as $checkout) {
            $this->assertSame(['persist-credentials' => false], $checkout['with']);
        }
    }

    // --- Aucun échec masqué, et de quoi comprendre un échec.

    public function testATestThatIsSkippedIsAFailure(): void
    {
        $this->assertStringContainsString('failOnSkipped="true"', (string) file_get_contents(self::ROOT.'/phpunit.dist.xml'));
    }

    public function testTheQualityJobRunsTheAssertionsAndChecksTheirSetting(): void
    {
        $setup = $this->step('quality', 'Installer PHP');

        $this->assertSame('zend.assertions=1', $setup['with']['ini-values']);
        $this->assertSame('pcov', $setup['with']['coverage']);
        $this->assertStringStartsWith('none,', $setup['with']['extensions']);
        $this->assertStringContainsString('zend.assertions ne vaut pas 1', $this->step('quality', 'Vérifier les extensions chargées')['run']);
    }

    public function testAFailureKeepsTheLogsAndTheCapturesFiveDays(): void
    {
        $artifact = $this->step('docker', 'Garder les journaux et les captures');

        $this->assertSame("var/journaux/\nvar/e2e/\n", $artifact['with']['path']);
        $this->assertSame(5, $artifact['with']['retention-days']);
    }

    /** L'artefact est public : un secret écrit par un conteneur n'y entre pas, le reste de la ligne si. */
    public function testTheLogsKeptAfterAFailureShowNoSecret(): void
    {
        $script = <<<'BASH'
            . tests/commun.sh
            preparer_lancement nv5-essai 1 image
            projets="$projet"
            fichiers_compose=(-f compose.prod.yaml)
            journaux_echec() { docker logs un-conteneur; }
            APP_SECRET=secret-de-l-application POSTGRES_PASSWORD=secret-de-la-base MEMBER_PASSWORD=secret-du-membre
            mdp='p@ss;w%rd-x' mdp_url='p%40ss%3Bw%25rd-x'
            demarre=oui
            echec "une panne" "détail : $MEMBER_PASSWORD"
            BASH;
        $log = 'début secret-de-l-application, secret-de-la-base secret-de-la-base "secret-du-membre" p@ss;w%rd-x p%40ss%3Bw%25rd-x PHPSESSID=abc123; fin';
        $environment = ['VERIF_JOURNAUX' => $this->directory.'/journaux', 'VERIF_ETAPES' => '1', 'FAKE_LOG' => $log];

        $process = $this->bash($script, $environment);

        $expected = 'début [masqué], [masqué] [masqué] "[masqué]" [masqué] [masqué] PHPSESSID=[masqué]; fin';
        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString($expected, $process->getErrorOutput(), 'Le journal du job est public aussi.');
        $this->assertStringContainsString("ÉCHEC : une panne\n  détail : [masqué]\n", $process->getErrorOutput());
        $files = glob($this->directory.'/journaux/*/un-conteneur.log') ?: [];
        $this->assertCount(1, $files);
        $this->assertSame($expected."\n", file_get_contents($files[0]));
        // Les journaux sont écrits avant que les conteneurs disparaissent.
        $calls = $this->dockerCalls();
        $this->assertLessThan(
            array_key_first(preg_grep('/ down -v /', $calls) ?: []),
            array_key_first(preg_grep('/^logs un-conteneur$/', $calls) ?: []),
        );
    }

    public function testTheLogsOfTheBrowserSuiteShowNoSecret(): void
    {
        $this->assertSame('[masqué] PHPSESSID=[masqué]; fin', ProductionSite::mask('p@ss PHPSESSID=abc123; fin', ['p@ss']));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function scripts(): array
    {
        $scripts = [];
        foreach (glob(self::ROOT.'/{tests,exploitation}/*.sh', \GLOB_BRACE) ?: [] as $path) {
            $scripts[basename($path)] = [$path];
        }

        return $scripts;
    }

    #[DataProvider('scripts')]
    public function testEveryShellScriptIsValidForTheBashOfThePlatform(string $path): void
    {
        $this->assertStringStartsWith("#!/usr/bin/env bash\n", (string) file_get_contents($path));
        $process = new Process(['bash', '-n', $path]);
        $process->run();
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame(0, $process->getExitCode());
    }

    // --- Lire le workflow.

    private function text(): string
    {
        return (string) file_get_contents(self::FILE);
    }

    /**
     * @return array<string, mixed>
     */
    private function job(string $name): array
    {
        return $this->workflow['jobs'][$name];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function steps(): array
    {
        return array_merge(...array_values(array_map(static fn (array $job): array => array_values($job['steps']), $this->workflow['jobs'])));
    }

    /**
     * Les étapes de tous les jobs, ou d'un seul, par « job : nom ». Une étape sans nom prend celui de son action.
     *
     * @return array<string, array<string, mixed>>
     */
    private function namedSteps(?string $only = null): array
    {
        $steps = [];
        foreach ($this->workflow['jobs'] as $job => $settings) {
            foreach ($settings['steps'] as $step) {
                $name = $job.' : '.($step['name'] ?? explode('@', $step['uses'])[0]);
                $this->assertArrayNotHasKey($name, $steps, 'Deux étapes d\'un job ne portent pas le même nom.');
                if (null === $only || $only === $job) {
                    $steps[$name] = $step;
                }
            }
        }

        return $steps;
    }

    /**
     * Les étapes d'une seule ligne, par nom.
     *
     * @return array<string, string>
     */
    private function singleCommands(string $job): array
    {
        $commands = [];
        foreach ($this->job($job)['steps'] as $step) {
            if (isset($step['run']) && !str_contains($step['run'], "\n")) {
                $commands[$step['name']] = $step['run'];
            }
        }

        return $commands;
    }

    /**
     * @return array<string, mixed>
     */
    private function step(string $job, string $name): array
    {
        foreach ($this->job($job)['steps'] as $step) {
            if (($step['name'] ?? null) === $name) {
                return $step;
            }
        }
        $this->fail(\sprintf('Le job %s n\'a pas d\'étape « %s ».', $job, $name));
    }

    /**
     * Les lignes de commande d'un job, dans l'ordre, sans les commentaires.
     *
     * @return list<string>
     */
    private function commandLines(string $job): array
    {
        $lines = array_map(trim(...), explode("\n", implode("\n", array_column($this->job($job)['steps'], 'run'))));

        return array_values(array_filter($lines, static fn (string $line): bool => '' !== $line && !str_starts_with($line, '#')));
    }

    // --- Exécuter un morceau de script avec de faux « docker » et « git ».

    /**
     * L'étape telle que GitHub la lance : bash -eo pipefail.
     *
     * @param array<string, mixed>  $step
     * @param array<string, string> $environment
     */
    private function runStep(array $step, array $environment): Process
    {
        return $this->bash("set -eo pipefail\n".$step['run'], $environment + [
            'IMAGE' => $this->job('publish')['env']['IMAGE'],
            'GITHUB_SHA' => self::COMMIT,
            'GITHUB_SERVER_URL' => 'https://github.example',
            'GITHUB_REPOSITORY' => 'exemple/depot',
            'GITHUB_REPOSITORY_OWNER' => 'exemple',
            'GITHUB_OUTPUT' => $this->directory.'/output',
            'RUNNER_TEMP' => $this->directory,
        ]);
    }

    /**
     * @param array<string, string> $environment
     */
    private function bash(string $script, array $environment): Process
    {
        (new Filesystem())->remove([$this->directory.'/calls', $this->directory.'/git-calls', $this->directory.'/output']);
        (new Filesystem())->dumpFile($this->directory.'/bin/docker', <<<'BASH'
            #!/usr/bin/env bash
            echo "$*" >> "$FAKE_CALLS"
            case "$*" in
              "image inspect --format {{.Id}} nv5-prod") [ -n "$FAKE_ID" ] && echo "$FAKE_ID" ;;
              "logs un-conteneur") echo "$FAKE_LOG" ;;
              "ps -a "*"{{.Names}}") grep -q ' down -v ' "$FAKE_CALLS" || echo un-conteneur ;;
            esac
            BASH);
        (new Filesystem())->dumpFile($this->directory.'/bin/git', <<<'BASH'
            #!/usr/bin/env bash
            echo "$*" >> "$FAKE_CALLS_GIT"
            [ -z "$FAKE_HEAD" ] || printf '%s\trefs/heads/main\n' "$FAKE_HEAD"
            exit "${FAKE_GIT_CODE:-0}"
            BASH);
        chmod($this->directory.'/bin/docker', 0755);
        chmod($this->directory.'/bin/git', 0755);
        $process = new Process(['bash', '-c', $script], self::ROOT, $environment + [
            'PATH' => $this->directory.'/bin:'.getenv('PATH'),
            'FAKE_CALLS' => $this->directory.'/calls',
            'FAKE_CALLS_GIT' => $this->directory.'/git-calls',
        ]);
        $process->run();

        return $process;
    }

    /**
     * @return list<string>
     */
    private function dockerCalls(): array
    {
        return is_file($this->directory.'/calls') ? file($this->directory.'/calls', \FILE_IGNORE_NEW_LINES) ?: [] : [];
    }
}
