<?php

namespace App\Tests\Link;

use App\Link\LinkResolver;
use App\Link\ResolvedLink;
use App\Tests\Support\FlakyConnection;
use App\Tests\Support\LinkServiceTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\SyntaxErrorException;
use Doctrine\DBAL\Tools\DsnParser;

class LinkResolverTest extends LinkServiceTestCase
{
    private const string PREFIX = 'resolveur-';

    private ?FlakyConnection $own = null;
    private ?Connection $admin = null;

    protected function tearDown(): void
    {
        // Ce que testALostConnectionIsRetriedOnceOnly a écrit, par une connexion à part et pour de bon : le retour en arrière de dama ne
        // le retire pas. Le test le supprime même après un échec.
        if (null !== $this->admin) {
            $this->cleanUp($this->admin);
            $this->admin->close();
        }
        $this->own?->close();
        parent::tearDown();
    }

    public function testAnActiveLinkIsResolved(): void
    {
        $id = $this->firstLinkId('lea@example.com');
        $code = (string) $this->connection->fetchOne('SELECT code FROM link WHERE id = ?', [$id]);

        $resolved = new LinkResolver($this->connection)->resolve($code);

        $this->assertEquals(new ResolvedLink($id, 'https://symfony.com/doc'), $resolved);
    }

    public function testUnknownDisabledAndWrongCaseCodesResolveToNull(): void
    {
        $resolver = new LinkResolver($this->connection);
        $this->connection->executeStatement("UPDATE link SET code = 'aBcDeFg' WHERE id = ?", [$this->firstLinkId('karim@example.com')]);
        $disabled = (string) $this->connection->fetchOne('SELECT code FROM link WHERE NOT active LIMIT 1');

        $this->assertNull($resolver->resolve('zzzzzzz'), 'Un code inconnu.');
        $this->assertNull($resolver->resolve($disabled), 'Un lien désactivé.');
        $this->assertInstanceOf(ResolvedLink::class, $resolver->resolve('aBcDeFg'));
        $this->assertNull($resolver->resolve('abcdefg'), 'Un code est sensible à la casse.');
        $this->assertNull($resolver->resolve('ABCDEFG'));
    }

    public function testALostConnectionIsRetriedOnceOnly(): void
    {
        // Une vraie connexion, à part : celle des tests vit dans la transaction de dama (ruling 4), qu'on ne tue pas.
        $this->admin = $this->newConnection(Connection::class);
        $this->cleanUp($this->admin);
        $own = $this->newConnection(FlakyConnection::class);
        $this->assertInstanceOf(FlakyConnection::class, $own);
        $this->own = $own;
        $own->killer = $this->admin;

        $this->admin->executeStatement("INSERT INTO member (email, display_name, password) VALUES ('".self::PREFIX."a@example.test', 'Résolveur', 'sans-importance')");
        $owner = (int) $this->admin->fetchOne('SELECT id FROM member WHERE email LIKE ?', [self::PREFIX.'%']);
        $this->admin->executeStatement("INSERT INTO link (code, target, owner_id, created_at, active) VALUES ('rEsOlVe', 'https://example.org/resolveur', ?, now() at time zone 'utc', TRUE)", [$owner]);
        $linkId = (int) $this->admin->fetchOne("SELECT id FROM link WHERE code = 'rEsOlVe'");
        $resolver = new LinkResolver($own);

        // Sans panne : la connexion sert.
        $this->assertEquals(new ResolvedLink($linkId, 'https://example.org/resolveur'), $resolver->resolve('rEsOlVe'));
        $this->assertSame(1, $own->attempts);

        // Une connexion tuée (pg_terminate_backend) avant la requête : la première tentative échoue, la seconde se reconnecte et réussit.
        $before = $own->backendPid();
        $own->attempts = 0;
        $own->kills = 1;
        $this->assertEquals(new ResolvedLink($linkId, 'https://example.org/resolveur'), $resolver->resolve('rEsOlVe'));
        $this->assertSame(2, $own->attempts, 'Un échec, un seul nouvel essai.');
        $this->assertNotSame($before, $own->backendPid(), 'Le nouvel essai s\'est fait sur une nouvelle connexion à la base.');

        // Tuée aussi pendant le nouvel essai : une exception, et pas de troisième tentative.
        $own->attempts = 0;
        $own->kills = 2;
        try {
            $resolver->resolve('rEsOlVe');
            $this->fail('Deux connexions perdues de suite doivent lever une exception.');
        } catch (ConnectionLost) {
            $this->assertSame(2, $own->attempts, 'Une tentative, un nouvel essai, et c\'est tout.');
        }

        // Le résolveur ne garde aucun état : la requête suivante réussit.
        $own->kills = 0;
        $this->assertEquals(new ResolvedLink($linkId, 'https://example.org/resolveur'), $resolver->resolve('rEsOlVe'));
    }

    public function testAnotherSqlErrorIsNotRetried(): void
    {
        $this->admin = $this->newConnection(Connection::class);
        $own = $this->newConnection(FlakyConnection::class);
        $this->assertInstanceOf(FlakyConnection::class, $own);
        $this->own = $own;
        $own->sql = 'SELEC id FROM link';

        try {
            new LinkResolver($own)->resolve('abcdefg');
            $this->fail('Une erreur SQL qui n\'est pas une connexion perdue doit être levée.');
        } catch (SyntaxErrorException) {
            $this->assertSame(1, $own->attempts, 'Aucun nouvel essai pour une autre erreur SQL.');
        }
    }

    /**
     * @template T of Connection
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function newConnection(string $class): Connection
    {
        $url = $_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL');
        $this->assertIsString($url, 'DATABASE_URL est fournie par « symfony php ».');
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse($url);
        $params['dbname'] = ($params['dbname'] ?? '').'_test';
        $params['wrapperClass'] = $class;

        return DriverManager::getConnection($params);
    }

    private function cleanUp(Connection $db): void
    {
        $db->executeStatement('DELETE FROM link WHERE owner_id IN (SELECT id FROM member WHERE email LIKE ?)', [self::PREFIX.'%']);
        $db->executeStatement('DELETE FROM member WHERE email LIKE ?', [self::PREFIX.'%']);
    }
}
