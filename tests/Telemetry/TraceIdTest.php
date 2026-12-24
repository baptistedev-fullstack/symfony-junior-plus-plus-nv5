<?php

namespace App\Tests\Telemetry;

use App\Link\LinkResolver;
use App\Tests\Support\LinkWebTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;

/**
 * Un même identifiant relie la réponse, les journaux et la trace d'une requête.
 *
 * Sur la machine de développement, l'extension manque : le span que l'instrumentation de Symfony ouvrirait est ouvert ici par le SDK. Dans l'image
 * « dev », elle est là : chaque requête ouvre aussi le sien, comme en production.
 */
class TraceIdTest extends LinkWebTestCase
{
    /** @var list<ScopeInterface> */
    private array $scopes = [];
    private InMemoryExporter $exported;
    private TracerProviderInterface $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exported = new InMemoryExporter();
        // Le processeur par lots, celui de la production : il garde les spans jusqu'à un envoi forcé.
        $this->provider = new TracerProvider(new BatchSpanProcessor($this->exported, Clock::getDefault()));
        $this->scopes[] = Configurator::create()->withTracerProvider($this->provider)->activate();
        $this->handler()->clear(); // Les données de démonstration ont écrit au journal avant la trace.
    }

    protected function tearDown(): void
    {
        $this->stopTracing();
        parent::tearDown();
    }

    private function stopTracing(): void
    {
        foreach (array_reverse($this->scopes) as $scope) {
            $scope->detach();
        }
        $this->scopes = [];
    }

    public function testLogsAndResponsesCarryTheTraceId(): void
    {
        $traceId = $this->openSpan();

        $this->client->request('GET', '/zzzzzzz');

        $this->assertResponseStatusCodeSame(404);
        $this->assertResponseHeaderSame('X-Trace-Id', $traceId);
        $records = $this->records();
        $this->assertNotSame([], $records);
        foreach ($records as $record) {
            $this->assertSame($traceId, $record->extra['trace_id'] ?? null, $record->message);
        }
    }

    public function testEveryKindOfPageCarriesTheTraceId(): void
    {
        $traceId = $this->openSpan();
        $code = $this->linksOf('lea@example.com')[0]->getCode();

        foreach (['/sante/vivant' => 200, '/connexion' => 200, '/liens' => 302, '/'.$code => 302, '/zzzzzzz' => 404, '/pas/une/route' => 404] as $path => $status) {
            $this->client->request('GET', $path);
            $this->assertResponseStatusCodeSame($status, $path);
            $this->assertSame([$traceId], $this->client->getResponse()->headers->all('X-Trace-Id'), $path);
        }
    }

    public function testThePageOfA500CarriesTheTraceId(): void
    {
        $traceId = $this->openSpan();
        $this->breakTheResolver();

        $this->client->request('GET', '/aBcDeFg');

        $this->assertResponseStatusCodeSame(500);
        $this->assertResponseHeaderSame('X-Trace-Id', $traceId);
    }

    public function testWithoutAnActiveTraceNothingIsAdded(): void
    {
        $this->stopTracing(); // Avec l'extension, la requête ouvrirait sa propre trace.

        $this->client->request('GET', '/zzzzzzz');

        $this->assertResponseNotHasHeader('X-Trace-Id');
        $records = $this->records();
        $this->assertNotSame([], $records);
        foreach ($records as $record) {
            $this->assertArrayNotHasKey('trace_id', $record->extra, 'Ni valeur vide, ni zéros.');
        }
    }

    public function testTheTraceLeavesAtTheEndOfTheRequest(): void
    {
        $this->provider->getTracer('test')->spanBuilder('en attente')->startSpan()->end();
        $this->assertCount(0, $this->exported->getSpans(), 'Le processeur par lots garde le span.');

        $this->client->request('GET', '/sante/vivant');

        $sent = array_map(static fn (SpanDataInterface $span): string => $span->getName(), $this->exported->getSpans());
        $this->assertContains('en attente', $sent, 'Sans envoi forcé, il attendrait la requête suivante.');
    }

    public function testA404IsAWarningAndA500AnError(): void
    {
        $this->client->disableReboot(); // Le service en panne et le journal servent aux deux requêtes.
        $this->breakTheResolver();

        // Une adresse inconnue du routeur, puis un code que le service en panne ne peut pas lire.
        $this->client->request('GET', '/pas/une/route');
        $this->assertResponseStatusCodeSame(404);
        $this->assertSame([Level::Warning], $this->levels());

        $this->handler()->clear();
        $this->client->request('GET', '/aBcDeFg');
        $this->assertResponseStatusCodeSame(500);

        $levels = $this->levels();
        $this->assertCount(1, $levels);
        $this->assertGreaterThanOrEqual(Level::Error->value, $levels[0]->value);
    }

    private function breakTheResolver(): void
    {
        $failing = $this->createStub(LinkResolver::class);
        $failing->method('resolve')->willThrowException(new \RuntimeException('panne'));
        static::getContainer()->set(LinkResolver::class, $failing);
    }

    private function openSpan(): string
    {
        $span = $this->provider->getTracer('test')->spanBuilder('requête')->startSpan();
        $this->scopes[] = $span->activate();

        return $span->getContext()->getTraceId();
    }

    /**
     * @return list<LogRecord>
     */
    private function records(): array
    {
        return array_values($this->handler()->getRecords());
    }

    private function handler(): TestHandler
    {
        $handler = static::getContainer()->get(TestHandler::class);
        $this->assertInstanceOf(TestHandler::class, $handler);

        return $handler;
    }

    /**
     * Les niveaux des lignes que la production écrirait (warning et plus).
     *
     * @return list<Level>
     */
    private function levels(): array
    {
        $written = array_filter($this->records(), static fn (LogRecord $record): bool => $record->level->value >= Level::Warning->value);

        return array_map(static fn (LogRecord $record): Level => $record->level, array_values($written));
    }
}
