<?php

namespace App\Telemetry;

use Psr\Log\AbstractLogger;

/**
 * Reçoit les messages de l'exporteur du SDK à la place du journal, et n'en garde que la dernière erreur. Le SDK écrirait sa pile d'appels à
 * chaque échec ; il ne la donne pas autrement (export() rend seulement false).
 */
final class LastExportError extends AbstractLogger
{
    private ?\Throwable $error = null;

    /**
     * @param array<mixed> $context
     */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        if (($context['exception'] ?? null) instanceof \Throwable) {
            $this->error = $context['exception'];
        }
    }

    /** Rend l'erreur et l'oublie : un worker ne garde rien d'une requête à l'autre. */
    public function take(): ?\Throwable
    {
        $error = $this->error;
        $this->error = null;

        return $error;
    }
}
