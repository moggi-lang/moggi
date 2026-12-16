<?php declare(strict_types=1);

/**
 * The callable table is the published record of an entry's layout:
 * evidence, capture and value slots, plus result, execution and acquisition
 * conventions. Four programs pin compiler-produced signatures against the
 * tree's contract.
 *
 * What it holds down:
 *   1. Lowering records evidence slots at declaration sites, deriving `E`
 *      from solved constraints and captured lambda scope, never `__ev_` names.
 *   2. The runtime arity is `|E| + |C| + |V|`, and the published capture vector keeps the
 *      binder's order rather than being re-sorted into an `E`-first one.
 *   3. Post-legalize checks reject direct calls with mismatched vectors and
 *      partials that are not underapplications, with or without optimization.
 */

$root = __DIR__;
while (! \is_file($root . '/src/compiler.php') && \dirname($root) !== $root) {
    $root = \dirname($root);
}
require $root . '/src/compiler.php';
require $root . '/tests/suite/support/assert.php';
require $root . '/tests/suite/support/workspace.php';

use Moggi\IR;
use Moggi\IR\Callables;
use Moggi\IR\Validate\InvalidIr;

use function Moggi\IR\Validate\validateCallableLayouts;
use function Moggi\IR\Visit\freeLocalsInBlock;
use function Moggi\Pipeline\run as pipelineRun;
use function Moggi\Syntax\Lexer\lex;
use function Moggi\Syntax\Parser\parse;

\Moggi\Modules\setStdlibLibPath($root . '/libraries/base/src');

$scratch = createTempDir('moggi-callable-table');
\register_shutdown_function(static function () use ($scratch): void {
    removeDirectory($scratch);
});

/** @var list<string> $failures */
$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (! $condition) {
        $failures[] = $message;
    }
};

/**
 * Compile one source the way the pipeline does and return its table.
 *
 * @return array{IR\Module, Callables\CallableTable, IR\Module, \Moggi\Syntax\Ast\Program} the
 *   optimized module, its table, the pre-legalize module, and the typed program carrying the
 *   checker's terms
 */
$compile = static function (string $source, string $filename, bool $optimize = false) use ($scratch): array {
    $dir = $scratch . '/' . \preg_replace('/\.mog$/', '', $filename);
    if (! \is_dir($dir)) {
        \mkdir($dir, 0o777, true);
    }
    $path = $dir . '/Main.mog';
    \file_put_contents($path, $source);

    $program = parse(lex($source, $path), $source, $path);
    $context = \Moggi\Pipeline\CompilationContext::for(
        'php',
        \Moggi\Pipeline\CompilePurpose::Executable,
        entryModules: ['Main'],
        roots: [],
        sources: [$path],
    );
    $moduleContext = \Moggi\Modules\moduleCompileContext($path, $context, $program);
    $artifacts = pipelineRun(new \Moggi\Pipeline\PipelineRequest(
        context: $context,
        source: $source,
        filename: $path,
        program: $program,
        optimize: $optimize,
        importContext: $moduleContext['importContext'],
    ), \Moggi\Pipeline\PipelineStage::IrOpt);

    return [
        $artifacts->irOpt,
        Callables\table($artifacts->irOpt->functions, 'Main'),
        $artifacts->ir ?? $artifacts->irOpt,
        $moduleContext['typedProgram'],
    ];
};

/** @param list<string> $evidence @return string */
$shape = static function (Callables\CallableSig $sig, array $evidence): string {
    return 'E=' . \count($sig->evidence) . '|' . \implode(',', $evidence)
        . ' C=' . \count($sig->captures) . '|' . \implode(',', $sig->captures)
        . ' V=' . \count($sig->params) . '|' . \implode(',', $sig->params);
};

[$module, $table, $irBefore, $typed] = $compile(<<<'MOGGI'
module Main where

import System.IO
import Text.Show

class Tag a where
  tag :: a -> String

instance Tag Int where
  tag x = "tag-int"

choose :: Tag a => a -> (a -> String)
choose x = \y -> tag x <> tag y

main :: IO ()
main = putStrLn (choose 1 2)
MOGGI, 'CallableTable-Captured.mog');


$choose = $table->sig('choose');
$check($choose !== null, 'choose has no published signature');
if ($choose !== null) {
    $check(
        $shape($choose, ['__ev_Tag']) === 'E=1|__ev_Tag C=0| V=1|x',
        'choose layout is not E=[Tag a] C=[] V=[x]: ' . $shape($choose, $choose->evidenceNames()),
    );
    $check($choose->result === Callables\ResultConvention::Callable, 'choose does not publish a callable result');
}

$lambda = null;
$irBeforeLambda = null;
foreach ($module->functions as $function) {
    if ($function->shape->kind === IR\FunctionKind::Lambda) {
        $lambda = $function;
    }
}
foreach ($irBefore->functions as $function) {
    if ($function->shape->kind === IR\FunctionKind::Lambda) {
        $irBeforeLambda = $function;
    }
}
$check($lambda !== null, 'the example has no lifted lambda');
$lambdaSig = $lambda === null ? null : $table->sig($lambda->name);
$check($lambdaSig !== null, 'the lifted lambda has no published signature');
if ($lambdaSig !== null) {
    $check(
        $shape($lambdaSig, ['__ev_Tag']) === 'E=1|__ev_Tag C=1|x V=1|y',
        'the closure entry is not E=[Tag a] C=[x] V=[y]: ' . $shape($lambdaSig, $lambdaSig->evidenceNames()),
    );
    $check($lambdaSig->runtimeArity() === 3, 'the closure entry arity is not |E|+|C|+|V| = 3');
    $published = $table->meta()[$lambdaSig->entryId]['captures'] ?? null;
    $check(
        $published === ['__ev_Tag', 'x'] && $lambdaSig->captures === ['x'],
        'the published vector is not the binder\'s order with evidence split out: meta='
            . \json_encode($published) . ' sig=' . \json_encode($lambdaSig->captures),
    );
    $checkedCaptures = null;
    if ($typed->core !== null) {
        foreach ($typed->items as $typedItem) {
            if (! $typedItem instanceof \Moggi\Syntax\Ast\FunctionDecl || $typedItem->name !== 'choose') {
                continue;
            }
            $chooseRecord = $typed->core->function('choose');
            if ($chooseRecord === null) {
                continue;
            }
            \Moggi\Modules\walkElaboration(
                $typedItem->body,
                static function (\Moggi\Syntax\Ast\AstNode $node) use (&$checkedCaptures, $chooseRecord): void {
                    if (! $node instanceof \Moggi\Syntax\Ast\Lambda) {
                        return;
                    }
                    $term = $chooseRecord->termFor($node);
                    if ($term instanceof \Moggi\Modules\CheckedLambda) {
                        $checkedCaptures = $term->captures;
                    }
                },
            );
        }
    }
    $check(
        $checkedCaptures === $published,
        'the checker capture vector and the published table disagree: checker='
            . \json_encode($checkedCaptures) . ' table=' . \json_encode($published),
    );
    $check(
        $irBeforeLambda?->captures === $published,
        'lowering did not store the binder vector the table publishes: decl='
            . \json_encode($irBeforeLambda?->captures) . ' meta=' . \json_encode($published),
    );
    $check(
        $lambda->captures === $published,
        'a rewritten lifted declaration carries a vector that does not match its published layout: decl='
            . \json_encode($lambda->captures) . ' meta=' . \json_encode($published),
    );
    $check(
        \array_intersect($lambdaSig->captures, $lambdaSig->evidenceNames()) === [],
        'the capture/signature split repeats an evidence slot',
    );
    $check($lambdaSig->kind === IR\FunctionKind::Lambda, 'the closure entry lost its kind');
}

// A body that reads a captured local *before* the dictionary it needs puts the binder's vector in
// an order that is not evidence-first. The published vector has to keep that order: the
// evidence/capture split is a read of it, not a licence to re-sort the slots a call passes.
[$ordered] = $compile(<<<'MOGGI'
module Main where

import Text.Show

class Tag a where
  tag :: a -> String

instance Tag Int where
  tag x = "tag-int"

choose x = \y -> x <> tag y

main :: String
main = choose "a" 1
MOGGI, 'CallableTable-BinderOrder.mog');

$orderedLambda = null;
foreach ($ordered->functions as $function) {
    if ($function->shape->kind === IR\FunctionKind::Lambda) {
        $orderedLambda = $function;
    }
}
$check($orderedLambda !== null, 'the binder-order example has no lifted lambda');
if ($orderedLambda !== null) {
    $orderedTable = Callables\table($ordered->functions, 'Main');
    $orderedSig = $orderedTable->sig($orderedLambda->name);
    $check($orderedSig !== null, 'the binder-order lambda has no published signature');
    if ($orderedSig !== null) {
        $bodyOrder = \array_values(freeLocalsInBlock(
            $orderedLambda->body,
            \array_fill_keys($orderedLambda->params, true),
        ));
        $publishedOrder = $orderedTable->meta()[$orderedSig->entryId]['captures'] ?? [];
        $check(
            $orderedSig->evidence !== [] && $orderedSig->captures !== [],
            'the binder-order example did not bind both evidence and a capture: '
                . $shape($orderedSig, $orderedSig->evidenceNames()),
        );
        $check(
            $publishedOrder === $bodyOrder,
            'the published vector is not the body\'s binder order: published='
                . \json_encode($publishedOrder) . ' body=' . \json_encode($bodyOrder),
        );
        // The vector is the one legalization prepends, so it has to be the vector the binder
        // produced — not a fresh concatenation. (In today's IR a dictionary is emitted as the
        // callee, so evidence happens to come first here; the contract is body order, not that
        // fact, which is why legalization reads this vector rather than rebuilding one.)
        $check(
            $publishedOrder === [...$orderedSig->captures, ...$orderedSig->evidenceNames()]
                || $publishedOrder === [...$orderedSig->evidenceNames(), ...$orderedSig->captures],
            'the published vector is neither embedding of the evidence/capture split: '
                . \json_encode($publishedOrder),
        );
    }
}

[, $plain] = $compile(<<<'MOGGI'
module Main where

import Text.Show

pick :: Int -> (Int -> Int)
pick x = \y -> x + y

main :: Int
main = pick 1 2
MOGGI, 'CallableTable-Plain.mog');
$pickLambda = null;
foreach ($plain->byEntry as $sig) {
    if ($sig->kind === IR\FunctionKind::Lambda) {
        $pickLambda = $sig;
    }
}
$check($pickLambda !== null, 'the plain example has no lifted lambda');
if ($pickLambda !== null) {
    $check(
        $pickLambda->evidence === [] && $pickLambda->captures === ['x'] && $pickLambda->params === ['y'],
        'a lambda in an unconstrained scope recorded evidence: ' . $shape($pickLambda, $pickLambda->evidenceNames()),
    );
    $check(
        $pickLambda->result === Callables\ResultConvention::Value,
        'a lifted callable did not publish its value result: ' . $pickLambda->result->value,
    );
    $check(
        $pickLambda->returnsCallable === false,
        'a lifted callable returning a String published a callable result',
    );
}

[$module, $table] = $compile(<<<'MOGGI'
module Main where

import Text.Show

class Tag a where
  tag :: a -> String

class Tag a => Labelled a where
  combine :: Tag b => a -> b -> String

instance Tag Int where
  tag x = "tag-int"

instance Tag Bool where
  tag x = "tag-bool"

instance Labelled Int where
  combine x y = tag x <> ":" <> tag y

withOne :: Tag b => b -> String
withOne = combine 1

main :: String
main = withOne True
MOGGI, 'CallableTable-Method.mog');

$combine = $table->sig('combine');
$check($combine !== null, 'combine has no published signature');
if ($combine !== null) {
    $check(
        $shape($combine, ['__ev_Tag']) === 'E=1|__ev_Tag C=0| V=2|x,y',
        'combine does not publish its method-local evidence as its own slot set: '
            . $shape($combine, $combine->evidenceNames()),
    );
}

$withOne = $table->sig('withOne');
$check($withOne !== null, 'withOne has no published signature');
if ($withOne !== null) {
    $check(
        $shape($withOne, ['__ev_Tag']) === 'E=1|__ev_Tag C=0| V=0|',
        'a constrained nullary binding is not E=[Tag b] V=[]: ' . $shape($withOne, $withOne->evidenceNames()),
    );
    $check(
        $withOne->acquisition === Callables\AcquisitionKind::EvaluateBinding,
        'a nullary binding with a signature is not an evaluated binding',
    );
}

[$module, $table] = $compile(<<<'MOGGI'
module Main where

import Text.Show

class Tag a where
  tag :: a -> String

instance Tag Int where
  tag x = "tag-int"

provider :: Tag a => a -> String
provider = tag

main :: String
main = provider 1 <> provider 2
MOGGI, 'CallableTable-Provider.mog');

$provider = $table->sig('provider');
$check($provider !== null, 'provider has no published signature');
if ($provider !== null) {
    $check(
        $provider->acquisition === Callables\AcquisitionKind::EvaluateBinding,
        'the provider is not published as an evaluated binding',
    );
    $check($provider->runtimeArity() === 1, 'the provider entry arity is not its evidence slot');
}

$acquires = 0;
foreach ($module->functions as $function) {
    \Moggi\IR\Visit\walkBlock(
        $function->body,
        static function (IR\Stmt $stmt) use (&$acquires): void {
            if ($stmt instanceof IR\Call && $stmt->callee === 'provider') {
                ++$acquires;
            }
        },
        static function (IR\Operand $operand): void {
        },
    );
}
$check($acquires >= 2, "expected one acquisition per reference, found {$acquires}");

[$module, $table] = $compile(<<<'MOGGI'
module Main where

import Text.Show

choose :: Int -> (Int -> Int)
choose x = \y -> x + y

main :: Int
main = choose 3 4
MOGGI, 'CallableTable-Over.mog');

$choose = $table->sig('choose');
$check($choose !== null, 'choose has no published signature');
if ($choose !== null) {
    $check(
        $shape($choose, []) === 'E=0| C=0| V=1|x',
        'the overapplication entry is not a one-parameter callable: ' . $shape($choose, $choose->evidenceNames()),
    );
    $check($choose->runtimeArity() === 1, 'the entry was given an arity from its source arrows');
    $check($choose->result === Callables\ResultConvention::Callable, 'the entry does not return a callable');
}

$callee = new IR\FunctionDecl(
    'takesOne',
    ['x'],
    null,
    new IR\Block([new IR\Ret(new IR\Local('x'))]),
);
$caller = new IR\FunctionDecl(
    'caller',
    [],
    null,
    new IR\Block([
        new IR\Call('takesOne', [], 0),
        new IR\Ret(new IR\Unit()),
    ]),
);
$malformed = new IR\Module([$callee, $caller], [], [], null, 'Main');

try {
    validateCallableLayouts($malformed, 'test');
    $check(false, 'an underapplied direct call was accepted');
} catch (InvalidIr $e) {
    $message = $e->getMessage();
    $check(\str_contains($message, 'takesOne'), 'the failure does not name the entry: ' . $message);
    $check(\str_contains($message, 'caller'), 'the failure does not name the caller: ' . $message);
    $check(\str_contains($message, '1 slots'), 'the failure does not state the published arity: ' . $message);
    $check($e->pass === 'test', 'the failure does not carry its pass label');
}

$saturated = new IR\FunctionDecl(
    'partialCaller',
    [],
    null,
    new IR\Block([new IR\Ret(new IR\Partial('takesOne', 1, [new IR\Local('y')]))]),
);
try {
    validateCallableLayouts(new IR\Module([$callee, $saturated], [], [], null, 'Main'), 'test');
    $check(false, 'a saturated partial was accepted as an underapplication');
} catch (InvalidIr $e) {
    $check(\str_contains($e->getMessage(), 'underapplication'), 'the failure is not about saturation: ' . $e->getMessage());
}

$stale = new IR\FunctionDecl(
    'staleCaller',
    [],
    null,
    new IR\Block([new IR\Ret(new IR\Partial('takesOne', 2, [new IR\Local('y')]))]),
);
try {
    validateCallableLayouts(new IR\Module([$callee, $stale], [], [], null, 'Main'), 'test');
    $check(false, 'a partial with a stale arity was accepted');
} catch (InvalidIr $e) {
    $check(\str_contains($e->getMessage(), 'arity 2'), 'the failure does not state the stale arity: ' . $e->getMessage());
}

$underapplied = <<<'MOGGI'
module Main where

import Text.Show

main :: Int
main = let add x y = x + y
           inc = add 1
       in inc 2
MOGGI;

foreach ([false, true] as $optimize) {
    [$module, $table] = $compile($underapplied, 'CallableTable-Underapplied' . ($optimize ? '-opt' : '') . '.mog', $optimize);

    $label = $optimize ? 'optimized' : 'no-opt';
    $shortCalls = [];
    $partialArities = [];
    foreach ($module->functions as $function) {
        \Moggi\IR\Visit\walkBlock(
            $function->body,
            static function (IR\Stmt $stmt) use (&$shortCalls, $table, $function): void {
                if ($stmt instanceof IR\Call) {
                    $sig = $table->sig($stmt->callee);
                    if ($sig !== null && \count($stmt->args) < $sig->runtimeArity()) {
                        $shortCalls[] = $function->name . ' -> ' . $stmt->callee
                            . ' (' . \count($stmt->args) . ' of ' . $sig->runtimeArity() . ')';
                    }
                }
            },
            static function (IR\Operand $operand) use (&$partialArities, $table): void {
                if ($operand instanceof IR\Partial) {
                    $sig = $table->sig($operand->fn);
                    $partialArities[] = $operand->fn . ':' . $operand->arity
                        . '/' . ($sig?->runtimeArity() ?? -1);
                }
            },
        );
    }

    $check($shortCalls === [], "{$label}: under-supplied calls survived legalization: " . \implode('; ', $shortCalls));
    if (! $optimize) {
        $check(
            $partialArities !== [],
            'no-opt: the under-application is not an explicit partial: ' . \implode(', ', $partialArities),
        );
    }
    foreach ($partialArities as $partial) {
        [$entry, $lengths] = \explode(':', $partial);
        [$declared, $published] = \explode('/', $lengths);
        $check(
            $declared === $published,
            "{$label}: partial of {$entry} declares arity {$declared}, the table publishes {$published}",
        );
    }
}

// A capture-taking declaration publishes what its body reads even when no
// vector was stored beside it: the tree is the one source, so a missing (or
// stale) stored vector is not a second contract to police.
$missingCaptures = new IR\FunctionDecl(
    'missingCaptures',
    [],
    null,
    new IR\Block([new IR\Ret(new IR\Local('c'))]),
    new IR\FunctionShape(kind: IR\FunctionKind::Lambda),
);
$fromTree = Callables\table([$missingCaptures], 'Main')->meta()['missingCaptures']['captures'] ?? null;
$check(
    $fromTree === ['c'],
    'a declaration without a stored vector did not publish the captures its body reads: '
        . \json_encode($fromTree),
);

$captured = new IR\FunctionDecl(
    'λ0',
    [],
    null,
    new IR\Block([new IR\Ret(new IR\Local('c'))]),
    new IR\FunctionShape(kind: IR\FunctionKind::Lambda),
    captures: ['c'],
);
$directRewrite = $captured->with([
    'params' => ['p'],
    'body' => new IR\Block([new IR\Ret(new IR\Local('d'))]),
]);
$check(
    $directRewrite->captures === ['d'],
    'a direct with() body/parameter rewrite did not recompute the capture vector: '
        . \json_encode($directRewrite->captures),
);

$bareReference = new IR\FunctionDecl(
    'bareCaller',
    [],
    null,
    new IR\Block([new IR\Ret(new IR\FnRef('λ0'))]),
);
try {
    validateCallableLayouts(new IR\Module([$captured, $bareReference], [], [], null, 'Main'), 'test');
    $check(false, 'a bare FnRef to a capture-taking entry was accepted');
} catch (InvalidIr $e) {
    $check(
        \str_contains($e->getMessage(), 'referenced bare'),
        'the failure is not about the bare reference: ' . $e->getMessage(),
    );
}

// A captured lambda handed to a call that sits in a match arm's *guard preparation* is legalized
// like one in an arm body. That block is not one of the nested blocks the generic operand rewriter
// walks, so it used to stay a bare reference and the layout check refused the module after
// legalization — `__w_runIn`'s `λ336`, from `case … of Just n | maybe True ok … -> …`.
$guardedLambda = new IR\FunctionDecl(
    'λ1',
    ['p'],
    null,
    // The body reads the capture, as a real one does: `withBody` recomputes a lambda's capture
    // vector from its free locals, so a body that ignores `c` would lose it between rounds.
    new IR\Block([new IR\Ret(new IR\Local('c'))]),
    new IR\FunctionShape(kind: IR\FunctionKind::Lambda),
    captures: ['c'],
);
$guardCaller = new IR\FunctionDecl(
    'guardCaller',
    [],
    null,
    new IR\Block([
        new IR\IoMatch(
            new IR\Local('hits'),
            [new IR\MatchArm(
                new IR\PatWild(),
                new IR\Block([new IR\Ret(new IR\Unit())]),
                [new IR\Guard(
                    new IR\Block([new IR\Call('useIt', [new IR\FnRef('λ1')], 0)]),
                    new IR\Local('t0'),
                )],
            )],
            false,
        ),
    ]),
);
$legalized = \Moggi\Optimize\Partial\legalizeCallables([$guardedLambda, $guardCaller]);
$guardArg = null;
\Moggi\IR\Visit\walkBlock(
    $legalized[1]->body,
    static function (): void {
    },
    static function (IR\Operand $operand) use (&$guardArg): void {
        if ($operand instanceof IR\Partial && $operand->fn === 'λ1') {
            $guardArg = $operand;
        }
    },
);
$check($guardArg !== null, 'a captured lambda in a guard preparation was left as a bare reference');
if ($guardArg !== null) {
    $check(
        $guardArg->arity === 2 && \count($guardArg->args) === 1
            && $guardArg->args[0] instanceof IR\Local && $guardArg->args[0]->name === 'c',
        'the guard-preparation partial does not carry the capture: ' . $guardArg->arity . ' slot(s), '
            . \count($guardArg->args) . ' argument(s)',
    );
    validateCallableLayouts(new IR\Module($legalized, [], [], null, 'Main'), 'test');
}

[$optimizedModule, $optimizedTable] = $compile(<<<'MOGGI'
module Main where

import System.IO
import Text.Show

class Tag a where
  tag :: a -> String

instance Tag Int where
  tag x = "tag-int"

choose :: Tag a => a -> (a -> String)
choose x = \y -> tag x <> tag y

main :: IO ()
main = putStrLn (choose 1 2)
MOGGI, 'CallableTable-Optimized.mog', true);

$optimizedLambda = null;
foreach ($optimizedTable->byEntry as $sig) {
    if ($sig->kind === IR\FunctionKind::Lambda) {
        $optimizedLambda = $sig;
    }
}
$check($optimizedLambda !== null, 'the optimized example has no lifted lambda');
if ($optimizedLambda !== null && $lambdaSig !== null) {
    $check(
        $optimizedLambda->evidenceNames() === $lambdaSig->evidenceNames()
            && $optimizedLambda->captures === $lambdaSig->captures
            && $optimizedLambda->params === $lambdaSig->params,
        'the optimizer changed the published layout: '
            . $shape($optimizedLambda, $optimizedLambda->evidenceNames())
            . ' vs ' . $shape($lambdaSig, $lambdaSig->evidenceNames()),
    );
}

$importSource = <<<'MOGGI'
module Main where

import System.IO
import Data.Function (($))
import Text.Show

main :: IO ()
main = putStrLn (showString "a" "b")
MOGGI;
$importDir = $scratch . '/CallableTable-Imported';
if (! \is_dir($importDir)) {
    \mkdir($importDir, 0o777, true);
}
$importPath = $importDir . '/Main.mog';
\file_put_contents($importPath, $importSource);
$importProgram = parse(lex($importSource, $importPath), $importSource, $importPath);
$importContext = \Moggi\Pipeline\CompilationContext::for(
    'php',
    \Moggi\Pipeline\CompilePurpose::Executable,
    entryModules: ['Main'],
    roots: [],
    sources: [$importPath],
);
$typedArtifacts = pipelineRun(new \Moggi\Pipeline\PipelineRequest(
    context: $importContext,
    source: $importSource,
    filename: $importPath,
    program: $importProgram,
    optimize: false,
    importContext: \Moggi\Modules\moduleCompileContext($importPath, $importContext, $importProgram)['importContext'],
), \Moggi\Pipeline\PipelineStage::TypedAst);
$typed = $typedArtifacts->typedAst;
$check($typed !== null, 'the imported-entry example did not typecheck');

if ($typed !== null) {
    $check(
        ($typed->interface?->callableArity()['showString'] ?? null) === 2,
        'showString reached the importer as ' . \json_encode($typed->interface?->callableArity()['showString'] ?? null)
            . ' slot(s); its declared parameters are 2',
    );
    $check(
        ($typed->interface?->callableArity()['shows'] ?? null) === 3,
        'shows reached the importer as ' . \json_encode($typed->interface?->callableArity()['shows'] ?? null)
            . ' slot(s); one evidence slot plus two parameters is 3',
    );
    $check(
        ($typed->interface?->callableArity()['$'] ?? null) === 2,
        '($) reached the importer as ' . \json_encode($typed->interface?->callableArity()['$'] ?? null)
            . ' slot(s); its declared parameters are 2',
    );

    $units = \Moggi\Modules\moduleCompileContext($importPath, $importContext, $importProgram)['units'];
    $function = $units['Data.Function']['facts']['callables']['entries'] ?? null;
    $check(\is_array($function), 'Data.Function published no callable facts');
    if (\is_array($function)) {
        $check(
            ($function['fix'] ?? null) === ['evidence' => 0, 'params' => 0, 'arity' => 0],
            'fix did not publish a nullary binding: ' . \json_encode($function['fix'] ?? null),
        );
        $check(
            ($function['$'] ?? null) === ['evidence' => 0, 'params' => 2, 'arity' => 2],
            '($) did not publish its two declared parameters: ' . \json_encode($function['$'] ?? null),
        );
    }
    $show = $units['Text.Show']['facts']['callables']['entries'] ?? null;
    $check(
        ($show['shows'] ?? null) === ['evidence' => 1, 'params' => 2, 'arity' => 3],
        'shows did not publish E=1 V=2: ' . \json_encode($show['shows'] ?? null),
    );
}

$importedCall = static function (array $args): IR\FunctionDecl {
    return new IR\FunctionDecl(
        'importedCaller',
        [],
        null,
        new IR\Block([new IR\Call('shows', $args, 0), new IR\Ret(new IR\Unit())]),
    );
};
try {
    validateCallableLayouts(
        new IR\Module([$importedCall([new IR\Local('x')])], [], [], null, 'Main'),
        'test',
        ['shows' => 2],
    );
    $check(false, 'an under-supplied imported call was accepted');
} catch (InvalidIr $e) {
    $check(
        \str_contains($e->getMessage(), 'imported entry'),
        'the failure does not name the imported entry: ' . $e->getMessage(),
    );
}
validateCallableLayouts(
    new IR\Module([$importedCall([new IR\Local('x'), new IR\Local('y')])], [], [], null, 'Main'),
    'test',
    ['shows' => 2],
);

$methodCall = <<<'MOGGI'
module Main where

import System.IO

data A = A

class Tag a where
  tag :: a -> String

class (Tag a, Tag b) => Both a b where
  both :: a -> b -> String

instance Tag A where
  tag x = "t"

instance (Tag a, Tag b) => Both a b where
  both x y = "b"

main :: IO ()
main = putStrLn (both A A)
MOGGI;

foreach ([false, true] as $optimize) {
    [$module, $table] = $compile($methodCall, 'CallableTable-MethodSlots' . ($optimize ? '-opt' : '') . '.mog', $optimize);
    $label = $optimize ? 'optimized' : 'no-opt';

    $sig = $table->sig('both');
    $check($sig !== null, "{$label}: the instance method publishes no entry");
    $published = $sig === null ? -1 : \count($sig->evidence);

    $calls = [];
    foreach ($module->functions as $function) {
        \Moggi\IR\Visit\walkBlock(
            $function->body,
            static function (IR\Stmt $stmt) use (&$calls): void {
                if ($stmt instanceof IR\DictCall) {
                    $calls[] = $stmt;
                }
            },
            static function (): void {
            },
        );
    }

    // With optimization on, the concrete instance evidence lets the optimizer
    // replace the dict_call with the method body, so no dict_call remains to
    // inspect. Without optimization lowering must publish one.
    if ($calls === [] && ! $optimize) {
        $check(false, "{$label}: the method call did not lower to a dict_call");
    }
    foreach ($calls as $call) {
        $check(
            $call->localEvidence !== null,
            "{$label}: {$call->method} carries no published instance-context width",
        );
        $check(
            $call->localEvidence === $published,
            "{$label}: {$call->method} publishes " . \var_export($call->localEvidence, true)
                . ' context dictionary/ies; its entry has ' . $published . ' leading slot(s)',
        );
    }
}

$ownTable = Callables\table([
    new IR\FunctionDecl(
        'helper',
        [],
        null,
        new IR\Block([new IR\Ret(new IR\Unit())]),
        new IR\FunctionShape(kind: IR\FunctionKind::Source),
    ),
], 'Main');
$check(
    $ownTable->sig('Main::helper') !== null,
    "a qualified reference to this module's own entry no longer resolves",
);
$check(
    $ownTable->sig('Data.Foldable::helper') === null,
    "a qualified reference to another module's `helper` resolved to this module's entry",
);

$threw = false;
try {
    \Moggi\Modules\externalFunctionRuntimeArity([], 'Facade', 'entry');
} catch (\LogicException) {
    $threw = true;
}
$check(
    $threw,
    'an entry with no published layout resolved anyway',
);
$check(
    \Moggi\Modules\externalFunctionRuntimeArity(
        ['Lib' => ['facts' => ['callables' => ['entries' => ['eta' => ['evidence' => 0, 'params' => 1, 'arity' => 1]]]]]],
        'Lib',
        'eta',
    ) === 1,
    "a declared entry's published vector was not read",
);
$threw = false;
try {
    \Moggi\Modules\publishedCallableLayout(
        ['Lib' => ['facts' => ['callables' => ['entries' => ['partial' => ['arity' => 2]]]]]],
        'Lib',
        'partial',
    );
} catch (\LogicException) {
    $threw = true;
}
$check(
    $threw,
    'an arity-only record was published as if it were a layout, and the split read as zero',
);

$scopeInterface = (new \Moggi\Modules\ImportInterface(
    'Main',
    symbols: ['importedEntry' => new \Moggi\Modules\ImportSymbol('Prov::importedEntry')],
))->withClassScopeRefs(
    [
        'externalFns' => ['importedEntry' => 'Prov::importedEntry'],
        'callables' => ['importedEntry' => ['evidence' => 0, 'params' => 2, 'arity' => 2]],
    ],
    [],
);
$check(
    ($scopeInterface->externalFnRuntimeArity()['importedEntry'] ?? null) === 2,
    'a class-scope reference published a layout the runtime arities do not carry',
);
$check(
    ($scopeInterface->callableArity()['importedEntry'] ?? null) === 2,
    'a class-scope reference published an arity the layout check cannot see',
);

// A class-scope entry that both answers with an action and has a worker: the two facts are written
// by different loops over the same table, so the second must extend the record the first wrote
// rather than a copy of it.
$scoped = (new \Moggi\Modules\ImportInterface('Main'))->withClassScopeRefs(
    [
        'externalFns' => ['entry' => 'Prov::entry'],
        'callables' => ['entry' => ['evidence' => 0, 'params' => 0, 'arity' => 0]],
        'actionReturn' => ['entry' => true],
        'workers' => ['entry' => 'Prov::__w_entry'],
    ],
    [],
);
$check(
    isset($scoped->actionReturn()['entry']) && ($scoped->workers()['entry'] ?? null) === 'Prov::__w_entry',
    'the class-scope fold lost one of two facts written for the same entry: '
        . \json_encode(['actionReturn' => $scoped->actionReturn(), 'workers' => $scoped->workers()]),
);

$scopeCaller = new IR\FunctionDecl(
    'scopeCaller',
    [],
    null,
    new IR\Block([
        new IR\Call('importedEntry', [new IR\Local('x')], 0),
        new IR\Ret(new IR\Unit()),
    ]),
);
try {
    validateCallableLayouts(new IR\Module([$scopeCaller], [], [], null, 'Main'), 'class-scope', $scopeInterface->callableArity());
    $check(false, 'a class-scope reference with a wrong published arity was accepted');
} catch (InvalidIr $e) {
    $check(
        \str_contains($e->getMessage(), 'published slot'),
        'the failure does not state the published arity: ' . $e->getMessage(),
    );
}

// The published vector is read from the tree, not from a stored copy beside it.
// A declaration whose stored vector went stale (a body rewritten in place, and
// a capture vector left beside it) must publish what its body reads. A stale
// vector seeds legalization, which then rebuilds it every round: the Layoutz
// module kept moving one capture between two sibling lambdas until the loop
// gave up.
$staleLambda = $lambda ?? null;
if ($staleLambda === null) {
    foreach ($irBefore->functions as $function) {
        if ($function->shape->kind === IR\FunctionKind::Lambda) {
            $staleLambda = $function;
            break;
        }
    }
}
$check($staleLambda !== null, 'the example has no lifted lambda to pin the stale-vector rule');
if ($staleLambda !== null) {
    $published = Callables\table($irBefore->functions, 'Main')->meta()[$staleLambda->name]['captures'] ?? null;
    $stale = $staleLambda->with(['captures' => ['ghost']]);
    $rePublished = Callables\table([$stale], 'Main')->meta()[$stale->name]['captures'] ?? null;
    $check(
        $rePublished === $published && $rePublished !== ['ghost'],
        'a stale capture vector changed the published layout: table=' . \json_encode($published)
            . ' with a stale vector=' . \json_encode($rePublished),
    );
}

if ($failures !== []) {
    throw new \RuntimeException(
        \count($failures) . " callable-table failure(s):\n  " . \implode("\n  ", $failures),
    );
}

echo "callable table tests passed\n";
