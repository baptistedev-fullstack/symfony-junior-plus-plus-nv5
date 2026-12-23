<?php

namespace App\Controller;

use App\Entity\Member;
use App\Form\LinkType;
use App\Link\CodeGenerator;
use App\Link\LinkStatistics;
use App\Link\ShortUrl;
use App\Link\TargetNormalizer;
use App\Repository\LinkRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class LinkController extends AbstractController
{
    /** Le jeton CSRF du bouton « Désactiver » : le même pour tous les liens de la session. */
    public const string DISABLE_TOKEN_ID = 'disable-link';

    public function __construct(
        private readonly LinkRepository $links,
        private readonly CodeGenerator $codes,
        private readonly ShortUrl $shortUrl,
        private readonly LinkStatistics $statistics,
        private readonly ClockInterface $clock,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(): Response
    {
        return $this->redirectToRoute('app_link_index');
    }

    /**
     * Les liens du membre (GET) et la création d'un lien (POST). Vingt créations par heure et par membre : le quota
     * se compte par membre, pas par adresse IP, et seules les créations (POST) y comptent.
     */
    #[Route('/liens', name: 'app_link_index', methods: ['GET', 'POST'])]
    #[RateLimit('link_creation', key: self::memberKey(...), methods: ['POST'])]
    public function index(
        Request $request,
        #[CurrentUser] Member $member,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 1])] int $page = 1,
    ): Response {
        $form = $this->createForm(LinkType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{target: string} $data */
            $data = $form->getData();
            // SafeTarget a déjà vérifié l'hôte : un null ici serait une incohérence, pas une saisie.
            $target = TargetNormalizer::normalize($data['target']) ?? throw new \LogicException('L\'adresse validée n\'a pas pu être normalisée.');
            $link = $this->links->createFor($member, $target, $this->codes, $this->clock->now());
            $this->addFlash('success', \sprintf('Lien créé : %s', $this->shortUrl->for($link)));

            return $this->redirectToRoute('app_link_index');
        }

        $total = $this->links->countOf($member);
        $pages = max(1, (int) ceil($total / LinkRepository::PER_PAGE));
        if ($page > $pages) {
            throw new NotFoundHttpException();
        }

        $links = $this->links->findPageOf($member, $page);
        $urls = [];
        foreach ($links as $link) {
            $urls[$link->getCode()] = $this->shortUrl->for($link);
        }

        return $this->render('link/index.html.twig', [
            'form' => $form,
            'links' => $links,
            'urls' => $urls,
            'clicks' => $this->statistics->totalsOf($links),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'disable_token_id' => self::DISABLE_TOKEN_ID,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * Les clics d'un lien des trente derniers jours, en tableau. Le lien d'un autre membre n'existe pas pour le membre : 404.
     */
    #[Route('/liens/{code}/statistiques', name: 'app_link_statistics', requirements: ['code' => CodeGenerator::PATTERN], methods: ['GET'])]
    public function statistics(string $code, #[CurrentUser] Member $member): Response
    {
        $link = $this->links->findOneOf($member, $code) ?? throw new NotFoundHttpException();

        return $this->render('link/statistics.html.twig', [
            'link' => $link,
            'url' => $this->shortUrl->for($link),
            'days' => $this->statistics->lastDays($link),
            'total' => $this->statistics->total($link),
        ]);
    }

    /**
     * Désactive un lien (sans retour) : son code répondra 404. Le lien d'un autre membre n'existe pas pour le membre : 404, et rien
     * ne change.
     */
    #[Route('/liens/{code}/desactiver', name: 'app_link_disable', requirements: ['code' => CodeGenerator::PATTERN], methods: ['POST'])]
    public function disable(string $code, Request $request, #[CurrentUser] Member $member): Response
    {
        if (!$this->isCsrfTokenValid(self::DISABLE_TOKEN_ID, $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $link = $this->links->findOneOf($member, $code) ?? throw new NotFoundHttpException();
        $link->disable();
        $this->entityManager->flush();
        $this->addFlash('success', 'Le lien est désactivé.');

        return $this->redirectToRoute('app_link_index');
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function memberKey(array $args): string
    {
        $member = $args['member'] ?? null;
        if (!$member instanceof Member) {
            throw new \LogicException('Le quota de création se compte par membre connecté.');
        }

        return 'member-'.$member->getId();
    }
}
