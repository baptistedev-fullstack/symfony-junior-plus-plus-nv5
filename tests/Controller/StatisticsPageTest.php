<?php

namespace App\Tests\Controller;

use App\Entity\Link;
use App\Link\CodeGenerator;
use App\Tests\Support\LinkWebTestCase;
use App\Tests\Support\QueryLogger;
use Doctrine\ORM\EntityManagerInterface;

class StatisticsPageTest extends LinkWebTestCase
{
    public function testTheStatisticsAreATableReadableWithoutJavaScript(): void
    {
        $this->logIn('lea@example.com');
        $link = $this->linksOf('lea@example.com')[0];
        $this->clicks($link, '2027-01-09', 4);
        $this->clicks($link, '2027-01-05', 3);
        $this->clicks($link, '2026-06-01', 10);

        $crawler = $this->client->request('GET', '/liens/'.$link->getCode().'/statistiques');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Statistiques');
        $this->assertSelectorTextContains('main', $link->getTarget());
        $this->assertSelectorTextContains('.total', '17');
        $this->assertCount(30, $crawler->filter('table tbody tr'), 'Trente jours, un par ligne.');
        $this->assertSelectorExists('table caption');
        $this->assertSelectorExists('table th[scope="col"]');
        $this->assertSame('09/01/2027', $crawler->filter('table tbody tr')->last()->filter('th')->text(), 'Du plus ancien au plus récent.');
        $this->assertSame('4', $crawler->filter('table tbody tr')->last()->filter('td')->text());
        $this->assertSame('0', $crawler->filter('table tbody tr')->eq(28)->filter('td')->text(), 'Un jour sans clic est à zéro.');
        $this->assertSelectorNotExists('main script');
    }

    public function testADisabledLinkKeepsItsStatistics(): void
    {
        $this->logIn('lea@example.com');
        $link = $this->linksOf('lea@example.com')[2];
        $this->clicks($link, '2027-01-09', 2);

        $this->client->request('GET', '/liens/'.$link->getCode().'/statistiques');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.total', '2');
    }

    public function testSomeoneElsesLinkIs404(): void
    {
        $this->logIn('lea@example.com');
        $karimLink = $this->linksOf('karim@example.com')[0];
        $this->clicks($karimLink, '2027-01-09', 5);

        $this->client->request('GET', '/liens/'.$karimLink->getCode().'/statistiques');
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringNotContainsString($karimLink->getTarget(), (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/liens/zzzzzzz/statistiques');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAnonymousVisitorsAreSentToTheLoginPage(): void
    {
        $link = $this->linksOf('lea@example.com')[0];

        $this->client->request('GET', '/liens/'.$link->getCode().'/statistiques');

        $this->assertResponseRedirects('/connexion');
    }

    public function testTheListShowsTotalsAndLinksToTheStatistics(): void
    {
        $this->logIn('lea@example.com');
        $links = $this->linksOf('lea@example.com');
        $this->clicks($links[0], '2027-01-09', 4);
        $this->clicks($links[0], '2027-01-08', 3);

        $crawler = $this->client->request('GET', '/liens');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('7 clics', $crawler->filter('.links > li')->eq(2)->text(), 'La liste va du plus récent au plus ancien : le premier lien est le dernier.');
        $this->assertStringContainsString('0 clic', $crawler->filter('.links > li')->eq(1)->text());
        $this->assertSelectorExists('a[href="/liens/'.$links[0]->getCode().'/statistiques"]');
    }

    public function testTheListUsesAConstantNumberOfQueries(): void
    {
        $this->logIn('lea@example.com');
        // Une première requête, non comptée : la toute première lit en plus le membre connecté, pas les suivantes.
        $this->client->request('GET', '/liens');

        $withThree = $this->countQueriesOfTheList();
        $this->assertSame(3, $this->client->getCrawler()->filter('.links > li')->count());

        // Le client a redémarré le noyau : le gestionnaire d'entités à utiliser est celui du conteneur actuel.
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = $this->member('lea@example.com');
        $codes = new CodeGenerator();
        for ($i = 1; $i <= 17; ++$i) {
            $link = new Link($codes->generate(), 'https://example.org/'.$i, $owner, new \DateTimeImmutable('2027-01-02 00:00:00 UTC'));
            $this->entityManager->persist($link);
            $this->entityManager->flush();
            $this->clicks($link, '2027-01-09', $i);
        }
        $this->entityManager->clear();

        $withTwenty = $this->countQueriesOfTheList();
        $this->assertSame(20, $this->client->getCrawler()->filter('.links > li')->count());
        $this->assertGreaterThan(0, $withThree, 'Le compteur voit bien les requêtes.');
        $this->assertSame($withThree, $withTwenty, 'Trois liens ou vingt : le même nombre de requêtes.');
    }

    private function countQueriesOfTheList(): int
    {
        // Les requêtes de préparation (fixtures, connexion) ne comptent pas : le compteur repart de zéro juste avant la requête. Le client
        // redémarre le noyau entre deux requêtes, donc le compteur à lire est celui du conteneur de la requête, pas celui d'avant.
        static::getContainer()->get(QueryLogger::class)->reset();
        $this->client->request('GET', '/liens');
        $this->assertResponseIsSuccessful();

        return static::getContainer()->get(QueryLogger::class)->count();
    }

    private function clicks(Link $link, string $day, int $clicks): void
    {
        $this->connection()->executeStatement('INSERT INTO daily_click (link_id, day, clicks) VALUES (?, ?, ?)', [$link->getId(), $day, $clicks]);
    }
}
