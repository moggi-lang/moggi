<?php declare(strict_types=1);

/**
 * The derived runtime cache key names every build input, including the release
 * of a PIE extension that spc would otherwise resolve from Packagist.
 *
 * Checks cover the pin, its agreement with the ext-parallel the bundled PHP
 * installs, and that a different (or missing) release keys another runtime.
 */

$root = __DIR__;
while (! \is_file($root . '/packaging/runtimes.php') && \dirname($root) !== $root) {
    $root = \dirname($root);
}
require $root . '/packaging/runtimes.php';

use function Moggi\Dist\derivedRuntimeKey;
use function Moggi\Dist\loadRuntimeConfig;

use const Moggi\Dist\PARALLEL_PACKAGE;

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) {
        throw new \RuntimeException($message);
    }
};

$config = loadRuntimeConfig();
$target = 'linux-x86_64';

$pinned = $config['runtimes']['php-native']['build']['extensionVersions']['parallel'] ?? null;
$assert(
    \is_string($pinned) && $pinned !== '',
    'the micro runtime pins the PIE release spc resolves: ' . \var_export($pinned, true),
);
$assert(
    \str_ends_with(PARALLEL_PACKAGE, ':' . \ltrim((string) $pinned, 'vV')),
    'the micro runtime and the bundled PHP must ship the same ext-parallel release',
);

$key = derivedRuntimeKey('php-native', $target, $config);
$assert(
    $key === derivedRuntimeKey('php-native', $target, $config),
    'one recipe must key one runtime: ' . $key,
);

$bumped = $config;
$bumped['runtimes']['php-native']['build']['extensionVersions']['parallel'] = '1.2.15';
$assert(
    derivedRuntimeKey('php-native', $target, $bumped) !== $key,
    'another spc-resolved release is another build, so the key has to change',
);

$unpinned = $config;
unset($unpinned['runtimes']['php-native']['build']['extensionVersions']);
$assert(
    derivedRuntimeKey('php-native', $target, $unpinned) !== $key,
    'a recipe that pins no release must not key the same as one that does',
);

\fwrite(STDOUT, "derived runtime key: {$checks} checks passed\n");
