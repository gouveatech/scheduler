<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use Closure;

/**
 * Cooperative stop for scheduler:work and long tasks: the first request wins and nothing is interrupted. An
 * optional source is polled on every check, for example a stop file written by another process.
 */
final class StopToken
{
    private ?string $reason = null;

    /** @param (Closure(): bool)|null $source returns true when an external stop was requested */
    public function __construct(private readonly ?Closure $source = null, private readonly string $sourceReason = 'external_stop')
    {
    }

    /** A token that stops as soon as a file exists at $path. Only its existence is tested; it is never read. */
    public static function withStopFile(string $path): self
    {
        return new self(static function () use ($path): bool {
            clearstatcache(true, $path);

            return is_file($path);
        }, 'stop_file');
    }

    public function request(string $reason = 'stop_requested'): void
    {
        $this->reason ??= $reason;
    }

    /** @phpstan-impure polls the external source, whose answer changes over time */
    public function isRequested(): bool
    {
        if ($this->reason === null && $this->source !== null && ($this->source)()) {
            $this->reason = $this->sourceReason;
        }

        return $this->reason !== null;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }
}
