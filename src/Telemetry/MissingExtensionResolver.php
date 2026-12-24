<?php

namespace App\Telemetry;

use OpenTelemetry\SDK\Common\Configuration\Resolver\ResolverInterface;
use OpenTelemetry\SDK\Common\Configuration\Variables;

/**
 * Sans l'extension opentelemetry (machine de développement, CI), coupe les paquets d'instrumentation automatique : chacun écrirait un
 * avertissement PHP à chaque commande. Déclaré dans « extra.spi » de composer.json, donc lu quel que soit le point d'entrée.
 */
final class MissingExtensionResolver implements ResolverInterface
{
    public function hasVariable(string $variableName): bool
    {
        return Variables::OTEL_PHP_DISABLED_INSTRUMENTATIONS === $variableName && !\extension_loaded('opentelemetry');
    }

    public function retrieveValue(string $variableName): string
    {
        return 'all';
    }
}
