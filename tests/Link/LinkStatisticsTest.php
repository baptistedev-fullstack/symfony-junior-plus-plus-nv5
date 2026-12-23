<?php

namespace App\Tests\Link;

use App\Entity\Link;
use App\Link\LinkStatistics;
use App\Tests\Support\LinkServiceTestCase;
use Doctrine\ORM\EntityManagerInterface;

class LinkStatisticsTest extends LinkServiceTestCase
{
    public function testThirtyDaysAreFilledWithZeros(): void
    {
        $link = $this->link('lea@example.com');
        $this->clicks($link, '2027-01-09', 4);
        $this->clicks($link, '2026-12-11', 2); // le plus ancien des trente jours
        $this->clicks($link, '2026-12-10', 99); // trop ancien : hors fenêtre

        $days = $this->statistics()->lastDays($link);

        $this->assertCount(30, $days);
        $this->assertSame('2026-12-11', array_key_first($days), 'Du plus ancien…');
        $this->assertSame('2027-01-09', array_key_last($days), '… au plus récent, qui est aujourd\'hui.');
        $this->assertSame(array_keys($days), array_values(array_unique(array_keys($days))));
        $this->assertSame(2, $days['2026-12-11']);
        $this->assertSame(4, $days['2027-01-09']);
        $this->assertSame(6, array_sum($days), 'Les autres jours sont à zéro, et le jour de 99 clics est hors fenêtre.');
        $this->assertSame(0, $days['2026-12-25']);
    }

    public function testTheNumberOfDaysIsAParameter(): void
    {
        $link = $this->link('lea@example.com');
        $this->clicks($link, '2027-01-08', 1);

        $this->assertSame(['2027-01-07' => 0, '2027-01-08' => 1, '2027-01-09' => 0], $this->statistics()->lastDays($link, 3));
    }

    public function testTodayIsAParisDay(): void
    {
        $link = $this->link('lea@example.com');
        // 23 h 30 UTC en janvier : il est déjà 0 h 30 le lendemain à Paris.
        self::mockTime('2027-01-09 23:30:00 UTC');
        $this->clicks($link, '2027-01-10', 1);

        $days = $this->statistics()->lastDays($link, 2);

        $this->assertSame(['2027-01-09' => 0, '2027-01-10' => 1], $days);
    }

    public function testThirtyDaysAcrossAClockChangeLoseNoDayAndRepeatNone(): void
    {
        $link = $this->link('lea@example.com');

        foreach ([
            // Le lendemain du passage à l'heure d'été (28 mars 2027), puis du retour à l'heure d'hiver (31 octobre 2027).
            ['2027-03-29 08:00:00 UTC', '2027-03-29', '2027-02-28'],
            ['2027-03-28 22:00:00 UTC', '2027-03-29', '2027-02-28'],
            ['2027-11-01 08:00:00 UTC', '2027-11-01', '2027-10-03'],
            ['2027-10-31 23:00:00 UTC', '2027-11-01', '2027-10-03'],
            // Dans la nuit même.
            ['2027-03-28 00:30:00 UTC', '2027-03-28', '2027-02-27'],
            ['2027-10-31 00:30:00 UTC', '2027-10-31', '2027-10-02'],
        ] as [$now, $last, $first]) {
            self::mockTime($now);
            $days = array_keys($this->statistics()->lastDays($link));

            $this->assertCount(30, $days, $now);
            $this->assertSame($first, $days[0], $now);
            $this->assertSame($last, $days[29], $now);
            $expected = [];
            for ($day = new \DateTimeImmutable($first, new \DateTimeZone('UTC')); $day->format('Y-m-d') <= $last; $day = $day->modify('+1 day')) {
                $expected[] = $day->format('Y-m-d');
            }
            $this->assertSame($expected, $days, 'Trente jours de calendrier à la suite, aucun sauté ni répété.');
        }
    }

    public function testClicksOfTheShortDayAndTheLongDayAreReadBack(): void
    {
        $link = $this->link('lea@example.com');
        $this->clicks($link, '2027-03-28', 2);
        $this->clicks($link, '2027-10-31', 3);

        self::mockTime('2027-11-01 12:00:00 UTC');
        $this->assertSame(3, $this->statistics()->lastDays($link)['2027-10-31']);
        $this->assertSame(0, $this->statistics()->lastDays($link)['2027-10-30']);
        self::mockTime('2027-03-29 12:00:00 UTC');
        $this->assertSame(2, $this->statistics()->lastDays($link)['2027-03-28']);
    }

    public function testTheTotalCountsEveryDayEverRecorded(): void
    {
        $link = $this->link('lea@example.com');
        $other = $this->link('karim@example.com');
        $this->clicks($link, '2027-01-09', 4);
        $this->clicks($link, '2026-01-01', 10); // bien avant les trente jours : le total les compte
        $this->clicks($other, '2027-01-09', 7);

        $statistics = $this->statistics();
        $this->assertSame(14, $statistics->total($link));
        $this->assertSame(7, $statistics->total($other));
        $this->assertSame(0, $statistics->total($this->link('lea@example.com', 1)), 'Aucun clic : zéro.');
    }

    public function testTotalsOfSeveralLinksTakeOneQuery(): void
    {
        $first = $this->link('lea@example.com');
        $second = $this->link('lea@example.com', 1);
        $third = $this->link('lea@example.com', 2);
        $this->clicks($first, '2027-01-09', 3);
        $this->clicks($first, '2027-01-08', 2);
        $this->clicks($second, '2027-01-09', 1);

        $this->assertSame(
            [5, 1, 0],
            array_values($this->statistics()->totalsOf([$first, $second, $third])),
        );
        $this->assertSame([$first->getId(), $second->getId(), $third->getId()], array_keys($this->statistics()->totalsOf([$first, $second, $third])));
        $this->assertSame([], $this->statistics()->totalsOf([]));
    }

    private function statistics(): LinkStatistics
    {
        return new LinkStatistics($this->connection, $this->clock());
    }

    private function link(string $email, int $position = 0): Link
    {
        $links = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Link::class)->findBy(['owner' => self::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Member::class)->findOneBy(['email' => $email])], ['id' => 'ASC']);

        return $links[$position];
    }

    private function clicks(Link $link, string $day, int $clicks): void
    {
        $this->connection->executeStatement('INSERT INTO daily_click (link_id, day, clicks) VALUES (?, ?, ?)', [$link->getId(), $day, $clicks]);
    }
}
