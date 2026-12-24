<?php

namespace App\Link;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;

/**
 * Le lien d'un code, lu par DBAL (pas d'EntityManager : aucun objet gardé d'une requête à l'autre en mode worker).
 *
 * C'est la première requête SQL d'une redirection : elle absorbe donc une connexion morte (base redémarrée entre deux requêtes). Une
 * connexion perdue est fermée, puis la lecture est refaite une seule fois, sur une connexion neuve ; une autre erreur SQL, ou une
 * seconde connexion perdue, remonte sans nouvel essai.
 */
class LinkResolver
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return ResolvedLink|null null si le code est inconnu ou le lien désactivé
     */
    public function resolve(string $code): ?ResolvedLink
    {
        try {
            return $this->read($code);
        } catch (ConnectionLost) {
            $this->connection->close();

            return $this->read($code);
        }
    }

    private function read(string $code): ?ResolvedLink
    {
        $row = $this->connection->fetchAssociative('SELECT id, target FROM link WHERE code = ? AND active', [$code]);

        return false === $row ? null : new ResolvedLink((int) $row['id'], (string) $row['target']);
    }
}
