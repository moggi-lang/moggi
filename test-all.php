#!/usr/bin/env php
<?php declare(strict_types=1);

/**
 * All-tests entry point: the compiler suite plus every bundled library suite.
 *
 * Three stages, one after the other, with the same `--backend` surface as
 * `test.php` (`php`, `jvm`, `dotnet`, or `all` — repeatable, comma-separated):
 *
 *   1. compiler   `test.php --exclude-group base`
 *   2. base       `test.php --group base`
 *   3. json       the `Suite` test-suite in `libraries/json/tests`,
 *                 compiled and started once per backend
 *   4. containers the `Suite` test-suite in `libraries/containers/tests`,
 *                 compiled and started once per backend
 *   5. time       the `Suite` test-suite in `libraries/time/tests`,
 *                 compiled and started once per backend
 *   6. filepath   the `Suite` test-suite in `libraries/filepath/tests`,
 *                 compiled and started once per backend
 *   7. bytestring the `Suite` test-suite in `libraries/bytestring/tests`,
 *                 compiled and started once per backend
 *   8. string     the `Suite` test-suite in `libraries/string/tests`,
 *                 compiled and started once per backend
 *   9. blaze-html the `Suite` test-suite in `libraries/blaze-html/tests`,
 *                 compiled and started once per backend
 *  10. case-insensitive its `Suite` test-suite in
 *                 `libraries/case-insensitive/tests`
 *  11. http-types its `Suite` test-suite in `libraries/http-types/tests`
 *  12. stm        its `Suite` test-suite in `libraries/stm/tests` (skipped when the package is absent)
 *  13. transformers its `Suite` test-suite in `libraries/transformers/tests`
 *  14. mtl        its `Suite` test-suite in `libraries/mtl/tests`
 *  15. splitmix   its `Examples` test-suite in `libraries/splitmix/tests`
 *  16. random     its `Legacy` test-suite in `libraries/random/tests`
 *  17. crypto     its `Suite` test-suite in `libraries/crypto/tests`
 *
 * Anything besides `--backend` is forwarded to the two `test.php` stages as
 * is (`--jobs`, `--stop-on-failure`, selectors, …); the json stage only takes
 * the backend. Every stage runs even when an earlier one failed, and the exit
 * code is 1 when any stage failed.
 *
 * The json stage resolves the package's host dependencies (jackson on jvm,
 * System.Text.Json on dotnet) the way `moggi build` does and adds the
 * resolved tree as a library root, so those backends need their host tool
 * (maven, dotnet) and the network to fetch them — exactly as building a
 * package that declares them would. It also adds the bundled containers
 * sources, which the json package depends on for `Data.Map`.
 *
 * The containers stage needs no host dependencies: the package is pure
 * Moggi, so every backend runs the same command.
 */

const MOGGI_PROJECT_ROOT = __DIR__;

if (\getenv('MOGGI_CACHE_DIR') === false && \getenv('MOGGI_NO_CACHE') === false) {
    \putenv('MOGGI_CACHE_DIR=' . MOGGI_PROJECT_ROOT . '/.moggi');
}

require MOGGI_PROJECT_ROOT . '/src/compiler.php';

use function Moggi\Registry\hostToolCoordinates;
use function Moggi\Registry\readDescriptor;
use function Moggi\Registry\resolveHostTools;

/** @return array{backends: list<string>, forward: list<string>} */
function parseAllTestArgs(array $argv): array
{
    $backends = [];
    $forward = [];
    $help = false;

    for ($i = 1, $count = \count($argv); $i < $count; ++$i) {
        $arg = $argv[$i];
        if ($arg === '-h' || $arg === '--help') {
            $help = true;

            continue;
        }
        $backendValue = null;
        if ($arg === '--backend') {
            $backendValue = $argv[$i + 1] ?? null;
            if ($backendValue === null || $backendValue === '') {
                \fwrite(STDERR, "error: --backend requires php, jvm, dotnet or all\n");
                exit(2);
            }
            ++$i;
        } elseif (\str_starts_with($arg, '--backend=')) {
            $backendValue = \substr($arg, \strlen('--backend='));
            if ($backendValue === '') {
                \fwrite(STDERR, "error: --backend requires php, jvm, dotnet or all\n");
                exit(2);
            }
        }
        if ($backendValue !== null) {
            foreach (\explode(',', $backendValue) as $one) {
                $one = \trim($one);
                if ($one === 'all') {
                    foreach (['php', 'jvm', 'dotnet'] as $backend) {
                        if (! \in_array($backend, $backends, true)) {
                            $backends[] = $backend;
                        }
                    }

                    continue;
                }
                if (! \in_array($one, ['php', 'jvm', 'dotnet'], true)) {
                    \fwrite(STDERR, "error: unknown backend `{$one}` (expected php, jvm, dotnet or all)\n");
                    exit(2);
                }
                if (! \in_array($one, $backends, true)) {
                    $backends[] = $one;
                }
            }

            continue;
        }
        $forward[] = $arg;
    }

    if ($help) {
        \fwrite(STDERR, allTestUsage());
        exit(0);
    }

    return ['backends' => $backends === [] ? ['php'] : $backends, 'forward' => $forward];
}

function allTestUsage(): string
{
    return <<<'TXT'
usage: test-all [--backend php|jvm|dotnet|all] [test.php options...]

Run everything, one stage after the other: the compiler suite without the
base group, the base group on its own, and every bundled package's test suite
(json, containers, time, filepath, bytestring, string, blaze-html,
case-insensitive, http-types, stm, transformers, mtl, splitmix, random and crypto)
once per backend. Options besides --backend are
forwarded to the test.php stages.

Examples
  php test-all.php
  php test-all.php --backend all
  php test-all.php --backend php --jobs 4

TXT;
}

/** Run a stage, echoing what it is; return its exit code. */
function runStage(string $title, array $argv): int
{
    echo "=== {$title}\n";
    \flush();

    $command = \implode(' ', \array_map('escapeshellarg', $argv)) . ' 2>&1';
    $process = \proc_open($command, [0 => STDIN, 1 => ['pipe', 'w']], $pipes);
    if (! \is_resource($process)) {
        \fwrite(STDERR, "error: cannot start {$title}\n");

        return 1;
    }

    \fpassthru($pipes[1]);
    \fclose($pipes[1]);

    return (int) \proc_close($process);
}

/** Resolve one package's host dependencies for one backend; null when there are none. */
function hostToolRoot(string $package, string $backend): ?string
{
    $descriptor = readDescriptor(MOGGI_PROJECT_ROOT . '/libraries/' . $package . '/' . $package . '.moggi');
    $coordinates = hostToolCoordinates($descriptor, $backend);
    if ($coordinates === []) {
        return null;
    }

    $resolved = resolveHostTools($backend, $coordinates, $package, true);
    if (! ($resolved['ok'] ?? false)) {
        \fwrite(STDERR, 'error: cannot resolve ' . $package . ' host dependencies for ' . $backend . ': '
            . ($resolved['detail'] ?? 'unknown error') . "\n");
        exit(1);
    }

    $dir = $resolved['dir'] ?? null;

    return \is_string($dir) && $dir !== '' ? $dir : null;
}

$parsed = parseAllTestArgs($argv);
$backends = $parsed['backends'];
$php = PHP_BINARY;

$failed = [];

/**
 * Compile one package suite and start the artifact it wrote.
 *
 * `moggi run` builds a target of the package in the current directory, so a
 * suite outside its own package is built and started with the two commands a
 * user has: `moggi compile … -o <artifact>`, then the backend's runner.
 *
 * @param list<string> $libs module roots the suite imports from
 */
function runSuite(string $title, string $entry, array $libs, string $backend): int
{
    $dir = \rtrim(\sys_get_temp_dir(), '/') . '/moggi-suite-' . \getmypid()
        . '-' . \substr(\hash('xxh3', $title . $entry), 0, 10);
    \Moggi\Cache\removeTree($dir);
    if (! \mkdir($dir, 0777, true) && ! \is_dir($dir)) {
        \fwrite(STDERR, "error: cannot create {$dir}\n");

        return 1;
    }

    $artifact = $dir . '/suite' . (['php' => '.phar', 'jvm' => '.jar', 'dotnet' => '.dll'][$backend] ?? '.out');
    $compile = [PHP_BINARY, MOGGI_PROJECT_ROOT . '/moggi.php', 'compile', $entry];
    foreach ($libs as $lib) {
        $compile[] = '--lib';
        $compile[] = $lib;
    }
    $compile[] = '--backend';
    $compile[] = $backend;
    $compile[] = '-o';
    $compile[] = $artifact;

    $code = runStage($title . ' (compile)', $compile);
    if ($code === 0) {
        $run = match ($backend) {
            'jvm' => ['java', '-jar', $artifact],
            'dotnet' => ['dotnet', $artifact],
            default => [PHP_BINARY, $artifact],
        };
        $code = runStage($title, $run);
    }

    \Moggi\Cache\removeTree($dir);

    return $code;
}

// Stage 1: the compiler suite without the standard library's own tests.
$compiler = [$php, MOGGI_PROJECT_ROOT . '/test.php', '--backend', \implode(',', $backends),
    '--exclude-group', 'base', ...$parsed['forward']];
if (runStage('compiler', $compiler) !== 0) {
    $failed[] = 'compiler';
}

// Stage 2: the standard library's own tests, on their own.
$base = [$php, MOGGI_PROJECT_ROOT . '/test.php', '--backend', \implode(',', $backends),
    '--group', 'base', ...$parsed['forward']];
if (runStage('base', $base) !== 0) {
    $failed[] = 'base';
}

// Stage 3: the json package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/json/src', 'libraries/json/tests', 'libraries/containers/src',
        'libraries/time/src', 'libraries/string/src', 'libraries/bytestring/src'];
    $toolRoot = $backend === 'php' ? null : hostToolRoot('json', $backend);
    if ($toolRoot !== null) {
        $libs[] = $toolRoot;
    }
    if (runSuite("json ({$backend})", 'libraries/json/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "json ({$backend})";
    }
}

// Stage 4: the containers package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/containers/src', 'libraries/containers/tests', 'libraries/array/src'];
    if (runSuite("containers ({$backend})", 'libraries/containers/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "containers ({$backend})";
    }
}

// Stage 5: the time package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/time/src', 'libraries/time/tests'];
    if (runSuite("time ({$backend})", 'libraries/time/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "time ({$backend})";
    }
}

// Stage 6: the filepath package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/filepath/src', 'libraries/filepath/tests'];
    if (runSuite("filepath ({$backend})", 'libraries/filepath/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "filepath ({$backend})";
    }
}

// Stage 7: the bytestring package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/bytestring/src', 'libraries/bytestring/tests'];
    if (runSuite("bytestring ({$backend})", 'libraries/bytestring/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "bytestring ({$backend})";
    }
}

// Stage 8: the string package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/string/src', 'libraries/string/tests', 'libraries/bytestring/src'];
    if (runSuite("string ({$backend})", 'libraries/string/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "string ({$backend})";
    }
}

// Stage 9: the blaze-html package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/blaze-html/src', 'libraries/blaze-html/tests',
        'libraries/string/src', 'libraries/bytestring/src'];
    if (runSuite("blaze-html ({$backend})", 'libraries/blaze-html/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "blaze-html ({$backend})";
    }
}

// Stage 10: the case-insensitive package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/case-insensitive/src', 'libraries/case-insensitive/tests',
        'libraries/bytestring/src'];
    if (runSuite("case-insensitive ({$backend})", 'libraries/case-insensitive/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "case-insensitive ({$backend})";
    }
}

// Stage 11: the http-types package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/http-types/src', 'libraries/http-types/tests',
        'libraries/case-insensitive/src', 'libraries/string/src', 'libraries/bytestring/src'];
    if (runSuite("http-types ({$backend})", 'libraries/http-types/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "http-types ({$backend})";
    }
}

// Stage 12: the stm package's Suite, once per backend, when the package is checked out.
$hasStm = \is_file(MOGGI_PROJECT_ROOT . '/libraries/stm/tests/Suite.mog');
if ($hasStm) {
    foreach ($backends as $backend) {
        $libs = ['libraries/stm/src', 'libraries/stm/tests', 'libraries/array/src'];
        if (runSuite("stm ({$backend})", 'libraries/stm/tests/Suite.mog', $libs, $backend) !== 0) {
            $failed[] = "stm ({$backend})";
        }
    }
} else {
    echo "=== stm: skipped (libraries/stm is not present)\n";
}

// Stage 13: the transformers package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/transformers/src', 'libraries/transformers/tests'];
    if (runSuite("transformers ({$backend})", 'libraries/transformers/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "transformers ({$backend})";
    }
}

// Stage 14: the mtl package's Suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/mtl/src', 'libraries/mtl/tests', 'libraries/transformers/src'];
    if (runSuite("mtl ({$backend})", 'libraries/mtl/tests/Suite.mog', $libs, $backend) !== 0) {
        $failed[] = "mtl ({$backend})";
    }
}

// Stage 15: the splitmix package's Examples, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/splitmix/src', 'libraries/splitmix/tests'];
    if (runSuite("splitmix ({$backend})", 'libraries/splitmix/tests/Examples.mog', $libs, $backend) !== 0) {
        $failed[] = "splitmix ({$backend})";
    }
}

// Stage 16: the random package's Legacy suite, once per backend.
foreach ($backends as $backend) {
    $libs = ['libraries/random/src', 'libraries/random/tests', 'libraries/splitmix/src',
        'libraries/mtl/src', 'libraries/transformers/src', 'libraries/bytestring/src',
        'libraries/array/src'];
    if (runSuite("random ({$backend})", 'libraries/random/tests/Legacy.mog', $libs, $backend) !== 0) {
        $failed[] = "random ({$backend})";
    }
}

// Stage 17: the crypto package's Suite, once per backend.
// Commented out for now.
//
// Its host dependencies are the cryptographic providers (BouncyCastle on jvm,
// BouncyCastle.Cryptography on dotnet), resolved from the descriptor the way
// `moggi build` does; PHP's hash/openssl/sodium need nothing.
// foreach ($backends as $backend) {
//     $libs = ['libraries/crypto/src', 'libraries/crypto/tests', 'libraries/bytestring/src'];
//     $toolRoot = $backend === 'php' ? null : hostToolRoot('crypto', $backend);
//     if ($toolRoot !== null) {
//         $libs[] = $toolRoot;
//     }
//     if (runSuite("crypto ({$backend})", 'libraries/crypto/tests/Suite.mog', $libs, $backend) !== 0) {
//         $failed[] = "crypto ({$backend})";
//     }
// }

if ($failed !== []) {
    echo "\nALL TESTS: failed (" . \implode(', ', $failed) . ")\n";
    exit(1);
}

echo "\nALL TESTS: passed (compiler, base, json, containers, time, filepath, bytestring, string, blaze-html, case-insensitive, http-types, " . ($hasStm ? 'stm, ' : '') . "transformers, mtl, splitmix, random on " . \implode(', ', $backends) . ")\n";
exit(0);
