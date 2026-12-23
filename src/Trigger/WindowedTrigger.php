<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Trigger;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Contract\TriggerInterface;

/**
 * Keeps only the occurrences of another trigger that fall inside a daily local window. Outside occurrences are
 * jumped over window by window, so even an every-second trigger needs at most a few calls per day; the search
 * stops after MAX_STEPS and returns null rather than loop.
 */
final class WindowedTrigger implements TriggerInterface
{
    public const MAX_STEPS = 2_000;

    public function __construct(private readonly TriggerInterface $inner, public readonly TimeWindow $window)
    {
    }

    public function nextAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        $cursor = $after;
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $candidate = $this->inner->nextAfter($cursor);
            if ($candidate === null || $this->window->contains($candidate)) {
                return $candidate;
            }
            $cursor = $this->window->nextOpening($candidate)->modify('-1 second');
            if ($cursor < $candidate) {
                $cursor = $candidate;
            }
        }

        return null;
    }

    public function previousAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        $cursor = $at;
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $candidate = $this->inner->previousAtOrBefore($cursor);
            if ($candidate === null || $this->window->contains($candidate)) {
                return $candidate;
            }
            $closing = $this->window->previousClosing($candidate)->modify('-1 second');
            $cursor = $closing < $candidate ? $closing : $candidate->modify('-1 second');
        }

        return null;
    }

    public function timezone(): DateTimeZone
    {
        return $this->inner->timezone();
    }

    public function describe(): string
    {
        return $this->inner->describe() . ' within ' . $this->window->describe();
    }
}
