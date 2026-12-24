<?php

namespace App\Telemetry;

use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\SDK\Common\Export\PartialSuccessInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Psr\Clock\ClockInterface;

/**
 * Empêche une collecte en panne de ralentir le site. Après un échec, plus aucun envoi pendant la pause : les traces de cette période sont
 * perdues, pas mises de côté. Chaque worker a sa propre pause, donc sa propre ligne d'avertissement. Un refus partiel (la collecte répond, mais
 * refuse quelques spans) n'ouvre pas de pause.
 */
final class ProtectedSpanExporter implements SpanExporterInterface
{
    use LogsMessagesTrait;

    private ?\DateTimeImmutable $pausedUntil = null;
    private ?\DateTimeImmutable $refusalSilentUntil = null;

    public function __construct(
        private readonly SpanExporterInterface $inner,
        private readonly ClockInterface $clock,
        private readonly int $pauseSeconds = 30,
        private readonly LastExportError $lastError = new LastExportError(),
    ) {
    }

    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $now = $this->clock->now();
        if (null !== $this->pausedUntil && $now < $this->pausedUntil) {
            return new CompletedFuture(false);
        }
        $this->pausedUntil = null;

        $error = null;
        try {
            $exported = $this->inner->export($batch, $cancellation)->await();
        } catch (\Throwable $error) {
            $exported = false;
        }

        if ($exported) {
            return new CompletedFuture(true);
        }

        $refused = null === $error && $this->inner instanceof PartialSuccessInterface ? $this->inner->getLastRejectedCount() : 0;
        if ($refused > 0) {
            $this->warnOfRefusal($refused, $now);
        } else {
            $this->pausedUntil = $this->afterPause();
            // La cause, sans le message de l'erreur (il cite l'adresse de la collecte) ni l'exception (sa pile d'appels irait au journal).
            self::logWarning(\sprintf('Envoi des traces impossible (%s), nouvel essai dans %d secondes. Vérifiez la collecte et OTEL_EXPORTER_OTLP_ENDPOINT.', self::causeOf($error ?? $this->lastError->take()), $this->pauseSeconds));
        }

        return new CompletedFuture(false);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->forceFlush($cancellation);
    }

    /** Une ligne au plus par période : un refus durable en donnerait une par requête du site. */
    private function warnOfRefusal(int $refused, \DateTimeImmutable $now): void
    {
        if (null !== $this->refusalSilentUntil && $now < $this->refusalSilentUntil) {
            return;
        }
        $this->refusalSilentUntil = $this->afterPause();
        self::logWarning(\sprintf('La collecte a répondu mais refusé %d span(s). L\'envoi des traces continue.', $refused));
    }

    private function afterPause(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('+%d seconds', $this->pauseSeconds));
    }

    /** « HTTP 503 » si la collecte a répondu, sinon le nom court de la classe de l'erreur d'origine. */
    private static function causeOf(?\Throwable $error): string
    {
        if (null === $error) {
            return 'cause inconnue';
        }
        while (null !== $error->getPrevious()) {
            $error = $error->getPrevious();
        }
        if (\RuntimeException::class === $error::class && $error->getCode() >= 100 && $error->getCode() < 600) {
            return 'HTTP '.$error->getCode();
        }

        return new \ReflectionClass($error)->getShortName();
    }
}
