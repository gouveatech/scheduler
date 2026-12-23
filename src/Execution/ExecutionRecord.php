<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Execution;

use DateTimeImmutable;
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Internal\Micro;

/**
 * One entry of the execution history. It holds identifiers, instants and outcomes only: never payloads, exception
 * messages, lock tokens or credentials. Stored as plain JSON and rebuilt field by field, never unserialized.
 */
final class ExecutionRecord
{
    public function __construct(
        public readonly string $unitKey,
        public readonly string $taskId,
        public readonly ?string $tenantKey,
        public readonly TaskStatus $status,
        /** The scheduled occurrence; for SKIPPED, the last skipped occurrence. */
        public readonly DateTimeImmutable $occurrence,
        public readonly DateTimeImmutable $startedAt,
        public readonly DateTimeImmutable $finishedAt,
        public readonly string $runnerId,
        public readonly bool $manual = false,
        /** Run later than the grace period after its occurrence (recovered after an outage or a held lock). */
        public readonly bool $recovered = false,
        public readonly bool $lockLost = false,
        public readonly ?string $errorClass = null,
        public readonly ?string $messageId = null,
        /** For SKIPPED: how many occurrences were skipped (at most the cap), and the first one. */
        public readonly int $skippedCount = 0,
        public readonly bool $skippedCountCapped = false,
        public readonly ?DateTimeImmutable $skippedFrom = null,
    ) {
    }

    public function durationMilliseconds(): int
    {
        return max(0, intdiv(Micro::of($this->finishedAt) - Micro::of($this->startedAt), 1_000));
    }

    /** @return array<string, int|string|bool|null> */
    public function toArray(): array
    {
        return [
            'v' => 1,
            'unit' => $this->unitKey,
            'task' => $this->taskId,
            'tenant' => $this->tenantKey,
            'status' => $this->status->value,
            'occurrence_us' => Micro::of($this->occurrence),
            'started_us' => Micro::of($this->startedAt),
            'finished_us' => Micro::of($this->finishedAt),
            'runner' => $this->runnerId,
            'manual' => $this->manual,
            'recovered' => $this->recovered,
            'lock_lost' => $this->lockLost,
            'error' => $this->errorClass,
            'message' => $this->messageId,
            'skipped' => $this->skippedCount,
            'skipped_capped' => $this->skippedCountCapped,
            'skipped_from_us' => $this->skippedFrom === null ? null : Micro::of($this->skippedFrom),
        ];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $expected = ['v', 'unit', 'task', 'tenant', 'status', 'occurrence_us', 'started_us', 'finished_us', 'runner', 'manual',
            'recovered', 'lock_lost', 'error', 'message', 'skipped', 'skipped_capped', 'skipped_from_us'];
        if (count($data) !== count($expected) || array_diff($expected, array_keys($data)) !== [] || $data['v'] !== 1) {
            throw new StoreException('A stored execution record has an invalid shape.');
        }
        $status = is_string($data['status']) ? TaskStatus::tryFrom($data['status']) : null;
        if ($status === null) {
            throw new StoreException('A stored execution record has an invalid status.');
        }
        $skipped = self::int($data['skipped']);
        if ($skipped < 0) {
            throw new StoreException('A stored execution record has an invalid skipped count.');
        }
        $skippedFrom = $data['skipped_from_us'] === null ? null : Micro::toDate(self::int($data['skipped_from_us']));

        return new self(
            self::text($data['unit'], '/\A[a-z0-9][a-z0-9._:-]{0,99}(?:@[it]:[A-Za-z0-9._-]{1,128})?\z/D'),
            self::text($data['task'], '/\A[a-z0-9][a-z0-9._:-]{0,99}\z/D'),
            $data['tenant'] === null ? null : self::text($data['tenant'], '/\A[it]:[A-Za-z0-9._-]{1,128}\z/D'),
            $status,
            Micro::toDate(self::int($data['occurrence_us'])),
            Micro::toDate(self::int($data['started_us'])),
            Micro::toDate(self::int($data['finished_us'])),
            self::text($data['runner'], '/\A[A-Za-z0-9._:-]{1,128}\z/D'),
            self::bool($data['manual']),
            self::bool($data['recovered']),
            self::bool($data['lock_lost']),
            $data['error'] === null ? null : self::text($data['error'], '/\A[A-Za-z_][A-Za-z0-9_\\\\]{0,254}\z/D'),
            $data['message'] === null ? null : self::text($data['message'], '/\A[A-Za-z0-9._:-]{1,128}\z/D'),
            $skipped,
            self::bool($data['skipped_capped']),
            $skippedFrom,
        );
    }

    private static function text(mixed $value, string $pattern): string
    {
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new StoreException('A stored execution record has an invalid field.');
        }

        return $value;
    }

    private static function int(mixed $value): int
    {
        if (!is_int($value)) {
            throw new StoreException('A stored execution record has an invalid field.');
        }

        return $value;
    }

    private static function bool(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new StoreException('A stored execution record has an invalid field.');
        }

        return $value;
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function fromJson(string $json): self
    {
        if (strlen($json) > 8_192) {
            throw new StoreException('A stored execution record is too large.');
        }
        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new StoreException('A stored execution record is not valid JSON.');
        }
        if (!is_array($data)) {
            throw new StoreException('A stored execution record has an invalid shape.');
        }

        return self::fromArray($data);
    }
}
