<?php

namespace App\Command;

use App\Entity\Member;
use App\Repository\MemberRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(name: 'app:member:create', description: 'Crée un membre : il n\'y a pas d\'inscription, c\'est le seul moyen d\'avoir un compte.')]
final class CreateMemberCommand
{
    public const int MIN_PASSWORD_LENGTH = 12;

    /** La variable qui donne le mot de passe quand la commande ne peut rien demander (--no-interaction). */
    public const string PASSWORD_VARIABLE = 'MEMBER_PASSWORD';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MemberRepository $members,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly ValidatorInterface $validator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Argument('L\'adresse email, qui sert d\'identifiant de connexion')] string $email,
        #[Argument('Le nom affiché')] string $name,
    ): int {
        $email = mb_strtolower(trim($email));
        $name = trim($name);

        $violations = $this->validator->validate($email, [new Assert\NotBlank(), new Assert\Email(), new Assert\Length(max: 180)]);
        $violations->addAll($this->validator->validate($name, [new Assert\NotBlank(), new Assert\Length(max: 80)]));
        if (\count($violations) > 0) {
            $io->error('L\'adresse email ou le nom n\'est pas valide : '.$violations->get(0)->getMessage());

            return Command::FAILURE;
        }

        if (null !== $this->members->findOneBy(['email' => $email])) {
            $io->error('Un membre a déjà cette adresse email.');

            return Command::FAILURE;
        }

        try {
            $password = $this->readPassword($io, $input);
        } catch (RuntimeException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $io->error(\sprintf('Le mot de passe doit avoir %d caractères au moins.', self::MIN_PASSWORD_LENGTH));

            return Command::FAILURE;
        }

        $member = new Member($email, $name);
        $member->setPassword($this->hasher->hashPassword($member, $password));

        try {
            $this->entityManager->persist($member);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Deux commandes en même temps avec la même adresse : la base départage.
            $io->error('Un membre a déjà cette adresse email.');

            return Command::FAILURE;
        }

        $io->success(\sprintf('Le membre %s est créé.', $email));

        return Command::SUCCESS;
    }

    /**
     * Le mot de passe n'est jamais un argument de la commande : il resterait dans l'historique du shell et dans la liste des
     * processus. Demandé sans affichage, ou lu dans MEMBER_PASSWORD quand la commande ne peut rien demander.
     */
    private function readPassword(SymfonyStyle $io, InputInterface $input): string
    {
        if (!$input->isInteractive()) {
            $password = $_SERVER[self::PASSWORD_VARIABLE] ?? getenv(self::PASSWORD_VARIABLE);
            if (!\is_string($password) || '' === $password) {
                throw new RuntimeException(\sprintf('Sans interaction, le mot de passe est lu dans la variable d\'environnement %s, qui est absente ou vide.', self::PASSWORD_VARIABLE));
            }

            return $password;
        }

        $password = $io->askHidden('Mot de passe (non affiché)');
        if (null === $password || $password !== $io->askHidden('Mot de passe, une seconde fois')) {
            throw new RuntimeException('Les deux mots de passe ne sont pas identiques.');
        }

        return $password;
    }
}
