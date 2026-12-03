<?php declare(strict_types=1);

/**
 * `assertMicroRuntime` refuses a runtime carrying another release of a pinned
 * PIE extension than the recipe pins.
 *
 * The bundled PHP is the probe: a CLI binary that runs the payload as its
 * script and carries ext-parallel, the PIE extension the micro recipe pins. The
 * case skips (exit 2) where that runtime is not prepared, rather than faking a
 * binary.
 */

$root = __DIR__;
while (! \is_file($root . '/packaging/runtimes.php') && \dirname($root) !== $root) {
    $root = \dirname($root);
}
require $root . '/packaging/runtimes.php';

use function Moggi\Dist\assertMicroRuntime;
use function Moggi\Dist\preparedRuntimeDir;
use function Moggi\Dist\runProcess;

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) {
        throw new \RuntimeException($message);
    }
};

$target = 'linux-x86_64';
if (\PHP_OS_FAMILY !== 'Linux'
    || ! \in_array(\strtolower(\php_uname('m')), ['x86_64', 'amd64', 'x64'], true)) {
    \fwrite(STDERR, "micro runtime pin tests need the {$target} bundled PHP runtime\n");
    exit(2);
}

$dir = preparedRuntimeDir('php', $target);
$binary = $dir . '/bin/php';
if (! \is_file($binary)) {
    \fwrite(STDERR, "micro runtime pin tests need a prepared bundled PHP runtime at {$binary}\n");
    exit(2);
}

// The bundled PHP finds its extensions and shared libraries through its own
// directory, the way an installation does.
\putenv('PHPRC=' . $dir);
\putenv('PHP_INI_SCAN_DIR=');
if (\is_dir($dir . '/lib')) {
    $existing = (string) \getenv('LD_LIBRARY_PATH');
    \putenv('LD_LIBRARY_PATH=' . $dir . '/lib' . ($existing === '' ? '' : ':' . $existing));
}

[$code, $stdout, $stderr] = runProcess([$binary, '-r', 'echo (string) phpversion("parallel");']);
$carried = \trim($stdout);
if ($code !== 0 || $carried === '' || $carried === 'false') {
    \fwrite(
        STDERR,
        'the bundled PHP must load ext-parallel to be the probe: ' . \trim($stdout . ' ' . $stderr) . "\n",
    );
    exit(2);
}

assertMicroRuntime($binary, $target, ['parallel'], ['parallel' => $carried]);

// A release the bundled runtime does not carry.
$stale = '0.0.0';$refusal = null;
try {
    assertMicroRuntime($binary, $target, ['parallel'], ['parallel' => $stale]);
} catch (\RuntimeException $error) {
    $refusal = $error->getMessage();
}

$assert($refusal !== null, 'a runtime carrying another release than the pin must be refused');
$assert(
    \str_contains((string) $refusal, "carries parallel {$carried}")
        && \str_contains((string) $refusal, "pins {$stale}")
        && \str_contains((string) $refusal, $target),
    'the refusal must name the carried release, the pin and the target: ' . $refusal,
);

\fwrite(STDOUT, "micro runtime extension pin: {$checks} checks passed\n");
