<?php

namespace App\Tests\Validator;

use App\Validator\SafeTarget;
use App\Validator\SafeTargetValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<SafeTargetValidator>
 */
class SafeTargetValidatorTest extends ConstraintValidatorTestCase
{
    private const string SCHEME = 'L\'adresse doit commencer par http:// ou https://.';
    private const string INVALID = 'Cette adresse n\'est pas valide.';
    private const string SELF = 'Un lien court ne peut pas mener à un autre lien de ce site.';

    protected function createValidator(): SafeTargetValidator
    {
        return new SafeTargetValidator('https://court.test');
    }

    #[DataProvider('targets')]
    public function testTarget(string $target, ?string $expectedMessage): void
    {
        $this->validator->validate($target, new SafeTarget());

        if (null === $expectedMessage) {
            $this->assertNoViolation();

            return;
        }

        $this->buildViolation($expectedMessage)->assertRaised();
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function targets(): iterable
    {
        // Acceptées
        yield 'https' => ['https://example.com', null];
        yield 'http, chemin, requête et ancre' => ['http://example.com/a/b?c=1&d=2#e', null];
        yield 'schéma en majuscules' => ['HTTPS://EXAMPLE.COM/Page', null];
        yield 'port' => ['https://example.com:8443/x', null];
        yield 'port à 65535' => ['https://example.com:65535/x', null];
        yield 'adresse non ASCII qui, normalisée, tient dans 2048 caractères' => ['https://exämple.fr/'.str_repeat('é', 300).str_repeat('a', 2048 - \strlen('https://xn--exmple-cua.fr/') - 300 * 6), null];
        yield 'adresse IPv4' => ['http://192.0.2.10/x', null];
        yield 'adresse IPv6' => ['https://[2001:db8::1]/x', null];
        yield 'nom de domaine accentué (IDN)' => ['https://exämple.fr/page', null];
        yield 'idéogrammes (IDN)' => ['https://例え.jp/', null];
        yield 'un autre site dont le nom ressemble à celui du site' => ['https://court.test.example.com/', null];
        yield 'un sous-domaine du site, qui est un autre hôte' => ['https://www.court.test/', null];
        yield '2048 caractères' => ['https://example.com/'.str_repeat('a', 2048 - \strlen('https://example.com/')), null];

        // Pas un schéma web (ni un début valide : espace ou retour à la ligne devant)
        yield 'javascript' => ['javascript:alert(1)', self::SCHEME];
        yield 'JavaScript en casse mixte' => ['JavaScript:alert(1)', self::SCHEME];
        yield 'javascript caché derrière une adresse' => ['javascript://example.com/%0Aalert(1)', self::SCHEME];
        yield 'data' => ['data:text/html,<script>alert(1)</script>', self::SCHEME];
        yield 'ftp' => ['ftp://example.com/', self::SCHEME];
        yield 'sans schéma' => ['example.com/page', self::SCHEME];
        yield 'schéma relatif' => ['//example.com/page', self::SCHEME];
        yield 'une seule barre' => ['https:/example.com', self::SCHEME];
        yield 'espace au début' => [' https://example.com', self::SCHEME];
        yield 'retour à la ligne au début' => ["\nhttps://example.com", self::SCHEME];
        yield 'tabulation au début' => ["\thttps://example.com", self::SCHEME];
        yield 'javascript après un espace' => [' javascript:alert(1)', self::SCHEME];

        // Pas une adresse sûre
        yield 'hôte absent' => ['https://', self::INVALID];
        yield 'hôte absent, chemin seul' => ['https:///chemin', self::INVALID];
        yield 'identifiant qui masque l\'hôte réel' => ['https://banque.fr@pirate.example', self::INVALID];
        yield 'identifiant et mot de passe' => ['https://membre:secret@example.com/', self::INVALID];
        yield 'identifiant vide' => ['https://@example.com/', self::INVALID];
        yield 'espace dans l\'adresse' => ['https://example.com/a b', self::INVALID];
        yield 'espace dans l\'hôte' => ['https://exa mple.com/', self::INVALID];
        yield 'espace à la fin' => ['https://example.com/ ', self::INVALID];
        yield 'retour à la ligne dans l\'adresse' => ["https://example.com/\nSet-Cookie: a=b", self::INVALID];
        yield 'retour chariot' => ["https://example.com/\r", self::INVALID];
        yield 'octet nul' => ["https://example.com/\0", self::INVALID];
        yield 'caractère de contrôle' => ["https://example.com/\x07", self::INVALID];
        yield 'DEL' => ["https://example.com/\x7f", self::INVALID];
        yield 'espace insécable' => ["https://example.com/\u{00A0}", self::INVALID];
        yield 'marque de droite à gauche' => ["https://example.com/\u{202E}", self::INVALID];
        yield 'octets qui ne sont pas de l\'UTF-8' => ["https://example.com/\xff", self::INVALID];
        yield 'antislash, que les navigateurs lisent comme une barre' => ['https://example.com\\@pirate.example/', self::INVALID];
        yield 'port à 65536' => ['https://example.com:65536/', self::INVALID];
        yield 'port à 99999' => ['https://example.com:99999/', self::INVALID];
        yield 'hôte que l\'intl refuse' => ["https://ex\u{FFFD}mple.fr/", self::INVALID];
        yield 'port impossible' => ['https://example.com:99999999/', self::INVALID];
        yield 'port qui n\'est pas un nombre' => ['https://example.com:http/', self::INVALID];
        yield 'plusieurs hôtes' => ['https://example.com:80:81/', self::INVALID];
        yield 'hôte qui commence par un tiret' => ['https://-example.com/', self::INVALID];
        yield 'adresse non ASCII qui, normalisée, dépasse 2048 caractères' => ['https://exämple.fr/'.str_repeat('é', 300).str_repeat('a', 2048 - \strlen('https://xn--exmple-cua.fr/') - 300 * 6 + 1), self::INVALID];
        yield '2049 caractères' => ['https://example.com/'.str_repeat('a', 2049 - \strlen('https://example.com/')), self::INVALID];

        // Le site lui-même
        yield 'le site' => ['https://court.test/abc2345', self::SELF];
        yield 'le site en majuscules' => ['https://COURT.TEST/abc2345', self::SELF];
        yield 'le site, schéma http' => ['http://court.test/', self::SELF];
        yield 'le site, schéma en majuscules' => ['HTTP://Court.Test/', self::SELF];
        yield 'le site, avec un point final' => ['https://court.test./abc2345', self::SELF];
        // Les formes non ASCII qui, converties par l'IDNA, deviennent l'hôte du site ou une adresse refusée : les règles valent aussi pour
        // la forme normalisée, celle qui est enregistrée et suivie par le navigateur.
        yield 'le site, point final idéographique U+3002' => ['https://court.test。/x', self::SELF];
        yield 'le site en majuscules, point final U+3002' => ['https://COURT.test。/x', self::SELF];
        yield 'plusieurs points finaux U+3002 (refusé : hôte invalide)' => ['https://court.test。。/x', self::INVALID];
        yield 'le site, point final U+3002 et port' => ['https://court.test。:8443/x', self::SELF];
        yield 'le site, point U+FF0E au milieu' => ['https://court．test/x', self::SELF];
        yield 'le site, point U+FF61 au milieu' => ['https://court｡test/x', self::SELF];
        yield 'le site, point final U+FF0E' => ['https://court.test．/x', self::SELF];
        yield 'le site, point final U+FF61' => ['https://court.test｡/x', self::SELF];
        yield 'le site en pleine largeur' => ['https://ｃｏｕｒｔ．ｔｅｓｔ/x', self::SELF];
        yield 'le site, lettres pleine largeur et point final U+3002' => ['https://ＣＯＵＲＴ.ｔｅｓｔ。/x', self::SELF];
        yield 'arobase pleine largeur U+FF20 dans l\'autorité' => ['https://banque.fr＠pirate.example/', self::INVALID];
        yield 'arobase pleine largeur et hôte du site' => ['https://pirate.example＠court.test/', self::INVALID];
        yield 'deux-points pleine largeur U+FF1A dans l\'autorité' => ['https://court.test：8443/x', self::INVALID];
        yield 'deux-points pleine largeur et identifiant' => ['https://membre：secret＠example.com/', self::INVALID];
        yield 'barre pleine largeur U+FF0F dans l\'autorité' => ['https://pirate.example／@court.test/', self::INVALID];
        yield 'barre pleine largeur après l\'hôte' => ['https://court.test／x', self::INVALID];
        yield 'point d\'interrogation pleine largeur' => ['https://court.test？x', self::INVALID];
        yield 'dièse pleine largeur' => ['https://court.test＃x', self::INVALID];
        yield 'antislash pleine largeur U+FF3C' => ['https://court.test＼@pirate.example/', self::INVALID];
        yield 'pourcentage pleine largeur dans l\'hôte' => ['https://court.test％40pirate.example/', self::INVALID];
        yield 'espace idéographique dans l\'hôte' => ["https://court.test\u{3000}/", self::INVALID];
        yield 'espace de largeur nulle dans l\'hôte' => ["https://court\u{200B}.test/", self::INVALID];
        yield 'trait d\'union conditionnel (caractère de mise en forme, refusé)' => ["https://cou\u{00AD}rt.test/", self::INVALID];
        yield 'le site, avec un port' => ['https://court.test:8443/abc2345', self::SELF];
    }

    public function testEmptyIsLeftToNotBlank(): void
    {
        $this->validator->validate('', new SafeTarget());
        $this->validator->validate(null, new SafeTarget());

        $this->assertNoViolation();
    }

    public function testTheSiteInUnicodeAndInAsciiIsTheSameHost(): void
    {
        new SafeTargetValidator('https://xn--caf-dma.test')->validateInContext('https://CAFÉ.test/abc2345', new SafeTarget(), $this->context);

        $this->buildViolation(self::SELF)->assertRaised();
    }

    public function testASiteConfiguredWithATrailingSlashAndAPortIsStillTheSameHost(): void
    {
        new SafeTargetValidator('http://127.0.0.1:8000/')->validateInContext('http://127.0.0.1:9000/x', new SafeTarget(), $this->context);

        $this->buildViolation(self::SELF)->assertRaised();
    }
}
