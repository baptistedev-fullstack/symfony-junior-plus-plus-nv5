<?php

namespace App\Link;

use Random\Engine\Secure;
use Random\Randomizer;

/**
 * Le code court d'un lien : 7 caractères tirés au hasard, sans ceux qui se confondent (0 et O, 1 I et l).
 */
class CodeGenerator
{
    public const string ALPHABET = '23456789abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
    public const int LENGTH = 7;

    /**
     * Le motif d'un code, sans délimiteurs ni ancres : la seule définition, partagée avec la route « /{code} ».
     * CodeGeneratorTest vérifie qu'il décrit exactement ALPHABET et LENGTH.
     */
    public const string PATTERN = '[2-9a-hjkmnp-zA-HJ-NP-Z]{7}';

    public function __construct(
        // Le moteur sûr de PHP (CSPRNG du système) : un code ne doit pas se deviner. Les tests donnent un moteur à graine.
        private readonly Randomizer $randomizer = new Randomizer(new Secure()),
    ) {
    }

    public function generate(): string
    {
        return $this->randomizer->getBytesFromString(self::ALPHABET, self::LENGTH);
    }
}
