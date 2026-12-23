<?php

namespace App\Tests\E2E;

use PHPUnit\Framework\Attributes\IgnoreDeprecations;

/**
 * Le parcours d'un membre et d'un visiteur, dans Chrome, sur l'image de production.
 *
 * Les dépréciations ignorées sont celles de php-webdriver, la bibliothèque de Panther, entre ses propres classes : rien à corriger ici.
 */
#[IgnoreDeprecations('Facebook\\\\WebDriver')]
class LinkJourneyTest extends E2ETestCase
{
    public function testLoginShortenVisitAndReadStatistics(): void
    {
        $this->logInAsNewMember();
        $shortUrl = $this->shorten($this->site->destination());
        $this->assertStringStartsWith('0 clic ', $this->text('.link .link-clicks'));

        $this->visit($shortUrl);
        $this->assertSame($this->site->destination(), $this->client()->getCurrentURL());
        $this->assertSame('ok', $this->text('body'), 'La page de destination.');

        $this->visit($this->site->url('/liens'));
        $this->click('.link .link-clicks a');
        $this->waitFor(fn (): bool => str_starts_with($this->text('h1'), 'Statistiques du lien'), 'la page des statistiques');
        $this->assertSame($shortUrl, $this->text('.link-short'));
        $this->assertStringStartsWith('1 clic ', $this->text('.total'));
        $this->assertSame('1', $this->text('.statistics tbody tr:last-child td'), "Le clic est compté aujourd'hui.");
    }

    public function testADisabledLinkStopsWorking(): void
    {
        $this->logInAsNewMember();
        $shortUrl = $this->shorten($this->site->destination());
        $this->visit($shortUrl);
        $this->assertSame($this->site->destination(), $this->client()->getCurrentURL(), 'Avant : le lien marche.');

        $this->visit($this->site->url('/liens'));
        $this->click('.link form button');
        $this->waitFor(fn (): bool => 'Le lien est désactivé.' === $this->text('.flash-success'), 'le message « Le lien est désactivé. »');
        $this->assertSame('Désactivé', $this->text('.link .status'));

        $this->visit($shortUrl);
        $this->assertSame($shortUrl, $this->client()->getCurrentURL(), 'Aucune redirection.');
        $this->assertSame(404, $this->httpStatus());
    }

    public function testNoErrorInTheBrowserConsole(): void
    {
        $this->logInAsNewMember();
        $this->checkPage('la liste vide');
        $this->shorten($this->site->destination());
        $this->checkPage('la liste après une création');
        $this->click('.link .link-clicks a');
        $this->waitFor(fn (): bool => str_starts_with($this->text('h1'), 'Statistiques du lien'), 'la page des statistiques');
        $this->checkPage('les statistiques');
        $this->submit('Se déconnecter');
        $this->waitFor(fn (): bool => $this->site->url('/connexion') === $this->client()->getCurrentURL(), 'la page de connexion');
        $this->checkPage('la connexion');

        // Le contrôle : la lecture de la console voit bien une erreur, et un fichier introuvable.
        $this->script('console.error("erreur témoin"); const image = new Image(); image.src = "/assets/introuvable.png"; document.body.append(image);');
        $seen = '';
        $this->waitFor(function () use (&$seen): bool {
            $seen .= implode("\n", $this->console());

            return str_contains($seen, 'erreur témoin') && str_contains($seen, 'introuvable.png');
        }, 'les deux erreurs témoins dans la console');
    }

    /** Console vide, et assets compilés vraiment chargés : la feuille de style s'applique, chaque fichier porte son empreinte. */
    private function checkPage(string $page): void
    {
        $this->assertSame([], $this->console(), "Console du navigateur, $page.");

        /** @var list<array{name: string, status: int}> $assets */
        $assets = $this->script('return performance.getEntriesByType("resource").map(entry => ({ name: new URL(entry.name).pathname, status: entry.responseStatus }))');
        $names = array_column($assets, 'name');
        foreach (['js', 'css'] as $extension) {
            $this->assertNotEmpty(preg_grep('~^/assets/.+-[\w-]{7,}\.'.$extension.'$~', $names), "Aucun fichier .$extension compilé chargé, $page.");
        }
        foreach ($assets as $asset) {
            $this->assertSame(200, $asset['status'], "{$asset['name']}, $page.");
        }
        $this->assertGreaterThan(0, $this->script('return [...document.styleSheets].reduce((rules, sheet) => rules + sheet.cssRules.length, 0)'), "Aucune règle de style, $page.");
    }
}
