<?php

namespace App\Tests\Link;

use App\Link\ClickCounter;
use App\Tests\Support\LinkServiceTestCase;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;

class ClickCounterTest extends LinkServiceTestCase
{
    public function testClicksOfTheSameDayAddUpInOneRow(): void
    {
        $id = $this->firstLinkId('lea@example.com');
        $counter = new ClickCounter($this->connection, $this->clock());

        $counter->record($id);
        $counter->record($id);
        $counter->record($id);

        $this->assertSame(['2027-01-09' => 3], $this->clicksOf($id));
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM daily_click WHERE link_id = ?', [$id]));
    }

    public function testEachLinkAndEachDayHasItsOwnRow(): void
    {
        $lea = $this->firstLinkId('lea@example.com');
        $karim = $this->firstLinkId('karim@example.com');
        $counter = new ClickCounter($this->connection, $this->clock());

        $counter->record($lea);
        $counter->record($karim);
        self::mockTime('2027-01-10 12:00:00 UTC');
        $counter->record($lea);

        $this->assertSame(['2027-01-09' => 1, '2027-01-10' => 1], $this->clicksOf($lea));
        $this->assertSame(['2027-01-09' => 1], $this->clicksOf($karim));
    }

    public function testADayIsAParisDay(): void
    {
        $id = $this->firstLinkId('lea@example.com');
        $counter = new ClickCounter($this->connection, $this->clock());

        // En été (UTC+2), 23 h 30 à Greenwich est 1 h 30 le lendemain à Paris.
        self::mockTime('2027-07-09 23:30:00 UTC');
        $counter->record($id);
        // En hiver (UTC+1), 22 h 59 UTC est encore le même jour à Paris, 23 h 00 UTC est déjà le lendemain.
        self::mockTime('2027-01-09 22:59:00 UTC');
        $counter->record($id);
        self::mockTime('2027-01-09 23:00:00 UTC');
        $counter->record($id);

        $this->assertSame(['2027-01-09' => 1, '2027-01-10' => 1, '2027-07-10' => 1], $this->clicksOf($id));
    }

    public function testDaysAroundTheClockChangesAreParisDays(): void
    {
        $id = $this->firstLinkId('lea@example.com');
        $counter = new ClickCounter($this->connection, $this->clock());

        // Passage à l'heure d'été, dimanche 28 mars 2027 (1 h UTC) : ce jour de Paris ne dure que 23 heures.
        foreach (['2027-03-27 22:59', '2027-03-27 23:00', '2027-03-28 21:59', '2027-03-28 22:00'] as $moment) {
            self::mockTime($moment.':00 UTC');
            $counter->record($id);
        }
        // Retour à l'heure d'hiver, dimanche 31 octobre 2027 (1 h UTC) : ce jour de Paris dure 25 heures.
        foreach (['2027-10-30 21:59', '2027-10-30 22:00', '2027-10-31 22:59', '2027-10-31 23:00'] as $moment) {
            self::mockTime($moment.':00 UTC');
            $counter->record($id);
        }

        $this->assertSame(
            ['2027-03-27' => 1, '2027-03-28' => 2, '2027-03-29' => 1, '2027-10-30' => 1, '2027-10-31' => 2, '2027-11-01' => 1],
            $this->clicksOf($id),
        );
    }

    public function testACounterForAnUnknownLinkFailsWithoutAnyTargetInItsMessage(): void
    {
        try {
            new ClickCounter($this->connection, $this->clock())->record(999999999);
            $this->fail('Un lien inconnu doit lever une exception.');
        } catch (ForeignKeyConstraintViolationException $exception) {
            // Ce message est écrit au journal par la redirection : il ne porte que l'identifiant et le jour, jamais une adresse.
            $this->assertStringNotContainsString('http', $exception->getMessage());
        }
    }
}
