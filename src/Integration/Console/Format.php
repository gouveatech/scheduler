<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Console;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Execution\ExecutionRecord;

/** @internal */
final class Format
{
    private function __construct()
    {
    }

    public static function date(?DateTimeImmutable $date, ?DateTimeZone $zone = null): string
    {
        return $date === null ? '-' : ($zone === null ? $date : $date->setTimezone($zone))->format('Y-m-d H:i:s P');
    }

    public static function record(ExecutionRecord $record, ?DateTimeZone $zone = null): string
    {
        $line = $record->status->value . ' ' . $record->unitKey . ' @ ' . self::date($record->occurrence, $zone);
        if ($record->skippedCount > 0) {
            $line .= ' (' . $record->skippedCount . ($record->skippedCountCapped ? '+' : '') . ' skipped since ' . self::date($record->skippedFrom, $zone) . ')';
        }
        if ($record->errorClass !== null) {
            $line .= ' [' . $record->errorClass . ']';
        }
        if ($record->messageId !== null) {
            $line .= ' message ' . $record->messageId;
        }
        if ($record->lockLost) {
            $line .= ' (lock lost)';
        }
        if ($record->recovered) {
            $line .= ' (recovered)';
        }

        return $line . ' ' . $record->durationMilliseconds() . ' ms';
    }
}
