<?php declare(strict_types=1);

namespace Moggi\CLI\Commands;

use Moggi\Registry\FetchLog;

use function Moggi\Cache\adoptWorkspaceCacheDir;
use function Moggi\Registry\badPackageProblem;
use function Moggi\Registry\badPackagesAmong;
use function Moggi\Registry\badPackagesRefusal;
use function Moggi\Registry\Bind\bindDeclaredForBuild;
use function Moggi\Registry\Bind\ffiBindingsForBackend;
use function Moggi\Registry\checkBundledInstalled;
use function Moggi\Registry\collectHostToolCoordinates;
use function Moggi\Registry\declaredBackends;
use function Moggi\Registry\fetchVerifiedRelease;
use function Moggi\Registry\findDescriptor;
use function Moggi\Registry\hostToolCoordinates;
use function Moggi\Registry\hostToolDescriptor;
use function Moggi\Registry\isInstalled;
use function Moggi\Registry\libraryRoots;
use function Moggi\Registry\lockDisagreements;
use function Moggi\Registry\lockedInstallDir;
use function Moggi\Registry\lockIsLocal;
use function Moggi\Registry\lockPath;
use function Moggi\Registry\lockRegistryProblem;
use function Moggi\Registry\mergeThirdParty;
use function Moggi\Registry\phpExtensionDescriptors;
use function Moggi\Registry\phpExtensionProblems;
use function Moggi\Registry\providedDependencyProblems;
use function Moggi\Registry\readDescriptor;
use function Moggi\Registry\readLock;
use function Moggi\Registry\hostToolArtifactRoot;
use function Moggi\Registry\resolveHostTools;
use function Moggi\Registry\thirdPartyProblems;
use function Moggi\Registry\unmaintainedPackageNote;
use function Moggi\Registry\unmaintainedPackagesAmong;

/**
 * `moggi build` — the descriptor's build front end.
 *
 * It reads the entry point, the library roots and the backend out of the
 * descriptor and **delegates to `moggi compile`**; no code generation lives here,
 * so there is one compiler and one entry point to it.
 *
 * Before compiling it re-runs `install`'s lock check and requires every locked
 * package to be unpacked. A build that quietly picked up different bytes than the
 * lock names — or linked against a missing library tree — is the failure this
 * file exists to prevent.
 */
function buildUsage(): string
{
    return <<<HELP
    usage:
      moggi build [<dir|<name>.moggi>] [options] [-- <compile options>]

    Build the descriptor's executable: read the entry point, the source
    directories and the backend from [executable], resolve its dependencies,
    and delegate to `moggi compile` with the equivalent flags — `--lib` for
    every Moggi library root, `--lib-composer` / `--lib-maven` / `--lib-nuget`
    for the resolved host tree. A build is what its flags say: the same compile
    can be typed by hand.

    [executable] may also set `native`, `static`, `musl` and `package` to
    `true` or `false`; each is forwarded to compile. `static`, `musl` and
    `package` require `native = true`.

    Refuses to build when the lock does not match the registry catalog (run
    `moggi update`), when a package the registry has marked bad would be linked,
    or when a locked package is not installed (run `moggi install`).

    options:
      --exe NAME           build [executable.NAME] instead of [executable]
      --backend B          override the descriptor's backend
      --bind               generate the [ffi] bindings for this backend from
                           the resolved host tree, reusing the cached tree when
                           the tree is unchanged, and add the generated root as
                           a library root
      --allow-bad          build even though a linked package is marked bad
      -o, --output PATH    artifact to produce (passed to compile; with
                           --unpacked, an output directory)
      --unpacked           keep the generated tree (passed to compile)
      --registry URL|DIR   registry to re-check the lock against
      --no-cache           re-fetch metadata instead of using what is held
      -h, --help           show this help
    HELP;
}

/** @param list<string> $argv */
function runBuildCommand(array $argv): int
{
    $spec = new CommandSpec('build', buildUsage(), [
        ['name' => 'unpacked'],
        ['name' => 'noCache'],
        ['name' => 'allowBad'],
        ['name' => 'bind'],
        ['name' => 'exe', 'value' => true],
        ['name' => 'backend', 'value' => true],
    ]);

    if (wantsHelp($argv)) {
        echo commandHelp($spec);

        return 0;
    }

    try {
        $split = \array_search('--', $argv, true);
        $forwarded = $split === false ? [] : \array_slice($argv, $split + 1);
        $own = $split === false ? $argv : \array_slice($argv, 0, $split);

        $options = parseArgs($own, $spec);
    } catch (\InvalidArgumentException $error) {
        return commandError($spec, $error);
    }

    adoptWorkspaceCacheDir();

    try {
        $descriptorPath = findDescriptor($options['path']);
        $descriptor = readDescriptor($descriptorPath);
        $root = \dirname($descriptorPath);

        $provided = providedDependencyProblems($descriptor['dependencies']);
        if ($provided !== []) {
            throw new \RuntimeException(\implode("\n", $provided));
        }

        $executable = selectExecutable($descriptor, $options['exe']);
        if ($executable === null) {
            throw new \RuntimeException(
                $options['exe'] !== null
                    ? "no [executable.{$options['exe']}] in {$descriptorPath}"
                    : "no [executable] in {$descriptorPath} — this package declares nothing to build",
            );
        }

        $entry = findEntryFile($executable, $root);
        if ($entry === null) {
            throw new \RuntimeException("cannot find module `{$executable['main']}` under " . \implode(', ', $executable['sourceDirs']));
        }

        $log = new FetchLog();

        $lockFile = lockPath($descriptorPath, null);
        $lock = readLock($lockFile);
        if ($lock === null) {
            throw new \RuntimeException("no lock at {$lockFile} — run `moggi install` first");
        }
        $catalog = lockIsLocal($lock)
            ? null
            : loadVerifiedCatalog($options['registry'], ! $options['noCache'], $log);
        $registryProblem = lockRegistryProblem($lock, $catalog?->npub());
        if ($registryProblem !== null) {
            throw new \RuntimeException($registryProblem . ' — run `moggi update` against the registry you mean');
        }

        $entries = $catalog?->entries(lockedPackageNames($lock)) ?? [];
        $problems = lockDisagreements($lock, $entries);
        if ($problems !== []) {
            throw new \RuntimeException(
                "the lock does not match the catalog:\n  " . \implode("\n  ", $problems)
                . "\nrun `moggi update` to re-resolve",
            );
        }

        $bad = badPackagesAmong($entries);
        if ($bad !== [] && ! $options['allowBad']) {
            throw new \RuntimeException(badPackagesRefusal(
                $bad,
                'this build links',
                'pass --allow-bad to build anyway',
            ));
        }
        foreach ($bad as $name => $marker) {
            \fwrite(STDERR, 'warning: ' . badPackageProblem($name, $marker) . "\n");
        }
        foreach (unmaintainedPackagesAmong($entries) as $name => $marker) {
            \fwrite(STDERR, 'warning: ' . unmaintainedPackageNote($name, $marker) . "\n");
        }

        $backend = (string) ($options['backend'] ?? $executable['backend'] ?? 'php');
        assertBackendSupported($descriptor['name'], $descriptor['backends'], $backend, 'this package');

        if ($backend === 'php') {
            $extensionProblems = phpExtensionProblems(phpExtensionDescriptors($descriptor, $lock));
            foreach ($extensionProblems['problems'] as $problem) {
                \fwrite(STDERR, "warning: {$problem}\n");
            }
            if (\in_array('--native', $forwarded, true) && $extensionProblems['blocking'] !== []) {
                throw new \RuntimeException(
                    'a --native build needs PHP extensions the micro runtime lacks: '
                    . \implode(', ', $extensionProblems['blocking'])
                    . ' — build with a micro runtime that carries them',
                );
            }
        }

        $roots = [];
        $linked = [];
        $signedThirdParty = [];
        foreach (($lock['packages'] ?? []) as $name => $locked) {
            $name = (string) $name;
            $locked = (array) $locked;
            if (! isInstalled($name, $locked['digest'] ?? null)) {
                throw new \RuntimeException("{$name} is not installed — run `moggi install`");
            }
            if (($locked['bundled'] ?? false) === true) {
                $bundledProblem = checkBundledInstalled($name, (string) ($locked['version'] ?? ''));
                if ($bundledProblem !== null) {
                    throw new \RuntimeException($bundledProblem);
                }
                $signedThirdParty[] = [];
            } else {
                $verified = fetchVerifiedRelease(
                    $options['registry'],
                    $name,
                    (string) ($locked['version'] ?? ''),
                    $locked['digest'] ?? null,
                    (array) ($entries[$name] ?? []),
                    ! $options['noCache'],
                    null,
                    $log,
                );
                if (! $verified['ok']) {
                    throw new \RuntimeException("{$name}: {$verified['detail']}");
                }
                $signedThirdParty[] = (array) (($verified['release']['third_party'] ?? []));
            }
            $install = lockedInstallDir($name, $locked['digest'] ?? null);
            $descriptorFile = \rtrim($install, '/') . '/' . $name . '.moggi';
            if (\is_file($descriptorFile)) {
                $bytes = (string) \file_get_contents($descriptorFile);
                assertBackendSupported($name, declaredBackends($bytes), $backend, "installed package `{$name}`");
                foreach (libraryRoots($install, $bytes) as $libraryRoot) {
                    $roots[] = $libraryRoot;
                }
                $linked[] = hostToolDescriptor($bytes);
            }
        }

        $coordinates = collectHostToolCoordinates([$descriptor, ...$linked], $backend);
        $tools = resolveHostTools($backend, $coordinates, $descriptor['name'], ! $options['noCache']);
        if (! $tools['ok']) {
            throw new \RuntimeException((string) $tools['detail']);
        }

        if ($tools['dir'] !== null && $coordinates !== []) {
            $merged = mergeThirdParty($signedThirdParty);
            if ($merged['problems'] !== []) {
                throw new \RuntimeException("the releases disagree about third-party artifacts:\n  " . \implode("\n  ", $merged['problems']));
            }
            $localCoordinates = hostToolCoordinates($descriptor, $backend);
            $mismatches = thirdPartyProblems(
                $backend,
                (string) $tools['dir'],
                (array) ($merged['map'][$backend] ?? []),
                $localCoordinates === [],
            );
            if ($mismatches !== []) {
                throw new \RuntimeException(
                    "the resolved third-party artifacts do not match the signed third_party map:\n  "
                    . \implode("\n  ", $mismatches)
                    . "\nrun `moggi install --no-cache` and rebuild, or republish the dependency that pins the wrong bytes",
                );
            }
        }

        $bindRoots = [];
        $declaredBindings = ffiBindingsForBackend($descriptor, $backend);
        if ($options['bind']) {
            if ($declaredBindings === []) {
                \fwrite(STDERR, "bindings   nothing declared for {$backend} in [ffi]\n");
            } elseif ($tools['dir'] === null) {
                throw new \RuntimeException(
                    'build --bind needs the resolved host tree, but no host coordinates'
                    . " resolve for {$backend} — declare them under [{$backend}] so the host tool can fetch them",
                );
            } else {
                $bound = bindDeclaredForBuild($backend, (string) $tools['dir'], $descriptor);
                $bindRoots = $bound['roots'];
                foreach ($bound['lines'] as $line) {
                    \fwrite(STDERR, 'bindings   ' . $line . "\n");
                }
            }
        } elseif ($declaredBindings !== []) {
            \fwrite(
                STDERR,
                'bindings   ' . \count($declaredBindings) . ' [ffi] binding(s) declared for '
                . "{$backend} — pass --bind to generate them\n",
            );
        }

        // Every source-dir is a root, the entry's own included: a target's
        // entry module can import siblings from the directory it lives in
        // (`bytestring`'s suite imports `tests/Builder`), the same roots `run`
        // builds with.
        $localRoots = \array_map(
            static fn (string $directory): string => \rtrim($root, '/') . '/' . \trim($directory, '/'),
            \array_merge($executable['sourceDirs'], $descriptor['lib']['sourceDirs']),
        );
        $hostRoots = $tools['dir'] !== null && $tools['artifacts'] !== []
            ? [hostToolArtifactRoot($backend, (string) $tools['dir'])]
            : [];
        // Dependencies first, for the same reason `run` does: the first root
        // that carries a descriptor is taken as the standard library, and that
        // has to be `base`, not the package's own sources.
        $libraryRoots = \array_merge($roots, $localRoots, $bindRoots);

        $compileArgv = ['moggi', 'compile', $entry];
        foreach ($libraryRoots as $libraryRoot) {
            $compileArgv[] = '--lib';
            $compileArgv[] = $libraryRoot;
        }
        foreach ($hostRoots as $hostRoot) {
            $compileArgv[] = '--' . hostLibraryFlags()[$backend];
            $compileArgv[] = $hostRoot;
        }
        $compileArgv[] = '--backend';
        $compileArgv[] = (string) $backend;
        if ($options['output'] !== null) {
            $compileArgv[] = '-o';
            $compileArgv[] = (string) $options['output'];
        }
        if ($options['unpacked']) {
            $compileArgv[] = '--unpacked';
        }
        foreach (executableCompileFlags($executable, $forwarded) as $flag) {
            $compileArgv[] = $flag;
        }
        foreach ($forwarded as $argument) {
            $compileArgv[] = $argument;
        }

        \printf(
            "build      %s %s -> %s (%s)\nentry      %s\n%slibraries   %d Moggi root%s, %d host root%s\n",
            $descriptor['name'],
            $descriptor['version'],
            $executable['main'],
            $backend,
            $entry,
            $roots === [] ? '' : 'deps       ' . \count($roots) . " installed root(s)\n",
            \count($libraryRoots),
            \count($libraryRoots) === 1 ? '' : 's',
            \count($hostRoots),
            \count($hostRoots) === 1 ? '' : 's',
        );
        if ($coordinates !== []) {
            \printf(
                "tools      %s — %d coordinate%s, %d artifact%s\n           %s\n\n",
                $tools['detail'],
                \count($coordinates),
                \count($coordinates) === 1 ? '' : 's',
                \count($tools['artifacts']),
                \count($tools['artifacts']) === 1 ? '' : 's',
                (string) $tools['dir'],
            );
        } else {
            echo "tools      nothing declared for {$backend}\n\n";
        }

        return runCompileCommand($compileArgv);
    } catch (\RuntimeException $error) {
        \fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");

        return 1;
    }
}

/**
 * The native-link flags an executable block turns on.
 *
 * The descriptor and the command line are one request: a flag present in
 * either is passed once, and the descriptor cannot contradict a CLI flag
 * because these are one-way switches. The bools are validated by
 * `descriptorProblems()`; this function only maps them.
 *
 * @param array{main: string, sourceDirs: list<string>, backend: ?string, native?: bool, static?: bool, musl?: bool, package?: bool} $executable
 * @param list<string> $forwarded
 * @return list<string>
 */
function executableCompileFlags(array $executable, array $forwarded): array
{
    $flags = [];
    foreach (['native', 'static', 'musl', 'package'] as $flag) {
        if (($executable[$flag] ?? false) === true && ! \in_array('--' . $flag, $forwarded, true)) {
            $flags[] = '--' . $flag;
        }
    }

    return $flags;
}

/**
 * @param array<string, mixed> $descriptor
 * @return ?array{main: string, sourceDirs: list<string>, backend: ?string, native?: bool, static?: bool, musl?: bool, package?: bool}
 */
function selectExecutable(array $descriptor, ?string $name): ?array
{
    $executables = $descriptor['executables'] ?? [];
    $key = $name ?? '';
    $executable = $executables[$key] ?? null;
    if (! \is_array($executable) || $executable['main'] === '' || $executable['sourceDirs'] === []) {
        return null;
    }

    return $executable;
}

/**
 * The file a module name names: `Foo.Bar` is `Foo/Bar.mog`, looked for in the
 * executable's source directories in order.
 *
 * @param array{main: string, sourceDirs: list<string>, backend: ?string, native?: bool, static?: bool, musl?: bool, package?: bool} $executable
 */
function findEntryFile(array $executable, string $root): ?string
{
    $relative = \str_replace('.', '/', $executable['main']) . '.mog';
    foreach ($executable['sourceDirs'] as $directory) {
        $candidate = \rtrim($root, '/') . '/' . \trim($directory, '/') . '/' . $relative;
        if (\is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}
