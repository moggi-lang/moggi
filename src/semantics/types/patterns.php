<?php declare(strict_types=1);

namespace Moggi\Semantics\Types;

use Moggi\Semantics\TypeExpr\Scheme;
use Moggi\Semantics\TypeExpr\TArrow;
use Moggi\Semantics\TypeExpr\TChar;
use Moggi\Semantics\TypeExpr\TCon;
use Moggi\Semantics\TypeExpr\TInt;
use Moggi\Semantics\TypeExpr\TInt16;
use Moggi\Semantics\TypeExpr\TInt32;
use Moggi\Semantics\TypeExpr\TInt64;
use Moggi\Semantics\TypeExpr\TInt8;
use Moggi\Semantics\TypeExpr\TStr;
use Moggi\Semantics\TypeExpr\TUnit;
use Moggi\Semantics\TypeExpr\TWord;
use Moggi\Semantics\TypeExpr\TWord16;
use Moggi\Semantics\TypeExpr\TWord32;
use Moggi\Semantics\TypeExpr\TWord64;
use Moggi\Semantics\TypeExpr\TWord8;
use Moggi\Semantics\TypeExpr\TVar;
use Moggi\Semantics\TypeExpr\Type;
use Moggi\Syntax\Ast;
use function Moggi\Patterns\Walk\patternDuplicateBinder;
use function Moggi\Patterns\Walk\patternVariableNames;
use function Moggi\Patterns\Walk\patternVariableNamesOrdered;
use function Moggi\Semantics\IntrinsicRegistry\shortCircuitPrimopId;
use function Moggi\Semantics\Kernel\literalRole;
use function Moggi\Semantics\TypeExpr\scheme;
use function Moggi\Semantics\TypeExpr\schemeFreeTypeVars;

/**
 * Whether the literal's type compares with a host primitive, i.e. the pattern
 * test the lowering emits (`$x === 0`) is already the literal's own.
 */
function literalPatternHostPrimitive(Type $type): bool
{
    $type = canonicalPrimitiveType($type);

    return $type instanceof TInt
        || $type instanceof TInt8
        || $type instanceof TInt16
        || $type instanceof TInt32
        || $type instanceof TInt64
        || $type instanceof TWord
        || $type instanceof TWord8
        || $type instanceof TWord16
        || $type instanceof TWord32
        || $type instanceof TWord64;
}
/**
 * A numeric literal in a pattern is an overloaded literal, not an `Int` pattern:
 * `f 0 = "zero"` has to mean `Integral i => i -> String` and test `i`'s own zero,
 * so the same clause works at every `Integral` instance. base spells that out by
 * hand as an equality against the literal; this is the same thing.
 *
 * At a host primitive (`Int`, `Int64`, `Word8`, `String`, …) the pattern test the
 * lowering already emits is the literal's own, so the literal stays in the
 * pattern and nothing changes for it.
 *
 * @param array<string, Scheme> $env
 * @return array<string, Scheme>
 */
function overloadedLiteralPatterns(TypeCheckState $state, Ast\Alt $alt, array $env): array
{
    $tests = [];
    $alt->pattern = overloadedLiteralPatternNode($state, $alt->pattern, $tests, $env);
    if ($tests === []) {
        return $env;
    }

    $at = $alt->pattern;
    $alt->body = new Ast\GuardsExpr(
        [new Ast\Guarded(literalPatternCondition($tests), $alt->body, $at->line, $at->col, $at->endCol)],
        $at->line,
        $at->col,
        $at->endCol,
    );

    return $env;
}

/**
 * Whether a numeric literal pattern is an *overloaded* literal.
 *
 * `f 0 = …` means what it means in `base`: the pattern is `0` at the pattern's
 * own type, tested with that type's `==`, so the clause works at every `Num`
 * instance and its type is whatever the use sites pin it to. A pattern at a
 * machine type keeps the host comparison instead (see
 * {@see literalPatternHostPrimitive}).
 */
function literalPatternIsOverloaded(TypeCheckState $state, Type $type): bool
{
    return classWithRole($state, literalRole()) !== null && ! literalPatternHostPrimitive($type);
}

function overloadedLiteralPatternNode(TypeCheckState $state, Ast\AstNode $pattern, array &$tests, array &$env): Ast\AstNode
{
    if ($pattern instanceof Ast\PatLit && \is_int($pattern->value)) {
        $type = prune($state, $pattern->inferredInternalType ?? throw typeFail(
            $state,
            'literal pattern has no inferred type',
            $pattern,
        ));
        if (! literalPatternIsOverloaded($state, $type)) {
            return $pattern;
        }

        $binder = new Ast\PatVar('__litpat', $pattern->line, $pattern->col, $pattern->endCol);
        $binder->patternType = $pattern->patternType;
        $binder->binderId = ++$state->nextBinderId;
        $name = '__litpat' . $binder->binderId;
        $binder->name = $name;
        $binder->inferredInternalType = $type;
        $binder->inferredType = internalTypeToAst($type, $state->subst);
        $state->registerBinder($name, $binder->binderId);
        $env[binderKey($binder->binderId)] = scheme($type, []);
        $literal = new Ast\IntegerLit($pattern->value, $pattern->line, $pattern->col, $pattern->endCol);
        $literal->digits = $pattern->digits;
        $tests[] = new Ast\Infix(
            '==',
            new Ast\Variable($name, $pattern->line, $pattern->col, $pattern->endCol),
            $literal,
            $pattern->line,
            $pattern->col,
            $pattern->endCol,
        );

        return $binder;
    }

    if ($pattern instanceof Ast\PatCons) {
        $pattern->head = overloadedLiteralPatternNode($state, $pattern->head, $tests, $env);
        $pattern->tail = overloadedLiteralPatternNode($state, $pattern->tail, $tests, $env);

        return $pattern;
    }

    if ($pattern instanceof Ast\PatCon) {
        foreach ($pattern->args as $i => $arg) {
            $pattern->args[$i] = overloadedLiteralPatternNode($state, $arg, $tests, $env);
        }

        return $pattern;
    }

    if ($pattern instanceof Ast\PatTuple) {
        foreach ($pattern->elements as $i => $element) {
            $pattern->elements[$i] = overloadedLiteralPatternNode($state, $element, $tests, $env);
        }

        return $pattern;
    }

    if ($pattern instanceof Ast\PatRecord) {
        foreach ($pattern->fields as $field) {
            $field->pattern = overloadedLiteralPatternNode($state, $field->pattern, $tests, $env);
        }

        return $pattern;
    }

    if ($pattern instanceof Ast\PatAs) {
        $pattern->pattern = overloadedLiteralPatternNode($state, $pattern->pattern, $tests, $env);

        return $pattern;
    }

    return $pattern;
}

/**
 * The condition all of an alternative's literal tests have to satisfy.
 *
 * The conjunction is `boolAnd#` rather than `&&` on purpose: the node is built
 * here, where the module's `&&` need not be in scope.
 *
 * @param list<Ast\Infix> $tests
 */
function literalPatternCondition(array $tests): Ast\AstNode
{
    $condition = $tests[0];
    foreach (\array_slice($tests, 1) as $test) {
        $condition = new Ast\Infix('&&', $condition, $test, $test->line, $test->col, $test->endCol);
        $condition->compilerIntrinsic = shortCircuitPrimopId('bool-and');
    }

    return $condition;
}

/**
 * @param array<int, Ast\Binding> $bindings
 */
function assertBindingGroupLinear(TypeCheckState $state, array $bindings): void
{
    $seen = [];
    foreach ($bindings as $binding) {
        assertPatternLinear($state, $binding->pattern);
        foreach (patternVariableNamesOrdered($binding->pattern) as $name) {
            if (isset($seen[$name])) {
                throw typeFail(
                    $state,
                    "duplicate binding `{$name}` in the same group",
                    $binding->pattern,
                );
            }
            $seen[$name] = true;
        }
    }
}

/** @param array<int, Ast\AstNode> $params */
function assertParamListLinear(TypeCheckState $state, array $params): void
{
    $seen = [];
    foreach ($params as $param) {
        assertPatternLinear($state, $param);
        foreach (patternVariableNamesOrdered($param) as $name) {
            if (isset($seen[$name])) {
                throw typeFail($state, "duplicate binding `{$name}` in the same group", $param);
            }
            $seen[$name] = true;
        }
    }
}

function assertPatternLinear(TypeCheckState $state, Ast\AstNode $pattern): void
{
    $dup = patternDuplicateBinder($pattern);
    if ($dup !== null) {
        throw typeFail($state, "conflicting definitions for `{$dup[0]}`", $dup[1]);
    }
}

/**
 * Allocate the identity of every variable a pattern binds, and make it the spelling's meaning in the
 * current frame — before anything is checked against those bindings.
 *
 * A recursive group has to refer to its own members before their bodies exist, so the identities are
 * allocated here rather than by {@see bindPattern} on the way out. Declaring them first is what a
 * name-keyed pre-binding cannot do: a member's RHS then resolves its own name (or a sibling's) to the
 * group's binder, not to whatever same-spelling binding happens to be in scope outside it.
 *
 * Binding the site later reuses the identity (`bindPattern` allocates only when there is none), so a
 * binding site has one identity however many times it is visited.
 *
 * @return array<string, int> spelling => identity, in left-to-right source order
 */
function declarePatternBinders(TypeCheckState $state, Ast\AstNode $pattern, array &$env): array
{
    $declared = [];
    $walk = static function (Ast\AstNode $pattern) use (&$walk, $state, &$env, &$declared): void {
        match ($pattern::class) {
            Ast\PatWild::class,
            Ast\PatLit::class,
            Ast\PatChar::class,
            Ast\PatNil::class => null,
            Ast\PatVar::class => (static function () use ($pattern, $state, &$env, &$declared): void {
                $pattern->binderId ??= ++$state->nextBinderId;
                $state->registerBinder($pattern->name, $pattern->binderId);
                $entry = scheme(freshType($state), []);
                $entry->binderId = $pattern->binderId;
                $env[binderKey($pattern->binderId)] = $entry;
                $declared[$pattern->name] = $pattern->binderId;
            })(),
            Ast\PatCon::class => (static function () use ($pattern, $walk): void {
                foreach ($pattern->args as $arg) {
                    $walk($arg);
                }
            })(),
            Ast\PatRecord::class => (static function () use ($pattern, $walk): void {
                foreach ($pattern->fields as $field) {
                    $walk($field->pattern);
                }
            })(),
            Ast\PatTuple::class => (static function () use ($pattern, $walk): void {
                foreach ($pattern->elements as $element) {
                    $walk($element);
                }
            })(),
            Ast\PatCons::class => (static function () use ($pattern, $walk): void {
                $walk($pattern->head);
                $walk($pattern->tail);
            })(),
            Ast\PatAs::class => (static function () use ($pattern, $state, &$env, &$declared, $walk): void {
                $pattern->binderId ??= ++$state->nextBinderId;
                $state->registerBinder($pattern->name, $pattern->binderId);
                $entry = scheme(freshType($state), []);
                $entry->binderId = $pattern->binderId;
                $env[binderKey($pattern->binderId)] = $entry;
                $declared[$pattern->name] = $pattern->binderId;
                $walk($pattern->pattern);
            })(),
            Ast\PatView::class => (static function () use ($pattern, $walk): void {
                $walk($pattern->pattern);
            })(),
            default => throw typeFail($state, 'unsupported pattern ' . $pattern::class),
        };
    };
    $walk($pattern);

    return $declared;
}

function bindPattern(TypeCheckState $state, Ast\AstNode $pattern, Type $expected, array $env, bool $generalize = false, array $constraints = []): array
{
    if ($pattern->patternType !== null) {
        $annotated = astType($state, $pattern->patternType);
        unify($state, $expected, $annotated, $pattern);
        $expected = prune($state, $annotated);
    }

    return match ($pattern::class) {
        Ast\PatWild::class => [$expected, $env],
        Ast\PatVar::class => (static function () use ($state, $pattern, $expected, $env, $generalize, $constraints): array {
            $pattern->binderId ??= ++$state->nextBinderId;
            $state->registerBinder($pattern->name, $pattern->binderId);
            [$type, $env] = bindVar($state, $pattern->binderId, $pattern->name, $expected, $env, $generalize, $constraints);
            if (isset($env[binderKey($pattern->binderId)])) {
                $env[binderKey($pattern->binderId)]->binderId = $pattern->binderId;
            }
            $pattern->inferredInternalType = prune($state, $type);
            $pattern->inferredType = internalTypeToAst(prune($state, $type), $state->subst);

            return [$type, $env];
        })(),
        Ast\PatLit::class => (static function () use ($state, $pattern, $expected, $env): array {
            if (\is_string($pattern->value)) {
                unify($state, $expected, new TStr());
            }
            $pattern->inferredInternalType = prune($state, $expected);
            $pattern->inferredType = internalTypeToAst(prune($state, $expected), $state->subst);

            return [$expected, $env];
        })(),
        Ast\PatChar::class => (static function () use ($state, $expected, $env): array {
            unify($state, $expected, new TChar());

            return [$expected, $env];
        })(),
        Ast\PatCon::class => bindConPattern($state, $pattern, $expected, $env, $generalize, $constraints),
        Ast\PatRecord::class => bindRecordPattern($state, $pattern, $expected, $env, $generalize, $constraints),
        Ast\PatTuple::class => bindTuplePattern($state, $pattern, $expected, $env, $generalize, $constraints),
        Ast\PatNil::class => bindNilPattern($state, $expected, $env, $pattern),
        Ast\PatCons::class => bindConsPattern($state, $pattern, $expected, $env, $generalize, $constraints),
        Ast\PatAs::class => bindAsPattern($state, $pattern, $expected, $env, $generalize, $constraints),
        Ast\PatView::class => bindViewPattern($state, $pattern, $expected, $env, $generalize, $constraints),
        default => throw typeFail($state, 'unsupported pattern ' . $pattern::class),
    };
}

/**
 * Bind an as-pattern: the name takes the whole value the sub-pattern matches.
 *
 * The name is bound at the type the sub-pattern is matched against, so
 * `c@(x : xs)` has `c :: [a]` and both bindings carry one type; the
 * sub-pattern then binds its own names exactly as it would alone.
 */
function bindAsPattern(TypeCheckState $state, Ast\PatAs $pattern, Type $expected, array $env, bool $generalize, array $constraints): array
{
    $pattern->binderId ??= ++$state->nextBinderId;
    $state->registerBinder($pattern->name, $pattern->binderId);
    [$type, $env] = bindVar($state, $pattern->binderId, $pattern->name, $expected, $env, $generalize, $constraints);
    if (isset($env[binderKey($pattern->binderId)])) {
        $env[binderKey($pattern->binderId)]->binderId = $pattern->binderId;
    }
    $pattern->inferredInternalType = prune($state, $type);
    $pattern->inferredType = internalTypeToAst(prune($state, $type), $state->subst);

    return bindPattern($state, $pattern->pattern, $expected, $env, $generalize, $constraints);
}

/**
 * Bind a view pattern: the expression turns the scrutinee into the value the
 * sub-pattern matches.
 *
 * The expression is checked at `$expected -> $result` in the pattern's own
 * environment, so it may read the enclosing parameters; it binds nothing, and
 * the sub-pattern then binds `$result` exactly as it would in an ordinary
 * pattern. Matching failure is the sub-pattern's, so a case arm falls through
 * the way it does for any other pattern.
 */
function bindViewPattern(TypeCheckState $state, Ast\PatView $pattern, Type $expected, array $env, bool $generalize, array $constraints): array
{
    $viewType = inferExpr($state, $pattern->expression, $env);
    $result = freshType($state);
    unify($state, $viewType, new \Moggi\Semantics\TypeExpr\TArrow($expected, $result), $pattern->expression);
    return bindPattern($state, $pattern->pattern, $result, $env, $generalize, $constraints);
}

/**
 * Bind one variable to the environment **under the identity the checker allocated for it**.
 *
 * `$name` is carried only for the diagnostics a scheme does not hold; storage is keyed by the
 * binder, so binding a second variable of the same spelling adds an entry instead of replacing the
 * first one. Reachability is decided once, by the scope frame (`$state->registerBinder()`), not by
 * which write to a name-keyed map happened last.
 *
 * @param array<int|string, Scheme> $env
 * @return array{0: Type, 1: array<int|string, Scheme>}
 */
function bindVar(TypeCheckState $state, int $binder, string $name, Type $type, array $env, bool $generalize, array $constraints = []): array
{
    if ($generalize) {
        $type = prune($state, $type);
        $constraints = refreshConstraintArgs($state, $constraints);
        $candidateBound = schemeBoundVars($type, $env, $constraints);
        defaultDeferredPatternsForNames($state, $candidateBound);
        $type = prune($state, $type);
        $env[binderKey($binder)] = scheme($type, schemeBoundVars($type, $env, $constraints), $constraints);
    } else {
        $env[binderKey($binder)] = scheme(prune($state, $type), []);
    }

    return [$type, $env];
}

function generalizePatternBindings(TypeCheckState $state, Ast\AstNode $pattern, array $env, array $constraints = []): array
{
    $monomorphicEnv = pruneEnvSchemes($state, $env);
    foreach (patternVariableNames($pattern) as $name) {
        $binder = $state->resolveBinder($name);
        if ($binder === null || ! isset($monomorphicEnv[binderKey($binder)])) {
            continue;
        }

        $type = prune($state, $monomorphicEnv[binderKey($binder)]->type);
        $schemeEnv = $monomorphicEnv;
        unset($schemeEnv[binderKey($binder)]);
        $refreshedConstraints = refreshConstraintArgs($state, $constraints);
        defaultDeferredPatternsForNames($state, schemeBoundVars($type, $schemeEnv, $refreshedConstraints));
        $type = prune($state, $type);
        $schemeEnv = pruneEnvSchemes($state, $schemeEnv);
        $newScheme = scheme($type, schemeBoundVars($type, $schemeEnv, $refreshedConstraints), $refreshedConstraints);
        $newScheme->binderId = $monomorphicEnv[binderKey($binder)]->binderId
            ?? $env[binderKey($binder)]->binderId
            ?? null;
        $env[binderKey($binder)] = $newScheme;
    }

    return $env;
}

function pruneEnvSchemes(TypeCheckState $state, array $env): array
{
    foreach ($env as $name => $entry) {
        $bound = \array_fill_keys($entry->bound, true);
        $type = prune($state, $entry->type, $bound);
        $constraints = refreshConstraintArgs($state, $entry->constraints, $bound);

        $env[$name] = $entry->withPruned(
            $type,
            $constraints,
            schemeFreeTypeVars($type, $entry->bound, $constraints),
            refreshConstraintArgs($state, $entry->dicts, $bound),
        );
    }

    return $env;
}

/**
 * Resolve the module prefix of a qualified constructor pattern.
 *
 * `M.Con` spells a constructor the module prefix M reaches. The typechecker
 * keeps constructors by their local spelling, so the prefix is resolved here
 * and the pattern continues as `Con`, carrying M's scheme when M alone imports
 * it (a qualified-only import leaves no bare `Con` in scope).
 *
 * @return array{0: string, 1: ?Scheme} the local constructor name and the
 *   scheme reached through the prefix, or null when the pattern is unqualified
 */
function qualifiedConstructorName(TypeCheckState $state, Ast\AstNode $pattern, string $name): array
{
    if (! \str_contains($name, '.')) {
        return [$name, null];
    }

    $separator = \strrpos($name, '.');
    $prefix = \substr($name, 0, $separator);
    $local = \substr($name, $separator + 1);
    if (! isset($state->qualifiedModules[$prefix])) {
        throw typeFail(
            $state,
            appendDidYouMean(
                "unknown module prefix `{$prefix}`",
                $prefix,
                \array_keys($state->qualifiedModules),
            ),
            $pattern,
        );
    }

    $scheme = $state->qualifiedEnv[$prefix][$local] ?? $state->env[$local] ?? null;
    if ($scheme === null) {
        throw typeFail($state, "unknown constructor {$name}", $pattern);
    }

    return [$local, $scheme];
}

/**
 * The environment a qualified GADT constructor pattern binds from.
 *
 * A GADT binds its constructor from the environment by local name; a
 * qualified-only import has no bare name there, so the prefix's scheme is
 * added for the alternative it heads.
 *
 * @param array<string, Scheme> $env
 * @return array<string, Scheme>
 */
function gadtConstructorEnv(array $env, string $name, ?Scheme $scheme): array
{
    if ($scheme === null) {
        return $env;
    }

    return [$name => $scheme] + $env;
}

function bindConPattern(TypeCheckState $state, Ast\PatCon $pattern, Type $expected, array $env, bool $generalize, array $constraints = []): array
{
    [$constructorName, $qualifiedScheme] = qualifiedConstructorName($state, $pattern, $pattern->name);
    $pattern->name = $constructorName;

    $meta = lookupConstructorMeta($state, $pattern->name);
    if ($meta !== null && ! empty($meta['gadt'])) {
        return bindGadtConPattern(
            $state,
            $pattern,
            $pattern->args,
            $expected,
            gadtConstructorEnv($env, $pattern->name, $qualifiedScheme),
            $generalize,
            $constraints,
            $meta,
            $qualifiedScheme,
        );
    }

    $ctorScheme = $qualifiedScheme
        ?? $state->env[$pattern->name]
        ?? throw typeFail($state, "unknown constructor {$pattern->name}", $pattern);
    $ctorType = instantiate($state, $ctorScheme);
    $result = $ctorType;
    $fieldTypes = [];
    foreach ($pattern->args as $arg) {
        if (! $result instanceof TArrow) {
            throw typeFail($state, "constructor {$pattern->name} applied to too many arguments", $pattern);
        }
        $fieldTypes[] = stripDictArgConstraints($result->from);
        $result = $result->to;
    }

    unify($state, $expected, $result);

    foreach ($pattern->args as $i => $arg) {
        [$argType, $env] = bindPattern($state, $arg, $fieldTypes[$i], $env, generalize: false, constraints: $constraints);
    }
    if ($generalize) {
        $env = generalizePatternBindings($state, $pattern, $env, $constraints);
    }

    return [$expected, $env];
}

/**
 * Bind one GADT constructor pattern.
 *
 * Three things distinguish it from an ordinary constructor pattern:
 *
 *  - the constructor's existential variables become rigid, so they cannot be
 *    equated with anything outside the match (see {@see instantiateGadtConstructor()});
 *  - the context's dictionaries are fields the source does not write, so they
 *    are bound first and made the alternative's ambient evidence;
 *  - the written result type is unified with the scrutinee *by refinement*,
 *    so `Lit :: Expr Int` at `Expr a` proves `a ~ Int` instead of failing.
 *
 * @param list<Ast\AstNode> $subpatterns the pattern's own sub-patterns, in field order
 * @param array<string, Scheme> $env
 * @param array<string, mixed> $meta
 * @param ?Scheme $qualifiedScheme the scheme reached through the module prefix, when the pattern was qualified
 * @return array{0: Type, 1: array<string, Scheme>}
 */
function bindGadtConPattern(
    TypeCheckState $state,
    Ast\AstNode $pattern,
    array $subpatterns,
    Type $expected,
    array $env,
    bool $generalize,
    array $constraints,
    array $meta,
    ?Scheme $qualifiedScheme = null,
): array {
    $ctorScheme = $qualifiedScheme
        ?? $state->env[$pattern->name]
        ?? throw typeFail($state, "unknown constructor {$pattern->name}", $pattern);
    $instantiated = instantiateGadtConstructor($state, $ctorScheme, $meta['existentials'] ?? []);
    $ctorType = $instantiated['type'];

    [$contextPatterns, $env, $contextFieldNames] = bindGadtContextFields(
        $state,
        $pattern,
        $instantiated['constraints'],
        $env,
    );

    $result = $ctorType;
    $fieldTypes = [];
    foreach ($subpatterns as $arg) {
        if (! $result instanceof TArrow) {
            throw typeFail($state, "constructor {$pattern->name} applied to too many arguments", $pattern);
        }
        $fieldTypes[] = stripDictArgConstraints($result->from);
        $result = $result->to;
    }

    unifyGadtResult($state, $expected, $result, $pattern);

    foreach ($subpatterns as $i => $arg) {
        [$argType, $env] = bindPattern($state, $arg, $fieldTypes[$i], $env, generalize: false, constraints: $constraints);
    }

    if ($contextPatterns !== []) {
        if ($pattern instanceof Ast\PatCon) {
            $pattern->args = [...$contextPatterns, ...$subpatterns];
        } elseif ($pattern instanceof Ast\PatRecord) {
            foreach ($contextPatterns as $i => $contextPattern) {
                $pattern->fields[] = new Ast\PatField(
                    $contextFieldNames[$i],
                    $contextPattern,
                    $pattern->line,
                    $pattern->col,
                    $pattern->endCol,
                );
            }
        }
    }

    if ($instantiated['constraints'] !== []) {
        installConstraintMethods($state, $instantiated['constraints'], $env);
    }

    if ($generalize) {
        $env = generalizePatternBindings($state, $pattern, $env, $constraints);
    }

    return [$expected, $env];
}

/**
 * @param array<string, Scheme> $env
 * @return array{0: Type, 1: array<string, Scheme>}
 */

function flexiblePatternScrutinee(TypeCheckState $state, Type $type): ?TVar
{
    $type = prune($state, $type);
    if (! $type instanceof TVar) {
        return null;
    }

    if (isset($state->rigidVars[$type->name])
        || \str_contains($type->name, '$sk')
        || isset($state->gadtEqualities[$type->name])) {
        return null;
    }

    return $type;
}

function bindNilPattern(TypeCheckState $state, Type $expected, array $env, ?Ast\PatNil $pattern = null): array
{
    $pruned = prune($state, $expected);
    // `[]` on a String is "the empty string", which is the same shape with a
    // different meaning: `String` is opaque, so the pattern says which it is.
    if ($pruned instanceof TStr) {
        if ($pattern !== null) {
            $pattern->onString = true;
        }

        return [$expected, $env];
    }

    $variable = flexiblePatternScrutinee($state, $pruned);
    if ($variable !== null) {
        if ($pattern !== null) {
            $state->deferredPatterns[$variable->name][] = ['node' => $pattern, 'kind' => 'nil'];
        }

        return [$expected, $env];
    }

    unify($state, $expected, new TCon('List', [freshType($state)]));

    return [$expected, $env];
}

/**
 * Settle the deferred `[]`/`(c : cs)` pattern choices on a variable once its
 * type is known: a `String` makes the heads `Char` and the tails `String`; a
 * list makes every tail a list of the head's element type. A variable still
 * bound to another variable moves its obligations across.
 */
function resolveDeferredPatternsForVar(TypeCheckState $state, string $name): void
{
    if (! isset($state->deferredPatterns[$name])) {
        return;
    }

    $entries = $state->deferredPatterns[$name];
    unset($state->deferredPatterns[$name]);
    $resolved = prune($state, new TVar($name));

    if ($resolved instanceof TVar) {
        if ($resolved->name !== $name) {
            foreach ($entries as $entry) {
                $state->deferredPatterns[$resolved->name][] = $entry;
            }
        } else {
            $state->deferredPatterns[$name] = $entries;
        }

        return;
    }

    if ($resolved instanceof TStr) {
        foreach ($entries as $entry) {
            $entry['node']->onString = true;
            if ($entry['kind'] === 'cons') {
                unify($state, $entry['headType'], new TChar(), $entry['node']);
                unify($state, $entry['tailType'], new TStr(), $entry['node']);
            }
        }

        return;
    }

    if ($resolved instanceof TCon && $resolved->name === 'List' && \count($resolved->args) === 1) {
        $element = $resolved->args[0];
        foreach ($entries as $entry) {
            $entry['node']->onString = false;
            if ($entry['kind'] === 'cons') {
                unify($state, $entry['headType'], $element, $entry['node']);
                unify($state, $entry['tailType'], new TCon('List', [$element]), $entry['node']);
            }
        }

        return;
    }

    // Neither a String nor a list: report it as the list mismatch the pattern
    // would make, at the pattern that asked.
    $element = freshType($state);
    unify($state, $resolved, new TCon('List', [$element]), $entries[0]['node']);
}

/**
 * Default the deferred patterns of the named variables to lists. Called when
 * the variables are about to be generalised, where no later use can choose a
 * `String` for them.
 *
 * @param list<string> $names
 */
function defaultDeferredPatternsForNames(TypeCheckState $state, array $names): void
{
    foreach ($names as $name) {
        if (! isset($state->deferredPatterns[$name])) {
            continue;
        }

        $variable = prune($state, new TVar($name));
        if (! $variable instanceof TVar) {
            resolveDeferredPatternsForVar($state, $name);
            continue;
        }

        $element = freshType($state);
        unify($state, $variable, new TCon('List', [$element]));
        if (isset($state->deferredPatterns[$name])) {
            resolveDeferredPatternsForVar($state, $name);
        }
    }
}

/**
 * Default deferred pattern variables that occur in a declaration's type when
 * the declaration is finished.
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @param list<string> $skip variables that stay skolems
 */
function defaultDeferredPatternsForType(TypeCheckState $state, Type $type, array $constraints = [], array $skip = []): void
{
    $vars = typeVars($type);
    foreach ($constraints as $constraint) {
        foreach ($constraint->args as $arg) {
            $vars += typeVars($arg);
        }
    }
    foreach ($skip as $name) {
        unset($vars[$name]);
    }

    defaultDeferredPatternsForNames($state, \array_keys($vars));
}

/**
 * @param array<string, Scheme> $env
 * @return array{0: Type, 1: array<string, Scheme>}
 */

function bindConsPattern(TypeCheckState $state, Ast\PatCons $pattern, Type $expected, array $env, bool $generalize, array $constraints = []): array
{
    $pruned = prune($state, $expected);
    // `c : cs` on a String splits one scalar off the front: the head is a Char
    // and the tail the rest of the String.
    if ($pruned instanceof TStr) {
        $pattern->onString = true;
        [$_, $env] = bindPattern($state, $pattern->head, new TChar(), $env, generalize: false, constraints: $constraints);
        [$_, $env] = bindPattern($state, $pattern->tail, new TStr(), $env, generalize: false, constraints: $constraints);

        if ($generalize) {
            $env = generalizePatternBindings($state, $pattern, $env, $constraints);
        }

        return [$expected, $env];
    }

    $variable = flexiblePatternScrutinee($state, $pruned);
    if ($variable !== null) {
        $headType = freshType($state);
        $tailType = freshType($state);
        $pattern->onString = false;
        $state->deferredPatterns[$variable->name][] = [
            'node' => $pattern,
            'kind' => 'cons',
            'headType' => $headType,
            'tailType' => $tailType,
        ];
        [$_, $env] = bindPattern($state, $pattern->head, $headType, $env, generalize: false, constraints: $constraints);
        [$_, $env] = bindPattern($state, $pattern->tail, $tailType, $env, generalize: false, constraints: $constraints);

        if ($generalize) {
            $env = generalizePatternBindings($state, $pattern, $env, $constraints);
        }

        return [$expected, $env];
    }

    $elemType = freshType($state);
    unify($state, $expected, new TCon('List', [$elemType]));
    [$_, $env] = bindPattern($state, $pattern->head, $elemType, $env, generalize: false, constraints: $constraints);
    [$_, $env] = bindPattern($state, $pattern->tail, new TCon('List', [$elemType]), $env, generalize: false, constraints: $constraints);

    if ($generalize) {
        $env = generalizePatternBindings($state, $pattern, $env, $constraints);
    }

    return [$expected, $env];
}

/**
 * @param array<string, Scheme> $env
 * @return array{0: Type, 1: array<string, Scheme>}
 */

function bindTuplePattern(TypeCheckState $state, Ast\PatTuple $pattern, Type $expected, array $env, bool $generalize, array $constraints = []): array
{
    $pruned = prune($state, $expected);
    $components = $pruned instanceof TCon && $pruned->name === 'Tuple' . \count($pattern->elements)
        ? $pruned->args
        : null;

    $parts = [];
    foreach ($pattern->elements as $i => $element) {
        $part = $components[$i] ?? freshType($state);
        [$_, $env] = bindPattern($state, $element, $part, $env, generalize: false, constraints: $constraints);
        $parts[] = $part;
    }

    if ($components === null) {
        $tupleType = \count($parts) === 0 ? new TUnit() : new TCon('Tuple' . \count($parts), $parts);
        unify($state, $expected, $tupleType);
    }
    if ($generalize) {
        $env = generalizePatternBindings($state, $pattern, $env, $constraints);
    }

    return [$expected, $env];
}

/**
 * @param array<string, Scheme> $env
 * @return array{0: Type, 1: array<string, Scheme>}
 */

function bindRecordPattern(TypeCheckState $state, Ast\PatRecord $pattern, Type $expected, array $env, bool $generalize, array $constraints = []): array
{
    [$constructorName, $qualifiedScheme] = qualifiedConstructorName($state, $pattern, $pattern->name);
    $pattern->name = $constructorName;

    $meta = lookupConstructorMeta($state, $pattern->name)
        ?? throw typeFail($state, "unknown constructor {$pattern->name}", $pattern);
    $subpatterns = recordPatternFields($state, $pattern, $meta);

    if (! empty($meta['gadt'])) {
        return bindGadtConPattern(
            $state,
            $pattern,
            $subpatterns,
            $expected,
            gadtConstructorEnv($env, $pattern->name, $qualifiedScheme),
            $generalize,
            $constraints,
            $meta,
            $qualifiedScheme,
        );
    }

    $ctorScheme = $qualifiedScheme
        ?? $state->env[$pattern->name]
        ?? throw typeFail($state, "unknown constructor {$pattern->name}", $pattern);
    $ctorType = instantiate($state, $ctorScheme);
    $result = $ctorType;
    $fieldTypes = [];
    foreach ($subpatterns as $subpattern) {
        if (! $result instanceof TArrow) {
            throw typeFail($state, "constructor {$pattern->name} applied to too many arguments", $pattern);
        }
        $fieldTypes[] = stripDictArgConstraints($result->from);
        $result = $result->to;
    }
    unify($state, $expected, $result);

    foreach ($subpatterns as $i => $subpattern) {
        [$_, $env] = bindPattern($state, $subpattern, $fieldTypes[$i], $env, generalize: false, constraints: $constraints);
    }
    if ($generalize) {
        $env = generalizePatternBindings($state, $pattern, $env, $constraints);
    }

    return [$expected, $env];
}

/**
 * @param array{dataName: string, name: string, fields: array<int, string>, fieldTypes: array<int, array<string, mixed>>} $meta
 * @return list<Ast\AstNode> sub-patterns in constructor field order
 */
function recordPatternFields(TypeCheckState $state, Ast\PatRecord $pattern, array $meta): array
{
    if ($pattern->wildcard) {
        // `Foo{..}` binds every field the constructor has under the field's own
        // name. Spelling the fields out here keeps the rest of the pipeline —
        // lowering, exhaustiveness, the printer — unaware of the shorthand.
        $pattern->wildcard = false;
        $written = [];
        foreach ($pattern->fields as $field) {
            $written[$field->name] = true;
        }
        foreach ($meta['fields'] as $fieldName) {
            if (\str_starts_with($fieldName, '$') || isset($written[$fieldName])) {
                continue;
            }
            $pattern->fields[] = new Ast\PatField(
                $fieldName,
                new Ast\PatVar($fieldName, $pattern->line, $pattern->col, $pattern->endCol),
                $pattern->line,
                $pattern->col,
                $pattern->endCol,
            );
        }
    }

    $byName = [];
    foreach ($pattern->fields as $field) {
        if (isset($byName[$field->name])) {
            throw typeFail($state, "duplicate field `{$field->name}` in pattern", $pattern);
        }
        $byName[$field->name] = $field->pattern;
    }

    $subpatterns = [];
    foreach ($meta['fields'] as $fieldName) {
        if (\str_starts_with($fieldName, '$')) {
            continue;
        }
        $subpatterns[] = $byName[$fieldName] ?? new Ast\PatWild($pattern->line, $pattern->col, $pattern->endCol);
    }

    foreach (\array_keys($byName) as $extra) {
        if (! \in_array($extra, $meta['fields'], true)) {
            throw typeFail($state, "unknown field `{$extra}` in record pattern", $pattern);
        }
    }

    return $subpatterns;
}

/**
 * @param array{dataName: string, name: string, fields: array<int, string>, fieldTypes: array<int, array<string, mixed>>} $meta
 * @return array<string, array<string, mixed>>
 */
