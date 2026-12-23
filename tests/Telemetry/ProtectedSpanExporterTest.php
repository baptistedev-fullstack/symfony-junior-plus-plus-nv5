<?php

namespace App\Tests\Telemetry;

use App\Telemetry\ProtectedSpanExporter;
use App\Telemetry\ProtectedSpanExporterFactory;
use App\Tests\Support\RecordingLogWriter;
use OpenTelemetry\API\Behavior\Internal\Logging;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * L'envoi des traces ne ralentit jamais le site : une collecte en panne est laissée tranquille trente secondes, et un envoi coûte au plus
 * 0,2 seconde, sans nouvel essai.
 */
class ProtectedSpanExporterTest extends TestCase
{
    private RecordingLogWriter $logs;
    /** @var resource|null */
    private $collector;
    /** @var resource */
    private $output;

    protected function setUp(): void
    {
        $this->logs = new RecordingLogWriter();
        Logging::reset();
        Logging::setLogWriter($this->logs);
    }

    protected function tearDown(): void
    {
        Logging::reset();
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT');
        if (null !== $this->collector) {
            proc_terminate($this->collector);
            proc_close($this->collector);
        }
    }

    public function testAFailurePausesExportsForThirtySeconds(): void
    {
        $clock = new MockClock('2027-01-09 12:00:00 UTC');
        $inner = $this->inner(static fn (): FutureInterface => new CompletedFuture(false));
        $exporter = new ProtectedSpanExporter($inner, $clock);

        $this->assertFalse($exporter->export([])->await());
        $this->assertSame(1, $inner->calls);

        $clock->sleep(29);
        $this->assertFalse($exporter->export([])->await());
        $this->assertSame(1, $inner->calls, 'À 29 secondes, la collecte n\'est pas appelée.');

        $clock->sleep(1);
        $this->assertFalse($exporter->export([])->await());
        $this->assertSame(2, $inner->calls, 'À 30 secondes, un nouvel essai.');

        $clock->sleep(29);
        $exporter->export([])->await();
        $this->assertSame(2, $inner->calls, 'Le second échec ouvre une nouvelle pause.');
    }

    public function testExportsResumeAfterThePauseAndStayOpen(): void
    {
        $clock = new MockClock();
        $works = false;
        $inner = $this->inner(static function () use (&$works): FutureInterface {
            return new CompletedFuture($works);
        });
        $exporter = new ProtectedSpanExporter($inner, $clock);

        $exporter->export([])->await();
        $works = true;
        $clock->sleep(30);

        $this->assertTrue($exporter->export([])->await());
        $this->assertTrue($exporter->export([])->await(), 'Un succès n\'ouvre pas de pause.');
        $this->assertSame(3, $inner->calls);
    }

    public function testAnExceptionNeverEscapes(): void
    {
        $failures = [
            'à l\'appel' => static fn (): FutureInterface => throw new \RuntimeException('collecte illisible'),
            'à l\'attente du résultat' => static fn (): FutureInterface => new ErrorFuture(new \RuntimeException('collecte illisible')),
            'une erreur PHP' => static fn (): FutureInterface => throw new \TypeError('collecte illisible'),
        ];
        foreach ($failures as $when => $failure) {
            $inner = $this->inner($failure);
            $exporter = new ProtectedSpanExporter($inner, new MockClock());

            $this->assertFalse($exporter->export([])->await(), $when);
            $this->assertFalse($exporter->export([])->await(), $when);
            $this->assertSame(1, $inner->calls, $when.' : la pause est ouverte.');
        }
    }

    public function testOneWarningPerPauseWithoutAStackTrace(): void
    {
        $clock = new MockClock();
        $exporter = new ProtectedSpanExporter($this->inner(static fn (): FutureInterface => throw new \RuntimeException('détail interne')), $clock);

        for ($i = 0; $i < 5; ++$i) {
            $exporter->export([])->await();
        }
        $this->assertCount(1, $this->logs->records, 'Une ligne pour la pause, pas une par envoi.');

        $clock->sleep(30);
        $exporter->export([])->await();
        $this->assertCount(2, $this->logs->records, 'Une ligne pour la pause suivante.');

        foreach ($this->logs->records as $record) {
            $this->assertSame('warning', $record['level']);
            $this->assertStringContainsString('30 secondes', $record['message']);
            $this->assertStringNotContainsString("\n", $record['message']);
            $this->assertArrayNotHasKey('exception', $record['context'], 'Une exception dans le contexte ferait écrire sa pile d\'appels.');
        }
    }

    public function testARealFrozenServerCostsLessThan300Milliseconds(): void
    {
        // Le noyau accepte la connexion, personne ne répond : une collecte figée (docker compose pause).
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $exporter = $this->exporterTo('http://'.stream_socket_get_name($server, false));
        $spans = $this->spans();

        $start = hrtime(true);
        $exported = $exporter->export($spans)->await();
        $elapsed = (hrtime(true) - $start) / 1e6;

        $this->assertFalse($exported);
        $this->assertLessThan(300, $elapsed);
        $this->assertGreaterThan(150, $elapsed, 'L\'envoi a vraiment attendu la collecte : une réponse immédiate ne prouverait rien.');
        // La preuve que l'envoi a eu lieu : la requête est dans la file du serveur.
        $connection = stream_socket_accept($server, 1);
        $this->assertIsResource($connection);
        $this->assertStringStartsWith('POST /v1/traces ', (string) fgets($connection));

        $start = hrtime(true);
        $exporter->export($spans)->await();
        $this->assertLessThan(20, (hrtime(true) - $start) / 1e6, 'Pendant la pause, un envoi ne coûte rien.');

        $this->assertCount(1, $this->logs->records, 'Les messages internes du SDK ne doublent pas l\'avertissement.');
    }

    public function testAWorkingCollectorReceivesProtobufAndNothingIsLogged(): void
    {
        $exporter = $this->exporterTo('http://127.0.0.1:'.$this->startCollector(200));

        $this->assertTrue($exporter->export($this->spans())->await());

        $this->assertMatchesRegularExpression('~^POST /v1/traces application/x-protobuf [1-9]\d+$~', $this->nextRequest());
        $this->assertSame([], $this->logs->records);
    }

    public function testAnOverloadedCollectorIsAskedOnce(): void
    {
        // 503 est une réponse que le SDK réessaie de lui-même par défaut : chaque essai prendrait du temps au worker.
        $exporter = $this->exporterTo('http://127.0.0.1:'.$this->startCollector(503));

        for ($i = 0; $i < 5; ++$i) {
            $this->assertFalse($exporter->export($this->spans())->await());
        }

        $this->assertStringStartsWith('POST /v1/traces ', $this->nextRequest());
        $this->assertSame('', $this->nextRequest(), 'Un seul envoi, sans nouvel essai.');
        $this->assertCount(1, $this->logs->records);
    }

    public function testTheWarningNamesTheCauseWithoutItsMessage(): void
    {
        $exporter = $this->exporterTo('http://127.0.0.1:'.$this->startCollector(404));
        $exporter->export($this->spans())->await();
        $this->assertStringContainsString('impossible (HTTP 404)', $this->logs->records[0]['message']);

        // Personne n'écoute sur ce port. Le message de l'erreur cite l'adresse, qui peut porter un mot de passe.
        $exporter = $this->exporterTo('http://utilisateur:motdepasse@127.0.0.1:1');
        $exporter->export($this->spans())->await();
        $this->assertStringContainsString('impossible (TransportException)', $this->logs->records[1]['message']);
        $this->assertStringNotContainsString('motdepasse', $this->logs->records[1]['message']);

        new ProtectedSpanExporter($this->inner(static fn (): FutureInterface => throw new \DomainException('détail interne')), new MockClock())->export([])->await();
        $this->assertStringContainsString('impossible (DomainException)', $this->logs->records[2]['message']);
        $this->assertStringNotContainsString('détail interne', $this->logs->records[2]['message']);
    }

    public function testAPartialRefusalDoesNotOpenThePause(): void
    {
        $exporter = $this->exporterTo('http://127.0.0.1:'.$this->startCollector('partiel'));

        for ($i = 0; $i < 3; ++$i) {
            $this->assertFalse($exporter->export($this->spans())->await());
            $this->assertStringStartsWith('POST /v1/traces ', $this->nextRequest(), 'La collecte répond : on continue à lui envoyer les traces.');
        }

        $this->assertCount(1, $this->logs->records, 'Une ligne au plus par période de 30 secondes, pas une par requête du site.');
        $this->assertStringContainsString('La collecte a répondu mais refusé 1 span', $this->logs->records[0]['message']);
        $this->assertStringNotContainsString('impossible', $this->logs->records[0]['message']);
    }

    /**
     * @param \Closure(): FutureInterface<bool> $export
     *
     * @return SpanExporterInterface&object{calls: int}
     */
    private function inner(\Closure $export): SpanExporterInterface
    {
        return new class($export) implements SpanExporterInterface {
            public int $calls = 0;

            /**
             * @param \Closure(): FutureInterface<bool> $export
             */
            public function __construct(private readonly \Closure $export)
            {
            }

            public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
            {
                ++$this->calls;

                return ($this->export)();
            }

            public function shutdown(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }

            public function forceFlush(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }
        };
    }

    private function exporterTo(string $endpoint): SpanExporterInterface
    {
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT='.$endpoint);

        return new ProtectedSpanExporterFactory()->create();
    }

    /**
     * @return list<SpanDataInterface>
     */
    private function spans(): array
    {
        $memory = new InMemoryExporter();
        new TracerProvider(new SimpleSpanProcessor($memory))->getTracer('test')->spanBuilder('essai')->startSpan()->end();

        return array_values($memory->getSpans());
    }

    /**
     * @return int le port de la fausse collecte
     */
    private function startCollector(int|string $mode): int
    {
        $collector = proc_open([\PHP_BINARY, __DIR__.'/collector.php', (string) $mode], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($collector);
        $this->collector = $collector;
        $this->output = $pipes[1];

        return (int) fgets($this->output);
    }

    /**
     * La requête suivante reçue par la fausse collecte, ou une chaîne vide si rien n'arrive en 0,4 seconde.
     */
    private function nextRequest(): string
    {
        $read = [$this->output];
        $write = $except = null;

        return 1 === stream_select($read, $write, $except, 0, 400_000) ? trim((string) fgets($this->output)) : '';
    }
}
