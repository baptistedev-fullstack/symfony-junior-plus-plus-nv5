<?php

namespace App\Repository;

use App\Entity\Link;
use App\Entity\Member;
use App\Link\CodeGenerator;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Link>
 */
class LinkRepository extends ServiceEntityRepository
{
    public const int PER_PAGE = 20;

    /** Nombre d'essais d'un code libre : avec 55^7 codes possibles, une collision est déjà un événement. */
    public const int MAX_ATTEMPTS = 5;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Link::class);
    }

    /**
     * Crée le lien avec un code libre. Si le code existe déjà (la base le dit, par la contrainte d'unicité), un autre code est tiré,
     * cinq fois au plus. L'INSERT ... ON CONFLICT DO NOTHING évite de laisser un EntityManager fermé par l'erreur d'un doublon,
     * et reste juste si deux requêtes tirent le même code au même instant.
     */
    public function createFor(Member $owner, string $target, CodeGenerator $codes, \DateTimeImmutable $now): Link
    {
        $connection = $this->getEntityManager()->getConnection();
        $createdAt = $now->setTimezone(new \DateTimeZone('UTC'));

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; ++$attempt) {
            $code = $codes->generate();
            $inserted = $connection->executeStatement(
                'INSERT INTO link (code, target, owner_id, created_at, active) VALUES (?, ?, ?, ?, TRUE) ON CONFLICT (code) DO NOTHING',
                [$code, $target, $owner->getId(), $createdAt],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, Types::DATETIME_IMMUTABLE],
            );

            if (1 === $inserted) {
                return $this->findOneBy(['code' => $code]) ?? throw new \LogicException('Le lien qui vient d\'être inséré est introuvable.');
            }
        }

        throw new \RuntimeException(\sprintf('Aucun code libre après %d essais.', self::MAX_ATTEMPTS));
    }

    /**
     * Les liens du membre, les plus récents d'abord ; la page commence à 1.
     *
     * @return list<Link>
     */
    public function findPageOf(Member $owner, int $page): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('l.createdAt', \SortDirection::Descending)
            ->addOrderBy('l.id', \SortDirection::Descending)
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->getQuery()
            ->getResult();
    }

    public function countOf(Member $owner): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->andWhere('l.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Le lien d'un membre, ou null : celui d'un autre membre n'existe pas pour lui.
     */
    public function findOneOf(Member $owner, string $code): ?Link
    {
        return $this->findOneBy(['code' => $code, 'owner' => $owner]);
    }
}
