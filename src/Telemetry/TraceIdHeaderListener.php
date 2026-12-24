<?php

namespace App\Telemetry;

use OpenTelemetry\API\Trace\Span;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Donne l'identifiant de la trace dans X-Trace-Id, pages d'erreur comprises. Le journal d'accès de Caddy garde cet en-tête : une requête
 * lente mais sans erreur a donc, elle aussi, un journal relié à sa trace. Sans trace, pas d'en-tête.
 */
#[AsEventListener]
final class TraceIdHeaderListener
{
    public function __invoke(ResponseEvent $event): void
    {
        $context = Span::getCurrent()->getContext();
        if ($event->isMainRequest() && $context->isValid()) {
            $event->getResponse()->headers->set('X-Trace-Id', $context->getTraceId());
        }
    }
}
