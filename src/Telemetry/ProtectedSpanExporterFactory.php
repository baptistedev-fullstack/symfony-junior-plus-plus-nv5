<?php

namespace App\Telemetry;

use OpenTelemetry\API\Signals;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\HttpEndpointResolver;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Common\Configuration\Variables;
use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MonotonicClock;

/**
 * L'exporteur « protected » (OTEL_TRACES_EXPORTER) : OTLP en HTTP protobuf, 0,2 seconde au plus par envoi, aucun nouvel essai. Les réglages
 * par défaut du SDK (10 secondes, trois essais de plus) feraient attendre chaque requête quand la collecte est en panne.
 */
final class ProtectedSpanExporterFactory implements SpanExporterFactoryInterface
{
    public function create(): SpanExporterInterface
    {
        $endpoint = HttpEndpointResolver::create()->resolveToString(Configuration::getString(Variables::OTEL_EXPORTER_OTLP_ENDPOINT), Signals::TRACE);
        // NullLogger : à chaque échec, l'envoi du SDK écrit une pile d'appels ; ProtectedSpanExporter dit la panne en une ligne. Le journal
        // interne d'OpenTelemetry reste ouvert pour tout le reste : une adresse fausse, levée ici, y est écrite.
        $silent = new NullLogger();
        $transport = new OtlpHttpTransportFactory()->withLogger($silent)->create($endpoint, ContentTypes::PROTOBUF, timeout: 0.2, maxRetries: 0);

        // MonotonicClock : une remise à l'heure de la machine n'allonge pas une pause.
        return new ProtectedSpanExporter(new SpanExporter($transport, $silent), new MonotonicClock());
    }
}
