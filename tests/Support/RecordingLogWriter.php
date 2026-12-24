<?php

namespace App\Tests\Support;

use OpenTelemetry\API\Behavior\Internal\LogWriter\LogWriterInterface;

/**
 * Garde les messages internes d'OpenTelemetry au lieu de les écrire (Logging::setLogWriter()).
 */
final class RecordingLogWriter implements LogWriterInterface
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    /**
     * @param array<string, mixed> $context
     */
    public function write(mixed $level, string $message, array $context): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => $message, 'context' => $context];
    }
}
