<?php

namespace App\Link;

/**
 * Met l'adresse d'un lien en ASCII avant son enregistrement : l'en-tête Location d'une redirection ne peut pas porter d'octet non
 * ASCII. L'hôte passe en punycode (intl), chaque octet non ASCII du reste est encodé en %XX ; un « %XX » déjà présent n'est pas
 * encodé une seconde fois, et une adresse déjà en ASCII n'est pas touchée.
 *
 * L'adresse doit déjà avoir passé SafeTarget (schéma http ou https, autorité sans identifiant) : ce n'est pas un validateur.
 */
final class TargetNormalizer
{
    /**
     * @return string|null l'adresse en ASCII, ou null si l'intl refuse l'hôte
     */
    public static function normalize(string $target): ?string
    {
        // Un octet non ASCII, sans le drapeau « u » : un octet à la fois, quelle que soit la lecture UTF-8.
        if (!preg_match('/[\x80-\xFF]/', $target)) {
            return $target;
        }

        if (1 !== preg_match('#^(https?://)([^/?\\#]*)(.*)$#is', $target, $parts)) {
            return null;
        }
        [, $scheme, $authority, $rest] = $parts;

        // L'hôte (ou une adresse IPv6 entre crochets), puis un port facultatif.
        if (1 !== preg_match('/^(\[[^\]]*\]|[^:]*)(:\d*)?$/s', $authority, $hostAndPort)) {
            return null;
        }
        $host = str_starts_with($hostAndPort[1], '[') ? $hostAndPort[1] : idn_to_ascii(strtolower($hostAndPort[1]), \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46);
        if (false === $host) {
            return null;
        }
        $port = $hostAndPort[2] ?? '';

        $rest = preg_replace_callback('/[\x80-\xFF]/', static fn (array $byte): string => \sprintf('%%%02X', \ord($byte[0])), $rest);

        return $scheme.$host.$port.$rest;
    }
}
