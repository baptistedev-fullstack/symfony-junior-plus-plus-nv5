<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Yaml\Yaml;

/**
 * compose.observabilite.yaml et observabilite/ : ce qui se lit dans les fichiers (droits, ports, versions, vie privée, tableau de bord).
 * Que les cinq outils marchent ensemble se vérifie sur des conteneurs, avec de vraies requêtes.
 */
class ObservabilityConfigTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';
    private const array TOOLS = ['prometheus', 'loki', 'tempo', 'alloy', 'sources', 'grafana'];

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
     * Compose accepte une liste de réseaux, ou un tableau de réglages par réseau.
     *
     * @param array<string, mixed> $service
     *
     * @return list<string>
     */
    private function networksOf(array $service): array
    {
        $networks = $service['networks'] ?? ['default'];

        return array_is_list($networks) ? $networks : array_keys($networks);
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
        ], $published, 'Grafana, rien de plus.');
    }

    public function testEveryImageIsPinnedByDigest(): void
    {
        $services = $this->services('compose.observabilite.yaml');
        $this->assertEqualsCanonicalizing(['app', ...self::TOOLS], array_keys($services));
        $this->assertArrayNotHasKey('image', $services['app'], "L'image du site reste celle de compose.prod.yaml.");

        foreach (self::TOOLS as $name) {
            $this->assertMatchesRegularExpression('/^(?:(?:grafana|prom)\/)?[a-z]+@sha256:[0-9a-f]{64}$/', $services[$name]['image']);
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
            'syslog-address' => 'udp://${SYSLOG_SUBNET_PREFIX:-10.213.87}.2:1514',
            'syslog-format' => 'rfc5424micro',
            'tag' => 'raccourcisseur',
        ], $app['logging']['options']);
    }

    /**
     * Docker envoie le journal du site à l'adresse d'Alloy, sans passer par un port publié : après un arrêt d'Alloy, Docker Desktop perdait
     * tous les journaux suivants. L'adresse est donc fixe, sur un réseau où Alloy est seul : aucun autre conteneur ne peut la prendre.
     */
    public function testTheSyslogAddressBelongsToAlloyAlone(): void
    {
        $compose = Yaml::parseFile(self::ROOT.'/compose.observabilite.yaml');
        $resolve = static fn (string $value): string => str_replace('${SYSLOG_SUBNET_PREFIX:-10.213.87}', '10.213.87', $value);
        $alloy = $resolve($compose['services']['alloy']['networks']['journaux']['ipv4_address']);

        $this->assertSame("udp://$alloy:1514", $resolve($compose['services']['app']['logging']['options']['syslog-address']));
        $this->assertTrue(IpUtils::checkIp($alloy, $resolve($compose['networks']['journaux']['ipam']['config'][0]['subnet'])));

        foreach ($compose['services'] as $name => $service) {
            $this->assertSame('alloy' === $name, \in_array('journaux', $this->networksOf($service), true), $name);
        }
        $this->assertContains('default', $this->networksOf($compose['services']['alloy']), 'Le site y envoie ses traces.');
    }

    /**
     * Changer le réseau « default » obligerait Compose à le recréer : la base y perdait son nom, et le site tombait quand on ajoutait
     * l'observabilité à une production en marche.
     */
    public function testAddingTheObservabilityLeavesTheNetworkOfTheProductionAlone(): void
    {
        $this->assertArrayNotHasKey('default', Yaml::parseFile(self::ROOT.'/compose.observabilite.yaml')['networks']);
        $this->assertArrayNotHasKey('networks', Yaml::parseFile(self::ROOT.'/compose.prod.yaml'));
        $this->assertArrayNotHasKey('logging', $this->services('compose.prod.yaml')['app']);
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
            // Les images d'Alloy et de Caddy tournent en root par défaut ; les quatre autres ont déjà leur utilisateur.
            $this->assertSame(['alloy' => '473:473', 'sources' => '10001:10001'][$name] ?? null, $service['user'] ?? null, $name);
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

    /**
     * « GET /ingester/shutdown » arrête Loki, et le proxy de Grafana le transmettait, sans compte. Grafana ne joint donc que « sources », qui
     * ne laisse passer que des lectures.
     */
    public function testGrafanaOnlyReachesTheReadOnlyProxy(): void
    {
        $services = $this->services('compose.observabilite.yaml');

        $this->assertSame(['grafana'], $services['grafana']['networks']);
        foreach ($services as $name => $service) {
            if (!\in_array($name, ['grafana', 'sources'], true)) {
                $this->assertNotContains('grafana', $this->networksOf($service), $name);
            }
        }
        $this->assertEqualsCanonicalizing(['default', 'grafana'], $services['sources']['networks']);

        foreach (Yaml::parse($this->file('observabilite/grafana/sources.yaml'))['datasources'] as $source) {
            $this->assertStringStartsWith('http://sources:', $source['url'], $source['name']);
        }
    }

    public function testTheReadOnlyProxyRefusesWhatIsNotOnItsList(): void
    {
        $caddyfile = $this->file('observabilite/Caddyfile');

        $this->assertMatchesRegularExpression('/^\tadmin off$/m', $caddyfile);
        // La règle commune : la liste, sinon 403. Aucun autre chemin vers une source.
        $this->assertStringContainsString("(lecture) {\n\thandle @lecture {\n\t\treverse_proxy {args[0]}\n\t}\n\thandle {\n\t\trespond 403\n\t}\n}", $caddyfile);
        $this->assertSame(1, substr_count($caddyfile, 'reverse_proxy'));
        preg_match_all('/^\timport lecture (\S+)$/m', $caddyfile, $imports);
        $this->assertSame(['loki:3100', 'tempo:3200', 'prometheus:9090'], $imports[1]);

        // L'adresse brute, telle qu'elle part vers la source : « path » la nettoie avant de comparer, et deux lectures différentes de la même
        // adresse ouvrent un contournement.
        $this->assertDoesNotMatchRegularExpression('/^\s*path(_regexp)?\s/m', $caddyfile);
        preg_match_all('/^\s*vars_regexp \{http\.request\.uri\} (\S+)$/m', $caddyfile, $matches);
        $this->assertCount(3, $matches[1]);
        foreach ($matches[1] as $pattern) {
            $this->assertMatchesRegularExpression('/^\^\/.*\(\?:\\\\\?\|\$\)$/', $pattern, 'Ancrée au début et à la fin du chemin.');
            foreach ([
                '/ingester/shutdown', '/ingester/flush_shutdown', '/ingester/prepare_shutdown', '/flush', '/shutdown', '/log_level', '/config', '/metrics',
                '/debug/pprof/profile', '/-/quit', '/-/reload', '/loki/api/v1/push', '/loki/api/v1/delete', '/loki/api/v1/rules', '/api/v1/write',
                '/api/v1/admin/tsdb/delete_series', '/api/v1/otlp/v1/metrics', '/api/overrides', '//ingester/shutdown', '/INGESTER/shutdown',
                '/loki/api/v1/query/../../../../ingester/shutdown', '/loki/api/v1/label/../../../../ingester/shutdown', '/loki/api/v1/label/%2e%2e/values',
                '/loki/api/v1/label/..%2f..%2f..%2f..%2fingester%2fshutdown%3f/values', '/./ingester/shutdown', '/%69ngester/shutdown',
            ] as $path) {
                $this->assertDoesNotMatchRegularExpression('#'.$pattern.'#', $path);
            }
        }
    }

    public function testDataIsKeptOneDay(): void
    {
        $loki = Yaml::parse($this->file('observabilite/loki.yaml'));

        $this->assertContains('--storage.tsdb.retention.time=24h', $this->services('compose.observabilite.yaml')['prometheus']['command']);
        $this->assertContains('--storage.tsdb.retention.size=1GB', $this->services('compose.observabilite.yaml')['prometheus']['command'], "L'âge seul ne borne pas la taille.");
        $this->assertSame('24h', $loki['limits_config']['retention_period']);
        $this->assertTrue($loki['compactor']['retention_enabled'], 'Sans lui, Loki garde tout malgré retention_period.');
        $this->assertStringContainsString('block_retention: 24h', $this->file('observabilite/tempo.yaml'));
    }

    /**
     * Relevé avec 24 h de données : sans bornes, 25 calculs lourds demandés par Grafana, sans compte, prenaient 5,8 Go. Une courbe du tableau
     * de bord lit 509 000 points au plus sur 24 h (un point par minute).
     */
    public function testAVisitorOfGrafanaCannotExhaustTheMachineWithQueries(): void
    {
        $prometheus = $this->services('compose.observabilite.yaml')['prometheus'];

        $this->assertContains('--query.timeout=10s', $prometheus['command']);
        $this->assertContains('--query.max-concurrency=4', $prometheus['command']);
        $this->assertContains('--query.max-samples=2000000', $prometheus['command']);
        $this->assertSame('512m', $prometheus['mem_limit'] ?? null);
    }

    /** Sur 15 minutes, la fenêtre couvre quatre points : un seul plantage y compte plusieurs fois. */
    public function testTheCrashPanelSaysThatACrashCanCountInSeveralPoints(): void
    {
        $descriptions = array_column($this->panels(), 'description', 'title');

        $this->assertStringContainsString('un même plantage peut compter dans plusieurs points', $descriptions['Plantages de workers']);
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
        // Hors de portée de otelcol.processor.attributes : la ressource, les événements du span et son statut.
        preg_match_all('/context\s*=\s*"(\w+)"\s*statements = \[(.*?)\n\t\t\]/s', $alloy, $matches);
        $contexts = array_combine($matches[1], $matches[2]);
        $this->assertEqualsCanonicalizing(['resource', 'span', 'spanevent'], array_keys($contexts));
        foreach ($contexts as $context => $statements) {
            $this->assertStringContainsString('delete_matching_keys(attributes, ', $statements, $context);
            foreach (['user_agent', 'url', 'client', 'network', 'exception', 'http'] as $prefix) {
                $this->assertStringContainsString($prefix, $statements, "$context, $prefix");
            }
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

    /** Sur 24 h, un panneau a un point toutes les quelques minutes : une fenêtre fixe d'une minute perd ce qui tombe entre deux points. */
    public function testNoMeasureHasAFixedWindow(): void
    {
        foreach ($this->promQl() as $title => $expressions) {
            preg_match_all('/\[([^\]]+)\]/', implode("\n", $expressions), $matches);
            foreach ($matches[1] as $window) {
                $this->assertContains($window, ['$__rate_interval', '$__interval'], $title);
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
        $this->assertStringStartsWith('clamp_max(', $expressions['Workers occupés / total'][0]);
    }

    /**
     * Une base figée ne se voit d'abord que sur ces deux panneaux. Sans maximum, une panne de deux minutes tombe entre deux points sur 24 h.
     */
    public function testTheWorkerGaugesShowTheHighestValueBetweenTwoPoints(): void
    {
        foreach (["File d'attente", 'Workers occupés / total'] as $title) {
            foreach ($this->promQl()[$title] as $expression) {
                preg_match_all('/frankenphp_\w+/', $expression, $gauges);
                preg_match_all('/max_over_time\((frankenphp_\w+)\[\$__interval\]\)/', $expression, $maxima);
                $this->assertNotEmpty($gauges[0]);
                $this->assertSame($gauges[0], $maxima[1], $title);
            }

            // Une mesure toutes les 5 secondes : une fenêtre de 5 secondes pourrait être vide, donc afficher un faux zéro.
            $panels = array_column($this->panels(), null, 'title');
            $this->assertSame('10s', $panels[$title]['interval'] ?? null, $title);
        }
        $this->assertStringContainsString('scrape_interval: 5s', $this->file('observabilite/prometheus.yaml'));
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
