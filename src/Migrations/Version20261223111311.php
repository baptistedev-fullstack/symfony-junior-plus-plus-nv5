<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223111311 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les clics par lien et par jour (jour de Paris), comptés par INSERT ... ON CONFLICT DO UPDATE.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE daily_click (day DATE NOT NULL, clicks INT NOT NULL, link_id INT NOT NULL, PRIMARY KEY (link_id, day))');
        $this->addSql('CREATE INDEX IDX_3AD7A3F4ADA40271 ON daily_click (link_id)');
        $this->addSql('ALTER TABLE daily_click ADD CONSTRAINT FK_3AD7A3F4ADA40271 FOREIGN KEY (link_id) REFERENCES link (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE daily_click DROP CONSTRAINT FK_3AD7A3F4ADA40271');
        $this->addSql('DROP TABLE daily_click');
    }
}
