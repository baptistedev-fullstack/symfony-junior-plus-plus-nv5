<?php

namespace App\Tests\Config;

use App\Tests\Support\LinkWebTestCase;
use Symfony\Component\Routing\Route;

/**
 * Un jeton sans état se vérifie par Origin ou, si le navigateur ne l'envoie pas, par Referer. Caddy retire le Referer partout, sauf pour les
 * adresses de docker/Caddyfile : ce doit être exactement celles des formulaires dont le jeton est sans état, quel que soit le fichier de
 * configuration qui le déclare. Une adresse oubliée refuserait le formulaire à ces navigateurs, sans que rien d'autre ne le montre.
 */
class StatelessTokenRefererTest extends LinkWebTestCase
{
    /** Ce que Symfony écrit dans le formulaire à la place d'un jeton tiré au hasard, quand il est sans état. */
    private const string STATELESS_VALUE = 'csrf-token';

    /** Les routes GET sans formulaire : contrôles de santé, redirections, aperçu des pages d'erreur. */
    private const array WITHOUT_FORM = ['_preview_error', 'app_health_alive', 'app_health_ready', 'app_home', 'app_redirect'];

    public function testCaddyKeepsTheRefererForEveryFormWithAStatelessToken(): void
    {
        $code = $this->linksOf('lea@example.com')[0]->getCode();
        $pages = ['app_login' => '/connexion', 'app_link_index' => '/liens', 'app_link_statistics' => '/liens/'.$code.'/statistiques'];
        $this->assertSame([], array_diff($this->readableRoutes(), array_keys($pages), self::WITHOUT_FORM), 'Une nouvelle page est à ajouter ici.');

        $actions = [];
        foreach ($pages as $route => $path) {
            if ('app_login' !== $route) {
                $this->logIn('lea@example.com');
            }
            $crawler = $this->client->request('GET', $path);
            $this->assertResponseIsSuccessful($path);
            foreach ($crawler->filter('form[method="post"]:has(input[value="'.self::STATELESS_VALUE.'"])')->extract(['action']) as $action) {
                $actions[] = '' === $action ? $path : (string) parse_url($action, \PHP_URL_PATH);
            }
        }
        $actions = array_values(array_unique($actions));
        sort($actions);

        $this->assertNotSame([], $actions, 'Aucun jeton sans état trouvé : le test ne prouverait rien.');
        $this->assertSame($actions, $this->addressesOfTheCaddyfile());
    }

    /**
     * @return list<string>
     */
    private function readableRoutes(): array
    {
        $routes = static::getContainer()->get('router')->getRouteCollection()->all();

        return array_keys(array_filter($routes, static fn (Route $route): bool => [] === $route->getMethods() || \in_array('GET', $route->getMethods(), true)));
    }

    /**
     * @return list<string>
     */
    private function addressesOfTheCaddyfile(): array
    {
        if (1 !== preg_match('/^\t\tvars \{http\.request\.uri\.path\} (.+)$/m', (string) file_get_contents(__DIR__.'/../../docker/Caddyfile'), $matches)) {
            self::fail('La ligne « vars » du Caddyfile est introuvable.');
        }
        $addresses = explode(' ', $matches[1]);
        sort($addresses);

        return $addresses;
    }
}
