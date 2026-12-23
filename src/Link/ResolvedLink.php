<?php

namespace App\Link;

/**
 * Ce qu'une redirection a besoin de savoir d'un lien : son identifiant (pour compter le clic) et sa destination.
 */
final readonly class ResolvedLink
{
    public function __construct(
        public int $id,
        public string $target,
    ) {
    }
}
