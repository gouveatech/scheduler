<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Task;

use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/**
 * What happens to occurrences that were not run when due: the scheduler was down, the machine was asleep, the
 * clock jumped forward, or the overlap lock was held. Every policy is bounded, so a long outage never produces a
 * storm of executions.
 *
 * - skip(tolerance): run occurrences that are at most `tolerance` seconds late (at most `maxRuns` per tick);
 *   older ones are recorded once as skipped. Default, with 120 s.
 * - latest(): run only the most recent due occurrence, however old; older ones are recorded once as skipped.
 * - catchUp(maxRuns, maxAge): run pending occurrences oldest first, at most `maxRuns` per tick, if they are at most
 *   `maxAge` seconds old; the rest wait for the next tick, older ones are recorded once as skipped.
 */
final class MissedRunPolicy
{
    public const SKIP = 'skip';
    public const LATEST = 'latest';
    public const CATCH_UP = 'catch-up';

    private function __construct(
        public readonly string $mode,
        public readonly int $windowSeconds,
        public readonly int $maxRuns,
    ) {
    }

    public static function skip(int $toleranceSeconds = 120, int $maxRuns = 10): self
    {
        self::range('Tolerance', $toleranceSeconds, 1, 86_400);
        self::range('Maximum runs per tick', $maxRuns, 1, 100);

        return new self(self::SKIP, $toleranceSeconds, $maxRuns);
    }

    public static function latest(): self
    {
        return new self(self::LATEST, 0, 1);
    }

    public static function catchUp(int $maxRuns = 10, int $maxAgeSeconds = 86_400): self
    {
        self::range('Maximum runs per tick', $maxRuns, 1, 100);
        self::range('Maximum age', $maxAgeSeconds, 1, 31_622_400);

        return new self(self::CATCH_UP, $maxAgeSeconds, $maxRuns);
    }

    public function describe(): string
    {
        return match ($this->mode) {
            self::SKIP => 'skip (tolerance ' . $this->windowSeconds . ' s)',
            self::LATEST => 'latest',
            default => 'catch-up (' . $this->maxRuns . ' per tick, max age ' . $this->windowSeconds . ' s)',
        };
    }

    private static function range(string $name, int $value, int $min, int $max): void
    {
        if ($value < $min || $value > $max) {
            throw new InvalidScheduleException($name . ' must be between ' . $min . ' and ' . $max . '.');
        }
    }
}
