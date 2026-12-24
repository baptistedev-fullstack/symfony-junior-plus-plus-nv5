<?php

namespace App\Tests\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Les journaux de production : du JSON sur la sortie d'erreur, dès « warning » (Symfony 8.2 y écrit les 4xx), sans adresse de membre.
 * Les niveaux réels d'une 404 et d'une 500 sont essayés par TraceIdTest, les lignes de l'image par tests/verifier-image.sh.
 */
class MonologConfigTest extends TestCase
{
    /**
     * @return array<string, array<string, mixed>>
     */
    private function handlers(): array
    {
        return Yaml::parseFile(__DIR__.'/../../config/packages/monolog.yaml')['when@prod']['monolog']['handlers'];
    }

    public function testProductionWritesJsonOnStderrFromWarning(): void
    {
        $main = $this->handlers()['main'];

        $this->assertSame('stream', $main['type'], 'Un flux direct : fingers_crossed ne montrerait une 4xx qu\'avec une erreur.');
        $this->assertSame('php://stderr', $main['path']);
        $this->assertSame('warning', $main['level']);
        $this->assertSame('monolog.formatter.json', $main['formatter']);
        $this->assertArrayNotHasKey('excluded_http_codes', $main);
    }

    public function testTheSecurityChannelIsWrittenFromErrorOnly(): void
    {
        // Sous ce niveau, le canal « security » cite l'adresse email des membres.
        $handlers = $this->handlers();

        $this->assertContains('!security', $handlers['main']['channels']);
        $this->assertSame(['security'], $handlers['security']['channels']);
        $this->assertSame('error', $handlers['security']['level']);
        $this->assertSame('monolog.formatter.json', $handlers['security']['formatter']);
    }

    public function testAFailingCacheIsWritten(): void
    {
        // Un compteur de limite illisible ne se voit nulle part ailleurs : la limite, elle, ne refuse simplement plus.
        $this->assertNotContains('!cache', $this->handlers()['main']['channels']);
    }

    public function testNoHandlerKeepsMessagesInMemory(): void
    {
        foreach ($this->handlers() as $name => $handler) {
            $this->assertNotContains($handler['type'], ['fingers_crossed', 'buffer'], $name);
        }
    }
}
