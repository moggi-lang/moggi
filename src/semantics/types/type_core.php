<?php declare(strict_types=1);

namespace Moggi\Semantics\Types;

use Moggi\Semantics\TypeExpr\ForallBinder;
use Moggi\Semantics\TypeExpr\TForall;

use Moggi\Semantics\IntrinsicRegistry;
use Moggi\Semantics\Kinds;
use Moggi\Semantics\TypeExpr\Scheme;
use Moggi\Semantics\TypeExpr\TArrow;
use Moggi\Semantics\TypeExpr\TBytes;
use Moggi\Semantics\TypeExpr\TChar;
use Moggi\Semantics\TypeExpr\TCon;
use Moggi\Semantics\TypeExpr\TDouble;
use Moggi\Semantics\TypeExpr\TInt;
use Moggi\Semantics\TypeExpr\TInt16;
use Moggi\Semantics\TypeExpr\TInt32;
use Moggi\Semantics\TypeExpr\TInt64;
use Moggi\Semantics\TypeExpr\TInt8;
use Moggi\Semantics\TypeExpr\TNatLit;
use Moggi\Semantics\TypeExpr\TPromoted;
use Moggi\Semantics\TypeExpr\TStr;
use Moggi\Semantics\TypeExpr\TCharLit;
use Moggi\Semantics\TypeExpr\TStringLit;
use Moggi\Semantics\TypeExpr\TUnit;
use Moggi\Semantics\TypeExpr\TVar;
use Moggi\Semantics\TypeExpr\TVarApp;
use Moggi\Semantics\TypeExpr\TWord;
use Moggi\Semantics\TypeExpr\TWord16;
use Moggi\Semantics\TypeExpr\TWord32;
use Moggi\Semantics\TypeExpr\TWord64;
use Moggi\Semantics\TypeExpr\TWord8;
use Moggi\Semantics\TypeExpr\Type;
use Moggi\Syntax\Ast;

use function Moggi\Semantics\TypeExpr\canonicalNatDigits;

require_once __DIR__ . '/../type_expr.php';
require_once __DIR__ . '/state.php';
require_once __DIR__ . '/type_laws.php';

function substituteInstanceTypeAst(Ast\TypeNode $type, array $mapping): Ast\TypeNode
{
    return match ($type::class) {
        Ast\TypeVar::class => isset($mapping[$type->name])
            ? internalTypeToAst($mapping[$type->name], [])
            : $type,
        Ast\TypeKindAnnot::class => isset($mapping[$type->name])
            ? internalTypeToAst($mapping[$type->name], [])
            : $type,
        Ast\TypeApp::class => new Ast\TypeApp(
            substituteInstanceTypeAst($type->con, $mapping),
            \array_map(
                static fn (Ast\TypeNode $arg): Ast\TypeNode => substituteInstanceTypeAst($arg, $mapping),
                $type->args,
            ),
        ),
        Ast\TypeArrow::class => new Ast\TypeArrow(
            substituteInstanceTypeAst($type->from, $mapping),
            substituteInstanceTypeAst($type->to, $mapping),
        ),
        default => $type,
    };
}

/**
 * Substitute type variables for type-AST nodes (synonym expansion).
 *
 * @param array<string, Ast\TypeNode> $mapping
 */
function substituteTypeAstParams(Ast\TypeNode $type, array $mapping): Ast\TypeNode
{
    return match ($type::class) {
        Ast\TypeVar::class => $mapping[$type->name] ?? $type,
        Ast\TypeApp::class => typeAppAppend(
            substituteTypeAstParams($type->con, $mapping),
            \array_map(
                static fn (Ast\TypeNode $arg): Ast\TypeNode => substituteTypeAstParams($arg, $mapping),
                $type->args,
            ),
        ),
        Ast\TypeArrow::class => new Ast\TypeArrow(
            substituteTypeAstParams($type->from, $mapping),
            substituteTypeAstParams($type->to, $mapping),
        ),
        Ast\TypeConstrained::class => new Ast\TypeConstrained(
            \array_map(
                static fn (Ast\TypeNode $c): Ast\TypeNode => substituteTypeAstParams($c, $mapping),
                $type->constraints,
            ),
            substituteTypeAstParams($type->body, $mapping),
        ),
        default => $type,
    };
}

/**
 * The diagnostic for a name two imports brought in as different entities.
 *
 * Importing them is legal; naming one is not, so this is raised where the name
 * is used or re-exported, with that occurrence's own source position.
 *
 * @param array{origins: list<string>} $info
 */
function ambiguousImportMessage(string $name, array $info): string
{
    $origins = \array_values(\array_filter(
        $info['origins'] ?? [],
        static fn (string $module): bool => $module !== '',
    ));
    if (\count($origins) < 2) {
        return "ambiguous occurrence `{$name}`";
    }

    $qualified = \array_map(static fn (string $module): string => "`{$module}.{$name}`", $origins);

    return "ambiguous occurrence `{$name}`: it could refer to " . \implode(' or ', $qualified);
}

/**
 * @param list<Ast\TypeNode> $args
 */
function typeAppAppend(Ast\TypeNode $head, array $args): Ast\TypeNode
{
    if ($args === []) {
        return $head;
    }

    if ($head instanceof Ast\TypeApp) {
        return new Ast\TypeApp($head->con, [...$head->args, ...$args]);
    }

    return new Ast\TypeApp($head, $args);
}

function pushSubstFrame(TypeCheckState $state): void
{
    $state->substStack[] = $state->subst;
    $state->subst = [];
}

function popSubstFrame(TypeCheckState $state): void
{
    $state->subst = \array_pop($state->substStack) ?? [];
}

/** @param list<Ast\PendingConstraint> $constraints @return list<string> */

function constraintBoundVars(array $constraints): array
{
    $bound = [];
    foreach ($constraints as $constraint) {
        foreach ($constraint->args as $arg) {
            foreach (typeVars($arg) as $name => $_) {
                $bound[$name] = true;
            }
        }
    }

    return \array_keys($bound);
}

/** @param array<string, Scheme> $env @param list<Ast\PendingConstraint> $constraints @return array<int, string> */

function schemeBoundVars(Type $type, array $env, array $constraints): array
{
    $free = [...typeVars($type), ...\array_fill_keys(constraintBoundVars($constraints), true)];
    foreach (envFreeVars($env) as $name => $_) {
        unset($free[$name]);
    }

    return \array_keys($free);
}

function freshType(TypeCheckState $state): Type
{
    return new TVar('t' . ($state->fresh++));
}

/**
 * A fresh rigid (skolem) variable for one variable of a declared signature.
 *
 * The name carries the source spelling (`a$sk3`) so diagnostics can show what
 * the programmer wrote, but the `$sk<N>` suffix — unspellable in Moggi source
 * — keeps every skolem distinct from flexible variables and from the skolems
 * of any other declaration or scope. A skolem unifies only with itself; see
 * {@see unify} and {@see \Moggi\Semantics\Types\skolemizeSignatureVars}.
 */
function freshSkolem(TypeCheckState $state, string $base): TVar
{
    return new TVar($base . '$sk' . ($state->fresh++));
}

/**
 * The source-level spelling of a type variable name: a skolem `a$sk3` shows
 * as `a`, everything else shows unchanged. Display only — the full name
 * stays the variable's identity everywhere it matters.
 */
function skolemTypeVarBase(string $name): string
{
    $base = \preg_replace('/(?:\$sk\d+)+$/', '', $name);
    if (! \is_string($base) || $base === '') {
        return $name;
    }

    return $base;
}

/** @return array{type: Type, constraints: list<Ast\PendingConstraint>, dicts: list<Ast\PendingConstraint>} */

function instantiateScheme(TypeCheckState $state, Scheme $scheme): array
{
    $mapping = [];
    foreach ($scheme->bound as $var) {
        $mapping[$var] = freshType($state);
    }

    $type = $scheme->type;
    while ($type instanceof TForall) {
        foreach ($type->binders as $binder) {
            if (! isset($mapping[$binder->name])) {
                $mapping[$binder->name] = freshType($state);
            }
        }
        $type = $type->body;
    }

    $constraints = [];
    foreach ($scheme->constraints as $constraint) {
        $constraints[] = new Ast\PendingConstraint(
            $constraint->class,
            \array_map(
                static fn (Type $arg): Type => substitute($arg, $mapping),
                $constraint->args,
            ),
            $constraint->evidence,
        );
    }

    $dicts = substituteSchemeDicts($scheme->dicts, $mapping);
    if ($dicts === [] && $constraints !== []) {
        $dicts = expandConstraintsWithSuperclasses($state, $constraints);
    }

    return [
        'type' => openForallsFresh($state, substitute($type, $mapping)),
        'constraints' => $constraints,
        'dicts' => $dicts,
    ];
}

/**
 * A scheme's solved dictionaries with its bound variables freshened. These are
 * the arguments a use site hands a definition, so they are read as they are
 * rather than re-derived by expanding after unification -- two obligations that
 * collapse into one dictionary then still arrive as the two the definition was
 * elaborated with.
 *
 * @param list<Ast\PendingConstraint> $dicts
 * @param array<string, Type> $mapping
 * @return list<Ast\PendingConstraint>
 */
function substituteSchemeDicts(array $dicts, array $mapping): array
{
    $substituted = [];
    foreach ($dicts as $constraint) {
        $substituted[] = new Ast\PendingConstraint(
            $constraint->class,
            \array_map(
                static fn (Type $arg): Type => substitute($arg, $mapping),
                $constraint->args,
            ),
            $constraint->evidence,
            $constraint->implicit,
            $constraint->instanceHeadAst,
        );
    }

    return $substituted;
}

function instantiate(TypeCheckState $state, Scheme $scheme): Type
{
    return instantiateScheme($state, $scheme)['type'];
}

/**
 * The scheme a spelling means at this point, resolved by binder identity.
 *
 * The scope frame decides *which* binder a name means, once; the environment is keyed by that
 * identity, so the answer cannot come from a same-spelling neighbour and a shadowed binding is its
 * own entry. Null means “no local binder of this spelling is in scope”, which is the module/import
 * case and nothing else — a local binder with no stored scheme is a producer bug and throws rather
 * than falling back to a name lookup.
 *
 * @param array<int|string, Scheme> $env
 */
function resolveBinderScheme(TypeCheckState $state, string $name, array $env): ?Scheme
{
    $binder = $state->resolveBinder($name);
    if ($binder === null) {
        return null;
    }

    return $env[binderKey($binder)] ?? throw new \LogicException(
        "the checker resolved `{$name}` to binder {$binder}, which holds nothing in this environment",
    );
}

/**
 * The environment key a local binder's scheme is stored under.
 *
 * An environment answers two kinds of question: what a module or imported spelling means, and what a
 * local binder means. The second is keyed by the identity the checker allocated, never by the
 * spelling.
 *
 * The key is opaque on purpose. A plain integer is silently renumbered by a PHP array spread
 * (`[...$env, ...$more]`), which moves every binders' entry to a different number and lets a use
 * resolve to a neighbour's scheme; a key no spelling can be is also a key no name lookup can find.
 * A key of this shape survives merging, spreading and copying unchanged, so the two kinds of entry
 * cannot be confused by the container itself.
 */
function binderKey(int $binder): string
{
    return "\0binder\0" . $binder;
}

/**
 * The spellings an environment can answer for by name (module and imported entries).
 *
 * Local binders are stored under {@see binderKey()}, so they are not names a diagnostic can suggest;
 * filtering here is what keeps "did you mean" from proposing a binder.
 *
 * @param array<string, Scheme> $env
 * @return list<string>
 */
function visibleEnvNames(array $env): array
{
    return \array_values(\array_filter(
        \array_keys($env),
        static fn (int|string $key): bool => ! \str_starts_with((string) $key, "\0"),
    ));
}

/** @param array<string, Scheme> $env @return array<string, true> */

function envFreeVars(array $env): array
{
    $free = [];
    foreach ($env as $scheme) {
        $free += $scheme->freeTypeVars;
    }

    return $free;
}

/**
 * The variables a type leaves free: every `TVar`/`TVarApp` head not bound by a
 * `TForall` on the way down.
 *
 * `$bound` is the set of names an enclosing quantifier binds. Generalisation,
 * skolemisation and occurs all read *this*, never `typeChildren`, so a nested
 * binder is never mistaken for a variable of the surrounding declaration.
 *
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function freeTypeVars(Type $type, array $bound = []): array
{
    if ($type instanceof TVar) {
        return isset($bound[$type->name]) ? [] : [$type->name => true];
    }

    if ($type instanceof TForall) {
        $inner = $bound;
        foreach ($type->binders as $binder) {
            $inner[$binder->name] = true;
        }

        return freeTypeVars($type->body, $inner);
    }

    $vars = $type instanceof TVarApp && ! isset($bound[$type->name]) ? [$type->name => true] : [];
    foreach (typeChildren($type) as $child) {
        $vars += freeTypeVars($child, $bound);
    }

    return $vars;
}

/** @return array<string, true> */

function typeVars(Type $type): array
{
    return freeTypeVars($type, []);
}

/** @return array<string, true> */

function typeAstVars(Ast\TypeNode $type): array
{
    return match ($type::class) {
        Ast\TypeVar::class, Ast\TypeKindAnnot::class => [$type->name => true],
        Ast\TypeUnit::class,
        Ast\TypeCon::class,
        Ast\TypePromoted::class,
        Ast\TypeStringLit::class,
        Ast\TypeCharLit::class,
        Ast\TypeNatLit::class,
        Ast\TypeQualified::class => [],
        Ast\TypeApp::class => \array_merge(
            typeAstVars($type->con),
            ...\array_map(typeAstVars(...), $type->args),
        ),
        Ast\TypeArrow::class => [...typeAstVars($type->from), ...typeAstVars($type->to)],
        Ast\TypeConstrained::class => \array_merge(
            typeAstVars($type->body),
            ...\array_map(typeAstVars(...), $type->constraints),
        ),
        Ast\TypeForall::class => (static function () use ($type): array {
            $vars = typeAstVars($type->body);
            foreach ($type->binders as $binder) {
                unset($vars[$binder]);
            }

            return $vars;
        })(),
        default => throw new \InvalidArgumentException('unknown type AST `' . $type::class . '`'),
    };
}

function freshenTypeVars(TypeCheckState $state, Type $type, bool $keepKinds = false): Type
{
    $mapping = [];
    $kinds = [];
    foreach (\array_keys(typeVars($type)) as $var) {
        $mapping[$var] = freshType($state);
    }
    if ($keepKinds) {
        foreach ($mapping as $var => $fresh) {
            if ($fresh instanceof TVar && isset($state->varKinds[$var])) {
                $kinds[$fresh->name] = $state->varKinds[$var];
            }
        }
    }

    $fresh = substitute($type, $mapping);
    foreach ($kinds as $name => $kind) {
        $state->varKinds[$name] = $kind;
    }

    return $fresh;
}

/**
 * Freshen a method type together with its method-local constraints so shared
 * type variables stay aligned (e.g. `Applicative f` with `a -> f b`).
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @return array{type: Type, constraints: list<Ast\PendingConstraint>, mapping: array<string, Type>}
 */
function freshenTypeWithConstraints(TypeCheckState $state, Type $type, array $constraints): array
{
    $vars = typeVars($type);
    foreach ($constraints as $constraint) {
        foreach ($constraint->args as $arg) {
            $vars += typeVars($arg);
        }
    }

    $mapping = [];
    foreach (\array_keys($vars) as $var) {
        $mapping[$var] = freshType($state);
    }

    $freshConstraints = [];
    foreach ($constraints as $constraint) {
        $freshConstraints[] = new Ast\PendingConstraint(
            $constraint->class,
            \array_map(
                static fn (Type $arg): Type => substitute($arg, $mapping),
                $constraint->args,
            ),
            $constraint->evidence,
            $constraint->implicit,
            $constraint->instanceHeadAst,
        );
    }

    return [
        'type' => substitute($type, $mapping),
        'constraints' => $freshConstraints,
        'mapping' => $mapping,
    ];
}

/**
 * The same variable mapping applied to pending constraints alone: same
 * classes, evidence names and flags, new argument types. Used to skolemize a
 * signature's constraints in step with its type.
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @param array<string, Type> $mapping
 * @return list<Ast\PendingConstraint>
 */
function substitutePendingConstraints(array $constraints, array $mapping): array
{
    $substituted = [];
    foreach ($constraints as $constraint) {
        $substituted[] = new Ast\PendingConstraint(
            $constraint->class,
            \array_map(
                static fn (Type $arg): Type => substitute($arg, $mapping),
                $constraint->args,
            ),
            $constraint->evidence,
            $constraint->implicit,
            $constraint->instanceHeadAst,
        );
    }

    return $substituted;
}

/**
 * Like freshenTypeWithConstraints, but leave `$keep` variables unchanged so
 * instance-head vars stay aligned with ambient instance-context constraints.
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @param array<string, true> $keep
 * @return array{type: Type, constraints: list<Ast\PendingConstraint>, mapping: array<string, Type>}
 */
function freshenTypeWithConstraintsKeeping(TypeCheckState $state, Type $type, array $constraints, array $keep): array
{
    $vars = typeVars($type);
    foreach ($constraints as $constraint) {
        foreach ($constraint->args as $arg) {
            $vars += typeVars($arg);
        }
    }

    $mapping = [];
    foreach (\array_keys($vars) as $var) {
        if (isset($keep[$var])) {
            continue;
        }
        $mapping[$var] = freshType($state);
    }

    $freshConstraints = [];
    foreach ($constraints as $constraint) {
        $freshConstraints[] = new Ast\PendingConstraint(
            $constraint->class,
            \array_map(
                static fn (Type $arg): Type => substitute($arg, $mapping),
                $constraint->args,
            ),
            $constraint->evidence,
            $constraint->implicit,
            $constraint->instanceHeadAst,
        );
    }

    return [
        'type' => substitute($type, $mapping),
        'constraints' => $freshConstraints,
        'mapping' => $mapping,
    ];
}

/**
 * Whether a type is a stated context, `(C => r)`, carried as `__DictArg_C` with
 * the constraint's arguments followed by `r`.
 */
function isDictArgConstraint(Type $type): bool
{
    return $type instanceof TCon && \str_starts_with($type->name, '__DictArg_');
}

/** The class a stated context names; `~` for an equality. */
function dictArgClass(TCon $type): string
{
    return \substr($type->name, \strlen('__DictArg_'));
}

/** @return list<Type> */
function dictArgConstraintArgs(TCon $type): array
{
    return \array_slice($type->args, 0, -1);
}

/** The type the argument is checked at once its stated context is given. */
function dictArgBody(TCon $type): Type
{
    return $type->args[\count($type->args) - 1];
}

/** (C => r) is r wherever a value is used: the dictionary is never passed. */
function stripDictArgConstraints(Type $type): Type
{
    while ($type instanceof TCon && isDictArgConstraint($type)) {
        $type = dictArgBody($type);
    }

    return $type;
}

/** The written form of a stated context, `Show a` or `a ~ b`. */
function dictArgConstraintText(TCon $type): string
{
    $args = \array_map(
        static fn (Type $arg): string => typeToStringArgument($arg, []),
        dictArgConstraintArgs($type),
    );
    $class = dictArgClass($type);

    if ($class === '~' || $class === '~~') {
        return ($args[0] ?? '?') . ' ' . $class . ' ' . ($args[1] ?? '?');
    }

    return \trim($class . ' ' . \implode(' ', $args));
}

/**
 * Peel leading `__Dict_*` arrows and return the constraints they stand for.
 *
 * @return array{0: Type, 1: list<Ast\PendingConstraint>}
 */
function peelLeadingDictArrows(TypeCheckState $state, Type $type): array
{
    $givens = [];
    $cursor = $type;
    while ($cursor instanceof TArrow
        && $cursor->from instanceof TCon
        && \str_starts_with($cursor->from->name, '__Dict_')
    ) {
        $givens[] = new Ast\PendingConstraint(
            \substr($cursor->from->name, \strlen('__Dict_')),
            $cursor->from->args,
            '',
        );
        $cursor = prune($state, $cursor->to);
    }

    return [$cursor, $givens];
}

/**
 * Whether a type is a function that takes a dictionary somewhere in its leading
 * arrows, directly or under a quantifier.
 */
function typeCarriesDictArrows(?Type $type): bool
{
    if ($type === null) {
        return false;
    }

    while ($type instanceof TForall) {
        $type = $type->body;
    }

    return $type instanceof TArrow
        && $type->from instanceof TCon
        && \str_starts_with($type->from->name, '__Dict_');
}

/** Peel leading `__Dict_*` arrows that encode method-local constraints. */
function peelDictArrows(Type $type, int $count): Type
{
    if ($count <= 0) {
        return $type;
    }

    if ($type instanceof TForall) {
        $body = peelDictArrows($type->body, $count);

        return $body === $type->body ? $type : new TForall($type->binders, $body);
    }

    if (! $type instanceof TArrow
        || ! $type->from instanceof TCon
        || ! \str_starts_with($type->from->name, '__Dict_')) {
        return $type;
    }

    return peelDictArrows($type->to, $count - 1);
}

/** @param array{name: string, kind: Kinds\Kind|Ast\KindNode} $param */

function constructorMappingValue(TypeCheckState $state, array $param, Type $argType): Type
{
    $kind = Kinds\classParamKind($state, $param);
    if ($kind instanceof Kinds\KArrow && $argType instanceof TVar && $argType->name === $param['name']) {
        return new TVar($param['name']);
    }

    return $argType;
}

/**
 * Apply arguments to a type that is already a head, keeping a variable head a
 * variable head (`f` applied to `a` is `TVarApp`, never a constructor).
 *
 * @param list<Type> $args
 */
function applyArgsToHead(Type $head, array $args): Type
{
    if ($args === []) {
        return $head;
    }

    return match ($head::class) {
        TVar::class => new TVarApp($head->name, $args),
        TVarApp::class => new TVarApp($head->name, [...$head->args, ...$args]),
        TCon::class => new TCon($head->name, [...$head->args, ...$args], $head->module),
        TPromoted::class => new TPromoted($head->name, [...$head->args, ...$args]),
        default => throw new \InvalidArgumentException('cannot apply arguments to ' . $head::class),
    };
}

/**
 * Substitute class parameters in a method type and its local constraints.
 *
 * Freshen non-class variables first to prevent mapped types from capturing
 * method-local variables (e.g. mapping `t` to `a` must not change `t a`
 * into `a a`).
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @param list<array{name: string}> $params
 * @param array<string, Type> $mapping
 * @return array{type: Type, constraints: list<Ast\PendingConstraint>}
 */
function substituteClassMethod(
    TypeCheckState $state,
    Type $methodType,
    array $constraints,
    array $params,
    array $mapping,
): array {
    $keep = [];
    foreach ($params as $param) {
        $keep[$param['name']] = true;
    }

    $freshened = freshenTypeWithConstraintsKeeping($state, $methodType, $constraints, $keep);

    $nested = [];
    foreach ($freshened['constraints'] as $constraint) {
        $nested[] = new Ast\PendingConstraint(
            $constraint->class,
            \array_map(
                static fn (Type $arg): Type => substitute($arg, $mapping),
                $constraint->args,
            ),
            $constraint->evidence,
            $constraint->implicit,
            $constraint->instanceHeadAst,
        );
    }

    return [
        'type' => substitute($freshened['type'], $mapping),
        'constraints' => $nested,
    ];
}

/** @param array<int, Type> $extraArgs @param array<string, Type> $mapping */

function applyConSubst(TCon $head, array $extraArgs, array $mapping): Type
{
    $mergedArgs = [...$head->args];
    foreach ($extraArgs as $arg) {
        $mergedArgs[] = substitute($arg, $mapping);
    }

    return new TCon($head->name, $mergedArgs, $head->module);
}

/** @param array<string, Type> $mapping */

function substituteVarApp(TVarApp $type, array $mapping): Type
{
    $args = \array_map(static fn (Type $arg): Type => substitute($arg, $mapping), $type->args);

    $head = $mapping[$type->name] ?? null;

    return $head === null
        ? new TVarApp($type->name, $args)
        : applyArgsToHead($head, $args);
}

/**
 * Replace each mapped variable, walking the node through the one table of
 * heads. An empty mapping still validates the head: no law may read a node the
 * table does not know as a leaf.
 *
 * @param array<string, Type> $mapping
 */

function substitute(Type $type, array $mapping): Type
{
    if ($mapping === []) {
        typeChildren($type);

        return $type;
    }

    return match ($type::class) {
        TVar::class => $mapping[$type->name] ?? $type,
        TVarApp::class => substituteVarApp($type, $mapping),
        TCon::class => substituteCon($type, $mapping),
        TPromoted::class => $type->args === []
            ? $type
            : new TPromoted(
                $type->name,
                \array_map(
                    static fn (Type $arg): Type => substitute($arg, $mapping),
                    $type->args,
                ),
            ),
        TArrow::class => new TArrow(
            substitute($type->from, $mapping),
            substitute($type->to, $mapping),
        ),
        TForall::class => substituteForall($type, $mapping),
        default => mapTypeChildren(
            $type,
            static fn (Type $child): Type => substitute($child, $mapping),
        ),
    };
}

/**
 * Substitute under a quantifier without capturing its binders.
 *
 * Two rules make the result well-formed: the quantifier's own names are removed
 * from the mapping, and whenever an image would introduce a name the quantifier
 * binds, the binder is alpha-renamed first. `forall a. forall b. a -> b`
 * substituted with `a := b` must become `forall a'. forall b. b -> b` naming the
 * *outer* binder, never the inner one.
 *
 * @param array<string, Type> $mapping
 */
/**
 * The binders a written signature quantifies explicitly, outermost first.
 *
 * @return array{0: list<string>, 1: list<?Ast\KindNode>}
 */
function declaredForallBinders(Ast\TypeNode $type): array
{
    $names = [];
    $kinds = [];
    while ($type instanceof Ast\TypeForall) {
        foreach ($type->binders as $i => $binder) {
            $names[] = $binder;
            $kinds[] = $type->kinds[$i] ?? null;
        }
        $type = $type->body;
    }

    return [$names, $kinds];
}

/**
 * Print a checked signature back under the names it was written with: the skolem
 * a declaration's own quantifier introduced is the binder the user wrote.
 *
 * @param list<string> $binders
 */
function rebindForallSkolems(Type $type, array $binders): Type
{
    if ($binders === []) {
        return $type;
    }

    $given = \array_fill_keys($binders, true);
    $mapping = [];
    foreach (\array_keys(typeVars($type)) as $name) {
        $base = skolemTypeVarBase($name);
        if (isset($given[$base])) {
            $mapping[$name] = new TVar($base);
        }
    }

    return $mapping === [] ? $type : substitute($type, $mapping);
}

/**
 * Drop every outermost quantifier without renaming anything: for walks that only
 * need the shape of a signature (its parameter count, its arrow spine).
 */
function peelForalls(Type $type): Type
{
    while ($type instanceof TForall) {
        $type = $type->body;
    }

    return $type;
}

/**
 * Replace each outermost quantifier of a declared signature with fresh rigid
 * variables, so the body is checked against the skolems exactly as an implicitly
 * quantified signature is. Nested quantifiers (rank >= 2) are left in place:
 * those are the caller's polymorphism, not this declaration's.
 *
 * @return array{0: Type, 1: array<string, TVar>} the opened type and its binder→skolem map
 */
function openSignatureForalls(TypeCheckState $state, Type $type): array
{
    $mapping = [];
    $body = $type;
    while ($body instanceof TForall) {
        foreach ($body->binders as $binder) {
            $mapping[$binder->name] = freshSkolem($state, $binder->name);
        }
        $body = $body->body;
    }

    if ($mapping === []) {
        return [$type, []];
    }

    return [substitute($body, $mapping), $mapping];
}

/**
 * Instantiate outermost quantifiers with fresh metavariables: what a *use* of a
 * polymorphic value does, as opposed to checking one.
 */
function openForallsFresh(TypeCheckState $state, Type $type): Type
{
    $mapping = [];
    $body = $type;
    while ($body instanceof TForall) {
        foreach ($body->binders as $binder) {
            $mapping[$binder->name] = freshType($state);
        }
        $body = $body->body;
    }

    return $mapping === [] ? $type : substitute($body, $mapping);
}

/**
 * Check `$actual` against what `$expected` requires, which is stricter than
 * unification once a quantifier is involved: an expected `forall` is skolemised,
 * so the actual value has to hold for every type, while an actual `forall` is
 * instantiated, because a polymorphic value may be used at one type. `unify` is
 * symmetric and cannot tell the two apart, so it hands every quantified pair here
 * with the left type as the expectation.
 */
function subsume(TypeCheckState $state, Type $expected, Type $actual, ?Ast\AstNode $at = null): void
{
    $expected = prune($state, $expected);
    $actual = prune($state, $actual);

    if ($expected instanceof TForall) {
        unifyAgainstForall($state, $actual, $expected, $at);

        return;
    }

    if ($actual instanceof TForall) {
        subsume($state, $expected, openForallsFresh($state, $actual), $at);

        return;
    }

    unify($state, $expected, $actual, $at);
}

/**
 * Check `$actual` against a polymorphic `$expected`: skolemise the expected
 * binders and unify under them. A rigid binder can only meet itself, so an
 * argument that uses the parameter at two types fails here — which is the rank
 * limit, and the escape check at the same time.
 */
function unifyAgainstForall(TypeCheckState $state, Type $actual, TForall $expected, ?Ast\AstNode $at): void
{
    $savedScope = $state->skolemScope;
    $savedRigid = $state->rigidVars;
    $mapping = [];
    $body = $expected;

    try {
        while ($body instanceof TForall) {
            foreach ($body->binders as $binder) {
                $skolem = freshSkolem($state, $binder->name);
                $mapping[$binder->name] = $skolem;
                $state->rigidVars[$skolem->name] = true;
                $state->skolemScope[$binder->name] = $skolem->name;
            }
            $body = $body->body;
        }

        subsume($state, substitute($body, $mapping), $actual, $at);
    } finally {
        $state->skolemScope = $savedScope;
        $state->rigidVars = $savedRigid;
    }
}

function substituteForall(TForall $type, array $mapping): Type
{
    $inner = $mapping;
    foreach ($type->binders as $binder) {
        unset($inner[$binder->name]);
    }

    $images = \array_values($inner);
    $collides = static function (string $name) use ($images): bool {
        foreach ($images as $image) {
            if (isset(freeTypeVars($image)[$name])) {
                return true;
            }
        }

        return false;
    };

    $binders = $type->binders;
    $body = $type->body;
    $rename = [];
    $fresh = 0;
    foreach ($binders as $binder) {
        if ($collides($binder->name)) {
            $rename[$binder->name] = $binder->name . '$f' . (++$fresh);
        }
    }
    if ($rename !== []) {
        $body = substitute($body, \array_map(
            static fn (string $name): TVar => new TVar($name),
            $rename,
        ));
        $binders = \array_map(
            static fn (ForallBinder $binder): ForallBinder => isset($rename[$binder->name])
                ? new ForallBinder($rename[$binder->name], $binder->kind)
                : $binder,
            $binders,
        );
    }

    $substituted = substitute($body, $inner);
    if ($substituted === $body && $binders === $type->binders) {
        return $type;
    }

    return new TForall($binders, $substituted, $type->explicit);
}

/**
 * Substitute inside a type constructor. A mapping may rename the constructor
 * head itself, so a mapping may rename the constructor or turn it into the
 * head of a variable application.
 *
 * @param array<string, Type> $mapping
 */
function substituteCon(TCon $type, array $mapping): Type
{
    $substitutedArgs = static fn (): array => \array_map(
        static fn (Type $arg): Type => substitute($arg, $mapping),
        $type->args,
    );

    $head = $mapping[$type->name] ?? null;

    return match (true) {
        $head === null => new TCon($type->name, $substitutedArgs(), $type->module),
        $head instanceof TCon => applyConSubst($head, $type->args, $mapping),
        $head instanceof TVar, $head instanceof TVarApp => applyArgsToHead($head, $substitutedArgs()),
        default => throw new \InvalidArgumentException('invalid mapping for type constructor'),
    };
}

/**
 * Whether two constant-type heads name the same declaration.
 *
 * A head read from a declaration or an interface knows the module that declares it; one
 * built by inference (`List`, `Bool`, `__Dict_C`) does not, and an unknown module matches
 * any. Two known modules have to agree: `A.T` and `B.T` are two types however they are
 * spelled, and unifying them would let one module's instance answer for the other.
 */
function typeConModulesMatch(TCon $left, TCon $right): bool
{
    return $left->module === null || $right->module === null || $left->module === $right->module;
}

/**
 * Whether a written equality constraint has already said two variables are one
 * type.
 *
 * An instance head's variables are skolems: `unify` refuses to identify two of
 * them because nothing outside the instance chooses them. A context such as
 * `instance a ~ b => Enum (a :~: b)` is the exception -- it is the declaration
 * stating that, for this instance, they are the same type -- so the pair is
 * recorded where the constraint is read and unify answers for it here. The
 * variables stay distinct names, which is what keeps the instance head
 * `a :~: b` as written, while any question about their identity succeeds.
 */
function equalityGiven(TypeCheckState $state, string $left, string $right): bool
{
    if ($left === $right) {
        return true;
    }

    $leftBase = equalityGivenName($left);
    $rightBase = equalityGivenName($right);
    $bothSkolems = $left !== $leftBase && $right !== $rightBase;
    if ($leftBase === $rightBase && ! $bothSkolems) {
        return true;
    }

    return isset($state->equalityGivens[$leftBase . "\0" . $rightBase]);
}

/** Both directions of a given, so neither order can miss it. */
function recordEqualityGiven(TypeCheckState $state, string $left, string $right): void
{
    $left = equalityGivenName($left);
    $right = equalityGivenName($right);
    if ($left === $right) {
        return;
    }

    $state->equalityGivens[$left . "\0" . $right] = true;
    $state->equalityGivens[$right . "\0" . $left] = true;
}

/**
 * The variable a given about a skolem speaks about.
 *
 * An instance's methods are checked against a skolemized copy of the head's
 * variables -- `t269` becomes `t269$sk277` -- so a pair the context recorded
 * must be recognized in that spelling as well. The suffix names the skolem, not
 * another variable, so the pair still says those two are the same type.
 */
function equalityGivenName(string $name): string
{
    return \preg_replace('/\$sk[0-9]+$/', '', $name) ?? $name;
}

function unify(TypeCheckState $state, Type $left, Type $right, ?Ast\AstNode $at = null): void
{
    $left = prune($state, $left);
    $right = prune($state, $right);

    $leftDicts = $left instanceof TArrow && $left->from instanceof TCon
        && \str_starts_with($left->from->name, '__Dict_');
    $rightDicts = $right instanceof TArrow && $right->from instanceof TCon
        && \str_starts_with($right->from->name, '__Dict_');
    if ($leftDicts !== $rightDicts) {
        [$peeled, $givens] = peelLeadingDictArrows($state, $leftDicts ? $left : $right);
        $savedAmbient = $state->ambientConstraints;
        $savedByClass = $state->ambientConstraintsByClass;
        foreach ($givens as $given) {
            $state->ambientConstraints[] = $given;
            $state->ambientConstraintsByClass[$given->class][] = $given;
        }
        try {
            unify(
                $state,
                $leftDicts ? $peeled : $left,
                $leftDicts ? $right : $peeled,
                $at,
            );
        } finally {
            $state->ambientConstraints = $savedAmbient;
            $state->ambientConstraintsByClass = $savedByClass;
        }

        return;
    }

    if ($left instanceof TForall || $right instanceof TForall) {
        subsume($state, $left, $right, $at);

        return;
    }

    if ($left instanceof TVar) {
        if ($right instanceof TCon && typeIsAssociatedFamily($state, $right)) {
            $reduced = reduceAssociatedFamily($state, $right);
            if ($reduced !== null && typeToString($reduced) !== typeToString($right)) {
                unify($state, $left, $reduced, $at);

                return;
            }
        }
        if ($right instanceof TVar) {
            if ($left->name === $right->name) {
                return;
            }
            $leftRigid = isset($state->rigidVars[$left->name]);
            $rightRigid = isset($state->rigidVars[$right->name]);
            if ($leftRigid && $rightRigid) {
                if (equalityGiven($state, $left->name, $right->name)) {
                    return;
                }
                if (isset($state->gadtExistentials[$left->name])) {
                    throw typeFail($state, existentialEscapeMessage($left), $at, 'unify');
                }
                if (isset($state->gadtExistentials[$right->name])) {
                    throw typeFail($state, existentialEscapeMessage($right), $at, 'unify');
                }

                throw typeFail($state, formatUnifyError($state, $left, $right), $at, 'unify');
            }
            if ($leftRigid) {
                unify($state, $right, $left, $at);

                return;
            }
            if (isset($state->restrictedVars[$left->name]) && $rightRigid) {
                $rename = friendlyTypeVarNames([$left, $right]);
                throw typeFail(
                    $state,
                    'the pattern binding\'s type would have to be the rigid type variable `'
                        . typeToString($right, $rename)
                        . '`; give the binding a signature',
                    $at,
                    'unify',
                );
            }
            if (isset($state->restrictedVars[$left->name]) && ! isset($state->restrictedVars[$right->name])) {
                unify($state, $right, $left, $at);

                return;
            }
            if (isset($state->restrictedVars[$left->name], $state->restrictedVars[$right->name])) {
                if (\strnatcmp($left->name, $right->name) < 0) {
                    unify($state, $right, $left, $at);

                    return;
                }
            }
        } elseif (isset($state->rigidVars[$left->name])) {
            throw typeFail($state, formatUnifyError($state, $left, $right), $at, 'unify');
        }
        occurs($state, $left->name, $right, $at);
        $state->subst[$left->name] = $right;
        resolveDeferredPatternsForVar($state, $left->name);

        return;
    }

    if ($right instanceof TVar) {
        unify($state, $right, $left, $at);

        return;
    }

    $left = normalizeType($state, $left, reduceFamilies: false);
    $right = normalizeType($state, $right, reduceFamilies: false);

    if ($left instanceof TCon) {
        $reduced = reduceTypeFamily($state, $left);
        if ($reduced !== null && typeToString($reduced) !== typeToString($left)) {
            unify($state, $reduced, $right, $at);

            return;
        }
    }

    if ($right instanceof TCon) {
        $reduced = reduceTypeFamily($state, $right);
        if ($reduced !== null && typeToString($reduced) !== typeToString($right)) {
            unify($state, $left, $reduced, $at);

            return;
        }
    }

    if ($left instanceof TCon && typeIsAssociatedFamily($state, $left)) {
        $reduced = reduceAssociatedFamily($state, $left);
        if ($reduced !== null) {
            unify($state, $reduced, $right, $at);

            return;
        }
    }

    if ($right instanceof TCon && typeIsAssociatedFamily($state, $right)) {
        $reduced = reduceAssociatedFamily($state, $right);
        if ($reduced !== null) {
            unify($state, $left, $reduced, $at);

            return;
        }
    }

    if ($left instanceof TCon && $right instanceof TCon
        && $left->name === $right->name
        && typeIsAssociatedFamily($state, $left)
    ) {
        if (\count($left->args) !== \count($right->args)) {
            throw typeFail($state, 'type arity mismatch on `' . $left->name . '`', $at);
        }

        $headArgs = \count($state->associatedFamilies[$left->name]['params']);
        for ($i = 0; $i < \count($left->args); ++$i) {
            unify($state, $left->args[$i], $right->args[$i], $at);
        }

        return;
    }

    if (samePrimitiveType($left, $right)) {
        return;
    }

    if ($left instanceof TUnit && $right instanceof TUnit) {
        return;
    }

    if ($left instanceof TPromoted || $right instanceof TPromoted) {
        if (
            $left instanceof TPromoted
            && $right instanceof TPromoted
            && $left->name === $right->name
            && \count($left->args) === \count($right->args)
        ) {
            foreach ($left->args as $i => $arg) {
                unify($state, $arg, $right->args[$i], $at);
            }

            return;
        }

        $promoted = $left instanceof TPromoted ? $left : $right;
        $other = $left instanceof TPromoted ? $right : $left;
        if ($promoted->args === [] && $other instanceof TCon && $other->args === [] && $promoted->name === $other->name) {
            return;
        }

        throw typeFail($state, formatUnifyError($state, $left, $right), $at, 'unify');
    }

    if ($left instanceof TStringLit || $right instanceof TStringLit) {
        if ($left instanceof TStringLit && $right instanceof TStringLit && $left->value === $right->value) {
            return;
        }

        throw typeFail($state, formatUnifyError($state, $left, $right), $at, 'unify');
    }

    if ($left instanceof TCharLit || $right instanceof TCharLit) {
        if ($left instanceof TCharLit && $right instanceof TCharLit && $left->value === $right->value) {
            return;
        }

        throw typeFail($state, formatUnifyError($state, $left, $right), $at, 'unify');
    }

    if ($left instanceof TNatLit || $right instanceof TNatLit) {
        if ($left instanceof TNatLit && $right instanceof TNatLit && $left->digits === $right->digits) {
            return;
        }

        throw typeFail($state, formatUnifyError($state, $left, $right), $at, 'unify');
    }

    if ($left instanceof TVarApp || $right instanceof TVarApp) {
        if ($left instanceof TVarApp) {
            unifyVarApp($state, $left, $right, $at);
        } else {
            unifyVarApp($state, $right, $left, $at);
        }

        return;
    }

    if (! $left instanceof TCon || ! $right instanceof TCon) {
        if ($left instanceof TArrow && $right instanceof TArrow) {
            unify($state, $left->to, $right->to, $at);
            unify($state, $left->from, $right->from, $at);

            return;
        }

        throw typeFail($state, formatUnifyError($state, $left, $right), $at, 'unify');
    }

    if ($left->name === $right->name && typeConModulesMatch($left, $right)) {
        if (\count($left->args) !== \count($right->args)) {
            throw typeFail($state, 'type arity mismatch on `' . $left->name . '`', $at);
        }
        foreach ($left->args as $i => $arg) {
            unify($state, $arg, $right->args[$i], $at);
        }

        return;
    }

    throw typeFail($state, formatUnifyError($state, $left, $right), $at, 'unify');
}

/**
 * Unify a variable-headed application (`f a`) with another type.
 *
 * The head is a type variable, so it can be bound to whatever the other side
 * names; the arguments then have to match positionally. Two applied variables
 * bind their heads to one another.
 */
function unifyVarApp(TypeCheckState $state, TVarApp $app, Type $other, ?Ast\AstNode $at): void
{
    if ($other instanceof TVarApp) {
        if (\count($app->args) === \count($other->args)) {
            unify($state, new TVar($app->name), new TVar($other->name), $at);
            foreach ($app->args as $i => $arg) {
                unify($state, $arg, $other->args[$i], $at);
            }

            return;
        }

        if (\count($app->args) < \count($other->args)) {
            unifyHktSplitVarHead($state, $app, $other, $at);

            return;
        }

        // The mirrored case: the left application is the longer one, so the
        // right side's head takes the left side's leading arguments and the
        // remaining arguments pair off (`f a b c` against `g x y` binds
        // `g := f a`). Without it the same pair unifies when written the other
        // way round, so the split is a property of the applications and not of
        // the order the checker happened to build them in.
        unifyHktSplitVarHead($state, $other, $app, $at);
        return;
    }

    if ($other instanceof TArrow) {
        if (\count($app->args) === 2) {
            unify($state, new TVar($app->name), new TCon('->'), $at);
            unify($state, $app->args[0], $other->from, $at);
            unify($state, $app->args[1], $other->to, $at);

            return;
        }

        if (\count($app->args) === 1) {
            unify($state, new TVar($app->name), new TCon('->', [$other->from]), $at);
            unify($state, $app->args[0], $other->to, $at);

            return;
        }

        throw typeFail($state, formatUnifyError($state, $app, $other), $at, 'unify');
    }

    if ($other instanceof TCon) {
        if (\count($app->args) === \count($other->args)) {
            unify($state, new TVar($app->name), new TCon($other->name, [], $other->module), $at);
            foreach ($app->args as $i => $arg) {
                unify($state, $arg, $other->args[$i], $at);
            }

            return;
        }

        if (\count($app->args) < \count($other->args)) {
            unifyHktPartialApp($state, $app, $other, $at);

            return;
        }
    }

    throw typeFail($state, formatUnifyError($state, $app, $other), $at, 'unify');
}

/**
 * Unify `f a1 … ak` with `g x1 … xm` (m > k) by splitting the longer application:
 * `f := g x1 … x(m-k)`, then the arguments pair up positionally.
 *
 * This is how a class method at a polymorphic head gets its type: `map f` seen
 * at `p a b` uses the given `Functor (p a)`, so the method's own `f` becomes the
 * partial application `p a` rather than a fresh constructor of its own.
 */
function unifyHktSplitVarHead(TypeCheckState $state, TVarApp $app, TVarApp $other, ?Ast\AstNode $at): void
{
    if (isset($state->rigidVars[$app->name])) {
        throw typeFail($state, formatUnifyError($state, $app, $other), $at, 'unify');
    }

    $split = \count($other->args) - \count($app->args);
    $prefix = \array_slice($other->args, 0, $split);
    $suffix = \array_slice($other->args, $split);

    unify($state, new TVar($app->name), new TVarApp($other->name, $prefix), $at);
    foreach ($app->args as $i => $arg) {
        unify($state, $arg, $suffix[$i], $at);
    }
}

/**
 * Unify HKT variable application `f a1 … ak` with concrete `C x1 … xm` (m > k):
 * bind `f := C x1 … x(m-k)` and unify each `ai` with `x(m-k+i)`.
 */
function unifyHktPartialApp(
    TypeCheckState $state,
    TVarApp $hktApp,
    TCon $concrete,
    ?Ast\AstNode $at,
): void {
    $k = \count($hktApp->args);
    $m = \count($concrete->args);
    $partialArgs = \array_slice($concrete->args, 0, $m - $k);
    unify($state, new TVar($hktApp->name), new TCon($concrete->name, $partialArgs, $concrete->module), $at);
    for ($i = 0; $i < $k; ++$i) {
        unify($state, $hktApp->args[$i], $concrete->args[$m - $k + $i], $at);
    }
}

function formatUnifyError(TypeCheckState $state, Type $left, Type $right): string
{
    if (isset($state->unifyMessage) && \is_callable($state->unifyMessage)) {
        return ($state->unifyMessage)($left, $right);
    }

    $rename = friendlyTypeVarNames([$left, $right]);
    $leftText = typeToString($left, $rename);
    $rightText = typeToString($right, $rename);

    if ($leftText === $rightText) {
        $rename += disambiguatingSkolemNames([$left, $right]);
        $leftText = typeToString($left, $rename);
        $rightText = typeToString($right, $rename);
    }

    return 'could not unify `' . $leftText . '` with `' . $rightText . '`';
}

/**
 * Display names for the rigid variables in `$types`, numbered so two that share
 * a base spelling are told apart.
 *
 * @param list<Type> $types
 * @return array<string, string> full variable name => display name
 */
function disambiguatingSkolemNames(array $types): array
{
    $names = [];
    $counts = [];
    $collect = function (Type $type) use (&$collect, &$names, &$counts): void {
        if (($type instanceof TVar || $type instanceof TVarApp)
            && \preg_match('/\$sk\d+$/', $type->name) === 1
            && ! isset($names[$type->name])
        ) {
            $base = skolemTypeVarBase($type->name);
            $counts[$base] = ($counts[$base] ?? 0) + 1;
            $names[$type->name] = $base . $counts[$base];
        }

        foreach (typeChildren($type) as $child) {
            $collect($child);
        }
    };
    foreach ($types as $type) {
        $collect($type);
    }

    return $names;
}

/**
 * Build a rename map turning compiler-generated fresh type variables (t0, t1, …)
 * into readable letters (a, b, c, …) while leaving user-written names untouched.
 *
 * @param list<Type> $types @return array<string, string>
 */
function friendlyTypeVarNames(array $types): array
{
    $userVars = [];
    $freshOrder = [];

    $collect = function (Type $type) use (&$collect, &$userVars, &$freshOrder): void {
        if ($type instanceof TVar) {
            if (\preg_match('/^t\d+$/', $type->name) !== 1) {
                $userVars[skolemTypeVarBase($type->name)] = true;
            } elseif (! \in_array($type->name, $freshOrder, true)) {
                $freshOrder[] = $type->name;
            }

            return;
        }

        if ($type instanceof TVarApp) {
            if (\preg_match('/^t\d+$/', $type->name) !== 1) {
                $userVars[skolemTypeVarBase($type->name)] = true;
            } elseif (! \in_array($type->name, $freshOrder, true)) {
                $freshOrder[] = $type->name;
            }
            foreach ($type->args as $arg) {
                $collect($arg);
            }

            return;
        }

        if ($type instanceof TCon) {
            foreach ($type->args as $arg) {
                $collect($arg);
            }

            return;
        }

        if ($type instanceof TArrow) {
            $collect($type->from);
            $collect($type->to);
        }
    };

    foreach ($types as $type) {
        $collect($type);
    }

    $rename = [];
    $next = 0;
    foreach ($freshOrder as $fresh) {
        do {
            $letter = typeVarLetter($next++);
        } while (isset($userVars[$letter]));
        $rename[$fresh] = $letter;
    }

    return $rename;
}

function typeVarLetter(int $index): string
{
    $letter = \chr(97 + ($index % 26));
    $suffix = \intdiv($index, 26);

    return $suffix === 0 ? $letter : $letter . $suffix;
}

/**
 * Apply the current substitution to a type.
 *
 * `$ignore` names variables that belong to a surrounding quantifier (a scheme's
 * `bound` variables). A collision between a bound spelling and an unrelated
 * fresh variable in the substitution must not rewrite the bound occurrence.
 *
 * @param array<string, true> $ignore
 */
function prune(TypeCheckState $state, Type $type, array $ignore = []): Type
{
    if ($type instanceof TVar) {
        if (isset($ignore[$type->name])) {
            return $type;
        }
        if (isset($state->gadtEqualities[$type->name])) {
            return prune($state, $state->gadtEqualities[$type->name], $ignore);
        }
    }

    if ($type instanceof TVarApp) {
        if (! isset($ignore[$type->name]) && isset($state->gadtEqualities[$type->name])) {
            return prune($state, applyArgsToHead(
                $state->gadtEqualities[$type->name],
                \array_map(static fn (Type $arg): Type => prune($state, $arg, $ignore), $type->args),
            ), $ignore);
        }
    }

    if ($state->subst === [] && $state->gadtEqualities === [] && (
        $type instanceof TVar
        || $type instanceof TVarApp
        || $type instanceof TCon
        || $type instanceof TArrow
        || $type instanceof TPromoted
    )) {
        return $type;
    }

    if ($type instanceof TVar) {
        if (isset($ignore[$type->name]) || ! isset($state->subst[$type->name])) {
            return $type;
        }

        $resolved = prune($state, $state->subst[$type->name], $ignore);
        $state->subst[$type->name] = $resolved;

        return $resolved;
    }

    if ($type instanceof TVarApp) {
        $args = [];
        $changed = false;
        foreach ($type->args as $arg) {
            $pruned = prune($state, $arg, $ignore);
            $args[] = $pruned;
            if ($pruned !== $arg) {
                $changed = true;
            }
        }

        if (! isset($ignore[$type->name]) && isset($state->subst[$type->name])) {
            return applyArgsToHead(prune($state, $state->subst[$type->name], $ignore), $args);
        }

        return $changed ? new TVarApp($type->name, $args) : $type;
    }

    if ($type instanceof TArrow) {
        $from = prune($state, $type->from, $ignore);
        $to = prune($state, $type->to, $ignore);

        return $from === $type->from && $to === $type->to ? $type : new TArrow($from, $to);
    }

    if ($type instanceof TCon || $type instanceof TPromoted) {
        if ($type->args === []) {
            return $type;
        }

        $args = [];
        $changed = false;
        foreach ($type->args as $arg) {
            $pruned = prune($state, $arg, $ignore);
            $args[] = $pruned;
            if ($pruned !== $arg) {
                $changed = true;
            }
        }

        if (! $changed) {
            return $type;
        }

        return $type instanceof TCon
            ? new TCon($type->name, $args, $type->module)
            : new TPromoted($type->name, $args);
    }

    return mapTypeChildren($type, static fn (Type $child): Type => prune($state, $child, $ignore));
}

/**
 * Publish a term's checked type: the internal type is the authority a consumer
 * reads, and the surface node is only its projection for tooling.
 *
 * Every place the checker settles a node's type goes through here, so the two
 * halves cannot disagree and no reader has to convert one back into the other.
 */
function publishInferredType(TypeCheckState $state, Ast\AstNode $node, Type $type): void
{
    $pruned = prune($state, $type);
    $node->inferredInternalType = $pruned;
    $node->inferredType = internalTypeToAstNode($pruned);
}

/**
 * Hand a node the type another node publishes, both halves together.
 *
 * A rewrite that substitutes one elaborated node for another — an intrinsic
 * wrapper, an evidence application, a desugared literal — carries the source
 * node's type across, so the term the caller holds keeps the fact its source
 * had.
 */
function copyInferredType(Ast\AstNode $to, Ast\AstNode $from): void
{
    $to->inferredInternalType = $from->inferredInternalType;
    $to->inferredType = $from->inferredType;
}

/**
 * Rewrite inferredType annotations after the body's unifications are complete,
 * so HKT heads like `t0 Handle` become `IO Handle` for later IO-boundary checks.
 */
function zonkInferredTypesInExpr(TypeCheckState $state, Ast\AstNode $expr): void
{
    if ($expr->inferredInternalType !== null) {
        $expr->inferredInternalType = prune($state, $expr->inferredInternalType);
        $expr->inferredType = internalTypeToAstNode($expr->inferredInternalType);
    }

    match ($expr::class) {
        Ast\Apply::class => (static function () use ($state, $expr): void {
            zonkInferredTypesInExpr($state, $expr->function);
            zonkInferredTypesInExpr($state, $expr->argument);
        })(),
        Ast\Infix::class => (static function () use ($state, $expr): void {
            zonkInferredTypesInExpr($state, $expr->left);
            zonkInferredTypesInExpr($state, $expr->right);
        })(),
        Ast\Lambda::class => (static function () use ($state, $expr): void {
            foreach ($expr->params as $param) {
                zonkInferredTypesInPattern($state, $param->pattern);
            }
            zonkInferredTypesInExpr($state, $expr->body);
        })(),
        Ast\LetExpr::class => (static function () use ($state, $expr): void {
            foreach ($expr->bindings as $binding) {
                zonkInferredTypesInPattern($state, $binding->pattern);
                zonkInferredTypesInExpr($state, $binding->value);
            }
            zonkInferredTypesInExpr($state, $expr->body);
        })(),
        Ast\Where::class => (static function () use ($state, $expr): void {
            foreach ($expr->bindings as $binding) {
                zonkInferredTypesInPattern($state, $binding->pattern);
                zonkInferredTypesInExpr($state, $binding->value);
            }
            zonkInferredTypesInExpr($state, $expr->expr);
        })(),
        Ast\CaseExpr::class => (static function () use ($state, $expr): void {
            zonkInferredTypesInExpr($state, $expr->scrutinee);
            foreach ($expr->alts as $alt) {
                zonkInferredTypesInPattern($state, $alt->pattern);
                zonkInferredTypesInExpr($state, $alt->body);
            }
        })(),
        Ast\DoExpr::class => (static function () use ($state, $expr): void {
            if ($expr->desugared !== null) {
                zonkInferredTypesInExpr($state, $expr->desugared);
            }
            foreach ($expr->stmts as $stmt) {
                if ($stmt instanceof Ast\DoBind || $stmt instanceof Ast\DoExprStmt) {
                    zonkInferredTypesInPattern($state, $stmt->pattern ?? null);
                    zonkInferredTypesInExpr($state, $stmt->expr);
                }
                if ($stmt instanceof Ast\DoLet) {
                    foreach ($stmt->bindings as $binding) {
                        zonkInferredTypesInPattern($state, $binding->pattern ?? null);
                        zonkInferredTypesInExpr($state, $binding->expr);
                    }
                }
            }
        })(),
        Ast\GuardsExpr::class => (static function () use ($state, $expr): void {
            foreach ($expr->clauses as $clause) {
                zonkInferredTypesInExpr($state, $clause->guard);
                zonkInferredTypesInExpr($state, $clause->body);
            }
        })(),
        Ast\TypeAsc::class => zonkInferredTypesInExpr($state, $expr->expr),
        Ast\IntrinsicCall::class => (static function () use ($state, $expr): void {
            foreach ($expr->args as $arg) {
                zonkInferredTypesInExpr($state, $arg);
            }
        })(),
        Ast\Tuple::class, Ast\ListLit::class => (static function () use ($state, $expr): void {
            foreach ($expr->elements as $element) {
                zonkInferredTypesInExpr($state, $element);
            }
        })(),
        Ast\RecordCon::class => (static function () use ($state, $expr): void {
            foreach ($expr->fields as $field) {
                zonkInferredTypesInExpr($state, $field->expr);
            }
        })(),
        Ast\RecordUpdate::class => (static function () use ($state, $expr): void {
            zonkInferredTypesInExpr($state, $expr->object);
            foreach ($expr->fields as $field) {
                zonkInferredTypesInExpr($state, $field->expr);
            }
        })(),
        Ast\FieldAccess::class => zonkInferredTypesInExpr($state, $expr->object),
        Ast\ConstructorRef::class,
        Ast\Variable::class,
        Ast\OperatorRef::class,
        Ast\QualifiedRef::class => null,
        default => null,
    };
}

/**
 * Re-snapshot inferred types on pattern binders after unification finished.
 *
 * bindPattern records each PatVar's type while checking, before later
 * unifications (of the function body, of sibling patterns, of the result)
 * resolve the fresh variables. Without this pass, hover/inlay show stale
 * internal variable names (e.g. `t71`) instead of the final type.
 */
function zonkInferredTypesInPattern(TypeCheckState $state, ?Ast\AstNode $pattern): void
{
    if ($pattern === null || ! \is_object($pattern) || $pattern instanceof Ast\TypeNode) {
        return;
    }
    if ($pattern->inferredInternalType !== null) {
        $pattern->inferredInternalType = prune($state, $pattern->inferredInternalType);
        $pattern->inferredType = internalTypeToAstNode($pattern->inferredInternalType);
    }

    match ($pattern::class) {
        Ast\PatCon::class => (static function () use ($state, $pattern): void {
            foreach ($pattern->args as $arg) {
                if ($arg instanceof Ast\AstNode) {
                    zonkInferredTypesInPattern($state, $arg);
                }
            }
        })(),
        Ast\PatTuple::class => (static function () use ($state, $pattern): void {
            foreach ($pattern->elements as $el) {
                zonkInferredTypesInPattern($state, $el);
            }
        })(),
        Ast\PatCons::class => (static function () use ($state, $pattern): void {
            zonkInferredTypesInPattern($state, $pattern->head);
            zonkInferredTypesInPattern($state, $pattern->tail);
        })(),
        Ast\PatRecord::class => (static function () use ($state, $pattern): void {
            foreach ($pattern->fields as $field) {
                zonkInferredTypesInPattern($state, $field->pattern);
            }
        })(),
        Ast\PatAs::class => zonkInferredTypesInPattern($state, $pattern->pattern),
        Ast\PatView::class => zonkInferredTypesInPattern($state, $pattern->pattern),
        default => null,
    };
}

/**
 * Refuse a type that contains its own variable.
 *
 * A name the type binds is not the variable being checked: `forall t0. t0 -> t0`
 * mentions `t0` only where it is bound, so substituting `t0` cannot make it
 * recursive. The traversal therefore drops the binders of each quantifier it
 * enters, exactly as {@see typeVars} does.
 *
 * @param array<string, true> $bound
 */
function occurs(TypeCheckState $state, string $var, Type $type, ?Ast\AstNode $at = null, array $bound = []): void
{
    $type = prune($state, $type);

    if ($type instanceof TForall) {
        if (isset($bound[$var])) {
            return;
        }
        foreach ($type->binders as $binder) {
            $bound[$binder->name] = true;
        }
    }

    if (($type instanceof TVar || $type instanceof TVarApp) && $type->name === $var && ! isset($bound[$var])) {
        $rename = friendlyTypeVarNames([$type]);
        $shown = $rename[$var] ?? skolemTypeVarBase($var);

        throw typeFail($state, "infinite type: `{$shown}` occurs in itself", $at);
    }

    foreach (typeChildren($type) as $child) {
        occurs($state, $var, $child, $at, $bound);
    }
}

/**
 * What the kernel's type constructors *are*: the machine representation of each
 * MagicHash id, keyed by the ids the kernel declares
 * ({@see IntrinsicRegistry\allPrimitiveTypeTable}).
 *
 * An id whose representation is a constructor the library declares (`Integer#`,
 * `List#`, `IO#`, `Natural#`, `SomeException#`) names it through
 * {@see primitiveTypeCon}, so the constructor's spelling comes from the one
 * canonical-name table rather than being repeated here.
 *
 * @return Type|null null for a name that is not one of the kernel's constructors
 */
function primitiveTypeRepresentation(string $magicHashId): ?Type
{
    return match ($magicHashId) {
        'String#' => new TStr(),
        'Bytes#' => new TBytes(),
        'Int#' => new TInt(),
        'Char#' => new TChar(),
        'Word#' => new TWord(),
        'Word8#' => new TWord8(),
        'Word16#' => new TWord16(),
        'Word32#' => new TWord32(),
        'Word64#' => new TWord64(),
        'Int8#' => new TInt8(),
        'Int16#' => new TInt16(),
        'Int32#' => new TInt32(),
        'Int64#' => new TInt64(),
        'Double#' => new TDouble(),
        'Integer#' => primitiveTypeCon('Integer#'),
        'Natural#' => primitiveTypeCon('Natural#'),
        'List#' => primitiveTypeCon('List#'),
        'IO#' => primitiveTypeCon('IO#'),
        'IOArray#' => primitiveTypeCon('IOArray#'),
        'IORef#' => primitiveTypeCon('IORef#'),
        'Weak#' => primitiveTypeCon('Weak#'),
        'StableName#' => primitiveTypeCon('StableName#'),
        'ST#' => primitiveTypeCon('ST#'),
        'STRef#' => primitiveTypeCon('STRef#'),
        'STArray#' => primitiveTypeCon('STArray#'),
        'Array#' => primitiveTypeCon('Array#'),
        'RealWorld#' => primitiveTypeCon('RealWorld#'),
        'SomeException#' => primitiveTypeCon('SomeException#'),
        default => null,
    };
}

/** The type constructor an id canonically names: the library's spelling of it. */
function primitiveTypeCon(string $magicHashId): TCon
{
    return new TCon(Kinds\canonicalTypeConName($magicHashId));
}

/**
 * Resolve a kernel type's declared id (`Int#`) or canonical name (`Int`,
 * `ByteString`, `List`) to its representation.
 *
 * Names are derived via {@see Kinds\canonicalTypeConName}; unknown names
 * have no representation.
 */
function primitiveTypeRepresentationOf(string $name): ?Type
{
    $id = primitiveTypeIdOf($name);

    return $id === null ? null : primitiveTypeRepresentation($id);
}

/**
 * Resolve a canonical type name (`Int`, `ByteString`) or kernel id (`Int#`)
 * to its declared id.
 *
 * The reverse lookup is built from declared kernel ids, avoiding a separate
 * table of Moggi names.
 */
function primitiveTypeIdOf(string $name): ?string
{
    static $ids = null;
    if ($ids === null) {
        $ids = [];
        foreach (\array_keys(IntrinsicRegistry\allPrimitiveTypeTable()) as $id) {
            $ids[Kinds\canonicalTypeConName($id)] = $id;
        }
    }

    return $ids[$name] ?? (IntrinsicRegistry\isMagicHashName($name) ? $name : null);
}

/**
 * The primitive type a zero-argument constructor names, or the type itself when
 * it is not one of the machine primitives.
 *
 * A type that has been through the AST and back arrives as the constructor the
 * type printer writes (`TCon('Int')`), where inference uses the primitive
 * (`TInt`). The two spell the same type, so code that inspects a type for a
 * machine representation has to see both alike.
 */
function canonicalPrimitiveType(Type $type): Type
{
    if (! $type instanceof TCon || $type->args !== []) {
        return $type;
    }

    return primitiveTypeRepresentationOf($type->name) ?? $type;
}

/**
 * A whole type with every zero-argument primitive constructor written as the
 * primitive it names, at any depth.
 *
 * {@see canonicalPrimitiveType} rewrites one node, which is enough where a
 * single position is inspected. A comparison that has to see two spellings of
 * the same type alike -- a facade's declared signature against its
 * implementation's inferred one, where one side spells `Int` and the other
 * already carries `TInt` -- needs the tree rewritten first.
 */
function canonicalizePrimitiveTypes(Type $type): Type
{
    return match ($type::class) {
        TArrow::class => new TArrow(
            canonicalizePrimitiveTypes($type->from),
            canonicalizePrimitiveTypes($type->to),
        ),
        TCon::class => $type->args === []
            ? canonicalPrimitiveType($type)
            : new TCon($type->name, \array_map(canonicalizePrimitiveTypes(...), $type->args), $type->module),
        TVarApp::class => new TVarApp(
            $type->name,
            \array_map(canonicalizePrimitiveTypes(...), $type->args),
        ),
        TPromoted::class => new TPromoted(
            $type->name,
            \array_map(canonicalizePrimitiveTypes(...), $type->args),
        ),
        default => $type,
    };
}

function samePrimitiveType(Type $left, Type $right): bool
{
    $normalize = static function (Type $type): ?string {
        return match ($type::class) {
            TInt::class => 'Int',
            TStr::class => 'String',
            TChar::class => 'Char',
            TWord::class => 'Word',
            TWord8::class => 'Word8',
            TWord16::class => 'Word16',
            TWord32::class => 'Word32',
            TWord64::class => 'Word64',
            TInt8::class => 'Int8',
            TInt16::class => 'Int16',
            TInt32::class => 'Int32',
            TInt64::class => 'Int64',
            TBytes::class => 'ByteString',
            TDouble::class => 'Double',
            TCon::class => \count($type->args) === 0 ? $type->name : null,
            default => null,
        };
    };

    $leftName = $normalize($left);
    $rightName = $normalize($right);

    return $leftName !== null && $leftName === $rightName;
}

/**
 * A type in an operand position where only an arrow needs parentheses — an
 * arrow's domain or a tuple element (`(a -> b) -> c`, `(a -> b, c)`), because
 * application already binds tighter than `->` and `,`.
 *
 * @param array<string, string> $rename
 */
function typeToStringDomain(Type $type, array $rename = []): string
{
    if ($type instanceof TForall) {
        return '(' . typeToString($type, $rename) . ')';
    }

    $text = typeToString($type, $rename);

    return $type instanceof TArrow ? '(' . $text . ')' : $text;
}

/**
 * A type as a class argument: an applied or arrow type is parenthesized, an atomic one is not.
 *
 * @param array<string, string> $rename
 */
function typeToStringArgument(Type $type, array $rename = []): string
{
    if ($type instanceof TForall) {
        return '(' . typeToString($type, $rename) . ')';
    }

    $text = typeToString($type, $rename);
    $atomic = match ($type::class) {
        TInt::class, TStr::class, TChar::class, TWord::class, TWord8::class, TWord16::class,
        TWord32::class, TWord64::class, TInt8::class, TInt16::class, TInt32::class, TInt64::class,
        TBytes::class, TDouble::class, TUnit::class, TVar::class, TStringLit::class, TCharLit::class,
        TNatLit::class => true,
        TCon::class => $type->name === 'List' ? \count($type->args) === 1 : $type->args === [],
        default => false,
    };

    return $atomic ? $text : '(' . $text . ')';
}

/**
 * A type-level character literal as source writes it, e.g. `'a'`.
 *
 * The printable ASCII scalars show themselves; the escapes and everything
 * outside that range are spelled numerically, so a message never carries an
 * invisible character.
 */
function typeCharLiteral(int $value): string
{
    return match ($value) {
        0x27 => "'\\''",
        0x5c => "'\\\\'",
        0x0a => "'\\n'",
        0x09 => "'\\t'",
        0x0d => "'\\r'",
        default => $value >= 0x20 && $value < 0x7f
            ? "'" . \chr($value) . "'"
            : "'\\x{" . \strtoupper(\dechex($value)) . "}'",
    };
}

/** @param array<string, string> $rename */
function typeToString(Type $type, array $rename = []): string
{
    if (isDictArgConstraint($type)) {
        return '(' . dictArgConstraintText($type) . ') => ' . typeToString(dictArgBody($type), $rename);
    }

    return match ($type::class) {
        TInt::class => 'Int',
        TStr::class => 'String',
        TChar::class => 'Char',
        TWord::class => 'Word',
        TWord8::class => 'Word8',
        TWord16::class => 'Word16',
        TWord32::class => 'Word32',
        TWord64::class => 'Word64',
        TInt8::class => 'Int8',
        TInt16::class => 'Int16',
        TInt32::class => 'Int32',
        TInt64::class => 'Int64',
        TBytes::class => 'ByteString',
        TDouble::class => 'Double',
        TUnit::class => '()',
        TVar::class => $rename[$type->name] ?? skolemTypeVarBase($type->name),
        TVarApp::class => ($rename[$type->name] ?? skolemTypeVarBase($type->name))
            . ' ' . \implode(' ', \array_map(
                static fn (Type $arg): string => typeToStringArgument($arg, $rename),
                $type->args,
            )),
        TPromoted::class => "'" . $type->name . (\count($type->args) > 0
            ? ' ' . \implode(' ', \array_map(static fn (Type $arg): string => typeToString($arg, $rename), $type->args))
            : ''),
        TStringLit::class => \json_encode($type->value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        TCharLit::class => typeCharLiteral($type->value),
        TNatLit::class => $type->digits,
        TCon::class => (static function () use ($type, $rename): string {
            if ($type->name === '->') {
                if (\count($type->args) === 2) {
                    return typeToStringDomain($type->args[0], $rename) . ' -> ' . typeToString($type->args[1], $rename);
                }

                return '(->)';
            }
            if (\str_starts_with($type->name, '__Dict_')) {
                return $type->name;
            }
            if ($type->name === 'List' && \count($type->args) === 1) {
                return '[' . typeToString($type->args[0], $rename) . ']';
            }
            if (\preg_match('/^Tuple(\d+)$/', $type->name, $tuple) === 1 && \count($type->args) === (int) $tuple[1]) {
                return '(' . \implode(', ', \array_map(
                    static fn (Type $arg): string => typeToStringDomain($arg, $rename),
                    $type->args,
                )) . ')';
            }

            return $type->name . (\count($type->args) > 0
                ? ' ' . \implode(' ', \array_map(static fn (Type $arg): string => typeToString($arg, $rename), $type->args))
                : '');
        })(),
        TForall::class => 'forall ' . \implode(' ', \array_map(
            static fn (ForallBinder $binder): string => $binder->name,
            $type->binders,
        )) . '. ' . typeToString($type->body, $rename),
        TArrow::class => typeToStringDomain($type->from, $rename) . ' -> ' . typeToString($type->to, $rename),
    };
}

/** @param array<string, Type> $subst */

/**
 * Process-wide hash-cons table for elaborated type-syntax nodes.
 *
 * @var array<string, Ast\TypeNode>
 */
function &internedTypeNodeTable(): array
{
    static $table = [];

    return $table;
}

/**
 * Drop all hash-consed nodes.
 */
function clearInternedTypeNodes(): void
{
    $table = &internedTypeNodeTable();
    $table = [];
}

function internedTypeNode(Ast\TypeNode $node): Ast\TypeNode
{
    $table = &internedTypeNodeTable();
    $key = match ($node::class) {
        Ast\TypeVar::class => 'V:' . $node->name,
        Ast\TypeCon::class => 'C:' . $node->name,
        Ast\TypePromoted::class => 'P:' . $node->name,
        Ast\TypeUnit::class => 'U',
        Ast\TypeStringLit::class => 'S:' . $node->value,
        Ast\TypeCharLit::class => 'CH:' . $node->value,
        Ast\TypeNatLit::class => 'N:' . $node->digits . ':' . ($node->negative ? '1' : '0'),
        Ast\TypeQualified::class => 'Q:' . $node->module . '::' . $node->name,
        Ast\TypeApp::class => 'A:' . \spl_object_id($node->con) . ':'
            . \implode(',', \array_map(\spl_object_id(...), $node->args)),
        Ast\TypeArrow::class => 'F:' . \spl_object_id($node->from) . ':' . \spl_object_id($node->to),
        Ast\TypeConstrained::class => 'K:'
            . \implode(',', \array_map(\spl_object_id(...), $node->constraints)) . ':'
            . \spl_object_id($node->body),
        default => null,
    };
    if ($key === null) {
        return $node;
    }
    if (! isset($table[$key])) {
        static $insertsSinceCheck = 0;
        $insertsSinceCheck++;
        if ($insertsSinceCheck % 1024 === 0 && \count($table) >= 65536) {
            $table = [];
        }
        $table[$key] = $node;
    }

    return $table[$key];
}

function internalTypeToAst(Type $type, array $subst): Ast\TypeNode
{
    if ($subst !== []) {
        $pruneState = new TypeCheckState('');
        $pruneState->subst = $subst;
        $type = prune($pruneState, $type);
    }

    return internalTypeToAstNode($type);
}

/** Convert a type whose variables are already pruned; only allocates the nodes. */
function internalTypeToAstNode(Type $type): Ast\TypeNode
{
    $node = match ($type::class) {
        TInt::class => new Ast\TypeCon('Int'),
        TStr::class => new Ast\TypeCon('String'),
        TChar::class => new Ast\TypeCon('Char'),
        TWord::class => new Ast\TypeCon('Word'),
        TWord8::class => new Ast\TypeCon('Word8'),
        TWord16::class => new Ast\TypeCon('Word16'),
        TWord32::class => new Ast\TypeCon('Word32'),
        TWord64::class => new Ast\TypeCon('Word64'),
        TInt8::class => new Ast\TypeCon('Int8'),
        TInt16::class => new Ast\TypeCon('Int16'),
        TInt32::class => new Ast\TypeCon('Int32'),
        TInt64::class => new Ast\TypeCon('Int64'),
        TBytes::class => new Ast\TypeCon('ByteString'),
        TDouble::class => new Ast\TypeCon('Double'),
        TUnit::class => new Ast\TypeUnit(),
        TVar::class => new Ast\TypeVar($type->name),
        TPromoted::class => \count($type->args) === 0
            ? new Ast\TypePromoted($type->name)
            : new Ast\TypeApp(new Ast\TypePromoted($type->name), \array_map(
                static fn (Type $arg): Ast\TypeNode => internalTypeToAstNode($arg),
                $type->args,
            )),
        TStringLit::class => new Ast\TypeStringLit($type->value),
        TCharLit::class => new Ast\TypeCharLit($type->value),
        TNatLit::class => new Ast\TypeNatLit($type->digits, false),
        TCon::class => \count($type->args) === 0
            ? new Ast\TypeCon($type->name)
            : new Ast\TypeApp(new Ast\TypeCon($type->name), \array_map(
                static fn (Type $arg): Ast\TypeNode => internalTypeToAstNode($arg),
                $type->args,
            )),
        TVarApp::class => new Ast\TypeApp(new Ast\TypeVar($type->name), \array_map(
            static fn (Type $arg): Ast\TypeNode => internalTypeToAstNode($arg),
            $type->args,
        )),
        TArrow::class => new Ast\TypeArrow(
            internalTypeToAstNode($type->from),
            internalTypeToAstNode($type->to),
        ),
        TForall::class => new Ast\TypeForall(
            \array_map(static fn (ForallBinder $binder): string => $binder->name, $type->binders),
            \array_map(static fn (): ?Ast\KindNode => null, $type->binders),
            internalTypeToAstNode($type->body),
        ),
        default => throw new \InvalidArgumentException('unknown type: ' . $type::class),
    };

    return internedTypeNode($node);
}

/**
 * Whether this type's head is a type variable rather than a type constructor.
 *
 * A bare variable (`a`) and an applied one (`f a`) are both variable heads;
 * the node decides, so nothing has to inspect a name.
 */
function typeHeadIsVariable(Type $type): bool
{
    return $type instanceof TVar || $type instanceof TVarApp;
}

function knownTypeConstructorNames(TypeCheckState $state): array
{
    $names = [
        ...\array_keys($state->data),
        ...\array_keys($state->kindEnv),
        ...\array_keys($state->declaredTypeNames),
        ...\array_keys($state->typeSynonyms),
        ...\array_keys($state->associatedFamilies),
    ];

    \sort($names);

    return \array_values(\array_unique($names));
}

/** The text of a file a diagnostic points into, read at most once per compile. */
function sourceTextForDiagnostic(string $path): ?string
{
    static $sources = [];
    if (\array_key_exists($path, $sources)) {
        return $sources[$path];
    }

    return $sources[$path] = \is_file($path) ? (\file_get_contents($path) ?: null) : null;
}

function typeFail(TypeCheckState $state, string $message, Ast\AstNode|Ast\TypeNode|null $at = null, ?string $code = null): TypeError
{
    $line = 0;
    $col = 0;
    $endCol = 0;

    $filename = $state->filename;
    $source = $state->source;

    if ($at !== null && $at->line !== 0) {
        $line = $at->line;
        $col = $at->col;
        $endCol = $at->endCol;
        $file = $at instanceof Ast\AstNode ? $at->sourceFile : null;
        if ($file !== null && $file !== $filename) {
            $filename = $file;
            $source = sourceTextForDiagnostic($filename) ?? $source;
        }
    } elseif ($state->declSpan['line'] !== 0) {
        $line = $state->declSpan['line'];
        $col = $state->declSpan['col'];
        $endCol = $state->declSpan['endCol'];
    }

    $error = new TypeError(
        $message,
        $filename,
        $source,
        $line,
        $col,
        $endCol,
    );
    $error->diagnosticCode = $code;

    return $error;
}
