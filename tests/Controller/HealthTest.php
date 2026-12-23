<?php

namespace App\Tests\Controller;

use App\Tests\Support\LinkWebTestCase;
use App\Tests\Support\QueryLogger;
use PHPUnit\Framework\Attributes\DataProvider;

class HealthTest extends LinkWebTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function paths(): iterable
    {
        yield 'vivant' => ['/sante/vivant'];
        yield 'prêt' => ['/sante/pret'];
    }

    #[DataProvider('paths')]
    public function testBothChecksAre200WithoutStateAndNotCached(string $path): void
    {
        $this->client->request('GET', $path);

        $this->assertResponseStatusCodeSame(200);
        $headers = $this->client->getResponse()->headers;
        $this->assertTrue($headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($headers->has('Set-Cookie'), 'Ni session ni cookie.');
        $this->assertTrue($this->client->getRequest()->attributes->get('_stateless'), 'La route est sans état.');
        $this->assertFalse($this->client->getRequest()->hasSession() && $this->client->getRequest()->getSession()->isStarted());
    }

    public function testTheLivenessCheckDoesNotTouchTheDatabase(): void
    {
        $queries = $this->queries();

        $this->client->request('GET', '/sante/vivant');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(0, $queries->count(), 'Aucune requête SQL.');
    }

    public function testTheReadinessCheckAsksTheDatabase(): void
    {
        $queries = $this->queries();

        $this->client->request('GET', '/sante/pret');

        $this->assertGreaterThan(0, $queries->count(), 'Le contrôle « prêt » interroge la base.');
    }

    private function queries(): QueryLogger
    {
        $logger = static::getContainer()->get(QueryLogger::class);
        $logger->reset();

        return $logger;
    }
}
