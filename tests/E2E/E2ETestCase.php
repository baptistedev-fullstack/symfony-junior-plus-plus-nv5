<?php

namespace App\Tests\E2E;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Panther\Client;

/**
 * Socle des tests dans un vrai navigateur : un Chrome lancé par Panther, contre l'image de production (ProductionSite).
 *
 * Lancement : « symfony php bin/phpunit --testsuite e2e ». Il faut Docker, l'image, Chrome et un chromedriver de la même version majeure
 * (« vendor/bin/bdi detect drivers »). S'il manque quelque chose, les tests échouent en disant quoi : ils ne sont jamais sautés.
 *
 * Chaque test a son Chrome, avec un profil temporaire et un port libre pour le pilote. En cas d'échec, une capture, le journal de la
 * console et ceux des conteneurs vont dans var/e2e/.
 *
 * Mêmes variables que Panther : PANTHER_NO_HEADLESS, PANTHER_NO_SANDBOX (exigé par certains runners), PANTHER_CHROME_ARGUMENTS et
 * PANTHER_CHROME_DRIVER_BINARY.
 */
abstract class E2ETestCase extends TestCase
{
    private const string PASSWORD = 'mot-de-passe-du-test';
    private const int WAIT_SECONDS = 15;

    protected ProductionSite $site;
    private ?Client $client = null;
    private string $profile = '';

    protected function setUp(): void
    {
        $this->site = ProductionSite::get();
        $this->client = $this->startChrome();
    }

    protected function tearDown(): void
    {
        try {
            if (null !== $this->client && ($this->status()->isFailure() || $this->status()->isError())) {
                $this->capture();
                $this->site->keepLogs();
            }
        } finally {
            // Ferme Chrome et chromedriver, puis efface le profil.
            $this->client?->quit();
            $this->client = null;
            if ('' !== $this->profile) {
                (new Filesystem())->remove($this->profile);
            }
        }
    }

    private function startChrome(): Client
    {
        $driver = getenv('PANTHER_CHROME_DRIVER_BINARY') ?: \dirname(__DIR__, 2).'/drivers/chromedriver';
        $this->assertFileExists($driver, 'Pas de chromedriver : lancez « vendor/bin/bdi detect drivers ».');

        $this->profile = sys_get_temp_dir().'/nv5-e2e-chrome-'.bin2hex(random_bytes(4));
        $arguments = ['--no-first-run', '--no-default-browser-check', '--window-size=1100,900', '--user-data-dir='.$this->profile];
        if (!filter_var(getenv('PANTHER_NO_HEADLESS'), \FILTER_VALIDATE_BOOLEAN)) {
            array_push($arguments, '--headless=new', '--disable-gpu');
        }
        if (filter_var(getenv('PANTHER_NO_SANDBOX'), \FILTER_VALIDATE_BOOLEAN)) {
            $arguments[] = '--no-sandbox';
        }
        if ('' !== $more = (string) getenv('PANTHER_CHROME_ARGUMENTS')) {
            array_push($arguments, ...explode(' ', $more));
        }

        return Client::createChromeClient($driver, $arguments, [
            'port' => ProductionSite::freePort(),
            'capabilities' => ['goog:loggingPrefs' => ['browser' => 'ALL']],
        ]);
    }

    protected function client(): Client
    {
        return $this->client ?? throw new \LogicException('Le navigateur est fermé.');
    }

    // --- Agir comme un visiteur ou un membre.

    protected function visit(string $url): void
    {
        $this->client()->request('GET', $url);
    }

    /** Un nouveau membre par test, connecté par le formulaire. */
    protected function logInAsNewMember(): void
    {
        $email = 'e2e-'.bin2hex(random_bytes(4)).'@example.com';
        $this->site->createMember($email, self::PASSWORD);
        $this->visit($this->site->url('/connexion'));
        $this->submit('Se connecter', ['_username' => $email, '_password' => self::PASSWORD]);
        $this->waitFor(fn (): bool => $this->site->url('/liens') === $this->client()->getCurrentURL(), 'la liste des liens après la connexion');
    }

    /** Raccourcit une adresse par le formulaire et rend l'adresse courte, telle que la page l'affiche. */
    protected function shorten(string $target): string
    {
        $this->submit('Raccourcir', ['link[target]' => $target]);
        $this->waitFor(fn (): bool => str_starts_with($this->text('.flash-success'), 'Lien créé : '), 'le message « Lien créé »');
        $shortUrl = $this->text('.link .link-short');
        $this->assertSame('Lien créé : '.$shortUrl, $this->text('.flash-success'));
        $this->assertMatchesRegularExpression('~^'.preg_quote($this->site->url('/'), '~').'[2-9a-zA-Z]{7}$~', $shortUrl);

        return $shortUrl;
    }

    // Panther garde la page lue juste après le dernier clic, qui peut être encore l'ancienne : elle est relue avant chaque geste.

    /**
     * @param array<string, string> $values
     */
    protected function submit(string $button, array $values = []): void
    {
        $this->client()->refreshCrawler();
        $this->client()->submitForm($button, $values);
    }

    protected function click(string $selector): void
    {
        $this->client()->refreshCrawler()->filter($selector)->click();
    }

    // --- Ce que la page montre.

    /** Le texte affiché du premier élément, vide s'il n'existe pas. */
    protected function text(string $selector): string
    {
        return trim((string) $this->script('return document.querySelector(arguments[0])?.innerText ?? ""', [$selector]));
    }

    /**
     * @param list<mixed> $arguments
     */
    protected function script(string $script, array $arguments = []): mixed
    {
        return $this->client()->executeScript($script, $arguments);
    }

    /** Le code HTTP de la page affichée. */
    protected function httpStatus(): int
    {
        return (int) $this->script('return performance.getEntriesByType("navigation")[0].responseStatus');
    }

    /**
     * Les messages de la console depuis la dernière lecture : erreurs de JavaScript, fichiers introuvables, contenus refusés par le navigateur.
     *
     * @return list<string>
     */
    protected function console(): array
    {
        $driver = $this->client()->getWebDriver();
        $this->assertInstanceOf(RemoteWebDriver::class, $driver);

        return array_map(static fn (array $entry): string => $entry['level'].' '.$entry['message'], array_values($driver->manage()->getLog('browser')));
    }

    /**
     * Attend qu'une condition soit vraie, 15 secondes au plus. Une erreur dans la condition (page en cours de changement) vaut « pas encore ».
     *
     * @param callable(): bool $condition
     */
    protected function waitFor(callable $condition, string $what): void
    {
        $until = microtime(true) + self::WAIT_SECONDS;
        $lastError = '';
        do {
            try {
                if ($condition()) {
                    return;
                }
            } catch (\Throwable $error) {
                $lastError = ' Dernière erreur : '.$error->getMessage();
            }
            usleep(50_000);
        } while (microtime(true) < $until);

        $this->fail(\sprintf('Après %d secondes, il manque : %s. Page : %s.%s', self::WAIT_SECONDS, $what, $this->client()->getCurrentURL(), $lastError));
    }

    private function capture(): void
    {
        $file = \dirname(__DIR__, 2).'/var/e2e/'.$this->name();
        try {
            $this->client()->takeScreenshot($file.'.png');
            (new Filesystem())->dumpFile($file.'.txt', $this->client()->getCurrentURL()."\n".implode("\n", $this->console())."\n");
        } catch (\Throwable $error) {
            // Un Chrome planté ne se laisse pas photographier : l'échec du test reste le message utile.
            fwrite(\STDERR, "Capture impossible : {$error->getMessage()}\n");
        }
    }
}
