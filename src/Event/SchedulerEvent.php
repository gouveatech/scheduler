<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Event;

use DateTimeImmutable;
use DateTimeInterface;
use GouveaTech\Scheduler\Execution\ExecutionRecord;

/**
 * A structured scheduler event. It carries identifiers, instants, counts and exception classes only: never
 * payloads, exception messages, lock tokens, DSNs or credentials.
 */
final class SchedulerEvent
{
    public function __construct(
        public readonly SchedulerEventType $type,
        public readonly DateTimeImmutable $at,
        public readonly string $runnerId,
        public readonly ?string $unitKey = null,
        public readonly ?string $taskId = null,
        public readonly ?string $tenantKey = null,
        public readonly ?DateTimeImmutable $occurrence = null,
        public readonly ?int $durationMilliseconds = null,
        public readonly ?string $errorClass = null,
        public readonly ?string $messageId = null,
        public readonly int $count = 0,
        public readonly bool $manual = false,
        public readonly ?string $reason = null,
    ) {
    }

    public static function fromRecord(SchedulerEventType $type, ExecutionRecord $record, DateTimeImmutable $at): self
    {
        return new self(
            $type,
            $at,
            $record->runnerId,
            $record->unitKey,
            $record->taskId,
            $record->tenantKey,
            $record->occurrence,
            $record->durationMilliseconds(),
            $record->errorClass,
            $record->messageId,
            $record->skippedCount,
            $record->manual,
        );
    }

    /** @return array<string, int|string|bool|null> safe for logs and event payloads */
    public function toArray(): array
    {
        return [
            'event' => $this->type->value,
            'at' => $this->at->format(DateTimeInterface::RFC3339_EXTENDED),
            'runner' => $this->runnerId,
            'unit' => $this->unitKey,
            'task' => $this->taskId,
            'tenant' => $this->tenantKey,
            'occurrence' => $this->occurrence?->format(DateTimeInterface::RFC3339),
            'duration_ms' => $this->durationMilliseconds,
            'error_class' => $this->errorClass,
            'message_id' => $this->messageId,
            'count' => $this->count,
            'manual' => $this->manual,
            'reason' => $this->reason,
        ];
    }
}
