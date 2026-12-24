<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Les clics d'un lien pendant un jour (un jour de Paris). La clé est le couple (lien, jour).
 *
 * Aucun code PHP n'écrit cette table par l'entité : ClickCounter y compte par un INSERT ... ON CONFLICT DO UPDATE, seul moyen de ne
 * perdre aucun clic quand plusieurs premiers clics du jour arrivent ensemble. L'entité décrit la table pour le schéma et pour les
 * lectures ; il n'y a donc ni setter ni dépôt.
 */
#[ORM\Entity(readOnly: true)]
class DailyClick
{
    /** Le fuseau des jours de statistiques : l'heure est stockée en UTC partout ailleurs. */
    public const string TIMEZONE = 'Europe/Paris';

    public function __construct(
        #[ORM\Id]
        // Pas de JoinColumn(nullable: false) : une colonne qui fait partie de la clé primaire n'est jamais nulle, et l'ORM le sait.
        #[ORM\ManyToOne]
        private readonly Link $link,
        #[ORM\Id]
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private readonly \DateTimeImmutable $day,
        #[ORM\Column]
        private readonly int $clicks,
    ) {
    }

    public function getLink(): Link
    {
        return $this->link;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getClicks(): int
    {
        return $this->clicks;
    }

    /** Le jour de Paris (Y-m-d) où tombe cet instant. */
    public static function dayOf(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone(self::TIMEZONE))->format('Y-m-d');
    }
}
