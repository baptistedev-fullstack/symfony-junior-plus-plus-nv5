<?php

namespace App\Tests\Telemetry;

use App\Telemetry\MissingExtensionResolver;
use App\Telemetry\ProtectedSpanExporter;
use App\Telemetry\ProtectedSpanExporterFactory;
use App\Tests\Support\RecordingLogWriter;
use OpenTelemetry\API\Behavior\Internal\Logging;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Trace\ExporterFactory;
use OpenTelemetry\SDK\Trace\TracerProviderFactory;
use PHPUnit\Framework\TestCase;

/**
 * L'exporteur « protected » est trouvé par OTEL_TRACES_EXPORTER, et l'absence de l'extension ne se voit pas.
 */
class TelemetryRegistrarTest extends TestCase
{
    protected function tearDown(): void
    {
        Logging::reset();
        putenv('OTEL_TRACES_EXPORTER');
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT');
    }

    public function testTheRegistrarIsDiscovered(): void
    {
        $this->assertInstanceOf(ProtectedSpanExporterFactory::class, Registry::spanExporterFactory('protected'));

        putenv('OTEL_TRACES_EXPORTER=protected');
        $this->assertInstanceOf(ProtectedSpanExporter::class, new ExporterFactory()->create());
    }

    public function testAConfigurationErrorStaysVisible(): void
    {
        // Seuls les échecs d'envoi sont tus (l'exporteur protégé les dit lui-même) : une adresse fausse doit se voir au démarrage.
        $logs = new RecordingLogWriter();
        Logging::reset();
        Logging::setLogWriter($logs);
        putenv('OTEL_TRACES_EXPORTER=protected');
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT=alloy 4318');

        new TracerProviderFactory()->create();

        $this->assertCount(1, $logs->records);
        $this->assertSame('Unable to create exporter', $logs->records[0]['message']);
        $this->assertStringContainsString('alloy 4318', $logs->records[0]['context']['exception']->getMessage());
    }

    public function testNothingBreaksWithoutTheExtension(): void
    {
        // Un processus neuf : les paquets d'instrumentation s'enregistrent (et avertissent) au chargement de Composer.
        $code = 'require $argv[1]; echo OpenTelemetry\SDK\Sdk::isInstrumentationDisabled("pdo") ? "coupée" : "active", " ", OpenTelemetry\SDK\Sdk::isInstrumentationDisabled("symfony") ? "coupée" : "active";';
        $process = proc_open(
            [\PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r', $code, '--', \dirname(__DIR__, 2).'/vendor/autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);

        $this->assertSame(0, proc_close($process));
        $this->assertSame('', $errors);
        // L'image de développement a l'extension : les instrumentations y restent actives.
        $this->assertSame(\extension_loaded('opentelemetry') ? 'active active' : 'coupée coupée', $output);
    }

    public function testOnlyTheListOfInstrumentationsIsAnswered(): void
    {
        $resolver = new MissingExtensionResolver();

        $this->assertSame(!\extension_loaded('opentelemetry'), $resolver->hasVariable('OTEL_PHP_DISABLED_INSTRUMENTATIONS'));
        $this->assertSame('all', $resolver->retrieveValue('OTEL_PHP_DISABLED_INSTRUMENTATIONS'));
        $this->assertFalse($resolver->hasVariable('OTEL_TRACES_EXPORTER'));
    }
}
