<?php declare(strict_types=1);

require_once __DIR__ . '/../../../src/paths.php';

/**
 * Drop what the compiler memoized for the case that just finished.
 *
 * Cases are separate projects that never recur, so their own checked modules
 * are pure retention; the shared dependency closures stay memoized under an
 * LRU cap, because every case shares them.
 */
function releaseCaseMemos(): void
{
    if (! \class_exists(\Moggi\Modules\ProjectCache::class)) {
        return;
    }

    \Moggi\Modules\ProjectCache::releaseProjectCheckedModules();
}

function removeDirectory(string $path): void
{
    if (! \is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if ($item->isLink() || $item->isFile()) {
            @\unlink($item->getPathname());

            continue;
        }

        if ($item->isDir()) {
            @\rmdir($item->getPathname());
        }
    }

    @\rmdir($path);
}

/** The compiler's cache root, read without loading the compiler, so a case that only spawns `moggi.php` can still seed. */
function testCacheBaseDir(): string
{
    $override = \getenv('MOGGI_CACHE_DIR');
    if (\is_string($override) && $override !== '') {
        return \rtrim($override, '/');
    }
    $cwd = \getcwd();

    return ($cwd === false ? '.' : $cwd) . '/.moggi';
}

/**
 * Give a case's private cache the standard library's products (hard-linked from the run's cache),
 * so the case pays only for its own modules. Nothing derived from the case's sources is copied.
 */
function seedCacheDir(string $dir): void
{
    $off = \getenv('MOGGI_NO_CACHE');
    if (\is_string($off) && $off !== '' && $off !== '0') {
        return;
    }

    $source = testCacheBaseDir();
    if ($source === \rtrim($dir, '/')) {
        return;
    }

    $fingerprint = $source . '/fingerprint';
    if (\is_file($fingerprint)) {
        @\mkdir($dir, 0700, true);
        @\copy($fingerprint, $dir . '/fingerprint');
    }

    // The stdlib mirrors under `lib/`; the other bundled libraries mirror
    // under `libraries/`. Both trees are seeded so a case's private cache finds
    // every library product the run cache already holds.
    foreach (['lib', 'libraries'] as $mirror) {
        foreach (\Moggi\Paths\globPaths($source . '/compile/*/' . $mirror, \GLOB_ONLYDIR) as $libraries) {
            $backend = \basename(\dirname($libraries));
            hardlinkTree($libraries, $dir . '/compile/' . $backend . '/' . $mirror);
        }
    }

    foreach (\Moggi\Paths\globPaths($source . '/compile/artifacts/stdlib-index*.blob') as $blob) {
        $target = $dir . '/compile/artifacts/' . \basename($blob);
        @\mkdir(\dirname($target), 0700, true);
        if (! @\link($blob, $target)) {
            @\copy($blob, $target);
        }
    }
}

/** Link (or, when linking fails, copy) a whole tree under `$target`. */
function hardlinkTree(string $source, string $target): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $item) {
        $relative = \substr($item->getPathname(), \strlen($source) + 1);
        $destination = $target . '/' . $relative;
        if ($item->isDir()) {
            @\mkdir($destination, 0700, true);

            continue;
        }

        @\mkdir(\dirname($destination), 0700, true);
        if (! @\link($item->getPathname(), $destination)) {
            @\copy($item->getPathname(), $destination);
        }
    }
}

/**
 * A unique temporary directory; throws `TestFailure` when none can be created.
 *
 * Always `/`-spelled, even where `sys_get_temp_dir()` answers with `\`
 * (Windows): every scan in the compiler returns `/`-spelled paths, so a test
 * that joins onto this root with `/` compares equal to what a scan found.
 * PHP opens `/`-spelled paths on every host.
 *
 * A case that seeds its cache pays a copy of the library tree across filesystems;
 * `seedCacheDir()` links where it can.
 */
function createTempDir(string $prefix): string
{
    $bases = [\rtrim(\str_replace('\\', '/', (string) \sys_get_temp_dir()), '/')];

    foreach ($bases as $base) {
        if (! \is_dir($base) && ! @\mkdir($base, 0700, true) && ! \is_dir($base)) {
            continue;
        }
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $dir = $base . '/' . $prefix . '-' . \getmypid() . '-' . \bin2hex(\random_bytes(8));
            if (@\mkdir($dir, 0700)) {
                return $dir;
            }
        }
    }

    throw new TestFailure("{$prefix}: cannot create a unique temporary directory");
}
