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
            [$count, $capped, $from, $until] = $this->countSkipped($trigger, $low, Micro::minusOne($latest));

            return new OccurrencePlan([$latest], $count, $capped, $from, $until);
        }

        // SKIP and CATCH_UP: occurrences older than the window are skipped; the rest run oldest first, maxRuns at a time.
        $threshold = Micro::minusOne(Micro::addSeconds($now, -$policy->windowSeconds));
        $count = 0;
        $capped = false;
        $from = null;
        $until = null;
        if ($threshold > $low) {
            [$count, $capped, $from, $until] = $this->countSkipped($trigger, $low, $threshold);
            $low = $threshold;
        }
        $run = [];
        $next = $trigger->nextAfter($low);
        while ($next !== null && $next <= $now && count($run) < $policy->maxRuns) {
            $run[] = $next;
            $next = $trigger->nextAfter($next);
        }

        return new OccurrencePlan($run, $count, $capped, $from, $until, false, $next !== null && $next <= $now);
    }

    /**
     * Occurrences in ($low, $high]: how many (up to the cap), the first and the last.
     *
     * @return array{int, bool, ?DateTimeImmutable, ?DateTimeImmutable}
     */
    private function countSkipped(TriggerInterface $trigger, DateTimeImmutable $low, DateTimeImmutable $high): array
    {
        $first = $trigger->nextAfter($low);
        if ($first === null || $first > $high) {
            return [0, false, null, null];
        }
        $last = $trigger->previousAtOrBefore($high);
        if ($last === null || $last < $first) {
            $last = $first;
        }
        $count = 1;
        $capped = false;
        $cursor = $first;
        while ($cursor < $last) {
            if ($count >= $this->skippedCountCap) {
                $capped = true;
                break;
            }
            $cursor = $trigger->nextAfter($cursor);
            if ($cursor === null || $cursor > $last) {
                break;
            }
            $count++;
        }

        return [$count, $capped, $first, $last];
    }
}
