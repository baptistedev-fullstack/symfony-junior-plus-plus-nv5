<?php

namespace App\Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * Compte les requêtes SQL envoyées à la base : branché sur le journal de DBAL (config/services.yaml, section test).
 */
final class QueryLogger extends AbstractLogger
{
    private int $queries = 0;

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        if (str_starts_with((string) $message, 'Executing statement') || str_starts_with((string) $message, 'Executing query')) {
            ++$this->queries;
        }
    }

    public function count(): int
    {
        return $this->queries;
    }

    public function reset(): void
    {
        $this->queries = 0;
    }
}
