<?php declare(strict_types=1);

/**
 * Eta-reduced top-level declarations keep their source-published arity.
 *
 * Importers publish a source binding's runtime arity from its declared
 * parameters. `specializePartialReturnFunction` must not absorb a returned
 * partial into new parameters for a `Source` binding, or callers compiled
 * against the importer's arity call a function that now expects arguments.
 * Compiler-generated clones may still be specialized.
 */

$root = __DIR__;
while (! \is_file($root . '/src/compiler.php') && \dirname($root) !== $root) {
    $root = \dirname($root);
}
require $root . '/src/compiler.php';

use Moggi\IR;
use Moggi\Optimize\Facts\Facts;

use function Moggi\Optimize\Partial\specializePartialReturnFunction;
use function Moggi\Optimize\Specialize\cloneSpecializedFunction;

/** @var list<string> $failures */
$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (! $condition) {
        $failures[] = $message;
    }
};

$centerIn = new IR\FunctionDecl(
    'centerIn',
    [],
    null,
    new IR\Block([new IR\Ret(new IR\Partial('Aligned', 3, []))]),
);

$source = specializePartialReturnFunction($centerIn);
$check(
    $source->params === [],
    'a Source partial-return binding gained parameters: [' . \implode(', ', $source->params) . ']',
);
$check(
    $source->body->items === $centerIn->body->items,
    'a Source partial-return binding changed its body',
);

$facts = new Facts();
$clone = cloneSpecializedFunction($centerIn, '__spec_center', [], 'centerIn', $facts);
$specialized = specializePartialReturnFunction($clone);
$check(
    \count($specialized->params) === 3,
    'a generated clone was not specialized (params: ' . \implode(', ', $specialized->params) . ')',
);

if ($failures !== []) {
    throw new \RuntimeException(
        \count($failures) . " partial-return source failure(s):\n  " . \implode("\n  ", $failures),
    );
}

echo "partial-return source tests passed\n";
