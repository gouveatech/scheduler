<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Execution;

use Throwable;

/**
 * The outcome of one execution as the runner saw it. A failure keeps only the exception class: exception messages
 * can carry payload values or credentials, so they are never stored, logged or emitted by the scheduler.
 */
final class TaskResult
{
    private function __construct(
        public readonly TaskStatus $status,
        public readonly ?string $errorClass = null,
        public readonly ?string $messageId = null,
        public readonly bool $duplicate = false,
        public readonly bool $isolationBreach = false,
    ) {
    }

    public static function succeeded(): self
    {
        return new self(TaskStatus::SUCCEEDED);
    }

    public static function failed(Throwable|string $error, bool $isolationBreach = false): self
    {
        return new self(TaskStatus::FAILED, is_string($error) ? $error : $error::class, null, false, $isolationBreach);
    }

    /** The task was handed to a queue; $duplicate is true when the queue had already accepted the same key. */
    public static function dispatched(string $messageId, bool $duplicate = false): self
    {
        if (preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $messageId) !== 1) {
            return self::failed(\UnexpectedValueException::class);
        }

        return new self(TaskStatus::DISPATCHED, null, $messageId, $duplicate);
    }

    public function withIsolationBreach(): self
    {
        return new self(TaskStatus::FAILED, $this->errorClass ?? \GouveaTech\Scheduler\Exception\IsolationBreachException::class, $this->messageId, $this->duplicate, true);
    }
}
