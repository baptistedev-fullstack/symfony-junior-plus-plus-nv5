<?php

namespace App\Tests\Support;

use App\DataFixtures\AppFixtures;
use App\Entity\Link;
use App\Entity\Member;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Socle des tests de pages : les données de démonstration, une heure figée, un client déjà prêt, des compteurs de limites vides.
 */
abstract class LinkWebTestCase extends WebTestCase
{
    use ClockSensitiveTrait;

    protected KernelBrowser $client;
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::mockTime('2027-01-09 12:00:00 UTC');
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
        // Les compteurs des limites (connexion, création de liens) sont dans PostgreSQL, par une connexion à part : le retour en
        // arrière de chaque test ne les efface pas. Même stockage qu'en production, vidé avant chaque test (voir progress.md, ruling 1).
        static::getContainer()->get('cache.app')->clear();
    }

    protected function member(string $email): Member
    {
        $member = $this->entityManager->getRepository(Member::class)->findOneBy(['email' => $email]);
        $this->assertInstanceOf(Member::class, $member);

        return $member;
    }

    /**
     * Les liens d'un membre dans l'ordre des fixtures : actif, actif, désactivé.
     *
     * @return list<Link>
     */
    protected function linksOf(string $email): array
    {
        return $this->entityManager->getRepository(Link::class)->findBy(['owner' => $this->member($email)], ['id' => 'ASC']);
    }

    protected function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    protected function logIn(string $email): void
    {
        $this->client->loginUser($this->member($email));
    }
}
