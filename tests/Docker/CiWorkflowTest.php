<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * La CI, lue dans .github/workflows/ci.yml : l'image publiée est celle qui a été testée, les droits sont minimaux, aucun échec n'est masqué.
 * Les étapes qui protègent la publication sont exécutées ici, avec un faux « docker ». Le workflow entier ne tourne que sur GitHub.
 */
class CiWorkflowTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';
    private const string FILE = self::ROOT.'/.github/workflows/ci.yml';
    private const string ONLY_AFTER_A_PUSH_ON_MAIN = "github.event_name == 'push' && github.ref == 'refs/heads/main'";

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

    // --- L'image publiée est l'image testée.

    public function testTheProductionImageIsBuiltOnceInTheDockerJob(): void
    {
        $builds = preg_grep('/\bbuild\b/', $this->commandLines('docker'));

        // « docker compose build app » : la cible « dev » (DockerSetupTest).
        $this->assertSame(['docker build \\', 'docker compose build app'], array_values($builds ?: []));
        $this->assertStringContainsString("docker build \\\n  --target production \\\n", $this->script('docker', 'Construire l\'image de production'));
        $this->assertSame([], preg_grep('/\bbuild\b/', $this->commandLines('quality')));
    }

    public function testPublishNeverBuilds(): void
    {
        $this->assertSame([], preg_grep('/\b(?:build|buildx|bake|compose|commit|import)\b/', $this->commandLines('publish')));

        // Une action pourrait construire aussi : seules celles-ci sont permises.
        $actions = array_map(static fn (string $action): string => explode('@', $action)[0], array_column($this->job('publish')['steps'], 'uses'));
        $this->assertSame(['actions/checkout', 'actions/download-artifact'], $actions);
    }

    public function testTheScriptsAndTheBrowserTestTheImageThatIsExported(): void
    {
        $this->assertOrder(
            'docker',
            'docker build',
            'docker compose run --rm -T app php bin/phpunit',
            'bash tests/verifier-image.sh nv5-prod',
            'bash tests/verifier-pannes.sh nv5-prod',
            'php bin/phpunit --testsuite e2e',
            'docker save nv5-prod | gzip',
        );
        $this->assertSame(['E2E_IMAGE' => 'nv5-prod'], $this->step('docker', 'Lancer la suite de navigateur (e2e)')['env']);
        // Une mesure de vitesse n'a pas sa place sur une machine partagée.
        $this->assertStringNotContainsString('comparer-modes', implode("\n", $this->commandLines('docker')));
    }

    public function testTheImageIdGoesFromTheBuildToPublish(): void
    {
        $this->assertSame(['image-id' => '${{ steps.image.outputs.id }}'], $this->job('docker')['outputs']);
        $build = $this->step('docker', 'Construire l\'image de production');
        $this->assertSame('image', $build['id']);

        $id = 'sha256:'.str_repeat('a', 64);
        $this->assertSame(0, $this->runStep($build, ['FAKE_ID' => $id])->getExitCode());
        $this->assertSame("id=$id\n", file_get_contents($this->directory.'/output'));

        $this->assertSame(['TESTED_ID' => '${{ steps.image.outputs.id }}'], $this->step('docker', 'Exporter l\'image testée')['env']);
        $this->assertSame(['TESTED_ID' => '${{ needs.docker.outputs.image-id }}'], $this->step('publish', 'Charger l\'image et vérifier que c\'est celle qui a été testée')['env']);
    }

    public function testTheExportRefusesAnotherImageUnderTheSameName(): void
    {
        $export = $this->step('docker', 'Exporter l\'image testée');
        $tested = 'sha256:'.str_repeat('a', 64);

        $this->assertSame(0, $this->runStep($export, ['TESTED_ID' => $tested, 'FAKE_ID' => $tested])->getExitCode());
        $this->assertContains('save nv5-prod', $this->dockerCalls());

        $this->assertSame(1, $this->runStep($export, ['TESTED_ID' => $tested, 'FAKE_ID' => 'sha256:'.str_repeat('b', 64)])->getExitCode());
        $this->assertNotContains('save nv5-prod', $this->dockerCalls());
    }

    public function testTheTestedImageIsKeptOneDayAndOnlyOnMain(): void
    {
        $upload = $this->step('docker', 'Confier l\'image testée au job publish');

        $this->assertSame(self::ONLY_AFTER_A_PUSH_ON_MAIN, $upload['if']);
        $this->assertSame(self::ONLY_AFTER_A_PUSH_ON_MAIN, $this->step('docker', 'Exporter l\'image testée')['if']);
        $this->assertSame('${{ runner.temp }}/nv5-prod.tar.gz', $upload['with']['path']);
        $this->assertSame('error', $upload['with']['if-no-files-found']);
        $this->assertSame(1, $upload['with']['retention-days']);
        // Le même artefact, de la même exécution : aucune autre source n'est donnée.
        $this->assertSame(['name' => $upload['with']['name'], 'path' => '${{ runner.temp }}'], $this->step('publish', 'Récupérer l\'image testée')['with']);
    }

    public function testPublishChecksTheTestedImageId(): void
    {
        $load = $this->step('publish', 'Charger l\'image et vérifier que c\'est celle qui a été testée');
        $tested = 'sha256:'.str_repeat('a', 64);
        $image = $this->job('publish')['env']['IMAGE'];
        $loaded = "load --input $this->directory/nv5-prod.tar.gz";

        $this->assertSame(0, $this->runStep($load, ['TESTED_ID' => $tested, 'FAKE_ID' => $tested])->getExitCode());
        $this->assertSame([$loaded, "tag $tested $image:sha-0123456", "tag $tested $image:latest"], array_values(array_filter($this->dockerCalls(), static fn (string $call): bool => !str_starts_with($call, 'image inspect'))));

        // Une autre image, un identifiant vide (la sortie du job docker a disparu), une image absente de l'artefact : rien n'est étiqueté.
        foreach ([
            ['TESTED_ID' => $tested, 'FAKE_ID' => 'sha256:'.str_repeat('b', 64)],
            ['TESTED_ID' => '', 'FAKE_ID' => ''],
            ['TESTED_ID' => $tested, 'FAKE_ID' => ''],
        ] as $case) {
            $process = $this->runStep($load, $case);
            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('::error::', $process->getOutput());
            $this->assertSame([], preg_grep('/^tag /', $this->dockerCalls()));
        }

        // La vérification passe avant la connexion et l'envoi, et aucune étape ne court après un échec, sauf la déconnexion.
        $this->assertOrder('publish', 'docker load', 'docker login', 'bash tests/envoyer-image.sh "$IMAGE:sha-${GITHUB_SHA::7}" "$IMAGE:latest"');
        $this->assertSame(['always()'], array_column($this->job('publish')['steps'], 'if'));
        $this->assertSame('always()', $this->step('publish', 'Se déconnecter de GHCR')['if']);
        $this->assertStringNotContainsString('docker push', implode("\n", $this->commandLines('publish')), 'Les envois passent par la boucle de tests/envoyer-image.sh.');
        $this->assertSame('ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv5', $image);
    }

    // --- Les droits.

    public function testPublishWaitsForTheTwoOtherJobsAndAPushOnMain(): void
    {
        $this->assertSame(['quality', 'docker', 'publish'], array_keys($this->workflow['jobs']));
        $this->assertSame(['quality', 'docker'], $this->job('publish')['needs']);
        $this->assertSame(self::ONLY_AFTER_A_PUSH_ON_MAIN, $this->job('publish')['if']);
        $this->assertSame(['push' => ['branches' => ['main']], 'pull_request' => null], $this->workflow['on']);
        foreach (['quality', 'docker'] as $job) {
            $this->assertArrayNotHasKey('if', $this->job($job), $job.' tourne toujours.');
        }
    }

    public function testOnlyPublishCanWritePackages(): void
    {
        $this->assertSame(['contents' => 'read'], $this->workflow['permissions']);
        foreach (['quality', 'docker'] as $job) {
            $this->assertArrayNotHasKey('permissions', $this->job($job), $job.' garde les droits de lecture du workflow.');
        }
        $this->assertSame(['contents' => 'read', 'packages' => 'write'], $this->job('publish')['permissions']);
        $this->assertSame(1, substr_count($this->text(), 'secrets.'), 'Un seul secret, dans publish.');
        $this->assertSame(['GITHUB_TOKEN' => '${{ secrets.GITHUB_TOKEN }}'], $this->step('publish', 'Se connecter à GHCR')['env']);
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
            $this->assertArrayNotHasKey('uses', $job, 'Aucun workflow extérieur.');
            foreach ($job['services'] ?? [] as $service) {
                $this->assertMatchesRegularExpression('/^\w+@sha256:[0-9a-f]{64}$/', $service['image']);
            }
        }
    }

    public function testNoExpressionIsPastedIntoAShell(): void
    {
        // GitHub remplace l'expression AVANT de lancer bash : un nom de branche choisi par un tiers deviendrait du code.
        foreach ($this->steps() as $step) {
            $this->assertStringNotContainsString('${{', $step['run'] ?? '');
        }
        $this->assertStringNotContainsString('github.event.', $this->text());
        $this->assertStringNotContainsString('github.head_ref', $this->text());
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

    public function testNoStepHidesAFailure(): void
    {
        $this->assertStringNotContainsString('continue-on-error', $this->text());
        $this->assertDoesNotMatchRegularExpression('/\|\| *(?:true|:)(?:\s|$)/', $this->text());
        $this->assertStringNotContainsString('set +e', $this->text());
        $this->assertSame('bash', $this->workflow['defaults']['run']['shell'], 'bash -eo pipefail : un échec au milieu d\'un tube compte.');
        foreach ($this->workflow['jobs'] as $name => $job) {
            $this->assertIsInt($job['timeout-minutes'], $name);
        }
    }

    public function testTheQualityJobRunsTheAssertionsAndChecksTheirSetting(): void
    {
        $setup = $this->step('quality', 'Installer PHP');

        $this->assertSame('zend.assertions=1', $setup['with']['ini-values']);
        $this->assertSame('pcov', $setup['with']['coverage']);
        $this->assertStringStartsWith('none,', $setup['with']['extensions']);
        $this->assertStringContainsString('zend.assertions ne vaut pas 1', $this->script('quality', 'Vérifier les extensions chargées'));
    }

    public function testTheQualityJobPreparesTheTestsBeforeUsingThem(): void
    {
        $this->assertOrder('quality', 'composer install', 'importmap:install', 'cache:warmup', 'phpstan analyse');
        $this->assertOrder(
            'quality',
            'doctrine:database:create --env=test',
            'doctrine:migrations:migrate --env=test',
            'doctrine:schema:validate --env=test',
            'bin/phpunit --coverage-clover var/coverage/clover.xml',
            'verifier-couverture.php var/coverage/clover.xml 90',
            'importmap:audit',
            'asset-map:compile',
        );
        // La variable ne suffit pas : c'est config/services.yaml qui donne le client à jeton à AssetMapper (AssetMapperTokenTest le prouve).
        $this->assertSame('${{ github.token }}', $this->step('quality', 'Auditer les dépendances JavaScript')['env']['GITHUB_TOKEN']);
    }

    public function testAFailureKeepsTheLogsAndTheCapturesFiveDays(): void
    {
        $artifact = $this->step('docker', 'Garder les journaux et les captures');

        $this->assertSame('failure()', $artifact['if']);
        $this->assertSame("var/journaux/\nvar/e2e/\n", $artifact['with']['path']);
        $this->assertSame(5, $artifact['with']['retention-days']);
        $this->assertSame('var/journaux', $this->job('docker')['env']['VERIF_JOURNAUX']);
        $this->assertSame('failure()', $this->step('docker', 'Garder les journaux du développement')['if']);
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
            echec "une panne"
            BASH;
        $log = 'début secret-de-l-application, secret-de-la-base secret-de-la-base "secret-du-membre" p@ss;w%rd-x p%40ss%3Bw%25rd-x PHPSESSID=abc123; fin';
        $environment = ['VERIF_JOURNAUX' => $this->directory.'/journaux', 'VERIF_ETAPES' => '1', 'FAKE_LOG' => $log];

        $process = $this->bash($script, $environment);

        $expected = 'début [masqué], [masqué] [masqué] "[masqué]" [masqué] [masqué] PHPSESSID=[masqué]; fin';
        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString($expected, $process->getErrorOutput(), 'Le journal du job est public aussi.');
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

    /**
     * @return array<string, array{string}>
     */
    public static function scripts(): array
    {
        $scripts = [];
        foreach (glob(self::ROOT.'/tests/*.sh') ?: [] as $path) {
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

    private function script(string $job, string $name): string
    {
        return $this->step($job, $name)['run'];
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

    private function assertOrder(string $job, string ...$commands): void
    {
        $text = implode("\n", $this->commandLines($job));
        $previous = -1;
        foreach ($commands as $command) {
            $position = strpos($text, $command, $previous + 1);
            $this->assertNotFalse($position, \sprintf('Dans %s, « %s » manque ou vient trop tôt.', $job, $command));
            $previous = $position;
        }
    }

    // --- Exécuter un morceau de script avec un faux « docker ».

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
            'GITHUB_SHA' => '0123456789abcdef0123456789abcdef01234567',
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
        (new Filesystem())->remove([$this->directory.'/calls', $this->directory.'/output']);
        (new Filesystem())->dumpFile($this->directory.'/bin/docker', <<<'BASH'
            #!/usr/bin/env bash
            echo "$*" >> "$FAKE_CALLS"
            case "$*" in
              "image inspect --format {{.Id}} nv5-prod") [ -n "$FAKE_ID" ] && echo "$FAKE_ID" ;;
              "logs un-conteneur") echo "$FAKE_LOG" ;;
              "ps -a "*"{{.Names}}") grep -q ' down -v ' "$FAKE_CALLS" || echo un-conteneur ;;
            esac
            BASH);
        chmod($this->directory.'/bin/docker', 0755);
        $process = new Process(['bash', '-c', $script], self::ROOT, $environment + [
            'PATH' => $this->directory.'/bin:'.getenv('PATH'),
            'FAKE_CALLS' => $this->directory.'/calls',
        ]);
        $process->run();

        return $process;
    }

    /**
     * @return list<string>
     */
    private function dockerCalls(): array
    {
        return file($this->directory.'/calls', \FILE_IGNORE_NEW_LINES) ?: [];
    }
}
