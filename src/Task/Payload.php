<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Task;

use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/**
 * Validates task payloads: JSON-compatible values only (null, bool, int, finite float, string, arrays of those),
 * at most 16 levels deep and 64 KiB encoded. No object is accepted, so nothing is ever unserialized.
 *
 * @internal
 */
final class Payload
{
    public const MAX_DEPTH = 16;
    public const MAX_BYTES = 65_536;

    /**
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    public static function validate(array $payload): array
    {
        self::walk($payload, 1);
        $encoded = json_encode($payload, JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_BYTES) {
            throw new InvalidScheduleException('A task payload must be valid UTF-8 JSON of at most 64 KiB.');
        }

        return $payload;
    }

    /** @param array<array-key, mixed> $value */
    private static function walk(array $value, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidScheduleException('A task payload is at most 16 levels deep.');
        }
        foreach ($value as $item) {
            if (is_array($item)) {
                self::walk($item, $depth + 1);
            } elseif (is_float($item) && !is_finite($item)) {
                throw new InvalidScheduleException('A task payload cannot contain NAN or INF.');
            } elseif (!is_null($item) && !is_scalar($item)) {
                throw new InvalidScheduleException('A task payload contains only null, booleans, numbers, strings and arrays.');
            }
        }
    }
}
