<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Unit;

use GouveaTech\Console\Application;
use GouveaTech\Console\BufferedOutput;
use GouveaTech\Console\CommandRegistry;
use GouveaTech\Scheduler\Contract\SignalHandlerInterface;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Integration\Console\SchedulerCommands;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerExitCode;
use GouveaTech\Scheduler\Signal\NullSignalHandler;
use GouveaTech\Scheduler\Task\TaskTenant;
use GouveaTech\Scheduler\Tests\Support\Harness;
use GouveaTech\Scheduler\Tests\Support\TempDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConsoleCommandsTest extends TestCase
{
    private Harness $h;

    /** @var list<string> */
    private array $runs = [];

    private ?Scheduler $scheduler = null;

    protected function setUp(): void
    {
        $this->h = new Harness('2026-03-01T12:00:30Z');
        $this->runs = [];
        $this->scheduler = null;
    }

    private function scheduler(): Scheduler
    {
        if ($this->scheduler === null) {
            $schedule = new Schedule('America/Sao_Paulo');
            $schedule->call('every-minute', function (TaskContext $context): void {
                $this->runs[] = $context->unitKey . ($context->manual ? ' manual' : '');
            })->everyMinute()->description('Synthetic demo');
            $schedule->call('nightly', function (TaskContext $context): void {
                $this->runs[] = $context->unitKey . ($context->manual ? ' manual' : '');
            })->dailyAt('02:00')->forTenants(TaskTenant::integer(7));
            $schedule->call('fails', static function (): void {
                throw new \RuntimeException('secret=synthetic-456');
            })->dailyAt('23:00');
            $schedule->dispatch('queued', 'reports.build', ['token' => 'synthetic-789'])->weekly();
            $this->scheduler = $this->h->scheduler($schedule);
        }

        return $this->scheduler;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function console(array $arguments): array
    {
        $registry = new CommandRegistry();
        SchedulerCommands::register($registry, fn (): Scheduler => $this->scheduler(), static fn (): SignalHandlerInterface => new NullSignalHandler());
        $output = new BufferedOutput();
        $code = (new Application($registry->freeze(), '0.1.0'))->runArguments($arguments, $output);

        return [$code, implode("\n", array_map(static fn (array $message): string => $message['text'], $output->messages()))];
    }

    public function testRunExecutesTheDueTasks(): void
    {
        [$code, $out] = $this->console(['scheduler:run']);
        self::assertSame(SchedulerExitCode::OK, $code, $out);
        self::assertSame(['every-minute'], $this->runs);
        self::assertStringContainsString('succeeded every-minute @', $out);

        [$code, $out] = $this->console(['scheduler:run']);
        self::assertSame(SchedulerExitCode::OK, $code);
        self::assertStringContainsString('Nothing due.', $out);
    }

    public function testRunReturnsOneWhenATaskFails(): void
    {
        $this->h->clock->set('2026-03-02T02:00:20Z'); // 23:00 in Sao Paulo
        [$code, $out] = $this->console(['scheduler:run']);
        self::assertSame(SchedulerExitCode::TASK_FAILED, $code);
        self::assertStringContainsString('failed fails', $out);
        self::assertStringContainsString('[RuntimeException]', $out);
        self::assertStringNotContainsString('synthetic-456', $out);
    }

    public function testManualRuns(): void
    {
        [$code] = $this->console(['scheduler:run', '--task=nightly', '--tenant=i:7']);
        self::assertSame(SchedulerExitCode::OK, $code);
        self::assertSame(['nightly@i:7 manual'], $this->runs);

        $held = $this->h->locks->tryAcquire('gouveatech-scheduler:every-minute', 60);
        self::assertNotNull($held);
        [$code, $out] = $this->console(['scheduler:run', '--task=every-minute']);
        self::assertSame(SchedulerExitCode::LOCKED, $code, $out);
    }

    public function testListNextAndStatusNeverShowPayloads(): void
    {
        [$code, $list] = $this->console(['scheduler:list']);
        self::assertSame(SchedulerExitCode::OK, $code);
        self::assertStringContainsString('cron "0 2 * * *" in America/Sao_Paulo', $list);
        self::assertStringContainsString('queue default -> reports.build', $list);
        self::assertStringNotContainsString('synthetic-789', $list);

        [$code, $next] = $this->console(['scheduler:next', '--task=nightly', '--count=2']);
        self::assertSame(SchedulerExitCode::OK, $code);
        self::assertStringContainsString('2026-03-02 02:00:00 -03:00', $next);
        self::assertStringContainsString('2026-03-03 02:00:00 -03:00', $next);

        [$code, $next] = $this->console(['scheduler:next', '--from=2026-06-01T00:00:00Z']);
        self::assertSame(SchedulerExitCode::OK, $code);
        self::assertStringContainsString('2026-05-31 23:00:00 -03:00', $next, 'fails: 23:00 local on 31 May is after 00:00Z');

        $this->console(['scheduler:run']);
        [$code, $status] = $this->console(['scheduler:status', '--history=5']);
        self::assertSame(SchedulerExitCode::OK, $code);
        self::assertStringContainsString('State: in memory, this process only.', $status);
        self::assertStringContainsString('nightly@i:7', $status);
        self::assertStringContainsString('succeeded every-minute', $status);
    }

    public function testPauseAndResume(): void
    {
        [$code, $out] = $this->console(['scheduler:pause', '--task=every-minute']);
        self::assertSame(SchedulerExitCode::OK, $code, $out);
        $this->console(['scheduler:run']);
        self::assertSame([], $this->runs);
        [$code] = $this->console(['scheduler:resume', '--task=every-minute']);
        self::assertSame(SchedulerExitCode::OK, $code);
        $this->console(['scheduler:run']);
        self::assertSame(['every-minute'], $this->runs);
    }

    public function testWorkStopsOnTheStopFileAndMaxTicks(): void
    {
        $file = TempDirectory::create('gts-stop') . DIRECTORY_SEPARATOR . 'stop';
        file_put_contents($file, '');
        [$code, $out] = $this->console(['scheduler:work', '--stop-file=' . $file]);
        self::assertSame(SchedulerExitCode::OK, $code);
        self::assertStringContainsString('already exists', $out);
        self::assertSame([], $this->runs);
        unlink($file);

        [$code, $out] = $this->console(['scheduler:work', '--max-ticks=1', '--stop-file=' . $file]);
        self::assertSame(SchedulerExitCode::OK, $code, $out);
        self::assertStringContainsString('Stopped (max_ticks) after 1 tick(s): 1 succeeded', $out);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function hostileArguments(): iterable
    {
        yield 'task traversal' => [['scheduler:run', '--task=../../etc/passwd']];
        yield 'task shell' => [['scheduler:run', '--task=x;rm -rf /']];
        yield 'task subshell' => [['scheduler:run', '--task=$(id)']];
        yield 'task newline' => [['scheduler:run', "--task=a\nb"]];
        yield 'unknown task' => [['scheduler:run', '--task=does-not-exist']];
        yield 'tenant without task' => [['scheduler:run', '--tenant=i:7']];
        yield 'tenant bad type' => [['scheduler:run', '--task=nightly', '--tenant=x:7']];
        yield 'tenant missing for per-tenant task' => [['scheduler:run', '--task=nightly']];
        yield 'tenant not of the task' => [['scheduler:run', '--task=nightly', '--tenant=i:8']];
        yield 'tenant injection' => [['scheduler:run', '--task=nightly', '--tenant=t:a;b']];
        yield 'count zero' => [['scheduler:next', '--count=0']];
        yield 'count huge' => [['scheduler:next', '--count=1000000']];
        yield 'from relative' => [['scheduler:next', '--from=tomorrow']];
        yield 'from without offset' => [['scheduler:next', '--from=2026-03-01T00:00:00']];
        yield 'from impossible date' => [['scheduler:next', '--from=2026-02-30T00:00:00Z']];
        yield 'history zero' => [['scheduler:status', '--history=0']];
        yield 'max ticks zero' => [['scheduler:work', '--max-ticks=0']];
        yield 'stop file control chars' => [['scheduler:work', "--stop-file=/tmp/a\x01b"]];
        yield 'pause unknown task' => [['scheduler:pause', '--task=nope']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('hostileArguments')]
    public function testHostileArgumentsAreRejectedWithTheUsageCode(array $arguments): void
    {
        [$code, $out] = $this->console($arguments);
        self::assertSame(SchedulerExitCode::USAGE, $code, $out);
        self::assertSame([], $this->runs, 'nothing runs');
    }
}
