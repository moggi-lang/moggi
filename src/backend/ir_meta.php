<?php declare(strict_types=1);

namespace Moggi\Backend\Meta;

use Moggi\IR;

use function Moggi\IR\Visit\boundLocalsInBlock;
use function Moggi\IR\Visit\collectLambdaRefsInBlock;
use function Moggi\IR\Visit\walkBlock;
use function Moggi\IR\Visit\walkOperand;
use function Moggi\Semantics\IntrinsicRegistry\reportsSourceLocation;
use function Moggi\Semantics\Kernel\boolTypeName;

/**
 * Backend-neutral IR metadata shared by every code generator.
 *
 * These are facts about the optimized IR, not about a target: constructor
 * layout, newtype/bool backing, the transitive lambda-capture closure, and the
 * source location of a throwing call in operand position. Each backend used to
 * keep a private copy (`jvmBuildNewtypeConstructorMap`, `buildLambdaMeta`, …),
 * which is how identical helpers silently drifted apart. This module is the
 * single owner.
 *
 * Nothing here emits code or knows a target's naming/packaging rules; the
 * emitters stay in `Moggi\Backend\{Php,Jvm,DotNet}\Codegen`.
 */

/**
 * How many times each temp is read in a function body, nested scopes included.
 *
 * @return array<int, int>
 */
function tempReadCounts(IR\Block $body): array
{
    $counts = [];
    walkBlock(
        $body,
        static function (IR\Stmt $stmt): void {
        },
        static function (IR\Operand $operand) use (&$counts): void {
            if ($operand instanceof IR\Temp) {
                $counts[$operand->id] = ($counts[$operand->id] ?? 0) + 1;
            }
        },
    );

    return $counts;
}

/**
 * The read counts for the function body being emitted, computed once for it: `$cache` is the
 * emitter's per-function slot, so a nested block reuses the whole body's counts instead of walking
 * its own subtree again. A wider map can only refuse a fusion, never allow one.
 *
 * @param ?array<int, int> $cache
 * @return array<int, int>
 */
function tempReadsForFunction(?array &$cache, IR\Block $body): array
{
    return $cache ??= tempReadCounts($body);
}

/**
 * Whether a top-level binding is a call-once value: a nullary declaration whose
 * body contains `unsafePerformIO#`. The effect it names must happen once, when
 * the binding is first demanded, and every later reference must read that one
 * result; a backend that re-entered the body would give each reference its own
 * `IORef` and no state would be shared.
 */
function functionIsCaf(IR\FunctionDecl $function): bool
{
    if ($function->params !== []) {
        return false;
    }

    $found = false;
    walkBlock(
        $function->body,
        static function (IR\Stmt $stmt): void {
        },
        static function (IR\Operand $operand) use (&$found): void {
            if ($operand instanceof IR\Intrinsic && $operand->name === 'unsafePerformIO#') {
                $found = true;
            }
        },
    );

    return $found;
}

/**
 * The call to emit as a direct return, when the statement after it returns exactly the temp it
 * defines and nothing else reads that temp.
 *
 * The IR keeps its shape: a call is a statement that defines its destination and `Ret` reads an
 * operand, so `Call(dest)` + `Ret(Temp(dest))` is the canonical form and the operand twin stays
 * deleted. What this decides is *rendering* — an emitter returns the call's value instead of
 * storing it and loading it back, which on the JVM and .NET is a store and a load fewer per
 * returned call. The call's arguments are evaluated where the call stands, so a fused return
 * neither reorders nor duplicates them.
 *
 * A destination read twice, or read after the return, stays a store: the value is needed again. So
 * does a call with any statement between it and the return, which is why this takes the statement
 * that immediately follows rather than searching for a reader.
 *
 * @param array<int, int> $tempReads from {@see tempReadCounts}
 */
function returnedCall(IR\Stmt $stmt, ?IR\Stmt $next, array $tempReads): ?IR\Stmt
{
    if (! ($next instanceof IR\Ret) || ! ($next->value instanceof IR\Temp)) {
        return null;
    }

    $dest = match ($stmt::class) {
        IR\Call::class, IR\CallValue::class => $stmt->dest,
        default => null,
    };
    if ($dest === null || $next->value->id !== $dest || ($tempReads[$dest] ?? 0) !== 1) {
        return null;
    }

    return $stmt;
}

// --- Constructors / data declarations -----------------------------------------

/**
 * IR data declarations from a module import registry.
 *
 * Several backend decisions are keyed by data declaration but the import
 * context carries the serialized registry shape; this is the one conversion so
 * every `*FromRegistry` helper agrees on the result.
 *
 * @param array<string, array{constructors: array<string, array{name: string, fields: array<int, string>}>, newtype?: bool}> $registryData
 * @return list<IR\DataDecl>
 */
function registryDataToDecls(array $registryData): array
{
    $decls = [];
    foreach ($registryData as $name => $info) {
        $ctors = [];
        foreach (\array_values($info['constructors'] ?? []) as $ctor) {
            $ctors[] = new IR\DataConstructor($ctor['name'], $ctor['fields']);
        }
        $declName = \is_string($info['name'] ?? null) ? $info['name'] : $name;
        $decls[] = new IR\DataDecl($declName, [], $ctors, (bool) ($info['newtype'] ?? false));
    }

    return $decls;
}

/**
 * Host-boolean data: the two-valued type the machine represents as the host boolean, declared with
 * exactly two nullary constructors. Code generators lower such a declaration to the host boolean
 * instead of a boxed constructor; which of its constructors is `true` is the declaration's own order
 * (see `boolConstructorMap`).
 */
function isBoolBackedData(IR\DataDecl $decl): bool
{
    if ($decl->name !== boolTypeName() || \count($decl->constructors) !== 2) {
        return false;
    }
    foreach ($decl->constructors as $ctor) {
        if ($ctor->fields !== []) {
            return false;
        }
    }

    return true;
}

/** @param list<IR\DataDecl> $dataDecls @return array<string, true> */
function newtypeConstructorMap(array $dataDecls): array
{
    $map = [];
    foreach ($dataDecls as $decl) {
        if (! $decl->isNewtype) {
            continue;
        }
        foreach ($decl->constructors as $ctor) {
            $map[$ctor->name] = true;
        }
    }

    return $map;
}

/** @param list<IR\DataDecl> $dataDecls @return array<string, int> */
function constructorArityMap(array $dataDecls): array
{
    $map = [];
    foreach ($dataDecls as $decl) {
        foreach ($decl->constructors as $ctor) {
            $map[$ctor->name] = \count($ctor->fields);
        }
    }

    return $map;
}

/**
 * Bool constructor → its host boolean (`False => false`, `True => true`).
 *
 * @param list<IR\DataDecl> $dataDecls
 * @return array<string, bool>
 */
function boolConstructorMap(array $dataDecls): array
{
    $map = [];
    foreach ($dataDecls as $decl) {
        if (! isBoolBackedData($decl)) {
            continue;
        }
        $ctors = $decl->constructors;
        $map[$ctors[0]->name] = false;
        $map[$ctors[1]->name] = true;
    }

    return $map;
}

/** @param array<string, mixed> $registryData @return array<string, true> */
function newtypeConstructorMapFromRegistry(array $registryData): array
{
    return newtypeConstructorMap(registryDataToDecls($registryData));
}

/**
 * The constructors a code generator erases as newtypes, for one module.
 *
 * The map is keyed by the bare name a pattern or a call writes, and one name can
 * be declared several times in a module's scope: `Crypto.Cipher.ChaCha` has
 * `newtype State = State Core`, `Crypto.MAC.Poly1305` has
 * `data State = State Key [ByteString]`, and `Crypto.Cipher.ChaChaPoly1305`
 * declares its own five-field `data State`. Erasing the wrapper of a data
 * constructor costs fields — `State encState macState aadLength plainLength
 * limit` would bind one and lose four — while keeping a newtype's wrapper is a
 * box the emitter merely does not avoid.
 *
 * So a name is erased only when every declaration of it the module can see is a
 * newtype, and the module's own declaration decides its own names.
 *
 * @param array<string, mixed> $importedData as the emit plan carries it
 * @param list<IR\DataDecl> $moduleData the module's own declarations
 * @return array<string, true>
 */
function newtypeConstructorsForModule(array $importedData, array $moduleData): array
{
    $importedDecls = registryDataToDecls($importedData);
    $importedNewtype = newtypeConstructorMap($importedDecls);
    $importedDataNames = \array_diff_key(constructorArityMap($importedDecls), $importedNewtype);

    $ownNewtype = newtypeConstructorMap($moduleData);
    $ownNames = constructorArityMap($moduleData);

    $map = [];
    foreach ($importedNewtype as $name => $_) {
        if (! isset($ownNames[$name]) && ! isset($importedDataNames[$name])) {
            $map[$name] = true;
        }
    }

    foreach ($ownNewtype as $name => $_) {
        $map[$name] = true;
    }

    return $map;
}

/** @param array<string, mixed> $registryData @return array<string, int> */
function constructorArityMapFromRegistry(array $registryData): array
{
    return constructorArityMap(registryDataToDecls($registryData));
}

/** @param array<string, mixed> $registryData @return array<string, bool> */
function boolConstructorMapFromRegistry(array $registryData): array
{
    return boolConstructorMap(registryDataToDecls($registryData));
}

// --- Lambda captures ----------------------------------------------------------

/**
 * Names a block must have in scope in order to *build* the lifted-function
 * values it references.
 *
 * A `FnRef` to a lifted function is materialized as a closure over that
 * function's own captures, which therefore have to be locals of the enclosing
 * function — yet they appear nowhere in the block's operand tree, so a capture
 * set computed from the operands alone misses them (an IO thunk holding
 * `catch io (\e -> …)` needs the lambda's captures, not just its own free
 * locals). Transitivity is already folded into `$lambdaMeta` by
 * {@see \Moggi\IR\Callables\captureMeta()}.
 *
 * @param array<string, array{captures: list<string>, params: list<string>}> $lambdaMeta
 * @return list<string>
 */
function lambdaCaptureNamesInBlock(IR\Block $block, array $lambdaMeta): array
{
    $names = [];
    $refs = collectLambdaRefsInBlock(
        $block,
        static fn (string $name): bool => isset($lambdaMeta[$name]),
    );
    foreach ($refs as $lambdaName) {
        foreach ($lambdaMeta[$lambdaName]['captures'] ?? [] as $capture) {
            $names[$capture] = true;
        }
    }

    return \array_keys($names);
}

// --- Statement locations ------------------------------------------------------

/**
 * Source location of a throwing call in operand position.
 *
 * A statement whose value is a call (`error "boom"`, an `exceptionThrow#`,
 * a call value) carries no location of its own; the call operand does. Only the
 * throwing intrinsics are stack frames — arithmetic/comparison intrinsics are
 * not. The raw division primops do belong to that set: they are unchecked by
 * design and trap on a zero divisor, so a program reaching one directly must
 * still get a frame for the statement that faulted.
 */
function operandCallSrcLoc(?IR\Operand $operand): ?IR\SrcLoc
{
    if ($operand === null) {
        return null;
    }

    if ($operand instanceof IR\Partial && $operand->srcLoc !== null) {
        return $operand->srcLoc;
    }

    $found = null;
    walkOperand($operand, static function (IR\Operand $op) use (&$found): void {
        if ($found !== null) {
            return;
        }
        if (
            $op instanceof IR\Intrinsic
            && $op->srcLoc !== null
            && reportsSourceLocation($op->name)
        ) {
            $found = $op->srcLoc;

            return;
        }
    });

    return $found;
}
