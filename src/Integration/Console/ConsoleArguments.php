<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Console;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Console\InputInterface;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Task\TaskId;
use GouveaTech\Scheduler\Task\TaskTenant;

/** @internal Strict validation of command options. Nothing given on the command line reaches a shell. */
final class ConsoleArguments
{
    private function __construct()
    {
    }

    public static function taskId(InputInterface $input, bool $required = false): ?string
    {
        $value = $input->option('task');
        if ($value === null) {
            if ($required) {
                throw new InvalidScheduleException('--task is required.');
            }

            return null;
        }
        if (!is_string($value)) {
            throw new InvalidScheduleException('--task must be a task ID.');
        }
        TaskId::assertValid($value);

        return $value;
    }

    /** "i:42" for an integer tenant, "t:acme" for a text tenant. */
    public static function tenant(InputInterface $input): ?TaskTenant
    {
        $value = $input->option('tenant');
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || strlen($value) < 3 || ($value[0] !== 'i' && $value[0] !== 't') || $value[1] !== ':') {
            throw new InvalidScheduleException('--tenant is i:<integer> or t:<text>.');
        }
        $id = substr($value, 2);

        return $value[0] === 'i' ? TaskTenant::integer($id) : TaskTenant::text($id);
    }

    public static function integer(InputInterface $input, string $name, int $default, int $min, int $max): int
    {
        $value = $input->option($name);
        if ($value === null) {
            return $default;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidScheduleException('--' . $name . ' must be an integer between ' . $min . ' and ' . $max . '.');
        }

        return $value;
    }

    public static function instant(InputInterface $input, string $name): ?DateTimeImmutable
    {
        $value = $input->option($name);
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})\z/D', $value) !== 1) {
            throw new InvalidScheduleException('--' . $name . ' must be an ISO 8601 instant with an offset, such as 2026-03-08T06:00:00Z.');
        }
        $date = DateTimeImmutable::createFromFormat(strlen($value) > 17 && $value[16] === ':' ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:iP', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidScheduleException('--' . $name . ' is not a valid date.');
        }

        return $date->setTimezone(new DateTimeZone('UTC'));
    }

    public static function path(InputInterface $input, string $name): ?string
    {
        $value = $input->option($name);
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '' || strlen($value) > 4_096 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidScheduleException('--' . $name . ' must be a file path without control characters.');
        }

        return $value;
    }
}
