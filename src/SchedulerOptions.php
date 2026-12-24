<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/** Validated scheduler settings. Every limit is bounded. */
final class SchedulerOptions
{
    public readonly string $runnerId;

    public function __construct(
        ?string $runnerId = null,
        /** At most this many executions per tick, over all tasks; the rest wait for the next tick. */
        public readonly int $maxRunsPerTick = 100,
        /** A unit seen for the first time (no stored cursor) only considers occurrences this recent. */
        public readonly int $firstRunLookbackSeconds = 60,
        /** An occurrence run more than this late is reported as recovered. */
        public readonly int $lateGraceSeconds = 60,
        /** The most occurrences counted, one by one, in a single skipped record; past it the count is a lower bound. */
        public readonly int $skippedCountCap = 1_000,
        /** scheduler:work never sleeps longer than this, so clock changes and new state are seen within it. */
        public readonly int $maxIdleSeconds = 60,
        /** scheduler:work retries a unit whose lock was held after this many seconds. */
        public readonly int $lockRetrySeconds = 5,
        /** Prefix of every lock name, to separate applications that share one lock backend. */
        public readonly string $lockPrefix = 'gouveatech-scheduler',
        /**
         * allowOverlapping tasks only: a unit runs or marks an occurrence only if it is among this many occurrences
         * after its durable cursor. An earlier occurrence that stays unresolved therefore keeps at most this many
         * ledger markers per unit; later occurrences wait (backpressure), reported by a ledger backpressure event.
         */
        public readonly int $occurrenceLedgerLimit = 1_000,
    ) {
        $this->runnerId = $runnerId ?? self::defaultRunnerId();
        if (preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $this->runnerId) !== 1) {
            throw new InvalidScheduleException('A runner ID is 1 to 128 safe ASCII characters.');
        }
        if (preg_match('/\A[A-Za-z0-9._-]{1,64}\z/D', $lockPrefix) !== 1) {
            throw new InvalidScheduleException('A lock prefix is 1 to 64 safe ASCII characters.');
        }
        foreach ([
            'Maximum runs per tick' => [$maxRunsPerTick, 1, 10_000],
            'First-run lookback' => [$firstRunLookbackSeconds, 0, 86_400],
            'Late grace' => [$lateGraceSeconds, 0, 86_400],
            'Skipped count cap' => [$skippedCountCap, 1, 100_000],
            'Maximum idle' => [$maxIdleSeconds, 1, 3_600],
            'Lock retry' => [$lockRetrySeconds, 1, 3_600],
            'Occurrence ledger limit' => [$occurrenceLedgerLimit, 1, 100_000],
        ] as $name => [$value, $min, $max]) {
            if ($value < $min || $value > $max) {
                throw new InvalidScheduleException($name . ' must be between ' . $min . ' and ' . $max . '.');
            }
        }
    }

    private static function defaultRunnerId(): string
    {
        $host = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) gethostname()) ?? '';
        $host = substr(trim($host, '-'), 0, 64);

        return ($host === '' ? 'host' : $host) . ':' . getmypid() . ':' . bin2hex(random_bytes(4));
    }
}
