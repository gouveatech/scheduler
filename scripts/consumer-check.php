<?php

declare(strict_types=1);

/**
 * Installs the package as a consumer would: archives the committed HEAD with `git archive` (what GitHub serves
 * as the dist ZIP of a tag, honouring export-ignore), installs it in a temporary project with stable Packagist
 * dependencies only, checks the distributed file set and the minimal dependency set, runs a real scheduler smoke
 * test (SQLite state, file locks, the console commands) with the standard and the authoritative class-map
 * autoloader, then adds the optional integrations, loads them and runs the example.
 * Commit first: uncommitted changes are not part of the archive.
 * Usage: php scripts/consumer-check.php (Adapted from gouveatech/workers scripts/consumer-check.php.)
 */

$root = dirname(__DIR__);
$version = '0.1.0';
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-scheduler-consumer-' . bin2hex(random_bytes(4));
if (!mkdir($work . DIRECTORY_SEPARATOR . 'app', 0700, true)) {
    fwrite(STDERR, "Could not create the consumer directory.\n");
    exit(2);
}

/**
 * @param list<string> $command
 * @return array{int, string}
 */
function runCommand(array $command, string $cwd): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        fwrite(STDERR, 'Could not start: ' . $command[0] . "\n");
        exit(2);
    }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out];
}

function failCheck(string $message, string $output = ''): never
{
    fwrite(STDERR, $message . "\n" . $output . "\n");
    exit(1);
}

function composerBinary(): string
{
    $names = PHP_OS_FAMILY === 'Windows' ? ['composer.bat', 'composer.cmd', 'composer.exe'] : ['composer'];
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        foreach ($names as $name) {
            $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
            if ($directory !== '' && is_file($candidate)) {
                return $candidate;
            }
        }
    }
    failCheck('Composer was not found on PATH.');
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeTree($path . DIRECTORY_SEPARATOR . $entry);
        }
    }
    @rmdir($path);
}

$composer = composerBinary();
$zip = $work . DIRECTORY_SEPARATOR . 'scheduler.zip';
[$code, $out] = runCommand(['git', 'archive', '--format=zip', '--prefix=scheduler/', '--output=' . $zip, 'HEAD'], $root);
if ($code !== 0 || !is_file($zip)) {
    failCheck('git archive failed', $out);
}

$metadata = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($metadata) || !is_array($metadata['require'] ?? null) || !is_array($metadata['autoload'] ?? null) || !is_string($metadata['name'] ?? null)) {
    failCheck('composer.json lacks name, require or autoload');
}
$consumer = [
    'name' => 'consumer/scheduler-check',
    'description' => 'Temporary consumer check for the GouveaTech Scheduler archive.',
    'license' => 'MIT',
    'repositories' => [
        ['type' => 'package', 'package' => [
            'name' => $metadata['name'],
            'version' => $version,
            'dist' => ['type' => 'zip', 'url' => $zip],
            'require' => $metadata['require'],
            'autoload' => $metadata['autoload'],
        ]],
    ],
    'require' => [$metadata['name'] => $version],
    'minimum-stability' => 'stable',
    'prefer-stable' => true,
    'config' => ['allow-plugins' => false],
];
file_put_contents($work . '/app/composer.json', json_encode($consumer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
foreach ([
    'install' => [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist'],
    'validate' => [$composer, 'validate', '--strict'],
    'audit' => [$composer, 'audit', '--locked', '--no-interaction'],
] as $step => $command) {
    [$code, $out] = runCommand($command, $work . '/app');
    if ($code !== 0) {
        failCheck('consumer ' . $step . ' failed', $out);
    }
    echo 'ok  composer ', $step, PHP_EOL;
}

$installed = $work . '/app/vendor/gouveatech/scheduler';
foreach (['src/Scheduler.php', 'src/Schedule.php', 'src/Cron/CronExpression.php', 'src/Store/PdoSchedulerStore.php',
    'src/Integration/Console/SchedulerCommands.php', 'examples/demo.php', 'examples/console.php', 'README.md', 'LICENSE',
    'SECURITY.md', 'CHANGELOG.md', 'CONTRIBUTING.md', 'docs/ARCHITECTURE.md', 'docs/THREAT-MODEL.md', 'docs/ai/README.md',
    'llms.txt', 'composer.json'] as $expected) {
    if (!is_file($installed . '/' . $expected)) {
        failCheck('missing from the distributed package: ' . $expected);
    }
}
foreach (['tests', 'scripts', '.github', '.gt-agentes', 'composer.lock', 'phpunit.xml.dist', 'phpunit.integration.xml.dist',
    'phpstan.neon.dist', 'docs/mission', 'vendor', '.gtaudit-policy.json'] as $unexpected) {
    if (file_exists($installed . '/' . $unexpected)) {
        failCheck('must not be distributed: ' . $unexpected);
    }
}
echo "ok  distributed file set\n";

$lock = json_decode((string) file_get_contents($work . '/app/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$names = [];
foreach (is_array($lock) && is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $package) {
    if (is_array($package) && is_string($package['name'] ?? null)) {
        $names[] = $package['name'];
    }
}
sort($names);
$expectedNames = ['gouveatech/cache', 'gouveatech/console', 'gouveatech/core', 'gouveatech/scheduler', 'psr/cache', 'psr/container', 'psr/simple-cache'];
if ($names !== $expectedNames) {
    failCheck('unexpected dependency set: ' . implode(', ', $names));
}
echo "ok  minimal dependencies: ", implode(', ', $names), PHP_EOL;

$smoke = <<<'PHP'
<?php
declare(strict_types=1);
require __DIR__ . '/vendor/autoload.php';
use Composer\InstalledVersions;
use GouveaTech\Cache\Lock\{FileLockBackend, LockManager};
use GouveaTech\Console\{Application, BufferedOutput, CommandRegistry};
use GouveaTech\Scheduler\Clock\ManualClock;
use GouveaTech\Scheduler\Execution\{TaskRunner, TaskStatus};
use GouveaTech\Scheduler\Integration\Console\SchedulerCommands;
use GouveaTech\Scheduler\Lock\CacheLockProvider;
use GouveaTech\Scheduler\Store\PdoSchedulerStore;
use GouveaTech\Scheduler\{Schedule, Scheduler};
$dir = sys_get_temp_dir() . '/gts-consumer-' . bin2hex(random_bytes(4));
mkdir($dir, 0700, true);
$runs = 0;
$schedule = new Schedule('America/Sao_Paulo');
$schedule->call('consumer.tick', static function () use (&$runs): void { $runs++; })->everyMinute();
$schedule->call('consumer.cron', static function (): void {})->cron('0 3 * * 1-5');
$clock = new ManualClock('2026-03-02T12:00:30Z');
$build = static function () use ($schedule, $dir, $clock): Scheduler {
    $store = new PdoSchedulerStore(static fn (): PDO => new PDO('sqlite:' . $dir . '/state.sqlite'), initializeSchema: true);
    return new Scheduler($schedule->registry(), $store, $store, new CacheLockProvider(new LockManager(new FileLockBackend($dir . '/locks'))), new TaskRunner(), clock: $clock);
};
$scheduler = $build();
$first = $scheduler->runDue()->records;
$clock->advance(120);
$second = $build()->runDue()->records;
$again = $build()->runDue()->records;
$registry = new CommandRegistry();
SchedulerCommands::register($registry, $build);
$output = new BufferedOutput();
$exit = (new Application($registry->freeze(), '0.1.0'))->runArguments(['scheduler:next', '--task=consumer.cron', '--count=2'], $output);
$text = implode("\n", array_map(static fn (array $m): string => (string) ($m['text'] ?? ''), $output->messages()));
unset($scheduler);
$remove = static function (string $path) use (&$remove): void { if (is_dir($path)) { foreach (scandir($path) ?: [] as $e) { if ($e !== '.' && $e !== '..') { $remove($path . '/' . $e); } } @rmdir($path); } else { @unlink($path); } };
$remove($dir);
$checks = [
    'first tick runs the due minute' => count($first) === 1 && $first[0]->status === TaskStatus::SUCCEEDED,
    'state persists across instances' => count($second) === 2 && $again === [] && $runs === 3,
    'console next' => $exit === 0 && str_contains($text, '2026-03-03'),
    'optional integrations absent' => !InstalledVersions::isInstalled('gouveatech/queues') && !InstalledVersions::isInstalled('gouveatech/logging') && !InstalledVersions::isInstalled('gouveatech/events') && !InstalledVersions::isInstalled('gouveatech/multitenant'),
];
foreach ($checks as $name => $ok) { echo ($ok ? 'ok  ' : 'FAIL ') . $name . PHP_EOL; }
exit(in_array(false, $checks, true) ? 1 : 0);
PHP;
file_put_contents($work . '/app/smoke.php', $smoke);

$autoloads = static function (string $label, array $scripts) use ($work, $composer): void {
    foreach (['standard' => ['dump-autoload'], 'authoritative class-map' => ['dump-autoload', '--classmap-authoritative']] as $kind => $arguments) {
        [$code, $out] = runCommand(array_merge([$composer], $arguments, ['--no-interaction']), $work . '/app');
        if ($code !== 0) {
            failCheck($kind . ' autoload dump failed', $out);
        }
        foreach ($scripts as $script) {
            [$code, $out] = runCommand([PHP_BINARY, $script], $work . '/app');
            echo $out;
            if ($code !== 0) {
                failCheck($label . ' with ' . $kind . ' autoload: ' . basename($script) . ' failed from the installed package');
            }
        }
        echo 'ok  ', $label, ' with ', $kind, ' autoload', PHP_EOL;
    }
};
$autoloads('minimal consumer', [$work . '/app/smoke.php']);

[$code, $out] = runCommand([$composer, 'require', 'gouveatech/queues:^0.1.0', 'gouveatech/logging:^0.1.0', 'gouveatech/events:^0.1.0',
    'gouveatech/multitenant:^0.1.0', 'psr/log:^3.0', 'psr/event-dispatcher:^1.0', '--with-all-dependencies', '--no-interaction', '--no-progress', '--prefer-dist'], $work . '/app');
if ($code !== 0) {
    failCheck('optional integrations install failed', $out);
}
[$code, $out] = runCommand([$composer, 'audit', '--locked', '--no-interaction'], $work . '/app');
if ($code !== 0) {
    failCheck('consumer audit failed after the optional integrations', $out);
}
$integrations = <<<'PHP'
<?php
declare(strict_types=1);
require __DIR__ . '/vendor/autoload.php';
$classes = [
    \GouveaTech\Scheduler\Integration\Queues\QueueTaskDispatcher::class,
    \GouveaTech\Scheduler\Integration\Logging\LoggerObserver::class,
    \GouveaTech\Scheduler\Integration\Events\EventDispatcherObserver::class,
    \GouveaTech\Scheduler\Integration\Multitenant\TenantContextMiddleware::class,
    \GouveaTech\Scheduler\Integration\Multitenant\TenantScopeGuard::class,
    \GouveaTech\Scheduler\Integration\Core\CoreScopeMiddleware::class,
    \GouveaTech\Scheduler\Integration\Core\CoreScopeGuard::class,
    \GouveaTech\Scheduler\Integration\Core\ContainerTaskHandlerResolver::class,
];
$missing = array_filter($classes, static fn (string $class): bool => !class_exists($class));
echo $missing === [] ? "ok  integrations load\n" : 'FAIL missing: ' . implode(', ', $missing) . "\n";
exit($missing === [] ? 0 : 1);
PHP;
file_put_contents($work . '/app/integrations.php', $integrations);
$autoloads('integrations and example', [$work . '/app/integrations.php', $installed . '/examples/demo.php']);

removeTree($work);
echo "consumer check passed\n";
