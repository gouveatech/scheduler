<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Task;

use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/**
 * A tenant a task runs for: an integer or text identifier with the same rules as gouveatech/multitenant and
 * gouveatech/queues. The format is checked here; whether the tenant exists and is active is checked against the
 * application's registry when the task runs (Multitenant integration).
 */
final class TaskTenant
{
    public const INTEGER = 'integer';
    public const TEXT = 'text';

    private function __construct(public readonly string $type, public readonly string $value)
    {
    }

    public static function integer(int|string $value): self
    {
        $text = (string) $value;
        if (preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/D', $text) !== 1) {
            throw new InvalidScheduleException('An integer tenant identifier is a non-negative integer without leading zeros.');
        }

        return new self(self::INTEGER, $text);
    }

    public static function text(string $value): self
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $value) !== 1) {
            throw new InvalidScheduleException('A text tenant identifier is 1 to 128 letters, digits, dots, underscores or hyphens.');
        }

        return new self(self::TEXT, $value);
    }

    /** Stable key used in state, history and lock names: "i:42" or "t:acme". */
    public function key(): string
    {
        return ($this->type === self::INTEGER ? 'i:' : 't:') . $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->value === $other->value;
    }
}
