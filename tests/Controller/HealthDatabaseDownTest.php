<?php

namespace App\Tests\Controller;

use App\Controller\HealthController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;

/**
 * Le contrôle « prêt » quand la base ne répond pas : 503, sans rien dire de la panne.
 */
class HealthDatabaseDownTest extends TestCase
{
    public function testADatabaseThatDoesNotAnswerGives503WithAnEmptyBody(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))->method('fetchOne')->willThrowException($this->failure(DriverException::class));

        $response = new HealthController($connection)->ready();

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('', $response->getContent(), 'Aucun détail dans le corps.');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testAStaleConnectionIsClosedAndTheCheckRetriedOnce(): void
    {
        $calls = 0;
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('close');
        $connection->method('fetchOne')->willReturnCallback(function () use (&$calls) {
            if (1 === ++$calls) {
                throw $this->failure(ConnectionLost::class);
            }

            return 1;
        });

        $response = new HealthController($connection)->ready();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(2, $calls);
    }

    public function testTheLivenessCheckNeverUsesTheConnection(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method($this->anything());

        $response = new HealthController($connection)->alive();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    /**
     * @param class-string<DriverException> $class
     */
    private function failure(string $class): DriverException
    {
        return new $class(PdoDriverException::new(new \PDOException('SQLSTATE[08006] password=secret@db')), null);
    }
}
