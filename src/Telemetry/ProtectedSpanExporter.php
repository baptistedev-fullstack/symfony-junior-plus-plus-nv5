<?php

namespace App\Telemetry;

use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Psr\Clock\ClockInterface;

/**
 * Empêche une collecte en panne de ralentir le site. Après un échec, plus aucun envoi pendant la pause : les traces de cette période sont
 * perdues, pas mises de côté. Chaque worker a sa propre pause, donc sa propre ligne d'avertissement.
 */
final class ProtectedSpanExporter implements SpanExporterInterface
{
    use LogsMessagesTrait;

    private ?\DateTimeImmutable $pausedUntil = null;

    public function __construct(
        private readonly SpanExporterInterface $inner,
        private readonly ClockInterface $clock,
        private readonly int $pauseSeconds = 30,
    ) {
    }

    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        if (null !== $this->pausedUntil && $this->clock->now() < $this->pausedUntil) {
            return new CompletedFuture(false);
        }

        try {
            $exported = $this->inner->export($batch, $cancellation)->await();
        } catch (\Throwable) {
            $exported = false;
        }

        if ($exported) {
            $this->pausedUntil = null;
        } else {
            $this->pausedUntil = $this->clock->now()->modify(\sprintf('+%d seconds', $this->pauseSeconds));
            // Sans l'exception : le journal d'OpenTelemetry écrirait sa pile d'appels.
            self::logWarning(\sprintf('Envoi des traces impossible, nouvel essai dans %d secondes. Vérifiez la collecte et OTEL_EXPORTER_OTLP_ENDPOINT.', $this->pauseSeconds));
        }

        return new CompletedFuture($exported);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->forceFlush($cancellation);
    }
}
