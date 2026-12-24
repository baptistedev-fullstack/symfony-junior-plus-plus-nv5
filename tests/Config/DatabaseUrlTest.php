<?php

namespace App\Tests\Config;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Un mot de passe de base avec « @ », « ; » ou « % » doit passer par DATABASE_URL, une fois encodé (%40, %3B, %25).
 */
class DatabaseUrlTest extends KernelTestCase
{
    private ?string $previous = null;

    protected function setUp(): void
    {
        $this->previous = $_SERVER['DATABASE_URL'] ?? null;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (null === $this->previous) {
            unset($_SERVER['DATABASE_URL'], $_ENV['DATABASE_URL']);
        } else {
            $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $this->previous;
        }
    }

    public function testAnEncodedPasswordReachesTheConnectionDecoded(): void
    {
        // « %25rd » ressemble à un paramètre du conteneur (« %40ss% ») : avec « resolve: », Symfony le chercherait et échouerait.
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'postgresql://app:p%40ss%3Bw%25rd@127.0.0.1:5499/app?serverVersion=16&charset=utf8';

        self::bootKernel();
        $params = self::getContainer()->get(Connection::class)->getParams();

        $this->assertSame('p@ss;w%rd', $params['password']);
        $this->assertSame('app', $params['user']);
        $this->assertSame('app_test', $params['dbname'], 'La base de test garde son suffixe.');
    }

    public function testASemicolonNeedsNoEncoding(): void
    {
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'postgresql://app:mot;passe@127.0.0.1:5499/app?serverVersion=16&charset=utf8';

        self::bootKernel();

        $this->assertSame('mot;passe', self::getContainer()->get(Connection::class)->getParams()['password']);
    }
}
