<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Internal;

use DateTimeImmutable;
use GouveaTech\Scheduler\Contract\TriggerInterface;
use GouveaTech\Scheduler\Task\MissedRunPolicy;

/**
 * @internal Decides which occurrences in (cursor, now] run, are skipped or wait, under a missed-run policy. Every
 * loop is bounded by the policy's maxRuns or by the skipped-count cap, so an outage of any length costs at most a
 * fixed amount of work and never a storm of executions.
 */
final class OccurrencePlanner
{
    public function __construct(private readonly int $firstLookbackSeconds = 60, private readonly int $skippedCountCap = 1_000)
    {
    }

    public function plan(TriggerInterface $trigger, MissedRunPolicy $policy, ?DateTimeImmutable $cursor, DateTimeImmutable $now): OccurrencePlan
    {
        if ($cursor !== null && $now < $cursor) {
            return new OccurrencePlan(clockBehind: true);
        }
        // Exclusive lower bound. A unit seen for the first time only looks back a short way: deploying a new task, or
        // a new store, never replays its whole past.
        $low = $cursor ?? Micro::addSeconds($now, -$this->firstLookbackSeconds);

        if ($policy->mode === MissedRunPolicy::LATEST) {
            $latest = $trigger->previousAtOrBefore($now);
            if ($latest === null || $latest <= $low) {
                return new OccurrencePlan();
            }
            [$skipped, $capped] = $this->skippedOccurrences($trigger, $low, Micro::minusOne($latest));

            return new OccurrencePlan(
                run: $capped ? [] : [$latest],
                skippedCount: count($skipped),
                skippedCapped: $capped,
                skippedFrom: $skipped[0] ?? null,
                skippedUntil: $skipped[count($skipped) - 1] ?? null,
                morePending: $capped,
                skippedOccurrences: $skipped,
            );
        }

        // SKIP and CATCH_UP: occurrences older than the window are skipped; the rest run oldest first, maxRuns at a time.
        $threshold = Micro::minusOne(Micro::addSeconds($now, -$policy->windowSeconds));
        $skipped = [];
        $capped = false;
        if ($threshold > $low) {
            [$skipped, $capped] = $this->skippedOccurrences($trigger, $low, $threshold);
            $low = $threshold;
        }
        $run = [];
        $next = $trigger->nextAfter($low);
        while (!$capped && $next !== null && $next <= $now && count($run) < $policy->maxRuns) {
            $run[] = $next;
            $next = $trigger->nextAfter($next);
        }

        return new OccurrencePlan(
            run: $run,
            skippedCount: count($skipped),
            skippedCapped: $capped,
            skippedFrom: $skipped[0] ?? null,
            skippedUntil: $skipped[count($skipped) - 1] ?? null,
            morePending: $capped || ($next !== null && $next <= $now),
            skippedOccurrences: $skipped,
        );
    }

    /**
     * Occurrences in ($low, $high], bounded by the skipped-count cap.
     *
     * @return array{list<DateTimeImmutable>, bool}
     */
    private function skippedOccurrences(TriggerInterface $trigger, DateTimeImmutable $low, DateTimeImmutable $high): array
    {
        $skipped = [];
        $next = $trigger->nextAfter($low);
        while ($next !== null && $next <= $high && count($skipped) < $this->skippedCountCap) {
            $skipped[] = $next;
            $next = $trigger->nextAfter($next);
        }

        return [$skipped, $next !== null && $next <= $high];
    }
}
