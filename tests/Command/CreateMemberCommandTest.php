<?php

namespace App\Tests\Command;

use App\Entity\Member;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class CreateMemberCommandTest extends KernelTestCase
{
    private const string VARIABLE = 'MEMBER_PASSWORD';

    private KernelInterface $bootedKernel;

    protected function setUp(): void
    {
        $this->bootedKernel = self::bootKernel();
        $this->forgetPassword();
    }

    protected function tearDown(): void
    {
        $this->forgetPassword();
        parent::tearDown();
    }

    public function testCreateMemberRefusesAShortPasswordAndADuplicateEmail(): void
    {
        // Onze caractères : un de moins que le minimum.
        $short = $this->createMember(['email' => 'nina@example.com', 'name' => 'Nina Roux'], password: 'onzecarac11');
        $this->assertSame(Command::FAILURE, $short->getStatusCode());
        $this->assertStringContainsString('12 caractères au moins', $short->getDisplay());
        $this->assertSame(0, $this->membersWith('nina@example.com'), 'Un mot de passe trop court ne crée rien.');

        // Douze caractères : le minimum.
        $created = $this->createMember(['email' => 'nina@example.com', 'name' => 'Nina Roux'], password: 'douzecarac12');
        $this->assertSame(Command::SUCCESS, $created->getStatusCode(), $created->getDisplay());
        $this->assertSame(1, $this->membersWith('nina@example.com'));

        $duplicate = $this->createMember(['email' => 'Nina@Example.com', 'name' => 'Autre Nina'], password: 'unautremotdepasse');
        $this->assertSame(Command::FAILURE, $duplicate->getStatusCode());
        $this->assertStringContainsString('déjà cette adresse', $duplicate->getDisplay());
        $this->assertSame(1, $this->membersWith('nina@example.com'), 'L\'adresse est comparée sans tenir compte des majuscules.');
    }

    public function testThePasswordIsHashedAndTheMemberKeepsTheirName(): void
    {
        $this->createMember(['email' => 'Hugo@Example.com', 'name' => '  Hugo Petit '], password: 'motdepasse-solide');

        $member = self::getContainer()->get('doctrine')->getManager()->getRepository(Member::class)->findOneBy(['email' => 'hugo@example.com']);
        $this->assertInstanceOf(Member::class, $member);
        $this->assertSame('Hugo Petit', $member->getDisplayName());
        $this->assertNotSame('motdepasse-solide', $member->getPassword());
        $this->assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($member, 'motdepasse-solide'));
    }

    public function testWithoutInteractionTheVariableIsRequired(): void
    {
        $tester = new CommandTester($this->command());
        $status = $tester->execute(['email' => 'lina@example.com', 'name' => 'Lina'], ['interactive' => false]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString(self::VARIABLE, $tester->getDisplay());
        $this->assertSame(0, $this->membersWith('lina@example.com'));
    }

    public function testThePasswordIsNeverAnArgument(): void
    {
        $tester = new CommandTester($this->command());

        $this->expectException(\Symfony\Component\Console\Exception\InvalidArgumentException::class);
        $tester->execute(['email' => 'lina@example.com', 'name' => 'Lina', 'password' => 'motdepasse-solide']);
    }

    public function testTwoDifferentPasswordsCreateNothing(): void
    {
        QuestionHelper::disableStty();
        $tester = new CommandTester($this->command());
        $tester->setInputs(['motdepasse-solide', 'une-autre-saisie']);
        $status = $tester->execute(['email' => 'lina@example.com', 'name' => 'Lina']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('pas identiques', $tester->getDisplay());
        $this->assertSame(0, $this->membersWith('lina@example.com'));
    }

    public function testThePasswordCanBeAskedWithoutBeingShown(): void
    {
        QuestionHelper::disableStty();
        $tester = new CommandTester($this->command());
        $tester->setInputs(['motdepasse-solide', 'motdepasse-solide']);
        $status = $tester->execute(['email' => 'lina@example.com', 'name' => 'Lina']);

        $this->assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        $this->assertStringNotContainsString('motdepasse-solide', $tester->getDisplay(), 'Le mot de passe ne s\'affiche jamais.');
        $this->assertSame(1, $this->membersWith('lina@example.com'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidIdentities')]
    public function testAnInvalidEmailOrNameCreatesNothing(string $email, string $name): void
    {
        $result = $this->createMember(['email' => $email, 'name' => $name], password: 'motdepasse-solide');

        $this->assertSame(Command::FAILURE, $result->getStatusCode());
        $this->assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM member'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidIdentities(): iterable
    {
        yield 'pas une adresse' => ['pas-une-adresse', 'Nina'];
        yield 'nom vide' => ['nina@example.com', '   '];
        yield 'nom trop long' => ['nina@example.com', str_repeat('n', 81)];
        yield 'adresse trop longue' => [str_repeat('a', 175).'@example.com', 'Nina'];
    }

    /**
     * @param array<string, string> $arguments
     */
    private function createMember(array $arguments, string $password): CommandTester
    {
        putenv(self::VARIABLE.'='.$password);
        $tester = new CommandTester($this->command());
        $tester->execute($arguments, ['interactive' => false]);

        return $tester;
    }

    private function command(): Command
    {
        return new Application($this->bootedKernel)->find('app:member:create');
    }

    private function membersWith(string $email): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM member WHERE email = ?', [mb_strtolower($email)]);
    }

    private function forgetPassword(): void
    {
        putenv(self::VARIABLE);
        unset($_SERVER[self::VARIABLE], $_ENV[self::VARIABLE]);
    }
}
