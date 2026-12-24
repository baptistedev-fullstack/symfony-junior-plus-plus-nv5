<?php

namespace App\Link;

use App\Entity\DailyClick;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Compte un clic. Le seul à écrire dans daily_click.
 *
 * Un seul ordre SQL, qui crée la ligne du jour ou y ajoute un clic : lire puis écrire perdrait des clics, ou lèverait une erreur
 * d'unicité, quand plusieurs premiers clics du jour arrivent ensemble (ClickCounterConcurrencyTest). Le jour est un jour de Paris.
 */
class ClickCounter
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    public function record(int $linkId): void
    {
        $this->connection->executeStatement(
            'INSERT INTO daily_click (link_id, day, clicks) VALUES (?, ?, 1) ON CONFLICT (link_id, day) DO UPDATE SET clicks = daily_click.clicks + 1',
            [$linkId, DailyClick::dayOf($this->clock->now())],
        );
    }
}
