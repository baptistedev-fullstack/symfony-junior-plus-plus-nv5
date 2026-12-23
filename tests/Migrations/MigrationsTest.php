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
        $before = $this->schema();
        $this->assertContains('link.target : varchar(2048), obligatoire', $before);

        // Deux noyaux, comme deux commandes lancées à la main : Doctrine ne rejoue pas une migration déjà jouée par le même objet. Créés avant le retour
        // en arrière : en changeant de noyau, le test vide cache_items, qui n'existe plus ensuite.
        $undo = $this->migrateCommand();
        $redo = $this->migrateCommand();

        $this->assertSame(0, $undo->execute(['version' => 'first'], ['interactive' => false]), $undo->getDisplay());
        $this->assertSame([], preg_grep('/^doctrine_migration_versions\b/', $this->schema(), \PREG_GREP_INVERT), 'Il ne reste que le registre des migrations.');

        $this->assertSame(0, $redo->execute(['version' => 'latest'], ['interactive' => false]), $redo->getDisplay());
        $this->assertSame($before, $this->schema());
    }

    private function migrateCommand(): CommandTester
    {
        return new CommandTester((new Application(self::createKernel()))->find('doctrine:migrations:migrate'));
    }

    /**
     * Ce que contient la base : une ligne par colonne, par index et par contrainte, chacune précédée du nom de sa table.
     *
     * @return list<string>
     */
    private function schema(): array
    {
        $lines = self::getContainer()->get(Connection::class)->fetchFirstColumn(<<<'SQL'
            SELECT table_name || '.' || column_name || ' : ' || udt_name || COALESCE('(' || character_maximum_length || ')', '')
                || CASE is_nullable WHEN 'NO' THEN ', obligatoire' ELSE '' END || COALESCE(', défaut ' || column_default, '') || CASE is_identity WHEN 'YES' THEN ', numéroté' ELSE '' END
            FROM information_schema.columns WHERE table_schema = 'public'
            UNION ALL
            SELECT tablename || ' index : ' || indexdef FROM pg_indexes WHERE schemaname = 'public'
            UNION ALL
            SELECT conrelid::regclass || ' contrainte : ' || conname || ' ' || pg_get_constraintdef(oid) FROM pg_constraint WHERE connamespace = 'public'::regnamespace
            ORDER BY 1
            SQL);

        return array_map(strval(...), $lines);
    }
}
