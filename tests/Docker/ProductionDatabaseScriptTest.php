<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Les refus d'exploitation/base.sh, avec un faux « docker » : ce qui protège une base de l'erreur de quelqu'un. L'étape 13 de verifier-image.sh joue une
 * vraie sauvegarde et une vraie restauration.
 */
class ProductionDatabaseScriptTest extends TestCase
{
    private const string PRODUCTION = 'compose.prod.yaml:compose.observabilite.yaml';
    private const string PROJECT = 'junior-plus-plus-nv5-prod';
    private const string LOCAL_DATABASE = 'postgresql://app:secret@database:5432/app?serverVersion=16';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/nv5-base-'.bin2hex(random_bytes(4));
        $files = new Filesystem();
        $files->mkdir($this->directory.'/sauvegardes');
        $files->dumpFile($this->directory.'/bin/docker', <<<'BASH'
            #!/usr/bin/env bash
            echo "$*" >> "$FAKE/calls"
            [ -z "$FAKE_WARNING" ] || echo "$FAKE_WARNING" >&2
            case "$*" in
              "compose config --volumes") echo database_data ;;
              "compose config") printf 'name: %s\nservices:\n  app:\n    environment:\n      DATABASE_URL: %s\n' "$FAKE_PROJECT" "$FAKE_URL" ;;
              *" pg_dump "*) printf 'copie'; exit "$FAKE_DUMP" ;;
              *" pg_restore --file=/dev/null") cat > /dev/null; exit "$FAKE_READ" ;;
              *" pg_restore --data-only "*) echo "$FAKE_MIGRATIONS" ;;
              *" pg_restore --list") echo '1; 1259 1 TABLE public link app' ;;
              *"ALTER DATABASE"*) echo 0 > "$FAKE/clock"; exit "$FAKE_EXCHANGE" ;;
              *"FROM pg_database"*)
                # L'échange a eu lieu si le script a attendu plus longtemps que PostgreSQL n'en a mis à le finir.
                [ -n "$FAKE_EXCHANGE_ENDS" ] || exit 1
                [ "$(cat "$FAKE/clock")" -gt "$FAKE_EXCHANGE_ENDS" ] && echo fait || echo non ;;
              *" psql "*"count(*) FROM member"*) [ -n "$FAKE_COUNT" ] && echo "$FAKE_COUNT" ;;
              *" psql "*" --command "*) echo 1 ;;
              *" psql "*) read -r question; [ -z "$FAKE_LOCK" ] || echo "$FAKE_LOCK"; [ -z "$FAKE_LOCK_ERROR" ] || { echo "$FAKE_LOCK_ERROR" >&2; exit 2; }; cat > /dev/null ;;
              "volume ls "*) printf 'database_data\nloki_data\n' ;;
            esac
            BASH);
        // Les secondes entières passent sur une fausse horloge : aucun test n'attend pour de vrai.
        $files->dumpFile($this->directory.'/bin/sleep', <<<'BASH'
            #!/usr/bin/env bash
            case "$1" in
              *.*) exec /bin/sleep "$1" ;;
              *) echo $(($(cat "$FAKE/clock" 2> /dev/null || echo 0) + $1)) > "$FAKE/clock" ;;
            esac
            BASH);
        $files->chmod([$this->directory.'/bin/docker', $this->directory.'/bin/sleep'], 0755);
        $files->dumpFile($this->directory.'/sauvegardes/hier.dump', 'hier');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function commands(): array
    {
        return ['sauvegarder' => [['sauvegarder']], 'restaurer' => [['restaurer', 'LICENSE']], 'reprendre' => [['reprendre', 'app_avant_1']], 'effacer' => [['effacer']]];
    }

    /**
     * @param list<string> $command
     */
    #[DataProvider('commands')]
    public function testNothingRunsWithoutTheProductionVariables(array $command): void
    {
        foreach ([false, 'compose.yaml'] as $files) {
            $process = $this->script($command, ['COMPOSE_FILE' => $files]);

            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('ce terminal ne vise pas la production', $process->getErrorOutput());
            $this->assertStringContainsString('export COMPOSE_ENV_FILES=../raccourcisseur.env COMPOSE_FILE='.self::PRODUCTION, $process->getErrorOutput());
            $this->assertSame('', $this->calls(), 'Docker n\'est pas appelé.');
        }
    }

    public function testABackupIsAddedToTheOthers(): void
    {
        $process = $this->script(['sauvegarder']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('Projet visé : '.self::PROJECT."\n", $process->getOutput());
        $this->assertStringNotContainsString('secret', $process->getOutput().$process->getErrorOutput());
        $backups = glob($this->directory.'/sauvegardes/*') ?: [];
        $this->assertCount(2, $backups);
        $this->assertMatchesRegularExpression('/\d{4}-\d\d-\d\d_\d\dh\d\dm\d\d_Version20270101000000\.dump$/', $backups[0]);
        $this->assertSame('copie', file_get_contents($backups[0]));
        $this->assertSame(0600, fileperms($backups[0]) & 0777);
        $this->assertStringEqualsFile($this->directory.'/sauvegardes/hier.dump', 'hier');
    }

    public function testAFailedOrUnreadableBackupLeavesNothingBehind(): void
    {
        foreach ([['FAKE_DUMP' => '1'], ['FAKE_READ' => '1']] as $failure) {
            $process = $this->script(['sauvegarder'], $failure);

            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('Les précédentes sont intactes', $process->getErrorOutput());
            $this->assertSame([$this->directory.'/sauvegardes/hier.dump'], glob($this->directory.'/sauvegardes/*'));
        }
    }

    public function testAnUnreadableFileNeverStopsTheSite(): void
    {
        $process = $this->script(['restaurer', $this->directory.'/sauvegardes/hier.dump'], ['FAKE_READ' => '1']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringNotContainsString('stop app', $this->calls());
    }

    public function testABackupFromAnotherSiteNeverStopsTheSite(): void
    {
        foreach (['', 'Version20200101000000'] as $migrations) {
            $process = $this->script(['restaurer', $this->directory.'/sauvegardes/hier.dump'], ['FAKE_MIGRATIONS' => $migrations]);

            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('ne vient pas de ce site', $process->getErrorOutput());
            $this->assertStringNotContainsString('stop app', $this->calls());
        }
    }

    /** Après une mauvaise mise à jour, les tables comptées pour aider le lecteur peuvent manquer. */
    public function testTheCountIsNeverARequirement(): void
    {
        $process = $this->script(['sauvegarder'], ['FAKE_COUNT' => '']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('contenu impossible à compter', $process->getOutput());
    }

    public function testAnotherOperationInProgressIsRefused(): void
    {
        $process = $this->script(['restaurer', $this->directory.'/sauvegardes/hier.dump'], ['FAKE_LOCK' => 'f']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('est en cours', $process->getErrorOutput());
        $this->assertStringNotContainsString('stop app', $this->calls());
    }

    /** Un « $ » dans le fichier de réglages, par exemple : Compose le dit à chaque commande. */
    public function testAWarningOfComposeIsNotAnotherOperation(): void
    {
        $warning = ['FAKE_WARNING' => 'level=warning msg="The \"cd\" variable is not set. Defaulting to a blank string."'];

        $process = $this->script(['sauvegarder'], $warning);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        // Un verrou vraiment occupé est toujours reconnu.
        $process = $this->script(['sauvegarder'], $warning + ['FAKE_LOCK' => 'f']);
        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('est en cours', $process->getErrorOutput());
    }

    public function testALockThatCannotBeAskedForSaysWhy(): void
    {
        $process = $this->script(['sauvegarder'], ['FAKE_LOCK' => '', 'FAKE_LOCK_ERROR' => 'FATAL:  sorry, too many clients already']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('too many clients already', $process->getErrorOutput());
        $this->assertStringContainsString('le verrou n\'a pas pu être demandé', $process->getErrorOutput());
        $this->assertStringNotContainsString('est en cours', $process->getErrorOutput());
    }

    public function testARefusedExchangeKeepsTheDatabase(): void
    {
        $process = $this->script(['restaurer', $this->directory.'/sauvegardes/hier.dump'], ['FAKE_EXCHANGE' => '1']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString("La base n'a pas changé.", $process->getErrorOutput());
        $this->assertStringContainsString('Le site est arrêté. Pour le relancer : docker compose up -d --wait', $process->getErrorOutput());
        $this->assertStringContainsString('DROP DATABASE IF EXISTS app_restauree', substr($this->calls(), (int) strpos($this->calls(), 'ALTER DATABASE')));
        $this->assertStringNotContainsString("C'est fait", $process->getOutput());
    }

    /** La réponse de PostgreSQL s'est perdue, et chacun des deux changements de nom prend presque ses 3 secondes. */
    public function testAnExchangeThatEndsAfterItsAnswerWasLostIsNotDenied(): void
    {
        $process = $this->script(['reprendre', 'app_avant_1'], ['FAKE_EXCHANGE' => '137', 'FAKE_EXCHANGE_ENDS' => '6']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringNotContainsString("La base n'a pas changé.", $process->getErrorOutput());
        $this->assertMatchesRegularExpression('/L\'échange a eu lieu\. L\'ancienne base est gardée sous le nom app_avant_\d{8}_\d{6}_\d+\./', $process->getErrorOutput());
    }

    public function testAnExchangeNobodyCanCheckIsNotDecided(): void
    {
        $process = $this->script(['reprendre', 'app_avant_1'], ['FAKE_EXCHANGE' => '1', 'FAKE_EXCHANGE_ENDS' => '']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('PostgreSQL ne répond pas. Avant tout, cherchez si la base app_avant_', $process->getErrorOutput());
        $this->assertStringNotContainsString("La base n'a pas changé.", $process->getErrorOutput());
    }

    public function testAnotherProjectMustBeNamedOnPurpose(): void
    {
        $process = $this->script(['sauvegarder'], ['FAKE_PROJECT' => 'autre']);
        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('PROJET=autre', $process->getErrorOutput());

        $this->assertSame(0, $this->script(['sauvegarder'], ['FAKE_PROJECT' => 'autre', 'PROJET' => 'autre'])->getExitCode());
    }

    public function testADatabaseOutsideTheProjectIsRefused(): void
    {
        $process = $this->script(['sauvegarder'], ['FAKE_URL' => 'postgresql://app:secret@ailleurs.example:5432/app']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('PROD_DATABASE_URL', $process->getErrorOutput());
    }

    public function testErasingAsksForTheNameOfTheProject(): void
    {
        $this->assertSame(1, $this->script(['effacer'], input: "oui\n")->getExitCode());
        $this->assertStringNotContainsString('down', $this->calls());

        $this->assertSame(0, $this->script(['effacer'], input: self::PROJECT."\n")->getExitCode());
        $this->assertStringContainsString('compose down --volumes', $this->calls());
        $this->assertStringContainsString('ne cite pas leur fichier : loki_data', $this->script(['effacer'])->getOutput());
    }

    /**
     * @param list<string>                $arguments
     * @param array<string, string|false> $environment
     */
    private function script(array $arguments, array $environment = [], string $input = ''): Process
    {
        $process = new Process(['bash', __DIR__.'/../../exploitation/base.sh', ...$arguments], null, $environment + [
            'PATH' => $this->directory.'/bin:'.getenv('PATH'),
            'COMPOSE_FILE' => self::PRODUCTION,
            'SAUVEGARDES' => $this->directory.'/sauvegardes',
            'FAKE' => $this->directory,
            'FAKE_URL' => self::LOCAL_DATABASE,
            'FAKE_DUMP' => '0',
            'FAKE_READ' => '0',
            'FAKE_LOCK' => 't',
            'FAKE_LOCK_ERROR' => '',
            'FAKE_WARNING' => '',
            'FAKE_EXCHANGE' => '0',
            'FAKE_EXCHANGE_ENDS' => '1000',
            'FAKE_COUNT' => 'comptes 1',
            'FAKE_PROJECT' => self::PROJECT,
            'FAKE_MIGRATIONS' => "Version20261223105505\nVersion20270101000000",
        ], $input);
        $process->run();

        return $process;
    }

    private function calls(): string
    {
        return is_file($this->directory.'/calls') ? (string) file_get_contents($this->directory.'/calls') : '';
    }
}
