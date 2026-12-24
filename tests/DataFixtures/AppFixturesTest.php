<?php

namespace App\Tests\DataFixtures;

use App\DataFixtures\AppFixtures;
use App\Entity\Link;
use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class AppFixturesTest extends KernelTestCase
{
    public function testTwoMembersWithThreeLinksEachOneOfThemDisabled(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(AppFixtures::class)->load($entityManager);
        $entityManager->clear();

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        foreach (['lea@example.com', 'karim@example.com'] as $email) {
            $member = $entityManager->getRepository(Member::class)->findOneBy(['email' => $email]);
            $this->assertInstanceOf(Member::class, $member);
            $this->assertTrue($hasher->isPasswordValid($member, 'motdepasse'));

            $links = $entityManager->getRepository(Link::class)->findBy(['owner' => $member]);
            $this->assertCount(3, $links);
            $this->assertCount(1, array_filter($links, static fn (Link $link): bool => !$link->isActive()));
        }
        $this->assertCount(2, $entityManager->getRepository(Member::class)->findAll());
    }
}
