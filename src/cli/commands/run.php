<?php declare(strict_types=1);

namespace Moggi\CLI\Commands;

use Moggi\Modules;

use function Moggi\Cache\adoptWorkspaceCacheDir;
use function Moggi\CLI\parseBackendValue;
use function Moggi\CLI\printUsage;
use function Moggi\Registry\findDescriptor;
use function Moggi\Registry\hostToolArtifactRoot;
use function Moggi\Registry\hostToolCoordinates;
use function Moggi\Registry\libraryRoots;
use function Moggi\Registry\readDescriptor;
use function Moggi\Registry\resolveHostTools;

/**
 * `moggi run` — run a target the package declares, `cabal run` style.
 *
 * The package is the one in the current directory: `cd libraries/bytestring &&
 * moggi run testsuite` builds `[test-suite]` and its entry module out of `src`
 * and `tests`, with the dependencies this checkout holds beside it, and runs
 * the result. `TARGET` names a block of the descriptor (`testsuite`, an
 * `[executable.NAME]`, or the package for an unnamed `[executable]`); with no
 * TARGET the package's only target runs.
 *
 * Compiling a module and running it are two steps, the way `cc` and its output
 * are: `moggi compile src/Main.mog -o out --unpacked` writes the program, and
 * `php out/main.php` (jvm: `java -jar out/moggi-app.jar`, dotnet:
 * `dotnet out/moggi-app.dll`) runs it. `run` itself never takes a source path:
 * a target is a name, and a path is refused with those two steps in the error.
 */
function runUsage(): string
{
    return <<<HELP
    usage:
      moggi run [TARGET] [options] [-- <app args>]

    Build and run a target of the package in the current directory:

      cd libraries/bytestring
      moggi run testsuite

    TARGET names a block of the descriptor — `testsuite` for [test-suite], an
    executable's name for [executable.NAME], the package's own name for an
    unnamed [executable]. With no TARGET the package's only target runs; a
    package with several targets needs the name, and the error lists them.

    Dependencies come from the packages this one sits beside (a sibling
    `<name>/<name>.moggi`), so a checkout of the libraries builds and runs
    without an install; host packages declared under [jvm.maven] /
    [dotnet.nuget] / [php composer] are resolved the way `moggi build` resolves
    them.

    Compiling and running are two steps, as with a C compiler: `moggi compile`
    writes the program and you start it yourself —

      moggi compile src/Main.mog -o out --unpacked
      php out/main.php                     # --backend php
      java -jar out/moggi-app.jar          # --backend jvm
      dotnet out/moggi-app.dll             # --backend dotnet

    `run` takes a target name, never a source path; to compile and run one
    file, use those two commands.

    options:
      --backend B      compile target: php, jvm, dotnet (default: the target's,
                       or php)
      -o PATH          keep the built tree here instead of a temp directory
      --lib PATH       extra module search root. Repeatable.
      --native         build a native executable and run that
      --static         make that executable fully static (Linux only)
      --musl           link that executable against musl libc (Linux only)
      --no-opt         skip optimizations when generating code
      --no-strip       keep bindings unreachable from `main`
      --no-cache       bypass the on-disk compile cache for this run
      -h, --help       show this help
    HELP;
}

/** @param list<string> $argv */
function runRun(array $argv): int
{
    $spec = new CommandSpec('run', runUsage(), [
        ['name' => 'noOpt'],
        ['name' => 'native'],
        ['name' => 'static'],
        ['name' => 'musl'],
        ['name' => 'noStrip'],
        ['name' => 'strip'],
        ['name' => 'noCache'],
        ['name' => 'backend', 'value' => true],
        ['name' => 'lib', 'value' => true, 'repeat' => true],
    ], positionals: 1, passthrough: true);

    if (wantsHelp($argv)) {
        echo commandHelp($spec);

        return 0;
    }

    try {
        $options = parseArgs($argv, $spec);
        requireDirectories($options['lib'], '--lib');
    } catch (\InvalidArgumentException $error) {
        return commandError($spec, $error);
    }

    $positional = $options['positionals'][0] ?? null;

    // A target is a name; a source path is the two-command workflow's job.
    if ($positional !== null && (\is_dir($positional) || \is_file($positional))) {
        \fwrite(
            STDERR,
            "error: `{$positional}` is a path, not a package target — `moggi run` builds a target\n"
            . "of the package in the current directory (`moggi run testsuite`). To compile and\n"
            . "run one input, compile it and start the result:\n"
            . "  moggi compile {$positional} -o out --unpacked\n"
            . "  php out/main.php\n",
        );

        return 1;
    }

    return runPackageTarget($positional, $options);
}

/**
 * `moggi run [TARGET]` — build the package's target and run it.
 *
 * @param ?string $requested the target name, or null to take the default
 * @param array<string, mixed> $options
 */
function runPackageTarget(?string $requested, array $options): int
{
    adoptWorkspaceCacheDir();

    try {
        $descriptorPath = findDescriptor('.');
        $descriptor = readDescriptor($descriptorPath);
        $root = \dirname(\realpath($descriptorPath) ?: $descriptorPath);
        $target = choosePackageTarget($descriptor, $requested, $descriptorPath);

        $entry = findEntryFile($target['block'], $root);
        if ($entry === null) {
            throw new \RuntimeException(
                "cannot find module `{$target['block']['main']}` under "
                . \implode(', ', $target['block']['sourceDirs']),
            );
        }

        $backend = parseBackendValue((string) ($options['backend'] ?? $target['block']['backend'] ?? 'php'));
        $native = (bool) $options['native'] || ($target['block']['native'] ?? false);
        $static = (bool) $options['static'] || ($target['block']['static'] ?? false);
        $musl = (bool) $options['musl'] || ($target['block']['musl'] ?? false);

        // Every source-dir is a root, the entry's own included: a test suite
        // imports its sibling modules (`Builder`, `Char8`, …) from the
        // directory its entry module lives in.
        $localRoots = \array_map(
            static fn (string $directory): string => \rtrim($root, '/') . '/' . \trim($directory, '/'),
            \array_merge($target['block']['sourceDirs'], $descriptor['lib']['sourceDirs']),
        );
        // Dependency roots come first: the compiler takes the first root that
        // carries a package descriptor as the standard library, and `base` has
        // to be that root — with the package's own `src` first, `base`'s modules
        // become ordinary extra roots and their mutual imports stop resolving
        // on a cold cache.
        $dependencyRoots = besideDependencyRoots($root, $descriptor);
        $libraryRoots = \array_merge($dependencyRoots, $localRoots, $options['lib']);

        // Pin the standard library the way the harness does. Unpinned, the
        // compiler discovers whichever library package it finds first while
        // walking up from a source file — inside a package that is the package
        // itself, and `base`'s own imports then stop resolving.
        $stdlib = \dirname($root) . '/base/src';
        if (\is_dir($stdlib)) {
            Modules\setStdlibLibPath($stdlib);
        }

        $coordinates = hostToolCoordinates($descriptor, $backend);
        $tools = resolveHostTools($backend, $coordinates, $descriptor['name'], ! $options['noCache']);
        if (! ($tools['ok'] ?? false)) {
            throw new \RuntimeException('cannot resolve host dependencies: ' . (string) ($tools['detail'] ?? 'unknown error'));
        }
        if ($tools['dir'] !== null && (array) ($tools['artifacts'] ?? []) !== []) {
            Modules\registerHostLibraryRoots($backend, [hostToolArtifactRoot($backend, (string) $tools['dir'])]);
        }
    } catch (\RuntimeException $error) {
        \fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");

        return 1;
    } catch (\InvalidArgumentException $error) {
        return commandError(new CommandSpec('run', runUsage(), []), $error);
    }

    \printf(
        "run        %s %s — %s (%s)\nentry      %s\nlibraries  %d root%s%s\n\n",
        $descriptor['name'],
        $descriptor['version'],
        $target['label'],
        $backend,
        $entry,
        \count($libraryRoots),
        \count($libraryRoots) === 1 ? '' : 's',
        $dependencyRoots === [] ? '' : ', ' . \count($dependencyRoots) . ' from dependencies',
    );

    $keepOutput = $options['output'] !== null;
    $outputDir = $options['output'] ?? (\sys_get_temp_dir() . '/moggi-run-' . \getmypid());

    $built = compileIntoRoot(
        $entry,
        $outputDir,
        ! $options['noOpt'],
        $backend,
        ! $options['noStrip'],
        $libraryRoots,
        $native,
        $backend === 'php' && ! $native,
        $static,
        $musl,
    );

    if ($built['exitCode'] !== 0 || $built['outputRoot'] === null) {
        if (! $keepOutput) {
            removeOutputTree($outputDir);
        }

        return $built['exitCode'] !== 0 ? $built['exitCode'] : 1;
    }

    $code = executeBuiltApp(
        $built['outputRoot'],
        $built['backend'],
        $built['entryRelative'],
        $options['rest'],
        $native,
    );

    if (! $keepOutput) {
        removeOutputTree($built['outputRoot']);
    }

    return $code;
}

/**
 * The targets a descriptor declares, in the order they are reported.
 *
 * A block's name is the one the caller would type: the block's id when it has
 * one, the package's own name for an unnamed `[executable]`, and `testsuite`
 * for an unnamed `[test-suite]` — a library package's test suite is the target
 * everyone means by that word, and `test-suite` is accepted for it as well.
 *
 * @param array<string, mixed> $descriptor
 * @return list<array{name: string, label: string, aliases: list<string>, block: array<string, mixed>}>
 */
function packageTargets(array $descriptor): array
{
    $targets = [];
    foreach (['executable' => $descriptor['executables'], 'test-suite' => $descriptor['testSuites']] as $section => $blocks) {
        foreach ($blocks as $id => $block) {
            $id = (string) $id;
            if (! \is_array($block) || $block['main'] === '' || $block['sourceDirs'] === []) {
                continue;
            }
            $unnamed = $id === '';
            $targets[] = [
                'name' => $unnamed
                    ? ($section === 'executable' ? (string) $descriptor['name'] : 'testsuite')
                    : $id,
                'label' => $unnamed ? "[{$section}]" : "[{$section}.{$id}]",
                'aliases' => $unnamed
                    ? ($section === 'executable' ? ['executable'] : ['test-suite', 'test'])
                    : [],
                'block' => $block,
            ];
        }
    }

    return $targets;
}

/**
 * The target a name asks for, or the package's default one when no name is
 * given: its only target, or an unnamed `[executable]` when there are several.
 *
 * @param array<string, mixed> $descriptor
 * @return array{name: string, label: string, aliases: list<string>, block: array<string, mixed>}
 */
function choosePackageTarget(array $descriptor, ?string $requested, string $descriptorPath): array
{
    $targets = packageTargets($descriptor);
    if ($targets === []) {
        throw new \RuntimeException("{$descriptorPath} declares nothing to run: no [executable] and no [test-suite]");
    }

    if ($requested !== null) {
        foreach ($targets as $target) {
            if ($target['name'] === $requested || \in_array($requested, $target['aliases'], true)) {
                return $target;
            }
        }

        throw new \RuntimeException(
            "no target `{$requested}` in {$descriptorPath} — it declares "
            . \implode(', ', \array_map(static fn (array $t): string => $t['name'], $targets)),
        );
    }

    if (\count($targets) === 1) {
        return $targets[0];
    }
    foreach ($targets as $target) {
        if ($target['label'] === '[executable]') {
            return $target;
        }
    }

    throw new \RuntimeException(
        'several targets — name one: '
        . \implode(', ', \array_map(static fn (array $t): string => $t['name'], $targets)),
    );
}

/**
 * The library roots of the dependencies this package sits beside.
 *
 * A checkout keeps its packages as siblings (`libraries/bytestring` beside
 * `libraries/base`), so a dependency resolves to `../<name>/<name>.moggi`
 * without an install. The closure is followed transitively — `containers`
 * reaches `array`, which reaches `base` — and a dependency that is neither
 * beside the package nor installed is an error naming the file that was
 * missing, not a compile that fails later on an unknown module.
 *
 * @param array<string, mixed> $descriptor
 * @return list<string>
 */
function besideDependencyRoots(string $root, array $descriptor): array
{
    $roots = [];
    $seen = [];
    $pending = \array_keys($descriptor['dependencies']);

    while ($pending !== []) {
        $name = (string) \array_shift($pending);
        if (isset($seen[$name])) {
            continue;
        }
        $seen[$name] = true;

        // `base` is the standard library, and the compiler already resolves it:
        // it discovers the checkout beside the package, or falls back to the one
        // it bundles. Passing it as a `--lib` root instead hides it — a root is
        // what a `--lib` argument names, the stdlib is not one — and every one of
        // its own imports then fails to resolve.
        if ($name === 'base') {
            continue;
        }

        $directory = \dirname($root) . '/' . $name;
        $descriptorFile = $directory . '/' . $name . '.moggi';
        if (! \is_file($descriptorFile)) {
            throw new \RuntimeException(
                "dependency `{$name}` is not installed and no package sits at {$descriptorFile}"
                . ' — keep the libraries side by side, or run `moggi install`',
            );
        }

        $bytes = (string) \file_get_contents($descriptorFile);
        foreach (libraryRoots($directory, $bytes) as $libraryRoot) {
            $roots[] = $libraryRoot;
        }
        foreach (\array_keys(readDescriptor($descriptorFile)['dependencies']) as $dependency) {
            if (! isset($seen[(string) $dependency])) {
                $pending[] = (string) $dependency;
            }
        }
    }

    return \array_values(\array_unique($roots));
}
