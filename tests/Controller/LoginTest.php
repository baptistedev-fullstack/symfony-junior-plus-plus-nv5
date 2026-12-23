<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\Tests\Support\LinkWebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class LoginTest extends LinkWebTestCase
{
    public function testLoginAndLogout(): void
    {
        $this->logInByForm('karim@example.com', AppFixtures::PASSWORD);

        $this->assertResponseRedirects('/liens');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('header', 'Karim Benali');

        $this->client->submitForm('Se déconnecter');
        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorNotExists('form[action="/deconnexion"]');
        $this->assertSelectorExists('a[href="/connexion"]');
    }

    public function testWrongPasswordGivesAFrenchMessage(): void
    {
        $this->logInByForm('karim@example.com', 'mauvais');

        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Identifiants invalides.');
        $this->assertInputValueSame('_username', 'karim@example.com');
        $this->assertInputValueSame('_password', '');
    }

    public function testUnknownEmailGivesTheSameMessage(): void
    {
        $this->logInByForm('inconnu@example.com', AppFixtures::PASSWORD);

        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Identifiants invalides.');
    }

    public function testSixthAttemptIsBlockedEvenWithTheRightPassword(): void
    {
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->logInByForm('karim@example.com', 'mauvais');
        }

        $this->logInByForm('karim@example.com', AppFixtures::PASSWORD);

        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Trop de tentatives de connexion échouées');
    }

    public function testTheRightPasswordStillWorksAfterFourFailures(): void
    {
        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            $this->logInByForm('karim@example.com', 'mauvais');
        }

        $this->logInByForm('karim@example.com', AppFixtures::PASSWORD);

        $this->assertResponseRedirects('/liens');
    }

    public function testLoginNeedsAToken(): void
    {
        $this->client->request('POST', '/connexion', ['_username' => 'karim@example.com', '_password' => AppFixtures::PASSWORD]);

        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Jeton CSRF invalide.');
    }

    public function testLogoutNeedsAPost(): void
    {
        $this->client->request('GET', '/deconnexion');

        $this->assertResponseStatusCodeSame(405);
    }

    public function testAnOutdatedHashIsReplacedAtLogin(): void
    {
        // Un hash plus faible que celui que la configuration demande (bcrypt de coût 5, contre le coût minimal de la configuration de test).
        $old = password_hash(AppFixtures::PASSWORD, \PASSWORD_BCRYPT, ['cost' => 5]);
        $this->connection()->executeStatement('UPDATE member SET password = ? WHERE email = ?', [$old, 'karim@example.com']);

        $this->logInByForm('karim@example.com', AppFixtures::PASSWORD);

        $this->assertResponseRedirects('/liens');
        $new = (string) $this->connection()->fetchOne('SELECT password FROM member WHERE email = ?', ['karim@example.com']);
        $this->assertNotSame($old, $new, 'Le hash périmé est remplacé à la connexion.');
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->entityManager->clear();
        $member = $this->member('karim@example.com');
        $this->assertTrue($hasher->isPasswordValid($member, AppFixtures::PASSWORD), 'Le nouveau hash accepte le même mot de passe.');
        $this->assertFalse($hasher->needsRehash($member), 'Le nouveau hash est à jour.');
    }

    public function testTheLoginPageDoesNotLoadAnythingFromAnotherSite(): void
    {
        $crawler = $this->client->request('GET', '/connexion');

        $this->assertResponseIsSuccessful();
        $addresses = [
            ...$crawler->filter('link[href]')->each(static fn ($node): string => (string) $node->attr('href')),
            ...$crawler->filter('script[src], img[src]')->each(static fn ($node): string => (string) $node->attr('src')),
        ];
        $this->assertNotEmpty($addresses, 'La page charge au moins sa feuille de style : le contrôle a eu lieu.');
        foreach ($addresses as $address) {
            $this->assertStringStartsNotWith('http', $address, 'Aucune ressource d\'un autre site dans la page.');
            $this->assertStringStartsNotWith('//', $address);
        }
    }

    private function logInByForm(string $email, string $password): void
    {
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', ['_username' => $email, '_password' => $password]);
    }
}
