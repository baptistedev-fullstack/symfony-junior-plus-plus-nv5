<?php

namespace App\Tests\Repository;

use App\Entity\Link;
use App\Entity\Member;
use App\Link\CodeGenerator;
use App\Repository\LinkRepository;
use Doctrine\ORM\EntityManagerInterface;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class LinkRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private LinkRepository $links;
    private Member $member;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->links = self::getContainer()->get(LinkRepository::class);
        $this->member = new Member('nina@example.com', 'Nina');
        $this->member->setPassword('x');
        $this->entityManager->persist($this->member);
        $this->entityManager->flush();
    }

    public function testACodeAlreadyTakenIsReplacedByAnotherOne(): void
    {
        $seed = hash('sha256', 'collision', true);
        $taken = new CodeGenerator(new Randomizer(new Xoshiro256StarStar($seed)))->generate();
        $this->entityManager->persist(new Link($taken, 'https://example.org/premier', $this->member, new \DateTimeImmutable()));
        $this->entityManager->flush();

        // Le même tirage : le premier code est celui qui existe déjà, le second est libre.
        $codes = new CodeGenerator(new Randomizer(new Xoshiro256StarStar($seed)));
        $link = $this->links->createFor($this->member, 'https://example.org/second', $codes, new \DateTimeImmutable('2027-01-09 12:00:00 UTC'));

        $this->assertNotSame($taken, $link->getCode());
        $this->assertSame('https://example.org/second', $link->getTarget());
        $this->assertSame($this->member->getId(), $link->getOwner()->getId());
        $this->assertTrue($link->isActive());
        $this->assertSame(2, $this->links->countOf($this->member));
        $this->assertSame('https://example.org/premier', $this->links->findOneBy(['code' => $taken])?->getTarget(), 'Le lien existant n\'a pas bougé.');
    }

    public function testItGivesUpAfterFiveTries(): void
    {
        $generator = new class extends CodeGenerator {
            public int $calls = 0;

            public function generate(): string
            {
                ++$this->calls;

                return 'aaaaaaa';
            }
        };

        $first = $this->links->createFor($this->member, 'https://example.org/un', $generator, new \DateTimeImmutable());
        $this->assertSame('aaaaaaa', $first->getCode());
        $this->assertSame(1, $generator->calls);

        try {
            $this->links->createFor($this->member, 'https://example.org/deux', $generator, new \DateTimeImmutable());
            $this->fail('Le code est toujours pris : une erreur est attendue.');
        } catch (\RuntimeException) {
            $this->assertSame(6, $generator->calls, 'Un premier lien, puis cinq essais au plus, pas un de plus.');
        }

        $this->assertSame(1, $this->links->countOf($this->member), 'Le second lien n\'existe pas, et le premier est intact.');
        $this->assertTrue($this->entityManager->isOpen(), 'Le gestionnaire reste utilisable après un doublon.');
    }

    public function testTheCodeIsUniqueInTheDatabaseItself(): void
    {
        $this->entityManager->persist(new Link('abc2345', 'https://example.org/a', $this->member, new \DateTimeImmutable()));
        $this->entityManager->flush();

        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO link (code, target, owner_id, created_at, active) VALUES (?, ?, ?, NOW(), TRUE)',
            ['abc2345', 'https://example.org/b', $this->member->getId()],
        );
    }
}
