<?php

namespace App\Http;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * Tire d'une adresse le motif qui n'accepte que son hôte, pour « trusted_hosts » : %env(host_pattern:DEFAULT_URI)%.
 */
final class HostPattern implements EnvVarProcessorInterface
{
    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        $host = parse_url((string) $getEnv($name), \PHP_URL_HOST);
        if (!\is_string($host) || '' === $host) {
            // Un motif vide accepterait tous les hôtes.
            throw new RuntimeException(\sprintf('« %s » doit être une adresse avec un nom d\'hôte.', $name));
        }

        return '^'.preg_quote(strtolower($host)).'$';
    }

    public static function getProvidedTypes(): array
    {
        return ['host_pattern' => 'string'];
    }
}
