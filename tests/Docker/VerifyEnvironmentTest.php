<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;

/**
 * docker/verifier-environnement.php : en prod, le conteneur refuse de démarrer avec une variable vide, un secret public ou court, une adresse de
 * base qui ne s'analyse pas ou un cache qui n'est pas PostgreSQL. Aucune valeur secrète n'est écrite dans les messages.
 */
class VerifyEnvironmentTest extends TestCase
{
    private const string GOOD_SECRET = 'un-secret-de-prod-tire-au-hasard-0123456789abcdef';

    /**
     * @param array<string, string|false> $environment
     *
     * @return array{int, string}
     */
    private function verify(array $environment): array
    {
        $process = new Process([\PHP_BINARY, 'docker/verifier-environnement.php'], \dirname(__DIR__, 2), [
            'APP_SECRET' => self::GOOD_SECRET,
            'DATABASE_URL' => 'postgresql://app:mot-de-passe@database:5432/app?serverVersion=16&charset=utf8',
            'APP_CACHE_DSN' => 'pgsql:host=database;port=5432;dbname=app;user=app;password=mot-de-passe',
            'DEFAULT_URI' => 'http://court.example',
            'SYMFONY_TRUSTED_PROXIES' => false,
            ...$environment,
        ]);
        $process->run();

        return [(int) $process->getExitCode(), $process->getErrorOutput()];
    }

    public function testAGoodEnvironmentStarts(): void
    {
        [$code, $error] = $this->verify([]);

        $this->assertSame(0, $code, $error);
        $this->assertSame('', $error);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredVariables(): iterable
    {
        yield 'APP_SECRET' => ['APP_SECRET'];
        yield 'DATABASE_URL' => ['DATABASE_URL'];
        yield 'APP_CACHE_DSN' => ['APP_CACHE_DSN'];
        yield 'DEFAULT_URI' => ['DEFAULT_URI'];
    }

    #[DataProvider('requiredVariables')]
    public function testAnEmptyOrMissingRequiredVariableIsRefused(string $name): void
    {
        foreach (['', false] as $value) {
            [$code, $error] = $this->verify([$name => $value]);

            $this->assertSame(1, $code);
            $this->assertStringContainsString($name, $error);
            $this->assertStringContainsString('vide', $error);
        }
    }

    /**
     * @return iterable<string, array{string, string|false, int}>
     */
    public static function proxies(): iterable
    {
        yield 'http sans proxy' => ['http://court.example', false, 0];
        yield 'https sans proxy' => ['https://court.example', false, 1];
        yield 'https, proxy vide' => ['https://court.example', '', 1];
        yield 'https, proxy en espaces' => ['https://court.example', '  ', 1];
        yield 'HTTPS en majuscules sans proxy' => ['HTTPS://court.example', false, 1];
        yield 'https avec un sous-réseau' => ['https://court.example', '172.18.0.0/16', 0];
        yield 'https avec une adresse' => ['https://court.example', '10.0.0.5', 0];
        yield 'http avec un proxy' => ['http://court.example', '10.0.0.5', 0];
    }

    #[DataProvider('proxies')]
    public function testAnHttpsSiteNeedsDeclaredProxies(string $uri, string|false $proxies, int $expected): void
    {
        [$code, $error] = $this->verify(['DEFAULT_URI' => $uri, 'SYMFONY_TRUSTED_PROXIES' => $proxies]);

        $this->assertSame($expected, $code, $error);
        if (1 === $expected) {
            $this->assertStringContainsString('SYMFONY_TRUSTED_PROXIES', $error);
            $this->assertStringContainsString('adresse ou le sous-réseau exact du proxy', $error);
            $this->assertStringContainsString('https', $error);
        }
    }

    public function testEveryProblemGetsItsOwnSentence(): void
    {
        [$code, $error] = $this->verify(['APP_SECRET' => '', 'DATABASE_URL' => '', 'APP_CACHE_DSN' => 'mysql:host=x', 'DEFAULT_URI' => '']);

        $this->assertSame(1, $code);
        $this->assertCount(4, array_filter(explode("\n", $error), static fn (string $line): bool => str_contains($line, ' : ')), $error);
        foreach (['APP_SECRET', 'DATABASE_URL', 'APP_CACHE_DSN', 'DEFAULT_URI'] as $name) {
            $this->assertStringContainsString($name, $error);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function committedSecrets(): iterable
    {
        $root = \dirname(__DIR__, 2);
        $found = 0;
        foreach (['.env', '.env.dev', '.env.test'] as $file) {
            $secret = (new Dotenv())->parse((string) file_get_contents($root.'/'.$file), $file)['APP_SECRET'] ?? '';
            if ('' !== $secret) {
                ++$found;
                yield $file => [$secret];
            }
        }
        // Le dépôt a bien des valeurs à refuser : sans elles, ce test ne prouverait rien.
        if (0 === $found) {
            throw new \LogicException('Aucun APP_SECRET commité trouvé.');
        }
    }

    #[DataProvider('committedSecrets')]
    public function testAnAppSecretCommittedInTheRepositoryIsRefusedWithoutBeingRepeated(string $secret): void
    {
        [$code, $error] = $this->verify(['APP_SECRET' => $secret]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('APP_SECRET', $error);
        $this->assertStringContainsString('dépôt', $error);
        $this->assertStringNotContainsString($secret, $error);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function secrets(): iterable
    {
        yield '31 octets' => [str_repeat('k', 31), 1];
        yield '32 octets' => [str_repeat('k', 32), 0];
        yield '30 octets en 15 caractères' => [str_repeat('é', 15), 1];
        yield '32 octets en 16 caractères' => [str_repeat('é', 16), 0];
        yield '32 espaces' => [str_repeat(' ', 32), 1];
    }

    #[DataProvider('secrets')]
    public function testTheSecretMustHaveAtLeast32Bytes(string $secret, int $expected): void
    {
        [$code, $error] = $this->verify(['APP_SECRET' => $secret]);

        $this->assertSame($expected, $code, $error);
        if (1 === $expected) {
            $this->assertStringContainsString('32 octets', $error);
            $this->assertStringNotContainsString($secret, $error);
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function databaseUrls(): iterable
    {
        yield 'mot de passe simple' => ['postgresql://app:simple@database:5432/app?serverVersion=16', 0];
        yield 'caractères encodés' => ['postgresql://app:p%40ss%3Bw%25rd@database:5432/app?serverVersion=16', 0];
        yield 'sans mot de passe' => ['postgresql://app@database:5432/app', 0];
        yield 'arobase non encodé' => ['postgresql://app:p@ss@database:5432/app', 1];
        yield 'pourcentage non encodé' => ['postgresql://app:p%zzd@database:5432/app', 1];
        yield 'pourcentage final non encodé' => ['postgresql://app:motde%@database:5432/app', 1];
        yield 'barre oblique non encodée' => ['postgresql://app:mot/passe@database:5432/app', 1];
        yield 'point d\'interrogation non encodé' => ['postgresql://app:mot?passe@database:5432/app', 1];
        yield 'dièse non encodé' => ['postgresql://app:mot#passe@database:5432/app', 1];
        yield 'pas une adresse' => ['database', 1];
        yield 'sans hôte' => ['postgresql://app:simple@/app', 1];
        yield 'port invalide' => ['postgresql://app:simple@database:port/app', 1];
    }

    #[DataProvider('databaseUrls')]
    public function testTheDatabaseUrlMustBeParsable(string $url, int $expected): void
    {
        [$code, $error] = $this->verify(['DATABASE_URL' => $url]);

        $this->assertSame($expected, $code, $error);
        if (1 === $expected) {
            $this->assertStringContainsString('DATABASE_URL', $error);
            $this->assertStringContainsString('Un caractère spécial du mot de passe doit être encodé, par exemple %40 pour @.', $error);
            $this->assertStringNotContainsString('simple@', $error);
            $this->assertStringNotContainsString('p@ss', $error, 'Le mot de passe n\'est pas répété.');
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function cacheDsns(): iterable
    {
        yield 'pgsql' => ['pgsql:host=database;dbname=app;user=app;password=x', 0];
        yield 'mysql' => ['mysql:host=database;dbname=app', 1];
        yield 'adresse de base' => ['postgresql://app:x@database/app', 1];
        yield 'redis' => ['redis://cache', 1];
        yield 'majuscules' => ['PGSQL:host=database', 1];
    }

    #[DataProvider('cacheDsns')]
    public function testTheCacheMustBePostgres(string $dsn, int $expected): void
    {
        [$code, $error] = $this->verify(['APP_CACHE_DSN' => $dsn]);

        $this->assertSame($expected, $code, $error);
        if (1 === $expected) {
            $this->assertStringContainsString('APP_CACHE_DSN', $error);
            $this->assertStringContainsString('pgsql:', $error);
            $this->assertStringNotContainsString($dsn, $error);
        }
    }

    public function testThePasswordOfTheCacheIsNeverRepeated(): void
    {
        [, $error] = $this->verify(['APP_CACHE_DSN' => 'mysql:host=x;password=tres-secret-0123', 'DATABASE_URL' => 'postgresql://app:p@ss@database/app']);

        $this->assertStringNotContainsString('tres-secret-0123', $error);
        $this->assertStringNotContainsString('ss@database', $error);
    }
}
