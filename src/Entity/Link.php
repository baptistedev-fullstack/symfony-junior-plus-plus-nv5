<?php

namespace App\Entity;

use App\Repository\LinkRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Attention : LinkRepository::createFor() insère par du SQL écrit à la main (INSERT ... ON CONFLICT), qui répète les noms de colonnes
 * de cette entité. Toute colonne obligatoire ajoutée ici doit l'être aussi dans cet INSERT : rien ne le signale à la compilation,
 * seul LinkRepositoryTest échoue.
 */
#[ORM\Entity(repositoryClass: LinkRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_LINK_CODE', fields: ['code'])]
class Link
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private bool $active = true;

    /**
     * Le code ne change jamais : il n'y a pas de setter.
     */
    public function __construct(
        #[ORM\Column(length: 7)]
        private readonly string $code,
        #[ORM\Column(length: 2048)]
        private readonly string $target,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private readonly Member $owner,
        #[ORM\Column]
        private readonly \DateTimeImmutable $createdAt,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function getOwner(): Member
    {
        return $this->owner;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Un lien désactivé ne se réactive pas : il n'y a pas de méthode inverse.
     */
    public function disable(): void
    {
        $this->active = false;
    }
}
