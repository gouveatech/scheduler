<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Task;

use Closure;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/**
 * What a task does when it is due. Three kinds, all defined in code by the application:
 * - HANDLER: call a TaskHandlerInterface registered under a name, with a JSON-compatible payload;
 * - CALLBACK: call a closure given when the schedule is defined (never loaded from storage);
 * - QUEUE: dispatch a message to gouveatech/queues instead of running inline.
 * Persisted state and history only ever hold task IDs and results, never code, class names or callables.
 */
final class TaskAction
{
    public const HANDLER = 'handler';
    public const CALLBACK = 'callback';
    public const QUEUE = 'queue';

    /** @param array<array-key, mixed> $payload */
    private function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly array $payload,
        public readonly ?Closure $callback = null,
        public readonly string $queue = 'default',
        public readonly int $priority = 0,
    ) {
    }

    /** @param array<array-key, mixed> $payload */
    public static function handler(string $name, array $payload = []): self
    {
        return new self(self::HANDLER, self::name($name), Payload::validate($payload));
    }

    /** @param Closure(\GouveaTech\Scheduler\Execution\TaskContext): void $callback */
    public static function callback(Closure $callback): self
    {
        return new self(self::CALLBACK, 'callback', [], $callback);
    }

    /** @param array<array-key, mixed> $payload */
    public static function queue(string $handler, array $payload = [], string $queue = 'default', int $priority = 0): self
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/D', $queue) !== 1) {
            throw new InvalidScheduleException('Queue names are 1 to 63 safe ASCII characters.');
        }
        if ($priority < 0 || $priority > 9) {
            throw new InvalidScheduleException('Queue priority is 0 to 9.');
        }

        return new self(self::QUEUE, self::name($handler), Payload::validate($payload), null, $queue, $priority);
    }

    private static function name(string $name): string
    {
        if (preg_match('/\A[a-z][a-z0-9_.:-]{0,127}\z/D', $name) !== 1) {
            throw new InvalidScheduleException('Handler names are lowercase registered identifiers (a-z, 0-9, _ . : -).');
        }

        return $name;
    }

    public function describe(): string
    {
        return match ($this->kind) {
            self::HANDLER => 'handler ' . $this->name,
            self::QUEUE => 'queue ' . $this->queue . ' -> ' . $this->name,
            default => 'callback',
        };
    }
}
