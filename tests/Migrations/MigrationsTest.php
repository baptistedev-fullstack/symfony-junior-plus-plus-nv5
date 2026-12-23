<?php

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Revenir en arrière, puis repartir : la CI et la production ne jouent jamais que l'aller. PostgreSQL annule aussi les changements de schéma avec
 * la transaction du test : la base des autres tests n'est pas touchée.
 */
class MigrationsTest extends KernelTestCase
{
    public function testEveryMigrationCanBeUndoneAndPlayedAgain(): void
    {
        $before = $this->columns();
        $this->assertContains('link.target character varying', $before);

        // Deux noyaux, comme deux commandes lancées à la main : Doctrine ne rejoue pas une migration déjà jouée par le même objet. Créés avant le retour
        // en arrière : en changeant de noyau, le test vide cache_items, qui n'existe plus ensuite.
        $undo = $this->migrateCommand();
        $redo = $this->migrateCommand();

        $this->assertSame(0, $undo->execute(['version' => 'first'], ['interactive' => false]), $undo->getDisplay());
        $this->assertSame([], preg_grep('/^doctrine_migration_versions\./', $this->columns(), \PREG_GREP_INVERT), 'Il ne reste que le registre des migrations.');

        $this->assertSame(0, $redo->execute(['version' => 'latest'], ['interactive' => false]), $redo->getDisplay());
        $this->assertSame($before, $this->columns());
    }

    private function migrateCommand(): CommandTester
    {
        return new CommandTester((new Application(self::createKernel()))->find('doctrine:migrations:migrate'));
    }

    /**
     * Les colonnes de la base, dans l'ordre alphabétique : « table.colonne type ».
     *
     * @return list<string>
     */
    private function columns(): array
    {
        return array_map(strval(...), self::getContainer()->get(Connection::class)->fetchFirstColumn(
            "SELECT table_name || '.' || column_name || ' ' || data_type FROM information_schema.columns WHERE table_schema = 'public' ORDER BY 1",
        ));
    }
}
