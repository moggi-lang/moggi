<?php declare(strict_types=1);

namespace Moggi\Dist;

require_once __DIR__ . '/../src/registry/descriptor.php';
require_once __DIR__ . '/../src/registry/extensions.php';

use function Moggi\Registry\normalizeExtensionName;
use function Moggi\Registry\parsePhpExtensionEntry;
use function Moggi\Registry\requirementSections;

/**
 * The PHP extension contract of a distribution.
 *
 * A distribution ships its packages as sources, so the extensions a bundled PHP
 * must carry are *derived* from the descriptors it ships plus the extensions
 * the compiler itself needs, rather than kept in a list beside the runtime's
 * version. `dist/runtimes.json` records what the runtime was built with, and
 * `assertRuntimeExtensionsDeclared` refuses a build where the two have drifted.
 * A prepared runtime writes the set it actually loads into `extensions.json`, so
 * a client can check a package's requirements against the runtime instead of
 * guessing.
 */

/**
 * The file a prepared runtime records its extension set in, beside its binary.
 *
 * A distribution is the only place that knows what a runtime was built with, so
 * it writes it down: the client then checks a package's `[php] extension`
 * requirements against the *actual* set rather than assuming it. The name is
 * shared with `Moggi\Registry\EXTENSION_MANIFEST`.
 */
const EXTENSION_MANIFEST = 'extensions.json';

/** The directories a distribution bundles as installable packages. */
const DISTRIBUTION_PACKAGE_DIRS = ['libraries'];

/**
 * Extensions the compiler itself needs, independent of package requirements.
 *
 * The parser uses `ctype_*`, and the PHP backend dependency scanner uses
 * `token_get_all()`. A runtime that satisfies every package but lacks these
 * cannot run `bin/moggi` at all, so they belong in the derived contract.
 */
const COMPILER_REQUIRED_EXTENSIONS = ['ctype', 'tokenizer'];

/**
 * Extensions a distribution does not build into its PHP.
 *
 * Each needs a native library of its own and only the package declaring it calls
 * it, so a project that depends on that package installs it with
 * `moggi runtime php install-ext`. The requirement stays declared, so a compile
 * keeps refusing until it is installed. Names as PHP reports them.
 */
const SEPARATELY_INSTALLABLE_EXTENSIONS = ['secp256k1'];

/**
 * The requirement sections of every package descriptor a distribution bundles.
 *
 * A distribution ships its packages as sources, so each `<name>.moggi` travels
 * with the tree it describes and its `[requires.<role>.php]` sections are read
 * from there. What a runtime is built with is therefore derived from what the
 * distribution actually carries, not from a list kept beside the runtime's
 * version.
 *
 * @return array<string, array<string, list<string>>> label => section => entries
 */
function distributionPackageRequirements(): array
{
    $repo = \dirname(distRoot());
    $packages = [];
    foreach (DISTRIBUTION_PACKAGE_DIRS as $relative) {
        foreach (packageDescriptorFiles($repo . '/' . $relative) as $file) {
            $ini = @\parse_ini_string((string) \file_get_contents($file), true, \INI_SCANNER_RAW);
            if (! \is_array($ini)) {
                throw new \RuntimeException("cannot read the package descriptor {$file}");
            }
            $name = \trim((string) ($ini['package']['name'] ?? ''));
            $packages[$name === '' ? \basename($file, '.moggi') : $name] = requirementSections($ini);
        }
    }
    \ksort($packages, \SORT_STRING);

    return $packages;
}

/**
 * Every `<name>.moggi` a bundled package root carries, at any depth.
 *
 * @return list<string>
 */
function packageDescriptorFiles(string $dir): array
{
    if (! \is_dir($dir)) {
        return [];
    }
    $files = [];
    $walk = static function (string $current) use (&$walk, &$files): void {
        foreach (\scandir($current) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $current . '/' . $entry;
            if (\is_dir($path)) {
                $walk($path);
            } elseif (\str_ends_with($entry, '.moggi')) {
                $files[] = $path;
            }
        }
    };
    $walk($dir);
    \sort($files, \SORT_STRING);

    return $files;
}

/**
 * The PHP extensions a distribution's runtime must carry.
 *
 * A package declares what its compiled program calls at run time, and the
 * compiler has its own requirements (`ctype`, `tokenizer`). Because a
 * distribution ships its packages as sources, the set a bundled PHP must carry
 * is derived rather than kept in a list beside the runtime's version.
 *
 * `SEPARATELY_INSTALLABLE_EXTENSIONS` is left out; their packages declare them,
 * so a compile is refused until `install-ext` has put one in.
 *
 * @return list<string>
 */
function distributionPhpExtensions(): array
{
    $names = [];
    foreach (distributionPackageRequirements() as $sections) {
        foreach ($sections['php.extensions'] ?? [] as $entry) {
            $name = parsePhpExtensionEntry((string) $entry)['name'];
            if ($name === '') {
                continue;
            }
            $key = normalizeExtensionName($name);
            if (\in_array($key, SEPARATELY_INSTALLABLE_EXTENSIONS, true)) {
                continue;
            }
            $names[$key] = $name;
        }
    }
    foreach (COMPILER_REQUIRED_EXTENSIONS as $name) {
        $names[normalizeExtensionName($name)] = $name;
    }

    return extensionNamesSorted($names);
}

/**
 * Extension names, keyed case-folded by the caller, in comparison order.
 *
 * @param array<string, string> $names folded name => the spelling to display
 * @return list<string>
 */
function extensionNamesSorted(array $names): array
{
    $values = \array_values($names);
    \usort($values, static fn (string $a, string $b): int => \strcasecmp($a, $b));

    return $values;
}

/**
 * The required extensions a runtime's loaded-module list does not provide.
 *
 * PHP compares module names case-insensitively, so the check folds case too.
 *
 * @param list<string> $required
 * @param list<string> $loaded
 * @return list<string>
 */
function missingPhpExtensions(array $required, array $loaded): array
{
    $present = [];
    foreach ($loaded as $name) {
        $present[normalizeExtensionName((string) $name)] = true;
    }
    $missing = [];
    foreach ($required as $name) {
        if (! isset($present[normalizeExtensionName((string) $name)])) {
            $missing[] = (string) $name;
        }
    }

    return $missing;
}

/**
 * Refuse a prepared runtime that does not carry every required extension.
 *
 * @param list<string> $required
 * @param list<string> $loaded
 * @param list<string> $compiledIn
 */
function assertPhpRuntimeExtensions(array $required, array $loaded, array $compiledIn, string $target): void
{
    $missing = missingPhpExtensions($required, $loaded);
    if ($missing === []) {
        return;
    }

    throw new \RuntimeException(
        'the PHP runtime for ' . $target . ' has no ' . \implode(', ', $missing)
        . ' (compiled in: ' . \implode(' ', $compiledIn) . ')',
    );
}

/**
 * Refuse a distribution whose built extension set is missing a required one.
 *
 * `dist/runtimes.json` records what the bundled PHP is built with; the set the
 * packages and the compiler need is derived from the tree. A runtime may carry
 * *more* than that (an extension users are expected to call, a wider baseline),
 * but never less — a missing one is a compile-time requirement the runtime
 * cannot satisfy, so it is a hard assembly failure. It does not require
 * `SEPARATELY_INSTALLABLE_EXTENSIONS`.
 */
function assertRuntimeExtensionsDeclared(array $config): void
{
    $declared = [];
    foreach ((array) ($config['runtimes']['php']['extensions'] ?? []) as $name) {
        $declared[normalizeExtensionName((string) $name)] = (string) $name;
    }
    $declaredList = extensionNamesSorted($declared);
    $missing = missingPhpExtensions(distributionPhpExtensions(), $declaredList);
    if ($missing === []) {
        return;
    }

    throw new \RuntimeException(
        'the bundled PHP is built without extensions the distribution requires: missing ['
        . \implode(', ', $missing) . ']; dist/runtimes.json lists [' . \implode(', ', $declaredList) . ']',
    );
}

/**
 * Whether two extension lists name the same set, case-insensitively.
 *
 * @param list<string> $a
 * @param list<string> $b
 */
function extensionSetsEqual(array $a, array $b): bool
{
    $fold = static function (array $names): array {
        $set = \array_map(normalizeExtensionName(...), $names);
        \sort($set, \SORT_STRING);

        return $set;
    };

    return $fold($a) === $fold($b);
}

/**
 * The configure flags a from-source PHP build is driven by.
 *
 * The name-to-recipe seam: the extension set above is derived, and this is the
 * one place a name becomes build input. The flags are still written by hand in
 * `dist/runtimes.json`; when the recipe catalog replaces them, this body is the
 * only thing that changes.
 *
 * @param list<string> $extensions the derived set, in comparison order
 * @return list<string>
 */
function extensionBuildFlags(array $extensions, array $config): array
{
    $flags = \array_values(\array_map('strval', (array) ($config['runtimes']['php']['configureFlags'] ?? [])));
    if ($extensions !== [] && $flags === []) {
        throw new \RuntimeException(
            'the bundled PHP needs ' . \implode(', ', $extensions) . ' but no configure flags are declared for it',
        );
    }

    return $flags;
}

/**
 * Record what a prepared runtime carries: its extension set, and for a PHP
 * runtime the version and ABI it was built with.
 *
 * The set is what a client checks a package's `[php] extension` requirements
 * against. The ABI is what makes an installed extension valid or not, and a
 * client that copies the runtime (`moggi runtime php build`) needs it without
 * guessing: an extension built for 8.6 ZTS does not load into anything else.
 *
 * `$php` is the binary to ask, and it is the one just verified, so the record
 * cannot disagree with what was shipped. A static micro runtime has no command
 * line to ask, so it records only its set; a client falls back to asking the
 * binary itself when the fields are absent, which is also how an archive built
 * before this record existed keeps working.
 *
 * @param list<string> $extensions
 * @return array{version: string, zts: bool} the ABI written, empty for a static runtime
 */
function writeRuntimeExtensionManifest(string $dir, string $runtime, array $extensions, ?string $php = null): array
{
    $abi = ['version' => '', 'zts' => false];
    if ($php !== null) {
        $args = [$php, '-n', '-r', 'echo PHP_VERSION, " ", PHP_ZTS ? "zts" : "nts";'];
        $output = \PHP_OS_FAMILY === 'Windows'
            ? runtimeProcess($args)
            : runWithLibraryPath($args, $dir . '/lib');
        $fields = \preg_split('/\s+/', \trim($output)) ?: [];
        $abi = ['version' => (string) ($fields[0] ?? ''), 'zts' => ($fields[1] ?? '') === 'zts'];
        if ($abi['version'] === '') {
            throw new \RuntimeException("cannot read the PHP version of {$php}: `" . \trim($output) . '`');
        }
    }

    $record = ['runtime' => $runtime];
    if ($abi['version'] !== '') {
        $record['php'] = $abi['version'];
        $record['abi'] = ['version' => $abi['version'], 'zts' => $abi['zts']];
    }
    $record['extensions'] = \array_values($extensions);

    \file_put_contents(
        $dir . '/' . EXTENSION_MANIFEST,
        \json_encode($record, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n",
    );

    return $abi;
}

/**
 * Every extension a prepared `php` runtime has to load.
 *
 * The derived contract — what the shipped packages and the compiler call — plus
 * everything `dist/runtimes.json` says the bundled PHP is built with. The second
 * half is what a PHAR may call beyond the packages' declarations, and it is also
 * what a prepared runtime is checked against before it is reused: a list that
 * gains an extension makes an older build stale instead of silently continuing
 * without it.
 *
 * @return list<string>
 */
function requiredPhpExtensions(array $config): array
{
    $names = [];
    foreach ([...distributionPhpExtensions(), ...((array) ($config['runtimes']['php']['extensions'] ?? []))] as $name) {
        $names[normalizeExtensionName((string) $name)] ??= (string) $name;
    }

    return extensionNamesSorted($names);
}

/**
 * The extensions a prepared PHP runtime actually loads, writing its `php.ini` if
 * a bundled extension has to be enabled. Returns them so the caller can record
 * them beside the runtime.
 *
 * Both the derived contract and every extension `dist/runtimes.json` says the
 * runtime is built with are required here. The declared list is what a PHAR may
 * call, and an upstream archive may carry one of its entries as a *shared*
 * library — Windows' PHP ships `php_sodium.dll` — so the ini this writes has to
 * enable it; there is no host `php.ini` in the runtime to do it instead.
 *
 * @return list<string> the loaded modules
 */
function assertPhpExtensions(string $binary, string $dir, string $target, array $config): array
{
    assertRuntimeExtensionsDeclared($config);
    $required = requiredPhpExtensions($config);
    if (\in_array('parallel', \array_map('strtolower', $required), true)) {
        assertPhpThreadSafe($binary, $dir, $target);
    }
    $compiledIn = phpModuleList($binary, $dir, ['-n']);

    $enable = [];
    foreach ($required as $extension) {
        if (phpHasModule($compiledIn, $extension)) {
            continue;
        }
        $dll = $dir . '/ext/php_' . $extension . '.dll';
        $so = $dir . '/ext/' . $extension . '.so';
        if (\is_file($dll) || \is_file($so)) {
            $enable[] = $extension;
        }
    }

    writeBundledPhpIni($dir, $compiledIn, $enable);

    $loaded = phpModuleList($binary, $dir, ['-c', $dir . '/php.ini', '-d', 'extension_dir=' . $dir . '/ext']);
    assertPhpRuntimeExtensions($required, $loaded, $compiledIn, $target);

    return $loaded;
}

/**
 * Refuse a PHP that is not thread-safe when the distribution needs parallel.
 *
 * ext-parallel is a ZTS-only extension; loading it into an NTS build fails at
 * startup, and an NTS Windows PHP is otherwise a valid-looking upstream
 * archive. Checking the binary itself is the only check that cannot be fooled
 * by a wrong asset URL or a stale cache.
 */
function assertPhpThreadSafe(string $binary, string $dir, string $target): void
{
    $args = [$binary, '-n', '-r', 'echo PHP_ZTS ? "1" : "0";'];
    $output = \PHP_OS_FAMILY === 'Windows'
        ? runtimeProcess($args)
        : runWithLibraryPath($args, $dir . '/lib');
    if (\trim($output) !== '1') {
        throw new \RuntimeException(
            "the PHP runtime for {$target} is not thread-safe, but ext-parallel requires ZTS PHP",
        );
    }
}

/** @param list<string> $modules */
function phpHasModule(array $modules, string $extension): bool
{
    foreach ($modules as $module) {
        if (\strcasecmp($module, $extension) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Modules a PHP binary reports, run without touching the host's configuration.
 *
 * Only the module section is read, and only lines that are module names: `php -m`
 * prints startup warnings to stdout as well, and a warning recorded as an
 * extension would end up in the shipped manifest and look like a missing
 * extension on every later check.
 */
function phpModuleList(string $binary, string $dir, array $options): array
{
    if (\PHP_OS_FAMILY === 'Windows') {
        $output = runtimeProcess([$binary, ...$options, '-m']);
    } else {
        $output = runWithLibraryPath([$binary, ...$options, '-m'], $dir . '/lib');
    }

    $modules = [];
    $inModules = false;
    foreach (\explode("\n", $output) as $line) {
        $line = \trim($line);
        if ($line === '' || $line === '[PHP Modules]') {
            $inModules = $inModules || $line === '[PHP Modules]';

            continue;
        }
        if ($line[0] === '[' && \str_ends_with($line, ']')) {
            $inModules = false;

            continue;
        }
        if ($inModules && \preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $line) === 1) {
            $modules[] = $line;
        }
    }

    return $modules;
}

/**
 * @param list<string> $compiledIn
 * @param list<string> $enable
 */
function writeBundledPhpIni(string $dir, array $compiledIn, array $enable): void
{
    $lines = [
        '; Written by packaging/extensions.php.',
        '; Configuration of the PHP runtime bundled with Moggi; the compiler sets PHPRC to this',
        '; directory, so no other php.ini takes part.',
        ';',
        '; Compiled in: ' . \implode(' ', $compiledIn),
    ];
    if ($enable !== []) {
        // PHPRC is what installation.php and the composer shim set before
        // starting PHP. Resolving through it keeps the ini relocatable; writing
        // the build-cache path here made every extension vanish after install.
        $lines[] = 'extension_dir="${PHPRC}/ext"';
    }
    foreach ($enable as $extension) {
        $dll = 'php_' . $extension . '.dll';
        $lines[] = 'extension=' . (\is_file($dir . '/ext/' . $dll) ? $dll : $extension . '.so');
    }
    $lines[] = '';

    \file_put_contents($dir . '/php.ini', \implode("\n", $lines));
}
