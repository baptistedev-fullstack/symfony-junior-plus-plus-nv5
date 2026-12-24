<?php

namespace App\Controller;

use App\Link\ClickCounter;
use App\Link\CodeGenerator;
use App\Link\LinkResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La redirection d'un lien court. Sans état (ni session, ni cookie, ni cache applicatif), et rien n'est gardé d'une requête à
 * l'autre : l'application tourne en mode worker.
 */
final class RedirectController
{
    public function __construct(
        private readonly LinkResolver $resolver,
        private readonly ClickCounter $counter,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/{code}', name: 'app_redirect', requirements: ['code' => CodeGenerator::PATTERN], methods: ['GET', 'HEAD'], stateless: true)]
    public function __invoke(string $code, Request $request): Response
    {
        $link = $this->resolver->resolve($code) ?? throw new NotFoundHttpException();

        // HEAD redirige comme GET, sans compter : un robot qui vérifie un lien n'est pas un clic.
        if (!$request->isMethod('HEAD')) {
            try {
                $this->counter->record($link->id);
            } catch (\Throwable $exception) {
                // Un clic perdu ne doit pas empêcher la redirection. Le code du lien suffit à retrouver le lien ; jamais sa destination.
                // Le message de l'exception peut y figurer : record() ne reçoit qu'un identifiant et ne connaît que lui et le jour, donc
                // ni l'adresse de destination ni rien qui la contienne ne peut s'y trouver (ClickCounterTest le vérifie sur une vraie erreur).
                $this->logger->error('Clic non compté pour le lien {code} : {exception}', ['code' => $code, 'exception' => $exception::class, 'message' => $exception->getMessage()]);
            }
        }

        $response = new RedirectResponse($link->target, Response::HTTP_FOUND);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
