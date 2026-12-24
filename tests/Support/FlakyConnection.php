<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * Une vraie connexion PostgreSQL qui compte ses tentatives de lecture et, tant que « kills » n'est pas à zéro, se fait tuer par
 * pg_terminate_backend (depuis une autre connexion) juste avant de lire : l'erreur « connexion perdue » est celle de la base.
 */
class FlakyConnection extends Connection
{
    public int $attempts = 0;
    public int $kills = 0;
    public ?Connection $killer = null;
    /** Si elle est donnée, la lecture envoie ce SQL à la place du sien. */
    public ?string $sql = null;

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        ++$this->attempts;
        if ($this->kills > 0) {
            --$this->kills;
            $this->kill();
        }

        return parent::fetchAssociative($this->sql ?? $query, $params, $types);
    }

    public function backendPid(): int
    {
        return (int) $this->fetchOne('SELECT pg_backend_pid()');
    }

    private function kill(): void
    {
        $killer = $this->killer ?? throw new \LogicException('Sans autre connexion, personne ne peut tuer celle-ci.');
        $pid = $this->backendPid();
        $this->terminate($killer, $pid);
    }

    private function terminate(Connection $killer, int $pid): void
    {
        if (true !== $killer->fetchOne('SELECT pg_terminate_backend(?)', [$pid])) {
            throw new \LogicException('pg_terminate_backend n\'a rien terminé.');
        }
        // Le signal est asynchrone : on attend que le processus ait vraiment disparu avant de lire.
        for ($i = 0; $i < 200 && 0 !== (int) $killer->fetchOne('SELECT count(*) FROM pg_stat_activity WHERE pid = ?', [$pid]); ++$i) {
            usleep(10000);
        }
        if (0 !== (int) $killer->fetchOne('SELECT count(*) FROM pg_stat_activity WHERE pid = ?', [$pid])) {
            throw new \LogicException('Le processus de la base n\'a pas disparu.');
        }
    }
}
