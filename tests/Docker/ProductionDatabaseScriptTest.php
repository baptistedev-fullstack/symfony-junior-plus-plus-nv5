<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Les refus d'exploitation/base.sh, avec un faux « docker » : ce qui protège une base de l'erreur de quelqu'un. Les restaurations, elles, demandent
 * un vrai PostgreSQL.
 */
class ProductionDatabaseScriptTest extends TestCase
{
    private const string PRODUCTION = 'compose.prod.yaml:compose.observabilite.yaml';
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
              "compose config") printf 'name: essai\nservices:\n  app:\n    environment:\n      DATABASE_URL: %s\n' "$FAKE_URL" ;;
              *" pg_dump "*) printf 'copie'; exit "$FAKE_DUMP" ;;
              *" pg_restore --list") exit "$FAKE_LIST" ;;
              *"split_part"*) echo Version1 ;;
              *" psql "*) echo 'comptes 1' ;;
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
        $this->assertStringContainsString("Projet visé : essai\n", $process->getOutput());
        $this->assertStringNotContainsString('secret', $process->getOutput().$process->getErrorOutput());
        $backups = glob($this->directory.'/sauvegardes/*') ?: [];
        $this->assertCount(2, $backups);
        $this->assertMatchesRegularExpression('/\d{4}-\d\d-\d\d_\d\dh\d\dm\d\d_Version1\.dump$/', $backups[0]);
        $this->assertSame('copie', file_get_contents($backups[0]));
        $this->assertSame(0600, fileperms($backups[0]) & 0777);
        $this->assertStringEqualsFile($this->directory.'/sauvegardes/hier.dump', 'hier');
    }

    public function testAFailedOrUnreadableBackupLeavesNothingBehind(): void
    {
        foreach ([['FAKE_DUMP' => '1'], ['FAKE_LIST' => '1']] as $failure) {
            $process = $this->script(['sauvegarder'], $failure);

            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('Les précédentes sont intactes', $process->getErrorOutput());
            $this->assertSame([$this->directory.'/sauvegardes/hier.dump'], glob($this->directory.'/sauvegardes/*'));
        }
    }

    public function testAnUnreadableFileNeverStopsTheSite(): void
    {
        $process = $this->script(['restaurer', $this->directory.'/sauvegardes/hier.dump'], ['FAKE_LIST' => '1']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringNotContainsString('stop app', $this->calls());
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

        $this->assertSame(0, $this->script(['effacer'], input: "essai\n")->getExitCode());
        $this->assertStringContainsString('compose down --volumes', $this->calls());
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
            'FAKE_LIST' => '0',
        ], $input);
        $process->run();

        return $process;
    }

    private function calls(): string
    {
        return is_file($this->directory.'/calls') ? (string) file_get_contents($this->directory.'/calls') : '';
    }
}
