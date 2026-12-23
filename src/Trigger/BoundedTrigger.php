<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Trigger;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Contract\TriggerInterface;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/** Limits another trigger to [startsAt, endsAt]; either bound may be open. */
final class BoundedTrigger implements TriggerInterface
{
    public function __construct(
        private readonly TriggerInterface $inner,
        public readonly ?DateTimeImmutable $startsAt,
        public readonly ?DateTimeImmutable $endsAt,
    ) {
        if ($startsAt !== null && $endsAt !== null && $endsAt < $startsAt) {
            throw new InvalidScheduleException('A task cannot end before it starts.');
        }
    }

    public function nextAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        if ($this->startsAt !== null && $after < $this->startsAt) {
            $after = $this->startsAt->modify('-1 second');
        }
        $next = $this->inner->nextAfter($after);

        return $next === null || ($this->endsAt !== null && $next > $this->endsAt) ? null : $next;
    }

    public function previousAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        if ($this->endsAt !== null && $at > $this->endsAt) {
            $at = $this->endsAt;
        }
        $previous = $this->inner->previousAtOrBefore($at);

        return $previous === null || ($this->startsAt !== null && $previous < $this->startsAt) ? null : $previous;
    }

    public function timezone(): DateTimeZone
    {
        return $this->inner->timezone();
    }

    public function describe(): string
    {
        return $this->inner->describe()
            . ($this->startsAt !== null ? ', from ' . $this->startsAt->format(DATE_ATOM) : '')
            . ($this->endsAt !== null ? ', until ' . $this->endsAt->format(DATE_ATOM) : '');
    }
}
