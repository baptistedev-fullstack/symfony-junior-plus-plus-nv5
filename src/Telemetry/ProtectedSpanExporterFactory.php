<?php

namespace App\Telemetry;

use OpenTelemetry\API\Signals;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\HttpEndpointResolver;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Common\Configuration\Variables;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransportFactory;
use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * L'exporteur « protected » (OTEL_TRACES_EXPORTER) : OTLP en HTTP protobuf, 0,2 seconde au plus par envoi, aucun nouvel essai. Les réglages
 * par défaut du SDK (10 secondes, trois essais de plus) feraient attendre chaque requête quand la collecte est en panne.
 */
final class ProtectedSpanExporterFactory implements SpanExporterFactoryInterface
{
    private const float TIMEOUT = 0.2;

    public function create(): SpanExporterInterface
    {
        $endpoint = HttpEndpointResolver::create()->resolveToString(Configuration::getString(Variables::OTEL_EXPORTER_OTLP_ENDPOINT), Signals::TRACE);
        // CURLOPT_QUICK_EXIT : sans lui, quand le DNS ne répond pas, curl attend la fin de la recherche du nom (8 secondes), délai dépassé ou
        // non. D'où le client curl, imposé : un autre n'aurait pas cette option.
        $client = new Psr18Client(new CurlHttpClient([
            'timeout' => self::TIMEOUT,
            'max_duration' => self::TIMEOUT,
            'extra' => ['curl' => [\CURLOPT_QUICK_EXIT => true]],
        ]));
        // Les échecs d'envoi vont à ProtectedSpanExporter, qui dit la panne en une ligne. Le journal interne d'OpenTelemetry reste ouvert pour
        // tout le reste : une adresse fausse, levée ici, y est écrite.
        $lastError = new LastExportError();
        $transport = new PsrTransportFactory($client, logger: $lastError)->create($endpoint, ContentTypes::PROTOBUF, timeout: self::TIMEOUT, maxRetries: 0);

        // MonotonicClock : une remise à l'heure de la machine n'allonge pas une pause.
        return new ProtectedSpanExporter(new SpanExporter($transport, $lastError), new MonotonicClock(), lastError: $lastError);
    }
}
