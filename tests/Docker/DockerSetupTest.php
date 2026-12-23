<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Ce que le brief demande de l'image et de Compose, lu dans les fichiers : cibles du Dockerfile, utilisateur sans privilège, ports locaux,
 * système de fichiers en lecture seule. La construction et le démarrage réels sont essayés par tests/verifier-image.sh.
 */
class DockerSetupTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    private function file(string $path): string
    {
        $content = file_get_contents(self::ROOT.'/'.$path);
        $this->assertIsString($content, $path);

        return $content;
    }

    /**
     * @return array<string, mixed>
     */
    private function yaml(string $path): array
    {
        return Yaml::parseFile(self::ROOT.'/'.$path);
    }

    private function production(): string
    {
        $dockerfile = $this->file('Dockerfile');

        return substr($dockerfile, (int) strrpos($dockerfile, ' AS production'));
    }

    public function testTheDockerfileHasFourTargetsAndTheLastIsTheDefault(): void
    {
        $this->assertSame(4, preg_match_all('/^FROM /m', $this->file('Dockerfile')), 'Quatre FROM, pas un de plus.');
        preg_match_all('/^FROM \S+ AS (\w+)$/m', $this->file('Dockerfile'), $matches);

        $this->assertSame(['base', 'dev', 'build', 'production'], $matches[1]);
    }

    public function testTheBaseIsPinnedByDigestWithItsTagInAComment(): void
    {
        $dockerfile = $this->file('Dockerfile');

        $this->assertSame(1, preg_match_all('/^FROM dunglas\/frankenphp@sha256:[0-9a-f]{64} AS base$/m', $dockerfile));
        $this->assertStringContainsString('dunglas/frankenphp:1.13.5-php8.5.12-trixie', $dockerfile);
        $this->assertMatchesRegularExpression('/^\s*image: postgres@sha256:[0-9a-f]{64}$/m', $this->file('compose.prod.yaml'));
    }

    public function testTheExtensionsAreInstalledAndTheCapabilityOfTheBinaryIsRemoved(): void
    {
        $dockerfile = $this->file('Dockerfile');

        $this->assertMatchesRegularExpression('/install-php-extensions[^\n]*\bintl\b[^\n]*\bpdo_pgsql\b[^\n]*\bopcache\b[^\n]*\bopentelemetry\b/', $dockerfile);
        // Un binaire qui porte des capacités refuse de démarrer sous no-new-privileges ou cap_drop: ALL.
        $this->assertStringContainsString('setcap -r /usr/local/bin/frankenphp', $dockerfile);
        $this->assertDoesNotMatchRegularExpression('/setcap (?!-r)/', $dockerfile);
    }

    public function testTheProductionTargetRunsAsUser10001AndNeverAsRootAfterwards(): void
    {
        $production = $this->production();

        $this->assertMatchesRegularExpression('/useradd[^\n]*--uid 10001/', $this->file('Dockerfile'));
        $this->assertMatchesRegularExpression('/^USER 10001$/m', $production);
        $this->assertDoesNotMatchRegularExpression('/^USER (?!10001$)/m', $production);
        $this->assertGreaterThan(strrpos($production, 'USER 10001'), strpos($production, 'ENTRYPOINT'));
        $this->assertStringContainsString('EXPOSE 8080', $production);
        $this->assertStringContainsString('FRANKENPHP_CONFIG="worker ./public/index.php"', $production);
    }

    public function testTheProductionTargetKeepsNothingButWhatRunsTheSite(): void
    {
        $production = $this->production();

        $this->assertStringContainsString('COPY --from=build', $production);
        $this->assertStringNotContainsString('composer', $production);
        $this->assertDoesNotMatchRegularExpression('/^COPY (?!--from=build)/m', $production, 'Pas de COPY du dépôt dans la cible finale.');
    }

    public function testTheBuildStageCompilesAssetsAndWarmsTheCache(): void
    {
        $dockerfile = $this->file('Dockerfile');

        $this->assertStringContainsString('importmap:install', $dockerfile);
        $this->assertStringContainsString('asset-map:compile', $dockerfile);
        $this->assertGreaterThan(strpos($dockerfile, 'importmap:install'), strpos($dockerfile, 'asset-map:compile'));
        $this->assertStringContainsString('cache:warmup', $dockerfile);
        $this->assertStringContainsString('--no-dev', $dockerfile);
        $this->assertStringContainsString('rm -r src/DataFixtures', $dockerfile);
    }

    public function testNoSecretFileEntersTheImage(): void
    {
        $ignore = $this->file('.dockerignore');

        foreach (['.env.local*', '.env.*.local*', 'config/secrets/**/*.decrypt.private.php', '.git', 'var', 'vendor'] as $path) {
            $this->assertStringContainsString($path, $ignore);
        }
    }

    public function testTheCaddyfileHasTwoPortsAndNoAdminApi(): void
    {
        $caddyfile = $this->file('docker/Caddyfile');

        $this->assertMatchesRegularExpression('/^\tadmin off$/m', $caddyfile);
        $this->assertMatchesRegularExpression('/^\tmetrics$/m', $caddyfile);
        $this->assertMatchesRegularExpression('/^:8080 \{$/m', $caddyfile);
        $this->assertMatchesRegularExpression('/^:9180 \{\n\thandle \/metrics \{\n\t\tmetrics\n\t\}\n/m', $caddyfile, '/metrics seul sur le port 9180.');
        $this->assertStringContainsString("\thandle {\n\t\trespond 404\n\t}", $caddyfile, 'Toute autre adresse du port 9180 : 404.');
        $this->assertStringContainsString('{$FRANKENPHP_CONFIG}', $caddyfile);
        $this->assertMatchesRegularExpression('/^\t\tmax_wait_time 5s$/m', $caddyfile);
        $this->assertStringContainsString('php_server', $caddyfile);
    }

    public function testTracesAreOffByDefaultAndGoThroughTheProtectedExporter(): void
    {
        $production = $this->production();

        foreach ([
            'OTEL_PHP_AUTOLOAD_ENABLED=false',
            'OTEL_TRACES_EXPORTER=protected',
            'OTEL_METRICS_EXPORTER=none',
            'OTEL_LOGS_EXPORTER=none',
            'OTEL_PROPAGATORS=none',
            'OTEL_TRACES_SAMPLER=traceidratio',
            'OTEL_TRACES_SAMPLER_ARG=1',
            'OTEL_SERVICE_NAME=raccourcisseur',
        ] as $setting) {
            $this->assertMatchesRegularExpression('/^(?:ENV |    )'.preg_quote($setting, '/').'(?: \\\\)?$/m', $production, $setting);
        }
    }

    public function testTheVisitorIsRemovedFromEveryCaddyLog(): void
    {
        $caddyfile = $this->file('docker/Caddyfile');
        $global = substr($caddyfile, 0, (int) strpos($caddyfile, "\n:8080 {"));

        // Dans les options globales : une erreur de Caddy, qui n'est pas dans le journal d'accès, décrit aussi la requête.
        foreach (['request>remote_ip', 'request>remote_port', 'request>client_ip', 'request>headers', 'resp_headers>Location', 'resp_headers>Set-Cookie'] as $field) {
            $this->assertMatchesRegularExpression('/^\t\t\t'.preg_quote($field, '/').' delete$/m', $global, $field);
        }
        $this->assertStringContainsString('request>uri regexp \?.*$ ""', $global);
        $this->assertMatchesRegularExpression('/^\tlog$/m', substr($caddyfile, \strlen($global)), 'Aucun autre journal, qui échapperait au filtre.');
    }

    public function testThePhpSettingsOfProduction(): void
    {
        $ini = $this->file('docker/php-prod.ini');

        $this->assertMatchesRegularExpression('/^opcache\.validate_timestamps\s*=\s*0$/m', $ini);
        $this->assertMatchesRegularExpression('/^expose_php\s*=\s*Off$/m', $ini);
        // Mesuré : max_execution_time ne libère pas un worker bloqué dans la base figée. Le réglage ne promet rien qu'il ne tient pas.
        $this->assertDoesNotMatchRegularExpression('/^\s*max_execution_time/m', $ini);
    }

    public function testTheEntryPointChecksTheEnvironmentThenRunsWhatItIsGiven(): void
    {
        $entry = $this->file('docker/entrypoint.sh');

        $this->assertStringStartsWith("#!/bin/sh\n", $entry);
        $this->assertStringContainsString('php /app/docker/verifier-environnement.php', $entry);
        $this->assertGreaterThan(strpos($entry, 'verifier-environnement.php'), strpos($entry, 'exec docker-php-entrypoint "$@"'));
        $this->assertStringContainsString('ENTRYPOINT ["/app/docker/entrypoint.sh"]', $this->file('Dockerfile'));
    }

    public function testTheProductionComposeRunsTheThreeServicesAlone(): void
    {
        $compose = $this->yaml('compose.prod.yaml');

        $this->assertSame(['database', 'migrate', 'app'], array_keys($compose['services']));
        $this->assertSame('junior-plus-plus-nv5-prod', $compose['name']);
        $this->assertNotSame($this->yaml('compose.yaml')['name'], $compose['name'], 'Les volumes du développement et ceux-ci ne se mélangent pas.');
        $this->assertArrayNotHasKey('build', $compose['services']['app'], 'Utilisable seul : une image, pas de dossier source.');
        $this->assertStringStartsWith('${IMAGE:-', $compose['services']['app']['image']);
        $this->assertSame($compose['services']['app']['image'], $compose['services']['migrate']['image'], 'Même image.');
        $this->assertSame(['php', 'bin/console', 'doctrine:migrations:migrate', '--no-interaction'], $compose['services']['migrate']['command']);
        $this->assertSame('no', $compose['services']['migrate']['restart']);
        $this->assertSame('service_completed_successfully', $compose['services']['app']['depends_on']['migrate']['condition']);
        $this->assertSame('service_healthy', $compose['services']['migrate']['depends_on']['database']['condition']);
    }

    public function testTheAppRunsReadOnlyWithoutCapabilitiesOrNewPrivileges(): void
    {
        $services = $this->yaml('compose.prod.yaml')['services'];

        foreach (['app', 'migrate'] as $name) {
            $this->assertTrue($services[$name]['read_only'], $name);
            $this->assertSame(['ALL'], $services[$name]['cap_drop'], $name);
            $this->assertSame(['no-new-privileges:true'], $services[$name]['security_opt'], $name);
            $this->assertArrayNotHasKey('user', $services[$name], 'L\'utilisateur est celui de l\'image.');
            $this->assertArrayNotHasKey('privileged', $services[$name]);
            $this->assertArrayNotHasKey('cap_add', $services[$name]);
            $paths = array_map(static fn (string $tmpfs): string => explode(':', $tmpfs)[0], $services[$name]['tmpfs']);
            foreach (['/tmp', '/data', '/config'] as $path) {
                $this->assertContains($path, $paths, $name);
            }
            foreach ($services[$name]['tmpfs'] as $tmpfs) {
                $this->assertStringContainsString('uid=10001', $tmpfs, 'Un dossier temporaire que l\'utilisateur de l\'image peut écrire.');
            }
        }
    }

    public function testThePortsStayOnTheLocalMachineAndMetricsAreNeverPublished(): void
    {
        foreach (['compose.yaml', 'compose.prod.yaml', 'compose.override.yaml'] as $file) {
            foreach ($this->yaml($file)['services'] as $service) {
                foreach ($service['ports'] ?? [] as $port) {
                    $this->assertStringStartsWith('127.0.0.1:', (string) $port, $file);
                    $this->assertStringNotContainsString('9180', (string) $port, $file.' ne publie pas les mesures.');
                    $this->assertNotSame('5432', explode(':', (string) $port)[1], $file.' ne publie jamais 5432, la base d\'un autre projet.');
                }
            }
        }
        $this->assertSame(['127.0.0.1:${APP_PORT:-8080}:8080'], $this->yaml('compose.prod.yaml')['services']['app']['ports']);
    }

    public function testTheTwoSecretsAreMandatoryAndNotWrittenInTheRepository(): void
    {
        $compose = $this->file('compose.prod.yaml');

        $this->assertStringContainsString('${APP_SECRET:?', $compose);
        $this->assertStringContainsString('${POSTGRES_PASSWORD:?', $compose);
        $this->assertDoesNotMatchRegularExpression('/(?:APP_SECRET|POSTGRES_PASSWORD):\s+["\']?+(?!\$\{)\S/m', $compose);
    }

    public function testTheHealthcheckUsesTheLivenessRouteOnTheSitePort(): void
    {
        $healthcheck = $this->yaml('compose.prod.yaml')['services']['app']['healthcheck']['test'];

        $this->assertContains('http://127.0.0.1:8080/sante/vivant', $healthcheck);
        $this->assertStringContainsString('HEALTHCHECK', $this->file('Dockerfile'));
        $this->assertStringContainsString('/sante/vivant', $this->file('Dockerfile'));
    }

    public function testTheDatabaseHealthcheckAsksOverTcpNotThroughTheSocket(): void
    {
        // Sans -h, pg_isready répond par le socket pendant l'initialisation d'un volume neuf, avant l'ouverture du port TCP : « migrate » partirait trop tôt.
        $test = $this->yaml('compose.prod.yaml')['services']['database']['healthcheck']['test'];

        $this->assertContains('127.0.0.1', $test);
        $this->assertSame(['-h', '127.0.0.1'], \array_slice($test, (int) \array_search('-h', $test, true), 2));
    }

    public function testTheDefaultCacheDsnNamesEverySettingTheCheckerAllows(): void
    {
        // Le DSN par défaut les contient tous : un « ;nom= » ajouté par un mot de passe est donc toujours vu comme un doublon.
        $dsn = $this->yaml('compose.prod.yaml')['x-environnement']['APP_CACHE_DSN'];

        foreach (['host', 'port', 'dbname', 'user', 'sslmode', 'password'] as $name) {
            $this->assertStringContainsString(';'.$name.'=', ';'.substr($dsn, \strlen('${PROD_APP_CACHE_DSN:-pgsql:')), $name);
        }
    }

    public function testTheSiteAndTheDatabaseComeBackAfterAStopButTheMigrationRunsOnce(): void
    {
        $services = $this->yaml('compose.prod.yaml')['services'];

        $this->assertSame('unless-stopped', $services['app']['restart']);
        $this->assertSame('unless-stopped', $services['database']['restart']);
        $this->assertSame('no', $services['migrate']['restart']);
    }

    public function testNothingInTheImageCanBeModifiedByTheApplicationUser(): void
    {
        $this->assertMatchesRegularExpression('/^RUN chmod -R go-w \/app$/m', $this->file('Dockerfile'));
    }

    public function testTheProductionComposeDoesNotClaimThatSymfonyWritesNothing(): void
    {
        $compose = $this->file('compose.prod.yaml');

        $this->assertStringNotContainsString("n'écrit rien dans var/", $compose);
        $this->assertStringContainsString('var/cache/prod/pools/system', $compose, 'Ce que Symfony voudrait écrire est dit.');
    }

    public function testTheDevelopmentComposeBuildsTheDevTarget(): void
    {
        $app = $this->yaml('compose.yaml')['services']['app'];

        $this->assertSame('dev', $app['build']['target']);
    }
}
