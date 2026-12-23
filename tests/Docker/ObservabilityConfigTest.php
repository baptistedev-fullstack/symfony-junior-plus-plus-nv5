<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * compose.observabilite.yaml et observabilite/ : ce qui se lit dans les fichiers (droits, ports, versions, vie privée, tableau de bord).
 * Que les cinq outils marchent ensemble se vérifie sur des conteneurs, avec de vraies requêtes.
 */
class ObservabilityConfigTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';
    private const array TOOLS = ['prometheus', 'loki', 'tempo', 'alloy', 'grafana'];

    private function file(string $path): string
    {
        $content = file_get_contents(self::ROOT.'/'.$path);
        $this->assertIsString($content, $path);

        return $content;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function services(string $path): array
    {
        return Yaml::parseFile(self::ROOT.'/'.$path)['services'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function panels(): array
    {
        $dashboard = json_decode($this->file('observabilite/grafana/exploitation.json'), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($dashboard['panels']);

        return $dashboard['panels'];
    }

    /**
     * Les expressions PromQL du tableau de bord, par titre de panneau.
     *
     * @return array<string, list<string>>
     */
    private function promQl(): array
    {
        $expressions = [];
        foreach ($this->panels() as $panel) {
            if ('prometheus' === $panel['datasource']['uid']) {
                $expressions[$panel['title']] = array_column($panel['targets'], 'expr');
            }
        }
        $this->assertNotEmpty($expressions);

        return $expressions;
    }

    public function testNoServiceMountsTheDockerSocket(): void
    {
        foreach (['compose.prod.yaml', 'compose.observabilite.yaml'] as $path) {
            foreach ($this->services($path) as $name => $service) {
                $this->assertStringNotContainsString('docker.sock', json_encode($service, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), "$path, $name");
            }
        }
        $this->assertStringNotContainsString('docker.sock', $this->file('observabilite/config.alloy'));
    }

    public function testEveryPublishedPortIsLocal(): void
    {
        $published = [];
        foreach ($this->services('compose.observabilite.yaml') as $name => $service) {
            $this->assertArrayNotHasKey('network_mode', $service, $name);
            foreach ($service['ports'] ?? [] as $port) {
                $this->assertStringStartsWith('127.0.0.1:', $port, $name);
                $published[$name][] = $port;
            }
        }

        $this->assertEquals([
            'grafana' => ['127.0.0.1:${GRAFANA_PORT:-3000}:3000'],
            'alloy' => ['127.0.0.1:${SYSLOG_PORT:-11514}:1514/udp'],
        ], $published, 'Grafana et le syslog, rien de plus.');
    }

    public function testEveryImageIsPinnedByDigest(): void
    {
        $services = $this->services('compose.observabilite.yaml');
        $this->assertEqualsCanonicalizing(['app', ...self::TOOLS], array_keys($services));
        $this->assertArrayNotHasKey('image', $services['app'], "L'image du site reste celle de compose.prod.yaml.");

        foreach (self::TOOLS as $name) {
            $this->assertMatchesRegularExpression('/^(grafana|prom)\/[a-z]+@sha256:[0-9a-f]{64}$/', $services[$name]['image']);
        }
    }

    public function testTheAppDependsOnNoObservabilityService(): void
    {
        $app = $this->services('compose.observabilite.yaml')['app'];

        $this->assertEqualsCanonicalizing(['environment', 'logging'], array_keys($app), 'Le second fichier ne change que les traces et le journal du site.');
        $this->assertSame(['migrate'], array_keys($this->services('compose.prod.yaml')['app']['depends_on']));
    }

    public function testTheAppSendsItsTracesAndItsLogToAlloy(): void
    {
        $app = $this->services('compose.observabilite.yaml')['app'];

        $this->assertSame('true', $app['environment']['OTEL_PHP_AUTOLOAD_ENABLED']);
        $this->assertSame('http://alloy:4318', $app['environment']['OTEL_EXPORTER_OTLP_ENDPOINT']);
        $this->assertSame('syslog', $app['logging']['driver']);
        $this->assertSame([
            'syslog-address' => 'udp://127.0.0.1:${SYSLOG_PORT:-11514}',
            'syslog-format' => 'rfc5424micro',
            'tag' => 'raccourcisseur',
        ], $app['logging']['options']);
    }

    /**
     * Grafana est sans compte. Sans ce contrôle, une page web pourrait faire pointer son propre nom de domaine vers 127.0.0.1 (rebinding DNS)
     * et lire les journaux et les traces depuis le navigateur.
     */
    public function testGrafanaOnlyAnswersToItsPublishedAddress(): void
    {
        $grafana = $this->services('compose.observabilite.yaml')['grafana']['environment'];

        $this->assertSame('127.0.0.1', $grafana['GF_SERVER_DOMAIN'] ?? null);
        $this->assertSame('true', $grafana['GF_SERVER_ENFORCE_DOMAIN'] ?? null);
        $this->assertSame('http://127.0.0.1:${GRAFANA_PORT:-3000}/', $grafana['GF_SERVER_ROOT_URL'] ?? null);
    }

    public function testTheAnonymousVisitorOfGrafanaReadsAndChangesNothing(): void
    {
        $grafana = $this->services('compose.observabilite.yaml')['grafana']['environment'];

        $this->assertSame('Viewer', $grafana['GF_AUTH_ANONYMOUS_ORG_ROLE']);
        $this->assertSame('true', $grafana['GF_USERS_VIEWERS_CAN_EDIT'] ?? null, 'Sans lui, Viewer ne peut pas ouvrir Explore.');
        $this->assertSame('false', $grafana['GF_AUTH_BASIC_ENABLED']);
        $this->assertSame('true', $grafana['GF_SECURITY_DISABLE_INITIAL_ADMIN_CREATION']);
        $this->assertSame('false', $grafana['GF_METRICS_ENABLED'] ?? null, 'Les mesures de Grafana lui-même ne servent pas.');
    }

    public function testTheToolsRunWithoutPrivilege(): void
    {
        foreach (self::TOOLS as $name) {
            $service = $this->services('compose.observabilite.yaml')[$name];

            $this->assertTrue($service['read_only'], $name);
            $this->assertSame(['ALL'], $service['cap_drop'], $name);
            $this->assertSame(['no-new-privileges:true'], $service['security_opt'], $name);
            // L'image d'Alloy tourne en root par défaut ; les quatre autres ont déjà leur utilisateur.
            $this->assertSame('alloy' === $name ? '473:473' : null, $service['user'] ?? null, $name);
        }
    }

    public function testNoToolReportsToItsVendor(): void
    {
        $services = $this->services('compose.observabilite.yaml');

        $this->assertContains('--disable-reporting', $services['alloy']['command']);
        $this->assertFalse(Yaml::parse($this->file('observabilite/loki.yaml'))['analytics']['reporting_enabled']);
        $this->assertFalse(Yaml::parse($this->file('observabilite/tempo.yaml'))['usage_report']['reporting_enabled']);
        foreach ([
            'GF_ANALYTICS_REPORTING_ENABLED' => 'false',
            'GF_ANALYTICS_CHECK_FOR_UPDATES' => 'false',
            'GF_ANALYTICS_CHECK_FOR_PLUGIN_UPDATES' => 'false',
            'GF_NEWS_NEWS_FEED_ENABLED' => 'false',
            'GF_PLUGINS_PREINSTALL_DISABLED' => 'true',
            'GF_PLUGINS_PUBLIC_KEY_RETRIEVAL_DISABLED' => 'true',
        ] as $name => $value) {
            $this->assertSame($value, $services['grafana']['environment'][$name] ?? null, $name);
        }
    }

    public function testDataIsKeptOneDay(): void
    {
        $loki = Yaml::parse($this->file('observabilite/loki.yaml'));

        $this->assertContains('--storage.tsdb.retention.time=24h', $this->services('compose.observabilite.yaml')['prometheus']['command']);
        $this->assertSame('24h', $loki['limits_config']['retention_period']);
        $this->assertTrue($loki['compactor']['retention_enabled'], 'Sans lui, Loki garde tout malgré retention_period.');
        $this->assertStringContainsString('block_retention: 24h', $this->file('observabilite/tempo.yaml'));
    }

    public function testAlloyRemovesTheVisitorFromTheTraces(): void
    {
        $alloy = $this->file('observabilite/config.alloy');

        foreach (['user_agent.original', 'url.full', 'url.query', 'client.address', 'network.peer.address'] as $attribute) {
            $this->assertMatchesRegularExpression('/key\s*=\s*"'.preg_quote($attribute, '/').'"\s*action\s*=\s*"delete"/', $alloy, $attribute);
        }
        foreach (['request', 'response'] as $side) {
            $this->assertStringContainsString('^http\\\\.'.$side.'\\\\.header\\\\.', $alloy, "En-têtes : $side.");
        }
        // Ceux-là sont dans les événements du span et dans son statut, hors de portée de otelcol.processor.attributes.
        foreach (['exception.message', 'exception.stacktrace'] as $attribute) {
            $this->assertStringContainsString('delete_key(attributes, \"'.$attribute.'\")', $alloy);
        }
        $this->assertStringContainsString('set(status.message, \"\")', $alloy);
    }

    /**
     * Docker coupe une ligne tous les 16 Kio et l'identifiant de trace est à la fin : sans recollage, le message d'une longue erreur ne se
     * retrouverait pas par trace_id.
     */
    public function testLongLogLinesAreReceivedWholeAndJoinedBeforeTheTraceIdIsRead(): void
    {
        $alloy = $this->file('observabilite/config.alloy');

        $this->assertStringContainsString('max_message_length = 65000', $alloy, 'Un morceau de 16 Kio et son en-tête syslog ; le défaut est de 8 Kio.');
        $this->assertGreaterThan(strpos($alloy, 'stage.multiline'), strpos($alloy, 'stage.regex'));
        $this->assertStringNotContainsString('stage.labels', $alloy, 'trace_id en étiquette créerait un flux par requête.');
    }

    public function testTheThreeSourcesAreLinked(): void
    {
        $sources = array_column(Yaml::parse($this->file('observabilite/grafana/sources.yaml'))['datasources'], null, 'uid');

        $this->assertEqualsCanonicalizing(['prometheus', 'loki', 'tempo'], array_keys($sources));
        $this->assertSame('tempo', $sources['prometheus']['jsonData']['exemplarTraceIdDestinations'][0]['datasourceUid']);
        $this->assertSame('loki', $sources['tempo']['jsonData']['tracesToLogsV2']['datasourceUid']);
        $this->assertSame('tempo', $sources['loki']['jsonData']['derivedFields'][0]['datasourceUid']);
    }

    public function testEveryDashboardPanelUsesAProvisionedSource(): void
    {
        $sources = array_column(Yaml::parse($this->file('observabilite/grafana/sources.yaml'))['datasources'], 'type', 'uid');

        foreach ($this->panels() as $panel) {
            $this->assertNotEmpty($panel['targets'], $panel['title']);
            foreach ([$panel, ...$panel['targets']] as $element) {
                $this->assertArrayHasKey($element['datasource']['uid'], $sources, $panel['title']);
                $this->assertSame($sources[$element['datasource']['uid']], $element['datasource']['type'], $panel['title']);
            }
        }
    }

    public function testCaddyMeasuresAreFilteredOnTheHandlerThatRunsPhp(): void
    {
        foreach ($this->promQl() as $title => $expressions) {
            foreach ($expressions as $expression) {
                preg_match_all('/caddy_http_\w+(\{[^}]*\})?/', $expression, $matches);
                foreach ($matches[1] as $selector) {
                    $this->assertStringContainsString('handler="php"', $selector, $title);
                }
            }
        }
    }

    public function testOnly5xxCountAsErrors(): void
    {
        $expressions = implode("\n", array_merge(...array_values($this->promQl())));
        preg_match_all('/code=~?"[^"]*"/', $expressions, $matches);

        $this->assertSame(['code=~"5.."'], array_values(array_unique($matches[0])));
    }

    /**
     * Relevé avec la base figée, 16 workers et 41 requêtes : en mode worker, « frankenphp_queue_depth » reste à 0 (la file est dans
     * « frankenphp_worker_queue_depth ») et « frankenphp_busy_workers » vaut 41, car il compte aussi les requêtes en attente.
     */
    public function testTheWorkerPanelsFollowWhatFrankenPhpReallyCounts(): void
    {
        $expressions = $this->promQl();

        $this->assertStringContainsString('frankenphp_worker_queue_depth', $expressions["File d'attente"][0]);
        $this->assertStringStartsWith('clamp_max(sum(frankenphp_busy_workers), scalar(sum(frankenphp_total_workers)))', $expressions['Workers occupés / total'][0]);
    }

    public function testEveryMeasureShowsZeroWithoutTraffic(): void
    {
        foreach ($this->promQl() as $title => $expressions) {
            foreach ($expressions as $expression) {
                $this->assertStringContainsString('vector(0)', $expression, $title);
            }
        }
    }
}
