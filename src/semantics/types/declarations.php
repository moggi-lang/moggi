<?php declare(strict_types=1);

namespace Moggi\Semantics\Types;


use Moggi\Semantics\Kernel;
use Moggi\Semantics\Kinds;
use Moggi\Semantics\TypeExpr\TArrow;
use Moggi\Semantics\TypeExpr\TStr;
use Moggi\Semantics\TypeExpr\TCon;
use Moggi\Semantics\TypeExpr\TForall;
use Moggi\Semantics\TypeExpr\TVar;
use Moggi\Semantics\TypeExpr\TVarApp;
use Moggi\Semantics\TypeExpr\Type;
use Moggi\Syntax\Ast;

use function Moggi\Backend\DotNet\Foreign\registerDotNetForeignType;
use function Moggi\Backend\Jvm\Foreign\registerJvmForeignType;
use function Moggi\IR\Projection\parse as projectionParse;
use function Moggi\IR\Projection\tupleArity as projectionTupleArity;
use function Moggi\Semantics\IntrinsicRegistry\isMagicHashName;
use function Moggi\Semantics\StBoundary\isTransparentPrimopWrapper;
use function Moggi\Semantics\TypeExpr\scheme;

require_once __DIR__ . '/type_core.php';
require_once __DIR__ . '/constraints.php';
require_once __DIR__ . '/infer.php';
require_once __DIR__ . '/../st_boundary.php';

/**
 * A type synonym's declaration, with its kind.
 *
 * The kind travels with the entry because a module that imports the synonym
 * cannot recompute it: `type IO = IO#` expands to the machine type `IO`, whose
 * kind is the kernel's, and the importer of `System.IO.Base` (which names only
 * the synonym) has no `IO#` of its own to ask.
 *
 * @param list<string> $params
 * @param array<string, Kinds\Kind> $bodyKinds the declared kinds of the
 *        constructors `$body` mentions; an importer of the synonym alone has no
 *        other way to learn them (`RWS r w s a = RWST r w s Identity a`)
 * @return array{params: list<string>, rhs: Ast\TypeNode, body: ?Type, kind: ?Kinds\Kind}
 */
function synonymEntry(
    Ast\TypeNode $rhs,
    array $params = [],
    ?Type $body = null,
    ?Kinds\Kind $kind = null,
    ?string $module = null,
    array $bodyKinds = [],
): array {
    return [
        'params' => $params,
        'rhs' => $rhs,
        'body' => $body,
        'kind' => $kind,
        'module' => $module,
        'bodyKinds' => $bodyKinds,
    ];
}

/**
 * The declared kinds of every type constructor a type mentions.
 *
 * A synonym's body is elaborated where it is declared, against that module's
 * kind table; the body then travels to importers that never named its
 * constructors, so the facts travel with it.
 *
 * @return array<string, Kinds\Kind>
 */
function typeConKindsOf(TypeCheckState $state, Type $type): array
{
    $kinds = [];
    $walk = function (Type $node) use (&$walk, &$kinds, $state): void {
        if ($node instanceof TCon) {
            $canonical = Kinds\canonicalTypeConName($node->name);
            $kind = $state->kindEnv[$canonical] ?? null;
            if ($kind instanceof Kinds\Kind) {
                $kinds[$node->name] = $kind;
            }
        }

        foreach (typeChildren($node) as $arg) {
            $walk($arg);
        }
    };
    $walk($type);

    return $kinds;
}

/**
 * Put an imported type synonym's kind in the kind environment.
 *
 * {@see registerTypeSynonym} records the kind where the synonym is declared;
 * this is how it reaches a module that only imports the name.
 *
 * @param array<string, mixed> $info a `typeSynonyms` entry
 * @return bool true when this call was what put the kind there
 */
function installTypeSynonymKind(TypeCheckState $state, string $name, array $info): bool
{
    // The body's constructors come along too: the importer wrote only the
    // synonym's name, so nothing else would tell it that `RWST r w s Identity a`
    // applies `RWST` five times or that `Identity` takes one argument.
    foreach ($info['bodyKinds'] ?? [] as $conName => $conKind) {
        if (! $conKind instanceof Kinds\Kind || isset($state->kindEnv[Kinds\canonicalTypeConName($conName)])) {
            continue;
        }

        Kinds\registerTypeKind($state, $conName, $conKind, \is_string($info['module'] ?? null) ? $info['module'] : null);
    }

    $kind = $info['kind'] ?? null;
    if (! $kind instanceof Kinds\Kind || isset($state->kindEnv[Kinds\canonicalTypeConName($name)])) {
        return false;
    }

    Kinds\registerTypeKind($state, $name, $kind, \is_string($info['module'] ?? null) ? $info['module'] : null);

    return true;
}

/**
 * The `__InstanceHead` marker is the synthetic type constructor that carries a
 * multi-parameter instance head (`instance Both Int Bool`). User type
 * constructors are lexed as upper-case `ConId`s, so a name starting with `_` can
 * never be spelled in source; this rejects it at registration anyway, so the
 * marker cannot be shadowed if an AST is built programmatically.
 */
function assertNotInstanceHeadMarkerName(
    TypeCheckState $state,
    string $name,
    Ast\AstNode $at,
    string $what,
): void {
    if ($name === Ast\instanceHeadMarker()) {
        throw typeFail(
            $state,
            "`{$name}` is reserved for the compiler and cannot name a {$what}",
            $at,
        );
    }
}

/**
 * True when the name in scope is a declaration from another module, not this
 * module's own — an import in the same module view that a local declaration may
 * still take over.
 *
 * A spelling denotes one declaration per module, so `Data.Monoid` may declare a
 * `First` while importing `Data.Semigroup`'s `First`. Only a second local
 * declaration, or one the current module already registered, is a duplicate.
 */
function declaresAnotherModule(TypeCheckState $state, string $name): bool
{
    $info = $state->data[$name] ?? null;
    if (! \is_array($info)) {
        return false;
    }

    $declaredIn = $info['declaringModule'] ?? null;
    $here = $state->currentModule ?? $state->module ?? null;

    return \is_string($declaredIn) && $declaredIn !== ''
        && \is_string($here) && $here !== ''
        && $declaredIn !== $here;
}

/**
 * Register a data or newtype declaration, its constructors and their kinds.
 *
 * The `paramKinds` entry keeps the kind scheme, so an importer rebuilds the
 * same poly-kinded declaration ({@see Kinds\kindFromDataInfo}). The walk over
 * the constructors reads one instantiation of that scheme instead: a
 * parameter's kind variable is then a variable of this declaration's own check,
 * and a use elsewhere cannot bind it.
 */
function registerData(TypeCheckState $state, Ast\DataDecl $decl): void
{
    assertNotInstanceHeadMarkerName($state, $decl->name, $decl, 'data type');

    if (isMagicHashName($decl->name)
        || $decl->name === Kinds\canonicalTypeConName('IO#')
        || $decl->name === Kinds\canonicalTypeConName('IOArray#')
        || $decl->name === Kinds\canonicalTypeConName('IORef#')
        || $decl->name === Kinds\canonicalTypeConName('Weak#')
        || $decl->name === Kinds\canonicalTypeConName('StableName#')
        || $decl->name === Kinds\canonicalTypeConName('ST#')
        || $decl->name === Kinds\canonicalTypeConName('STRef#')
        || $decl->name === Kinds\canonicalTypeConName('STArray#')
        || $decl->name === Kinds\canonicalTypeConName('Array#')
        || $decl->name === Kinds\canonicalTypeConName('RealWorld#')
    ) {
        if (! isTransparentPrimopWrapper($decl)) {
            throw typeFail(
                $state,
                "`{$decl->name}` is a compiler primitive and cannot be redefined",
                $decl,
            );
        }
    }

    foreach ($decl->constructors as $ctor) {
        if (isMagicHashName($ctor->name)) {
            throw typeFail(
                $state,
                "constructor `{$ctor->name}` uses the reserved `#` suffix (compiler intrinsics only)",
                $decl,
            );
        }
    }

    if (isset($state->data[$decl->name]) && ! declaresAnotherModule($state, $decl->name)) {
        throw typeFail($state, "duplicate data type `{$decl->name}`", $decl);
    }

    if (isset($state->typeSynonyms[$decl->name])) {
        throw typeFail($state, "data type `{$decl->name}` conflicts with type synonym", $decl);
    }

    $params = \array_map(static fn (Ast\DataParam $p): string => $p->name, $decl->params);
    $paramTypes = \array_map(static fn (string $p): Type => new TVar($p), $params);
    $result = new TCon($decl->name, $paramTypes, $state->currentModule ?? $state->module);

    $state->data[$decl->name] = [
        'params' => $params,
        'result' => $result,
        'constructors' => [],
        'newtype' => $decl->isNewtype,
        'decl' => $decl,
    ];

    try {
        $dataKind = Kinds\inferDataKind($state, $decl);
    } catch (\InvalidArgumentException $e) {
        throw typeFail($state, "kind error in data type `{$decl->name}`: " . $e->getMessage(), $decl);
    }
    Kinds\registerTypeKind($state, $decl->name, $dataKind);
    // The name may already hold the arity-only kind registered before any body
    // was checked, so that a use above the declaration kind-checks. The
    // inferred kind, which also names the parameter kinds, replaces it.
    $state->kindEnvByArity[Kinds\canonicalTypeConName($decl->name)][Kinds\kindArity($dataKind)] = $dataKind;
    $paramKinds = \array_combine(
        $params,
        Kinds\peelParamKinds($dataKind, \count($params)),
    ) ?: [];
    $state->data[$decl->name]['paramKinds'] = $paramKinds;

    $localParamKinds = \array_combine(
        $params,
        Kinds\peelParamKinds(Kinds\instantiateKindVars($state, $dataKind), \count($params)),
    ) ?: [];

    $kindScope = Kinds\pushKindScope($state);
    $state->varKinds = [...$state->varKinds, ...$localParamKinds];

    try {
        foreach ($decl->constructors as $ctor) {
            if (constructorNameExists($state, $ctor->name)) {
                if (! shadowImportedConstructorValue($state, $ctor->name)) {
                    throw typeFail($state, "duplicate data constructor `{$ctor->name}`", $ctor);
                }
            }

            validateConstructorFieldTypeVars($state, $ctor, $params);

            if ($ctor->isGadt()) {
                $shape = gadtConstructorShape($state, $decl, $ctor, $params);

                $state->data[$decl->name]['constructors'][$ctor->name] = $shape['entry'];
                $ctor->resolvedFieldNames = $shape['entry']['fields'];

                $state->env[$ctor->name] = scheme(
                    $shape['type'],
                    $shape['bound'],
                    $shape['context'],
                );

                continue;
            }

            $fieldTypes = [];
            $fieldNames = [];
            foreach ($ctor->fields as $field) {
                $fieldType = astType($state, $field->type);
                Kinds\assertKind(
                    $state,
                    $fieldType,
                    new Kinds\KType(),
                    $state->varKinds,
                    $field->type,
                );
                assertNoTypeErrorInFieldType($state, $fieldType, $field->type);
                $fieldTypes[] = $fieldType;
                $fieldNames[] = $field->name;
            }

            $state->data[$decl->name]['constructors'][$ctor->name] = [
                'name' => $ctor->name,
                'fields' => $fieldNames,
                'fieldTypes' => $fieldTypes,
            ];

            $ctorType = $result;
            foreach (\array_reverse($fieldTypes) as $fieldType) {
                $ctorType = new TArrow($fieldType, $ctorType);
            }

            $bound = $params;
            $state->env[$ctor->name] = scheme($ctorType, $bound);

            registerPromotedConstructor($state, $decl->name, $ctor, $fieldTypes);
        }
    } finally {
        Kinds\restoreKindScope($state, $kindScope);
    }

    dataParameterRoles($state, $decl->name);
    registerRecordFieldSelectors($state, $decl);
}

/**
 * Register `$alias` as another name for `$canonical` on `$dataName`.
 * Patterns and construction both resolve; exhaustiveness uses the canonical tag.
 */
function registerConstructorAlias(
    TypeCheckState $state,
    string $dataName,
    string $canonical,
    string $alias,
): void {
    $ctor = $state->data[$dataName]['constructors'][$canonical]
        ?? throw typeFail($state, "cannot alias unknown constructor `{$canonical}`");
    if (constructorNameExists($state, $alias)) {
        throw typeFail($state, "duplicate data constructor `{$alias}`");
    }

    $state->data[$dataName]['constructors'][$alias] = [
        'name' => $alias,
        'fields' => $ctor['fields'],
        'fieldTypes' => $ctor['fieldTypes'],
        'aliasOf' => $canonical,
    ];
    $state->env[$alias] = $state->env[$canonical];
    $state->constructorRenames[$alias] = $canonical;
}

/**
 * @param list<Type> $fieldTypes
 */
function registerPromotedConstructor(
    TypeCheckState $state,
    string $dataName,
    Ast\ConstructorDecl $ctor,
    array $fieldTypes,
): void {
    $argKinds = [];
    foreach ($ctor->fields as $i => $field) {
        $argKind = promotableFieldKind($state, $field->type);
        if ($argKind === null) {
            return;
        }
        $argKinds[] = $argKind;
    }

    $entry = ['data' => $dataName];
    if ($argKinds !== []) {
        $entry['argKinds'] = $argKinds;
    }
    $state->promoted[$ctor->name] = $entry;
}

/**
 * Kind of a constructor field when that constructor is used as a promoted type
 * constructor. Only plain datatype names (e.g. `Associativity`) promote for now.
 */
function promotableFieldKind(TypeCheckState $state, Ast\TypeNode $type): ?Kinds\Kind
{
    if (! $type instanceof Ast\TypeCon) {
        return null;
    }

    if (! isset($state->data[$type->name])) {
        return null;
    }

    return new Kinds\KCon($type->name);
}

function constructorNameExists(TypeCheckState $state, string $name): bool
{
    if (isset($state->env[$name])) {
        return true;
    }

    $here = $state->currentModule ?? $state->module ?? null;
    foreach ($state->data as $data) {
        if (! isset($data['constructors'][$name])) {
            continue;
        }
        $declaredIn = $data['declaringModule'] ?? ($data['result'] ?? null)?->module ?? null;
        if (($data['imported'] ?? false) === true
            || (\is_string($declaredIn) && \is_string($here) && $declaredIn !== '' && $declaredIn !== $here)
        ) {
            continue;
        }

        return true;
    }

    return false;
}

/**
 * Remove an imported constructor (and its imported value binding) when a local
 * data declaration uses the same constructor name. A local declaration shadows
 * imported names in the value namespace; it must not look like a duplicate of
 * the imported constructor, and metadata lookup must see the local one.
 */
function shadowImportedConstructorValue(TypeCheckState $state, string $name): bool
{
    $here = $state->currentModule ?? $state->module ?? null;
    $foundImported = false;

    foreach ($state->data as $dataName => $data) {
        if (! \is_array($data) || ! isset($data['constructors'][$name])) {
            continue;
        }
        $declaredIn = $data['declaringModule'] ?? ($data['result'] ?? null)?->module ?? null;
        $fromElsewhere = ($data['imported'] ?? false) === true
            || (\is_string($declaredIn) && \is_string($here) && $declaredIn !== '' && $declaredIn !== $here);
        if (! $fromElsewhere) {
            continue;
        }
        $foundImported = true;
        unset($state->data[$dataName]['constructors'][$name]);
        if (isset($state->moduleData[$declaredIn][$dataName]['constructors'][$name])) {
            unset($state->moduleData[$declaredIn][$dataName]['constructors'][$name]);
        }
    }

    if ($foundImported) {
        unset(
            $state->env[$name],
            $state->constructorRenames[$name],
            $state->promoted[$name],
        );
    }

    return $foundImported;
}

function validateConstructorFieldTypeVars(TypeCheckState $state, Ast\ConstructorDecl $ctor, array $params): void
{
    if ($ctor->isGadt()) {
        return;
    }

    $bound = \array_fill_keys($params, true);
    foreach ($ctor->fieldTypeAsts() as $fieldType) {
        foreach (typeAstVars($fieldType) as $name => $_) {
            if (! isset($bound[$name])) {
                throw typeFail($state, "unbound type variable `{$name}` in constructor field", $fieldType);
            }
        }
    }
}

/**
 * Refuse a `TypeError` anywhere inside a constructor's field type.
 *
 * A field's type is checked with the declaration, so GHC's validity check
 * forces `TypeError` there even when it is nested under another constructor
 * (`Maybe (TypeError …)`), and reports the message at the constructor: no
 * value of that field could ever be built, so the type itself is refused. A
 * message that is still stuck (it mentions a variable) is not reported, as in
 * GHC. The check descends through the same children the type laws visit.
 */
function assertNoTypeErrorInFieldType(TypeCheckState $state, Type $type, Ast\AstNode $at): void
{
    $type = prune($state, $type);

    if ($type instanceof TCon
        && $type->name === 'TypeError'
        && \count($type->args) === 1
        && ! isset($state->classes['TypeError'])
        && isset($state->typeSynonyms['TypeError']['family'])
    ) {
        $rendered = renderTypeErrorMessage($type->args[0]);
        if ($rendered !== null) {
            throw typeFail($state, $rendered, $at);
        }

        return;
    }

    foreach (typeChildren($type) as $child) {
        assertNoTypeErrorInFieldType($state, $child, $at);
    }
}

/**
 * Elaborate one GADT constructor signature into the shape the checker
 * registers: its runtime fields, the type it constructs, the variables it
 * quantifies and the context it depends on.
 *
 * The signature is where a GADT says something an ordinary constructor cannot:
 * the result type is written out, so `C :: Int -> T Int` reports `T Int` rather
 * than `T a` instantiated at the datatype's parameters.
 *
 * Two things follow from that and are settled here, once, rather than at every
 * use site:
 *
 *  - the variables the result does *not* mention are existential;
 *  - a context becomes one stored dictionary field per constraint, because it
 *    may mention an existential and nothing at the match site could invent that
 *    dictionary.
 *
 * @return array{
 *   entry: array<string, mixed>,
 *   type: Type,
 *   bound: list<string>,
 *   context: list<Ast\PendingConstraint>
 * }
 */
function gadtConstructorShape(
    TypeCheckState $state,
    Ast\DataDecl $decl,
    Ast\ConstructorDecl $ctor,
    array $params,
): array {
    $signatureAst = $ctor->signature;

    $explicit = [];
    while ($signatureAst instanceof Ast\TypeForall) {
        foreach ($signatureAst->binders as $binder) {
            if (isset($explicit[$binder])) {
                throw typeFail(
                    $state,
                    "constructor `{$ctor->name}` binds `{$binder}` twice in one `forall`",
                    $ctor,
                );
            }
            $explicit[$binder] = true;
        }
        $signatureAst = $signatureAst->body;
    }

    [$constraintAsts, $signatureAst] = splitTypeAst($signatureAst);
    $context = $constraintAsts === []
        ? []
        : expandConstraintsWithSuperclasses($state, parseConstraints($state, $constraintAsts, $ctor));

    $signature = astType($state, $ctor->signature);
    while ($signature instanceof TForall) {
        $signature = $signature->body;
    }

    foreach ($context as $_constraint) {
        if ($signature instanceof TArrow
            && $signature->from instanceof TCon
            && \str_starts_with($signature->from->name, '__Dict_')) {
            $signature = $signature->to;
        }
    }

    $fieldTypes = [];
    while ($signature instanceof TArrow) {
        $fieldTypes[] = $signature->from;
        $signature = $signature->to;
    }

    foreach ($fieldTypes as $fieldType) {
        assertNoTypeErrorInFieldType($state, $fieldType, $ctor);
    }

    $result = $signature;
    if (! $result instanceof TCon || $result->name !== $decl->name) {
        throw typeFail(
            $state,
            "constructor `{$ctor->name}` must return `{$decl->name}`, not "
                . typeToString($result),
            $ctor,
        );
    }
    if (\count($result->args) !== \count($params)) {
        throw typeFail(
            $state,
            "constructor `{$ctor->name}` returns `{$decl->name}` at "
                . \count($result->args) . ' argument(s); the datatype has ' . \count($params),
            $ctor,
        );
    }

    $fieldNames = [];
    foreach (\array_keys($fieldTypes) as $i) {
        $fieldNames[] = isset($ctor->fields[$i]) ? $ctor->fields[$i]->name : '';
    }

    $resultVars = typeVars($result);
    $bound = $explicit;
    foreach ($params as $param) {
        $bound[$param] = true;
    }
    foreach ($resultVars as $name => $_) {
        $bound[$name] = true;
    }

    $existential = [];
    foreach ($fieldTypes as $fieldType) {
        foreach (\array_keys(typeVars($fieldType)) as $name) {
            $bound[$name] = true;
            if (! isset($resultVars[$name])) {
                $existential[$name] = true;
            }
        }
    }
    foreach ($context as $constraint) {
        foreach ($constraint->args as $arg) {
            foreach (\array_keys(typeVars($arg)) as $name) {
                $bound[$name] = true;
                if (! isset($resultVars[$name])) {
                    $existential[$name] = true;
                }
            }
        }
    }

    $dictTypes = [];
    $dictNames = [];
    foreach ($context as $i => $constraint) {
        if (constraintIsErased($constraint)) {
            continue;
        }

        $dictTypes[] = new TCon('__Dict_' . $constraint->class, $constraint->args);
        $dictNames[] = gadtContextFieldName($i, $constraint->class);
    }

    $ctorType = $result;
    foreach (\array_reverse($fieldTypes) as $fieldType) {
        $ctorType = new TArrow($fieldType, $ctorType);
    }

    return [
        'entry' => [
            'name' => $ctor->name,
            'fields' => [...$dictNames, ...$fieldNames],
            'fieldTypes' => [...$dictTypes, ...$fieldTypes],
            'surfaceFieldNames' => $fieldNames,
            'surfaceFieldTypes' => $fieldTypes,
            'surfaceFieldCount' => \count($fieldTypes),
            'context' => $context,
            'existentials' => \array_keys($existential),
            'resultType' => $result,
            'gadt' => true,
        ],
        'type' => $ctorType,
        'bound' => \array_keys($bound),
        'context' => $context,
    ];
}

function registerPendingTypeSynonym(TypeCheckState $state, string $name): void
{
    $decl = $state->pendingTypeSynonymDecls[$name] ?? null;
    if (! $decl instanceof Ast\TypeSynonymDecl) {
        return;
    }
    if (isset($state->pendingTypeSynonymRegistering[$name])) {
        throw typeFail($state, "cyclic type synonym `{$name}`", $decl);
    }
    $state->pendingTypeSynonymRegistering[$name] = true;
    unset($state->pendingTypeSynonymDecls[$name]);
    try {
        registerTypeSynonym($state, $decl);
    } finally {
        unset($state->pendingTypeSynonymRegistering[$name]);
    }
}

function registerTypeSynonym(TypeCheckState $state, Ast\TypeSynonymDecl $decl): void
{
    if ($decl->isFamily) {
        registerTypeFamily($state, $decl);

        return;
    }

    $name = $decl->name;

    assertNotInstanceHeadMarkerName($state, $name, $decl, 'type synonym');

    if (isMagicHashName($name)) {
        throw typeFail(
            $state,
            "type synonym `{$name}` uses the reserved `#` suffix (compiler intrinsics only)",
            $decl,
        );
    }

    if (isset($state->typeSynonyms[$name])) {
        throw typeFail($state, "duplicate type synonym `{$name}`", $decl);
    }

    if (isset($state->data[$name])) {
        throw typeFail($state, "type synonym `{$name}` conflicts with data type", $decl);
    }

    if (synonymIsEqualityConstraint($state, $decl)) {
        registerEqualityConstraintSynonym($state, $decl);

        return;
    }

    $kindScope = Kinds\pushKindScope($state);
    foreach ($decl->params as $param) {
        // A synonym's parameters take the kinds its right-hand side gives them,
        // as they do in GHC: `type a <=? b = OrdCond (Compare a b) …` is
        // `k -> k -> Bool`, not `Type -> Type -> Bool`, so it compares `Nat`
        // literals too. A parameter the body never uses stays a kind variable
        // and is generalized below.
        $state->varKinds[$param] = Kinds\freshStateKindVar($state);
    }
    $body = null;
    $kind = null;

    try {
        $body = astType($state, $decl->type);

        // Infer the parameters' kinds by walking the body as written: applying
        // a constructor to them unifies their kinds with its parameter kinds,
        // which `kindOfType` on the elaborated type does not do. `type a <=? b
        // = OrdCond (Compare a b) …` is the case that matters — `Compare` ties
        // `a` and `b` to one kind, and the synonym has to keep that.
        $inference = Kinds\newKindInferCtx($state);
        foreach ($decl->params as $param) {
            $inference->varKinds[$param] = Kinds\freshKindVar($inference);
        }
        $kind = Kinds\inferKindAst($inference, $decl->type);
        $paramKinds = [];
        $shared = [];
        foreach ($decl->params as $param) {
            $paramKinds[$param] = Kinds\pruneKind($inference, $inference->varKinds[$param]);
            if ($paramKinds[$param] instanceof Kinds\KVar) {
                $key = Kinds\kindVarKey($paramKinds[$param]);
                $shared[$key] = ($shared[$key] ?? 0) + 1;
            }
        }
        foreach (\array_reverse($decl->params) as $param) {
            // A parameter the body never constrains is `Type`, as it is in GHC
            // without a kind signature. `type MVar a = MVar# a` is the case
            // that matters: `MVar#`'s canonical kind is registered under the
            // synonym's own name, so the body leaves `a` open.
            //
            // Parameters the body ties to one another keep that shared kind
            // variable instead: `type a <=? b = OrdCond (Compare a b) …` has
            // `a` and `b` at one `k`, and defaulting them to `Type` would stop
            // the family comparing `Nat` literals.
            $paramKind = $paramKinds[$param];
            if ($paramKind instanceof Kinds\KVar && $shared[Kinds\kindVarKey($paramKind)] === 1) {
                $paramKind = new Kinds\KType();
            }
            $kind = new Kinds\KArrow($paramKind, $kind);
        }
    } catch (\InvalidArgumentException $e) {
        throw typeFail($state, "kind error in type synonym `{$name}`: " . $e->getMessage(), $decl);
    } finally {
        Kinds\restoreKindScope($state, $kindScope);
    }

    Kinds\registerTypeKind($state, $name, Kinds\generalizeKindVars($kind));

    $state->typeSynonyms[$name] = synonymEntry(
        $decl->type,
        $decl->params,
        $body,
        $kind,
        $state->currentModule ?? $state->module ?? null,
        $body === null ? [] : typeConKindsOf($state, $body),
    );
}

/**
 * Whether a synonym's right-hand side is an equality constraint.
 *
 * `type IsDivisibleBy8 n = IsDiv8 n n ~ 'True` names a constraint, not a type:
 * it can appear where a class is written (`f :: IsDivisibleBy8 128 => …`) and
 * nowhere else. Elaborating the sides as a type would fail -- `~` is not an
 * ordinary type constructor -- so those synonyms are registered differently and
 * expanded by {@see parseConstraints}.
 */
function synonymIsEqualityConstraint(TypeCheckState $state, Ast\TypeSynonymDecl $decl): bool
{
    $head = $decl->type;
    while ($head instanceof Ast\TypeApp) {
        $head = $head->con;
    }

    return $head instanceof Ast\TypeCon
        && ($head->name === '~' || $head->name === '~~')
        && ! isset($state->classes[$head->name]);
}

/**
 * Register a synonym whose right-hand side is an equality constraint.
 *
 * Its parameters' kinds are inferred from the sides rather than fixed at
 * `Type`: `IsDiv8 n n ~ 'True` makes `n` a `Nat` because that is the kind
 * `IsDiv8` takes. The result kind is `Type`, the way a class's kind is in this
 * checker (a written constraint is kind-checked as a type), and the body stays
 * unelaborated -- {@see expandConstraintSynonym} substitutes the arguments into
 * the stored syntax and parses the result as the constraint it is.
 */
function registerEqualityConstraintSynonym(TypeCheckState $state, Ast\TypeSynonymDecl $decl): void
{
    $inference = Kinds\newKindInferCtx($state);

    $paramKinds = [];
    foreach ($decl->params as $param) {
        $paramKinds[$param] = Kinds\freshKindVar($inference);
        $inference->varKinds[$param] = $paramKinds[$param];
    }

    try {
        Kinds\unifyKind($inference, Kinds\inferKindAst($inference, $decl->type), new Kinds\KType());
    } catch (\InvalidArgumentException $e) {
        throw typeFail($state, "kind error in type synonym `{$decl->name}`: " . $e->getMessage(), $decl);
    }

    $kind = new Kinds\KType();
    foreach (\array_reverse($decl->params) as $param) {
        $kind = new Kinds\KArrow(Kinds\pruneKind($inference, $paramKinds[$param]), $kind);
    }
    Kinds\registerTypeKind($state, $decl->name, Kinds\generalizeKindVars($kind));

    $state->typeSynonyms[$decl->name] = [
        ...synonymEntry(
            $decl->type,
            $decl->params,
            null,
            Kinds\generalizeKindVars($kind),
            $state->currentModule ?? $state->module ?? null,
        ),
        'constraint' => true,
    ];
}

/**
 * Register a closed type family: its parameters' kinds, the kind its
 * application has, and the equations that reduce it.
 *
 * The entry lives in `typeSynonyms` because that is the table the module system
 * carries whole from the declaring module to an importer, which is what a family
 * needs: an importer must see the equations to reduce the family, not just its
 * kind. The `family` key is what tells the two apart (`typeSynonyms` entries
 * without it expand, entries with it reduce).
 *
 * An equation is kind checked against the declared parameter and result kinds,
 * so `Not 'Red = ...` in a family over `Bool` is refused where it is written
 * rather than where it is used. Either side may be a kind variable of the
 * declaration (`(l :: k)`), which every occurrence shares and every use
 * instantiates afresh.
 */
function registerTypeFamily(TypeCheckState $state, Ast\TypeSynonymDecl $decl): void
{
    $name = $decl->name;

    assertNotInstanceHeadMarkerName($state, $name, $decl, 'type family');

    if (isMagicHashName($name)) {
        throw typeFail($state, "type family `{$name}` uses the reserved `#` suffix", $decl);
    }

    if (isset($state->typeSynonyms[$name]) || isset($state->data[$name])) {
        throw typeFail($state, "duplicate type declaration `{$name}`", $decl);
    }

    $kindVars = [];
    $kindFromAst = function (Ast\KindNode $kindAst) use (&$kindFromAst, &$kindVars): Kinds\Kind {
        return match ($kindAst::class) {
            Ast\KindType::class => new Kinds\KType(),
            Ast\KindArrow::class => new Kinds\KArrow(
                $kindFromAst($kindAst->from),
                $kindFromAst($kindAst->to),
            ),
            Ast\KindCon::class => \ctype_lower($kindAst->name[0])
                ? ($kindVars[$kindAst->name] ??= new Kinds\KVar('$k$' . $kindAst->name))
                : Kinds\namedKind($kindAst->name),
            default => throw new \InvalidArgumentException('unknown kind in type family'),
        };
    };

    $paramNames = [];
    $paramKinds = [];
    foreach ($decl->familyParams as $param) {
        $paramNames[] = $param->name;
        $paramKinds[] = $param->kind instanceof Ast\KindInfer
            ? new Kinds\KVar('$k$' . $param->name)
            : $kindFromAst($param->kind);
    }
    $inference = Kinds\newKindInferCtx($state);
    $resultKind = $decl->familyResultKind === null
        ? Kinds\freshKindVar($inference)
        : $kindFromAst($decl->familyResultKind);

    $familyKind = static function (array $paramKinds, Kinds\Kind $resultKind): Kinds\Kind {
        $kind = $resultKind;
        for ($i = \count($paramKinds) - 1; $i >= 0; --$i) {
            $kind = new Kinds\KArrow($paramKinds[$i], $kind);
        }

        return $kind;
    };

    Kinds\registerTypeKind($state, $name, Kinds\generalizeKindVars($familyKind($paramKinds, $resultKind)));
    // The family's own kind was registered after this context was built, and
    // its equations may name the family (or another one this module declares).
    $inference->env = Kinds\kindEnvForState($state);

    $equations = [];
    try {
        foreach ($decl->familyEquations as $equation) {
            [$headName, $lhsArgs] = flattenFamilyEquationLhs($equation['lhs'])
                ?? throw typeFail($state, "cannot read the left-hand side of a `{$name}` equation", $equation['lhs']);
            if ($headName !== $name) {
                throw typeFail($state, "an equation of `{$name}` must start with `{$name}`", $equation['lhs']);
            }
            if (\count($lhsArgs) !== \count($paramNames)) {
                throw typeFail(
                    $state,
                    "`{$name}` takes " . \count($paramNames) . ' argument(s), but this equation writes '
                        . \count($lhsArgs),
                    $equation['lhs'],
                );
            }
            checkFamilyEquationKinds($inference, $lhsArgs, $equation['rhs'], $paramKinds, $resultKind);
            $equations[] = ['lhsArgs' => $lhsArgs, 'rhs' => $equation['rhs']];
        }
    } catch (\InvalidArgumentException $e) {
        throw typeFail($state, "kind error in type family `{$name}`: " . $e->getMessage(), $decl);
    }

    $paramKinds = \array_map(
        static fn (Kinds\Kind $kind): Kinds\Kind => Kinds\pruneKind($inference, $kind),
        $paramKinds,
    );
    $resultKind = Kinds\defaultUnresolvedKindVars(Kinds\pruneKind($inference, $resultKind));

    $kind = Kinds\generalizeKindVars($familyKind($paramKinds, $resultKind));

    Kinds\registerTypeKind($state, $name, $kind, \is_string($info['module'] ?? null) ? $info['module'] : null);
    $state->typeSynonyms[$name] = [
        'params' => $paramNames,
        'rhs' => null,
        'body' => null,
        'kind' => $kind,
        'family' => ['params' => $paramNames, 'equations' => $equations],
    ];
}

/**
 * The family name and argument patterns of an equation's left-hand side, or
 * null when it is not an application of a named type.
 *
 * @return array{0: string, 1: list<Ast\TypeNode>}|null
 */
function flattenFamilyEquationLhs(Ast\TypeNode $lhs): ?array
{
    $args = [];
    while ($lhs instanceof Ast\TypeApp) {
        for ($i = \count($lhs->args) - 1; $i >= 0; --$i) {
            $args[] = $lhs->args[$i];
        }
        $lhs = $lhs->con;
    }

    if (! $lhs instanceof Ast\TypeCon) {
        return null;
    }

    return [$lhs->name, \array_reverse($args)];
}

/**
 * Kind check one equation: an argument pattern has the kind its parameter stands
 * at, and the right-hand side has the family's result kind.
 *
 * The walk shares the declaration's inference context, so what one equation says
 * about the result kind constrains the next; the pattern variables it binds are
 * the equation's own and are restored before the next equation is read.
 *
 * @param list<Ast\TypeNode> $lhsArgs
 * @param list<Kinds\Kind> $paramKinds
 */
function checkFamilyEquationKinds(
    Kinds\KindInferCtx $ctx,
    array $lhsArgs,
    Ast\TypeNode $rhs,
    array $paramKinds,
    Kinds\Kind $resultKind,
): void {
    $savedVarKinds = $ctx->varKinds;
    try {
        $ctx->varKinds = [];
        foreach ($lhsArgs as $i => $pattern) {
            bindFamilyPatternKindVars($ctx, $pattern);
            Kinds\unifyKind($ctx, Kinds\inferKindAst($ctx, $pattern), $paramKinds[$i]);
        }
        Kinds\unifyKind($ctx, Kinds\inferKindAst($ctx, $rhs), $resultKind);
    } finally {
        $ctx->varKinds = $savedVarKinds;
    }
}

/**
 * Give every variable an equation's pattern mentions a kind variable of its own.
 *
 * A pattern variable stands for any type, so its kind is whatever the pattern's
 * position asks for — `(f a) == (g b)` compares two applications at the kind
 * their heads have, which the pattern itself is the only witness of. Binding `f`
 * to `Type` instead would make every application pattern ill kinded.
 */
function bindFamilyPatternKindVars(Kinds\KindInferCtx $ctx, Ast\TypeNode $pattern): void
{
    foreach (\array_keys(typeAstVars($pattern)) as $name) {
        $ctx->varKinds[$name] = Kinds\freshKindVar($ctx);
    }
}

/**
 * A class's dependencies as parameter positions: `m -> r` on `MonadReader r m`
 * becomes `['from' => [1], 'to' => [0]]`.
 *
 * @param list<array{name: string}> $params
 * @return list<array{from: list<int>, to: list<int>}>
 */
function resolveClassFundeps(TypeCheckState $state, array $params, Ast\ClassDecl $decl): array
{
    if ($decl->fundeps === []) {
        return [];
    }

    $position = [];
    foreach ($params as $i => $param) {
        $position[$param['name']] = $i;
    }

    $resolved = [];
    foreach ($decl->fundeps as $fundep) {
        $side = [];
        foreach (['from', 'to'] as $end) {
            $positions = [];
            foreach ($fundep[$end] as $name) {
                if (! isset($position[$name])) {
                    throw typeFail(
                        $state,
                        "functional dependency of class `{$decl->name}` names `{$name}`, "
                            . 'which is not one of its parameters',
                        $decl,
                    );
                }
                $positions[] = $position[$name];
            }
            $side[$end] = $positions;
        }
        $resolved[] = $side;
    }

    return $resolved;
}

function registerClass(TypeCheckState $state, Ast\ClassDecl $decl, string $module = ''): void
{
    $name = $decl->name;

    if (isset($state->classes[$name])) {
        throw typeFail($state, "duplicate class `{$name}`", $decl);
    }

    try {
        $inferredKinds = Kinds\inferClassParamKinds($state, $decl);
    } catch (\InvalidArgumentException $e) {
        throw typeFail($state, "kind error in class `{$name}`: " . $e->getMessage(), $decl);
    }
    $params = [];
    foreach ($decl->params as $param) {
        $params[] = [
            'name' => $param->name,
            'kind' => $param->kind,
            'resolvedKind' => $inferredKinds[$param->name],
            'polyKinded' => $param->kind instanceof Ast\KindCon
                && Kinds\isKindVariableName($param->kind->name),
        ];
    }

    $paramKinds = [];
    foreach ($params as $param) {
        $paramKinds[$param['name']] = Kinds\classParamKind($state, $param, $decl);
    }

    $fundeps = resolveClassFundeps($state, $params, $decl);

    $state->classes[$name] = [
        'params' => $params,
        'methods' => [],
        'superclasses' => $decl->superclasses,
        'fundeps' => $fundeps,
        'associatedTypes' => [],
        'minimalGroups' => $decl->minimalGroups,
        'roles' => [],
        'module' => $module,
    ];
    $state->classParamKindsCache = null;

    $kindScope = Kinds\pushKindScope($state);
    $state->varKinds = [...$state->varKinds, ...$paramKinds];

    try {
        $associatedTypes = registerClassAssociatedTypes($state, $decl, $paramKinds);

        $methods = [];
        foreach ($decl->methods as $method) {
            $methodName = $method->name;
            if (isset($methods[$methodName])) {
                throw typeFail($state, \sprintf('duplicate method `%s` in class `%s`', $methodName, $name), $decl);
            }
            assertNotGeneratedName($state, $methodName, $decl, 'method');

            [$constraintAsts, $bodyTypeAst] = splitTypeAst($method->type);
            $methodUserConstraints = $constraintAsts !== []
                ? parseConstraints($state, $constraintAsts, $decl)
                : [];
            applyConstraintVarKinds($state, $methodUserConstraints);
            $methodType = astType($state, $bodyTypeAst);
            Kinds\assertKind($state, $methodType, new Kinds\KType(), $state->varKinds, $method->type);
            if ($methodUserConstraints !== []) {
                $methodType = wrapDictionaryConstraints($methodType, $methodUserConstraints);
            }

            $constraintArgTypes = [];
            foreach ($methodUserConstraints as $constraint) {
                foreach ($constraint->args as $argument) {
                    $constraintArgTypes[] = $argument;
                }
            }

            // `default name :: type` (DefaultSignatures) is parsed and kept on
            // the declaration, but the body of an inherited default is checked
            // against the method's own signature: the constraints the body
            // needs surface there and are solved at the instance site. The
            // written default signature is therefore not resolved here (it may
            // name a class the module declares further down, as QuickCheck's
            // `CoArbitrary` does with `GCoArbitrary`).
            $methods[$methodName] = [
                'type' => $methodType,
                'userConstraints' => $methodUserConstraints,
                'kinds' => Kinds\declarationParameterKinds($state, $methodType, $constraintArgTypes),
                'defaultParams' => $method->params,
                'defaultBody' => $method->body,
                'line' => $method->body?->line ?? 0,
                'col' => $method->body?->col ?? 0,
                'endCol' => $method->body?->endCol ?? 0,
            ];
            $owner = $state->classMethodOwners[$methodName] ?? null;
            if ($owner !== null && $owner !== $name) {
                $state->classMethodAmbiguities[$methodName] = true;
            } else {
                $state->classMethodOwners[$methodName] = $name;
            }
        }
    } finally {
        Kinds\restoreKindScope($state, $kindScope);
    }

    $state->classes[$name] = [
        'params' => $params,
        'methods' => $methods,
        'superclasses' => $decl->superclasses,
        'fundeps' => $fundeps,
        'associatedTypes' => $associatedTypes,
        'minimalGroups' => $decl->minimalGroups,
        'roles' => impliedRoles($methods, $decl->params),
        'module' => $module,
    ];
    $state->classParamKindsCache = null;
    $state->roleMethodsCache = null;

    $state->classes[$name]['methodSchemes'] = classMethodExportSchemes($state, $decl);
}

/**
 * Which of a class's methods imply which language role, read off the declared signatures.
 *
 * A role is the language's, not the library's: the method that *is* the bind is the one whose type says
 * so — `m a -> (a -> m b) -> m b` — and that is the whole statement, so no declaration has to carry a
 * marker, no stage spells an operator, and the library stays free to name its methods what it likes.
 * The roles the language mandates are {@see \Moggi\Semantics\Kernel}'s keys.
 *
 * Only the shapes' shape is fixed here, and only for a single-parameter class: a role has to be
 * unambiguous to be a role.
 *
 * @param array<string, array{type: Type}> $methods the class's registered methods
 * @param list<Ast\ClassParam> $params the class's own parameters
 * @return array<string, list<string>> role => the methods that imply it
 */
function impliedRoles(array $methods, array $params): array
{
    if (\count($params) !== 1) {
        return [];
    }

    $roles = [];
    foreach ($methods as $methodName => $info) {
        $role = impliedRole($methodName, $info['type'], $params[0]->name);
        if ($role !== null) {
            $roles[$role][] = $methodName;
        }
    }

    return $roles;
}

/**
 * The role one method's signature implies, or null when it implies none.
 *
 * The bind takes the class's own type applied to a variable and a function from that variable into the
 * same application: `m a -> (a -> m b) -> m b`. The unit takes a variable and produces the class's type
 * applied to it: `a -> f a`. The literal conversion takes the kernel's integer and produces the class's
 * own parameter: `Integer# -> a`.
 */
function impliedRole(string $method, Type $type, string $param): ?string
{
    if ($method === '' || ! $type instanceof TArrow) {
        return null;
    }

    $applied = static fn (?Type $t): ?string => $t instanceof TVarApp
        && $t->name === $param
        && \count($t->args) === 1
        && $t->args[0] instanceof TVar
        ? $t->args[0]->name
        : null;

    if ($type->from instanceof TVar
        && $applied($type->to) === $type->from->name
    ) {
        return Kernel\pureRole();
    }

    if ($type->from instanceof TCon
        && $type->from->name === Kinds\canonicalTypeConName('Integer#')
        && $type->to instanceof TVar
        && $type->to->name === $param
    ) {
        return Kernel\literalRole();
    }

    if (($type->from instanceof TStr
            || ($type->from instanceof TCon
                && $type->from->args === []
                && $type->from->name === Kinds\canonicalTypeConName('String#')))
        && $type->to instanceof TVar
        && $type->to->name === $param
    ) {
        return Kernel\stringLiteralRole();
    }

    if ($method === 'fromList'
        && $type->from instanceof TCon
        && $type->from->name === 'List'
        && \count($type->from->args) === 1
        && $type->to instanceof TVar
        && $type->to->name === $param
    ) {
        return Kernel\listLiteralRole();
    }

    if (($type->from instanceof TStr
            || ($type->from instanceof TCon
                && $type->from->args === []
                && $type->from->name === Kinds\canonicalTypeConName('String#')))
        && $applied($type->to) !== null
    ) {
        return Kernel\failRole();
    }

    $outer = $applied($type->from);
    if ($outer === null || ! $type->to instanceof TArrow || ! $type->to->from instanceof TArrow) {
        return null;
    }
    $continuation = $type->to->from;
    if (! $continuation->from instanceof TVar || $continuation->from->name !== $outer) {
        return null;
    }
    $inner = $applied($continuation->to);
    if ($inner === null || $inner === $outer || $applied($type->to->to) !== $inner) {
        return null;
    }

    return Kernel\bindRole();
}

/**
 * The method this class's declaration implies a language role with, or null when the role is not its.
 *
 * @see \Moggi\Semantics\Kernel for the roles the language mandates
 */
function classMethodRole(TypeCheckState $state, string $class, string $method): ?string
{
    foreach ($state->classes[$class]['roles'] ?? [] as $role => $methods) {
        if (\in_array($method, $methods, true)) {
            return $role;
        }
    }

    return null;
}

/**
 * The method a language role is fulfilled by, asked of the classes in scope.
 *
 * The reader asks for the role and never for a spelling; a role nothing implies is `null`.
 */
function classMethodWithRole(TypeCheckState $state, string $role): ?string
{
    return roleEntry($state, $role)['method'] ?? null;
}

/**
 * The class whose declaration implies a language role, or null when no class in scope implies it.
 *
 * A literal's constraint is a class, not a method: the role that names the method a literal is converted
 * with names the class that owns the conversion.
 */
function classWithRole(TypeCheckState $state, string $role): ?string
{
    return roleEntry($state, $role)['class'] ?? null;
}

/**
 * The class and method a role is implied by in the classes in scope, or nothing when undeclared.
 *
 * The table is built once per class table ({@see TypeCheckState::$roleMethodsCache}, the shape
 * {@see classParamKindsCache} already had). The classes are consulted in the table's own order, which is
 * dependency order, so the library — the earliest dependency of everything — is what a role resolves to,
 * and a declaration of the project's own cannot quietly take a language role over. A first implication
 * decides, and every later one is ignored.
 *
 * @return array{class?: string, method?: string}
 */
function roleEntry(TypeCheckState $state, string $role): array
{
    if ($state->roleMethodsCache === null) {
        $methods = [];
        $classes = [];
        foreach ($state->classes as $className => $info) {
            foreach ($info['roles'] ?? [] as $id => $roleMethods) {
                foreach ($roleMethods as $method) {
                    if (! isset($classes[$id])) {
                        $methods[$id] = $method;
                        $classes[$id] = $className;
                    }
                }
            }
        }
        $state->roleMethodsCache = ['methods' => $methods, 'classes' => $classes];
    }

    if (! isset($state->roleMethodsCache['classes'][$role])) {
        return [];
    }

    return [
        'class' => $state->roleMethodsCache['classes'][$role],
        'method' => $state->roleMethodsCache['methods'][$role],
    ];
}

/**
 * The polymorphic class-method schemes of a class and, transitively, of its
 * superclasses: the methods an instance's body sees for its own class.
 *
 * @return array<string, Scheme>
 */
function ownClassMethodSchemes(TypeCheckState $state, string $className): array
{
    $schemes = [];
    $seen = [];
    $pending = [$className];
    while ($pending !== []) {
        $current = \array_pop($pending);
        if (isset($seen[$current])) {
            continue;
        }
        $seen[$current] = true;
        $info = $state->classes[$current] ?? null;
        if ($info === null) {
            continue;
        }
        foreach ($info['methodSchemes'] ?? [] as $methodName => $scheme) {
            $schemes[$methodName] ??= $scheme;
        }
        foreach ($info['superclasses'] as $super) {
            $superName = superclassName($super);
            if ($superName !== null) {
                $pending[] = $superName;
            }
        }
    }

    return $schemes;
}

/**
 * Register associated type families for a class.
 * ClassId ≈ class name in-scope (see `$state->associatedFamilies`).
 *
 * @param array<string, Kinds\Kind> $paramKinds
 * @return array<string, array{params: list<string>, resultKind: Kinds\Kind, kind: Kinds\Kind, class: string}>
 */
function registerClassAssociatedTypes(TypeCheckState $state, Ast\ClassDecl $decl, array $paramKinds): array
{
    $associatedTypes = [];
    foreach ($decl->associatedTypes as $assoc) {
        $famName = $assoc->name;
        if (isset($associatedTypes[$famName])) {
            throw typeFail($state, "duplicate associated type `{$famName}` in class `{$decl->name}`", $assoc);
        }
        if (isset($state->associatedFamilies[$famName])) {
            $other = $state->associatedFamilies[$famName]['class'];

            throw typeFail(
                $state,
                "associated type `{$famName}` already declared in class `{$other}`",
                $assoc,
            );
        }
        if (isset($state->data[$famName]) || isset($state->typeSynonyms[$famName])) {
            throw typeFail($state, "associated type `{$famName}` conflicts with an existing type", $assoc);
        }

        foreach ($assoc->params as $paramName) {
            if (! isset($paramKinds[$paramName])) {
                $state->varKinds[$paramName] = new Kinds\KType();
            }
        }

        $resultKind = $assoc->resultKind !== null
            ? Kinds\astKind($state, $assoc->resultKind, $assoc)
            : new Kinds\KType();

        $fullKind = $resultKind;
        for ($i = \count($assoc->params) - 1; $i >= 0; --$i) {
            $p = $assoc->params[$i];
            $argKind = $paramKinds[$p] ?? $state->varKinds[$p] ?? new Kinds\KType();
            $fullKind = new Kinds\KArrow($argKind, $fullKind);
        }

        $entry = [
            'params' => $assoc->params,
            'resultKind' => $resultKind,
            'kind' => $fullKind,
            'class' => $decl->name,
            // The `= …` a class may write: an instance that leaves the type out
            // takes this one.  Null when the class declares no default.
            'default' => $assoc->default,
        ];
        $associatedTypes[$famName] = $entry;
        installAssociatedFamily($state, $famName, $entry);
    }

    return $associatedTypes;
}

/**
 * Whether a type reference names an associated type family.
 *
 * A module's own data type or type synonym shadows an imported associated
 * family with the same spelling (`Item` in `Test.MSpec.Core.Tree` next to
 * `Moggi.IsList.Item`). The family table is flat by short name, so check the
 * local declaration before treating the reference as the family.
 */
function typeIsAssociatedFamily(TypeCheckState $state, TCon $type): bool
{
    if (! isset($state->associatedFamilies[$type->name])) {
        return false;
    }

    $here = $state->currentModule ?? $state->module ?? null;
    if (! \is_string($here) || $here === '') {
        return true;
    }

    $module = $type->module;
    $localRef = ! \is_string($module) || $module === '' || $module === $here;

    $data = $state->data[$type->name] ?? null;
    if (\is_array($data)) {
        $declaredIn = $data['declaringModule'] ?? null;
        if (! \is_string($declaredIn) || $declaredIn === '') {
            $declaredIn = ($data['result'] ?? null)?->module ?? null;
        }
        if ($localRef) {
            return false;
        }
        if (! $localRef && \is_string($declaredIn) && $declaredIn === $module) {
            return false;
        }
    }

    if (! $localRef) {
        return true;
    }

    $synonym = $state->typeSynonyms[$type->name] ?? null;
    if (\is_array($synonym) && ($synonym['module'] ?? null) === $here) {
        return false;
    }

    return true;
}

/**
 * @param array{params: list<string>, resultKind: Kinds\Kind, kind: Kinds\Kind, class: string} $entry
 */
function installAssociatedFamily(TypeCheckState $state, string $famName, array $entry): void
{
    $state->associatedFamilies[$famName] = $entry;
    if (isset($state->data[$famName]) || isset($state->typeSynonyms[$famName])) {
        return;
    }
    $classModule = $state->classes[$entry['class'] ?? '']['module'] ?? null;
    Kinds\registerTypeKind($state, $famName, $entry['kind'], \is_string($classModule) && $classModule !== '' ? $classModule : null);
    $state->declaredTypeNames[$famName] = true;
}

/** Rebuild associated-family index + kinds from `$state->classes` (imports). */
function syncAssociatedFamiliesFromClasses(TypeCheckState $state): void
{
    foreach ($state->classes as $className => $info) {
        foreach ($info['associatedTypes'] ?? [] as $famName => $entry) {
            if (! isset($entry['class'])) {
                $entry['class'] = $className;
            }
            installAssociatedFamily($state, $famName, $entry);
        }
    }
}

/**
 * @return array<string, array{lhsArgs: list<Ast\TypeNode>, rhs: Ast\TypeNode}>
 */
function associatedEquationsMapFromDecl(Ast\InstanceDecl $decl): array
{
    $map = [];
    foreach ($decl->associatedEquations as $eq) {
        $map[$eq->name] = [
            'lhsArgs' => $eq->lhsArgs,
            'rhs' => $eq->rhs,
        ];
    }

    return $map;
}

function classMethodExportSchemes(TypeCheckState $state, Ast\ClassDecl $classDecl): array
{
    $className = $classDecl->name;
    $classInfo = $state->classes[$className] ?? null;
    if ($classInfo === null) {
        return [];
    }

    $classConstraints = [
        new Ast\PendingConstraint(
            $className,
            \array_map(
                static fn (array $param): Type => new TVar($param['name']),
                $classInfo['params'],
            ),
        ),
    ];

    $savedVarKinds = $state->varKinds;

    try {
        foreach ($classInfo['params'] as $param) {
            $state->varKinds[$param['name']] = Kinds\classParamKind($state, $param, $classDecl);
        }

        $schemes = [];
        foreach ($classInfo['methods'] as $methodName => $methodInfo) {
            $methodLocalConstraints = $methodInfo['userConstraints'] ?? [];
            $freshened = freshenTypeWithConstraints($state, $methodInfo['type'], [
                ...$methodLocalConstraints,
                ...$classConstraints,
            ]);
            $methodType = peelDictArrows(
                $freshened['type'],
                \count($methodLocalConstraints),
            );
            $bound = schemeBoundVars($methodType, [], $freshened['constraints']);
            $methodDicts = expandConstraintsWithSuperclasses($state, $freshened['constraints']);
            $schemes[$methodName] = scheme(
                prune($state, $methodType),
                $bound,
                $freshened['constraints'],
                \count($methodDicts),
                $methodDicts,
            )->asClassMethod($className);
        }

        return $schemes;
    } finally {
        $state->varKinds = $savedVarKinds;
    }
}

function registerClassMethodExportSchemes(TypeCheckState $state, Ast\ClassDecl $classDecl): void
{
    foreach (classMethodExportSchemes($state, $classDecl) as $methodName => $scheme) {
        $existing = $state->env[$methodName] ?? null;
        if ($existing?->classMethod && $existing->class !== $scheme->class) {
            unset($state->env[$methodName]);
            $state->classMethodAmbiguities[$methodName] = true;

            continue;
        }

        if (isset($state->classMethodAmbiguities[$methodName])) {
            continue;
        }

        $state->env[$methodName] = $scheme;
    }
}

/**
 * Give a signature-less declaration a scheme before any body is checked, so a
 * call between two declarations of the same module (mutually recursive ones
 * especially) has something to type against.
 *
 * The placeholder replaces whatever the name meant before -- an imported scheme
 * of the same spelling in particular: `drop n s = length s` in a module that
 * also imports `Data.List.length` must call the module's own `length`.
 */
/**
 * A declaration may not enter a namespace the compiler generates names into.
 *
 * Two kinds of spelling are written by the compiler rather than by a program. `IR\Callables\workerName()`
 * spells an action entry's worker `__w_<entry>`, and lowering spells a record field read `__fieldN`, a
 * tuple field read `__tuple_fieldN` and a tuple construction `__tupleN`. Each is read back by its
 * spelling where the declaration that wrote it is not at hand — the optimizer for a worker, the three
 * emitters for a projection — so a source declaration in one of them would give that spelling two
 * meanings. Refusing the name here is what keeps the reading exact.
 *
 * The projection spellings accepted are exactly `IR\Projection\parse()`'s and `tupleArity()`'s own, the
 * two functions every reader already asks, so the reservation cannot drift from what is read.
 *
 * A class method is a declaration too: an instance implements it, but the name is written once, in
 * the class, so that is where it is refused.
 */
function assertNotGeneratedName(
    TypeCheckState $state,
    string $name,
    Ast\AstNode $at,
    string $declarationKind = 'function',
): void {
    $prefix = Ast\generatedWorkerPrefix();
    if (\str_starts_with($name, $prefix)) {
        throw typeFail(
            $state,
            "{$declarationKind} `{$name}` is in the compiler's generated worker namespace (`{$prefix}`), which no declaration may name",
            $at,
        );
    }

    if (projectionParse($name) !== null || projectionTupleArity($name) !== null) {
        throw typeFail(
            $state,
            "{$declarationKind} `{$name}` is in the compiler's generated projection namespace (`__fieldN`, `__tuple_fieldN`, `__tupleN`), which no declaration may name",
            $at,
        );
    }
}

function registerInferredFunctionPlaceholder(TypeCheckState $state, Ast\ClassDecl|Ast\FunctionDecl $fn): void
{
    if (isMagicHashName($fn->name)) {
        throw typeFail(
            $state,
            "function `{$fn->name}` uses the reserved `#` suffix (compiler intrinsics only)",
            $fn instanceof Ast\AstNode ? $fn : null,
        );
    }

    if ($fn instanceof Ast\FunctionDecl) {
        assertNotGeneratedName($state, $fn->name, $fn);
    }

    $fnType = freshType($state);
    foreach (\array_reverse($fn->params) as $_) {
        $fnType = new TArrow(freshType($state), $fnType);
    }

    if ($fn instanceof Ast\FunctionDecl && isRestrictedDeclaration($fn)) {
        foreach (\array_keys(quantifiedVars($state, $fnType)) as $var) {
            $state->restrictedVars[$var] = true;
        }
    }

    $state->env[$fn->name] = scheme($fnType, [], []);
}

/**
 * Register the scheme a declaration's *inferred* signature spells, before its
 * body is checked. A call to this declaration from a sibling then learns its
 * dictionaries, which is what a mutually recursive pair needs: whichever of the
 * two is checked first must already see the other's dictionary parameters.
 *
 * The intrinsic wrapper goes with the scheme: a declaration that is a thin
 * binding over a `#` primop has to publish that in the interface, because an
 * importer rewrites its uses to the primop and never checks the wrapper's body.
 */
function registerInferredSignatureScheme(TypeCheckState $state, Ast\FunctionDecl $fn): void
{
    $signature = $fn->inferredSignatureType;
    if ($signature === null) {
        return;
    }

    $kindScope = Kinds\pushKindScope($state);

    try {
        [$constraintAsts, $bodyTypeAst] = splitTypeAst($signature);
        $userConstraints = parseConstraints($state, $constraintAsts, $fn);
        $constraints = expandConstraintsWithSuperclasses($state, $userConstraints);
        applyConstraintVarKinds($state, $constraints);
        $userFnType = astType($state, $bodyTypeAst);
    } finally {
        Kinds\restoreKindScope($state, $kindScope);
    }

    $state->env[$fn->name] = scheme(
        $userFnType,
        schemeBoundVars($userFnType, $state->env, $userConstraints),
        $userConstraints,
        \count(dictionaryConstraints($userConstraints)),
        $constraints,
    );

    $wrapper = trivialIntrinsicWrapper($fn);
    if ($wrapper !== null) {
        $state->intrinsicWrappers[$fn->name] = $wrapper;
    }
}

function registerFunctionScheme(TypeCheckState $state, Ast\FunctionDecl $fn): void
{
    if (isMagicHashName($fn->name)) {
        throw typeFail(
            $state,
            "function `{$fn->name}` uses the reserved `#` suffix (compiler intrinsics only)",
            $fn,
        );
    }

    assertNotGeneratedName($state, $fn->name, $fn);

    if (! Ast\hasDeclaredSignature($fn)) {
        throw typeFail($state, "exported function `{$fn->name}` needs a type signature", $fn);
    }

    if (isset($state->instanceMethodNames[$fn->name])) {
        unset($state->env[$fn->name]);
    }

    $state->subst = [];
    $kindScope = Kinds\pushKindScope($state);

    try {
        [$constraintAsts, $bodyTypeAst] = splitTypeAst($fn->type);
        $userConstraints = parseConstraints($state, $constraintAsts, $fn);
        $constraints = expandConstraintsWithSuperclasses($state, $userConstraints);
        applyConstraintVarKinds($state, $constraints);
        $userFnType = astType($state, $bodyTypeAst);
    } finally {
        Kinds\restoreKindScope($state, $kindScope);
    }
    $fnType = wrapDictionaryConstraints($userFnType, $userConstraints);
    $expected = peelForalls($fnType);
    $paramCount = \count($fn->params) + \count(dictionaryConstraints($userConstraints));
    for ($i = 0; $i < $paramCount; ++$i) {
        if (! $expected instanceof TArrow) {
            throw typeFail($state, "function `{$fn->name}` has too many parameters", $fn);
        }
        $expected = $expected->to;
    }

    $state->env[$fn->name] = scheme(
        $userFnType,
        schemeBoundVars($userFnType, $state->env, $userConstraints),
        $userConstraints,
        \count(dictionaryConstraints($userConstraints)),
        $constraints,
    );
    $wrapper = trivialIntrinsicWrapper($fn);
    if ($wrapper !== null) {
        $state->intrinsicWrappers[$fn->name] = $wrapper;
    }
}

function registerForeignType(TypeCheckState $state, Ast\ForeignTypeDecl $decl): void
{
    if (isset($state->data[$decl->name]) && empty($state->data[$decl->name]['imported'])) {
        throw typeFail($state, "duplicate type `{$decl->name}`", $decl);
    }

    if (isset($state->typeSynonyms[$decl->name])) {
        throw typeFail($state, "foreign type `{$decl->name}` conflicts with type synonym", $decl);
    }

    if ($decl->hostType === '') {
        throw typeFail($state, 'foreign type host type must be a non-empty string', $decl);
    }

    $state->data[$decl->name] = [
        'params' => [],
        'paramKinds' => [],
        'result' => new TCon($decl->name, [], $state->currentModule ?? $state->module),
        'constructors' => [],
        'newtype' => false,
        'foreign' => ['backend' => $decl->backend, 'hostType' => $decl->hostType],
    ];

    Kinds\registerTypeKind($state, $decl->name, new Kinds\KType());

    if ($decl->backend === $state->compileBackend) {
        match ($decl->backend) {
            'jvm' => registerJvmForeignType($state->module, $decl->name, $decl->hostType),
            'dotnet' => registerDotNetForeignType($state->module, $decl->name, $decl->hostType),
            default => null,
        };
    }
}
