<?php

namespace App;

use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        // La base garde l'heure UTC sans son fuseau, et Doctrine la relit dans le fuseau par défaut de PHP :
        // on le fixe ici, pour que les dates restent justes quel que soit le php.ini de la machine.
        date_default_timezone_set('UTC');

        parent::boot();
    }

    public function terminate(Request $request, Response $response): void
    {
        parent::terminate($request, $response);

        // En mode worker, le SDK garderait la fin de la trace jusqu'à la requête suivante. Ici et non dans un écouteur : l'instrumentation
        // ferme le span de la requête juste après HttpKernel::terminate(). Sans SDK actif, le fournisseur n'est pas celui du SDK.
        $provider = Globals::tracerProvider();
        if ($provider instanceof TracerProviderInterface) {
            $provider->forceFlush();
        }
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
