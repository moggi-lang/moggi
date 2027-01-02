<?php declare(strict_types=1);

namespace Moggi\Backend\Jvm;

use function Moggi\Backend\Jvm\Dependencies\mergeDemandClasspathJars;

use function Moggi\Backend\Jvm\Naming\moduleInternalName;
use function Moggi\Debug\sourceMapFrames;

/**
 * JVM build finalization: assemble the collected classfiles into a runnable JAR.
 *
 * Mirrors the PHP `packagePhpOutput` and .NET `packageDotNetOutput`: the backend
 * class only collects build inputs, and this module turns the output directory
 * into the deployable artifact (with `--unpacked` leaving the class tree on
 * disk instead).
 */

/**
 * Whether an unpacked tree cannot hold this class on the given host. Windows reserves `CON`,
 * `PRN`, `AUX`, `NUL`, `COM1`–`COM9` and `LPT1`–`LPT9` as device names, extension included:
 * `moggi/rt/Con.class` opens the console rather than a file, and a module named `Con` collides the
 * same way. `$family` defaults to this host and is explicit so the rule can be checked off Windows.
 */
function unrepresentableClassName(string $internal, ?string $family = null): bool
{
    if (($family ?? \PHP_OS_FAMILY) !== 'Windows') {
        return false;
    }

    return \in_array(
        \strtoupper(\explode('.', \basename($internal))[0]),
        ['CON', 'PRN', 'AUX', 'NUL', 'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7',
            'COM8', 'COM9', 'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9'],
        true,
    );
}

/**
 * Split a class map for an unpacked tree: `tree` is what the filesystem can name, `jar` is what it
 * cannot, which is written to `moggi-classes.jar` beside the tree so the classpath can still reach
 * it.
 *
 * @param array<string, string> $classes
 * @return array{tree: array<string, string>, jar: array<string, string>}
 */
function splitUnpackedClasses(array $classes, ?string $family = null): array
{
    $tree = [];
    $jar = [];
    foreach ($classes as $internal => $bytes) {
        if (! \is_string($bytes) || $bytes === '') {
            continue;
        }
        if (unrepresentableClassName($internal, $family)) {
            $jar[$internal] = $bytes;
        } else {
            $tree[$internal] = $bytes;
        }
    }

    return ['tree' => $tree, 'jar' => $jar];
}

/**
 * @param array<string, mixed> $options unpacked?, jarName?, entryModule?
 */
function packageJvmOutput(string $outputRoot, array $options = []): void
{
    $classes = languageRuntime() + platformRuntime();
    $resources = [];
    $frameRows = [];
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($outputRoot, \FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if (! $file->isFile()) {
            continue;
        }
        $full = $file->getPathname();
        $rel = \substr($full, \strlen(\rtrim($outputRoot, DIRECTORY_SEPARATOR)) + 1);
        $rel = \str_replace('\\', '/', $rel);
        if (\str_ends_with($rel, '.jar') || \str_contains(\basename($rel), '.tmp.')) {
            continue;
        }
        if ($file->getExtension() === 'class') {
            $internal = \preg_replace('/\.class$/', '', $rel) ?? $rel;
            $classes[$internal] = \file_get_contents($full);

            continue;
        }
        if (\str_ends_with($rel, '.moggi.map')) {
            $raw = (string) \file_get_contents($full);
            foreach (sourceMapFrames($raw) as $frame) {
                $key = (string) ($frame['class'] ?? '')
                    . '#' . (string) ($frame['method'] ?? '')
                    . '#' . (int) ($frame['line'] ?? 0);
                $text = (string) ($frame['text'] ?? '');
                if ($text !== '') {
                    $frameRows[] = [
                        'key' => $key,
                        'text' => $text,
                        'symbol' => (string) ($frame['symbol'] ?? ''),
                        'path' => (string) ($frame['path'] ?? ''),
                        'line' => (int) ($frame['line'] ?? 0),
                        'col' => (int) ($frame['col'] ?? 0),
                    ];
                }
            }
        }
    }

    $classes['moggi/rt/Frames'] = buildFrames($frameRows);

    $entry = $options['entryModule'] ?? null;
    $mainClass = null;
    if (\is_string($entry) && $entry !== '') {
        $mainClass = \str_replace('/', '.', moduleInternalName($entry));
    } elseif (isset($classes['moggi/Main'])) {
        $mainClass = 'moggi.Main';
    }

    mergeDemandClasspathJars($classes, $resources);

    if (! empty($options['unpacked'])) {
        $split = splitUnpackedClasses($classes);
        if ($split['jar'] !== []) {
            writeJar($outputRoot . DIRECTORY_SEPARATOR . 'moggi-classes.jar', $split['jar']);
        }
        foreach ($split['tree'] as $internal => $bytes) {
            $dst = $outputRoot . DIRECTORY_SEPARATOR
                . \str_replace('/', DIRECTORY_SEPARATOR, $internal) . '.class';
            $dstDir = \dirname($dst);
            if (! \is_dir($dstDir) && ! \mkdir($dstDir, 0777, true) && ! \is_dir($dstDir)) {
                throw new \RuntimeException("cannot create {$dstDir}");
            }
            \file_put_contents($dst, $bytes);
        }

        return;
    }

    $jarName = $options['jarName'] ?? 'moggi-app.jar';
    $jarPath = $outputRoot . DIRECTORY_SEPARATOR . $jarName;
    writeJar($jarPath, $classes, $mainClass, $resources);
}

/**
 * Build a runnable JAR (ZIP) from classfile bytes (+ optional resource files for native embed).
 *
 * @param array<string, string> $classes internalName => bytes (e.g. moggi/rt/RT)
 * @param array<string, string> $resources jarEntryPath => bytes
 * @param ?string $mainClass dotted Main-Class (e.g. moggi.App)
 */
function writeJar(string $jarPath, array $classes, ?string $mainClass = null, array $resources = []): void
{
    $dir = \dirname($jarPath);
    if ($dir !== '' && $dir !== '.' && ! \is_dir($dir) && ! @\mkdir($dir, 0777, true) && ! \is_dir($dir)) {
        throw new \RuntimeException("cannot create jar directory {$dir}");
    }

    $tmpPath = $jarPath . '.tmp.' . \getmypid() . '.' . \bin2hex(\random_bytes(4));
    if (\is_file($tmpPath)) {
        @\unlink($tmpPath);
    }

    $zip = new \ZipArchive();
    $opened = $zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    if ($opened !== true) {
        throw new \RuntimeException("cannot create jar {$tmpPath} (ZipArchive status {$opened})");
    }

    try {
        $manifest = "Manifest-Version: 1.0\r\nCreated-By: Moggi\r\n";
        if ($mainClass !== null && $mainClass !== '') {
            $manifest .= "Main-Class: {$mainClass}\r\n";
        }
        $manifest .= "\r\n";
        if (! $zip->addFromString('META-INF/MANIFEST.MF', $manifest)) {
            throw new \RuntimeException("cannot write jar manifest into {$tmpPath}");
        }

        foreach ($classes as $internal => $bytes) {
            if (! $zip->addFromString($internal . '.class', $bytes)) {
                throw new \RuntimeException("cannot add class {$internal} to {$tmpPath}");
            }
        }
        foreach ($resources as $entry => $bytes) {
            $name = \ltrim(\str_replace('\\', '/', $entry), '/');
            if (! $zip->addFromString($name, $bytes)) {
                throw new \RuntimeException("cannot add resource {$name} to {$tmpPath}");
            }
        }

        if (! $zip->close()) {
            throw new \RuntimeException("cannot finalize jar {$tmpPath}");
        }
    } catch (\Throwable $e) {
        try {
            @$zip->unchangeAll();
            @$zip->close();
        } catch (\Throwable) {
        }
        @\unlink($tmpPath);

        throw $e;
    }

    if (\is_file($jarPath) && ! @\unlink($jarPath)) {
        @\unlink($tmpPath);

        throw new \RuntimeException("cannot replace existing jar {$jarPath}");
    }
    if (! @\rename($tmpPath, $jarPath)) {
        @\unlink($tmpPath);

        throw new \RuntimeException("cannot move jar into place at {$jarPath}");
    }
}
