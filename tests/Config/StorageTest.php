<?php

namespace App\Tests\Config;

use App\Tests\Support\LinkWebTestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Le conteneur ne garde rien : les sessions et les compteurs des limites sont dans PostgreSQL.
 */
class StorageTest extends LinkWebTestCase
{
    public function testSessionsAndLimitersLiveInPostgres(): void
    {
        // Les compteurs : une tentative de connexion ratée et une création de lien laissent chacune une ligne dans cache_items,
        // lue ici par la connexion de la base, qui n'est pas celle du cache (LinkWebTestCase a vidé le cache avant le test).
        $this->assertSame(0, $this->cacheRows(), 'Le test part d\'un cache vide.');

        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', ['_username' => 'karim@example.com', '_password' => 'mauvais']);
        $afterLogin = $this->cacheRows();
        $this->assertGreaterThan(0, $afterLogin, 'La limite de connexion écrit dans cache_items.');

        $this->logIn('lea@example.com');
        $crawler = $this->client->request('GET', '/liens');
        $this->client->request('POST', '/liens', ['link' => ['target' => 'https://example.com/stockage', '_token' => $crawler->filter('input[name="link[_token]"]')->attr('value')]]);
        $this->assertResponseRedirects('/liens');
        $this->assertGreaterThan($afterLogin, $this->cacheRows(), 'La limite de création de liens écrit aussi dans cache_items.');

        // Les sessions : le vrai service de sauvegarde (le noyau de test garde une session factice, voir config/services.yaml).
        $handler = static::getContainer()->get(PdoSessionHandler::class);
        $id = bin2hex(random_bytes(16));
        $this->assertSame(0, $this->sessionRows($id));

        try {
            $handler->open('', 'PHPSESSID');
            $handler->read($id);
            $this->assertTrue($handler->write($id, 'donnees-de-session'));
            $handler->close();

            $this->assertSame(1, $this->sessionRows($id), 'La session est une ligne de la table sessions.');
            $data = $this->connection()->fetchOne('SELECT sess_data FROM sessions WHERE sess_id = ?', [$id]);
            $this->assertSame('donnees-de-session', \is_resource($data) ? stream_get_contents($data) : $data);
        } finally {
            // La ligne a été validée par la connexion du gestionnaire, pas par celle des tests : le retour en arrière de la base ne
            // la retirerait pas. Elle est détruite par le gestionnaire lui-même.
            $handler->open('', 'PHPSESSID');
            $handler->destroy($id);
            $handler->close();
        }
        $this->assertSame(0, $this->sessionRows($id));
    }

    public function testTheTablesComeFromTheMigrationNotFromTheFirstAccess(): void
    {
        // Les deux tables existent avant tout accès : la migration les a créées. Les gestionnaires, eux, ne les créent pas
        // (PdoSessionHandler ne le fait que par createTable(), jamais appelé ; le cache le ferait à la volée si la table manquait,
        // c'est pourquoi la migration doit la fournir).
        foreach (['sessions', 'cache_items'] as $table) {
            $this->assertSame($table, $this->connection()->fetchOne('SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?', [$table]));
        }
        $this->assertSame(
            ['item_data', 'item_id', 'item_lifetime', 'item_time'],
            $this->connection()->fetchFirstColumn('SELECT column_name FROM information_schema.columns WHERE table_name = ? ORDER BY column_name', ['cache_items']),
        );
    }

    private function cacheRows(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM cache_items');
    }

    private function sessionRows(string $id): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM sessions WHERE sess_id = ?', [$id]);
    }
}
