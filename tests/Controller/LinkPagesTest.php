<?php

namespace App\Tests\Controller;

use App\Controller\LinkController;
use App\Entity\Link;
use App\Repository\LinkRepository;
use App\Tests\Support\LinkWebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

class LinkPagesTest extends LinkWebTestCase
{
    public function testTheHomePageLeadsToTheLinks(): void
    {
        $this->client->request('GET', '/');

        $this->assertResponseRedirects('/liens');
    }

    public function testAnonymousVisitorsAreSentToTheLoginPage(): void
    {
        $this->client->request('GET', '/liens');
        $this->assertResponseRedirects('/connexion');

        $code = $this->linksOf('lea@example.com')[0]->getCode();
        $this->client->request('POST', '/liens/'.$code.'/desactiver');
        $this->assertResponseRedirects('/connexion');
        $this->assertTrue($this->linksOf('lea@example.com')[0]->isActive());

        $this->client->request('POST', '/liens', ['link' => ['target' => 'https://example.com']]);
        $this->assertResponseRedirects('/connexion');
        $this->assertSame(6, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM link'));
    }

    public function testMembersSeeOnlyTheirLinks(): void
    {
        $this->logIn('lea@example.com');
        $crawler = $this->client->request('GET', '/liens');

        $this->assertResponseIsSuccessful();
        $this->assertCount(3, $crawler->filter('.links > li'));
        foreach ($this->linksOf('lea@example.com') as $link) {
            $this->assertStringContainsString($link->getTarget(), $crawler->filter('.links')->text());
            $this->assertStringContainsString('https://court.test/'.$link->getCode(), $crawler->filter('.links')->text());
        }
        foreach ($this->linksOf('karim@example.com') as $link) {
            $this->assertStringNotContainsString($link->getTarget(), $crawler->filter('main')->text());
            $this->assertStringNotContainsString($link->getCode(), $crawler->filter('main')->text());
        }
        // Le troisième lien est désactivé : il l'annonce et n'a plus de bouton.
        $this->assertCount(2, $crawler->filter('.links form'));
        $this->assertSelectorTextContains('.link-disabled', 'Désactivé');
    }

    public function testAMemberCreatesALinkAndSeesItsShortAddress(): void
    {
        $this->logIn('lea@example.com');
        $this->client->request('GET', '/liens');
        $this->client->submitForm('Raccourcir', ['link[target]' => 'https://www.php.net/manual/fr/']);

        $this->assertResponseRedirects('/liens');
        $crawler = $this->client->followRedirect();
        $created = $this->connection()->fetchAssociative('SELECT code, owner_id, active, created_at FROM link WHERE target = ?', ['https://www.php.net/manual/fr/']);
        $this->assertIsArray($created);
        $this->assertSame($this->member('lea@example.com')->getId(), $created['owner_id']);
        $this->assertTrue($created['active']);
        $this->assertSame('2027-01-09 12:00:00', $created['created_at'], 'L\'heure vient de l\'horloge, en UTC.');
        $this->assertMatchesRegularExpression('/^[2-9a-hjkmnp-zA-HJ-NP-Z]{7}$/', $created['code']);
        $this->assertSelectorTextContains('.flash-success', 'https://court.test/'.$created['code']);
        $this->assertCount(4, $crawler->filter('.links > li'));
        $this->assertSelectorTextContains('.links > li:first-child', 'https://www.php.net/manual/fr/');
    }

    public function testANonAsciiTargetIsStoredNormalized(): void
    {
        $this->logIn('lea@example.com');
        $this->client->request('GET', '/liens');
        $this->client->submitForm('Raccourcir', ['link[target]' => 'https://EXÄMPLE.fr/café?q=é%20x']);

        $this->assertResponseRedirects('/liens');
        $this->assertSame(
            1,
            (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM link WHERE target = ?', ['https://xn--exmple-cua.fr/caf%C3%A9?q=%C3%A9%20x']),
            'L\'adresse enregistrée est en ASCII : hôte en punycode, octets accentués en %XX, %20 inchangé.',
        );
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM link WHERE target LIKE ?', ['%é%']));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedTargets')]
    public function testARefusedTargetShowsItsMessageAndCreatesNothing(string $target, string $message): void
    {
        $this->logIn('lea@example.com');
        $this->client->request('GET', '/liens');
        $this->client->submitForm('Raccourcir', ['link[target]' => $target]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.form-errors, form ul', $message);
        $this->assertSame(6, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM link'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedTargets(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)', 'L\'adresse doit commencer par http:// ou https://.'];
        yield 'espace au début' => [' https://example.com', 'L\'adresse doit commencer par http:// ou https://.'];
        yield 'identifiant qui masque l\'hôte' => ['https://banque.fr@pirate.example', 'Cette adresse n\'est pas valide.'];
        yield 'le site lui-même' => ['https://court.test/abc2345', 'Un lien court ne peut pas mener à un autre lien de ce site.'];
        yield 'vide' => ['', 'Saisissez l\'adresse à raccourcir.'];
    }

    public function testTheShortUrlIgnoresTheHostHeader(): void
    {
        $this->logIn('lea@example.com');
        $crawler = $this->client->request('GET', '/liens', server: ['HTTP_HOST' => '127.0.0.1:8099', 'HTTP_X_FORWARDED_HOST' => 'pirate.example']);

        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('pirate.example', $crawler->filter('.links')->text());
        $this->assertStringNotContainsString('127.0.0.1', $crawler->filter('.links')->text());
        $this->assertStringContainsString('https://court.test/'.$this->linksOf('lea@example.com')[0]->getCode(), $crawler->filter('.links')->text());

        // Ni dans le message qui suit une création.
        $this->client->request('POST', '/liens', ['link' => ['target' => 'https://example.com/ok', '_token' => $this->formToken()]], server: ['HTTP_HOST' => '127.0.0.1:8099']);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-success', 'https://court.test/');
        $this->assertSelectorTextNotContains('.flash-success', '127.0.0.1');
    }

    public function testDisablingALinkTurnsItOffForGood(): void
    {
        $this->logIn('lea@example.com');
        $link = $this->linksOf('lea@example.com')[0];
        $crawler = $this->client->request('GET', '/liens');
        $this->client->submit($crawler->filter('form[action="/liens/'.$link->getCode().'/desactiver"]')->form());

        $this->assertResponseRedirects('/liens');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-success', 'Le lien est désactivé.');
        $this->assertFalse($this->connection()->fetchOne('SELECT active FROM link WHERE code = ?', [$link->getCode()]));
        $this->assertSelectorNotExists('form[action="/liens/'.$link->getCode().'/desactiver"]');

        // Un second envoi ne réactive rien et n'échoue pas.
        $this->client->request('POST', '/liens/'.$link->getCode().'/desactiver', ['_token' => $this->disableToken()]);
        $this->assertResponseRedirects('/liens');
        $this->assertFalse($this->connection()->fetchOne('SELECT active FROM link WHERE code = ?', [$link->getCode()]));
    }

    public function testDisablingSomeoneElsesLinkIs404AndChangesNothing(): void
    {
        $this->logIn('lea@example.com');
        $karimLink = $this->linksOf('karim@example.com')[0];
        // Un jeton valide : celui du bouton de Léa. Le refus vient donc bien de l'appartenance, pas du jeton.
        $token = $this->disableToken();

        $this->client->request('POST', '/liens/'.$karimLink->getCode().'/desactiver', ['_token' => $token]);

        $this->assertResponseStatusCodeSame(404);
        $this->assertTrue($this->connection()->fetchOne('SELECT active FROM link WHERE code = ?', [$karimLink->getCode()]), 'Le lien de Karim est toujours actif, relu en base.');
    }

    public function testDisablingNeedsAValidToken(): void
    {
        $this->logIn('lea@example.com');
        $link = $this->linksOf('lea@example.com')[0];

        $this->client->request('POST', '/liens/'.$link->getCode().'/desactiver', ['_token' => 'pas-un-jeton']);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/liens/'.$link->getCode().'/desactiver');
        $this->assertResponseStatusCodeSame(403);
        $this->assertTrue($this->connection()->fetchOne('SELECT active FROM link WHERE code = ?', [$link->getCode()]));
    }

    public function testDisablingAnUnknownOrMalformedCodeIs404(): void
    {
        $this->logIn('lea@example.com');
        $token = $this->disableToken();

        $this->client->request('POST', '/liens/zzzzzzz/desactiver', ['_token' => $token]);
        $this->assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/liens/0O1Il/desactiver', ['_token' => $token]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testDisablingOnlyAcceptsPost(): void
    {
        $this->logIn('lea@example.com');
        $this->client->request('GET', '/liens/'.$this->linksOf('lea@example.com')[0]->getCode().'/desactiver');

        $this->assertResponseStatusCodeSame(405);
    }

    public function testTheListIsPagedByTwenty(): void
    {
        $this->logIn('lea@example.com');
        $lea = $this->member('lea@example.com');
        $codes = new \App\Link\CodeGenerator();
        // 3 liens de départ + 22 = 25 : deux pages (20, puis 5).
        for ($index = 1; $index <= 22; ++$index) {
            $this->entityManager->persist(new Link($codes->generate(), 'https://example.org/'.$index, $lea, new \DateTimeImmutable('2027-01-01 00:00:00 UTC')->modify(\sprintf('+%d minutes', $index))));
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $first = $this->client->request('GET', '/liens');
        $this->assertCount(LinkRepository::PER_PAGE, $first->filter('.links > li'));
        $this->assertSelectorTextContains('.pagination', 'Page 1 sur 2');
        $this->assertSelectorExists('.pagination a[href="/liens?page=2"]');
        $this->assertSelectorNotExists('.pagination a[href="/liens?page=0"]');
        $this->assertSelectorTextContains('.hint', '25 liens');

        $second = $this->client->request('GET', '/liens?page=2');
        $this->assertCount(5, $second->filter('.links > li'));
        $this->assertSelectorTextContains('.pagination', 'Page 2 sur 2');

        // Aucun lien n'est sur les deux pages.
        $codes = fn (Crawler $page): array => $page->filter('.link-short')->each(static fn (Crawler $node): string => $node->text());
        $this->assertSame([], array_intersect($codes($first), $codes($second)));
        $this->assertCount(25, array_unique([...$codes($first), ...$codes($second)]));
    }

    public function testAnImpossiblePageIs404(): void
    {
        $this->logIn('lea@example.com');

        foreach (['3', '0', '-1', 'abc', '1.5'] as $page) {
            $this->client->request('GET', '/liens?page='.$page);
            $this->assertResponseStatusCodeSame(404, 'page='.$page);
        }
        $this->client->request('GET', '/liens?page=1');
        $this->assertResponseIsSuccessful();
    }

    public function testNoRouteCanBeMistakenForACode(): void
    {
        $router = static::getContainer()->get(RouterInterface::class);
        $pattern = '#^'.\App\Link\CodeGenerator::PATTERN.'$#D';

        $examined = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            // Une route d'un seul segment, sans variable : « /liens », « /connexion »… Elle ne doit pas ressembler à un code, que la
            // Task 2 sert à « /{code} » : l'ordre des routes déciderait alors de ce que le visiteur reçoit.
            if (1 === preg_match('#^/([^/{}]+)$#', $route->getPath(), $segment)) {
                $examined[$name] = $segment[1];
                $this->assertSame(0, preg_match($pattern, $segment[1]), \sprintf('La route « %s » (%s) a la forme d\'un code.', $name, $route->getPath()));
            }
        }

        // Le contrôle a bien eu lieu : les routes d'un seul segment existent, et le motif reconnaît un vrai code.
        $this->assertArrayHasKey('app_link_index', $examined);
        $this->assertArrayHasKey('app_login', $examined);
        $this->assertArrayHasKey('app_logout', $examined);
        $this->assertSame(1, preg_match($pattern, 'abc2345'));
        $this->assertSame(0, preg_match($pattern, 'connexion'), 'Neuf lettres : pas un code.');
        $this->assertSame(1, preg_match($pattern, 'sante23'), 'Un mot de sept lettres de l\'alphabet serait pris pour un code : le contrôle le verrait.');
    }

    public function testTheTwentyFirstLinkOfTheHourIsRefused(): void
    {
        $this->logIn('lea@example.com');

        for ($created = 1; $created <= 20; ++$created) {
            $this->client->request('POST', '/liens', ['link' => ['target' => 'https://example.com/'.$created, '_token' => $this->formToken()]]);
            $this->assertResponseRedirects('/liens', null, \sprintf('Le lien %d de l\'heure passe.', $created));
        }

        $this->client->request('POST', '/liens', ['link' => ['target' => 'https://example.com/21', '_token' => $this->formToken()]]);

        $this->assertResponseStatusCodeSame(429);
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM link WHERE target = ?', ['https://example.com/21']));
        $this->assertSame(23, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM link WHERE owner_id = ?', [$this->member('lea@example.com')->getId()]));

        // Le quota est celui du membre : Karim crée toujours, et la liste de Léa s'affiche toujours.
        $this->client->request('GET', '/liens');
        $this->assertResponseIsSuccessful();
        $this->logIn('karim@example.com');
        $this->client->request('POST', '/liens', ['link' => ['target' => 'https://example.com/karim', '_token' => $this->formToken()]]);
        $this->assertResponseRedirects('/liens');
    }

    public function testTheErrorPagesAreInFrenchAndShowNoDetail(): void
    {
        $this->client->request('GET', '/une-page-qui-n-existe-pas');
        $this->assertResponseStatusCodeSame(404);
        $this->assertSelectorTextContains('h1', 'Cette page n\'existe pas.');

        $this->logIn('lea@example.com');
        $this->client->request('POST', '/liens/'.$this->linksOf('lea@example.com')[0]->getCode().'/desactiver', ['_token' => 'non']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSelectorTextContains('h1', 'Une erreur est survenue.');
        $this->assertStringNotContainsString('CSRF', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Le jeton caché du formulaire de création, lu sur la page, comme le ferait un navigateur.
     */
    private function formToken(): string
    {
        $crawler = $this->client->request('GET', '/liens');

        return (string) $crawler->filter('input[name="link[_token]"]')->attr('value');
    }

    /**
     * Le jeton du bouton « Désactiver » d'un lien actif, lu sur la page.
     */
    private function disableToken(): string
    {
        $crawler = $this->client->request('GET', '/liens');
        $token = $crawler->filter('.links form input[name="_token"]')->first()->attr('value');
        $this->assertNotEmpty($token);
        $this->assertSame(LinkController::DISABLE_TOKEN_ID, 'disable-link');

        return (string) $token;
    }
}
