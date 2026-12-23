<?php

namespace App\Validator;

use App\Link\TargetNormalizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class SafeTargetValidator extends ConstraintValidator
{
    public function __construct(
        #[Autowire('%env(DEFAULT_URI)%')]
        private readonly string $siteUri,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof SafeTarget) {
            throw new UnexpectedTypeException($constraint, SafeTarget::class);
        }

        // Le vide est l'affaire de NotBlank.
        if (null === $value || '' === $value) {
            return;
        }

        if (!\is_string($value)) {
            throw new UnexpectedTypeException($value, 'string');
        }

        // Le début est lu tel quel : un espace ou un retour à la ligne devant « https:// » n'est pas un début valide.
        if (!preg_match('#^https?://#i', $value)) {
            $this->context->buildViolation($constraint->schemeMessage)->addViolation();

            return;
        }

        $host = $this->hostOf($value);
        if (null === $host) {
            $this->context->buildViolation($constraint->invalidMessage)->addViolation();

            return;
        }

        // L'adresse enregistrée, et suivie par le navigateur, est la forme normalisée (TargetNormalizer) : les mêmes règles s'appliquent à
        // elle. Une forme non ASCII ne doit contourner aucune règle : « court.test。 » (point idéographique) devient « court.test. »,
        // « ＠ » ou « ： » pleine largeur deviennent « @ » ou « : », etc.
        $normalized = TargetNormalizer::normalize($value);
        $normalizedHost = null === $normalized ? null : $this->hostOf($normalized);
        if (null === $normalizedHost) {
            $this->context->buildViolation($constraint->invalidMessage)->addViolation();

            return;
        }

        $siteHost = $this->hostOf($this->siteUri);
        if ($host === $siteHost || $normalizedHost === $siteHost) {
            $this->context->buildViolation($constraint->selfMessage)->addViolation();
        }
    }

    /**
     * L'hôte en minuscules et en ASCII (un nom accentué devient sa forme « xn-- »), sans point final, ou null si l'adresse n'est pas
     * acceptable. Le même calcul sert aux deux côtés de la comparaison avec le site : « EXAMPLE.fr. » et « exämple.fr » ne l'esquivent pas.
     */
    private function hostOf(string $url): ?string
    {
        if (mb_strlen($url) > SafeTarget::MAX_LENGTH
            // Espaces, caractères de contrôle ou de mise en forme (retour à la ligne, espace insécable, marque de droite à gauche…).
            // « \ » : les navigateurs le lisent comme « / », donc « https://a.example\@b.example » mène ailleurs que ne le lit parse_url.
            || 1 !== preg_match('/^[^\p{C}\p{Z}\\\\]*$/u', $url)) {
            return null;
        }

        // L'autorité (« identifiant:mot de passe@hôte:port ») est lue ici et non par parse_url, qui abîme les octets 0x80 à 0x9F d'un hôte
        // accentué ou en idéogrammes. Un « @ » dans l'autorité, c'est un identifiant, même vide (« https://@hôte ») : il sert à tromper sur
        // l'hôte réel.
        if (1 !== preg_match('#^https?://([^/?\#@]*)(?:[/?\#]|$)#i', $url, $authority)
            || 1 !== preg_match('/^(\[[0-9a-f:.]+\]|[^:\[\]]+)(?::(\d{0,5}))?$/i', $authority[1], $hostAndPort)) {
            return null;
        }

        // Cinq chiffres peuvent dépasser le dernier port possible.
        if ((int) ($hostAndPort[2] ?? 0) > 65535) {
            return null;
        }

        $host = strtolower(rtrim($hostAndPort[1], '.'));
        if ('' === $host) {
            return null;
        }

        if (str_starts_with($host, '[')) {
            return false !== filter_var(trim($host, '[]'), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) ? $host : null;
        }

        $host = idn_to_ascii($host, \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46);

        return false !== $host && false !== filter_var($host, \FILTER_VALIDATE_DOMAIN, \FILTER_FLAG_HOSTNAME) ? $host : null;
    }
}
