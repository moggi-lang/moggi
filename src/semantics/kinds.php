<?php declare(strict_types=1);

namespace Moggi\Semantics\Kinds;

use Moggi\Semantics\TypeExpr\TArrow;
use Moggi\Semantics\TypeExpr\TCharLit;
use Moggi\Semantics\TypeExpr\TCon;
use Moggi\Semantics\TypeExpr\TNatLit;
use Moggi\Semantics\TypeExpr\TPromoted;
use Moggi\Semantics\TypeExpr\TStringLit;
use Moggi\Semantics\TypeExpr\TVar;
use Moggi\Semantics\TypeExpr\TVarApp;
use Moggi\Semantics\TypeExpr\Type;
use Moggi\Semantics\Types\TypeCheckState;
use Moggi\Syntax\Ast;

use function Moggi\Semantics\Types\prune;
use function Moggi\Semantics\Types\typeFail;
use function Moggi\Semantics\Types\typeVars;

/** Internal kind representation (distinct from surface `Ast\KindNode`). */
interface Kind
{
}

final class KType implements Kind
{
}

final class KVar implements Kind
{
    /** A process-wide identity: two walks may print the same name for different variables. */
    private static int $nextId = 0;

    public readonly int $id;

    public function __construct(public readonly string $name)
    {
        $this->id = self::$nextId++;
    }
}

final class KArrow implements Kind
{
    public function __construct(public readonly Kind $from, public readonly Kind $to)
    {
    }
}

/** A named kind promoted from a data type (DataKinds), e.g. `Color`. Compared nominally by name. */
final class KCon implements Kind
{
    public function __construct(public readonly string $name)
    {
    }
}

/** Mutable state for a single kind-inference walk. */
final class KindInferCtx
{
    /** @var array<string, Kind> */
    public array $subst = [];

    /** @var array<string, Kind> */
    public array $env = [];

    /** @var array<string, Kind> */
    public array $varKinds = [];

    /** @var array<string, Kind> */
    public array $kindVars = [];

    /** @var array<string, array{data: string, argKinds?: list<Kind>}> */
    public array $promoted = [];

    /**
     * Kinds of imported data types by their import prefix, so a qualified type
     * such as `JobQueue.Result` is read from its own module rather than a
     * same-named unqualified type in scope.
     *
     * @var array<string, array<string, Kind>>
     */
    public array $qualified = [];

    /**
     * The declared parameter kinds of every class in scope, by class name.
     *
     * A class is the authority on its own parameters' kinds: `class Functor f`
     * with `map :: (a -> b) -> f a -> f b` says `f :: Type -> Type` by writing the
     * application, and {@see inferClassParamKinds} reads it off the declaration.
     * A constraint (`Functor f =>`) only *uses* that class, so it has to look the
     * kinds up rather than guess them from the class's name.
     *
     * @var array<string, list<Kind>>
     */
    public array $classParams = [];

    public function __construct(public int $fresh = 0)
    {
    }
}

/** Snapshot of kind-inference state restored when leaving an elaboration scope. */
final class KindScope
{
    /**
     * @param array<string, Kind> $subst
     * @param array<string, Kind|null> $varKinds
     */
    public function __construct(
        public array $subst,
        public int $fresh,
        public array $varKinds,
    ) {
    }
}

/** Push a kind-elaboration scope (subst + fresh + varKinds). */
function pushKindScope(TypeCheckState $state): KindScope
{
    return new KindScope($state->kindSubst, $state->kindFresh, $state->varKinds);
}

function restoreKindScope(TypeCheckState $state, KindScope $scope): void
{
    $state->kindSubst = $scope->subst;
    $state->kindFresh = $scope->fresh;
    $state->varKinds = $scope->varKinds;
}

/** KindInferCtx backed by the TC state's persistent kind subst / fresh. */
function kindInferCtxFromState(TypeCheckState $state): KindInferCtx
{
    $ctx = new KindInferCtx($state->kindFresh);
    $ctx->subst = $state->kindSubst;
    $ctx->env = kindEnvForState($state);
    $ctx->varKinds = $state->varKinds;
    $ctx->promoted = $state->promoted;
    $ctx->classParams = stateClassParamKinds($state);
    $ctx->qualified = stateQualifiedTypeKinds($state);

    return $ctx;
}

function commitKindInferCtx(TypeCheckState $state, KindInferCtx $ctx): void
{
    $state->kindSubst = $ctx->subst;
    $state->kindFresh = $ctx->fresh;
}

/**
 * The kind table a module's own declarations are read against.
 *
 * `kindEnv` is flat by canonical name, so a batch neighbour's declaration of
 * the same name would otherwise win: `Crypto.ECC`'s `Point` family and
 * `Crypto.PubKey.ECC.Types`' `Point` data type both answer to `Point`. A name
 * this module declares itself shadows a batch-wide entry, as it does in GHC;
 * the flat table still answers for everything imported.
 */
function kindEnvForState(TypeCheckState $state): array
{
    $module = $state->currentModule ?? $state->module;
    if (! \is_string($module) || $module === '') {
        return $state->kindEnv;
    }
    $local = $state->kindEnvByModule[$module] ?? [];
    return $local === [] ? $state->kindEnv : \array_replace($state->kindEnv, $local);
}

/** Allocate a fresh kind variable in the TC state's kind scope. */
function freshStateKindVar(TypeCheckState $state): KVar
{
    return new KVar('k' . ($state->kindFresh++));
}

/**
 * Fresh local kind-inference context for data/class kind walks.
 * Does not share `$state->kindSubst` — those walks are self-contained.
 */
function newKindInferCtx(TypeCheckState $state): KindInferCtx
{
    $ctx = new KindInferCtx();
    $ctx->env = kindEnvForState($state);
    $ctx->promoted = $state->promoted;
    $ctx->classParams = stateClassParamKinds($state);
    $ctx->qualified = stateQualifiedTypeKinds($state);

    return $ctx;
}

/**
 * The kind of every data type reachable through a qualified import prefix.
 *
 * @return array<string, array<string, Kind>>
 */
function stateQualifiedTypeKinds(TypeCheckState $state): array
{
    $kinds = [];
    foreach ($state->qualifiedData as $prefix => $entries) {
        foreach ($entries as $name => $info) {
            if (! \is_array($info)) {
                continue;
            }
            $kind = kindFromDataInfo($info);
            $kinds[$prefix][$name] = $kind;
            $canonical = canonicalTypeConName($name);
            if ($canonical !== $name) {
                $kinds[$prefix][$canonical] = $kind;
            }
        }
    }
    foreach ($state->qualifiedTypeSynonyms as $prefix => $entries) {
        foreach ($entries as $name => $info) {
            if (! \is_array($info) || isset($kinds[$prefix][$name])) {
                continue;
            }
            $params = $info['params'] ?? [];
            $kinds[$prefix][$name] = dataKind(\is_array($params) ? \count($params) : 0);
        }
    }

    return $kinds;
}

/**
 * Every registered class's declared parameter kinds, for a kind walk to consult.
 *
 * @return array<string, list<Kind>>
 */
function stateClassParamKinds(TypeCheckState $state): array
{
    if ($state->classParamKindsCache !== null) {
        return $state->classParamKindsCache;
    }

    $kinds = [];
    foreach ($state->classes as $className => $classInfo) {
        $params = [];
        foreach ($classInfo['params'] as $param) {
            $params[] = classParamKind($state, $param);
        }

        $kinds[$className] = $params;
    }

    return $state->classParamKindsCache = $kinds;
}

function kindToString(Kind $kind): string
{
    $kind = pruneKind(new KindInferCtx(), $kind);

    return match ($kind::class) {
        KType::class => 'Type',
        KVar::class => $kind->name,
        KCon::class => $kind->name,
        KArrow::class => parenthesizeArrowKind($kind->from) . ' -> ' . kindToString($kind->to),
        default => '?',
    };
}

function parenthesizeArrowKind(Kind $kind): string
{
    $kind = pruneKind(new KindInferCtx(), $kind);
    if (! $kind instanceof KArrow) {
        return kindToString($kind);
    }

    return '(' . kindToString($kind) . ')';
}

/**
 * The kind a type variable is left with after applying it to `$applied`
 * arguments.
 *
 * `ComposeT`'s field applies its first parameter, so `t1 (t2 m) a` has to place
 * `t1` at the arrow kind its declaration gives it. A variable whose kind is
 * unknown -- or that has fewer arrows than the arguments it takes -- answers
 * `Type`, the same default an unapplied unknown variable gets.
 */
function kindOfAppliedTypeVar(Kind $kind, int $applied): Kind
{
    for ($i = 0; $i < $applied; ++$i) {
        if (! $kind instanceof KArrow) {
            return new KType();
        }

        $kind = $kind->to;
    }

    return $kind;
}

function peelKind(Kind $kind, int $applied): Kind
{
    for ($i = 0; $i < $applied; ++$i) {
        if (! $kind instanceof KArrow) {
            throw new \InvalidArgumentException('kind applied too many times');
        }
        $kind = $kind->to;
    }

    return $kind;
}

/**
 * Whether two kinds agree.
 *
 * A declaration's generalised variable stands for every kind, so it agrees with
 * whatever the other side says (`WrappedMonad :: k -> Type` takes its parameter
 * at `Type -> Type` where a use applies it to a type constructor).
 */
function sameKind(Kind $left, Kind $right): bool
{
    $left = pruneKind(new KindInferCtx(), $left);
    $right = pruneKind(new KindInferCtx(), $right);

    if (isGeneralizedKindVar($left) || isGeneralizedKindVar($right)) {
        return true;
    }

    if ($left::class !== $right::class) {
        return false;
    }

    return match ($left::class) {
        KType::class => true,
        KVar::class => $left->id === $right->id,
        KCon::class => $left->name === $right->name,
        KArrow::class => sameKind($left->from, $right->from)
            && sameKind($left->to, $right->to),
        default => false,
    };
}

function freshKindVar(KindInferCtx $ctx): KVar
{
    return new KVar('k' . ($ctx->fresh++));
}

function pruneKind(KindInferCtx $ctx, Kind $kind): Kind
{
    while ($kind instanceof KVar && isset($ctx->subst[$kind->id])) {
        $kind = $ctx->subst[$kind->id];
    }

    if ($kind instanceof KArrow) {
        if ($ctx->subst === []) {
            return $kind;
        }
        $from = pruneKind($ctx, $kind->from);
        $to = pruneKind($ctx, $kind->to);
        if ($from === $kind->from && $to === $kind->to) {
            return $kind;
        }

        return new KArrow($from, $to);
    }

    return $kind;
}

function unifyKind(KindInferCtx $ctx, Kind $left, Kind $right): void
{
    $left = pruneKind($ctx, $left);
    $right = pruneKind($ctx, $right);

    if ($left instanceof KVar) {
        if ($right instanceof KVar && $left->id === $right->id) {
            return;
        }

        occursKind($ctx, $left->id, $right);
        $ctx->subst[$left->id] = $right;

        return;
    }

    if ($right instanceof KVar) {
        unifyKind($ctx, $right, $left);

        return;
    }

    if ($left instanceof KType && $right instanceof KType) {
        return;
    }

    if ($left instanceof KCon && $right instanceof KCon && $left->name === $right->name) {
        return;
    }

    if ($left instanceof KArrow && $right instanceof KArrow) {
        unifyKind($ctx, $left->from, $right->from);
        unifyKind($ctx, $left->to, $right->to);

        return;
    }

    throw new \InvalidArgumentException(
        'could not unify kind `' . kindToString($left) . '` with `' . kindToString($right) . '`',
    );
}

function occursKind(KindInferCtx $ctx, int $var, Kind $kind): void
{
    $kind = pruneKind($ctx, $kind);
    if ($kind instanceof KVar) {
        if ($kind->id === $var) {
            throw new \InvalidArgumentException("infinite kind involving {$var}");
        }

        return;
    }

    if ($kind instanceof KArrow) {
        occursKind($ctx, $var, $kind->from);
        occursKind($ctx, $var, $kind->to);
    }
}

/**
 * A kind read from a declaration, with every variable renamed into this walk's own context.
 *
 * Class parameter kinds and `state->kindEnv` entries are shared values. Binding one inside a
 * local inference context must not alias a variable that context invents: both counters name
 * variables `k…`, so a shared variable and a fresh one can spell the same name, and the walk
 * would then see a variable inside its own kind. Each use site is also entitled to its own
 * instantiation of a poly-kinded parameter.
 */
function importedKind(Kind $kind, KindInferCtx $ctx): Kind
{
    $renamed = [];
    $rename = static function (Kind $current) use (&$rename, &$renamed, $ctx): Kind {
        return match ($current::class) {
            KVar::class => $renamed[$current->id] ??= freshKindVar($ctx),
            KArrow::class => new KArrow($rename($current->from), $rename($current->to)),
            default => $current,
        };
    };

    return $rename($kind);
}

/**
 * Pin the kind of a type variable a constraint's argument names, from the
 * class's own declaration: `Functor f =>` says `f :: Type -> Type` because
 * `Data.Functor` declares `map :: (a -> b) -> f a -> f b`. A constraint naming a
 * class nothing in scope declares leaves the variable alone -- there is no
 * declaration to read, and the rest of the signature decides.
 */
function bindClassConstraintKinds(KindInferCtx $ctx, Ast\AstNode $constraint): void
{
    if (! $constraint instanceof Ast\TypeApp || ! $constraint->con instanceof Ast\TypeCon) {
        return;
    }

    $className = $constraint->con->name;
    $args = $constraint->args;
    $paramKinds = $ctx->classParams[$className] ?? [];

    foreach ($args as $index => $arg) {
        if (! $arg instanceof Ast\TypeVar || ! isset($paramKinds[$index])) {
            continue;
        }

        $ctx->varKinds[$arg->name] = importedKind($paramKinds[$index], $ctx);
    }
}

function inferKindAst(KindInferCtx $ctx, Ast\TypeNode $typeAst): Kind
{
    return match ($typeAst::class) {
        Ast\TypeVar::class => $ctx->varKinds[$typeAst->name] ??= freshKindVar($ctx),
        Ast\TypeUnit::class => new KType(),
        Ast\TypeCon::class => kindOfTypeConAst($ctx, $typeAst->name),
        Ast\TypePromoted::class => kindOfPromotedAst($ctx, $typeAst->name),
        Ast\TypeStringLit::class => new KCon('Symbol'),
        Ast\TypeCharLit::class => new KCon('Char'),
        Ast\TypeNatLit::class => new KCon('Nat'),
        Ast\TypeApp::class => inferKindApp($ctx, $typeAst->con, $typeAst->args),
        Ast\TypeArrow::class => (static function () use ($ctx, $typeAst): Kind {
            $fromKind = inferKindAst($ctx, $typeAst->from);
            $toKind = inferKindAst($ctx, $typeAst->to);
            unifyKind($ctx, $fromKind, new KType());
            unifyKind($ctx, $toKind, new KType());

            return new KType();
        })(),
        Ast\TypeConstrained::class => (static function () use ($ctx, $typeAst): Kind {
            foreach ($typeAst->constraints as $constraint) {
                bindClassConstraintKinds($ctx, $constraint);
                unifyKind($ctx, inferKindAst($ctx, $constraint), new KType());
            }

            return inferKindAst($ctx, $typeAst->body);
        })(),
        Ast\TypeQualified::class => (static function () use ($ctx, $typeAst): Kind {
            $qualified = $ctx->qualified[$typeAst->module][$typeAst->name] ?? null;
            if ($qualified !== null) {
                return pruneKind($ctx, instantiateKindVarsIn($qualified, $ctx));
            }

            return kindOfTypeConAst($ctx, $typeAst->name);
        })(),
        Ast\TypeForall::class => (static function () use ($ctx, $typeAst): Kind {
            $saved = [];
            foreach ($typeAst->binders as $i => $binder) {
                $saved[$binder] = $ctx->varKinds[$binder] ?? null;
                $kindAst = $typeAst->kinds[$i] ?? null;
                $ctx->varKinds[$binder] = $kindAst === null ? new KType() : kindAstToKind($ctx, $kindAst);
            }

            try {
                unifyKind($ctx, inferKindAst($ctx, $typeAst->body), new KType());
            } finally {
                foreach ($saved as $binder => $kind) {
                    if ($kind === null) {
                        unset($ctx->varKinds[$binder]);
                    } else {
                        $ctx->varKinds[$binder] = $kind;
                    }
                }
            }

            return new KType();
        })(),
        default => throw new \InvalidArgumentException('unknown type for kind inference: ' . $typeAst::class),
    };
}

function kindOfPromotedAst(KindInferCtx $ctx, string $name): Kind
{
    $info = $ctx->promoted[$name] ?? null;
    if ($info === null) {
        return freshKindVar($ctx);
    }

    return promotedConstructorKind($info);
}

/** @param list<Ast\TypeNode> $args */
function inferKindApp(KindInferCtx $ctx, Ast\TypeNode $con, array $args): Kind
{
    $headKind = inferKindAst($ctx, $con);
    $result = null;

    foreach ($args as $arg) {
        $argKind = inferKindAst($ctx, $arg);
        $step = freshKindVar($ctx);
        unifyKind($ctx, $headKind, new KArrow($argKind, $step));
        $headKind = $step;
        $result = $step;
    }

    return $result ?? $headKind;
}

function kindOfTypeConAst(KindInferCtx $ctx, string $name): Kind
{
    $classParams = $ctx->classParams[$name] ?? null;
    if ($classParams !== null) {
        $kind = new KType();
        foreach (\array_reverse($classParams) as $paramKind) {
            $kind = new KArrow(importedKind($paramKind, $ctx), $kind);
        }

        return $kind;
    }

    // A magic-hash primitive is declared under its canonical name (`Int#` is
    // `Int`, `STRef#` is `STRef`), so look both up. Without this a synonym
    // named after the primitive (`type Int = Int#`) would see no kind for
    // `Int#` and register itself at a fresh kind variable.
    $canonical = canonicalTypeConName($name);
    if ($name !== $canonical) {
        // A primitive keeps its own spelling out of the canonical table, so a
        // local declaration of `Int` (for example `type Int = Int#`) must not
        // hide the kind of `Int#` from the synonym's own right-hand side.
        $exact = $ctx->env[$name] ?? null;
        if ($exact !== null) {
            return pruneKind($ctx, instantiateKindVarsIn($exact, $ctx));
        }
        $primitive = \Moggi\Semantics\IntrinsicRegistry\allPrimitiveTypeTable()[$name] ?? null;
        if ($primitive !== null) {
            $kind = dataKind($primitive['kindArity']);
            $ctx->env[$name] = $kind;

            return $kind;
        }
    }
    $declared = $ctx->env[$canonical] ?? null;
    if ($declared !== null) {
        return pruneKind($ctx, instantiateKindVarsIn($declared, $ctx));
    }

    $kind = freshKindVar($ctx);
    $ctx->env[$name] = $kind;

    return $kind;
}

/**
 * Instantiate a declaration's generalised kind variables afresh in a local kind
 * context, once per use.
 *
 * The counterpart of {@see instantiateKindVars} for the kind walks that run in
 * their own context (`newKindInferCtx`) rather than the state's: `(==)` is
 * declared at `k -> k -> Bool` and used at `Type -> Type` in one equation of its
 * own definition and at `Type` in another, so each occurrence has to read the
 * kind at one of its own.
 */
function instantiateKindVarsIn(Kind $kind, KindInferCtx $ctx, array &$fresh = []): Kind
{
    return match ($kind::class) {
        KVar::class => isGeneralizedKindVar($kind)
            ? ($fresh[kindVarKey($kind)] ??= freshKindVar($ctx))
            : $kind,
        KArrow::class => new KArrow(
            instantiateKindVarsIn($kind->from, $ctx, $fresh),
            instantiateKindVarsIn($kind->to, $ctx, $fresh),
        ),
        default => $kind,
    };
}

/** @param list<string> $params */
function dataResultTypeAst(string $name, array $params): Ast\AstNode
{
    $type = new Ast\TypeCon($name);
    foreach ($params as $param) {
        $type = new Ast\TypeApp($type, [new Ast\TypeVar($param)]);
    }

    return $type;
}

/**
 * Fresh copies of the kind variables a parameter annotation writes, by identity.
 *
 * The map is per constructor: GHC instantiates a declaration's specified kind
 * variables afresh each time it checks a constructor, so `HRefl :: (:~~:) a a`
 * may use one kind for both indices without making `(:~~:)` homogeneous.
 *
 * @param list<string> $writtenParams
 * @return array<int, KVar>
 */
function freshWrittenKindVars(KindInferCtx $ctx, array $writtenParams): array
{
    $fresh = [];
    $collect = function (Kind $kind) use (&$collect, &$fresh, $ctx): void {
        if ($kind instanceof KVar) {
            $fresh[$kind->id] ??= freshKindVar($ctx);

            return;
        }

        if ($kind instanceof KArrow) {
            $collect($kind->from);
            $collect($kind->to);
        }
    };

    foreach ($writtenParams as $paramName) {
        $collect(pruneKind($ctx, $ctx->varKinds[$paramName]));
    }

    return $fresh;
}

/** A copy of `$kind` with the variables in `$fresh` replaced, others kept. @param array<int, KVar> $fresh */
function substituteKindVars(Kind $kind, array $fresh): Kind
{
    return match ($kind::class) {
        KVar::class => $fresh[$kind->id] ?? $kind,
        KArrow::class => new KArrow(
            substituteKindVars($kind->from, $fresh),
            substituteKindVars($kind->to, $fresh),
        ),
        default => $kind,
    };
}

function inferDataKind(TypeCheckState $state, Ast\DataDecl $decl): Kind
{
    $ctx = newKindInferCtx($state);

    $writtenParams = [];
    foreach ($decl->params as $param) {
        if ($param->kind instanceof Ast\KindInfer) {
            // No annotation: an inference variable the constructors refine.
            $ctx->varKinds[$param->name] = freshKindVar($ctx);
        } else {
            $ctx->varKinds[$param->name] = annotatedKind($state, $ctx, $param->kind, $decl);
            $writtenParams[] = $param->name;
        }
    }

    $dataKind = freshKindVar($ctx);
    $ctx->env[$decl->name] = $dataKind;

    $paramNames = \array_map(static fn (Ast\DataParam $p): string => $p->name, $decl->params);
    $resultKind = inferKindAst($ctx, dataResultTypeAst($decl->name, $paramNames));
    unifyKind($ctx, $resultKind, new KType());

    foreach ($decl->constructors as $ctor) {
        // A written kind variable is instantiated per constructor, as GHC does
        // with a declaration's specified kind variables: `HRefl :: (:~~:) a a`
        // proves the two indices equal there without making the datatype
        // homogeneous (`(:~~:) :: k1 -> k2 -> Type`). A parameter with no
        // written kind is an inference variable instead, so its unifications
        // stay in `$ctx` and the constructors refine the declaration, as GHC
        // infers `data E a b where Refl2 :: E a a` to be `k -> k -> Type`.
        $fresh = freshWrittenKindVars($ctx, $writtenParams);
        $savedEnvKind = $ctx->env[$decl->name];
        $savedVarKinds = [];
        $ctx->env[$decl->name] = substituteKindVars(pruneKind($ctx, $savedEnvKind), $fresh);
        foreach ($writtenParams as $paramName) {
            $savedVarKinds[$paramName] = $ctx->varKinds[$paramName];
            $ctx->varKinds[$paramName] = substituteKindVars(
                pruneKind($ctx, $savedVarKinds[$paramName]),
                $fresh,
            );
        }

        try {
            foreach ($ctor->fieldTypeAsts() as $fieldType) {
                $fieldKind = inferKindAst($ctx, $fieldType);
                unifyKind($ctx, $fieldKind, new KType());
            }

            if ($ctor->signature !== null) {
                unifyKind($ctx, inferKindAst($ctx, $ctor->signature), new KType());
            }
        } finally {
            $ctx->env[$decl->name] = $savedEnvKind;
            foreach ($savedVarKinds as $paramName => $kind) {
                $ctx->varKinds[$paramName] = $kind;
            }
        }
    }

    return generalizeKindVars(pruneKind($ctx, $dataKind));
}

/**
 * Generalize the kind variables a data declaration's inference left unconstrained.
 *
 * `data Proxy a = Proxy` never says what `a` is, so its kind is `forall k. k ->
 * Type` rather than `a :: Type`, and that is what lets a parameter stand for a
 * type constructor (`f a :~: g b` applies `(:~:)` at `k`).
 *
 * Every remaining variable is renamed with a `$` prefix -- a spelling no surface
 * type variable can have -- so a use can tell a declaration's own variables from
 * the checker's inference variables and instantiate them afresh
 * ({@see instantiateKindVars}). The kinds are otherwise kept as inferred: a
 * parameter the fields force to `Type` (`data List a = Nil | Cons a (List a)`)
 * already had its variable bound to `Type` by the field walk.
 */
/**
 * The identity a kind variable keeps across a declaration.
 *
 * A declaration's written kind variables (`(a :: k)`, `(b :: k)`) are two
 * nodes naming one variable, so they share by name, and a generalized variable
 * (`$0`) is matched by its own name too. An inference variable is named after
 * the context that made it (`k12`), which two contexts can repeat, so those
 * share only by identity.
 */
function kindVarKey(KVar $kind): string
{
    return \str_starts_with($kind->name, '$') ? 'n:' . $kind->name : 'i:' . $kind->id;
}

function generalizeKindVars(Kind $kind): Kind
{
    $names = [];
    $rename = function (Kind $kind) use (&$rename, &$names): Kind {
        if ($kind instanceof KVar) {
            $names[kindVarKey($kind)] ??= '$' . \count($names);

            return new KVar($names[kindVarKey($kind)]);
        }

        if ($kind instanceof KArrow) {
            return new KArrow($rename($kind->from), $rename($kind->to));
        }

        return $kind;
    };

    return $rename($kind);
}

/** Whether a kind is one of the variables {@see generalizeKindVars} left open. */
function isGeneralizedKindVar(Kind $kind): bool
{
    return $kind instanceof KVar && \str_starts_with($kind->name, '$');
}

/**
 * Instantiate a declaration's generalised kind variables afresh, once per use.
 *
 * `(:~:) :: k -> k -> Type` must be usable at `Type` in one place and at `Type ->
 * Type` in another -- `f :~: g` compares two type constructors, `a :~: b` two
 * types -- so each use reads the scheme at kinds of its own rather than fixing
 * the declaration to the first use's.
 */
function instantiateKindVars(TypeCheckState $state, Kind $kind, array &$fresh = []): Kind
{
    if ($kind instanceof KVar) {
        return isGeneralizedKindVar($kind)
            ? ($fresh[kindVarKey($kind)] ??= freshStateKindVar($state))
            : $kind;
    }

    if ($kind instanceof KArrow) {
        return new KArrow(
            instantiateKindVars($state, $kind->from, $fresh),
            instantiateKindVars($state, $kind->to, $fresh),
        );
    }

    return $kind;
}

/**
 * Default any kind variable left unconstrained by inference (e.g. a phantom,
 * unannotated class parameter never mentioned in a method) to `Type`.
 */
function defaultUnresolvedKindVars(Kind $kind): Kind
{
    return match ($kind::class) {
        // A declaration's generalised variable stands for every kind, not for
        // `Type`: a class parameter written `(f :: k -> Type)` gives its
        // argument kind `k`, and a method over `f a` must publish `a` at that
        // variable so each instance can fix it (`SNat` at `Nat`, `TypeRep` at
        // `Type`). Defaulting it to `Type` would state something stronger than
        // the declaration says.
        KVar::class => isGeneralizedKindVar($kind) ? $kind : new KType(),
        KArrow::class => new KArrow(
            defaultUnresolvedKindVars($kind->from),
            defaultUnresolvedKindVars($kind->to),
        ),
        default => $kind,
    };
}

/** @return array<string, Kind> */
function inferClassParamKinds(TypeCheckState $state, Ast\ClassDecl $decl): array
{
    $ctx = newKindInferCtx($state);
    $paramKinds = [];

    foreach ($decl->params as $param) {
        if ($param->kind instanceof Ast\KindInfer) {
            $kind = freshKindVar($ctx);
        } else {
            $kind = annotatedKind($state, $ctx, $param->kind);
        }

        $paramKinds[$param->name] = $kind;
        $ctx->varKinds[$param->name] = $kind;
    }

    foreach ($decl->superclasses as $super) {
        $superKind = inferKindAst($ctx, $super);
        unifyKind($ctx, $superKind, new KType());
    }

    foreach ($decl->methods as $method) {
        $methodKind = inferKindAst($ctx, $method->type);
        unifyKind($ctx, $methodKind, new KType());
    }

    foreach ($decl->associatedTypes as $assoc) {
        foreach ($assoc->params as $paramName) {
            if (! isset($ctx->varKinds[$paramName])) {
                $ctx->varKinds[$paramName] = freshKindVar($ctx);
            }
        }
        if ($assoc->resultKind !== null) {
            astKind($state, $assoc->resultKind, $assoc);
        }
    }

    $resolved = [];
    foreach ($decl->params as $param) {
        $kind = pruneKind($ctx, $paramKinds[$param->name]);
        $resolved[$param->name] = kindAnnotationMentionsVariable($param->kind)
            ? generalizeKindVars($kind)
            : defaultUnresolvedKindVars($kind);
    }

    return $resolved;
}

function dataKind(int $paramCount): Kind
{
    $kind = new KType();
    for ($i = 0; $i < $paramCount; ++$i) {
        $kind = new KArrow(new KType(), $kind);
    }

    return $kind;
}

function astKind(TypeCheckState $state, Ast\KindNode $kindAst, ?Ast\AstNode $at = null): Kind
{
    return match ($kindAst::class) {
        Ast\KindType::class => new KType(),
        Ast\KindCon::class => namedKind($kindAst->name),
        Ast\KindArrow::class => new KArrow(
            astKind($state, $kindAst->from, $at),
            astKind($state, $kindAst->to, $at),
        ),
        default => throw typeFail($state, 'unknown kind', $at ?? ($kindAst instanceof Ast\AstNode ? $kindAst : null)),
    };
}

/**
 * A surface kind annotation as a kind, binding a lowercase name as a kind
 * variable.
 *
 * `data TypeRep (a :: k)` says only that `a` has some kind: `k` is a binder, not
 * a nominal kind, so a field can instantiate it at `Type`. An uppercase name
 * (`Type`, `Nat`, `Symbol`, `Bool`) keeps its nominal meaning.
 */
function annotatedKind(
    TypeCheckState $state,
    KindInferCtx $ctx,
    Ast\KindNode $kindAst,
    ?Ast\AstNode $at = null,
): Kind {
    return match ($kindAst::class) {
        Ast\KindType::class => new KType(),
        Ast\KindCon::class => isKindVariableName($kindAst->name)
            ? ($ctx->kindVars[$kindAst->name] ??= freshKindVar($ctx))
            : namedKind($kindAst->name),
        Ast\KindArrow::class => new KArrow(
            annotatedKind($state, $ctx, $kindAst->from, $at),
            annotatedKind($state, $ctx, $kindAst->to, $at),
        ),
        default => throw typeFail($state, 'unknown kind', $at ?? ($kindAst instanceof Ast\AstNode ? $kindAst : null)),
    };
}

function isKindVariableName(string $name): bool
{
    return $name !== '' && $name[0] >= 'a' && $name[0] <= 'z';
}

/**
 * Whether a written kind mentions a kind variable anywhere (`k`, `k -> k`).
 *
 * A parameter annotated with one is generalised over it (`class TestEquality (f
 * :: k -> Type)` is usable at `Nat`, `Symbol` and `Type`), the way a data
 * declaration's inferred kind variables are; `Type` and named kinds stay fixed.
 */
function kindAnnotationMentionsVariable(Ast\KindNode $kind): bool
{
    return match ($kind::class) {
        Ast\KindCon::class => isKindVariableName($kind->name),
        Ast\KindArrow::class => kindAnnotationMentionsVariable($kind->from)
            || kindAnnotationMentionsVariable($kind->to),
        default => false,
    };
}

/**
 * The kind a surface name denotes. `Constraint` is `Data.Kind`'s kind of
 * constraints: like `Type`, it describes parameters that are ordinary types,
 * so it denotes that kind rather than a promoted data kind.
 */
function namedKind(string $name): Kind
{
    return $name === 'Constraint' ? new KType() : new KCon($name);
}

/** @param array<string, Kind> $varKinds */
function kindOfType(TypeCheckState $state, Type $type, array $varKinds = []): Kind
{
    $type = prune($state, $type);
    $ctx = kindInferCtxFromState($state);

    $kind = match ($type::class) {
        TVar::class => $varKinds[$type->name] ?? new KType(),
        TVarApp::class => kindOfAppliedTypeVar(pruneKind($ctx, $varKinds[$type->name] ?? new KType()), \count($type->args)),
        TCon::class => kindOfAppliedTypeCon($state, $type, $varKinds),
        TPromoted::class => kindOfAppliedPromoted($state, $type),
        TStringLit::class => new KCon('Symbol'),
        TCharLit::class => new KCon('Char'),
        TNatLit::class => new KCon('Nat'),
        default => new KType(),
    };

    return pruneKind($ctx, $kind);
}

/**
 * Kind of a (possibly applied) promoted data constructor, e.g.
 * `'Red :: Color` or `'InfixI 'LeftAssociative :: FixityI`.
 */
function kindOfAppliedPromoted(TypeCheckState $state, TPromoted $type): Kind
{
    $kind = kindOfPromoted($state, $type->name);
    $ctx = kindInferCtxFromState($state);
    foreach ($type->args as $arg) {
        $kind = pruneKind($ctx, $kind);
        if (! $kind instanceof KArrow) {
            return $kind;
        }
        $kind = $kind->to;
    }

    return $kind;
}

/** Unsaturated kind of a promoted data constructor (DataKinds). */
function kindOfPromoted(TypeCheckState $state, string $name): Kind
{
    $info = $state->promoted[$name] ?? null;
    if ($info === null) {
        return new KType();
    }

    return promotedConstructorKind($info);
}

/**
 * @param array{data: string, argKinds?: list<Kind>} $info
 */
function promotedConstructorKind(array $info): Kind
{
    $kind = new KCon($info['data']);
    foreach (\array_reverse($info['argKinds'] ?? []) as $argKind) {
        $kind = new KArrow($argKind, $kind);
    }

    return $kind;
}

/**
 * Peel a data type's inferred kind (`k1 -> k2 -> … -> Type`) into the kind of
 * each of its `$count` parameters, in order.
 *
 * @return list<Kind>
 */
function peelParamKinds(Kind $kind, int $count): array
{
    $result = [];
    for ($i = 0; $i < $count; ++$i) {
        if (! $kind instanceof KArrow) {
            throw new \InvalidArgumentException('kind applied too many times');
        }
        $result[] = $kind->from;
        $kind = $kind->to;
    }

    return $result;
}

/** @param array<string, Kind> $varKinds */
function kindOfAppliedTypeCon(TypeCheckState $state, TCon $type, array $varKinds): Kind
{
    $name = $type->name;
    $applied = \count($type->args);
    $ctx = kindInferCtxFromState($state);
    if (isset($varKinds[$name])) {
        return peelKind(pruneKind($ctx, $varKinds[$name]), $applied);
    }

    // A resolved head names one declaration, and its own module's kind decides
    // even when a same-named type from another module filled the flat tables:
    // base has a unary `Data.Semigroup.Product` and a ternary
    // `Data.Functor.Product`, both reached by one program.
    $module = $type->module;
    if (\is_string($module) && $module !== '') {
        $scoped = $state->kindEnvByModule[$module][canonicalTypeConName($name)] ?? null;
        if ($scoped !== null && kindArity($scoped) >= $applied) {
            return peelKind(pruneKind($ctx, instantiateKindVars($state, $scoped)), $applied);
        }
    }

    return kindOfTypeCon($state, $name, $applied);
}

function kindOfTypeCon(TypeCheckState $state, string $name, int $appliedArgs): Kind
{
    $full = kindOfTypeConHead($state, $name, $appliedArgs);

    return kindArity($full) >= $appliedArgs ? peelKind($full, $appliedArgs) : new KType();
}

/**
 * The kind a type constructor head is applied at, before its arguments are
 * peeled off.
 *
 * The flat tables hold one kind per name, written by whichever module
 * registered last, so a name two declarations share answers from the wrong one:
 * base has a unary `Data.Semigroup.Product` and a ternary
 * `Data.Functor.Product`, and `Type.Reflection`'s nullary `data Rep` shares its
 * name with the `Generic` family's type function. A kind that cannot take this
 * many arguments is not this application's, so when exactly one declaration of
 * the name can, that one answers.
 */
function kindOfTypeConHead(TypeCheckState $state, string $name, int $appliedArgs): Kind
{
    $canonical = canonicalTypeConName($name);
    $hasKind = isset($state->kindEnvByArity[$canonical][$appliedArgs])
        || isset($state->kindEnv[$canonical]);
    if (! $hasKind && isset($state->pendingDataDecls[$canonical])) {
        $pending = $state->pendingDataDecls[$canonical];
        try {
            $kind = inferDataKind($state, $pending);
        } catch (\InvalidArgumentException $e) {
            $kind = null;
        }
        if ($kind instanceof Kind) {
            registerTypeKind($state, $pending->name, $kind);
        }
    }

    $full = $state->kindEnvByArity[$canonical][$appliedArgs]
        ?? $state->kindEnv[$canonical]
        ?? new KType();

    if ($appliedArgs > 0 && kindArity($full) < $appliedArgs) {
        $pending = $state->pendingDataDecls[$canonical] ?? null;
        if ($pending !== null) {
            try {
                $kind = inferDataKind($state, $pending);
            } catch (\InvalidArgumentException $e) {
                $kind = null;
            }
            if ($kind instanceof Kind) {
                registerTypeKind($state, $pending->name, $kind);
                $full = $kind;
            }
        }
    }

    if ($appliedArgs > 0 && kindArity($full) < $appliedArgs) {
        $fit = null;
        $fitSpelling = null;
        foreach ($state->kindEnvByModule as $moduleKinds) {
            $candidate = $moduleKinds[$canonical] ?? null;
            if ($candidate === null || kindArity($candidate) < $appliedArgs) {
                continue;
            }

            $spelling = kindToString($candidate);
            if ($fitSpelling !== null && $fitSpelling !== $spelling) {
                $fit = null;

                break;
            }

            $fit = $candidate;
            $fitSpelling = $spelling;
        }

        if ($fit !== null) {
            $full = $fit;
        }
    }

    return instantiateKindVars($state, $full);
}

/**
 * MagicHash primitives resolve to the canonical name.
 * Only canonical names live in kindEnv (Int, List, IO, …) — not Int#/List#/IO#.
 */
function canonicalTypeConName(string $name): string
{
    return match ($name) {
        'Int#' => 'Int',
        'Char#' => 'Char',
        'Word#' => 'Word',
        'Word8#' => 'Word8',
        'Word16#' => 'Word16',
        'Word32#' => 'Word32',
        'Word64#' => 'Word64',
        'Int8#' => 'Int8',
        'Int16#' => 'Int16',
        'Int32#' => 'Int32',
        'Int64#' => 'Int64',
        'Integer#' => 'Integer',
        'Natural#' => 'Natural',
        'String#' => 'String',
        'Bytes#' => 'ByteString',
        'Double#' => 'Double',
        'List#' => 'List',
        'IO#' => 'IO',
        'IOArray#' => 'IOArray',
        'IORef#' => 'IORef',
        'MVar#' => 'MVar',
        'Weak#' => 'Weak',
        'StableName#' => 'StableName',
        'ST#' => 'ST',
        'STRef#' => 'STRef',
        'STArray#' => 'STArray',
        'Array#' => 'Array',
        'RealWorld#' => 'RealWorld',
        'SomeException#' => 'SomeException',
        default => $name,
    };
}

/** @param array<string, Kind> $varKinds */
function assertKind(
    TypeCheckState $state,
    Type $head,
    Kind $expectedKind,
    array $varKinds = [],
    Ast\AstNode|Ast\TypeNode|null $at = null,
): void {
    $ctx = kindInferCtxFromState($state);
    $actual = kindOfType($state, $head, $varKinds);

    try {
        unifyKind($ctx, $actual, $expectedKind);
    } catch (\InvalidArgumentException $e) {
        throw typeFail(
            $state,
            'expected kind `' . kindToString(pruneKind($ctx, $expectedKind)) . '`, got `'
                . kindToString(pruneKind($ctx, $actual)) . '`',
            $at,
        );
    }
    commitKindInferCtx($state, $ctx);
}

/**
 * Whether this state knows the kind of a type's outermost constructor.
 *
 * A type constructor can reach a module through an imported interface without
 * the module ever importing the declaration: a module that imports
 * `Test.QuickCheck.Arbitrary` reads `Gen` in the class's method signatures, and
 * `Gen`'s own declaration lives in `Test.QuickCheck.Gen`, which it does not
 * import. The kind is then absent from every table this state has — local,
 * by-arity and by-module — so there is nothing to compare and nothing to
 * refute; the kind was checked where that declaration lives.
 */
function kindIsKnown(TypeCheckState $state, Type $type): bool
{
    $type = prune($state, $type);

    if ($type instanceof TVar || $type instanceof TVarApp) {
        return isset($state->varKinds[$type->name]);
    }

    if (! $type instanceof TCon) {
        // Arrows, tuples, literals and anything else carry their kind
        // structurally; those are still judged.
        return true;
    }

    $canonical = canonicalTypeConName($type->name);
    if (isset($state->kindEnv[$canonical]) || isset($state->kindEnvByArity[$canonical])) {
        return true;
    }

    $module = $type->module;

    return \is_string($module) && $module !== '' && isset($state->kindEnvByModule[$module][$canonical]);
}

/**
 * The kinds this declaration's signature fixed for its own type parameters.
 *
 * Run while the declaration's kind scope is live ({@see pushKindScope}), so the answer is the
 * declaration's alone: two declarations may spell one parameter name at different kinds, and
 * neither reaches the other. A parameter with no entry is `Type` — what the tree's own kind walk
 * assumes for a signature variable ({@see kindOfType}), stated here rather than left implied.
 *
 * @return array<string, string> parameter name => its kind, in the order the signature mentions it
 */
function declarationParameterKinds(TypeCheckState $state, Type $type, array $constraintArgs = []): array
{
    $vars = typeVars($type);
    foreach ($constraintArgs as $arg) {
        $vars += typeVars($arg);
    }

    $settled = [];
    foreach ($state->varKinds as $recorded => $kind) {
        $representative = prune($state, new TVar($recorded));
        if ($representative instanceof TVar) {
            $settled[$representative->name] ??= $kind;
        }
    }

    $kinds = [];
    $requirements = typeKindRequirements($state, $type);

    $kindOf = static function (string $name) use ($settled, $state, $requirements): Kind {
        $required = $requirements['vars'][$name] ?? null;
        if ($required !== null) {
            return defaultUnresolvedKindVars($required);
        }

        return defaultUnresolvedKindVars(
            $settled[$name]
                ?? $state->varKinds[$name]
                ?? new KType(),
        );
    };
    foreach (\array_keys($vars) as $name) {
        $kinds[$name] = kindToString($kindOf($name));
    }

    return $kinds;
}

/**
 * A kind read back from the text {@see kindToString()} writes.
 *
 * A record publishes its kinds as text, so a check that holds them against the
 * declaration's type has to turn them into kinds again rather than count arrows
 * in a string.
 */
function parseKind(string $text): Kind
{
    $text = \trim($text);
    while (\str_starts_with($text, '(') && \str_ends_with($text, ')')) {
        $depth = 0;
        $wraps = true;
        for ($i = 0, $n = \strlen($text); $i < $n; ++$i) {
            $depth += match ($text[$i]) { '(' => 1, ')' => -1, default => 0 };
            if ($depth === 0 && $i < $n - 1) {
                $wraps = false;

                break;
            }
        }
        if (! $wraps) {
            break;
        }
        $text = \trim(\substr($text, 1, -1));
    }

    $depth = 0;
    for ($i = 0, $n = \strlen($text) - 1; $i < $n; ++$i) {
        $depth += match ($text[$i]) { '(' => 1, ')' => -1, default => 0 };
        if ($depth === 0 && \substr($text, $i, 2) === '->') {
            return new KArrow(parseKind(\substr($text, 0, $i)), parseKind(\substr($text, $i + 2)));
        }
    }

    return match ($text) {
        'Type' => new KType(),
        '' => throw new \InvalidArgumentException('empty kind'),
        // A generalized variable (`$0`) is published by name and agrees with
        // every kind, so it must read back as a variable, not a nominal kind.
        default => \str_starts_with($text, '$') ? new KVar($text) : namedKind($text),
    };
}

/**
 * What a type fixes about the kinds of the variables it mentions.
 *
 * Every expected kind is a fact the checker already owns: an arrow's two sides
 * are `Type`, and a type constructor, type synonym, associated family or
 * promoted constructor is applied at the kind its declaration gives it. Walking
 * the type with those facts answers two things:
 *
 *   - `vars` — variables whose kind a position fixes exactly, so `m` passed to a
 *     head at `Type -> Type` is a type function;
 *   - `applied` — variables the type applies, with the arity and the kind the
 *     result has to be, so a variable applied once in a `Type` position takes
 *     exactly one arrow whatever its argument's kind is.
 *
 * A head the facts say nothing about leaves its arguments undetermined: an
 * unknown kind is not a wrong kind, and answering `Type` for it is the defaulting
 * this exists in place of.
 *
 * @return array{vars: array<string, Kind>, applied: array<string, array{0: int, 1: Kind}>}
 */
function typeKindRequirements(TypeCheckState $facts, Type $type): array
{
    $vars = [];
    $applied = [];
    $walk = function (Type $node, ?Kind $want) use (&$walk, &$vars, &$applied, $facts): void {
        if ($node instanceof TArrow) {
            $walk($node->from, new KType());
            $walk($node->to, new KType());

            return;
        }

        if ($node instanceof TVar) {
            if ($want !== null && ! isset($vars[$node->name])) {
                $vars[$node->name] = $want;
            }

            return;
        }

        if ($node instanceof TVarApp) {
            if ($want !== null && ! isset($vars[$node->name]) && ! isset($applied[$node->name])) {
                $applied[$node->name] = [\count($node->args), $want];
            }
            foreach ($node->args as $argument) {
                $walk($argument, null);
            }

            return;
        }

        if (! $node instanceof TCon && ! $node instanceof TPromoted) {
            return;
        }

        $canonical = $node instanceof TCon ? canonicalTypeConName($node->name) : null;
        $kind = $node instanceof TCon
            ? ($facts->kindEnvByArity[$canonical][\count($node->args)]
                ?? $facts->kindEnv[$canonical]
                ?? null)
            : (isset($facts->promoted[$node->name])
                ? promotedConstructorKind($facts->promoted[$node->name])
                : null);
        foreach ($node->args as $argument) {
            if (! $kind instanceof KArrow) {
                return;
            }
            $walk($argument, $kind->from);
            $kind = $kind->to;
        }
    };
    $walk($type, new KType());

    return ['vars' => $vars, 'applied' => $applied];
}

/**
 * Hold a declaration's type against the kinds its parameters are published with.
 *
 * The requirements are {@see typeKindRequirements()}, so a published kind is
 * checked against the facts that fixed it rather than against a rule of its own:
 * a parameter published at `Type` that a head puts at `Type -> Type` contradicts
 * the type, and so does one published at `Type -> Type -> Type` that the type
 * applies once.
 *
 * Only published kinds are checked. A variable the scheme does not bind is not a
 * parameter — an inferred declaration the monomorphism restriction left open has
 * one, and a kind about it would be a statement the record cannot make.
 *
 * @param array<string, string> $parameterKinds the kinds the declaration publishes
 * @return list<string> every disagreement, empty when the type is well kinded
 */
function signatureKindErrors(TypeCheckState $facts, Type $type, array $parameterKinds): array
{
    $errors = [];
    $requirements = typeKindRequirements($facts, $type);
    $kindOf = static fn (string $name): ?Kind
        => isset($parameterKinds[$name]) ? parseKind($parameterKinds[$name]) : null;

    foreach ($requirements['vars'] as $name => $required) {
        $kind = $kindOf($name);
        if ($kind === null) {
            continue;
        }
        $spelled = $parameterKinds[$name];
        if (! sameKind($kind, $required)) {
            $errors[] = "states `{$name}` at kind `{$spelled}` where the type requires `"
                . kindToString($required) . '`';
        }
    }

    foreach ($requirements['applied'] as $name => [$count, $result]) {
        if (isset($requirements['vars'][$name])) {
            continue;
        }
        $kind = $kindOf($name);
        if ($kind === null) {
            continue;
        }
        $spelled = $parameterKinds[$name];
        for ($applied = 0; $applied < $count; ++$applied) {
            if (! $kind instanceof KArrow) {
                $errors[] = "states `{$name}` at kind `{$spelled}`, applied to {$count} argument(s) where"
                    . ' the result must be `' . kindToString($result) . '`';

                continue 2;
            }
            $kind = $kind->to;
        }
        if (! sameKind($kind, $result)) {
            $errors[] = "states `{$name}` at kind `{$spelled}`, applied to {$count} argument(s) where the"
                . ' result must be `' . kindToString($result) . '`';
        }
    }

    return $errors;
}

/**
 * Record a type constructor's kind.
 *
 * The key is canonical ({@see canonicalTypeConName}): every lookup goes through
 * `kindOfTypeCon`, which canonicalizes, and the machine's own types are declared
 * under their MagicHash names (`IO#`, `List#`, `Int#`) while `IO`, `List` and
 * `Int` are the names a module writes. Registering `IO#`'s kind under `IO#`
 * would put it where nothing looks.
 */
/**
 * Drop kind entries a local declaration shadows.
 *
 * A module's own data type or type synonym wins over an imported one of the
 * same spelling. The imported kind may already be in the flat tables and in
 * the module-scoped table under the current module, so clear those before the
 * local declaration records its own kind.
 */
function forgetLocalTypeKind(TypeCheckState $state, string $name): void
{
    $canonical = canonicalTypeConName($name);
    unset($state->kindEnv[$canonical], $state->kindEnvByArity[$canonical]);

    $here = $state->currentModule ?? $state->module ?? null;
    if (\is_string($here) && $here !== '') {
        unset($state->kindEnvByModule[$here][$canonical]);
    }
}

function registerTypeKind(TypeCheckState $state, string $name, Kind $kind, ?string $module = null): void
{
    $canonical = canonicalTypeConName($name);
    $state->kindEnv[$canonical] = $kind;
    // A later registration for the same name and arity replaces an earlier one:
    // the arity-only kind a program's names are entered with before its bodies
    // are checked ({@see Registry\registerLocalTypeArities}) gives way to the
    // kind its declaration infers.
    $state->kindEnvByArity[$canonical][kindArity($kind)] = $kind;

    $declaredIn = $module
        ?? ($state->data[$name]['declaringModule'] ?? null)
        ?? ($state->currentModule ?? $state->module ?? null);
    if (\is_string($declaredIn) && $declaredIn !== '') {
        $state->kindEnvByModule[$declaredIn][$canonical] = $kind;
    }
}

/**
 * Record a type constructor's kind for the module that declares it, and only
 * there.
 *
 * {@see registerTypeKind} writes the flat tables too, which hold one kind per
 * short name and therefore cannot hold `Crypto.ECC.Simple.Types.Point` (arity
 * one) beside `Crypto.PubKey.ECC.P256.Point` (arity zero). A qualified
 * reference names neither ambiguously — `Simple.Point` is the first — so its
 * kind is filed under the module that declared it and read back from there.
 */
function registerModuleScopedTypeKind(TypeCheckState $state, string $name, Kind $kind, string $module): void
{
    if ($module === '') {
        return;
    }

    $state->kindEnvByModule[$module][canonicalTypeConName($name)] ??= $kind;
}

/** How many arguments a constructor of this kind takes before the result is a type. */
function kindArity(Kind $kind): int
{
    $arity = 0;
    while ($kind instanceof KArrow) {
        ++$arity;
        $kind = $kind->to;
    }

    return $arity;
}

/**
 * Rebuild a datatype's full kind from cached `paramKinds` (HKT-safe imports).
 * Falls back to `Type -> … -> Type` when param kinds are absent.
 *
 * @param array{params?: list<string>, paramKinds?: array<string, Kind>} $info
 */
function kindFromDataInfo(array $info): Kind
{
    $params = $info['params'] ?? [];
    $paramKinds = $info['paramKinds'] ?? null;
    if (! \is_array($paramKinds) || $paramKinds === []) {
        return dataKind(\count($params));
    }

    $kind = new KType();
    foreach (\array_reverse($params) as $pname) {
        $pk = $paramKinds[$pname] ?? new KType();
        $kind = new KArrow($pk, $kind);
    }

    return $kind;
}

/**
 * DataKinds: restore promoted constructors from exported data info
 * (nullary, or fields whose types are datatype kinds).
 *
 * @param array{constructors?: array<string, array{fields?: list<mixed>, fieldTypes?: list<mixed>}>} $info
 */
function installPromotedFromDataInfo(TypeCheckState $state, string $dataName, array $info): void
{
    foreach ($info['constructors'] ?? [] as $ctorName => $ctor) {
        if (isset($state->promoted[$ctorName])) {
            continue;
        }

        $fieldTypes = $ctor['fieldTypes'] ?? [];
        if ($fieldTypes === []) {
            $fields = $ctor['fields'] ?? [];
            if ($fields === []) {
                $state->promoted[$ctorName] = ['data' => $dataName];
            }

            continue;
        }

        $argKinds = [];
        $ok = true;
        foreach ($fieldTypes as $fieldType) {
            $argKind = promotableImportedFieldKind($state, $fieldType);
            if ($argKind === null) {
                $ok = false;

                break;
            }
            $argKinds[] = $argKind;
        }
        if (! $ok) {
            continue;
        }

        $entry = ['data' => $dataName];
        if ($argKinds !== []) {
            $entry['argKinds'] = $argKinds;
        }
        $state->promoted[$ctorName] = $entry;
    }
}

/** @param mixed $fieldType */
function promotableImportedFieldKind(TypeCheckState $state, mixed $fieldType): ?Kind
{
    if (! $fieldType instanceof TCon || $fieldType->args !== []) {
        return null;
    }

    return new KCon($fieldType->name);
}

/**
 * The initial kind environment contains only types intrinsic to language syntax.
 * All other named type constructors must be declared in an imported module;
 * missing imports are diagnosed, never supplied implicitly.
 */
function bootstrapKindEnv(TypeCheckState $state): void
{
    static $table = null;
    if ($table === null) {
        $table = [
            'List' => dataKind(1),
            '->' => new KArrow(new KType(), new KArrow(new KType(), new KType())),
        ];
        for ($arity = 2; $arity <= 64; ++$arity) {
            $table['Tuple' . $arity] = dataKind($arity);
        }
    }

    $state->kindEnv = $table;
    $state->kindEnvByArity = [];
    foreach ($table as $name => $kind) {
        registerTypeKind($state, $name, $kind);
    }
}

/** @param array{name: string, kind?: Kind|Ast\KindNode, resolvedKind?: Kind} $param */
function classParamKind(TypeCheckState $state, array $param, ?Ast\AstNode $at = null): Kind
{
    if (($param['polyKinded'] ?? false) === true) {
        return freshStateKindVar($state);
    }

    if (isset($param['resolvedKind'])) {
        return $param['resolvedKind'];
    }

    $declared = $param['kind'] ?? null;
    if ($declared instanceof Ast\KindCon && isKindVariableName($declared->name)) {
        return freshStateKindVar($state);
    }

    return astKind($state, $declared, $at);
}

/** @param list<array{name: string, kind?: mixed, resolvedKind?: mixed}> $params @return list<string> */
function classParamNames(array $params): array
{
    return \array_map(
        static fn (array $param): string => $param['name'],
        $params,
    );
}

/** A surface kind annotation as the kind it names, for a binder's own kind. */
function kindAstToKind(KindInferCtx $ctx, Ast\KindNode $kind): Kind
{
    return match ($kind::class) {
        Ast\KindType::class => new KType(),
        Ast\KindCon::class => namedKind($kind->name),
        Ast\KindArrow::class => new KArrow(kindAstToKind($ctx, $kind->from), kindAstToKind($ctx, $kind->to)),
        default => throw new \InvalidArgumentException('unknown kind: ' . $kind::class),
    };
}
