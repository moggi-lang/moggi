<?php declare(strict_types=1);

namespace Moggi\Semantics\Exhaustiveness;

use function Moggi\Semantics\Types\normalizeType;

use function Moggi\Semantics\Kernel\boolTypeName;

use Moggi\Semantics\TypeExpr\TCon;
use Moggi\Semantics\TypeExpr\TInt;
use Moggi\Semantics\TypeExpr\Type;
use Moggi\Semantics\Types\TypeCheckState;
use Moggi\Semantics\Types\TypeError;
use Moggi\Syntax\Ast;

use function Moggi\Semantics\Types\gadtConstructorMatches;
use function Moggi\Semantics\Types\prune;
use function Moggi\Semantics\Types\typeFail;

/**
 * Module-level bindings whose body is the host-boolean `true`, keyed `<Module>::<name>`.
 *
 * A guard is `otherwise` because the *library says so* — `Data.Bool` declares
 * `otherwise :: Bool; otherwise = True` — not because the compiler recognises a spelling. Reading the
 * declaration's own body is how the guard desugaring learns that a chain always succeeds: the fact is
 * the binding's definition, not its word.
 *
 * @param list<Ast\AstNode> $items the module's own declarations
 * @return array<string, true>
 */
function trueBindingOrigins(array $items, string $moduleName): array
{
    $trueCtor = null;
    foreach ($items as $item) {
        if (
            $item instanceof Ast\DataDecl
            && $item->name === boolTypeName()
            && \count($item->constructors) === 2
            && $item->constructors[0]->fields === []
            && $item->constructors[1]->fields === []
        ) {
            $trueCtor = $item->constructors[1]->name;
        }
    }

    if ($trueCtor === null) {
        return [];
    }

    $origins = [];
    foreach ($items as $item) {
        if (! $item instanceof Ast\FunctionDecl || $item->params !== []) {
            continue;
        }

        if (isNullaryCtorReference($item->body, $trueCtor)) {
            $origins[$moduleName . '::' . $item->name] = true;
        }
    }

    return $origins;
}

function isNullaryCtorReference(Ast\AstNode $expr, string $ctorName): bool
{
    if ($expr instanceof Ast\ConstructorRef) {
        return $expr->name === $ctorName;
    }

    return ($expr instanceof Ast\Variable || $expr instanceof Ast\QualifiedRef)
        && $expr->name === $ctorName;
}

/**
 * Whether a guard predicate is a reference *resolved to* one of those bindings. A reference with no
 * resolved origin is a local binder (`let otherwise = False in …`), so it is never claimed exhaustive.
 */
function guardIsConstantTrue(?Ast\AstNode $guard, array $trueOrigins): bool
{
    if (! $guard instanceof Ast\Variable && ! $guard instanceof Ast\QualifiedRef) {
        return false;
    }

    $origin = $guard->resolvedOrigin ?? null;

    return $origin !== null && isset($trueOrigins[$origin]);
}

function caseExhaustivenessProven(TypeCheckState $state, Ast\CaseExpr $expr, Type $scrutineeType): bool
{
    $mode = caseExhaustivenessMode($state, $expr, $scrutineeType);

    return match ($mode['kind']) {
        'covered' => true,
        'data' => dataCaseExhaustivenessProven($state, $expr, $mode['dataName'], $scrutineeType),
        'int' => intCaseExhaustivenessProven($expr),
        'list' => listCaseExhaustivenessProven($expr),
        default => false,
    };
}

function dataDeclarationForScrutinee(TypeCheckState $state, string $dataName, Type $scrutineeType): ?array
{
    $scrutineeType = normalizeType($state, prune($state, $scrutineeType));
    if ($scrutineeType instanceof TCon) {
        $module = $scrutineeType->module ?? '';
        if ($module !== '' && isset($state->moduleData[$module][$dataName])) {
            return $state->moduleData[$module][$dataName];
        }
    }

    if (isset($state->data[$dataName])) {
        return $state->data[$dataName];
    }

    foreach ($state->moduleData as $types) {
        if (isset($types[$dataName]) && \is_array($types[$dataName])) {
            return $types[$dataName];
        }
    }

    return null;
}

function dataCaseExhaustivenessProven(TypeCheckState $state, Ast\CaseExpr $expr, string $dataName, Type $scrutineeType): bool
{
    $data = dataDeclarationForScrutinee($state, $dataName, $scrutineeType);
    if ($data === null) {
        return false;
    }

    $covered = coveredDataConstructorsInCase($state, $expr);

    foreach ($data['constructors'] as $ctor) {
        if (isset($ctor['aliasOf'])) {
            continue;
        }
        if (! gadtConstructorMatches($state, $ctor, $scrutineeType)) {
            continue;
        }
        $canonical = $ctor['name'];
        if (empty($covered[$canonical])) {
            return false;
        }
    }

    return true;
}

function intCaseExhaustivenessProven(Ast\CaseExpr $expr): bool
{
    return intCaseCoverageMissing($expr) === [];
}

function intCaseCoverageMissing(Ast\CaseExpr $expr): array
{
    foreach ($expr->alts as $alt) {
        if (patternCoversAll($alt->pattern)) {
            return [];
        }
    }

    $literals = [];
    foreach ($expr->alts as $alt) {
        $pattern = patternUnderAs($alt->pattern);
        if ($pattern instanceof Ast\PatLit) {
            $literals[] = $pattern->value;
        }
    }

    return missingIntegerPatterns($literals);
}

function listCaseExhaustivenessProven(Ast\CaseExpr $expr): bool
{
    $coversEmpty = false;
    $coversNonempty = false;
    foreach ($expr->alts as $alt) {
        $coversEmpty = $coversEmpty || patternCoversEmptyList($alt->pattern);
        $coversNonempty = $coversNonempty || patternCoversNonemptyList($alt->pattern);
    }

    return $coversEmpty && $coversNonempty;
}

function checkCaseExhaustiveness(TypeCheckState $state, Ast\CaseExpr $expr, Type $scrutineeType): void
{
    $mode = caseExhaustivenessMode($state, $expr, $scrutineeType);

    match ($mode['kind']) {
        'covered' => null,
        'data' => checkDataCaseExhaustiveness($state, $expr, $mode['dataName'], $scrutineeType),
        'int' => checkIntCaseExhaustiveness($state, $expr),
        'list' => checkListCaseExhaustiveness($state, $expr),
        default => null,
    };
}

function checkDataCaseExhaustiveness(TypeCheckState $state, Ast\CaseExpr $expr, string $dataName, Type $scrutineeType): void
{
    $data = dataDeclarationForScrutinee($state, $dataName, $scrutineeType);
    if ($data === null) {
        return;
    }

    foreach ($expr->alts as $alt) {
        if (patternCoversAll($alt->pattern)) {
            return;
        }
    }

    $covered = coveredDataConstructorsInCase($state, $expr);

    $missing = [];
    foreach ($data['constructors'] as $ctor) {
        if (isset($ctor['aliasOf'])) {
            continue;
        }
        if (! gadtConstructorMatches($state, $ctor, $scrutineeType)) {
            continue;
        }
        if (empty($covered[$ctor['name']])) {
            $missing[] = formatMissingConstructorPattern($ctor);
        }
    }

    if ($missing === []) {
        return;
    }

    throw typeFailExhaustive(
        $state,
        'non-exhaustive case: missing patterns: ' . \implode(', ', $missing),
        $expr,
        $missing,
    );
}

/**
 * The kind of coverage a `case` has. `covered` is an alternative that matches every value, so
 * nothing is left to prove; the others name what the proof has to look at.
 *
 * @return array{kind: 'covered'|'data'|'int'|'list'|'none', dataName?: string}
 */
function caseExhaustivenessMode(TypeCheckState $state, Ast\CaseExpr $expr, Type $scrutineeType): array
{
    $scrutineeType = normalizeType($state, prune($state, $scrutineeType));

    foreach ($expr->alts as $alt) {
        if (patternCoversAll($alt->pattern)) {
            return ['kind' => 'covered'];
        }
    }

    $dataName = dataNameFromScrutinee($state, $scrutineeType)
        ?? dataNameFromCasePatterns($state, $expr);
    if ($dataName !== null) {
        return ['kind' => 'data', 'dataName' => $dataName];
    }

    // `[]` and `c : cs` decide coverage the same way over a list and over an
    // opaque `String`, so the patterns alone choose this mode — and before the
    // integer one, which would otherwise read a `""` alternative as an integer
    // literal. Price: nothing, since those patterns only fit a list or a String.
    if (listCaseFromPatterns($expr)) {
        return ['kind' => 'list'];
    }

    if ($scrutineeType instanceof TInt || intCaseFromPatterns($expr)) {
        return ['kind' => 'int'];
    }

    return ['kind' => 'none'];
}

function coveredDataConstructorsInCase(TypeCheckState $state, Ast\CaseExpr $expr): array
{
    $covered = [];
    foreach ($expr->alts as $alt) {
        foreach (coveredConstructors($state, $alt->pattern) as $ctor) {
            $covered[$ctor] = true;
        }
    }

    return $covered;
}

function intCaseFromPatterns(Ast\CaseExpr $expr): bool
{
    foreach ($expr->alts as $alt) {
        if (patternUnderAs($alt->pattern) instanceof Ast\PatLit) {
            return true;
        }
    }

    return false;
}

function listCaseFromPatterns(Ast\CaseExpr $expr): bool
{
    foreach ($expr->alts as $alt) {
        $pattern = patternUnderAs($alt->pattern);
        if ($pattern instanceof Ast\PatNil || $pattern instanceof Ast\PatCons) {
            return true;
        }
    }

    return false;
}

function checkListCaseExhaustiveness(TypeCheckState $state, Ast\CaseExpr $expr): void
{
    foreach ($expr->alts as $alt) {
        if (patternCoversAll($alt->pattern)) {
            return;
        }
    }

    $coversEmpty = false;
    $coversNonempty = false;
    foreach ($expr->alts as $alt) {
        $coversEmpty = $coversEmpty || patternCoversEmptyList($alt->pattern);
        $coversNonempty = $coversNonempty || patternCoversNonemptyList($alt->pattern);
    }

    if ($coversEmpty && $coversNonempty) {
        return;
    }

    $missing = [];
    if (! $coversEmpty) {
        $missing[] = '[]';
    }

    if (! $coversNonempty) {
        $missing[] = '(_ : _)';
    }

    throw typeFailExhaustive(
        $state,
        'non-exhaustive case: missing patterns: ' . \implode(', ', $missing),
        $expr,
        $missing,
    );
}

/**
 * @param list<string> $missing
 */
function typeFailExhaustive(
    TypeCheckState $state,
    string $message,
    Ast\AstNode $at,
    array $missing,
): TypeError {
    $err = typeFail($state, $message, $at);
    $err->missingPatterns = $missing;
    $err->diagnosticCode = 'non-exhaustive';

    return $err;
}

function patternCoversEmptyList(Ast\AstNode $pattern): bool
{
    $pattern = patternUnderAs($pattern);

    return match ($pattern::class) {
        Ast\PatWild::class,
        Ast\PatVar::class,
        Ast\PatNil::class => true,
        // The empty string is the empty case of a `String`, as `[]` is of a list.
        Ast\PatLit::class => $pattern->value === '',
        Ast\PatCons::class => false,
        default => patternCoversAll($pattern),
    };
}

function patternCoversNonemptyList(Ast\AstNode $pattern): bool
{
    $pattern = patternUnderAs($pattern);

    return match ($pattern::class) {
        Ast\PatWild::class,
        Ast\PatVar::class,
        Ast\PatCons::class => true,
        Ast\PatNil::class => false,
        default => patternCoversAll($pattern),
    };
}

function checkIntCaseExhaustiveness(TypeCheckState $state, Ast\CaseExpr $expr): void
{
    $missing = intCaseCoverageMissing($expr);
    if ($missing === []) {
        return;
    }

    throw typeFailExhaustive(
        $state,
        formatIntCaseMissingMessage($missing),
        $expr,
        $missing,
    );
}

/** @param array<int, string> $missing */
function formatIntCaseMissingMessage(array $missing): string
{
    $literals = \array_values(\array_filter($missing, static fn (string $pattern): bool => $pattern !== '_'));
    $needsCatchAll = \in_array('_', $missing, true);

    if ($literals === [] && $needsCatchAll) {
        return 'non-exhaustive case: add a catch-all (_) pattern';
    }

    if ($literals !== [] && $needsCatchAll) {
        return 'non-exhaustive case: missing patterns: ' . \implode(', ', $literals) . '; add a catch-all (_) pattern';
    }

    return 'non-exhaustive case: missing patterns: ' . \implode(', ', $missing);
}

/** @param array<int, int> $literals */
function missingIntegerPatterns(array $literals): array
{
    $literals = \array_values(\array_unique($literals));
    \sort($literals);

    $missing = [];
    for ($i = 0; $i < \count($literals) - 1; ++$i) {
        for ($value = $literals[$i] + 1; $value < $literals[$i + 1]; ++$value) {
            $missing[] = (string) $value;
        }
    }

    $missing[] = '_';

    return $missing;
}

function dataNameFromScrutinee(TypeCheckState $state, Type $scrutineeType): ?string
{
    if (! $scrutineeType instanceof TCon) {
        return null;
    }

    if (isset($state->associatedFamilies[$scrutineeType->name])) {
        return null;
    }

    if (isset($state->data[$scrutineeType->name])) {
        return $scrutineeType->name;
    }

    $module = $scrutineeType->module ?? '';
    if ($module !== '' && isset($state->moduleData[$module][$scrutineeType->name])) {
        return $scrutineeType->name;
    }

    foreach ($state->moduleData as $types) {
        if (isset($types[$scrutineeType->name])) {
            return $scrutineeType->name;
        }
    }

    return null;
}

function dataNameFromCasePatterns(TypeCheckState $state, Ast\CaseExpr $expr): ?string
{
    foreach ($expr->alts as $alt) {
        $pattern = patternUnderAs($alt->pattern);
        if (! $pattern instanceof Ast\PatCon && ! $pattern instanceof Ast\PatRecord) {
            continue;
        }

        foreach ($state->data as $name => $data) {
            foreach ($data['constructors'] as $ctor) {
                if ($ctor['name'] === $pattern->name) {
                    return $name;
                }
            }
        }
        foreach ($state->moduleData as $types) {
            foreach ($types as $name => $data) {
                if (! \is_array($data)) {
                    continue;
                }
                foreach ($data['constructors'] ?? [] as $ctor) {
                    if (($ctor['name'] ?? null) === $pattern->name) {
                        return $name;
                    }
                }
            }
        }
    }

    return null;
}

/**
 * The pattern an as-pattern matches, with every `name@` binding peeled away.
 *
 * Coverage is the sub-pattern's: `xs@(x : _)` covers exactly what `(x : _)`
 * covers, and the binding adds nothing to match.
 */
function patternUnderAs(Ast\AstNode $pattern): Ast\AstNode
{
    while ($pattern instanceof Ast\PatAs) {
        $pattern = $pattern->pattern;
    }

    return $pattern;
}

function patternCoversAll(Ast\AstNode $pattern): bool
{
    $pattern = patternUnderAs($pattern);

    return $pattern instanceof Ast\PatWild
        || $pattern instanceof Ast\PatVar
        || $pattern instanceof Ast\PatView;
}

function coveredConstructors(TypeCheckState $state, Ast\AstNode $pattern): array
{
    $pattern = patternUnderAs($pattern);

    return match ($pattern::class) {
        Ast\PatCon::class,
        Ast\PatRecord::class => [canonicalConstructorName($state, $pattern->name)],
        default => [],
    };
}

function canonicalConstructorName(TypeCheckState $state, string $name): string
{
    return $state->constructorRenames[$name] ?? $name;
}

/** @param array{name: string, fields: array<int, string>, surfaceFieldCount?: int} $ctor */
function formatMissingConstructorPattern(array $ctor): string
{
    $fields = $ctor['surfaceFieldCount'] ?? \count($ctor['fields']);
    if ($fields === 0) {
        return $ctor['name'];
    }

    return $ctor['name'] . ' ' . \implode(' ', \array_fill(0, $fields, '_'));
}
