<?php

namespace App\Link;

use App\Entity\Link;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * L'adresse courte d'un lien, construite à partir de DEFAULT_URI. Jamais de l'en-tête Host : il vient du client,
 * et une adresse affichée à partir de lui pourrait mener ailleurs.
 */
final readonly class ShortUrl
{
    public function __construct(
        #[Autowire('%env(DEFAULT_URI)%')]
        private string $baseUri,
    ) {
    }

    public function for(Link $link): string
    {
        return rtrim($this->baseUri, '/').'/'.$link->getCode();
    }
}
