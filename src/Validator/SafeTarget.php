<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * L'adresse vers laquelle un lien court redirige : http ou https, un hôte, ni identifiant ni mot de passe, ni espace ni caractère
 * de contrôle, et pas le site lui-même (la redirection tournerait en boucle).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::TARGET_PARAMETER | \Attribute::IS_REPEATABLE)]
final class SafeTarget extends Constraint
{
    public const int MAX_LENGTH = 2048;

    public string $schemeMessage = 'L\'adresse doit commencer par http:// ou https://.';
    public string $invalidMessage = 'Cette adresse n\'est pas valide.';
    public string $selfMessage = 'Un lien court ne peut pas mener à un autre lien de ce site.';
}
