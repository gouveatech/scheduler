<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Support;

/**
 * Concurrency, crash and lock scenarios with real, independent PHP processes. The same scenarios run against
 * SQLite state with file or SQLite locks locally, and against MySQL, PostgreSQL and Redis in CI.
 */
trait ProcessScenarios
{
    private string $dir = '';

    private string $logFile = '';

    /** @return array<string, string> GTS_STATE, GTS_LOCKS and connection settings for one backend combination */
    abstract protected function backend(string $dir, string $prefix): array;

    /**
     * @param array<string, string> $extra
     *
     * @return array<string, string>
     */
    private function env(string $prefix, array $extra = []): array
    {
        return $this->backend($this->dir, $prefix) + ['GTS_PREFIX' => $prefix, 'GTS_LOG' => $this->logFile] + $extra;
    }

    private function prepare(): string
    {
        $this->dir = TempDirectory::create('gts-proc');
        $this->logFile = $this->dir . DIRECTORY_SEPARATOR . 'tasks.log';

        return 'p' . bin2hex(random_bytes(3)) . '_';
    }

    public function testConcurrentInstancesRunEachOccurrenceOnce(): void
    {
        $prefix = $this->prepare();
        $env = $this->env($prefix, ['GTS_NOW' => '2026-03-01T12:00:30Z', 'GTS_SLEEP_MS' => '400', 'GTS_TENANTS' => '3', 'GTS_START_AT_MS' => (string) ((int) (microtime(true) * 1000) + 1500)]);
        // Install the schema once, so the race is about locks and cursors, not CREATE TABLE.
        $setup = Processes::start(['scheduler:status'], $this->env($prefix), $this->dir);
        self::assertSame(0, Processes::wait($setup, 60.0), Processes::read($setup['err']));

        $children = [];
        for ($i = 0; $i < 6; $i++) {
            $children[] = Processes::start(['scheduler:run'], $env, $this->dir);
        }
        foreach ($children as $child) {
            $code = Processes::wait($child, 90.0);
            self::assertSame(0, $code, Processes::read($child['out']) . Processes::read($child['err']));
        }
        $starts = Processes::events($this->logFile, 'start');
        $units = array_map(static fn (array $e): string => self::text($e['unit'] ?? null) . '@' . self::text($e['occurrence'] ?? null), $starts);
        sort($units);
        self::assertSame([
            'minute@1772366400',
            'per-tenant@i:1@1772366400',
            'per-tenant@i:2@1772366400',
            'per-tenant@i:3@1772366400',
        ], $units, 'six overlapping processes: every occurrence of every unit ran exactly once');
        self::assertGreaterThanOrEqual(1, count(array_unique(array_map(static fn (array $e): string => self::text($e['pid'] ?? null), $starts))));

        // Another wave at the same instant runs nothing.
        $again = Processes::start(['scheduler:run'], $this->env($prefix, ['GTS_NOW' => '2026-03-01T12:00:50Z', 'GTS_TENANTS' => '3']), $this->dir);
        self::assertSame(0, Processes::wait($again, 60.0));
        self::assertStringContainsString('Nothing due.', Processes::read($again['out']));
        self::assertCount(4, Processes::events($this->logFile, 'start'));
    }

    public function testAKilledInstanceIsRecoveredOnlyAfterItsLockExpires(): void
    {
        $prefix = $this->prepare();
        $now = ['GTS_NOW' => '2026-03-01T12:00:30Z', 'GTS_LOCK_SECONDS' => '3'];
        $setup = Processes::start(['scheduler:status'], $this->env($prefix), $this->dir);
        self::assertSame(0, Processes::wait($setup, 60.0), Processes::read($setup['err']));

        $victim = Processes::start(['scheduler:run'], $this->env($prefix, $now + ['GTS_SLEEP_MS' => '60000']), $this->dir);
        Processes::waitUntil(fn (): bool => count(Processes::events($this->logFile, 'start')) === 1, 60.0, 'the first process to start the task');
        Processes::kill($victim);
        $killedAt = microtime(true);

        $early = Processes::start(['scheduler:run'], $this->env($prefix, $now + ['GTS_SLEEP_MS' => '50']), $this->dir);
        self::assertSame(0, Processes::wait($early, 60.0));
        if (microtime(true) - $killedAt < 2.5) {
            self::assertStringContainsString('lock_unavailable minute', Processes::read($early['out']), 'the dead owner\'s lock still blocks');
            self::assertCount(1, Processes::events($this->logFile, 'start'));
        }

        usleep((int) max(0, (3.5 - (microtime(true) - $killedAt)) * 1_000_000));
        $recovery = Processes::start(['scheduler:run'], $this->env($prefix, $now + ['GTS_SLEEP_MS' => '50']), $this->dir);
        self::assertSame(0, Processes::wait($recovery, 60.0), Processes::read($recovery['err']));
        self::assertStringContainsString('succeeded minute', Processes::read($recovery['out']));

        $starts = Processes::events($this->logFile, 'start');
        self::assertCount(2, $starts, 'the interrupted occurrence ran again: at-least-once, never lost');
        self::assertSame($starts[0]['key'], $starts[1]['key'], 'same occurrence key, so handlers can deduplicate effects');
        self::assertCount(1, Processes::events($this->logFile, 'end'));

        $after = Processes::start(['scheduler:run'], $this->env($prefix, $now), $this->dir);
        self::assertSame(0, Processes::wait($after, 60.0));
        self::assertCount(2, Processes::events($this->logFile, 'start'), 'and never a third time');
    }

    public function testKilledEarlierOccurrenceDoesNotLoseTheGapAfterLaterOverlappingRunsFinish(): void
    {
        $prefix = $this->prepare();
        $now = '2026-03-01T12:00:05Z';
        $common = ['GTS_NOW' => $now, 'GTS_EVERY' => '1', 'GTS_LOOKBACK' => '5', 'GTS_ALLOW_OVERLAP' => '1', 'GTS_LOCK_SECONDS' => '3'];
        $setup = Processes::start(['scheduler:status'], $this->env($prefix, $common), $this->dir);
        self::assertSame(0, Processes::wait($setup, 60.0), Processes::read($setup['err']));

        // The live owner renews its 3 s lease, so a slow runner cannot let it expire before the kill; once killed,
        // the lease expires within 3 s.
        $victim = Processes::start(['scheduler:run'], $this->env($prefix, $common + ['GTS_SLEEP_MS' => '60000', 'GTS_RENEW_MS' => '500']), $this->dir);
        Processes::waitUntil(fn (): bool => count(Processes::events($this->logFile, 'start')) === 1, 60.0, 'the first overlapping occurrence to start');
        $parallel = Processes::start(['scheduler:run'], $this->env($prefix, $common + ['GTS_SLEEP_MS' => '50']), $this->dir);
        self::assertSame(0, Processes::wait($parallel, 60.0), Processes::read($parallel['out']) . Processes::read($parallel['err']));
        self::assertCount(4, Processes::events($this->logFile, 'end'), 'later occurrences finish while the oldest occurrence is still active');

        Processes::kill($victim);
        $killedAt = microtime(true);
        usleep((int) max(0, (3.5 - (microtime(true) - $killedAt)) * 1_000_000));
        $recovery = Processes::start(['scheduler:run'], $this->env($prefix, $common + ['GTS_SLEEP_MS' => '50']), $this->dir);
        self::assertSame(0, Processes::wait($recovery, 60.0), Processes::read($recovery['out']) . Processes::read($recovery['err']));

        $starts = Processes::events($this->logFile, 'start');
        self::assertCount(6, $starts, 'the oldest occurrence is recovered once and the four later occurrences are not repeated');
        $counts = [];
        foreach ($starts as $entry) {
            $occurrence = self::text($entry['occurrence'] ?? null);
            $counts[$occurrence] = ($counts[$occurrence] ?? 0) + 1;
        }
        ksort($counts);
        self::assertSame([
            '1772366401' => 2,
            '1772366402' => 1,
            '1772366403' => 1,
            '1772366404' => 1,
            '1772366405' => 1,
        ], $counts);
        $after = Processes::start(['scheduler:run'], $this->env($prefix, $common + ['GTS_SLEEP_MS' => '50']), $this->dir);
        self::assertSame(0, Processes::wait($after, 60.0), Processes::read($after['out']) . Processes::read($after['err']));
        self::assertCount(6, Processes::events($this->logFile, 'start'), 'the contiguous cursor prevents a later repeat');
    }

    public function testAnOverlappingUnitStalledBehindALiveEarlierProcessIsReportedAndLosesNothing(): void
    {
        $prefix = $this->prepare();
        $common = ['GTS_NOW' => '2026-03-01T12:00:08Z', 'GTS_EVERY' => '1', 'GTS_LOOKBACK' => '8', 'GTS_ALLOW_OVERLAP' => '1', 'GTS_LOCK_SECONDS' => '3', 'GTS_LEDGER_LIMIT' => '5'];
        $setup = Processes::start(['scheduler:status'], $this->env($prefix, $common), $this->dir);
        self::assertSame(0, Processes::wait($setup, 60.0), Processes::read($setup['err']));

        // The live owner renews its 3 s lease, so a slow runner cannot let it expire before the kill; once killed,
        // the lease expires within 3 s.
        $victim = Processes::start(['scheduler:run'], $this->env($prefix, $common + ['GTS_SLEEP_MS' => '60000', 'GTS_RENEW_MS' => '500']), $this->dir);
        Processes::waitUntil(fn (): bool => count(Processes::events($this->logFile, 'start')) === 1, 60.0, 'the oldest overlapping occurrence to start');
        $parallel = Processes::start(['scheduler:run'], $this->env($prefix, $common + ['GTS_SLEEP_MS' => '50']), $this->dir);
        self::assertSame(0, Processes::wait($parallel, 60.0), Processes::read($parallel['out']) . Processes::read($parallel['err']));
        self::assertCount(4, Processes::events($this->logFile, 'end'), 'the four later occurrences of the first batch ran beside the live one');
        $stalled = Processes::start(['scheduler:run'], $this->env($prefix, $common + ['GTS_SLEEP_MS' => '50']), $this->dir);
        self::assertSame(0, Processes::wait($stalled, 60.0), Processes::read($stalled['out']) . Processes::read($stalled['err']));
        self::assertStringContainsString('Held back: tick', Processes::read($stalled['err']), 'the held unit is reported, not silently idle');
        self::assertCount(4, Processes::events($this->logFile, 'end'), 'nothing past the batch runs while the oldest occurrence is unresolved');

        Processes::kill($victim);
        $killedAt = microtime(true);
        usleep((int) max(0, (3.5 - (microtime(true) - $killedAt)) * 1_000_000));
        for ($wave = 0; $wave < 6; $wave++) {
            $recovery = Processes::start(['scheduler:run'], $this->env($prefix, $common + ['GTS_SLEEP_MS' => '50']), $this->dir);
            self::assertSame(0, Processes::wait($recovery, 60.0), Processes::read($recovery['out']) . Processes::read($recovery['err']));
            if (str_contains(Processes::read($recovery['out']), 'Nothing due.')) {
                break;
            }
        }
        $counts = [];
        foreach (Processes::events($this->logFile, 'start') as $entry) {
            $occurrence = self::text($entry['occurrence'] ?? null);
            $counts[$occurrence] = ($counts[$occurrence] ?? 0) + 1;
        }
        ksort($counts);
        self::assertSame([
            '1772366401' => 2,
            '1772366402' => 1,
            '1772366403' => 1,
            '1772366404' => 1,
            '1772366405' => 1,
            '1772366406' => 1,
            '1772366407' => 1,
            '1772366408' => 1,
        ], $counts, 'the killed occurrence is recovered once; held occurrences run once; none lost or repeated');
    }

    public function testALeaseLostWithoutRenewalIsReportedAndNeverReleasesTheNewOwnersLock(): void
    {
        $prefix = $this->prepare();
        $now = ['GTS_NOW' => '2026-03-01T12:00:30Z', 'GTS_LOCK_SECONDS' => '1'];
        $setup = Processes::start(['scheduler:status'], $this->env($prefix), $this->dir);
        self::assertSame(0, Processes::wait($setup, 60.0), Processes::read($setup['err']));

        $first = Processes::start(['scheduler:run'], $this->env($prefix, $now + ['GTS_SLEEP_MS' => '3500']), $this->dir);
        Processes::waitUntil(fn (): bool => count(Processes::events($this->logFile, 'start')) === 1, 60.0, 'the first run');
        usleep(1_600_000); // the 1 s lease has expired; the first task is still running
        $second = Processes::start(['scheduler:run'], $this->env($prefix, $now + ['GTS_SLEEP_MS' => '4000', 'GTS_RENEW_MS' => '300']), $this->dir);
        Processes::waitUntil(fn (): bool => count(Processes::events($this->logFile, 'start')) === 2, 60.0, 'the second owner');

        self::assertSame(0, Processes::wait($first, 60.0));
        self::assertStringContainsString('(lock lost)', Processes::read($first['out']), 'the first owner learns it lost the lease');

        // The first owner's release must not have freed the second owner's lock.
        $third = Processes::start(['scheduler:run', '--task=minute'], $this->env($prefix, $now + ['GTS_SLEEP_MS' => '50']), $this->dir);
        self::assertSame(75, Processes::wait($third, 60.0), Processes::read($third['out']));
        self::assertSame(0, Processes::wait($second, 60.0));
        self::assertStringNotContainsString('(lock lost)', Processes::read($second['out']));
        self::assertSame([], Processes::events($this->logFile, 'renew_failed'));
    }

    public function testCooperativeRenewalKeepsOtherInstancesOut(): void
    {
        $prefix = $this->prepare();
        // A 2 s lease renewed every 250 ms leaves room for a loaded CI runner to pause the owner briefly; the other
        // instance starts after the unrenewed lease would already have expired, so only renewal keeps it out.
        $now = ['GTS_NOW' => '2026-03-01T12:00:30Z', 'GTS_LOCK_SECONDS' => '2'];
        $setup = Processes::start(['scheduler:status'], $this->env($prefix), $this->dir);
        self::assertSame(0, Processes::wait($setup, 60.0), Processes::read($setup['err']));

        $owner = Processes::start(['scheduler:run'], $this->env($prefix, $now + ['GTS_SLEEP_MS' => '6000', 'GTS_RENEW_MS' => '250']), $this->dir);
        Processes::waitUntil(fn (): bool => count(Processes::events($this->logFile, 'start')) === 1, 60.0, 'the owner');
        usleep(2_800_000);
        $other = Processes::start(['scheduler:run'], $this->env($prefix, $now), $this->dir);
        self::assertSame(0, Processes::wait($other, 60.0));
        self::assertStringContainsString('lock_unavailable minute', Processes::read($other['out']));
        self::assertSame(0, Processes::wait($owner, 60.0));
        self::assertStringContainsString('succeeded minute', Processes::read($owner['out']));
        self::assertStringNotContainsString('(lock lost)', Processes::read($owner['out']));
        self::assertCount(1, Processes::events($this->logFile, 'start'));
    }

    public function testTheWorkLoopStopsCooperativelyAndARestartContinuesFromTheStoredCursor(): void
    {
        $prefix = $this->prepare();
        $stop = $this->dir . DIRECTORY_SEPARATOR . 'stop';
        $env = $this->env($prefix, ['GTS_EVERY' => '1', 'GTS_SLEEP_MS' => '20']);

        $first = Processes::start(['scheduler:work', '--stop-file=' . $stop], $env, $this->dir);
        Processes::waitUntil(fn (): bool => count(Processes::events($this->logFile, 'end')) >= 3, 60.0, 'three ticks of the first loop');
        usleep(10_000);
        if (function_exists('posix_kill') && defined('SIGTERM')) {
            posix_kill($first['pid'], SIGTERM);
            $reason = 'signal';
        } else {
            touch($stop);
            $reason = 'stop_file';
        }
        self::assertSame(0, Processes::wait($first, 30.0), Processes::read($first['err']));
        self::assertStringContainsString('Stopped (' . $reason . ')', Processes::read($first['out']));
        @unlink($stop);
        $firstRuns = count(Processes::events($this->logFile, 'end'));
        self::assertSame(count(Processes::events($this->logFile, 'start')), $firstRuns, 'the running task finished before the stop');

        $second = Processes::start(['scheduler:work', '--stop-file=' . $stop], $env, $this->dir);
        Processes::waitUntil(fn (): bool => count(Processes::events($this->logFile, 'end')) >= $firstRuns + 2, 60.0, 'two ticks of the restarted loop');
        touch($stop);
        self::assertSame(0, Processes::wait($second, 30.0), Processes::read($second['err']));
        self::assertStringContainsString('Stopped (stop_file)', Processes::read($second['out']));

        $ticks = array_filter(Processes::events($this->logFile, 'start'), static fn (array $e): bool => $e['unit'] === 'tick');
        $occurrences = array_values(array_map(static fn (array $e): string => self::text($e['occurrence'] ?? null), $ticks));
        self::assertSame(array_values(array_unique($occurrences)), $occurrences, 'no occurrence ran twice across the restart');
        $sorted = $occurrences;
        sort($sorted);
        self::assertSame($sorted, $occurrences, 'occurrences run in order');
    }

    private static function text(mixed $value): string
    {
        return is_int($value) || is_string($value) ? (string) $value : '?';
    }

    public function testHostileArgumentsNeverReachAShell(): void
    {
        $prefix = $this->prepare();
        $marker = $this->dir . DIRECTORY_SEPARATOR . 'pwned';
        foreach ([
            ['scheduler:run', '--task=minute;touch ' . $marker],
            ['scheduler:run', '--task=$(touch ' . $marker . ')'],
            ['scheduler:next', '--from=`touch ' . $marker . '`'],
            ['scheduler:work', '--stop-file=' . $marker . "\x01", '--max-ticks=1'],
        ] as $arguments) {
            $child = Processes::start($arguments, $this->env($prefix), $this->dir);
            self::assertSame(64, Processes::wait($child, 60.0), Processes::read($child['out']) . Processes::read($child['err']));
        }
        self::assertFileDoesNotExist($marker);
        self::assertSame([], Processes::log($this->logFile));
    }
}
