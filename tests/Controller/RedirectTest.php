<?php

namespace App\Tests\Controller;

use App\Entity\Link;
use App\Link\ClickCounter;
use App\Link\CodeGenerator;
use App\Link\LinkResolver;
use App\Tests\Support\LinkWebTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;

class RedirectTest extends LinkWebTestCase
{
    private const string TARGET = 'https://example.org/destination-secrete?jeton=abc';

    public function testRedirectIs302NoStoreAndWithoutCookie(): void
    {
        $code = $this->link('aBcDeFg', self::TARGET);

        $this->client->request('GET', '/'.$code);

        $this->assertResponseStatusCodeSame(302);
        $this->assertResponseHeaderSame('Location', self::TARGET);
        // Symfony ajoute « private » à tout Cache-Control sans « public » : inoffensif, un cache partagé n'en garde rien de toute façon.
        $cacheControl = $this->client->getResponse()->headers;
        $this->assertTrue($cacheControl->hasCacheControlDirective('no-store'));
        $this->assertFalse($cacheControl->hasCacheControlDirective('public'));
        $this->assertFalse($cacheControl->hasCacheControlDirective('max-age'));
        $this->assertSame([], $this->client->getResponse()->headers->getCookies(), 'Aucun cookie.');
        $this->assertFalse($this->client->getResponse()->headers->has('Set-Cookie'));
        $this->assertTrue($this->client->getRequest()->attributes->get('_stateless'), 'La route est sans état : ni session, ni cookie.');
        $this->assertFalse($this->client->getResponse()->headers->has('ETag'));
        $this->assertSame(1, $this->clicks($code));
    }

    public function testEveryClickIsCounted(): void
    {
        $code = $this->link('aBcDeFg', self::TARGET);

        $this->client->request('GET', '/'.$code);
        $this->client->request('GET', '/'.$code);
        $this->client->request('GET', '/'.$code);

        $this->assertSame(3, $this->clicks($code));
        $this->assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM daily_click'), 'Une ligne pour le jour.');
        $this->assertSame('2027-01-09', $this->connection()->fetchOne('SELECT day FROM daily_click'));
    }

    public function testUnknownDisabledAndWrongCaseCodesAre404(): void
    {
        $this->link('aBcDeFg', self::TARGET);
        $disabled = $this->linksOf('lea@example.com')[2]->getCode();

        foreach (['zzzzzzz' => 'inconnu', $disabled => 'désactivé', 'abcdefg' => 'mauvaise casse', 'ABCDEFG' => 'mauvaise casse'] as $code => $why) {
            $this->client->request('GET', '/'.$code);
            $this->assertResponseStatusCodeSame(404, $why);
            $this->assertResponseNotHasHeader('Location');
        }

        // Pas un code (trop court, trop long, caractère qui n'est pas de l'alphabet) : la route ne le connaît même pas.
        foreach (['/abcdef', '/abcdefgh', '/0bcdefg', '/abcdefO'] as $path) {
            $this->client->request('GET', $path);
            $this->assertResponseStatusCodeSame(404, $path);
        }

        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM daily_click'), 'Aucun clic enregistré.');
    }

    public function testHeadRedirectsWithoutCounting(): void
    {
        $code = $this->link('aBcDeFg', self::TARGET);

        $this->client->request('HEAD', '/'.$code);

        $this->assertResponseStatusCodeSame(302);
        $this->assertResponseHeaderSame('Location', self::TARGET);
        $this->assertSame(0, $this->clicks($code));
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM daily_click'));
    }

    public function testOnlyGetAndHeadAreAllowed(): void
    {
        $code = $this->link('aBcDeFg', self::TARGET);

        $this->client->request('POST', '/'.$code);

        $this->assertResponseStatusCodeSame(405);
        $this->assertSame(0, $this->clicks($code));
    }

    public function testTheRedirectSurvivesACountingFailure(): void
    {
        $code = $this->link('aBcDeFg', self::TARGET);
        $failing = $this->createStub(ClickCounter::class);
        $failing->method('record')->willThrowException(new \RuntimeException('La base ne répond plus.'));
        static::getContainer()->set(ClickCounter::class, $failing);
        $logs = static::getContainer()->get(TestHandler::class);
        $this->assertInstanceOf(TestHandler::class, $logs);

        $this->client->request('GET', '/'.$code);

        $this->assertResponseStatusCodeSame(302);
        $this->assertResponseHeaderSame('Location', self::TARGET);
        $errors = array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => $record->level->value >= Level::Error->value));
        $this->assertCount(1, $errors, 'Une erreur au journal.');
        $this->assertSame(Level::Error, $errors[0]->level);
        $written = json_encode([$errors[0]->message, $errors[0]->context, $errors[0]->extra], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($code, $written, 'Le code du lien est au journal.');
        $this->assertStringContainsString('La base ne répond plus.', $written, 'Le message de l\'exception est au journal : un bogue se diagnostique.');
        $this->assertStringNotContainsString('destination-secrete', $written, 'Pas l\'adresse de destination.');
        $this->assertStringNotContainsString('example.org', $written);
    }

    public function testAFailingResolverGivesTheGenericErrorPageWithoutCookie(): void
    {
        $failing = $this->createStub(LinkResolver::class);
        $failing->method('resolve')->willThrowException(new \RuntimeException('SQLSTATE[08006] host=base.interne password=secret'));
        static::getContainer()->set(LinkResolver::class, $failing);

        $this->client->request('GET', '/aBcDeFg');

        $this->assertResponseStatusCodeSame(500);
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Une erreur est survenue.', $content);
        $this->assertStringNotContainsString('SQLSTATE', $content);
        $this->assertStringNotContainsString('base.interne', $content);
        $this->assertStringNotContainsString('RuntimeException', $content);
        $this->assertFalse($this->client->getResponse()->headers->has('Set-Cookie'), 'Aucun cookie, même sur la page d\'erreur.');
        $this->assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    public function testTheRedirectRouteUsesTheCodePattern(): void
    {
        $route = static::getContainer()->get('router')->getRouteCollection()->get('app_redirect');

        $this->assertNotNull($route);
        $this->assertSame('/{code}', $route->getPath());
        $this->assertSame(CodeGenerator::PATTERN, $route->getRequirement('code'));
        $this->assertTrue($route->getDefault('_stateless'));
    }

    private function link(string $code, string $target): string
    {
        $link = new Link($code, $target, $this->member('lea@example.com'), new \DateTimeImmutable('2027-01-01 00:00:00 UTC'));
        $this->entityManager->persist($link);
        $this->entityManager->flush();

        return $code;
    }

    private function clicks(string $code): int
    {
        return (int) $this->connection()->fetchOne('SELECT COALESCE(SUM(c.clicks), 0) FROM daily_click c JOIN link l ON l.id = c.link_id WHERE l.code = ?', [$code]);
    }
}
