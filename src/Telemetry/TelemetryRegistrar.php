<?php

namespace App\Telemetry;

use OpenTelemetry\SDK\RegistrarInterface;
use OpenTelemetry\SDK\Registry;

/**
 * Fait connaître l'exporteur « protected » au SDK. Déclaré dans « extra.spi » de composer.json : le SDK démarre au chargement de Composer,
 * avant le conteneur de services.
 */
final class TelemetryRegistrar implements RegistrarInterface
{
    public function register(): void
    {
        Registry::registerSpanExporterFactory('protected', ProtectedSpanExporterFactory::class);
    }
}
