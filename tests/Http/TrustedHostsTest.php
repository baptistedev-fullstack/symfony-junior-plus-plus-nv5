<?php

namespace App\Tests\Http;

use App\Http\HostPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Un site malveillant peut faire pointer son nom vers 127.0.0.1 : son Origin est alors identique à l'hôte demandé,
 * et la protection CSRF ne voit rien. Seul le contrôle de l'hôte l'arrête.
 */
final class TrustedHostsTest extends WebTestCase
{
    #[TestWith(['pirate.example'])]
    #[TestWith(['pirate.example:8080'])]
    #[TestWith(['localhost.pirate.example'])]
    #[TestWith(['127.0.0.1.pirate.example'])]
    public function testAnotherHostIsRefused(string $host): void
    {
        self::createClient()->request('GET', '/sante/vivant', server: ['HTTP_HOST' => $host, 'HTTP_X_FORWARDED_HOST' => 'localhost']);

        self::assertResponseStatusCodeSame(400);
    }

    /**
     * Derrière un proxy déclaré, X-Forwarded-Host ne doit pas être contrôlé à la place de Host.
     */
    public function testADeclaredProxyDoesNotChangeTheCheckedHost(): void
    {
        $_SERVER['SYMFONY_TRUSTED_PROXIES'] = $_ENV['SYMFONY_TRUSTED_PROXIES'] = '127.0.0.1';
        try {
            $client = self::createClient();
            $client->request('GET', '/sante/vivant', server: ['HTTP_HOST' => 'pirate.example', 'HTTP_X_FORWARDED_HOST' => 'localhost']);
            self::assertResponseStatusCodeSame(400);

            $client->request('GET', '/sante/vivant', server: ['HTTP_HOST' => 'localhost', 'HTTP_X_FORWARDED_HOST' => 'pirate.example', 'HTTP_X_FORWARDED_PROTO' => 'https']);
            self::assertResponseIsSuccessful();
            // Le proxy est bien déclaré : son en-tête X-Forwarded-Proto est lu.
            self::assertSame('https://localhost', $client->getRequest()->getSchemeAndHttpHost());
        } finally {
            unset($_SERVER['SYMFONY_TRUSTED_PROXIES'], $_ENV['SYMFONY_TRUSTED_PROXIES']);
            Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        }
    }

    #[TestWith(['localhost'])]
    #[TestWith(['localhost:8000'])]
    #[TestWith(['127.0.0.1:8000'])]
    #[TestWith(['court.test'])]
    public function testTheHostsOfTheSiteAreAccepted(string $host): void
    {
        self::createClient()->request('GET', '/sante/vivant', server: ['HTTP_HOST' => $host]);

        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addresses(): iterable
    {
        yield 'un nom' => ['https://site.example', '^site\.example$'];
        yield 'majuscules, port et chemin' => ['https://Site.Example:8443/ici', '^site\.example$'];
        yield 'IPv6' => ['http://[::1]:8080', '^\[\:\:1\]$'];
    }

    #[DataProvider('addresses')]
    public function testThePatternIsAnchoredAndEscaped(string $address, string $pattern): void
    {
        self::assertSame($pattern, new HostPattern()->getEnv('host_pattern', 'DEFAULT_URI', static fn (): string => $address));
    }

    /**
     * Un motif vide accepterait tous les hôtes.
     */
    public function testAnAddressWithoutAHostStopsTheApplication(): void
    {
        $this->expectException(RuntimeException::class);

        new HostPattern()->getEnv('host_pattern', 'DEFAULT_URI', static fn (): string => 'http://');
    }
}
