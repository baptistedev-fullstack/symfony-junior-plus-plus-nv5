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
            case "$*" in
              "compose config --volumes") echo database_data ;;
              "compose config") printf 'name: %s\nservices:\n  app:\n    environment:\n      DATABASE_URL: %s\n' "$FAKE_PROJECT" "$FAKE_URL" ;;
              *" pg_dump "*) printf 'copie'; exit "$FAKE_DUMP" ;;
              *" pg_restore --file=/dev/null") cat > /dev/null; exit "$FAKE_READ" ;;
              *" pg_restore --data-only "*) echo "$FAKE_MIGRATIONS" ;;
              *" psql "*"count(*) FROM member"*) [ -n "$FAKE_COUNT" ] && echo "$FAKE_COUNT" ;;
              *" psql "*" --command "*) echo 1 ;;
              *" psql "*) read -r question; echo "$FAKE_LOCK"; cat > /dev/null ;;
              "volume ls "*) printf 'database_data\nloki_data\n' ;;
            esac
            BASH);
        $files->chmod($this->directory.'/bin/docker', 0755);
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
