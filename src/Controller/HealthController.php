<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Les deux contrôles de santé, sans état (ni session, ni cookie) et jamais mis en cache.
 *
 * « vivant » : PHP répond. Il ne touche pas la base : un contrôle de vie qui en dépend ferait redémarrer un site sain à chaque panne
 * de la base. « prêt » : la base répond aussi. Le corps d'une réponse en échec reste vide, ces adresses sont publiques.
 */
final class HealthController
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    #[Route('/sante/vivant', name: 'app_health_alive', methods: ['GET', 'HEAD'], stateless: true)]
    public function alive(): Response
    {
        return $this->answer(Response::HTTP_OK, 'ok');
    }

    #[Route('/sante/pret', name: 'app_health_ready', methods: ['GET', 'HEAD'], stateless: true)]
    public function ready(): Response
    {
        try {
            $this->connection->fetchOne('SELECT 1');
        } catch (\Throwable) {
            // En mode worker, la connexion date de la requête précédente : une base redémarrée entre-temps la laisse morte.
            // Une seule nouvelle tentative, sur une connexion neuve (même règle que LinkResolver).
            $this->connection->close();
            try {
                $this->connection->fetchOne('SELECT 1');
            } catch (\Throwable) {
                return $this->answer(Response::HTTP_SERVICE_UNAVAILABLE, '');
            }
        }

        return $this->answer(Response::HTTP_OK, 'ok');
    }

    private function answer(int $status, string $body): Response
    {
        $response = new Response($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
