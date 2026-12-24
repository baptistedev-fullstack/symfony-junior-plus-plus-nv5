<?php

namespace App\Telemetry;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use OpenTelemetry\API\Trace\Span;

/**
 * Ajoute à chaque ligne de journal l'identifiant de la trace en cours. Sans trace, rien.
 */
#[AsMonologProcessor]
final class TraceIdProcessor
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $context = Span::getCurrent()->getContext();
        if ($context->isValid()) {
            $record->extra['trace_id'] = $context->getTraceId();
        }

        return $record;
    }
}
