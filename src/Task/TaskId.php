<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Task;

use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/** Task identifiers: 1 to 100 lowercase letters, digits, dots, underscores, colons or hyphens. */
final class TaskId
{
    public const PATTERN = '/\A[a-z0-9][a-z0-9._:-]{0,99}\z/D';

    public static function assertValid(string $id): string
    {
        if (preg_match(self::PATTERN, $id) !== 1) {
            throw new InvalidScheduleException('Task IDs are 1 to 100 characters: a-z, 0-9, dot, underscore, colon, hyphen.');
        }

        return $id;
    }
}
