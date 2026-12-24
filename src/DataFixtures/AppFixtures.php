<?php

namespace App\DataFixtures;

use App\Entity\Link;
use App\Entity\Member;
use App\Link\CodeGenerator;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Deux membres de démonstration, trois liens chacun dont un désactivé. Réservé au développement et aux tests : l'image de
 * production n'a pas les fixtures, et un compte s'y crée par `app:member:create`.
 */
final class AppFixtures extends Fixture
{
    public const string PASSWORD = 'motdepasse';

    public function __construct(
        private readonly UserPasswordHasherInterface $hasher,
        private readonly CodeGenerator $codes,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $now = new \DateTimeImmutable('2026-12-01 09:00:00', new \DateTimeZone('UTC'));

        foreach ([
            ['lea@example.com', 'Léa Martin', ['https://symfony.com/doc', 'https://www.postgresql.org/docs/', 'https://example.org/ancien-article']],
            ['karim@example.com', 'Karim Benali', ['https://github.com/symfony/symfony', 'https://grafana.com/docs/', 'https://example.org/ancienne-page']],
        ] as [$email, $name, $targets]) {
            $member = new Member($email, $name);
            $member->setPassword($this->hasher->hashPassword($member, self::PASSWORD));
            $manager->persist($member);

            foreach ($targets as $position => $target) {
                $link = new Link($this->codes->generate(), $target, $member, $now->modify(\sprintf('+%d hours', $position)));
                // Le troisième lien de chacun est désactivé.
                if (2 === $position) {
                    $link->disable();
                }
                $manager->persist($link);
            }
        }

        $manager->flush();
    }
}
