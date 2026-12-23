<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Unit;

use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Task\MissedRunPolicy;
use GouveaTech\Scheduler\Task\TaskAction;
use GouveaTech\Scheduler\Task\TaskId;
use GouveaTech\Scheduler\Task\TaskTenant;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Hostile identifiers and payloads are refused when the schedule is declared, before anything runs. */
final class TaskModelTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function hostileTaskIds(): iterable
    {
        yield 'empty' => [''];
        yield 'uppercase' => ['Report'];
        yield 'space' => ['daily report'];
        yield 'path traversal' => ['../../etc/passwd'];
        yield 'slash' => ['a/b'];
        yield 'backslash' => ['a\\b'];
        yield 'shell' => ['x;rm -rf /'];
        yield 'subshell' => ['$(id)'];
        yield 'backtick' => ['`id`'];
        yield 'newline' => ["task\nother"];
        yield 'NUL' => ["task\0"];
        yield 'at sign (unit separator)' => ['task@i:1'];
        yield 'hash (lock separator)' => ['task#1'];
        yield 'leading dot' => ['.hidden'];
        yield 'too long' => [str_repeat('a', 101)];
        yield 'non-ASCII' => ['relatório'];
    }

    #[DataProvider('hostileTaskIds')]
    public function testHostileTaskIds(string $id): void
    {
        $this->expectException(InvalidScheduleException::class);
        TaskId::assertValid($id);
    }

    public function testValidTaskIds(): void
    {
        self::assertSame('billing.close-month:v2_1', TaskId::assertValid('billing.close-month:v2_1'));
        self::assertSame(str_repeat('a', 100), TaskId::assertValid(str_repeat('a', 100)));
    }

    public function testTenants(): void
    {
        self::assertSame('i:42', TaskTenant::integer(42)->key());
        self::assertSame('i:9223372036854775807', TaskTenant::integer('9223372036854775807')->key());
        self::assertSame('t:Acme-01', TaskTenant::text('Acme-01')->key());
        self::assertTrue(TaskTenant::integer(1)->equals(TaskTenant::integer('1')));
        self::assertFalse(TaskTenant::integer(1)->equals(TaskTenant::text('1')));
    }

    /** @return iterable<string, array{\Closure(): TaskTenant}> */
    public static function hostileTenants(): iterable
    {
        yield 'negative' => [static fn (): TaskTenant => TaskTenant::integer(-1)];
        yield 'leading zero' => [static fn (): TaskTenant => TaskTenant::integer('007')];
        yield 'too many digits' => [static fn (): TaskTenant => TaskTenant::integer(str_repeat('9', 20))];
        yield 'empty text' => [static fn (): TaskTenant => TaskTenant::text('')];
        yield 'text with colon' => [static fn (): TaskTenant => TaskTenant::text('a:b')];
        yield 'text with at' => [static fn (): TaskTenant => TaskTenant::text('a@b')];
        yield 'text with space' => [static fn (): TaskTenant => TaskTenant::text('a b')];
        yield 'text traversal' => [static fn (): TaskTenant => TaskTenant::text('../x')];
        yield 'text too long' => [static fn (): TaskTenant => TaskTenant::text(str_repeat('a', 129))];
    }

    #[DataProvider('hostileTenants')]
    public function testHostileTenants(\Closure $tenant): void
    {
        $this->expectException(InvalidScheduleException::class);
        $tenant();
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function hostilePayloads(): iterable
    {
        yield 'object' => [['value' => new \stdClass()]];
        yield 'closure' => [['value' => static fn (): int => 1]];
        yield 'NAN' => [['value' => NAN]];
        yield 'INF' => [['value' => INF]];
        yield 'invalid UTF-8' => [['value' => "\xC3\x28"]];
        yield 'too large' => [['value' => str_repeat('x', 70_000)]];
        $deep = [];
        for ($i = 0; $i < 20; $i++) {
            $deep = [$deep];
        }
        yield 'too deep' => [$deep];
    }

    /** @param array<array-key, mixed> $payload */
    #[DataProvider('hostilePayloads')]
    public function testHostilePayloads(array $payload): void
    {
        $this->expectException(InvalidScheduleException::class);
        TaskAction::handler('reports.build', $payload);
    }

    public function testPayloadsAreKeptAsGiven(): void
    {
        $payload = ['report' => 'sales', 'limit' => 10, 'ratio' => 0.5, 'flags' => [true, null]];
        self::assertSame($payload, TaskAction::handler('reports.build', $payload)->payload);
    }

    /** @return iterable<string, array{\Closure(): TaskAction}> */
    public static function hostileActions(): iterable
    {
        yield 'class name as handler' => [static fn (): TaskAction => TaskAction::handler('App\\Jobs\\Evil')];
        yield 'uppercase handler' => [static fn (): TaskAction => TaskAction::handler('Reports')];
        yield 'shell handler' => [static fn (): TaskAction => TaskAction::handler('x;id')];
        yield 'bad queue' => [static fn (): TaskAction => TaskAction::queue('reports.build', [], '../q')];
        yield 'queue priority 10' => [static fn (): TaskAction => TaskAction::queue('reports.build', [], 'default', 10)];
    }

    #[DataProvider('hostileActions')]
    public function testHostileActions(\Closure $action): void
    {
        $this->expectException(InvalidScheduleException::class);
        $action();
    }

    public function testMissedRunPolicies(): void
    {
        self::assertSame('skip (tolerance 120 s)', MissedRunPolicy::skip()->describe());
        self::assertSame('latest', MissedRunPolicy::latest()->describe());
        self::assertSame('catch-up (3 per tick, max age 600 s)', MissedRunPolicy::catchUp(3, 600)->describe());
    }

    /** @return iterable<string, array{\Closure(): MissedRunPolicy}> */
    public static function invalidPolicies(): iterable
    {
        yield 'skip tolerance 0' => [static fn (): MissedRunPolicy => MissedRunPolicy::skip(0)];
        yield 'skip tolerance over a day' => [static fn (): MissedRunPolicy => MissedRunPolicy::skip(86_401)];
        yield 'skip 0 runs' => [static fn (): MissedRunPolicy => MissedRunPolicy::skip(60, 0)];
        yield 'catch-up 101 runs' => [static fn (): MissedRunPolicy => MissedRunPolicy::catchUp(101)];
        yield 'catch-up max age 0' => [static fn (): MissedRunPolicy => MissedRunPolicy::catchUp(10, 0)];
    }

    #[DataProvider('invalidPolicies')]
    public function testUnboundedPoliciesAreRefused(\Closure $policy): void
    {
        $this->expectException(InvalidScheduleException::class);
        $policy();
    }
}
