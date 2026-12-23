<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Support;

use RuntimeException;

/** Real child processes of tests/Support/scheduler_app.php, with output in files so waits have deadlines everywhere. */
final class Processes
{
    /** @return non-empty-list<string> */
    public static function phpCommand(): array
    {
        $command = [PHP_BINARY];
        $directory = ini_get('extension_dir');
        if (is_string($directory) && $directory !== '') {
            $command[] = '-d';
            $command[] = 'extension_dir=' . $directory;
        }

        return $command;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     *
     * @return array{process: resource, pid: int, out: string, err: string}
     */
    public static function start(array $arguments, array $environment, string $directory): array
    {
        $out = $directory . DIRECTORY_SEPARATOR . 'out-' . bin2hex(random_bytes(4)) . '.txt';
        $err = $directory . DIRECTORY_SEPARATOR . 'err-' . bin2hex(random_bytes(4)) . '.txt';
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $command = array_merge(self::phpCommand(), [__DIR__ . DIRECTORY_SEPARATOR . 'scheduler_app.php'], $arguments);
        $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes,
            dirname(__DIR__, 2), $environment + getenv(), ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start a scheduler process.');
        }

        return ['process' => $process, 'pid' => proc_get_status($process)['pid'], 'out' => $out, 'err' => $err];
    }

    /** @param array{process: resource, pid: int, out: string, err: string} $child */
    public static function wait(array $child, float $seconds): int
    {
        $deadline = microtime(true) + $seconds;
        while (true) {
            $status = proc_get_status($child['process']);
            if (!$status['running']) {
                proc_close($child['process']);

                return $status['exitcode'];
            }
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                throw new RuntimeException('A scheduler process did not exit within ' . $seconds . ' s: ' . self::read($child['err']));
            }
            usleep(20_000);
        }
    }

    /**
     * Kill at once: SIGKILL on POSIX, TerminateProcess on Windows. Nothing in the process runs afterwards.
     *
     * @param array{process: resource, pid: int, out: string, err: string} $child
     */
    public static function kill(array $child): void
    {
        proc_terminate($child['process'], 9);
        self::wait($child, 10.0);
    }

    public static function waitUntil(\Closure $condition, float $seconds, string $description): void
    {
        $deadline = microtime(true) + $seconds;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timed out waiting for ' . $description . '.');
            }
            usleep(20_000);
        }
    }

    public static function read(string $file): string
    {
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return '';
        }
        // Writers append under LOCK_EX; on Windows an unlocked read of a locked file fails, so read under LOCK_SH.
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return '';
        }
        try {
            flock($handle, LOCK_SH);
            $content = stream_get_contents($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        return is_string($content) ? $content : '';
    }

    /** @return list<array<mixed>> */
    public static function log(string $file): array
    {
        $entries = [];
        foreach (explode("\n", trim(self::read($file))) as $line) {
            $entry = $line === '' ? null : json_decode($line, true);
            if (is_array($entry)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /** @return list<array<mixed>> */
    public static function events(string $file, string $event): array
    {
        return array_values(array_filter(self::log($file), static fn (array $entry): bool => ($entry['event'] ?? null) === $event));
    }
}
