<?php

namespace App\Tests\Link;

use App\Link\TargetNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TargetNormalizerTest extends TestCase
{
    #[DataProvider('targets')]
    public function testNormalize(string $target, ?string $expected): void
    {
        $this->assertSame($expected, TargetNormalizer::normalize($target));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function targets(): iterable
    {
        // Déjà en ASCII : rien ne change, pas même la casse ou les « % » isolés.
        yield 'ASCII' => ['https://Example.com/A%20b?q=1#x', 'https://Example.com/A%20b?q=1#x'];
        yield 'ASCII, pourcentage isolé' => ['https://example.com/100%', 'https://example.com/100%'];

        // L'hôte passe en punycode.
        yield 'hôte accentué' => ['https://exämple.fr/page', 'https://xn--exmple-cua.fr/page'];
        yield 'hôte en idéogrammes, avec port' => ['http://例え.jp:8080/', 'http://xn--r8jz45g.jp:8080/'];
        yield 'hôte en majuscules accentuées' => ['https://EXÄMPLE.fr', 'https://xn--exmple-cua.fr'];

        // Le reste : chaque octet non ASCII devient %XX, un %XX déjà présent n'est pas encodé une seconde fois.
        yield 'chemin accentué' => ['https://example.com/café', 'https://example.com/caf%C3%A9'];
        yield 'requête et ancre accentuées' => ['https://example.com/?q=é#ï', 'https://example.com/?q=%C3%A9#%C3%AF'];
        yield 'idéogramme' => ['https://example.com/例', 'https://example.com/%E4%BE%8B'];
        yield '%XX déjà présent, avec un caractère accentué' => ['https://example.com/a%20é%C3%A9', 'https://example.com/a%20%C3%A9%C3%A9'];
        yield 'hôte et chemin' => ['https://exämple.fr/café', 'https://xn--exmple-cua.fr/caf%C3%A9'];
        yield 'pourcentage isolé à côté d\'un accent' => ['https://example.com/100%é', 'https://example.com/100%%C3%A9'];

        // Un « ä » dans le chemin ne touche pas l'hôte ASCII, un « @ » ou un « : » du chemin ne fausse pas la lecture de l'autorité.
        yield 'deux-points et arobase dans le chemin' => ['https://example.com/a@b:c/é', 'https://example.com/a@b:c/%C3%A9'];

        // Un hôte que l'intl refuse.
        yield 'hôte refusé' => ["https://ex\u{FFFD}mple.fr/", null];
    }
}
