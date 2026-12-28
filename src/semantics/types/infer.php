<?php declare(strict_types=1);

namespace Moggi\Semantics\Types;

use function Moggi\Errors\appendDidYouMean;

use Moggi\Semantics\Kinds;
use Moggi\Semantics\TypeExpr\ForallBinder;
use Moggi\Semantics\TypeExpr\Scheme;
use Moggi\Semantics\TypeExpr\TArrow;
use Moggi\Semantics\TypeExpr\TChar;
use Moggi\Semantics\TypeExpr\TCon;
use Moggi\Semantics\TypeExpr\TDouble;
use Moggi\Semantics\TypeExpr\TForall;
use Moggi\Semantics\TypeExpr\TStr;
use Moggi\Semantics\TypeExpr\TUnit;
use Moggi\Semantics\TypeExpr\TVar;
use Moggi\Semantics\TypeExpr\Type;
use Moggi\Syntax\Ast;

use function Moggi\Modules\resolvedSymbol;
use function Moggi\Semantics\Exhaustiveness\caseExhaustivenessProven;
use function Moggi\Semantics\Exhaustiveness\checkCaseExhaustiveness;
use function Moggi\Semantics\IntrinsicRegistry\resolveIntrinsicName;
use function Moggi\Semantics\Kernel\bindRole;
use function Moggi\Semantics\Kernel\failRole;
use function Moggi\Semantics\Kernel\listLiteralRole;
use function Moggi\Semantics\Kernel\stringLiteralRole;
use function Moggi\Semantics\TypeExpr\scheme;
use function Moggi\Syntax\Ast\desugarDo;
use function Moggi\Syntax\isConstructorName;
use function Moggi\Syntax\isConstructorOperator;

require_once __DIR__ . '/../../patterns/walk.php';
require_once __DIR__ . '/let_groups.php';
require_once __DIR__ . '/type_core.php';
require_once __DIR__ . '/allocation.php';
require_once __DIR__ . '/constraints.php';
require_once __DIR__ . '/instances.php';
require_once __DIR__ . '/../exhaustiveness.php';


function isIoTypeCon(TypeCheckState $state, Type $type): bool
{
    $type = prune($state, $type);

    return $type instanceof TCon
        && $type->name === Kinds\canonicalTypeConName('IO#')
        && \count($type->args) === 1;
}

function inferExpr(TypeCheckState $state, Ast\AstNode &$expr, array $env, ?Type $expected = null): Type
{

    $type = match ($expr::class) {
        Ast\IntegerLit::class => inferIntegerLit($state, $expr),
        Ast\DoubleLit::class => new TDouble(),
        Ast\StringLit::class => inferStringLit($state, $expr, $expected),
        Ast\CharLit::class => new TChar(),
        Ast\Variable::class => inferVariable($state, $expr, $env),
        Ast\ConstructorRef::class => (static function () use ($state, $expr, $env): Type {
            $scheme = $env[$expr->name] ?? throw typeFail(
                $state,
                appendDidYouMean(
                    "undefined constructor `{$expr->name}`",
                    $expr->name,
                    constructorCandidateNames($env),
                ),
                $expr,
            );
            $meta = lookupConstructorMeta($state, $expr->name);
            if ($meta !== null) {
                $declaring = $state->data[$meta['dataName']]['declaringModule'] ?? null;
                if (\is_string($declaring) && $declaring !== '' && $declaring !== $state->currentModule) {
                    $expr->resolvedOrigin = resolvedSymbol(
                        $declaring,
                        $state->constructorRenames[$expr->name] ?? $expr->name,
                    );
                }
            }
            $instantiated = instantiateScheme($state, $scheme);
            if ($instantiated['constraints'] !== []) {
                setPendingObligations($state, $expr, $instantiated['constraints'], $instantiated['dicts']);
            }

            return $instantiated['type'];
        })(),
        Ast\OperatorRef::class => inferOperatorRef($state, $expr, $env),
        Ast\Apply::class => inferApplyAndElaborate(
            $state,
            $expr,
            $env,
            $expr->argument instanceof Ast\ListLit ? $expected : null,
        ),
        Ast\Infix::class => inferInfix($state, $expr, $env),
        Ast\Tuple::class => inferTuple($state, $expr, $env, $expected),
        Ast\ListLit::class => inferList($state, $expr, $env, $expected),
        Ast\Lambda::class => inferLambda($state, $expr, $env, $expected),
        Ast\LetExpr::class => inferLet($state, $expr, $env, $expected),
        Ast\Where::class => inferWhere($state, $expr, $env, $expected),
        Ast\CaseExpr::class => inferCase($state, $expr, $env, $expected),
        Ast\GuardsExpr::class => inferGuards($state, $expr, $env, $expected),
        Ast\DoExpr::class => inferDoExpr($state, $expr, $env, $expected),
        Ast\RecordCon::class => inferRecordCon($state, $expr, $env),
        Ast\FieldAccess::class => inferFieldAccess($state, $expr, $env),
        Ast\RecordUpdate::class => inferRecordUpdate($state, $expr, $env),
        Ast\QualifiedRef::class => inferQualifiedRef($state, $expr, $env),
        Ast\TypeAsc::class => inferTypeAsc($state, $expr, $env, $expected),
        Ast\ExprHole::class => inferHole($state, $expr),
        Ast\IntrinsicCall::class => inferIntrinsic($state, $expr, $env),
        Ast\ForeignCall::class => inferForeignCall($state, $expr, $env),
        Ast\EvidenceRef::class => new TCon('__Dict_' . $expr->class),
        Ast\EvidenceMethod::class => inferEvidenceMethod($state, $expr),
        default => throw typeFail($state, \sprintf('unsupported expression `%s`', $expr::class), $expr),
    };

    annotateExprType($state, $expr, $type);

    return $type;
}

function inferHole(TypeCheckState $state, Ast\ExprHole $expr): Type
{
    $type = freshType($state);
    $state->holes[] = $expr;

    return $type;
}

/**
 * After the body's unifications are zonked, reject any typed holes with their
 * refined types (`_` holes).
 */
function reportTypedHoles(TypeCheckState $state): void
{
    if ($state->holes === []) {
        return;
    }

    $hole = $state->holes[0];
    $type = $hole->inferredInternalType !== null
        ? $hole->inferredInternalType
        : freshType($state);
    $type = prune($state, $type);
    $rename = friendlyTypeVarNames([$type]);
    $typeStr = typeToString($type, $rename);

    $err = typeFail(
        $state,
        'Found hole with type: `' . $typeStr . '`',
        $hole,
    );
    $err->diagnosticCode = 'hole';
    $err->holeType = $typeStr;
    if (\count($state->holes) > 1) {
        $related = [];
        for ($i = 1, $n = \count($state->holes); $i < $n; $i++) {
            $h = $state->holes[$i];
            $ht = $h->inferredInternalType !== null
                ? typeToString(prune($state, $h->inferredInternalType), $rename)
                : '?';
            $related[] = [
                'message' => "also hole with type: `{$ht}`",
                'filename' => $state->filename,
                'line' => (int) ($h->line ?? 0),
                'col' => (int) ($h->col ?? 0),
                'endCol' => (int) (($h->endCol ?? 0) ?: ($h->col ?? 0)),
            ];
        }
        $err->relatedLocations = $related;
    }

    throw $err;
}

function inferDoExpr(TypeCheckState $state, Ast\DoExpr $expr, array $env, ?Type $expected = null): Type
{
    $bind = classMethodWithRole($state, bindRole());
    if ($bind === null) {
        throw typeFail(
            $state,
            '`do`-notation needs a class in scope with the monad\'s bind (`m a -> (a -> m b) -> m b`)',
            $expr,
        );
    }

    $desugared = desugarDo($expr->stmts, $bind, classMethodWithRole($state, failRole()));
    if ($expr->sourceFile !== null) {
        Ast\markSourceFile($desugared, $expr->sourceFile);
    }
    $type = inferExpr($state, $desugared, $env, $expected);
    $expr->desugared = $desugared;

    return $type;
}

function annotateExprType(TypeCheckState $state, Ast\AstNode $expr, Type $type): void
{
    publishInferredType($state, $expr, $type);
}

function inferTypeAsc(TypeCheckState $state, Ast\TypeAsc $expr, array $env, ?Type $expected = null): Type
{
    $annotType = astType($state, $expr->type);
    $exprType = inferExpr($state, $expr->expr, $env, $annotType);
    unify($state, $exprType, $annotType, $expr);
    if ($expected !== null) {
        unify($state, $annotType, $expected, $expr);
    }

    return prune($state, $annotType);
}

/**
 * True when a method name ambiguous between dictionaries is still resolvable by
 * name: every candidate is the same class's method, so the reference can go
 * through that class's own scheme and leave the wanted constraint to ordinary
 * solving. Candidates of different classes are a name clash no context settles.
 */
function methodAmbiguityResolvedByName(TypeCheckState $state, string $name): bool
{
    $candidates = $state->constraintMethodCandidates[$name] ?? [];
    if ($candidates === [] || ! isset($state->env[$name])) {
        return false;
    }

    $class = null;
    foreach ($candidates as $candidate) {
        $candidateClass = $candidate['class'] ?? null;
        if (! \is_string($candidateClass)) {
            return false;
        }
        if ($class === null) {
            $class = $candidateClass;

            continue;
        }
        if ($class !== $candidateClass) {
            return false;
        }
    }

    return true;
}

function inferVariable(TypeCheckState $state, Ast\AstNode &$expr, array $env): Type
{
    if (! $expr instanceof Ast\Variable) {
        throw typeFail($state, 'expected variable', $expr);
    }

    if (isset($state->constraintMethodAmbiguities[$expr->name])) {
        if (! methodAmbiguityResolvedByName($state, $expr->name)) {
            throw typeFail($state, "ambiguous class method `{$expr->name}`", $expr);
        }

        $env[$expr->name] = $state->env[$expr->name];
    }

    if (isset($state->constraintMethods[$expr->name])) {
        $info = $state->constraintMethods[$expr->name];
        applyEvidenceMethodInfo($state, $expr, $info);

        return freshenConstraintMethod($state, $expr, $info);
    }

    if (isset($state->classMethodAmbiguities[$expr->name])) {
        throw typeFail($state, \sprintf('ambiguous class method `%s`', $expr->name), $expr);
    }

    $localScheme = resolveBinderScheme($state, $expr->name, $env);
    if ($localScheme === null
        && isset($state->ambiguousImports[$expr->name])
        && ! isset($state->localDeclNames[$expr->name])
    ) {
        throw typeFail($state, ambiguousImportMessage($expr->name, $state->ambiguousImports[$expr->name]), $expr);
    }

    $scheme = $localScheme
        ?? $env[$expr->name]
        ?? throw typeFail(
            $state,
            appendDidYouMean(
                \sprintf('undefined variable `%s`', $expr->name),
                $expr->name,
                visibleEnvNames($env),
            ),
            $expr,
        );
    if (isset($state->intrinsicWrappers[$expr->name])) {
        $expr->intrinsicWrapper = $state->intrinsicWrappers[$expr->name];
    } elseif (($localScheme !== null || isset($env[$expr->name])) && resolveIntrinsicName($expr->name) !== null) {
        $expr->intrinsicWrapper = $expr->name;
    }
    if ($scheme->binderId !== null) {
        $expr->binderId = $scheme->binderId;
    }
    if (isset($state->defaultBodyOrigins[$expr->name]) && $scheme->binderId === null) {
        $expr->resolvedOrigin = $state->defaultBodyOrigins[$expr->name];
        $expr->declarationScoped = true;
    } elseif (isset($state->externalFns[$expr->name])) {
        $expr->resolvedOrigin = $state->externalFns[$expr->name];
    } elseif ($state->currentModule !== null) {
        $expr->resolvedOrigin = resolvedSymbol($state->currentModule, $expr->name);
    }
    $instantiated = instantiateScheme($state, $scheme);
    if ($instantiated['constraints'] !== []) {
        setPendingObligations($state, $expr, $instantiated['constraints'], $instantiated['dicts']);
    }

    return peelValueDictArrows($state, $expr, $instantiated);
}

/**
 * Use a value whose type opens with dictionary arrows (`forall d. Data d => d`).
 *
 * Such a value is a function of its dictionaries until they are supplied, and
 * using it *as a value* supplies them from the givens in scope -- the arrows name
 * which. A value that is still a function after peeling keeps its arrows: those
 * belong to whoever applies it, and application peels them at the call.
 *
 * @param array{type: Type, constraints: list<Ast\PendingConstraint>, dicts: list<Ast\PendingConstraint>} $instantiated
 */
function peelValueDictArrows(TypeCheckState $state, Ast\AstNode $expr, array $instantiated): Type
{
    $type = $instantiated['type'];
    if ($instantiated['constraints'] !== []
        || ! $type instanceof TArrow
        || ! $type->from instanceof TCon
        || ! \str_starts_with($type->from->name, '__Dict_')
    ) {
        return $type;
    }

    [$peeled, $givens] = peelLeadingDictArrows($state, $type);
    if ($peeled instanceof TArrow || $peeled instanceof TForall || $givens === []) {
        return $type;
    }

    setPendingObligations($state, $expr, $givens, expandConstraintsWithSuperclasses($state, $givens));

    return $peeled;
}

function inferOperatorRef(TypeCheckState $state, Ast\AstNode &$expr, array $env): Type
{
    if (! $expr instanceof Ast\OperatorRef) {
        throw typeFail($state, 'expected operator_ref', $expr);
    }

    if (isConstructorOperator($expr->name) && lookupConstructorMeta($state, $expr->name) !== null) {
        $expr = new Ast\ConstructorRef($expr->name);

        return inferExpr($state, $expr, $env);
    }

    if (isset($state->constraintMethodAmbiguities[$expr->name])) {
        if (! methodAmbiguityResolvedByName($state, $expr->name)) {
            throw typeFail($state, "ambiguous class method `{$expr->name}`", $expr);
        }

        $env[$expr->name] = $state->env[$expr->name];
    }

    if (isset($state->constraintMethods[$expr->name])) {
        $info = $state->constraintMethods[$expr->name];
        applyEvidenceMethodInfo($state, $expr, $info);

        return freshenConstraintMethod($state, $expr, $info);
    }

    if (isset($state->classMethodAmbiguities[$expr->name])) {
        throw typeFail($state, "ambiguous class method `{$expr->name}`", $expr);
    }

    $localScheme = resolveBinderScheme($state, $expr->name, $env);
    if ($localScheme === null
        && isset($state->ambiguousImports[$expr->name])
        && ! isset($state->localDeclNames[$expr->name])
    ) {
        throw typeFail($state, ambiguousImportMessage($expr->name, $state->ambiguousImports[$expr->name]), $expr);
    }

    if ($expr->name === $state->instanceSelfMethod && $state->instanceSelfScheme !== null) {
        $env[$expr->name] = $state->instanceSelfScheme;
    }
    $scheme = $localScheme
        ?? $env[$expr->name]
        ?? throw typeFail(
            $state,
            appendDidYouMean(
                "undefined operator `{$expr->name}`",
                $expr->name,
                operatorCandidateNames($env, $state),
            ),
            $expr,
        );

    if (isset($state->defaultBodyOrigins[$expr->name]) && $scheme->binderId === null) {
        $expr->resolvedOrigin = $state->defaultBodyOrigins[$expr->name];
        $expr->declarationScoped = true;
    } elseif (isset($state->externalFns[$expr->name])) {
        $expr->resolvedOrigin = $state->externalFns[$expr->name];
    } elseif ($state->currentModule !== null) {
        $expr->resolvedOrigin = resolvedSymbol($state->currentModule, $expr->name);
    }

    $instantiated = instantiateScheme($state, $scheme);
    if ($instantiated['constraints'] !== []) {
        setPendingObligations($state, $expr, $instantiated['constraints'], $instantiated['dicts']);
    }

    return peelValueDictArrows($state, $expr, $instantiated);
}

/** @param array<string, array<string, mixed>> $env @return list<string> */
function constructorCandidateNames(array $env): array
{
    $names = [];
    foreach (visibleEnvNames($env) as $name) {
        if (isConstructorName($name)) {
            $names[] = $name;
        }
    }

    return $names;
}

/** @param array<string, array<string, mixed>> $env */
function operatorCandidateNames(array $env, TypeCheckState $state): array
{
    $names = [];
    foreach ([...visibleEnvNames($env), ...\array_keys($state->constraintMethods)] as $name) {
        if ($name !== '' && ! \ctype_alpha($name[0]) && $name[0] !== '_') {
            $names[] = $name;
        }
    }

    return \array_values(\array_unique($names));
}

function inferEvidenceMethod(TypeCheckState $state, Ast\AstNode $expr): Type
{
    if (! $expr instanceof Ast\EvidenceMethod) {
        throw typeFail($state, 'expected evidence_method', $expr);
    }

    $info = $state->constraintMethods[$expr->method] ?? null;
    if ($info !== null && $expr->class === $info['class']) {
        applyEvidenceMethodInfo($state, $expr, $info);

        return freshenConstraintMethod($state, $expr, $info);
    }

    $classInfo = $state->classes[$expr->class] ?? throw typeFail(
        $state,
        appendDidYouMean(
            "unknown class `{$expr->class}`",
            $expr->class,
            \array_keys($state->classes),
        ),
        $expr,
    );

    $methodInfo = $classInfo['methods'][$expr->method];
    $userConstraints = $methodInfo['userConstraints'] ?? [];
    $instantiated = freshenTypeWithConstraints(
        $state,
        peelDictArrows($methodInfo['type'], \count($userConstraints)),
        $userConstraints,
    );
    if ($instantiated['constraints'] !== []) {
        setPendingObligations($state, $expr, $instantiated['constraints'], pendingDictsOf($state, $expr));
    }

    return $instantiated['type'];
}

/**
 * The ambient evidence a stated context (`(C => r)`) hands the argument.
 *
 * The dictionary is never passed: the caller supplies it implicitly, which is
 * what lets the argument expression use the context it was written with —
 * `gcastWith p (coerce x)` needs the equality in scope, and `gcastWith Refl x`
 * needs `a ~ b` to make `x` the right type. An equality is taken as the two
 * types being the one type; a class is installed as a given.
 *
 * @return array{ambient: list<Ast\PendingConstraint>, byClass: array<string, list<Ast\PendingConstraint>>}
 */
function installDictArgGiven(TypeCheckState $state, TCon $constraint, ?Ast\AstNode $at = null, ?string $evidence = null): array
{
    $saved = [
        'ambient' => $state->ambientConstraints,
        'byClass' => $state->ambientConstraintsByClass,
    ];

    if (\in_array(dictArgClass($constraint), ['~', '~~'], true)) {
        [$left, $right] = dictArgConstraintArgs($constraint) + [null, null];
        unify($state, $left, $right, $at);

        return $saved;
    }

    $given = new Ast\PendingConstraint(dictArgClass($constraint), dictArgConstraintArgs($constraint), $evidence ?? '');
    $state->ambientConstraints[] = $given;
    $state->ambientConstraintsByClass[$given->class][] = $given;

    return $saved;
}

/** @param array{ambient: list<Ast\PendingConstraint>, byClass: array<string, list<Ast\PendingConstraint>>} $saved */
function restoreDictArgGiven(TypeCheckState $state, array $saved): void
{
    $state->ambientConstraints = $saved['ambient'];
    $state->ambientConstraintsByClass = $saved['byClass'];
}

/**
 * Whether a call states a context and then hands its argument the dictionary
 * the context describes.
 *
 * These are the `withDict` shapes: the caller has a value-level witness
 * (`TypeRep`, `SNat`, `SSymbol`, `SChar`) and passes it as a class dictionary
 * (`typeableDict#`, `knownNatDict#`, …). Elaboration wraps the argument in a
 * lambda taking that dictionary, so the context it was written with is in
 * scope inside it. The names are the library functions that do the passing;
 * a context stated anywhere else is not given a dictionary, as before.
 */
function isDictCarryingCall(Ast\AstNode $callee): bool
{
    $name = match (true) {
        $callee instanceof Ast\Variable => $callee->name,
        $callee instanceof Ast\QualifiedRef => $callee->name,
        default => null,
    };

    return \in_array($name, ['withTypeable', 'withKnownNat', 'withKnownSymbol', 'withKnownChar'], true);
}

/**
 * The type of an application: unify the argument against the callee's domain and
 * park whatever the callee owes as an obligation.
 *
 * Inference only -- it never inserts evidence. The obligation is parked by
 * {@see parkApplyConstraints} and discharged by {@see elaborateApplyEvidence},
 * which every caller reaches through {@see inferApplyAndElaborate}.
 */
function inferApply(TypeCheckState $state, Ast\Apply $expr, array $env, ?Type $expected = null): Type
{

    $argEnv = $env;
    if ($state->instanceSelfMethod !== null && $state->instanceSelfScheme !== null) {
        $argEnv[$state->instanceSelfMethod] = $state->instanceSelfScheme;
    }

    $fnType = prune($state, inferMethodByArgument($state, $expr, $env));

    if ($fnType instanceof TArrow
        && $fnType->from instanceof TCon
        && \str_starts_with($fnType->from->name, '__Dict_')
        && ! $expr->argument instanceof Ast\EvidenceRef
    ) {
        $parked = [];
        while ($fnType instanceof TArrow
            && $fnType->from instanceof TCon
            && \str_starts_with($fnType->from->name, '__Dict_')
        ) {
            $parked[] = new Ast\PendingConstraint(
                \substr($fnType->from->name, \strlen('__Dict_')),
                $fnType->from->args,
                '',
            );
            $fnType = prune($state, $fnType->to);
        }

        if (pendingConstraintsAndDicts($state, $expr->function)[0] === []) {
            setPendingObligations(
                $state,
                $expr->function,
                $parked,
                expandConstraintsWithSuperclasses($state, $parked),
            );
        }
    }

    if ($fnType instanceof TArrow && $fnType->from instanceof TCon && isDictArgConstraint($fnType->from)) {
        $constraint = $fnType->from;
        $callee = $expr->function;
        while ($callee instanceof Ast\Apply) {
            $callee = $callee->function;
        }
        $wrapped = ! $expr->argument instanceof Ast\Lambda && isDictCarryingCall($callee);
        $dictName = '__dictArg_' . dictArgClass($constraint);
        if ($wrapped) {
            $original = $expr->argument;
            $expr->argument = new Ast\Lambda(
                [new Ast\LambdaParam(new Ast\PatVar($dictName), null)],
                $original,
                $original->line ?? 0,
                $original->col ?? 0,
                $original->endCol ?? 0,
            );
        }
        $savedGivens = installDictArgGiven($state, $constraint, $expr, $wrapped ? $dictName : null);
        try {
            if ($wrapped) {
                inferExpr(
                    $state,
                    $expr->argument,
                    $argEnv,
                    new TArrow($constraint, dictArgBody($constraint)),
                );
                $argType = prune($state, dictArgBody($constraint));
            } else {
                $argType = prune($state, takeKnownOperandType($state, $expr->argument) ?? inferExpr($state, $expr->argument, $argEnv));
            }
            unify($state, dictArgBody($constraint), $argType, $expr);
            if ($wrapped) {
                $expr->argument = resolvePendingEvidenceInExpr($state, $expr->argument);
            }
        } finally {
            restoreDictArgGiven($state, $savedGivens);
        }

        parkApplyConstraints($state, $expr);
        propagateCallMetadata($expr);

        return $fnType->to;
    }

    if ($expected !== null
        && $fnType instanceof TArrow
        && $expr->argument instanceof Ast\ListLit
    ) {
        unify($state, $fnType->to, $expected, $expr);
    }

    if ($expr->argument instanceof Ast\Lambda
        && $fnType instanceof TArrow
        && typeCarriesDictArrows($fnType->from)
    ) {
        checkConstrainedLambda($state, $expr->argument, $argEnv, $fnType->from);
        $argType = prune($state, $fnType->from);
    } else {
        $argExpected = $fnType instanceof TArrow
            && ($expr->argument instanceof Ast\StringLit
                || $expr->argument instanceof Ast\ListLit
                || $expr->argument instanceof Ast\Lambda)
                ? $fnType->from
                : null;
        $knownArgType = $expr->argument instanceof Ast\Variable
            ? null
            : takeKnownOperandType($state, $expr->argument);
        $argType = prune($state, $knownArgType ?? inferExpr($state, $expr->argument, $argEnv, $argExpected));
    }


    if ($argType instanceof TCon && \str_starts_with($argType->name, '__Dict_')) {
        return $fnType;
    }

    $domainDicts = typeCarriesDictArrows($fnType instanceof TArrow ? $fnType->from : null);
    if ($domainDicts
        && ! typeCarriesDictArrows($argType)
        && $argType instanceof TArrow
        && ! $expr->argument instanceof Ast\Lambda
    ) {
        $original = $expr->argument;
        $value = '__dictFnArg';
        $wrapper = new Ast\Lambda(
            [new Ast\LambdaParam(new Ast\PatVar($value), null)],
            new Ast\Apply($original, new Ast\Variable($value)),
            $original->line ?? 0,
            $original->col ?? 0,
            $original->endCol ?? 0,
        );
        $expr->argument = $wrapper;
        checkConstrainedLambda($state, $wrapper, $argEnv, $fnType->from);
        $argType = prune($state, $fnType->from);
    }

    if ($fnType instanceof TVar) {
        $result = freshType($state);
        unify($state, $fnType, new TArrow($argType, $result), $expr);
        parkApplyConstraints($state, $expr);
        propagateCallMetadata($expr);

        return $result;
    }

    $fnType = normalizeType($state, $fnType, reduceFamilies: false);
    if (! $fnType instanceof TArrow) {
        $result = freshType($state);
        unify($state, $fnType, new TArrow($argType, $result), $expr);
        parkApplyConstraints($state, $expr);
        propagateCallMetadata($expr);

        return $result;
    }

    resolveMethodHeadFromArgument($state, $expr->function, $fnType->from, $argType);

    unify($state, $fnType->from, $argType, $expr);
    $result = $fnType->to;

    parkApplyConstraints($state, $expr);
    propagateCallMetadata($expr);

    return $result;
}

/**
 * True when `$op` is a type-class method (locally declared or imported).
 * Class-method operators are dispatched through evidence, so they must not be
 * treated as ordinary function operators.
 */
function isClassMethodOperator(TypeCheckState $state, string $op): bool
{
    if (isset($state->classMethodOwners[$op])) {
        return true;
    }

    foreach ($state->classes as $classInfo) {
        if (isset($classInfo['methods'][$op])) {
            return true;
        }
    }

    return false;
}

/**
 * The application an infix expression stands for.
 *
 * The rewrite replaces a node the reader wrote with a tree they did not, so the
 * replacement carries the infix's own source position: the generated code's
 * statement map and its diagnostics both name the expression as written.
 */
function infixApplicationNode(string $op, Ast\AstNode $left, Ast\AstNode $right, int $line, int $col, int $endCol): Ast\Apply
{
    return new Ast\Apply(
        new Ast\Apply(
            new Ast\OperatorRef($op, $line, $col, $endCol),
            $left,
            $line,
            $col,
            $endCol,
        ),
        $right,
        $line,
        $col,
        $endCol,
    );
}

function inferInfix(TypeCheckState $state, Ast\AstNode &$expr, array $env): Type
{
    if (! $expr instanceof Ast\Infix) {
        throw new \InvalidArgumentException('inferInfix expects an infix expression');
    }

    if ($expr->compilerIntrinsic !== null) {
        $bool = new TCon('Bool');
        unify($state, inferExpr($state, $expr->left, $env), $bool, $expr);
        unify($state, inferExpr($state, $expr->right, $env), $bool, $expr);
        $expr->resolvedIntrinsic = $expr->compilerIntrinsic;

        return $bool;
    }

    $op = $expr->operator;

    if ($op === $state->instanceSelfMethod && $state->instanceSelfScheme !== null) {
        $env[$op] = $state->instanceSelfScheme;
    }

    $expr->resolvedIntrinsic = null;

    if (lookupConstructorMeta($state, $op) !== null) {
        $left = $expr->left;
        $right = $expr->right;
        $line = $expr->line;
        $col = $expr->col;
        $endCol = $expr->endCol;
        $surface = $expr;
        $expr = new Ast\Apply(
            new Ast\Apply(
                new Ast\ConstructorRef($op, $line, $col, $endCol),
                $left,
                $line,
                $col,
                $endCol,
            ),
            $right,
            $line,
            $col,
            $endCol,
        );

        return inferRewrittenInfix($state, $surface, $expr, $env);
    }

    if (isset($state->constraintMethods[$op])) {
        $left = $expr->left;
        $right = $expr->right;
        $surface = $expr;
        $expr = infixApplicationNode(
            $op,
            $left,
            $right,
            $expr->line,
            $expr->col,
            $expr->endCol,
        );

        return inferRewrittenInfix($state, $surface, $expr, $env);
    }

    if (! isClassMethodOperator($state, $op)
        && ! isset($state->intrinsicWrappers[$op])
        && ($state->resolveBinder($op) !== null || isset($env[$op]) || isset($state->env[$op]))) {
        $left = $expr->left;
        $right = $expr->right;
        $surface = $expr;
        // `xs `go` ys` where `go` is a local binding is a use of a value, not a
        // use of an operator: written as a variable, the binder it names is the
        // one recorded, so lowering applies that binding the way a prefix use
        // of it does.
        $callee = $state->resolveBinder($op) !== null
            ? new Ast\Variable($op, $expr->line, $expr->col, $expr->endCol)
            : new Ast\OperatorRef($op, $expr->line, $expr->col, $expr->endCol);
        $expr = new Ast\Apply(
            new Ast\Apply(
                $callee,
                $left,
                $expr->line,
                $expr->col,
                $expr->endCol,
            ),
            $right,
            $expr->line,
            $expr->col,
            $expr->endCol,
        );

        return inferRewrittenInfix($state, $surface, $expr, $env);
    }

    $leftType = inferExpr($state, $expr->left, $env);
    $rightType = inferExpr($state, $expr->right, $env);

    $opScheme = resolveBinderScheme($state, $op, $env) ?? $env[$op] ?? null;

    if ($opScheme === null && isset($state->env[$op])) {
        $opScheme = $state->env[$op];
    }

    if ($opScheme !== null) {
        $primop = instanceOperatorPrimop($state, $op, prune($state, $leftType), prune($state, $rightType));
        if ($primop !== null) {
            return applyOperatorPrimop($state, $expr, $primop, $leftType, $rightType);
        }

        $declaredPrimop = $state->intrinsicWrappers[$op] ?? null;
        if ($declaredPrimop !== null && ! isset($state->localDeclNames[$op])) {
            return applyOperatorPrimop($state, $expr, $declaredPrimop, $leftType, $rightType);
        }
    }

    if ($opScheme === null) {
        if (isset($state->classMethodAmbiguities[$op])) {
            throw typeFail($state, "ambiguous class method `{$op}`", $expr);
        }

        throw typeFail($state, "undefined operator `{$op}`", $expr);
    }

    $instantiated = instantiateScheme($state, $opScheme);
    $result = freshType($state);
    unify($state, $instantiated['type'], new TArrow($leftType, new TArrow($rightType, $result)), $expr);

    $classOperator = isClassMethodOperator($state, $op) || isset($state->constraintMethods[$op]);
    $constraints = $instantiated['dicts'];

    if ($classOperator && $constraints === []) {
        $primop = instanceOperatorPrimop(
            $state,
            $op,
            prune($state, $leftType),
            prune($state, $rightType),
        );
        if ($primop !== null) {
            return applyOperatorPrimop($state, $expr, $primop, $leftType, $rightType);
        }
    }

    if ($classOperator
        && $constraints !== []
        && isset($state->constraintMethodAmbiguities[$op])
        && operandTypeIsUnresolved($state, $leftType, $rightType)
        && constraintsResolvable($state, $constraints)
    ) {
        $chosen = constraintMethodForOperandTypes(
            $state,
            $op,
            prune($state, $leftType),
            prune($state, $rightType),
        );
        if ($chosen !== null) {
            $savedMethods = $state->constraintMethods;
            $savedAmbiguities = $state->constraintMethodAmbiguities;
            $state->constraintMethods[$op] = $chosen;
            unset($state->constraintMethodAmbiguities[$op]);

            try {
                return inferRewrittenInfixFromOperands($state, $expr, $op, $leftType, $rightType, $env, false);
            } finally {
                $state->constraintMethods = $savedMethods;
                $state->constraintMethodAmbiguities = $savedAmbiguities;
            }
        }
    }

    if ($classOperator
        && $constraints !== []
        && ! isset($state->constraintMethodAmbiguities[$op])
        && operandTypeIsUnresolved($state, $leftType, $rightType)
    ) {
        if (constraintsResolvable($state, $constraints)) {
            return inferRewrittenInfixFromOperands($state, $expr, $op, $leftType, $rightType, $env, false);
        }

        setPendingObligations($state, $expr, $instantiated['constraints'], $instantiated['dicts']);

        return $result;
    }

    if ($classOperator
        && (instanceHeadOperand($state, $op, $leftType, $rightType)
            || ($constraints !== []
                && ! operandTypeIsUnresolved($state, $leftType, $rightType)
                && constraintsResolvable($state, $constraints)))
    ) {
        return inferRewrittenInfixFromOperands($state, $expr, $op, $leftType, $rightType, $env, true);
    }

    if ($classOperator && $constraints !== []) {
        setPendingObligations($state, $expr, $instantiated['constraints'], $instantiated['dicts']);

        return $result;
    }

    return $result;
}

/**
 * Infer an operator use that was rewritten into a call, and mirror the call's
 * type onto the `Infix` node the rewrite replaced.
 *
 * The rewrite swaps the node in the tree it was handed, but a do block keeps a
 * second handle on the same node: its statement list holds the surface shape
 * while inference runs over the desugared tree. Passes that read the surface
 * tree (the IO boundary pass reads `>>=` there) need a type on the nodes they
 * hold, and the node they hold is the one the rewrite moved away from.
 */
function inferRewrittenInfix(TypeCheckState $state, Ast\AstNode $surface, Ast\Apply $call, array $env): Type
{
    $type = inferApplyAndElaborate($state, $call, $env);
    annotateExprType($state, $call, $type);
    copyInferredType($surface, $call);

    return $type;
}

/**
 * Rewrite an infix into the call it stands for, handing the call the operand types inference has.
 *
 * `inferInfix`'s fall-through infers both operands before it can decide whether the infix is a call
 * to an instance method, and the rewrite then runs the ordinary call path, which infers both of
 * them a second time. That second walk is the whole of the operand: in a right-nested chain --
 * which is exactly what a `do` block desugars into -- it covers every remaining statement at every
 * level, so typing a block of N statements cost a quadratic in N (a 1600-statement block took 158
 * seconds, the same program written as an explicit chain about two). The two types are handed to
 * `inferApply` instead; the call is built, parked and elaborated exactly as it was, and each
 * operand is inferred once.
 *
 * `$mirrorSurface` picks what the rewrite ends in, matching the site that asked for it: the sites
 * that replaced an infix with a call mirror the call's type onto the node the rewrite moved away
 * from, and the two that elaborate in place do not.
 */
function inferRewrittenInfixFromOperands(
    TypeCheckState $state,
    Ast\AstNode &$expr,
    string $op,
    Type $leftType,
    Type $rightType,
    array $env,
    bool $mirrorSurface,
): Type {
    $left = $expr->left;
    $right = $expr->right;
    $surface = $expr;
    $line = $expr->line;
    $col = $expr->col;
    $endCol = $expr->endCol;
    $expr = infixApplicationNode($op, $left, $right, $line, $col, $endCol);

    $state->knownOperandTypes[\spl_object_id($left)] = $leftType;
    $state->knownOperandTypes[\spl_object_id($right)] = $rightType;

    try {
        return $mirrorSurface
            ? inferRewrittenInfix($state, $surface, $expr, $env)
            : inferApplyAndElaborate($state, $expr, $env);
    } finally {
        unset(
            $state->knownOperandTypes[\spl_object_id($left)],
            $state->knownOperandTypes[\spl_object_id($right)],
        );
    }
}

function inferTuple(TypeCheckState $state, Ast\Tuple $expr, array $env, ?Type $expected = null): Type
{
    if (\count($expr->elements) === 0) {
        return new TUnit();
    }

    $elementExpectations = tupleElementExpectations($state, $expected, \count($expr->elements));
    $types = [];
    foreach ($expr->elements as $i => &$element) {
        $types[] = inferExpr($state, $element, $env, $elementExpectations[$i] ?? null);
    }
    unset($element);

    return new TCon('Tuple' . \count($types), $types);
}

/**
 * The type each element of a tuple is checked against, when the context names a
 * tuple of the same arity: `("a", "b") :: (Label, Label)` hands each literal
 * its element type, which is what lets a literal stand for a non-`String`
 * element. Any other expectation -- none, a variable, a different constructor --
 * leaves the elements to be inferred on their own.
 *
 * @return ?list<Type>
 */
function tupleElementExpectations(TypeCheckState $state, ?Type $expected, int $arity): ?array
{
    if ($expected === null) {
        return null;
    }

    $expected = prune($state, $expected);
    if (! $expected instanceof TCon
        || $expected->name !== 'Tuple' . $arity
        || \count($expected->args) !== $arity
    ) {
        return null;
    }

    return \array_values($expected->args);
}

function inferList(TypeCheckState $state, Ast\AstNode &$expr, array $env, ?Type $expected = null): Type
{
    if (! $expr instanceof Ast\ListLit) {
        throw typeFail($state, 'expected list literal', $expr);
    }

    if ($expected !== null) {
        $expected = prune($state, $expected);
        $method = classMethodWithRole($state, listLiteralRole());
        $class = classWithRole($state, listLiteralRole());
        if ($class === null && isset($state->classes['IsList'])) {
            $class = 'IsList';
        }
        if ($method === null && $class !== null && isset($state->classes[$class]['methods']['fromList'])) {
            $method = 'fromList';
        }
        $ordinary = $expected instanceof TVar
            || ($expected instanceof TCon && $expected->name === 'List' && \count($expected->args) === 1);

        if ($method !== null
            && $class !== null
            && isset($env[$method])
            && ! $ordinary
            && findProjectInstance($state, $class, $expected)
        ) {
            $call = new Ast\Apply(
                new Ast\Variable($method, $expr->line, $expr->col, $expr->endCol),
                $expr,
                $expr->line,
                $expr->col,
                $expr->endCol,
            );
            $type = inferApplyAndElaborate($state, $call, $env, $expected);
            $expr = $call;

            return $type;
        }
    }

    if (\count($expr->elements) === 0) {
        return new TCon('List', [freshType($state)]);
    }

    $elementExpected = listElementExpectation($state, $expected);
    $elemType = inferExpr($state, $expr->elements[0], $env, $elementExpected);
    for ($i = 1, $n = \count($expr->elements); $i < $n; ++$i) {
        unify($state, inferExpr($state, $expr->elements[$i], $env, $elementExpected), $elemType, $expr->elements[$i]);
    }

    return new TCon('List', [$elemType]);
}

/**
 * The element type a list's elements are checked against, when the context names
 * a list: `["a", "b"] :: [Tag]` hands every element `Tag`, so each literal is
 * converted through that type's own `fromString`.
 */
function listElementExpectation(TypeCheckState $state, ?Type $expected): ?Type
{
    if ($expected === null) {
        return null;
    }

    $expected = prune($state, $expected);
    if (! $expected instanceof TCon || $expected->name !== 'List' || \count($expected->args) !== 1) {
        return null;
    }

    return $expected->args[0];
}

function inferLambda(TypeCheckState $state, Ast\Lambda $expr, array $env, ?Type $expected = null): Type
{
    $expectedParams = [];
    $expectedBody = null;
    if ($expected !== null) {
        $cursor = prune($state, $expected);
        $covered = 0;
        while ($covered < \count($expr->params) && $cursor instanceof TArrow) {
            $expectedParams[] = $cursor->from;
            $cursor = $cursor->to;
            ++$covered;
        }
        if ($covered === \count($expr->params)) {
            $expectedBody = $cursor;
        } else {
            $expectedParams = [];
        }
    }

    $bodyExpected = $expectedBody ?? freshType($state);
    $bodyEnv = $env;
    $paramTypes = [];
    $paramPatterns = [];

    foreach ($expr->params as $param) {
        $pattern = $param instanceof Ast\LambdaParam ? $param->pattern : $param;
        if (! $pattern instanceof Ast\PatVar && ! $pattern instanceof Ast\PatWild) {
            throw typeFail($state, 'lambda parameters must be variables', $param);
        }
        $paramPatterns[] = $pattern;
    }
    assertParamListLinear($state, $paramPatterns);

    $state->pushBinderScope();

    try {
        foreach ($expr->params as $i => $param) {
            $pattern = $param instanceof Ast\LambdaParam ? $param->pattern : $param;

            $paramType = $param instanceof Ast\LambdaParam && $param->type !== null
                ? astType($state, $param->type)
                : ($expectedParams[$i] ?? freshType($state));
            if (isset($expectedParams[$i])) {
                unify($state, $paramType, $expectedParams[$i], $expr);
            }
            [, $bodyEnv] = bindPattern($state, $pattern, $paramType, $bodyEnv);
            $paramTypes[] = $paramType;
        }

        unify($state, inferExpr($state, $expr->body, $bodyEnv, $expectedBody), $bodyExpected);
    } finally {
        $state->popBinderScope();
    }

    $fnType = $bodyExpected;
    foreach (\array_reverse($paramTypes) as $paramType) {
        $fnType = new TArrow($paramType, $fnType);
    }

    return $fnType;
}

/**
 * Check a lambda against a type that takes dictionaries (`forall b. C b => b -> b`).
 *
 * The dictionary is a value the lambda receives, so it becomes the lambda's
 * leading parameter and the body is checked with the constraint as a given; the
 * parameter name is the evidence those method calls dispatch on. Checking under
 * the expected quantifier's skolems is what `unifyAgainstForall` does for a
 * value, and the lambda needs the same scope because its body may use the
 * dictionary at the binder's rigid type.
 */
function checkConstrainedLambda(TypeCheckState $state, Ast\Lambda $expr, array $env, Type $expected): void
{
    $savedScope = $state->skolemScope;
    $savedRigid = $state->rigidVars;
    $savedAmbient = $state->ambientConstraints;
    $savedByClass = $state->ambientConstraintsByClass;
    $mapping = [];
    $binders = [];
    $body = prune($state, $expected);

    try {
        while ($body instanceof TForall) {
            foreach ($body->binders as $binder) {
                $skolem = freshSkolem($state, $binder->name);
                $mapping[$binder->name] = $skolem;
                $state->rigidVars[$skolem->name] = true;
                $state->skolemScope[$binder->name] = $skolem->name;
                $binders[] = new ForallBinder($skolem->name, $binder->kind);
            }
            $body = $body->body;
        }
        $body = prune($state, substitute($body, $mapping));
        $written = [];
        $cursor = $body;
        while ($cursor instanceof TArrow
            && $cursor->from instanceof TCon
            && \str_starts_with($cursor->from->name, '__Dict_')
        ) {
            $written[] = new Ast\PendingConstraint(
                \substr($cursor->from->name, \strlen('__Dict_')),
                $cursor->from->args,
                '',
            );
            $cursor = prune($state, $cursor->to);
        }

        if ($written === []) {
            return;
        }

        $dictParams = [];
        $dictTypes = [];
        foreach (expandConstraintsWithSuperclasses($state, $written) as $given) {
            if (constraintIsErased($given)) {
                continue;
            }

            $state->ambientConstraints[] = $given;
            $state->ambientConstraintsByClass[$given->class][] = $given;
            $dictParams[] = new Ast\LambdaParam(new Ast\PatVar($given->evidence), null);
            $dictTypes[] = new TCon('__Dict_' . $given->class, $given->args);
        }

        $withDicts = $cursor;
        foreach (\array_reverse($dictTypes) as $dictType) {
            $withDicts = new TArrow($dictType, $withDicts);
        }

        $added = \count($dictParams) > 0 && \count($expr->params) >= \count($dictParams);
        if ($added) {
            foreach ($dictParams as $i => $param) {
                $existing = $expr->params[$i];
                $pattern = $existing instanceof Ast\LambdaParam ? $existing->pattern : $existing;
                if (! $pattern instanceof Ast\PatVar
                    || $pattern->name !== $param->pattern->name
                ) {
                    $added = false;

                    break;
                }
            }
        }

        if (! $added) {
            $expr->params = [...$dictParams, ...$expr->params];
        }

        inferLambda($state, $expr, $env, $withDicts);

        if ($dictParams !== []) {
            $expr->body = resolvePendingEvidenceInExpr($state, $expr->body);
        }
    } finally {
        $state->skolemScope = $savedScope;
        $state->rigidVars = $savedRigid;
        $state->ambientConstraints = $savedAmbient;
        $state->ambientConstraintsByClass = $savedByClass;
    }
}

function inferLet(TypeCheckState $state, Ast\LetExpr $expr, array $env, ?Type $expected = null): Type
{
    assertBindingGroupLinear($state, $expr->bindings);
    $state->pushBinderScope();

    try {
        $local = inferBindingGroups($state, $expr->bindings, $env, $expr->generalizeBindings);

        return inferExpr($state, $expr->body, $local, $expected);
    } finally {
        $state->popBinderScope();
    }
}

function inferWhere(TypeCheckState $state, Ast\Where $expr, array $env, ?Type $expected = null): Type
{
    assertBindingGroupLinear($state, $expr->bindings);
    $state->pushBinderScope();

    try {
        $local = inferBindingGroups($state, $expr->bindings, $env, true);

        return inferExpr($state, $expr->expr, $local, $expected);
    } finally {
        $state->popBinderScope();
    }
}

function inferCase(TypeCheckState $state, Ast\CaseExpr $expr, array $env, ?Type $expected = null): Type
{
    $scrutineeType = inferExpr($state, $expr->scrutinee, $env);
    $altEnvs = [];
    
    $altScopes = [];
    
    $altGadt = [];
    $outer = gadtPatternSnapshot($state);

    foreach ($expr->alts as $alt) {
        $altEnv = $env;
        assertPatternLinear($state, $alt->pattern);
        $state->pushBinderScope();

        try {
            freshType($state);
            [$_, $altEnv] = bindPattern($state, $alt->pattern, $scrutineeType, $altEnv, generalize: false);
            $altEnvs[] = $altEnv;
            $altScopes[] = $state->binderScopes[\count($state->binderScopes) - 1];
            $altGadt[] = gadtPatternSnapshot($state);
            $snap = $altGadt[\count($altGadt) - 1];
            if ($snap['equal'] !== $outer['equal']
                || $snap['gadtAmbient'] !== $outer['gadtAmbient']
                || $snap['ambient'] !== $outer['ambient']
                || $snap['rigid'] !== $outer['rigid']
            ) {
                $alt->gadtSnapshot = $snap;
            }
        } finally {
            $state->popBinderScope();
            gadtPatternRestore($state, $outer);
        }
    }

    if ($expr->exhaustiveCheck) {
        checkCaseExhaustiveness($state, $expr, $scrutineeType);
    }
    $expr->exhaustive = $expr->exhaustiveCheck
        && caseExhaustivenessProven($state, $expr, $scrutineeType);

    foreach ($expr->alts as $i => $alt) {
        gadtPatternRestore($state, $altGadt[$i]);
        $state->binderScopes[] = $altScopes[$i];
        try {
            $altEnvs[$i] = overloadedLiteralPatterns($state, $alt, $altEnvs[$i]);
            $altScopes[$i] = $state->binderScopes[\count($state->binderScopes) - 1];
        } finally {
            \array_pop($state->binderScopes);
            gadtPatternRestore($state, $outer);
        }
    }

    $result = $expected === null ? null : prune($state, $expected);
    foreach ($expr->alts as $i => $alt) {
        gadtPatternRestore($state, $altGadt[$i]);
        $state->binderScopes[] = $altScopes[$i];
        try {
            $expectedHere = $result === null ? null : prune($state, $result);
            $bodyType = inferExpr($state, $alt->body, $altEnvs[$i], $expectedHere);
            if ($result === null) {
                $result = $bodyType;
            } else {
                unify($state, $bodyType, $expectedHere, $alt->body);
            }
        } finally {
            \array_pop($state->binderScopes);
            gadtPatternRestore($state, $outer);
        }
    }

    return $result ?? new TUnit();
}

function inferGuards(TypeCheckState $state, Ast\GuardsExpr $expr, array $env, ?Type $expected = null): Type
{
    $result = $expected === null ? null : prune($state, $expected);
    foreach ($expr->clauses as $clause) {
        $guardType = inferExpr($state, $clause->guard, $env);
        unify($state, $guardType, new TCon('Bool'), $clause->guard);
        $expectedHere = $result === null ? null : prune($state, $result);
        $bodyType = inferExpr($state, $clause->body, $env, $expectedHere);
        if ($result === null) {
            $result = $bodyType;
        } else {
            unify($state, $bodyType, $expectedHere, $clause->body);
        }
    }

    return $result ?? new TUnit();
}

function describeUnresolvedConstraints(TypeCheckState $state, array $constraints): string
{
    $rendered = [];
    foreach ($constraints as $constraint) {
        $class = $constraint->class;
        if ($class === null) {
            continue;
        }
        $args = \array_map(
            static fn (Type $arg): Type => prune($state, $arg),
            $constraint->args,
        );
        if (isCoercionClass($class) && \count($args) === 2) {
            return coercionMessage($state, $args);
        }
        $rename = friendlyTypeVarNames($args);
        $parts = \array_map(static fn (Type $arg): string => typeToStringArgument($arg, $rename), $args);
        $rendered[$class . ' ' . \implode(' ', $parts)] = $class . (($parts === []) ? '' : ' ' . \implode(' ', $parts));
    }

    if ($rendered === []) {
        return 'unresolved type class constraint';
    }

    $list = \array_values($rendered);
    $noun = \count($list) === 1 ? 'constraint' : 'constraints';

    return "unresolved type class {$noun}: `" . \implode('`, `', $list) . '`';
}

/**
 * Refuse an expression tree that still carries an unresolved obligation.
 */
function assertNoPendingConstraintsInExpr(TypeCheckState $state, Ast\AstNode $expr, ?Ast\AstNode $at = null): void
{
    solveDeferredCoercionsInExpr($state, $expr);

    walkAstValues($expr, static function (Ast\AstNode $node) use ($state, $at): void {
        $pending = pendingConstraintsOf($state, $node);
        if ($pending === []) {
            return;
        }
        $pending = \array_values(\array_filter(
            $pending,
            static fn (Ast\PendingConstraint $constraint): bool => !(constraintIsErased($constraint) && erasedConstraintSatisfied($state, $constraint)),
        ));
        if ($pending === []) {
            return;
        }

        throw typeFail($state, describeUnresolvedConstraints($state, $pending), $at ?? $node);
    });
}

function unifyCaseBranches(TypeCheckState $state, Type $left, Type $right, Ast\AstNode $at): void
{
    $saved = $state->unifyMessage;
    $state->unifyMessage = static function (Type $l, Type $r): string {
        $rename = friendlyTypeVarNames([$l, $r]);

        return 'case branches disagree: expected `'
            . typeToString($r, $rename) . '`, found `' . typeToString($l, $rename) . '`';
    };

    try {
        unify($state, $left, $right, $at);
    } finally {
        $state->unifyMessage = $saved;
    }
}

function inferRecordCon(TypeCheckState $state, Ast\RecordCon $expr, array $env): Type
{
    $scheme = null;
    if (\str_contains($expr->name, '.')) {
        $separator = \strrpos($expr->name, '.');
        $prefix = \substr($expr->name, 0, $separator);
        $local = \substr($expr->name, $separator + 1);
        if (! isset($state->qualifiedModules[$prefix])) {
            throw typeFail(
                $state,
                appendDidYouMean(
                    "unknown module prefix `{$prefix}`",
                    $prefix,
                    \array_keys($state->qualifiedModules),
                ),
                $expr,
            );
        }
        $meta = null;
        foreach ($state->qualifiedData[$prefix] ?? [] as $dataName => $info) {
            if (! \is_array($info) || ! isset($info['constructors'][$local])) {
                continue;
            }
            $meta = ['dataName' => $dataName, ...$info['constructors'][$local]];
            $declaring = $info['declaringModule'] ?? ($info['result'] ?? null)?->module ?? null;
            if (! \is_string($declaring) || $declaring === '') {
                $declaring = $state->qualifiedModules[$prefix] ?? null;
            }
            if (\is_string($declaring) && $declaring !== '') {
                $expr->resolvedOrigin = resolvedSymbol($declaring, $constructorName = ($info['constructors'][$local]['aliasOf'] ?? $local));
            }
            break;
        }
        if ($meta === null) {
            $meta = lookupConstructorMeta($state, $local)
                ?? throw typeFail($state, "unknown constructor {$expr->name}", $expr);
        }
        $scheme = $state->qualifiedEnv[$prefix][$local]
            ?? $state->env[$local]
            ?? throw typeFail($state, "unknown constructor {$expr->name}", $expr);
        $expr->name = $local;
        $expr->resolvedFieldOrder = $meta['fields'] ?? null;
    } else {
        $meta = lookupConstructorMeta($state, $expr->name)
            ?? throw typeFail($state, "unknown constructor {$expr->name}", $expr);
        $expr->resolvedFieldOrder = $meta['fields'] ?? null;
    }
    recordValueFields($state, $expr, $meta);

    $scheme ??= $state->env[$expr->name]
        ?? throw typeFail($state, "unknown constructor {$expr->name}", $expr);
    $instantiated = instantiateScheme($state, $scheme);
    $type = $instantiated['type'];
    $fieldTypes = [];
    while ($type instanceof TArrow) {
        $fieldTypes[] = $type->from;
        $type = $type->to;
    }
    $resultType = $type;

    $surfaceNames = $meta['surfaceFieldNames'] ?? $meta['fields'];
    foreach ($surfaceNames as $i => $fieldName) {
        // Infer the field expression in place. A check may replace the node it is
        // handed (`Set.empty` becomes the qualified reference it spells), and a copy
        // of the node drops that rewrite: the tree would still carry a bare field
        // access that lowering cannot type.
        $index = recordValueFieldIndex($expr, $fieldName);
        $fieldExpr = &$expr->fields[$index]->expr;
        unify($state, inferExpr($state, $fieldExpr, $env, $fieldTypes[$i]), $fieldTypes[$i], $fieldExpr);
        unset($fieldExpr);
    }

    if ($instantiated['constraints'] !== []) {
        setPendingObligations($state, $expr, $instantiated['constraints']);
    }

    return $resultType;
}

function instantiateConstructorTypes(TypeCheckState $state, string $ctorName, ?string $preferredModule = null): array
{
    $ctorScheme = $state->env[$ctorName] ?? null;
    if ($ctorScheme === null) {
        foreach ($state->qualifiedEnv as $prefix => $entries) {
            $candidate = $entries[$ctorName] ?? null;
            if ($candidate === null) {
                continue;
            }
            $origin = $state->qualifiedOrigins[$prefix][$ctorName]['module'] ?? null;
            if ($preferredModule !== null && $origin === $preferredModule) {
                $ctorScheme = $candidate;
                break;
            }
            $ctorScheme ??= $candidate;
        }
    }
    $ctorScheme ??= throw typeFail($state, "unknown constructor {$ctorName}");
    $type = instantiate($state, $ctorScheme);
    $fieldTypes = [];
    while ($type instanceof TArrow) {
        $fieldTypes[] = $type->from;
        $type = $type->to;
    }

    return [$fieldTypes, $type];
}

function &recordValueFieldExpr(Ast\RecordCon $expr, string $fieldName): Ast\AstNode
{
    return $expr->fields[recordValueFieldIndex($expr, $fieldName)]->expr;
}

function recordValueFieldIndex(Ast\RecordCon $expr, string $fieldName): int
{
    foreach ($expr->fields as $index => $field) {
        if ($field->name === $fieldName) {
            return $index;
        }
    }

    throw new \LogicException("missing record field `{$fieldName}`");
}

function inferQualifiedRef(TypeCheckState $state, Ast\QualifiedRef $expr, array $env): Type
{
    $module = $expr->module;
    $name = $expr->name;
    $origin = $state->qualifiedOrigins[$module][$name] ?? null;
    if ($origin !== null) {
        $scheme = $state->qualifiedEnv[$module][$name]
            ?? $env[$name]
            ?? throw typeFail($state, "undefined name `{$origin['module']}.{$name}`", $expr);
        $expr->backendResolved = resolvedSymbol($origin['module'], $origin['phpName']);
        if (isset($state->intrinsicWrappers[$name])) {
            $expr->intrinsicWrapper = $state->intrinsicWrappers[$name];
        }

        return instantiateQualifiedScheme($state, $expr, $scheme);
    }

    $originModule = $state->qualifiedModules[$module] ?? null;
    if ($originModule === null) {
        throw typeFail(
            $state,
            appendDidYouMean(
                "unknown module prefix `{$module}`",
                $module,
                \array_keys($state->qualifiedModules),
            ),
            $expr,
        );
    }

    $scheme = $state->qualifiedEnv[$module][$name]
        ?? $env[$name]
        ?? throw typeFail($state, "undefined name `{$originModule}.{$name}`", $expr);
    $expr->backendResolved = resolvedSymbol($originModule, $name);
    if (isset($state->intrinsicWrappers[$name])) {
        $expr->intrinsicWrapper = $state->intrinsicWrappers[$name];
    }

    return instantiateQualifiedScheme($state, $expr, $scheme);
}

/**
 * Instantiate a qualified reference's scheme and keep the constraints on the
 * node. A qualified name is a value like any other, so `Mod.constrained` used
 * as an argument still has to carry its dictionaries to the use site
 * (`tryResolveValueEvidence` reads them off the node); dropping them here left
 * the call with a bare function value, e.g. Data.List.NonEmpty's
 * `liftList (DL.sort)`. `inferVariable` has always done this.
 */
function instantiateQualifiedScheme(TypeCheckState $state, Ast\QualifiedRef $expr, Scheme $scheme): Type
{
    $instantiated = instantiateScheme($state, $scheme);
    if ($instantiated['constraints'] !== []) {
        setPendingObligations($state, $expr, $instantiated['constraints'], $instantiated['dicts']);
    }

    return $instantiated['type'];
}

function inferFieldAccess(TypeCheckState $state, Ast\AstNode &$expr, array $env): Type
{
    if (! $expr instanceof Ast\FieldAccess) {
        throw typeFail($state, 'expected field_access', $expr);
    }

    $object = $expr->object;
    if (($object instanceof Ast\ConstructorRef || $object instanceof Ast\Variable)
        && isset($state->qualifiedModules[$object->name])) {
        $expr = new Ast\QualifiedRef($object->name, $expr->field, $object->line, $object->col, $object->endCol);

        return inferQualifiedRef($state, $expr, $env);
    }

    $objectType = prune($state, inferExpr($state, $expr->object, $env));

    if ($objectType instanceof TCon && isset($state->data[$objectType->name])) {
        $fieldInfo = lookupFieldOnType($state, $objectType->name, $expr->field)
            ?? throw typeFail(
                $state,
                appendDidYouMean(
                    "record type `{$objectType->name}` has no field `{$expr->field}`",
                    $expr->field,
                    recordFieldNames($state, $objectType->name),
                ),
                $expr,
            );
        annotateFieldAccess($state, $expr, $objectType->name, $fieldInfo['fieldIndex']);

        return instantiateFieldTypeForObject($state, $objectType, $fieldInfo['type']);
    }

    $candidates = fieldCandidates($state, $expr->field);
    if ($candidates === []) {
        throw typeFail(
            $state,
            appendDidYouMean(
                "unknown field `{$expr->field}`",
                $expr->field,
                allFieldNames($state),
            ),
            $expr,
        );
    }

    if ($objectType instanceof TVar) {
        if (\count($candidates) === 1) {
            $candidate = $candidates[0];
            $freshDataType = freshDataTypeFromName($state, $candidate['dataName']);
            unify($state, $objectType, $freshDataType, $expr->object);
            annotateFieldAccess($state, $expr, $candidate['dataName'], $candidate['fieldIndex']);

            return instantiateFieldTypeForObject($state, $freshDataType, $candidate['type']);
        }

        throw typeFail(
            $state,
            "ambiguous field `{$expr->field}`; add a type signature",
            $expr,
        );
    }

    throw typeFail(
        $state,
        'field access requires a record value, found `' . typeToString($objectType, friendlyTypeVarNames([$objectType])) . '`',
        $expr,
    );
}

/**
 * The data declaration a constant type head names, using its declaring module
 * when it is known so a hidden or shadowed imported type resolves to itself.
 *
 * @return ?array<string, mixed>
 */
function dataInfoForType(TypeCheckState $state, TCon $type): ?array
{
    if (\is_string($type->module) && $type->module !== ''
        && isset($state->moduleData[$type->module][$type->name])
    ) {
        return $state->moduleData[$type->module][$type->name];
    }

    return $state->data[$type->name] ?? null;
}

/**
 * `r { f = e }`: the receiver with the named fields replaced, and the receiver's
 * own type.
 *
 * The written fields name the constructor to rebuild; the fields the update does
 * not mention are read back off the receiver at each constructor position (IR
 * lowering does that from the constructor it is told here).
 */
function inferRecordUpdate(TypeCheckState $state, Ast\RecordUpdate $expr, array $env): Type
{
    if ($expr->fields === [] && ! $expr->wildcard) {
        throw typeFail($state, 'a record update names at least one field', $expr);
    }

    $objectType = prune($state, inferExpr($state, $expr->object, $env));
    if ($objectType instanceof TVar) {
        $objectType = resolveRecordUpdateReceiver($state, $expr, $objectType);
    }

    $data = $objectType instanceof TCon ? dataInfoForType($state, $objectType) : null;
    if ($data === null) {
        throw typeFail(
            $state,
            'record update requires a record value, found `'
                . typeToString($objectType, friendlyTypeVarNames([$objectType])) . '`',
            $expr,
        );
    }

    $dataName = $objectType->name;
    [$constructor, $positions] = recordUpdateConstructor($state, $expr, $dataName, $data);
    $expr->constructor = $constructor;
    $expr->resolvedFieldOrder = $data['constructors'][$constructor]['fields'] ?? null;
    $expr->fieldOnNewtype = (bool) ($data['newtype'] ?? false);
    $declaringModule = $data['declaringModule'] ?? ($data['result'] ?? null)?->module ?? $objectType->module;

    if ($expr->wildcard) {
        // `r {x = e, ..}` names the fields it changes and takes the rest from the
        // variables of the same name, the way `Foo{x = e, ..}` does. Spelling
        // them out keeps the rest of the pipeline unaware of the shorthand.
        $expr->wildcard = false;
        $written = [];
        foreach ($expr->fields as $field) {
            $written[$field->name] = true;
        }
        foreach (\array_keys($positions) as $fieldName) {
            if (isset($written[$fieldName])) {
                continue;
            }
            $expr->fields[] = new Ast\RecordField(
                $fieldName,
                new Ast\Variable($fieldName, $expr->line, $expr->col, $expr->endCol),
                $expr->line,
                $expr->col,
                $expr->endCol,
            );
        }
    }

    [$fieldTypes, $resultType] = instantiateConstructorTypes(
        $state,
        $constructor,
        \is_string($declaringModule) && $declaringModule !== '' ? $declaringModule : null,
    );
    unify($state, $resultType, $objectType, $expr->object);
    foreach ($expr->fields as $field) {
        $type = $fieldTypes[$positions[$field->name]];
        unify($state, inferExpr($state, $field->expr, $env), $type, $field->expr);
    }

    return $objectType;
}

/**
 * A receiver whose type is not known yet is pinned by the fields the update names,
 * the same way a projection is: the record that has them all is the record here.
 *
 * @return TCon
 */
function resolveRecordUpdateReceiver(TypeCheckState $state, Ast\RecordUpdate $expr, TVar $objectType): Type
{
    if ($expr->fields === []) {
        throw typeFail($state, 'a record update with `..` and no field needs a known record type; add a type signature', $expr);
    }

    $candidates = null;
    foreach ($expr->fields as $field) {
        $here = [];
        foreach (fieldCandidates($state, $field->name) as $candidate) {
            $here[$candidate['dataName']] = true;
        }
        $candidates = $candidates === null ? $here : \array_intersect_key($candidates, $here);
    }

    $names = \array_keys($candidates ?? []);
    if (\count($names) === 1) {
        $fresh = freshDataTypeFromName($state, $names[0]);
        unify($state, $objectType, $fresh, $expr->object);

        return $fresh;
    }

    $first = $expr->fields[0];
    if ($names === []) {
        throw typeFail(
            $state,
            appendDidYouMean(
                "unknown field `{$first->name}`",
                $first->name,
                allFieldNames($state),
            ),
            $expr,
        );
    }

    throw typeFail(
        $state,
        "ambiguous record update: `{$first->name}` is a field of " . \implode(' and ', $names)
            . '; add a type signature',
        $expr,
    );
}

/**
 * The constructor an update rebuilds, and each written field's position in it.
 *
 * A field name can be shared by records, and by constructors of one record, so
 * the update's own field names pick the constructor — the one that carries every
 * one of them. It has to be the type's only constructor: the answer to "what does
 * the receiver look like now" has to hold for the value that arrives at runtime,
 * and with a second constructor it cannot. `base` reaches for a selector and
 * raises when the value was built by the other one; Moggi refuses the shape at
 * compile time, which is the whole point of not having a runtime case for it.
 *
 * @return array{0: string, 1: array<string, int>}
 */
function recordUpdateConstructor(TypeCheckState $state, Ast\RecordUpdate $expr, string $dataName, ?array $data = null): array
{
    $data ??= $state->data[$dataName];
    $carrying = [];
    foreach ($data['constructors'] as $constructor => $ctor) {
        $positions = [];
        foreach ($ctor['fields'] as $position => $name) {
            if ($name !== null && $name !== '') {
                $positions[$name] = $position;
            }
        }

        $holds = true;
        foreach ($expr->fields as $field) {
            if (! isset($positions[$field->name])) {
                $holds = false;

                break;
            }
        }

        if ($holds) {
            $carrying[] = [$constructor, $positions];
        }
    }

    if ($carrying === []) {
        $known = recordFieldNames($state, $dataName);
        foreach ($expr->fields as $field) {
            if (! \in_array($field->name, $known, true)) {
                throw typeFail(
                    $state,
                    appendDidYouMean(
                        "record type `{$dataName}` has no field `{$field->name}`",
                        $field->name,
                        $known,
                    ),
                    $expr,
                );
            }
        }

        throw typeFail(
            $state,
            'no constructor of `' . $dataName . '` carries every field the update names: `'
                . \implode('`, `', \array_map(static fn (Ast\RecordField $f): string => $f->name, $expr->fields))
                . '`',
            $expr,
        );
    }

    $constructors = \array_keys($data['constructors']);
    if (\count($carrying) > 1 || \count($constructors) > 1) {
        throw typeFail(
            $state,
            "record update needs a `{$dataName}` with one constructor, but it has: `"
                . \implode('`, `', $constructors) . '`',
            $expr,
        );
    }

    return $carrying[0];
}
