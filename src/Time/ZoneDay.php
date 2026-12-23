<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Time;

use DateTimeZone;

/**
 * The UTC offsets in force around one local day of a zone, read once from the zone's transitions, so that every
 * local time of the day maps to its instants with arithmetic only.
 *
 * Offsets range from -12 h to +14 h, so the instants of a local day starting at wall time D lie in [D - 14 h,
 * D + 38 h); the window read here covers that with a margin.
 *
 * @internal
 */
final class ZoneDay
{
    /** @param non-empty-list<array{int, int}> $changes [instant from which the offset applies, offset], ascending */
    private function __construct(
        private readonly array $changes,
        public readonly ?int $fixedOffset,
        public readonly int $minOffset,
        public readonly int $maxOffset,
    ) {
    }

    public static function of(int $dayWall, DateTimeZone $zone): self
    {
        $begin = $dayWall - 86_400;
        $transitions = $zone->getTransitions($begin, $dayWall + 2 * 86_400);
        // DateTimeZone::getTransitions() returns false for a fixed-offset zone (for
        // example, one constructed directly with "+02:00"), not an empty array.
        if (self::hasNoTransitions($transitions)) {
            $offset = LocalTime::offsetAt($dayWall, $zone);

            return new self([[$begin, $offset]], $offset, $offset, $offset);
        }
        $changes = [];
        foreach ($transitions as $index => $transition) {
            $changes[] = [$index === 0 ? $begin : $transition['ts'], $transition['offset']];
        }
        if ($changes === []) {
            $offset = LocalTime::offsetAt($dayWall, $zone);

            return new self([[$begin, $offset]], $offset, $offset, $offset);
        }
        $offsets = array_column($changes, 1);

        return new self($changes, count($changes) === 1 ? $changes[0][1] : null, min($offsets), max($offsets));
    }

    private static function hasNoTransitions(mixed $transitions): bool
    {
        // PHP returns false for fixed-offset DateTimeZone instances, although PHPStan's stub types this as an array.
        return $transitions === false || $transitions === [];
    }

    public function offsetAt(int $instant): int
    {
        $offset = $this->changes[0][1];
        foreach ($this->changes as [$from, $value]) {
            if ($instant < $from) {
                break;
            }
            $offset = $value;
        }

        return $offset;
    }

    /** @return list<int> instants whose local time is $wall, ascending (0, 1 or 2) */
    public function candidates(int $wall): array
    {
        if ($this->fixedOffset !== null) {
            return [$wall - $this->fixedOffset];
        }
        $instants = [];
        foreach ($this->changes as [, $offset]) {
            $instant = $wall - $offset;
            if ($this->offsetAt($instant) === $offset) {
                $instants[$instant] = $instant;
            }
        }
        sort($instants);

        return $instants;
    }

    /** @return list<int> the instants a schedule runs at for local time $wall */
    public function resolve(int $wall, AmbiguousTimePolicy $ambiguous, NonexistentTimePolicy $nonexistent): array
    {
        $candidates = $this->candidates($wall);
        if (count($candidates) === 1) {
            return $candidates;
        }
        if ($candidates !== []) {
            return match ($ambiguous) {
                AmbiguousTimePolicy::FIRST => [$candidates[0]],
                AmbiguousTimePolicy::LAST => [$candidates[count($candidates) - 1]],
                AmbiguousTimePolicy::BOTH => $candidates,
            };
        }
        if ($nonexistent === NonexistentTimePolicy::SKIP) {
            return [];
        }
        $previous = null;
        foreach ($this->changes as [$at, $offset]) {
            if ($previous !== null && $offset > $previous && $wall >= $at + $previous && $wall < $at + $offset) {
                return [$at];
            }
            $previous = $offset;
        }

        return [];
    }
}
