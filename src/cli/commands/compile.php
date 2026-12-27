<?php declare(strict_types=1);

namespace Moggi\CLI\Commands;

use Moggi\Backend;
use Moggi\Modules;
use Moggi\Pipeline\CompilationContext;
use Moggi\Pipeline\CompilePurpose;
use Moggi\Semantics\Types\TypeError;
use Moggi\Syntax\Lexer\LexError;
use Moggi\Syntax\Parser\ParseError;

use function Moggi\Backend\Php\Dependencies\composerVendorRoots;
use function Moggi\CLI\parseBackendValue;
use function Moggi\CLI\printUsage;
use function Moggi\CLI\resolveCompileInputs;
use function Moggi\CLI\resolveLibraryDirs;
use function Moggi\Compiler\compileFile;
use function Moggi\Compiler\executableName;
use function Moggi\Compiler\findExecutable;
use function Moggi\Compiler\findToolchainExecutable;
use function Moggi\Compiler\runProcess;
use function Moggi\Modules\bundledStdlibLibPath;
use function Moggi\Modules\cachedModuleHeader;
use function Moggi\Paths\globPaths;
use function Moggi\Pipeline\printModeNames;
use function Moggi\Backend\Php\Store\declaredExtensions;
use function Moggi\Backend\Php\Store\lockDrift;
use function Moggi\Registry\lockPath;
use function Moggi\Registry\phpExtensionDescriptors;
use function Moggi\Registry\phpExtensionHostProblems;
use function Moggi\Registry\readDescriptor;
use function Moggi\Registry\readLock;

/**
 * Register the roots a compile searches ({@see Modules\registerLibraryRoots}).
 *
 * @param list<string> $libDirs
 */
function registerLibraryRoots(array $libDirs): void
{
    Modules\registerLibraryRoots($libDirs);
}

/**
 * Compile into a build root directory.
 *
 * Always emits the generated files (and directory structure) under $buildRoot
 * and runs backend packaging inside it. `moggi run` uses this directly; the
 * deployment artifact stays inside $buildRoot (php run skips packaging).
 *
 * $packageUnpacked mirrors the `--unpacked` flag for the backend packager.
 *
 * The entry is the module this compile was handed a file for; a directory build
 * keeps the conventional `Main`. Naming it here lets a package carry several
 * executables without forcing every entry to be called `Main`, and lets
 * `main = Suite` name a module called `Suite`.
 *
 * @return array{
 *   exitCode: int, outputRoot: ?string, entryModule: ?string, entryRelative: ?string,
 *   backend: string, native: bool
 * }
 */
function compileIntoRoot(
    string $inputPath,
    string $buildRoot,
    bool $optimize,
    string $backend,
    bool $strip = false,
    array $libDirs = [],
    bool $native = false,
    bool $packageUnpacked = false,
    bool $static = false,
    bool $musl = false,
    bool $package = false,
): array {
    $empty = static fn (int $code): array => [
        'exitCode' => $code,
        'outputRoot' => null,
        'entryModule' => null,
        'entryRelative' => null,
        'backend' => $backend,
        'native' => $native,
    ];

    $linkProblem = nativeLinkProblem($native, $static, $musl, $package);
    if ($linkProblem !== null) {
        \fwrite(STDERR, "error: {$linkProblem}\n");

        return $empty(1);
    }

    if ($native && ! backendSupportsNative($backend)) {
        \fwrite(STDERR, "error: --native is only supported with --backend php, jvm or dotnet\n");

        return $empty(1);
    }

    if ($backend === 'php') {
        $extensionProblem = compileExtensionRequirement($inputPath, $native);
        if ($extensionProblem !== null) {
            \fwrite(STDERR, "error: {$extensionProblem}\n");

            return $empty(1);
        }
    }

    if ($native && $static && $backend === 'jvm' && \PHP_OS_FAMILY === 'Linux'
        && \in_array(\strtolower(\php_uname('m')), ['aarch64', 'arm64'], true)) {
        \fwrite(STDERR, "error: jvm --static is not supported on Linux aarch64: GraalVM's fully static native-image target is x86_64-only\n");

        return $empty(1);
    }

    echo "backend: {$backend}\n";

    try {
        [$root, $files] = resolveCompileInputs($inputPath, $libDirs, $backend);
    } catch (\InvalidArgumentException $e) {
        \fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");

        return $empty(1);
    } catch (LexError|ParseError|TypeError $e) {
        \fwrite(STDERR, $e->display());

        return $empty(1);
    }

    if ($files === []) {
        \fwrite(STDERR, "error: no .mog files found under {$inputPath}\n");

        return $empty(1);
    }

    $entryModule = 'Main';
    $realInput = \realpath($inputPath);
    if ($realInput !== false && \is_file($realInput)) {
        $header = cachedModuleHeader($realInput);
        if (\is_string($header['module'] ?? null) && $header['module'] !== '') {
            $entryModule = $header['module'];
        }
    }

    $libDirs = resolveLibraryDirs($libDirs);

    if ($libDirs !== []) {
        registerLibraryRoots($libDirs);

        try {
            [$files, $root] = Modules\projectSourceClosure($files, $libDirs, $backend);
        } catch (LexError|ParseError|TypeError|\RuntimeException $e) {
            if ($e instanceof LexError || $e instanceof ParseError || $e instanceof TypeError) {
                \fwrite(STDERR, $e->display());
            } else {
                \fwrite(STDERR, $e->getMessage() . "\n");
            }

            return $empty(1);
        }
    }

    $context = CompilationContext::for(
        $backend,
        CompilePurpose::Executable,
        [$entryModule],
        $libDirs,
        $files,
    );

    if (\is_file($buildRoot)) {
        \fwrite(STDERR, "error: output path is a file: {$buildRoot}\n");

        return $empty(1);
    }

    if (! \is_dir($buildRoot) && ! \mkdir($buildRoot, 0777, true) && ! \is_dir($buildRoot)) {
        \fwrite(STDERR, "error: cannot create output directory {$buildRoot}\n");

        return $empty(1);
    }

    $outputRoot = \realpath($buildRoot);
    if ($outputRoot === false) {
        \fwrite(STDERR, "error: cannot resolve output directory {$buildRoot}\n");

        return $empty(1);
    }

    $rootPrefix = $root . DIRECTORY_SEPARATOR;

    if (! projectUsesModules($files)) {
        $entryRelative = \count($files) === 1
            ? \preg_replace('/\.mog$/', Backend\backendById($backend)->extension(), \basename($files[0])) ?? \basename($files[0])
            : null;
        foreach ($files as $sourcePath) {
            if (! \str_starts_with($sourcePath, $rootPrefix)) {
                \fwrite(STDERR, "error: unexpected path outside input directory: {$sourcePath}\n");

                return $empty(1);
            }

            try {
                $output = compileFile($sourcePath, 'php', $optimize, null, $backend, $context);
            } catch (LexError|ParseError|TypeError|\RuntimeException $e) {
                if ($e instanceof LexError || $e instanceof ParseError || $e instanceof TypeError) {
                    \fwrite(STDERR, $e->display());
                } else {
                    \fwrite(STDERR, $e->getMessage() . "\n");
                }

                return $empty(1);
            }

            foreach ($output as $writeRel => $bytes) {
                $writeRel = \str_replace('\\', '/', (string) $writeRel);
                $writePath = $outputRoot . DIRECTORY_SEPARATOR . \str_replace('/', DIRECTORY_SEPARATOR, $writeRel);
                $writeParent = \dirname($writePath);
                if (! \is_dir($writeParent) && ! \mkdir($writeParent, 0777, true) && ! \is_dir($writeParent)) {
                    \fwrite(STDERR, "error: cannot create directory {$writeParent}\n");

                    return $empty(1);
                }
                if (\file_put_contents($writePath, $bytes) === false) {
                    \fwrite(STDERR, "error: cannot write {$writePath}\n");

                    return $empty(1);
                }
                echo "{$writeRel} -> {$writePath}\n";
            }
        }

        if (! bundleComposerVendor($outputRoot, $backend)) {
            return $empty(1);
        }
        if (! bundleRuntime($outputRoot, $backend, [
            'entryRelative' => $entryRelative,
            'jarName' => 'moggi-app.jar',
            'assemblyName' => 'moggi-app',
            'unpacked' => $packageUnpacked,
        ])) {
            return $empty(1);
        }
        if ($native && ! buildNativeExecutable($outputRoot, $backend, 'moggi-app', $static, $musl)) {
            return $empty(1);
        }
        echo \count($files) . " file(s) compiled\n";

        return [
            'exitCode' => 0,
            'outputRoot' => $outputRoot,
            'entryModule' => null,
            'entryRelative' => $entryRelative,
            'backend' => $backend,
            'native' => $native,
        ];
    }

    try {
        $compiledBoth = Modules\compileProjectProduct($files, $root, $context, $optimize, $strip);
        $compiled = $compiledBoth['emit'];
        $entryModule = $compiledBoth['entryModule'] ?? null;
        $entryRelative = $compiledBoth['entryRelative'] ?? null;
    } catch (LexError|ParseError|TypeError|\RuntimeException $e) {
        if ($e instanceof LexError || $e instanceof ParseError || $e instanceof TypeError) {
            \fwrite(STDERR, $e->display());
        } else {
            \fwrite(STDERR, $e->getMessage() . "\n");
        }

        return $empty(1);
    }

    foreach ($compiled as $relative => $output) {
        $outputPath = $outputRoot . DIRECTORY_SEPARATOR . \str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $outputParent = \dirname($outputPath);
        if (! \is_dir($outputParent) && ! \mkdir($outputParent, 0777, true) && ! \is_dir($outputParent)) {
            \fwrite(STDERR, "error: cannot create directory {$outputParent}\n");

            return $empty(1);
        }

        if (\file_put_contents($outputPath, $output) === false) {
            \fwrite(STDERR, "error: cannot write {$outputPath}\n");

            return $empty(1);
        }
    }

    if (! bundleComposerVendor($outputRoot, $backend)) {
        return $empty(1);
    }
    if (! bundleRuntime($outputRoot, $backend, [
        'entryModule' => $entryModule,
        'entryRelative' => $entryRelative,
        'jarName' => 'moggi-app.jar',
        'assemblyName' => 'moggi-app',
        'unpacked' => $packageUnpacked,
    ])) {
        return $empty(1);
    }
    if ($native && ! buildNativeExecutable($outputRoot, $backend, 'moggi-app', $static, $musl)) {
        return $empty(1);
    }

    echo \count($files) . " module(s) compiled\n";

    return [
        'exitCode' => 0,
        'outputRoot' => $outputRoot,
        'entryModule' => \is_string($entryModule) ? $entryModule : null,
        'entryRelative' => \is_string($entryRelative) ? $entryRelative : null,
        'backend' => $backend,
        'native' => $native,
    ];
}

/**
 * `moggi compile`: produce the deployment artifact.
 *
 * Without --unpacked, the build happens in a private staging tree and only the
 * packaged artifact is placed at the destination:
 *   - `-o PATH`      → exactly PATH (moggi compile app -o app.phar)
 *   - no `-o`        → the entry file's basename plus the backend extension
 *                      (examples/twice/Main.mog → Main.phar; directory
 *                      builds use the entry module's file, usually Main)
 * Backend artifacts: php moggi-app.phar / jvm moggi-app.jar / dotnet
 * moggi-app.dll (+ .runtimeconfig.json / .deps.json sidecars).
 *
 * With --native a second artifact is written beside the archive — the
 * executable — so the two never share a path: `-o app` names the executable
 * and puts the archive at `app.phar`. The executable is the primary artifact
 * then (`artifactPath`), reported first; without --native the archive is.
 *
 * With --unpacked, `-o` names an output directory and the whole generated
 * tree is kept for inspection (no packaging). A native executable is built
 * from the packaged archive, so --native and --unpacked are refused together.
 *
 * With --package, a native build also writes `<artifact>.bundle/` beside the
 * executable: the executable and its non-system shared libraries, relinked to
 * load from that directory. Static builds need no libraries and still get the
 * directory for a uniform deployable unit.
 *
 * @return array{
 *   exitCode: int, outputRoot: ?string, artifactPath: ?string,
 *   entryModule: ?string, entryRelative: ?string, backend: string, native: bool
 * }
 */
function runCompile(
    string $inputPath,
    ?string $outputPath,
    bool $optimize,
    string $backend,
    bool $strip = false,
    array $libDirs = [],
    bool $native = false,
    bool $unpacked = false,
    bool $static = false,
    bool $musl = false,
    bool $package = false,
): array {
    $empty = static fn (int $code): array => [
        'exitCode' => $code,
        'outputRoot' => null,
        'artifactPath' => null,
        'entryModule' => null,
        'entryRelative' => null,
        'backend' => $backend,
        'native' => $native,
    ];

    if ($native && ! backendSupportsNative($backend)) {
        \fwrite(STDERR, "error: --native is only supported with --backend php, jvm or dotnet\n");

        return $empty(1);
    }

    if ($backend === 'php') {
        $extensionProblem = compileExtensionRequirement($inputPath, $native);
        if ($extensionProblem !== null) {
            \fwrite(STDERR, "error: {$extensionProblem}\n");

            return $empty(1);
        }
    }

    if ($native && $unpacked) {
        \fwrite(STDERR, "error: --native cannot be combined with --unpacked; a native executable is built from the packaged archive, so drop one of the two\n");

        return $empty(1);
    }

    if ($unpacked) {
        if ($outputPath === null) {
            \fwrite(STDERR, "error: --unpacked requires -o <output-dir>\n\n");
            printUsage();

            return $empty(1);
        }

        $result = compileIntoRoot($inputPath, $outputPath, $optimize, $backend, $strip, $libDirs, $native, true, $static, $musl, $package);

        return $result + ['artifactPath' => null];
    }

    if ($outputPath !== null && \is_dir($outputPath)) {
        \fwrite(STDERR, "error: output path is a directory (pass --unpacked to build a directory): {$outputPath}\n");

        return $empty(1);
    }

    $staging = \sys_get_temp_dir() . '/moggi-build-' . \getmypid() . '-' . \bin2hex(\random_bytes(3));
    $result = compileIntoRoot($inputPath, $staging, $optimize, $backend, $strip, $libDirs, $native, false, $static, $musl, $package);
    if ($result['exitCode'] !== 0 || $result['outputRoot'] === null) {
        removeOutputTree($staging);

        return $result + ['artifactPath' => null];
    }

    $base = artifactBaseName($inputPath, $result['entryRelative']);
    $destBase = $outputPath !== null
        ? $outputPath
        : \getcwd() . DIRECTORY_SEPARATOR . $base . artifactExtension($backend);

    $packageSource = null;
    if ($package && $native) {
        $sourceNative = $staging . DIRECTORY_SEPARATOR . executableName('moggi-app');
        if (\is_file($sourceNative)) {
            $packageSource = $staging . DIRECTORY_SEPARATOR . '.package-source-' . executableName('moggi-app');
            if (! @\link($sourceNative, $packageSource) && ! \copy($sourceNative, $packageSource)) {
                removeOutputTree($staging);
                \fwrite(STDERR, "error: cannot preserve the native executable for --package\n");

                return $empty(1);
            }
        }
    }

    try {
        $moved = movePackagedArtifacts($staging, $destBase, $backend, $native);
    } catch (\RuntimeException $e) {
        removeOutputTree($staging);
        \fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");

        return $empty(1);
    }

    try {
        $order = artifactPrimaryRel($backend, $native);
        foreach ($order as $rel) {
            if (isset($moved[$rel])) {
                echo artifactLabel($rel) . ": {$moved[$rel]}\n";
            }
        }
        foreach ($moved as $rel => $final) {
            if (! \in_array($rel, $order, true)) {
                echo artifactLabel($rel) . ": {$final}\n";
            }
        }

        $primary = null;
        foreach ($order as $rel) {
            if (isset($moved[$rel])) {
                $primary = $moved[$rel];

                break;
            }
        }

        if ($package && $primary === null) {
            \fwrite(STDERR, "error: --package found no native executable to bundle\n");

            return \array_merge($result, ['exitCode' => 1, 'artifactPath' => null]);
        }
        if ($package) {
            $bundle = bundleNativeExecutable((string) $primary, $packageSource);
            if ($bundle === null) {
                return \array_merge($result, ['exitCode' => 1, 'artifactPath' => $primary]);
            }
            echo "bundle: {$bundle}\n";
        }

        return $result + ['artifactPath' => $primary];
    } finally {
        removeOutputTree($staging);
    }
}

/**
 * Relative paths (inside the staging root) of each backend's packaged artifact,
 * primary first. A native build's deliverable is the executable, so it leads
 * the archive; without it the archive is what a consumer deploys.
 */
function artifactPrimaryRel(string $backend, bool $native = false): array
{
    $archive = match ($backend) {
        'php' => 'moggi-app.phar',
        'jvm' => 'moggi-app.jar',
        'dotnet' => 'moggi-app.dll',
    };
    $executable = executableName('moggi-app');
    $sidecars = $backend === 'dotnet'
        ? ['moggi-app.runtimeconfig.json', 'moggi-app.deps.json']
        : [];

    return $native
        ? [$executable, $archive, ...$sidecars]
        : [$archive, $executable, ...$sidecars];
}

function artifactLabel(string $rel): string
{
    return match ($rel) {
        'moggi-app.phar' => 'phar',
        'moggi-app.jar' => 'jar',
        'moggi-app.dll' => 'dll',
        default => $rel === executableName('moggi-app') ? 'native' : $rel,
    };
}

/**
 * Base name (no extension) the deployment artifact gets when no `-o` is given:
 * it is the entry source file's basename — `Demo-Math.mog`
 * produces `Demo-Math.phar`; a directory build with entry `Main.mog`
 * produces `Main.phar`.
 */
function artifactBaseName(string $inputPath, ?string $entryRelative): string
{
    if (\is_file($inputPath)) {
        $base = \basename($inputPath);

        return \preg_replace('/\.mog$/', '', $base) ?? $base;
    }

    if (\is_string($entryRelative) && $entryRelative !== '') {
        $base = \basename($entryRelative);

        return \preg_replace('/\.(php|class|il)$/', '', $base) ?? $base;
    }

    $base = \basename(\rtrim($inputPath, '/\\'));

    return $base !== '' ? $base : 'moggi-app';
}

function artifactExtension(string $backend): string
{
    return match ($backend) {
        'php' => '.phar',
        'jvm' => '.jar',
        'dotnet' => '.dll',
    };
}

/**
 * Move the packaged artifact (plus runtime sidecars) from the staging tree to
 * their final destination derived from $destBase.
 *
 * `moggi compile app -o app.phar` → `app.phar` (and, for .NET, the runtime
 * sidecars `app.runtimeconfig.json` / `app.deps.json` next to it, since the
 * runtime resolves the shared framework through them).
 *
 * A native build writes two artifacts, so they must never share a path: the
 * archive keeps the backend extension and the executable takes the name the
 * caller asked for. An `-o` that already carries that extension (`-o app.phar`)
 * is unchanged and only the executable is derived from it; any other `-o` names
 * the executable, so the archive gets the extension appended — `-o app` gives
 * `app.phar` beside `app` (and beside `app.exe` on Windows, whose suffix is the
 * executable's own), and `-o app.exe` gives `app.exe.phar` beside `app.exe`.
 *
 * For .NET, third-party assemblies the app is linked against travel out beside
 * it: the deps document names them, so they are packaged artifacts, not build
 * leftovers.
 *
 * The destinations are enumerated before anything moves, so a path claimed by
 * two artifacts of one run is refused instead of the second silently
 * overwriting the first. A pre-existing file at a destination is replaced: that
 * is what naming it with `-o` asks for.
 *
 * Every destination is the caller's `-o` with something appended, never a path
 * re-joined with the host's separator, so the two artifacts aimed at one file are
 * compared in one spelling: a vendored assembly derived from the destination
 * reaches the same string as the archive beside it on every host.
 *
 * Nothing is written to a final destination until every artifact is on disk:
 * each is first moved to a temporary name beside where it belongs, and only then
 * renamed into place. A failure part way through therefore leaves no half-built
 * artifact behind — the temporaries are removed, and so is any destination this
 * run created that was not already there. A destination that *did* already exist
 * is never deleted; the run replaced it, and removing the replacement would only
 * lose the file the caller asked to overwrite.
 *
 * @return array<string, string> rel => final absolute path, for the ones moved
 *
 * @throws \RuntimeException when two packaged artifacts resolve to one path, or
 *                           when an artifact cannot be written to its destination
 */
function movePackagedArtifacts(string $staging, string $destBase, string $backend, bool $native): array
{
    $binBase = $native && backendSupportsNative($backend)
        ? \preg_replace('/\.(jar|dll|phar|exe)$/', '', $destBase) ?? $destBase
        : null;

    $archiveDest = $destBase;
    if ($binBase !== null && ($binBase === $destBase || executableName($binBase) === $destBase)) {
        $archiveDest = $destBase . artifactExtension($backend);
    }

    $sideBase = \preg_replace('/\.dll$/', '', $archiveDest) ?? $archiveDest;

    $plan = [];
    if ($backend === 'php') {
        $plan[] = ['moggi-app.phar', $archiveDest];
    } elseif ($backend === 'jvm') {
        $plan[] = ['moggi-app.jar', $archiveDest];
    } elseif ($backend === 'dotnet') {
        $plan[] = ['moggi-app.dll', $archiveDest];
        $plan[] = ['moggi-app.runtimeconfig.json', $sideBase . '.runtimeconfig.json'];
        $plan[] = ['moggi-app.deps.json', $sideBase . '.deps.json'];
        foreach (globPaths($staging . '/*.dll') as $dll) {
            $name = \basename($dll);
            if ($name !== 'moggi-app.dll') {
                $plan[] = [$name, \dirname($archiveDest) . '/' . $name];
            }
        }
    }

    if ($binBase !== null) {
        $plan[] = [executableName('moggi-app'), executableName($binBase)];
    }

    $sources = [];
    $destinations = [];
    foreach ($plan as [$rel, $dest]) {
        if (! \is_file($staging . DIRECTORY_SEPARATOR . $rel)) {
            continue;
        }
        if (isset($destinations[$dest])) {
            throw new \RuntimeException("output path {$dest} would be written twice by this build");
        }
        $sources[] = [$rel, $dest];
        $destinations[$dest] = true;
    }

    $temporaries = [];
    $staged = [];
    foreach ($sources as [$rel, $dest]) {
        $dir = \dirname($dest);
        if (! \is_dir($dir) && ! @\mkdir($dir, 0777, true) && ! \is_dir($dir)) {
            throw new \RuntimeException("cannot create directory {$dir}");
        }
        $temporary = $dest . '.moggi-tmp-' . \getmypid() . '-' . \bin2hex(\random_bytes(4));
        $src = $staging . DIRECTORY_SEPARATOR . $rel;
        if (! @\rename($src, $temporary)) {
            if (! \copy($src, $temporary)) {
                removeStagedArtifacts($temporaries);

                throw new \RuntimeException("cannot write {$dest}");
            }
            @\unlink($src);
        }
        $temporaries[] = $temporary;
        $staged[] = [$rel, $temporary, $dest];
    }

    $moved = [];
    $created = [];
    foreach ($staged as $index => [$rel, $temporary, $dest]) {
        $existed = \is_file($dest) || \is_link($dest);
        if (! @\rename($temporary, $dest)) {
            removeStagedArtifacts(\array_slice($temporaries, $index));
            foreach ($created as $destination) {
                @\unlink($destination);
            }

            throw new \RuntimeException("cannot write {$dest}");
        }
        if (! $existed) {
            $created[] = $dest;
        }
        $moved[$rel] = $dest;
    }

    return $moved;
}

/**
 * Remove the staging files of an interrupted artifact move.
 *
 * @param list<string> $paths
 */
function removeStagedArtifacts(array $paths): void
{
    foreach ($paths as $path) {
        @\unlink($path);
    }
}

/**
 * Copy a resolved Composer tree into the build output.
 *
 * The entry module requires the autoloader by a path relative to itself, so the
 * tree has to sit beside the generated files — inside the PHAR for a packaged
 * build, on disk for `--unpacked`. One tree only: `moggi build` writes one
 * manifest for the whole project, so two roots offering one would be two vendors
 * with no defined merge order, which is an error rather than a silent pick.
 */
function bundleComposerVendor(string $outputRoot, string $backend): bool
{
    if ($backend !== 'php') {
        return true;
    }

    $roots = composerVendorRoots();
    if ($roots === []) {
        return true;
    }
    if (\count($roots) > 1) {
        \fwrite(
            STDERR,
            "error: more than one Composer tree in the library roots:\n  "
                . \implode("\n  ", $roots)
                . "\nrebuild so the coordinates resolve into one\n",
        );

        return false;
    }

    $source = \rtrim($roots[0], '/') . '/vendor';
    $target = \rtrim($outputRoot, '/') . '/vendor';
    if (! copyTreeInto($source, $target)) {
        \fwrite(STDERR, "error: cannot copy {$source} into {$target}\n");

        return false;
    }

    return true;
}

/** Copy a directory tree, replacing whatever is at the destination. */
function copyTreeInto(string $source, string $target): bool
{
    $items = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($items as $item) {
        $relative = \substr($item->getPathname(), \strlen($source) + 1);
        $destination = $target . DIRECTORY_SEPARATOR . $relative;
        if ($item->isDir()) {
            if (! \is_dir($destination) && ! \mkdir($destination, 0777, true) && ! \is_dir($destination)) {
                return false;
            }

            continue;
        }
        $parent = \dirname($destination);
        if (! \is_dir($parent) && ! \mkdir($parent, 0777, true) && ! \is_dir($parent)) {
            return false;
        }
        if (! \copy($item->getPathname(), $destination)) {
            return false;
        }
    }

    return true;
}

/**
 * Copy moggi's runtime support library into the build output.
 *
 * The emitted PHP `require`s the runtime at `<output>/_runtime.php` (see
 * runtimeRequirePath), so shipping it makes the build a self-contained bundle
 * that runs with no extra steps. This is the app's runtime dependency, not part
 * of the moggi toolchain, so it belongs in the bundle. PHP backend only.
 */
function bundleRuntime(string $outputRoot, string $backend, array $options = []): bool
{
    try {
        Backend\backendById($backend)->packageOutput($outputRoot, $options);
    } catch (\Throwable $e) {
        \fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");

        return false;
    }

    return true;
}

/**
 * GraalVM's `native-image`: in `$JAVA_HOME/bin` when a GraalVM JDK is
 * configured, else on PATH. A plain JDK does not provide it.
 */
function resolveNativeImageExecutable(): ?string
{
    return findToolchainExecutable('JAVA_HOME', 'native-image') ?? findExecutable('native-image');
}

/** Does this backend have a native toolchain that builds an executable? */
function backendSupportsNative(string $backend): bool
{
    return \in_array($backend, ['php', 'jvm', 'dotnet'], true);
}

/**
 * Why `--static`, `--musl` or `--package` cannot be honoured before anything
 * is built, or null.
 *
 * Static verification is an ELF check, so the strict form is Linux-only. macOS
 * has no static libSystem and Windows PE always imports system DLLs; `--package`
 * is the portable answer there. The native builders are the only ones that
 * produce an executable to link.
 */
function nativeLinkProblem(bool $native, bool $static, bool $musl, bool $package = false): ?string
{
    if ($package && ! $native) {
        return '--package requires --native';
    }
    if (! $static && ! $musl) {
        return null;
    }
    if (! $native) {
        if ($static) {
            return '--static requires --native';
        }

        return '--musl requires --native';
    }
    if (\PHP_OS_FAMILY !== 'Linux') {
        if ($static) {
            return \PHP_OS_FAMILY === 'Darwin'
                ? '--static is not possible on macOS: every executable links libSystem.dylib; use --package to ship non-system libraries'
                : '--static is not possible on Windows: PE executables always import system DLLs; use --package to ship non-system DLLs';
        }

        return '--musl is only supported for native Linux builds';
    }
    if (findExecutable('readelf') === null) {
        $flag = $static ? '--static' : '--musl';

        return "{$flag} requires `readelf` on PATH to verify the native executable";
    }

    return null;
}

/**
 * Prove an executable has neither a dynamic loader nor shared-library entries.
 *
 * A static PIE still has a dynamic section for relocations, so `DT_NEEDED` is
 * the dependency test, not the presence of `.dynamic`; `PT_INTERP` is the
 * loader test. `readelf` is the same binutils the native toolchain already uses.
 */
function staticLinkingProblem(string $path): ?string
{
    $readelf = findExecutable('readelf');
    if ($readelf === null) {
        return 'cannot verify the executable is static: readelf is not on PATH';
    }

    $headers = runProcess([$readelf, '-l', $path]);
    if ($headers['exitCode'] !== 0) {
        return 'readelf could not read the executable: ' . \trim($headers['stderr']);
    }
    if (\preg_match('/^\s*INTERP\b/m', $headers['stdout']) === 1) {
        return 'the executable still requests a dynamic loader (PT_INTERP)';
    }

    $dynamic = runProcess([$readelf, '-d', $path]);
    if ($dynamic['exitCode'] === 0 && \preg_match('/\(NEEDED\)/', $dynamic['stdout']) === 1) {
        return 'the executable still has shared-library dependencies (DT_NEEDED)';
    }

    return null;
}

/**
 * Prove an executable uses musl rather than glibc.
 *
 * A dynamic executable names its loader in PT_INTERP, so a musl loader there is
 * conclusive. A static executable has no interpreter; glibc's static link still
 * carries versioned `GLIBC_*` symbols and, after stripping, glibc loader strings
 * that musl does not. This rejects what it can prove and lets the build through
 * when there is nothing to inspect.
 */
function muslLinkingProblem(string $path): ?string
{
    $readelf = findExecutable('readelf');
    if ($readelf === null) {
        return 'cannot verify the executable uses musl: readelf is not on PATH';
    }

    $headers = runProcess([$readelf, '-l', $path]);
    if ($headers['exitCode'] !== 0) {
        return 'readelf could not read the executable: ' . \trim($headers['stderr']);
    }
    if (\preg_match('/^\s*INTERP\b/m', $headers['stdout']) === 1) {
        if (\preg_match('/ld-musl[^\s\/]*\.so/', $headers['stdout']) !== 1) {
            return 'the executable requests a non-musl dynamic loader';
        }

        return null;
    }

    $versions = runProcess([$readelf, '-V', $path]);
    if ($versions['exitCode'] === 0 && \preg_match('/\bGLIBC_[0-9]/', $versions['stdout']) === 1) {
        return 'the executable references glibc symbol versions';
    }

    $glibc = staticGlibcProblem($path);
    if ($glibc !== null) {
        return $glibc;
    }

    return null;
}

/**
 * Reject static glibc, whose version section is absent but whose loader strings
 * remain. A static musl binary does not carry `GLIBC_TUNABLES` or glibc's
 * `ld.so.cache`/fatal-error strings; without this check a static glibc binary
 * with no version section would pass `--musl`.
 */
function staticGlibcProblem(string $path): ?string
{
    $readelf = findExecutable('readelf');
    if ($readelf === null) {
        return 'cannot check whether the static executable is musl: readelf is not on PATH';
    }

    $rodata = runProcess([$readelf, '-p', '.rodata', $path]);
    if ($rodata['exitCode'] !== 0) {
        return null;
    }
    if (\preg_match('/Fatal glibc error|glibc-ld\.so\.cache|GLIBC_TUNABLES/', $rodata['stdout']) === 1) {
        return 'the executable contains glibc runtime strings';
    }

    return null;
}

function buildNativeExecutable(
    string $outputRoot,
    string $backend,
    string $binaryName = 'moggi-app',
    bool $static = false,
    bool $musl = false,
): bool {
    if ($backend === 'php') {
        $built = Backend\Php\buildPhpNativeExecutable($outputRoot, 'moggi-app.phar', $binaryName);
    } elseif ($backend === 'jvm') {
        $built = buildJvmNativeExecutable($outputRoot, 'moggi-app.jar', $binaryName, $static, $musl);
    } elseif ($backend === 'dotnet') {
        $built = Backend\DotNet\buildDotNetNativeExecutable($outputRoot, 'moggi-app', $binaryName, $static, $musl);
    } else {
        \fwrite(STDERR, "error: --native is not supported for backend `{$backend}`\n");

        return false;
    }

    if (! $built) {
        return false;
    }

    $binary = $outputRoot . DIRECTORY_SEPARATOR . executableName($binaryName);
    if ($static) {
        $problem = staticLinkingProblem($binary);
        if ($problem !== null) {
            \fwrite(STDERR, "error: --static was requested, but {$binary} is not static: {$problem}\n");
            @\unlink($binary);

            return false;
        }
    }
    if ($musl) {
        $problem = muslLinkingProblem($binary);
        if ($problem !== null) {
            \fwrite(STDERR, "error: --musl was requested, but {$binary} is not linked against musl: {$problem}\n");
            @\unlink($binary);

            return false;
        }
    }

    return true;
}

/**
 * The `native-image` argv, including GraalVM's static and musl modes.
 *
 * GraalVM does not support a static glibc link; its fully static targets use
 * musl. `--musl` asks for the musl libc without requiring static linking, while
 * a static JVM executable necessarily selects it too.
 *
 * @return list<string>
 */
function jvmNativeImageCommand(
    string $nativeImage,
    string $jarName,
    string $binaryName,
    bool $static,
    bool $musl = false,
): array {
    $command = [$nativeImage];
    if ($static) {
        $command[] = '--static';
    }
    if ($static || $musl) {
        $command[] = '--libc=musl';
    }
    $command[] = '-jar';
    $command[] = $jarName;
    $command[] = '--no-fallback';
    $command[] = $binaryName;

    return $command;
}

function buildJvmNativeExecutable(
    string $outputRoot,
    string $jarName,
    string $binaryName,
    bool $static = false,
    bool $musl = false,
): bool
{
    $nativeImage = resolveNativeImageExecutable();
    if ($nativeImage === null) {
        \fwrite(STDERR, "error: native-image not found (install GraalVM or set JAVA_HOME)\n");

        return false;
    }

    $jarPath = $outputRoot . DIRECTORY_SEPARATOR . $jarName;
    if (! \is_file($jarPath)) {
        \fwrite(STDERR, "error: missing {$jarPath}\n");

        return false;
    }

    if ($static) {
        \fwrite(STDERR, "note: jvm --static uses GraalVM's musl libc mode (needs a musl C toolchain and static zlib)\n");
    } elseif ($musl) {
        \fwrite(STDERR, "note: jvm --musl uses GraalVM's musl libc mode (needs a musl C toolchain)\n");
    }

    $cmd = \implode(' ', \array_map('escapeshellarg', jvmNativeImageCommand(
        $nativeImage,
        $jarName,
        $binaryName,
        $static,
        $musl,
    )));
    $cwd = \getcwd();
    if (\chdir($outputRoot) === false) {
        \fwrite(STDERR, "error: cannot chdir to output directory {$outputRoot}\n");

        return false;
    }
    \passthru($cmd, $code);
    if ($cwd !== false) {
        \chdir($cwd);
    }

    if ($code !== 0) {
        \fwrite(STDERR, "error: native-image failed with exit code {$code}\n");

        return false;
    }

    return true;
}

/** @param list<string> $files */
function projectUsesModules(array $files): bool
{
    foreach ($files as $path) {
        try {
            $header = Modules\cachedModuleHeader($path);
        } catch (\Throwable) {
            continue;
        }

        if (Modules\headerIsModuleSource($header)) {
            return true;
        }
    }

    return false;
}

/**
 * @return array{
 *   input: string, output: ?string, mode: string, optimize: bool,
 *   backend: string, strip: bool, libDirs: list<string>,
 *   hostLibDirs: array<string, list<string>>, native: bool, unpacked: bool,
 *   static: bool, musl: bool, package: bool
 * }
 */
/** @param list<string> $argv */
function parseCompileArgs(array $argv): array
{
    $spec = compileSpec();

    if (wantsHelp($argv)) {
        echo commandHelp($spec);
        exit(0);
    }

    try {
        $options = parseArgs($argv, $spec);
        requireDirectories($options['lib'], '--lib');
        $backend = parseBackendValue($options['backend']);
        $hostLibDirs = [];
        foreach (hostLibraryFlags() as $hostBackend => $flag) {
            requireDirectories($options[$flag], '--' . $flag);
            if ($options[$flag] !== [] && $hostBackend !== $backend) {
                throw new \InvalidArgumentException(
                    "--{$flag} names the {$hostBackend} host tree; this build targets `{$backend}`",
                );
            }
            $hostLibDirs[$hostBackend] = $options[$flag];
        }
    } catch (\InvalidArgumentException $error) {
        \fwrite(STDERR, 'error: ' . $error->getMessage() . "\n\n" . $spec->help . "\n");
        exit(1);
    }

    $input = $options['positionals'][0] ?? null;
    if ($input === null) {
        \fwrite(STDERR, "error: compile requires <input-dir|source.mog>\n\n" . $spec->help . "\n");
        exit(1);
    }

    $output = $options['output'];
    if ($output === '') {
        \fwrite(STDERR, "error: -o requires a non-empty path\n\n" . $spec->help . "\n");
        exit(1);
    }

    $mode = 'php';
    foreach (printModeNames() as $flag) {
        if ($options[$flag]) {
            $mode = $flag;

            break;
        }
    }

    $native = (bool) $options['native'];
    $static = (bool) $options['static'];
    $musl = (bool) $options['musl'];
    $package = (bool) $options['package'];
    $linkProblem = nativeLinkProblem($native, $static, $musl, $package);
    if ($linkProblem !== null) {
        \fwrite(STDERR, "error: {$linkProblem}\n\n" . $spec->help . "\n");
        exit(1);
    }

    return [
        'input' => $input,
        'output' => $output,
        'mode' => $mode,
        'optimize' => ! $options['noOpt'],
        'backend' => $backend,
        'strip' => ! $options['noStrip'],
        'libDirs' => $options['lib'],
        'hostLibDirs' => $hostLibDirs,
        'native' => $native,
        'unpacked' => (bool) $options['unpacked'],
        'static' => $static,
        'musl' => $musl,
        'package' => $package,
    ];
}

/**
 * `moggi compile`'s command line: one input, the backend, the library roots, the
 * print modes.
 *
 * The print modes (`--tokens`, `--ast`, `--typed-ast`, `--ir`, `--opt-ir`) are
 * mutually exclusive in intent; if more than one is given the first
 * {@see printModeNames()} names wins, because a second would contradict the first.
 */
function compileUsage(): string
{
    return <<<HELP
    usage:
      moggi compile <input-dir|source.mog> [-o PATH] [options]

    Compile a directory (or one file) to a single deployable artifact. Without
    -o, the artifact is named after the entry source file.

    This writes the program; it does not start it. Run what it wrote —
    `php out/main.php` (--backend php), `java -jar out/moggi-app.jar` (jvm),
    `dotnet out/moggi-app.dll` (dotnet), or the executable `--native` produced.
    `moggi run` does both for a target the package declares.

    options:
      --backend B      compile target: php, jvm, dotnet (default: php)
      -o PATH          the artifact to write (with --unpacked, an output directory)
      --lib PATH       a Moggi library root: modules are looked up here. Repeatable.
      --lib-composer PATH
                       host PHP libraries: a Composer project, or its `vendor/`
                       directory, whose autoloader the artifact carries.
                       Repeatable.
      --lib-maven PATH host JVM libraries: a directory of jars, as
                       `mvn dependency:copy-dependencies` resolves them.
                       Repeatable.
      --lib-nuget PATH host .NET libraries: a directory of DLLs, as NuGet
                       resolves them. A `.json` type sidecar beside them is
                       what scopes a third-party CLR type to its own assembly.
                       Repeatable.
      --unpacked       keep the generated tree on disk instead of packaging
      --native         build a native executable
      --static         make a native executable fully static (Linux only; jvm
                       uses GraalVM's musl mode and dotnet uses the musl
                       runtime pack; both need a musl C toolchain and static
                       zlib)
      --musl           link a native executable against musl libc (Linux only;
                       jvm uses GraalVM's musl mode; dotnet publishes for
                       linux-musl-<arch>; php's micro runtime is already musl)
      --package        write <artifact>.bundle/ beside the executable: the
                       executable and its non-system shared libraries in one
                       directory, relinked to load them from there. Use this
                       on macOS or Windows, where a fully static build is not
                       possible, or when a static build is not wanted
      --no-opt         skip optimizations when generating code
      --no-strip       keep bindings unreachable from `main`
      --no-cache       bypass the on-disk compile cache for this run
      --tokens         print the token stream
      --ast            print the parsed AST
      --typed-ast      print the type-checked AST
      --ir             print IR before optimization
      --opt-ir         print optimized IR
      -h, --help       show this help
    HELP;
}

function compileSpec(): CommandSpec
{
    $printModes = \array_map(
        static fn (string $flag): array => ['name' => $flag],
        printModeNames(),
    );

    return new CommandSpec('compile', compileUsage(), [
        ...$printModes,
        ['name' => 'noOpt'],
        ['name' => 'native'],
        ['name' => 'static'],
        ['name' => 'musl'],
        ['name' => 'package'],
        ['name' => 'unpacked'],
        ['name' => 'strip'],
        ['name' => 'noStrip'],
        ['name' => 'noCache'],
        ['name' => 'backend', 'value' => true],
        ['name' => 'lib', 'value' => true, 'repeat' => true],
        ...\array_map(
            static fn (string $flag): array => ['name' => $flag, 'value' => true, 'repeat' => true],
            \array_values(hostLibraryFlags()),
        ),
    ]);
}

/**
 * The host-library flag each backend reads, keyed by backend.
 *
 * One flag per package manager, not per target: Composer, Maven and NuGet each resolve their
 * dependencies into their own artifact shape, so the flag names the resolver whose output the
 * compile is being handed.
 *
 * @return array<string, string>
 */
function hostLibraryFlags(): array
{
    return ['php' => 'lib-composer', 'jvm' => 'lib-maven', 'dotnet' => 'lib-nuget'];
}

function removeOutputTree(string $dir): void
{
    if (! \is_dir($dir)) {
        return;
    }

    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
        $file->isDir() ? @\rmdir($file->getPathname()) : @\unlink($file->getPathname());
    }
    @\rmdir($dir);
}

/**
 * @param list<string> $appArgs
 */
function jarManifestHasMainClass(string $jarPath): bool
{
    $zip = new \ZipArchive();
    if ($zip->open($jarPath) !== true) {
        return false;
    }
    $manifest = $zip->getFromName('META-INF/MANIFEST.MF');
    $zip->close();
    if (! \is_string($manifest) || $manifest === '') {
        return false;
    }

    return \preg_match('/^Main-Class:\s*\S+/mi', $manifest) === 1;
}

function executeBuiltApp(
    string $outputRoot,
    string $backend,
    ?string $entryRelative,
    array $appArgs = [],
    bool $native = false,
): int {
    if ($backend === 'jvm') {
        if ($native) {
            $binary = $outputRoot . DIRECTORY_SEPARATOR . executableName('moggi-app');
            if (! \is_file($binary)) {
                \fwrite(STDERR, "error: missing {$binary}\n");

                return 1;
            }
            $cmd = \array_merge([$binary], $appArgs);
            $cmdLine = \implode(' ', \array_map('escapeshellarg', $cmd));
            \passthru($cmdLine, $code);

            return $code;
        }
        $jar = $outputRoot . DIRECTORY_SEPARATOR . 'moggi-app.jar';
        if (! \is_file($jar)) {
            \fwrite(STDERR, "error: missing {$jar}\n");

            return 1;
        }
        if (! jarManifestHasMainClass($jar)) {
            \fwrite(STDERR, "error: no entry `main` found to run\n");

            return 1;
        }
        $java = \getenv('JAVA_HOME')
            ? (\rtrim((string) \getenv('JAVA_HOME'), '/\\') . '/bin/java')
            : 'java';
        $cmd = \array_merge([$java, '-jar', $jar], $appArgs);
        $cmdLine = \implode(' ', \array_map('escapeshellarg', $cmd));
        \passthru($cmdLine, $code);

        return $code;
    }

    if ($backend === 'dotnet') {
        if ($native) {
            $binary = $outputRoot . DIRECTORY_SEPARATOR . executableName('moggi-app');
            if (! \is_file($binary)) {
                \fwrite(STDERR, "error: missing {$binary}\n");

                return 1;
            }
            $cmd = \array_merge([$binary], $appArgs);
            $cmdLine = \implode(' ', \array_map('escapeshellarg', $cmd));
            \passthru($cmdLine, $code);

            return $code;
        }
        $dll = $outputRoot . DIRECTORY_SEPARATOR . 'moggi-app.dll';
        if (! \is_file($dll)) {
            \fwrite(STDERR, "error: missing {$dll}\n");

            return 1;
        }
        $dotnet = Backend\DotNet\resolveDotnetExecutable();
        if ($dotnet === null) {
            \fwrite(STDERR, "error: dotnet SDK not found (install dotnet-sdk_8 or set DOTNET_ROOT)\n");

            return 1;
        }
        $cmd = \array_merge([$dotnet, $dll], $appArgs);
        $cmdLine = \implode(' ', \array_map('escapeshellarg', $cmd));
        \passthru($cmdLine, $code);

        return $code;
    }

    if ($backend === 'php') {
        if ($native) {
            $binary = $outputRoot . DIRECTORY_SEPARATOR . executableName('moggi-app');
            if (! \is_file($binary)) {
                \fwrite(STDERR, "error: missing {$binary}\n");

                return 1;
            }
            $cmd = \array_merge([$binary], $appArgs);
            $cmdLine = \implode(' ', \array_map('escapeshellarg', $cmd));
            \passthru($cmdLine, $code);

            return $code;
        }
        if ($entryRelative === null || $entryRelative === '') {
            \fwrite(STDERR, "error: no entry `main` found to run\n");

            return 1;
        }
        $phpFile = $outputRoot . DIRECTORY_SEPARATOR . \str_replace('/', DIRECTORY_SEPARATOR, $entryRelative);
        if (! \is_file($phpFile)) {
            \fwrite(STDERR, "error: missing entry file {$phpFile}\n");

            return 1;
        }
        $php = resolvePhpInterpreter();
        if ($php === null) {
            \fwrite(STDERR, "error: no PHP interpreter to run generated code (build with --native, or put `php` on PATH)\n");

            return 1;
        }
        $cmd = \array_merge([$php, $phpFile], $appArgs);
        $cmdLine = \implode(' ', \array_map('escapeshellarg', $cmd));
        \passthru($cmdLine, $code);

        return $code;
    }

    \fwrite(STDERR, "error: cannot run backend `{$backend}`\n");

    return 1;
}

/**
 * The PHP that runs generated code: this process when it has one, else a bundled
 * or on-`PATH` `php`.
 *
 * A micro SAPI runtime has no command line and cannot start a second process, so
 * `PHP_BINARY` is empty in a native binary; with `--native` there is nothing to
 * interpret, which is the other way to run generated code.
 */
function resolvePhpInterpreter(): ?string
{
    if (PHP_BINARY !== '') {
        return PHP_BINARY;
    }

    $lib = bundledStdlibLibPath();
    if ($lib !== null) {
        $bundled = \dirname($lib) . '/runtime/php/bin/' . executableName('php');
        if (\is_file($bundled)) {
            return $bundled;
        }
    }

    return findExecutable('php');
}

function runCompileCommand(array $argv): int
{
    $options = parseCompileArgs($argv);
    $input = $options['input'];

    if (! \is_file($input) && ! \is_dir($input)) {
        \fwrite(STDERR, "error: not a file or directory: {$input}\n");

        return 1;
    }

    Modules\clearHostLibraryRoots();
    foreach (hostLibraryFlags() as $hostBackend => $hostFlag) {
        if ($options['hostLibDirs'][$hostBackend] === []) {
            continue;
        }
        try {
            Modules\registerHostLibraryRoots($hostBackend, $options['hostLibDirs'][$hostBackend]);
        } catch (TypeError $e) {
            \fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");

            return 1;
        }
    }

    if ($options['mode'] !== 'php') {
        return compileSingleFile($input, $options);
    }

    $result = runCompile(
        $input,
        $options['output'],
        $options['optimize'],
        $options['backend'],
        $options['strip'],
        $options['libDirs'],
        $options['native'],
        $options['unpacked'],
        $options['static'],
        $options['musl'],
        $options['package'],
    );

    return $result['exitCode'];
}

/**
 * Refuse a PHP compile whose project declares an extension its host cannot load.
 *
 * A `foreign php` declaration is verified against the host, and a host without
 * the extension cannot answer for the symbol — worse, a program that reaches
 * the call dies at run time. So the requirement is a compile-time contract, not
 * a note printed after an install.
 *
 * Only a project with exactly one descriptor at the compile input's root is
 * checked: compiling a single file (a test fixture, an example) has no project
 * to make promises for, and the descriptor is the only place `[php.extensions]`
 * can be declared.
 */
function compileExtensionRequirement(string $inputPath, bool $native = false): ?string
{
    $dir = \is_dir($inputPath) ? $inputPath : \dirname($inputPath);
    $descriptors = \glob($dir . '/*.moggi') ?: [];
    if (\count($descriptors) !== 1) {
        return null;
    }

    try {
        $descriptor = readDescriptor($descriptors[0]);
        $lock = readLock(lockPath($descriptors[0])) ?? ['packages' => []];
    } catch (\Throwable $error) {
        return 'cannot read the project descriptor: ' . $error->getMessage();
    }

    $descriptors = phpExtensionDescriptors($descriptor, $lock);
    $problems = phpExtensionHostProblems($descriptors);
    $problems = [...$problems, ...lockDrift($dir, declaredExtensions($dir))];
    if ($native) {
        foreach (\Moggi\Registry\phpExtensionProblems($descriptors)['blocking'] as $name) {
            $problems[] = "php extension `{$name}` is not in the runtime a --native build uses"
                . ' — run `moggi runtime php native`, or build without --native';
        }
    }
    if ($problems === []) {
        return null;
    }

    return "this project needs PHP extensions its host does not provide:\n  - "
        . \implode("\n  - ", $problems)
        . "\nthese are compile-time requirements: the compiler verifies each `foreign php` import"
        . " against the PHP that will run the program";
}

/**
 * Compile one file for introspection, writing the result to stdout (or to
 * `-o FILE` when a path is given, which is only meaningful for dump targets).
 *
 * @param array<string, mixed> $options
 */
function compileSingleFile(string $input, array $options): int
{
    if (\is_dir($input)) {
        \fwrite(STDERR, "error: introspection requires a single .mog file, got directory {$input}\n");

        return 1;
    }

    try {
        registerLibraryRoots($options['libDirs']);

        $header = cachedModuleHeader($input);
        $entryModule = \is_string($header['module'] ?? null) ? $header['module'] : 'Main';
        $context = CompilationContext::for(
            $options['backend'],
            CompilePurpose::Executable,
            [$entryModule],
            $options['libDirs'],
            [$input],
        );
        $output = compileFile($input, $options['mode'], $options['optimize'], null, $options['backend'], $context);
    } catch (LexError|ParseError|TypeError $e) {
        \fwrite(STDERR, $e->display());

        return 1;
    } catch (\RuntimeException $e) {
        \fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }

    if (\is_array($output)) {
        $primary = [];
        foreach ($output as $rel => $bytes) {
            if (! \str_ends_with((string) $rel, '.moggi.map')) {
                $primary[$rel] = $bytes;
            }
        }
        if (\count($primary) !== 1) {
            \fwrite(STDERR, "error: output has multiple files; pass -o <output-dir>\n");

            return 1;
        }
        $output = \reset($primary);
    }

    if ($options['output'] !== null) {
        if (@\file_put_contents($options['output'], $output) === false) {
            \fwrite(STDERR, "error: cannot write {$options['output']}\n");

            return 1;
        }

        return 0;
    }

    echo $output;

    return 0;
}
