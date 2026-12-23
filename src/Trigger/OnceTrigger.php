<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Trigger;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Contract\TriggerInterface;

/** A single occurrence at a given instant (whole seconds). */
final class OnceTrigger implements TriggerInterface
{
    private readonly DateTimeImmutable $at;

    public function __construct(DateTimeImmutable $at, ?DateTimeZone $zone = null)
    {
        if ($at->getTimestamp() < 0 || $at->getTimestamp() > self::MAX_TIMESTAMP) {
            throw new InvalidScheduleException('A one-time task runs between 1970 and 9999.');
        }
        $this->at = (new DateTimeImmutable('@' . $at->getTimestamp()))->setTimezone($zone ?? $at->getTimezone());
    }

    public function nextAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        return $this->at > $after ? $this->at : null;
    }

    public function previousAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        return $this->at <= $at ? $this->at : null;
    }

    public function timezone(): DateTimeZone
    {
        return $this->at->getTimezone();
    }

    public function describe(): string
    {
        return 'once at ' . $this->at->format(DATE_ATOM);
    }
}
