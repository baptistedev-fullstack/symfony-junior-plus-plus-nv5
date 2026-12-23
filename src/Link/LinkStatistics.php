<?php

namespace App\Link;

use App\Entity\DailyClick;
use App\Entity\Link;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Les clics d'un lien, lus dans daily_click.
 */
final readonly class LinkStatistics
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Les clics des derniers jours de Paris, aujourd'hui compris : du plus ancien au plus récent, un jour sans clic vaut 0.
     *
     * @param positive-int $days
     *
     * @return array<string, int> clics par jour (Y-m-d)
     */
    public function lastDays(Link $link, int $days = 30): array
    {
        $today = new \DateTimeImmutable(DailyClick::dayOf($this->clock->now()), new \DateTimeZone('UTC'));
        $first = $today->modify(\sprintf('-%d days', $days - 1));

        $filled = [];
        for ($day = $first; $day <= $today; $day = $day->modify('+1 day')) {
            $filled[$day->format('Y-m-d')] = 0;
        }

        /** @var array<string, int|string> $recorded */
        $recorded = $this->connection->fetchAllKeyValue(
            'SELECT day, clicks FROM daily_click WHERE link_id = ? AND day BETWEEN ? AND ?',
            [$link->getId(), $first->format('Y-m-d'), $today->format('Y-m-d')],
        );
        foreach ($recorded as $day => $clicks) {
            $filled[$day] = (int) $clicks;
        }

        return $filled;
    }

    /**
     * Tous les clics du lien, depuis sa création.
     */
    public function total(Link $link): int
    {
        return (int) $this->connection->fetchOne('SELECT COALESCE(SUM(clicks), 0) FROM daily_click WHERE link_id = ?', [$link->getId()]);
    }

    /**
     * Le total de chaque lien en une seule requête (la liste des liens ne fait pas une requête par lien).
     *
     * @param list<Link> $links
     *
     * @return array<int, int> total par identifiant de lien
     */
    public function totalsOf(array $links): array
    {
        $ids = array_map(static fn (Link $link): int => $link->getId() ?? throw new \LogicException('Un lien sans identifiant n\'a pas de clics.'), $links);
        if ([] === $ids) {
            return [];
        }

        /** @var array<int, int|string> $sums */
        $sums = $this->connection->fetchAllKeyValue('SELECT link_id, SUM(clicks) FROM daily_click WHERE link_id IN (?) GROUP BY link_id', [$ids], [ArrayParameterType::INTEGER]);

        $totals = [];
        foreach ($ids as $id) {
            $totals[$id] = (int) ($sums[$id] ?? 0);
        }

        return $totals;
    }
}
