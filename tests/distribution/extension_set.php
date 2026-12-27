<?php declare(strict_types=1);

/**
 * The bundled PHP extension set is derived from the shipped packages plus the
 * extensions the compiler itself needs, not duplicated beside the runtime
 * version.
 *
 * Checks cover derivation from `base.moggi`, rejection of a pinned list that
 * has drifted, rejection of runtimes missing a declared extension, and the
 * extensions a distribution leaves for `moggi runtime php install-ext`.
 */

$root = __DIR__;
while (! \is_file($root . '/packaging/runtimes.php') && \dirname($root) !== $root) {
    $root = \dirname($root);
}
require $root . '/packaging/runtimes.php';

use function Moggi\Dist\assertPhpRuntimeExtensions;
use function Moggi\Dist\assertRuntimeExtensionsDeclared;
use function Moggi\Dist\distributionPackageRequirements;
use function Moggi\Dist\distributionPhpExtensions;
use function Moggi\Dist\loadRuntimeConfig;
use function Moggi\Dist\missingPhpExtensions;
use function Moggi\Dist\requiredPhpExtensions;

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) {
        throw new \RuntimeException($message);
    }
};

$declared = distributionPhpExtensions();
$assert(
    $declared === ['bcmath', 'ctype', 'intl', 'mbstring', 'parallel', 'tokenizer'],
    'the declared set is what a compiled program and the compiler need: ' . \implode(', ', $declared),
);

$assert(
    ! \in_array('secp256k1', $declared, true),
    'an extension installed apart is not built into the runtime: ' . \implode(', ', $declared),
);
// `crypto-secp256k1` is not a bundled submodule, so a checkout need not carry
// it; where it is present, its declaration has to stay so a compile keeps
// refusing until the extension is installed.
$packageRequirements = distributionPackageRequirements();
if (isset($packageRequirements['crypto-secp256k1'])) {
    $assert(
        \in_array('secp256k1', $packageRequirements['crypto-secp256k1']['php.extensions'] ?? [], true),
        'the package that needs it still declares it, so a compile keeps checking for it',
    );
}

$config = loadRuntimeConfig();
assertRuntimeExtensionsDeclared($config);
$assert(true, 'the pinned extension list must match the derived set');

$required = requiredPhpExtensions($config);
$assert(
    $required === ['bcmath', 'ctype', 'intl', 'mbstring', 'parallel', 'sodium', 'tokenizer'],
    'the declared list joins the derived contract: ' . \implode(', ', $required),
);

$drifted = $config;
$drifted['runtimes']['php']['extensions'] = ['bcmath', 'mbstring'];

try {
    assertRuntimeExtensionsDeclared($drifted);
    $assert(false, 'a pinned list that has drifted must be refused');
} catch (\RuntimeException $error) {
            $assert(\str_contains($error->getMessage(), 'without extensions'), 'the drift refusal names the cause: ' . $error->getMessage());
    $assert(\str_contains($error->getMessage(), 'intl'), 'the drift refusal names what is missing: ' . $error->getMessage());
}

$assert(
    missingPhpExtensions(['bcmath', 'intl', 'mbstring'], ['bcmath', 'INTL', 'mbstring']) === [],
    'a runtime carrying every required name is complete, case-insensitively',
);
$assert(
    missingPhpExtensions(['bcmath', 'intl'], ['bcmath']) === ['intl'],
    'only the names a runtime lacks are reported, in the requirement spelling',
);

try {
    assertPhpRuntimeExtensions(['bcmath', 'intl'], ['bcmath'], ['bcmath'], 'linux-x86_64');
    $assert(false, 'a runtime missing a declared name must be refused');
} catch (\RuntimeException $error) {
    $assert(
        \str_contains($error->getMessage(), 'intl') && \str_contains($error->getMessage(), 'linux-x86_64'),
        'the runtime refusal names the missing extension and the target: ' . $error->getMessage(),
    );
}

assertPhpRuntimeExtensions(['bcmath', 'intl'], ['bcmath', 'intl'], ['bcmath', 'intl'], 'linux-x86_64');
$assert(true, 'a runtime carrying every required name is accepted');

\fwrite(STDOUT, "distribution extension set: {$checks} checks passed\n");
