<?php

namespace App\Tests\Support;

use App\DataFixtures\AppFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Socle des tests de services sans page : les données de démonstration, une heure figée, la connexion de test.
 */
abstract class LinkServiceTestCase extends KernelTestCase
{
    use ClockSensitiveTrait;

    protected Connection $connection;

    protected function setUp(): void
    {
        self::mockTime('2027-01-09 12:00:00 UTC');
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(AppFixtures::class)->load($entityManager);
        $entityManager->clear();
        $this->connection = self::getContainer()->get(Connection::class);
    }

    /** L'identifiant du premier lien d'un membre (actif), dans l'ordre des fixtures. */
    protected function firstLinkId(string $email): int
    {
        return (int) $this->connection->fetchOne('SELECT l.id FROM link l JOIN member m ON m.id = l.owner_id WHERE m.email = ? ORDER BY l.id LIMIT 1', [$email]);
    }

    /** @return array<string, int> les clics enregistrés, par jour (Y-m-d) */
    protected function clicksOf(int $linkId): array
    {
        /** @var array<string, int> $rows */
        $rows = $this->connection->fetchAllKeyValue('SELECT day, clicks FROM daily_click WHERE link_id = ? ORDER BY day', [$linkId]);

        return array_map('intval', $rows);
    }

    protected function clock(): Clock
    {
        return new Clock();
    }
}
