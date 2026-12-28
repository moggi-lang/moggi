<?php declare(strict_types=1);

namespace Moggi\Semantics\Types;

use Moggi\Semantics\Kinds;
use Moggi\Semantics\TypeExpr\Scheme;
use Moggi\Semantics\TypeExpr\TArrow;
use Moggi\Semantics\TypeExpr\TCon;
use Moggi\Semantics\TypeExpr\TNatLit;
use Moggi\Semantics\TypeExpr\TPromoted;
use Moggi\Semantics\TypeExpr\TCharLit;
use Moggi\Semantics\TypeExpr\TStringLit;
use Moggi\Semantics\TypeExpr\TUnit;
use Moggi\Semantics\TypeExpr\TVar;
use Moggi\Semantics\TypeExpr\TVarApp;
use Moggi\Semantics\TypeExpr\Type;
use Moggi\Syntax\Ast;
use Moggi\Syntax\Ast\AstNode;

use function Moggi\Semantics\TypeExpr\scheme;
use function Moggi\Errors\appendDidYouMean;

require_once __DIR__ . '/type_core.php';

/**
 * Instantiate one declared instance-context argument at a wanted instance head.
 *
 * The instance's own head variables are what a context constraint is written
 * in terms of (`Eq a` on `Eq (Pair a)`, used at `Pair t` needs `Eq t`), and they
 * bind *inside* the argument, not only when the argument is a bare variable.
 * The class-parameter mapping is deliberately not consulted: for a
 * single-parameter class it names the whole head, so `Pair a` would come back as
 * `Pair (Pair t)` and the instance would appear to require itself.
 *
 * @param array<string, Type> $headVars
 */
function instantiateContextArg(TypeCheckState $state, Ast\AstNode $arg, array $headVars, bool $allowUnknownContextTypes = true): Type
{
    if ($headVars !== []
        && ($arg instanceof Ast\TypeVar || $arg instanceof Ast\TypeKindAnnot)
        && isset($headVars[$arg->name])) {
        return prune($state, $headVars[$arg->name]);
    }

    if ($headVars !== []) {
        $arg = substituteInstanceTypeAst($arg, $headVars);
    }

    return prune($state, $allowUnknownContextTypes
        ? astTypeWithInstanceContextScope($state, $arg)
        : astType($state, $arg));
}

/**
 * Resolve an instance context type whose spelling may live in the instance's
 * declaring module, not in the module using the instance.
 *
 * The project instance table is flat, so a context like the derived
 * `Applicative (WriterT (Endo Config, [SpecTree a]) ...)` reaches a module that
 * only sees the instance's head and never imported `Config` or `SpecTree`.
 * Give each unknown constructor a temporary kind of the arity its syntax uses;
 * the type is only compared structurally afterwards.
 */
function astTypeWithInstanceContextScope(TypeCheckState $state, Ast\TypeNode $arg): Type
{
    $arities = [];
    contextTypeConArities($arg, $arities);
    $injected = [];
    $primitiveTypes = \Moggi\Semantics\IntrinsicRegistry\allPrimitiveTypeTable();
    foreach ($arities as $name => $arity) {
        $canonical = Kinds\canonicalTypeConName($name);
        if (isset($state->kindEnv[$canonical])
            || isset($state->kindEnv[$name])
            || isset($state->data[$name])
            || isset($state->typeSynonyms[$name])
            || isset($state->supportTypes[$name])
            || isset($state->declaredTypeNames[$name])
            || isset($primitiveTypes[$name])
        ) {
            continue;
        }
        $injected[$name] = $canonical;
        $kind = new Kinds\KType();
        for ($i = 0; $i < $arity; ++$i) {
            $kind = new Kinds\KArrow(Kinds\freshStateKindVar($state), $kind);
        }
        $state->kindEnv[$name] = $kind;
        $state->kindEnv[$canonical] = $kind;
    }

    try {
        return astType($state, $arg);
    } finally {
        foreach ($injected as $name => $canonical) {
            unset($state->kindEnv[$name], $state->kindEnv[$canonical]);
        }
    }
}

/** @param array<string, int> $arities */
function contextTypeConArities(Ast\AstNode $node, array &$arities): void
{
    if ($node instanceof Ast\TypeApp) {
        $head = $node->con;
        $applied = \count($node->args);
        while ($head instanceof Ast\TypeApp) {
            $applied += \count($head->args);
            $head = $head->con;
        }
        if ($head instanceof Ast\TypeCon) {
            $arities[$head->name] = \max($arities[$head->name] ?? 0, $applied);
        }
        contextTypeConArities($node->con, $arities);
        foreach ($node->args as $sub) {
            contextTypeConArities($sub, $arities);
        }

        return;
    }

    if ($node instanceof Ast\TypeCon) {
        $arities[$node->name] = $arities[$node->name] ?? 0;

        return;
    }

    if ($node instanceof Ast\TypeArrow) {
        contextTypeConArities($node->from, $arities);
        contextTypeConArities($node->to, $arities);

        return;
    }

    if ($node instanceof Ast\TypeConstrained) {
        foreach ($node->constraints as $constraint) {
            contextTypeConArities($constraint, $arities);
        }
        contextTypeConArities($node->body, $arities);

        return;
    }

    if ($node instanceof Ast\TypeForall) {
        contextTypeConArities($node->body, $arities);
    }
}

/**
 * Rewrite `$expr` in place into an {@see Ast\EvidenceMethod} for a resolved
 * class-method reference
 *
 * @param array{class: string, method: string, evidence: string, type?: Type, constraintHead?: Type, implicit?: bool, instanceHeadAst?: Ast\TypeNode, contextEvidence?: list<AstNode>} $info
 */
function applyEvidenceMethodInfo(TypeCheckState $state, Ast\AstNode &$expr, array $info): void
{
    $methodType = $info['type'] ?? ($state->classes[$info['class']]['methods'][$info['method']]['type'] ?? null);
    $methodUserConstraints = $info['userConstraints']
        ?? ($state->classes[$info['class']]['methods'][$info['method']]['userConstraints'] ?? []);
    $methodNullary = $methodType !== null
        && ! (peelForalls(prune($state, $methodType)) instanceof TArrow);

    $instanceHeadAst = ($info['implicit'] ?? false)
        ? ($info['instanceHeadAst'] ?? null)
        : null;

    $method = new Ast\EvidenceMethod(
        $info['class'],
        $info['method'],
        $info['evidence'],
        $methodNullary,
        $instanceHeadAst,
        $info['contextEvidence'] ?? [],
        $expr->line,
        $expr->col,
        $expr->endCol,
        classMethodRole($state, $info['class'], $info['method']),
        methodValueArity($state, $methodType, $methodUserConstraints),
    );
    setPendingObligations($state, $method, pendingConstraintsOf($state, $expr));
    $method->evidenceModule = $info['instanceModule'] ?? null;
    copyInferredType($method, $expr);
    $expr = $method;
}

/**
 * Counts method value arguments, excluding dictionary arrows but including
 * user constraints expanded through superclasses. Uses the general method
 * type, not its instantiation, so function-valued result variables don't
 * inflate the arity. Must match the arguments carried by `DictCall` so
 * lowering can distinguish method arguments from result applications.
 *
 * @param list<Ast\PendingConstraint> $userConstraints
 */
function methodValueArity(TypeCheckState $state, ?Type $methodType, array $userConstraints): ?int
{
    if ($methodType === null) {
        return null;
    }
    $type = peelForalls(prune($state, $methodType));
    while ($type instanceof TArrow
        && $type->from instanceof TCon
        && \str_starts_with($type->from->name, '__Dict_')) {
        $type = prune($state, $type->to);
    }
    $arity = \count(dictionaryConstraints(expandConstraintsWithSuperclasses($state, $userConstraints)));
    while (true) {
        $type = prune($state, $type);
        if (! ($type instanceof TArrow)) {
            return $arity;
        }
        $type = $type->to;
        ++$arity;
    }
}

/**
 * @return array{0: list<Ast\TypeNode>, 1: Ast\TypeNode}
 */
function splitTypeAst(Ast\TypeNode $type): array
{
    if ($type instanceof Ast\TypeConstrained) {
        if ($type->body instanceof Ast\TypeConstrained) {
            [$inner, $body] = splitTypeAst($type->body);

            return [\array_merge($type->constraints, $inner), $body];
        }

        return [$type->constraints, $type->body];
    }

    if ($type instanceof Ast\TypeForall) {
        [$constraints, $body] = splitTypeAst($type->body);
        if ($constraints !== []) {
            return [
                $constraints,
                new Ast\TypeForall($type->binders, $type->kinds, $body, $type->line, $type->col, $type->endCol),
            ];
        }
    }

    return [[], $type];
}

/**
 * Whether a written constraint is `base`'s `TypeError <message>`.
 *
 * `TypeError` is a type family of kind `Constraint`, not a class: it has no
 * dictionary and no instances, so a context cannot solve it the way it solves a
 * class. An instance may still require it -- `instance TypeError msg => C T` --
 * and that instance matches every head it would otherwise match; the message is
 * reported when the instance is used, which is when GHC reports it too. A class
 * the program declares under the same name keeps winning, as in GHC.
 */
function isTypeErrorMessageConstraint(TypeCheckState $state, Ast\TypeNode $constraint): bool
{
    return $constraint instanceof Ast\TypeApp
        && $constraint->con instanceof Ast\TypeCon
        && $constraint->con->name === 'TypeError'
        && ! isset($state->classes['TypeError']);
}

/**
 * Check one `TypeError` constraint's one argument: a message of kind
 * `ErrorMessage`, returned as the constraint's argument.
 */
function assertTypeErrorMessageArgument(TypeCheckState $state, Ast\TypeApp $constraint, AstNode $at): Type
{
    if (\count($constraint->args) !== 1) {
        throw typeFail($state, '`TypeError` takes exactly one error message', $at);
    }

    $message = prune($state, astType($state, $constraint->args[0]));
    $expected = new Kinds\KCon('ErrorMessage');

    // A message written as a bare variable (`forall m. TypeError m => …`) gets
    // its kind from this position, as it does in GHC; nothing else in the
    // signature can fix it.
    if ($message instanceof TVar && ! isset($state->varKinds[$message->name])) {
        $state->varKinds[$message->name] = $expected;

        return $message;
    }

    Kinds\assertKind($state, $message, $expected, $state->varKinds, $constraint->args[0]);

    return $message;
}

/**
 * @param list<Ast\TypeNode> $constraints
 * @return list<Ast\PendingConstraint>
 */
function parseConstraints(TypeCheckState $state, array $constraints, ?AstNode $at = null): array
{
    $parsed = [];
    foreach ($constraints as $i => $constraint) {
        if ($constraint instanceof Ast\TypeForall) {
            $constraint = openQuantifiedConstraint($state, $constraint, $at);
        }

        // A synonym over an equality (`type IsDivisibleBy8 n = IsDiv8 n n ~
        // 'True`) names a constraint: replace it with the constraint it stands
        // for and read that, exactly as GHC expands a constraint synonym.
        $expanded = expandConstraintSynonym($state, $constraint, $at);
        if ($expanded !== null) {
            $parsed = [...$parsed, ...parseConstraints($state, [$expanded], $at)];

            continue;
        }

        if ($constraint instanceof Ast\TypeCon || $constraint instanceof Ast\TypeQualified) {
            $className = $constraint->name;
            $classInfo = $state->classes[$className]
                ?? throw typeFail($state, "unknown class `{$className}` in constraint", $at);
            if (\count($classInfo['params']) !== 0) {
                throw typeFail($state, "class `{$className}` applied to too few arguments", $at ?? $constraint);
            }
            $parsed[] = new Ast\PendingConstraint(
                $className,
                [],
                evidenceParamName($className, $i),
            );

            continue;
        }

        if (! $constraint instanceof Ast\TypeApp
            || (! $constraint->con instanceof Ast\TypeCon
                && ! $constraint->con instanceof Ast\TypeQualified)
        ) {
            throw typeFail($state, 'constraint must be a class application', $at);
        }

        if (($constraint->con->name === '~' || $constraint->con->name === '~~')
            && ! isset($state->classes[$constraint->con->name])
        ) {
            assertEqualityConstraintHolds($state, $constraint, $at);

            continue;
        }

        // `TypeError msg` names a family of kind `Constraint`, not a class: it
        // has no dictionary, so a context that names it can never be satisfied
        // by a caller. GHC checks a written signature's constraints when it
        // checks the binding and reports the message there, and so does this.
        // (An instance context is different -- instances are not checked for
        // satisfiability -- and is handled by the instance code.)
        if (isTypeErrorMessageConstraint($state, $constraint)) {
            $message = assertTypeErrorMessageArgument($state, $constraint, $at ?? $constraint);

            throw typeFail(
                $state,
                renderTypeErrorMessage($message) ?? typeToString($message),
                $constraint,
            );
        }

        $className = $constraint->con->name;
        if (! isset($state->classes[$className])) {
            throw typeFail(
                $state,
                appendDidYouMean(
                    "unknown class `{$className}` in constraint",
                    $className,
                    \array_keys($state->classes),
                ),
                $at,
            );
        }

        $classInfo = $state->classes[$className];
        assertConstraintArity($state, $className, $classInfo, $constraint, $at);
        $savedVarKinds = [];
        foreach ($classInfo['params'] as $j => $param) {
            $savedVarKinds[$param['name']] = $state->varKinds[$param['name']] ?? null;
            // A parameter written `(f :: k -> Type)` publishes a generalised
            // kind; this constraint is one use of it, so it reads an
            // instantiation of its own. Storing the declaration's own variable
            // would let the first use fix the class to one kind
            // (`TestEquality SSymbol` would then reject `SChar`).
            $state->varKinds[$param['name']] = Kinds\instantiateKindVars(
                $state,
                Kinds\classParamKind($state, $param, $at),
            );
        }

        $args = [];
        foreach ($classInfo['params'] as $j => $param) {
            $argAst = $constraint->args[$j] ?? throw typeFail($state, "class `{$className}` applied to too few arguments", $at);
            $args[] = astType($state, $argAst);
        }

        foreach ($savedVarKinds as $name => $kind) {
            if ($kind === null) {
                unset($state->varKinds[$name]);

                continue;
            }

            $state->varKinds[$name] = $kind;
        }

        $parsed[] = new Ast\PendingConstraint(
            $className,
            $args,
            evidenceParamName($className, $i),
        );
    }

    return $parsed;
}

/**
 * The constraint a written constraint synonym stands for, or nothing when the
 * constraint is not one.
 *
 * Substituting into the stored syntax (rather than elaborating the synonym to a
 * type first) is what lets the right-hand side be an equality: `~` has no type
 * constructor meaning, so it is read by {@see parseConstraints} itself.
 */
function expandConstraintSynonym(
    TypeCheckState $state,
    Ast\TypeNode $constraint,
    ?AstNode $at = null,
): ?Ast\TypeNode {
    $name = null;
    $args = [];
    if ($constraint instanceof Ast\TypeCon) {
        $name = $constraint->name;
    } elseif ($constraint instanceof Ast\TypeApp && $constraint->con instanceof Ast\TypeCon) {
        $name = $constraint->con->name;
        $args = $constraint->args;
    }

    if ($name === null || isset($state->classes[$name])) {
        return null;
    }

    $synonym = $state->typeSynonyms[$name] ?? null;
    if ($synonym === null
        || ! ($synonym['constraint'] ?? false)
        || isset($synonym['family'])
    ) {
        return null;
    }

    $params = $synonym['params'];
    if (\count($args) !== \count($params)) {
        throw typeFail(
            $state,
            "constraint synonym `{$name}` takes " . \count($params)
                . ' argument(s), but is written with ' . \count($args),
            $at ?? $constraint,
        );
    }

    $mapping = [];
    foreach ($params as $i => $param) {
        $mapping[$param] = $args[$i];
    }

    return substituteTypeAstParams($synonym['rhs'], $mapping);
}

/**
 * Check a written equality constraint and make its two sides one type.
 *
 * `~` names no dictionary: it states that its sides are the same type, so the
 * only thing to do is unify them where the constraint is written. `~~` states
 * the same thing without asking the two sides to share a kind, so it is handled
 * here too. That is what
 * lets `instance a ~ b => Enum (a :~: b)` define `toEnum 0 = Refl` -- inside the
 * instance `a` and `b` are one type, so `Refl :: a :~: a` has the instance's
 * result type -- and the same reading serves a constructor context
 * (`MkT :: (a ~ Int) => a -> T`).
 *
 * `$headVars` maps the instance head as written to the freshened head the
 * instance is checked at, so the sides are unified at the types the instance
 * actually uses. An instance head's own variables are skolems -- nothing outside
 * the instance chooses them -- but a written `~` between two of them says they
 * are one type, so those two stop being distinct skolems before unifying.
 *
 * @param array<string, Type> $headVars
 */
function assertEqualityConstraintHolds(
    TypeCheckState $state,
    Ast\TypeApp $constraint,
    ?AstNode $at = null,
    array $headVars = [],
): void {
    if (\count($constraint->args) !== 2) {
        throw typeFail($state, 'an equality constraint compares exactly two types', $at ?? $constraint);
    }

    // A family application on either side is reduced where it is written, as it
    // is in any other type: `(3 <=? 5) ~ 'True` has to see `Compare 3 5`
    // answer before the two sides can meet.
    $left = normalizeType($state, instantiateContextArg($state, $constraint->args[0], $headVars));
    $right = normalizeType($state, instantiateContextArg($state, $constraint->args[1], $headVars));

    if ($left instanceof TVar && $right instanceof TVar && $left->name !== $right->name) {
        recordEqualityGiven($state, $left->name, $right->name);

        return;
    }

    try {
        unify($state, $left, $right, $at ?? $constraint);
    } catch (\Throwable) {
        throw typeFail(
            $state,
            'equality constraint `' . typeToString($left) . ' ' . $constraint->con->name . ' '
                . typeToString($right) . '` does not hold',
            $at ?? $constraint,
        );
    }
}

/**
 * Replaces a quantified constraint's binders with rigid variables.
 *
 * `forall a. C (p a)` promises `C (p a)` for every `a`, so the variables it
 * binds are skolems: nothing outside the constraint may choose them, and an
 * obligation such as `C (p Int)` is discharged by instantiating them.
 *
 * The replaced variables are named `<binder>$q<hash>`: the suffix is how a later
 * obligation tells a variable it may instantiate from one it may not, the same
 * way `$sk` marks a declaration's own rigid variable.
 */
function openQuantifiedConstraint(TypeCheckState $state, Ast\TypeForall $constraint, ?AstNode $at): Ast\TypeNode
{
    $mapping = [];
    $node = $constraint;
    while ($node instanceof Ast\TypeForall) {
        foreach ($node->binders as $binder) {
            if (isset($mapping[$binder])) {
                throw typeFail($state, "`forall` binds `{$binder}` twice in one constraint", $at ?? $constraint);
            }
            $skolem = quantifiedVar($binder);
            $state->rigidVars[$skolem->name] = true;
            $mapping[$binder] = $skolem;
        }
        $node = $node->body;
    }

    if ($node instanceof Ast\TypeConstrained) {
        throw typeFail(
            $state,
            'a quantified constraint cannot carry a context of its own: write `forall a. C a`',
            $at ?? $constraint,
        );
    }

    return substituteInstanceTypeAst($node, $mapping);
}

/**
 * The rigid variable a quantified constraint binds to `$binder`.
 *
 * The name is derived from the binder, not allocated, so the same written
 * constraint always describes the same dictionary type.
 */
function quantifiedVar(string $binder, int $index = 0): TVar
{
    return new TVar($binder . '$q' . \substr(\hash('xxh128', $binder . '|' . $index), 0, 8));
}

/** Whether a type variable is one a quantified constraint allows us to instantiate. */
function isQuantifiedVar(string $name): bool
{
    return \preg_match('/\$q[0-9a-f]{8}$/', $name) === 1;
}

/**
 * The quantified variables a constraint mentions, in argument order.
 *
 * @return array<string, true>
 */
function quantifiedConstraintVars(Ast\PendingConstraint $constraint): array
{
    $found = [];
    foreach ($constraint->args as $arg) {
        foreach (\array_keys(typeVars($arg)) as $name) {
            if (isQuantifiedVar($name)) {
                $found[$name] = true;
            }
        }
    }

    return $found;
}

/** The class a written superclass names, with or without a quantifier. */
function superclassName(Ast\TypeNode $super): ?string
{
    $node = $super;
    while ($node instanceof Ast\TypeForall) {
        $node = $node->body;
    }

    return $node instanceof Ast\TypeApp && $node->con instanceof Ast\TypeCon ? $node->con->name : null;
}

/**
 * @param array<string, mixed> $classInfo
 */
function assertConstraintArity(
    TypeCheckState $state,
    string $className,
    array $classInfo,
    Ast\TypeApp $constraint,
    ?AstNode $at = null,
): void {
    $expected = \count($classInfo['params']);
    $actual = \count($constraint->args);
    if ($actual < $expected) {
        throw typeFail($state, "class `{$className}` applied to too few arguments", $at ?? $constraint);
    }

    if ($actual > $expected) {
        throw typeFail($state, "class `{$className}` applied to too many arguments", $at ?? $constraint);
    }
}

/**
 * Whether a constraint list is already closed under its classes' superclasses.
 *
 * Such a list is a fixed point of {@see expandConstraintsWithSuperclasses}:
 * expanding it again could only re-emit dictionaries it already names. Testing
 * for it makes expansion idempotent without deduplicating across obligations,
 * which must stay separate -- a definition elaborates its dictionaries while
 * its own variables are still distinct, so two obligations that coincide only
 * after a call site unifies them still reach it as two arguments.
 *
 * @param list<Ast\PendingConstraint> $constraints
 */
function constraintsSuperclassClosed(TypeCheckState $state, array $constraints): bool
{
    if ($constraints === []) {
        return true;
    }

    $present = [];
    foreach ($constraints as $constraint) {
        $present[constraintClosureKey($constraint)] = true;
    }

    $visited = [];
    foreach ($constraints as $constraint) {
        if (! constraintClosurePresent($state, $constraint, $present, $visited)) {
            return false;
        }
    }

    return true;
}

/**
 * Whether the constraint and every superclass above it is named by `$present`.
 *
 * @param array<string, true> $present
 * @param array<string, true> $visited
 */
function constraintClosurePresent(TypeCheckState $state, Ast\PendingConstraint $constraint, array $present, array &$visited): bool
{
    $key = constraintClosureKey($constraint);
    if (isset($visited[$key])) {
        return true;
    }
    $visited[$key] = true;

    $classInfo = $state->classes[$constraint->class] ?? null;
    if ($classInfo === null) {
        return true;
    }

    $mapping = [];
    foreach ($classInfo['params'] as $i => $param) {
        $mapping[$param['name']] = prune($state, $constraint->args[$i]);
    }

    foreach ($classInfo['superclasses'] as $super) {
        if (superclassName($super) === null) {
            continue;
        }

        $superConstraint = constraintFromSuperclassAst($state, $super, $mapping);
        if (! isset($present[constraintClosureKey($superConstraint)])) {
            return false;
        }

        if (! constraintClosurePresent($state, $superConstraint, $present, $visited)) {
            return false;
        }
    }

    return true;
}

function constraintClosureKey(Ast\PendingConstraint $constraint): string
{
    return $constraint->class . ':' . constraintArgsKey($constraint->args);
}

/**
 * Close a constraint list under its classes' superclasses, once.
 *
 * A list that is already superclass-closed is returned as it is, which is what
 * makes this idempotent: the expansion always produces a closed list, so a
 * second expansion adds nothing. A list that is not closed takes exactly the
 * per-obligation expansion it always has, so a definition's dictionary
 * parameters and a call site's dictionary arguments keep the same length and
 * order.
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @return list<Ast\PendingConstraint>
 */
function expandConstraintsWithSuperclasses(TypeCheckState $state, array $constraints): array
{
    if (constraintsSuperclassClosed($state, $constraints)) {
        return constraintsWithPositionalEvidence($constraints);
    }

    $expanded = [];

    foreach ($constraints as $constraint) {
        $seen = [];
        $add = function (Ast\PendingConstraint $constraint) use ($state, &$expanded, &$seen, &$add): void {
            $key = $constraint->class . ':' . constraintArgsKey($constraint->args);
            if (isset($seen[$key])) {
                return;
            }

            $classInfo = $state->classes[$constraint->class]
                ?? throw typeFail($state, "unknown class `{$constraint->class}` in constraint");

            $mapping = [];
            foreach ($classInfo['params'] as $i => $param) {
                $mapping[$param['name']] = prune($state, $constraint->args[$i]);
            }

            foreach ($classInfo['superclasses'] as $super) {
                if (superclassName($super) === null) {
                    continue;
                }

                $add(constraintFromSuperclassAst($state, $super, $mapping));
            }

            $seen[$key] = true;
            $expanded[] = $constraint;
        };

        $add($constraint);
    }

    return constraintsWithPositionalEvidence($expanded);
}

/**
 * Name each constraint's evidence dictionary by its position in the list.
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @return list<Ast\PendingConstraint>
 */
function constraintsWithPositionalEvidence(array $constraints): array
{
    foreach ($constraints as $i => $constraint) {
        $constraints[$i] = new Ast\PendingConstraint(
            $constraint->class,
            $constraint->args,
            constraintIsErased($constraint) ? '' : evidenceParamName($constraint->class, $i),
            $constraint->implicit,
            $constraint->instanceHeadAst,
        );
    }

    return $constraints;
}

/**
 * The solved form of a dictionary group.
 *
 * `user` is the group as written or generated -- unexpanded, arguments pruned
 * -- the shape a scheme records and a use site re-expands. `dicts` is the
 * superclass-closed list that a definition's dictionary parameters and a use
 * site's dictionary arguments are both projected from. Because they come from
 * one solve, the two sides cannot disagree on arity.
 */
final class SolvedGroup
{
    /**
     * @param list<Ast\PendingConstraint> $user
     * @param list<Ast\PendingConstraint> $dicts
     */
    public function __construct(
        public readonly array $user,
        public readonly array $dicts,
    ) {
    }
}

/**
 * Solve a pending constraint list once: prune its arguments, close it under
 * superclasses, and name each dictionary's evidence parameter.
 *
 * This is the only producer of a {@see SolvedGroup}, so both sides of a
 * dictionary boundary read the same solve rather than expanding independently.
 *
 * @param list<Ast\PendingConstraint> $pending
 */
function solveConstraints(TypeCheckState $state, array $pending): SolvedGroup
{
    $user = refreshConstraintArgs($state, $pending);

    return new SolvedGroup($user, expandConstraintsWithSuperclasses($state, $user));
}

/**
 * The dictionary list to elaborate a node's obligations with: the solved list a
 * scheme handed the node (`Scheme::$dicts` via `pendingDicts`) when it has one,
 * otherwise the solve of its pending constraints. The two lists are the same
 * shape, so an evidence pass does not distinguish them.
 *
 * @param list<Ast\PendingConstraint> $pending
 * @param list<Ast\PendingConstraint> $dicts
 * @return list<Ast\PendingConstraint>
 */
function dictsForPending(TypeCheckState $state, array $pending, array $dicts): array
{
    return $dicts !== [] ? $dicts : solveConstraints($state, $pending)->dicts;
}

/** @param list<Type> $args */
function constraintArgsKey(array $args): string
{
    return \implode(',', \array_map(constraintArgKey(...), $args));
}

function constraintArgKey(Type $arg): string
{
    if ($arg instanceof TVar) {
        return 'v:' . $arg->name;
    }

    if ($arg instanceof TCon) {
        return 'c:' . $arg->name . '[' . constraintArgsKey($arg->args) . ']';
    }

    if ($arg instanceof TUnit) {
        return '()';
    }

    if ($arg instanceof TPromoted) {
        return "'" . $arg->name . '[' . constraintArgsKey($arg->args) . ']';
    }

    return typeToString($arg);
}

/**
 * The constraint a class's superclass imposes on one of its instances.
 *
 * A quantified superclass keeps its binders: `class (forall a. Functor (p a)) =>
 * Bifunctor p` gives a dictionary that is polymorphic in `a`, so the binder
 * becomes a rigid variable named after the superclass it comes from. That name
 * is derived from the written superclass, not allocated, so every expansion of
 * the same class instance produces the same dictionary type.
 *
 * @param array<string, Type> $mapping class parameter name => the instance's type
 */
/**
 * The head and the givens of a quantified superclass that carries a context.
 *
 * `forall a. C a => D (f a)` states a conditional: `D (f a)` holds whenever
 * `C a` does. Its binders are opened as rigid variables — a claim about every `a`
 * is proved for a type nothing outside may choose — and its context becomes what
 * an instance is allowed to assume while proving the head.
 *
 * A quantifier without a context is not an implication: it is the plain
 * `forall a. D (f a)` the older path already reads, so this answers null.
 *
 * @param array<string, Type> $mapping the class parameter → instance head mapping
 * @return array{0: Ast\PendingConstraint, 1: list<Ast\PendingConstraint>}|null
 */
function implicationSuperclass(
    TypeCheckState $state,
    Ast\TypeNode $super,
    array $mapping,
    ?AstNode $at = null,
): ?array {
    $node = $super;
    $binderMapping = [];
    $index = 0;
    $sawForall = false;
    while ($node instanceof Ast\TypeForall) {
        $sawForall = true;
        foreach ($node->binders as $binder) {
            $bound = quantifiedVar($binder, $index);
            $state->rigidVars[$bound->name] = true;
            $binderMapping[$binder] = $bound;
            ++$index;
        }
        $node = $node->body;
    }

    if (! $sawForall || ! $node instanceof Ast\TypeConstrained) {
        return null;
    }

    $givens = [];
    foreach ($node->constraints as $written) {
        $givens[] = superclassConstraintFromAst($state, $written, $binderMapping, $mapping, $at, 'context');
    }

    return [
        superclassConstraintFromAst($state, $node->body, $binderMapping, $mapping, $at, 'head'),
        $givens,
    ];
}

/**
 * One written constraint of an implication superclass, opened at the instance head.
 *
 * @param array<string, Type> $binderMapping
 * @param array<string, Type> $mapping
 */
function superclassConstraintFromAst(
    TypeCheckState $state,
    Ast\TypeNode $written,
    array $binderMapping,
    array $mapping,
    ?AstNode $at,
    string $role,
): Ast\PendingConstraint {
    $node = substituteInstanceTypeAst(substituteInstanceTypeAst($written, $binderMapping), $mapping);
    if (! $node instanceof Ast\TypeApp || ! $node->con instanceof Ast\TypeCon) {
        throw typeFail(
            $state,
            'class superclass must be a type class application',
            $at,
        );
    }

    $className = $node->con->name;
    $classInfo = $state->classes[$className]
        ?? throw typeFail($state, "unknown class `{$className}` in superclass {$role}", $at);

    $args = [];
    foreach ($classInfo['params'] as $j => $_) {
        $argAst = $node->args[$j]
            ?? throw typeFail($state, "class `{$className}` applied to too few arguments", $at);
        $args[] = astType($state, $argAst);
    }

    return new Ast\PendingConstraint($className, $args);
}

function constraintFromSuperclassAst(TypeCheckState $state, Ast\TypeNode $super, array $mapping): Ast\PendingConstraint
{
    $node = $super;
    if ($node instanceof Ast\TypeForall) {
        $binderMapping = [];
        $index = 0;
        while ($node instanceof Ast\TypeForall) {
            foreach ($node->binders as $binder) {
                $bound = quantifiedVar($binder, $index);
                $state->rigidVars[$bound->name] = true;
                $binderMapping[$binder] = $bound;
                ++$index;
            }
            $node = $node->body;
        }
        $node = substituteInstanceTypeAst($node, $binderMapping);
    }

    if (! $node instanceof Ast\TypeApp || ! $node->con instanceof Ast\TypeCon) {
        throw typeFail($state, 'class superclass must be a type class application');
    }

    $className = $node->con->name;
    $classInfo = $state->classes[$className]
        ?? throw typeFail($state, "unknown class `{$className}` in superclass constraint");

    $substituted = substituteInstanceTypeAst($node, $mapping);
    if (! $substituted instanceof Ast\TypeApp) {
        throw typeFail($state, "class `{$className}` superclass did not stay an application");
    }

    $args = [];
    foreach ($classInfo['params'] as $j => $param) {
        $argAst = $substituted->args[$j]
            ?? throw typeFail($state, "class `{$className}` applied to too few arguments");
        $args[] = declarationType($state, $argAst);
    }

    return new Ast\PendingConstraint($className, $args);
}

/** @param list<Ast\PendingConstraint> $constraints */
function applyConstraintVarKinds(TypeCheckState $state, array $constraints): void
{
    foreach ($constraints as $constraint) {
        $classInfo = $state->classes[$constraint->class] ?? null;
        if ($classInfo === null) {
            continue;
        }

        foreach ($classInfo['params'] as $i => $param) {
            $arg = $constraint->args[$i] ?? null;
            if (! $arg instanceof TVar) {
                continue;
            }

            $state->varKinds[$arg->name] = Kinds\instantiateKindVars(
                $state,
                Kinds\classParamKind($state, $param),
            );
        }
    }
}

function evidenceParamName(string $className, int $index): string
{
    return $index === 0 ? "__ev_{$className}" : "__ev_{$className}_{$index}";
}

/**
 * @param list<Ast\PendingConstraint> $constraints
 * @return array<string, Scheme>
 */
function buildConstraintEnv(TypeCheckState $state, array $constraints): array
{
    $env = [];
    $owners = [];
    foreach ($constraints as $constraint) {
        if (quantifiedConstraintVars($constraint) !== []) {
            continue;
        }

        $className = $constraint->class;
        $classInfo = $state->classes[$className] ?? throw typeFail($state, "unknown class `{$className}` in constraint");
        $mapping = [];
        foreach ($classInfo['params'] as $i => $param) {
            $mapping[$param['name']] = constructorMappingValue(
                $state,
                $param,
                $constraint->args[$i],
            );
        }

        foreach ($classInfo['methods'] as $methodName => $methodInfo) {
            if (isset($state->localDeclNames[$methodName])) {
                continue;
            }
            $mappedType = prune($state, substituteClassMethod(
                $state,
                $methodInfo['type'],
                [],
                $classInfo['params'],
                $mapping,
            )['type']);
            if (! $mappedType instanceof TArrow) {
                continue;
            }

            $owner = $className . "\0" . $constraint->evidence;
            if (isset($owners[$methodName]) && $owners[$methodName] !== $owner) {
                unset($env[$methodName]);

                continue;
            }

            $owners[$methodName] = $owner;
            $env[$methodName] = scheme(
                prune($state, freshenTypeVars($state, $mappedType)),
                [],
            );
        }
    }

    return $env;
}

/**
 * @param list<Ast\PendingConstraint> $constraints
 * @return list<AstNode>
 */
function resolveConstraintEvidence(TypeCheckState $state, array $constraints, ?AstNode $at = null): array
{
    $exprs = [];
    foreach ($constraints as $constraint) {
        if (constraintIsErased($constraint)) {
            continue;
        }

        $className = $constraint->class;
        $classInfo = $state->classes[$className] ?? throw typeFail($state, "unknown class `{$className}`", $at);

        $ambient = ambientEvidenceFor($state, $constraint);
        if ($ambient !== null) {
            $exprs[] = new Ast\Variable($ambient);

            continue;
        }

        $instanceHead = instanceHeadFromConstraintArgs($state, $classInfo['params'], $constraint->args, $at);

        if (! findProjectInstance($state, $className, $instanceHead)) {
            throw typeFail(
                $state,
                'missing instance for `' . $className . ' ' . typeToString($instanceHead) . '`',
                $at,
            );
        }

        $exprs[] = evidenceRefFor($state, $className, $instanceHead, $at);
    }

    return $exprs;
}

/**
 * The dictionary expression for a constraint's resolved instance head.
 *
 * Shared by both elaboration predicates -- {@see resolveConstraintEvidence}
 * (inference) and {@see tryResolveEvidenceExprs} (post-pass) -- so the reference
 * and its instance-context evidence are built one way even though the two
 * disagree about *whether* a constraint is resolvable.
 */
function evidenceRefFor(TypeCheckState $state, string $className, Type $instanceHead, ?AstNode $at = null): Ast\AstNode
{
    $module = null;
    $ref = new Ast\EvidenceRef(
        $className,
        findProjectInstanceHeadAst($state, $className, $instanceHead, $module),
        resolveProjectInstanceContextEvidence($state, $className, $instanceHead, $at),
    );
    $ref->evidenceModule = $module;

    return $ref;
}

/**
 * Inference's elaboration rule: the evidence for a call's obligations when every
 * one of them can be discharged here, otherwise null.
 *
 * Strictly stronger than the post-pass's {@see tryResolveEvidenceExprs}: it also
 * refuses a head whose instance context still has an open variable, so an
 * obligation that can only become a dictionary parameter is parked rather than
 * committed. The post-pass has the opposite job -- it must attempt the
 * elaboration so an impossible one surfaces as `ambiguous constraint` at the
 * call site -- which is why the two phases keep separate predicates.
 *
 * `constraintsResolvable` is the predicate and `resolveConstraintEvidence`
 * builds the dictionaries from it.
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @return ?list<AstNode>
 */
function tryResolveEvidenceStrict(TypeCheckState $state, array $constraints, ?AstNode $at = null): ?array
{
    if (! constraintsResolvable($state, $constraints)) {
        return null;
    }

    return resolveConstraintEvidence($state, $constraints, $at);
}

/**
 * Find the evidence parameter of an in-scope ambient constraint that matches
 * the given (still-polymorphic) constraint, so calls to constrained functions
 * can forward the enclosing dictionary instead of requiring a concrete instance.
 *
 * @param Ast\PendingConstraint $constraint
 */
function ambientEvidenceFor(TypeCheckState $state, Ast\PendingConstraint $constraint): ?string
{
    $bucket = $state->ambientConstraintsByClass[$constraint->class]
        ?? $state->ambientConstraints;

    foreach ($bucket as $ambient) {
        if ($ambient->class !== $constraint->class) {
            continue;
        }

        if (\count($ambient->args) !== \count($constraint->args)) {
            continue;
        }

        $quantified = quantifiedConstraintVars($ambient);
        $match = $quantified === []
            ? ambientArgsMatch($state, $ambient->args, $constraint->args)
            : quantifiedAmbientMatches($state, $ambient->args, $constraint->args, $quantified);

        if ($match && $ambient->evidence !== '') {
            return $ambient->evidence;
        }
    }

    return null;
}

/**
 * @param list<Type> $left
 * @param list<Type> $right
 */
function ambientArgsMatch(TypeCheckState $state, array $left, array $right): bool
{
    foreach ($left as $i => $leftArg) {
        if (! typesMatchForAmbient($state, $leftArg, $right[$i])) {
            return false;
        }
    }

    return true;
}

/**
 * Whether a quantified given constraint covers an obligation.
 *
 * The given `forall a. Functor (p a)` promises the obligation at every `a`, so
 * matching binds each of its binders once and then requires the remaining
 * structure to be equal: `Functor (p Int)` and `Functor (p Bool)` both match,
 * while `Functor (q Int)` for a different `q` does not.
 *
 * @param list<Type> $ambientArgs
 * @param list<Type> $obligationArgs
 * @param array<string, true> $binders
 */
function quantifiedAmbientMatches(TypeCheckState $state, array $ambientArgs, array $obligationArgs, array $binders): bool
{
    $binding = [];
    foreach ($ambientArgs as $i => $ambientArg) {
        if (! constraintArgMatchesQuantified($state, $ambientArg, $obligationArgs[$i], $binders, $binding)) {
            return false;
        }
    }

    return true;
}

/**
 * @param array<string, true> $binders
 * @param array<string, Type> $binding
 */
function constraintArgMatchesQuantified(TypeCheckState $state, Type $pattern, Type $actual, array $binders, array &$binding): bool
{
    $pattern = prune($state, $pattern);
    $actual = prune($state, $actual);

    if ($pattern instanceof TVar && isset($binders[$pattern->name])) {
        if (\array_key_exists($pattern->name, $binding)) {
            return typesMatchForAmbient($state, $binding[$pattern->name], $actual);
        }

        $binding[$pattern->name] = $actual;

        return true;
    }

    if ($pattern instanceof TCon && $actual instanceof TCon) {
        if ($pattern->name !== $actual->name || \count($pattern->args) !== \count($actual->args)) {
            return false;
        }

        return ambientArgsMatchQuantified($state, $pattern->args, $actual->args, $binders, $binding);
    }

    if ($pattern instanceof TVarApp && $actual instanceof TVarApp) {
        if ($pattern->name !== $actual->name || \count($pattern->args) !== \count($actual->args)) {
            return false;
        }

        return ambientArgsMatchQuantified($state, $pattern->args, $actual->args, $binders, $binding);
    }

    if ($pattern instanceof TArrow && $actual instanceof TArrow) {
        return constraintArgMatchesQuantified($state, $pattern->from, $actual->from, $binders, $binding)
            && constraintArgMatchesQuantified($state, $pattern->to, $actual->to, $binders, $binding);
    }

    if ($pattern instanceof TPromoted && $actual instanceof TPromoted) {
        if ($pattern->name !== $actual->name || \count($pattern->args) !== \count($actual->args)) {
            return false;
        }

        return ambientArgsMatchQuantified($state, $pattern->args, $actual->args, $binders, $binding);
    }

    return typesMatchForAmbient($state, $pattern, $actual);
}

/**
 * @param list<Type> $patterns
 * @param list<Type> $actuals
 * @param array<string, true> $binders
 * @param array<string, Type> $binding
 */
function ambientArgsMatchQuantified(TypeCheckState $state, array $patterns, array $actuals, array $binders, array &$binding): bool
{
    foreach ($patterns as $i => $pattern) {
        if (! constraintArgMatchesQuantified($state, $pattern, $actuals[$i], $binders, $binding)) {
            return false;
        }
    }

    return true;
}

/**
 * Structural equality for ambient constraint args — avoids typeToString on hot
 * path.
 *
 * Every shape the checker carries is compared: variables by name, constructors
 * and promoted constructors recursively, arrows, and the literal types by
 * value. The primitive types (`Int`, `Char`, `Double`, the fixed-width words and
 * ints, ...) are singletons with no fields, so they match by class; without
 * that an ambient `Eq Int` could never be found and a call would be left
 * unresolved.
 */
function typesMatchForAmbient(TypeCheckState $state, Type $left, Type $right): bool
{
    $left = prune($state, $left);
    $right = prune($state, $right);

    if ($left instanceof TVar || $right instanceof TVar) {
        return $left instanceof TVar
            && $right instanceof TVar
            && $left->name === $right->name;
    }

    if ($left instanceof TCon || $right instanceof TCon) {
        if (! $left instanceof TCon || ! $right instanceof TCon) {
            return false;
        }
        if ($left->name !== $right->name || \count($left->args) !== \count($right->args)) {
            return false;
        }
        foreach ($left->args as $i => $arg) {
            if (! typesMatchForAmbient($state, $arg, $right->args[$i])) {
                return false;
            }
        }

        return true;
    }

    if ($left instanceof TPromoted || $right instanceof TPromoted) {
        if (! $left instanceof TPromoted || ! $right instanceof TPromoted) {
            return false;
        }
        if ($left->name !== $right->name || \count($left->args) !== \count($right->args)) {
            return false;
        }
        foreach ($left->args as $i => $arg) {
            if (! typesMatchForAmbient($state, $arg, $right->args[$i])) {
                return false;
            }
        }

        return true;
    }

    if ($left instanceof TArrow || $right instanceof TArrow) {
        return false;
    }

    if ($left instanceof TStringLit && $right instanceof TStringLit) {
        return $left->value === $right->value;
    }

    if ($left instanceof TCharLit && $right instanceof TCharLit) {
        return $left->value === $right->value;
    }

    if ($left instanceof TNatLit && $right instanceof TNatLit) {
        return $left->digits === $right->digits;
    }

    return $left::class === $right::class;
}

/** Whether a constraint head still has a flexible variable: inference has not
 * pinned it down yet, so evidence decided now could go stale. Rigid variables
 * (signature skolems) are determined: they never unify away. */
function constraintHeadHasFlexibleVar(TypeCheckState $state, Type $type): bool
{
    $type = prune($state, $type);
    if ($type instanceof TVar) {
        return ! isset($state->rigidVars[$type->name]);
    }

    foreach (typeChildren($type) as $child) {
        if (constraintHeadHasFlexibleVar($state, $child)) {
            return true;
        }
    }

    return false;
}

/**
 * Verify an ambient-projected method reference against the type it is used
 * at, rewriting it to a concrete instance on mismatch.
 *
 * A bare reference is freshened before its arguments are known, so the node
 * bakes in the ambient dictionary while its type stays open: a use at any
 * other type (`r < 0` with `r :: Int` under `Ord a => ...`) would silently
 * keep the ambient dictionary. The recorded {@see Ast\EvidenceMethod::$classObligation}
 * stays aligned with the method type through freshening, so once the
 * use-site head is determined this checks it: same ambient dictionary is
 * confirmed, a concrete instance head is rewritten to the instance flavor
 * (the call convention -- method-level dictionaries plus values -- is the
 * same for both), anything still flexible is left for a later pass.
 */
function verifyMethodClassObligation(TypeCheckState $state, Ast\EvidenceMethod $node, ?AstNode $at = null): void
{
    $obligation = $node->classObligation;
    if ($obligation === null) {
        return;
    }
    if ($node->evidence === '' || $node->evidenceInstance !== null) {
        $node->classObligation = null;

        return;
    }
    if (! isset($state->classes[$obligation->class])) {
        return;
    }
    $args = [];
    foreach ($obligation->args as $arg) {
        $pruned = prune($state, $arg);
        if (constraintHeadHasFlexibleVar($state, $pruned)) {
            return;
        }
        $args[] = $pruned;
    }
    $resolved = tryResolveEvidenceExprs(
        $state,
        [new Ast\PendingConstraint($obligation->class, $args, '', false, null)],
        $at ?? $node,
    );
    if ($resolved === null) {
        return;
    }
    $evidence = $resolved[0];
    if ($evidence instanceof Ast\Variable && $evidence->name === $node->evidence) {
        $node->classObligation = null;

        return;
    }
    if ($evidence instanceof Ast\EvidenceRef) {
        $node->evidence = '';
        $node->evidenceInstance = $evidence->head;
        $node->evidenceModule = $evidence->evidenceModule;
        $node->contextEvidence = $evidence->context;
        $node->classObligation = null;
    }
}

/**
 * The resolved instance head of one constraint, and the ambient dictionary that
 * would satisfy it if the enclosing scope already has one.
 *
 * Shared opening walk of the eager guard ({@see constraintsResolvable}) and the
 * resolver ({@see tryResolveEvidenceExprs}); the caller applies its own extra
 * checks (context leaves, instance uniqueness, evidence construction). Returns
 * null when the class is unknown or the head cannot be formed.
 *
 * @return array{head: Type, ambient: ?string}|null
 */
function constraintInstanceHead(TypeCheckState $state, Ast\PendingConstraint $constraint): ?array
{
    $classInfo = $state->classes[$constraint->class] ?? null;
    if ($classInfo === null) {
        return null;
    }

    if (isCoercionClass($constraint->class)) {
        return null;
    }

    try {
        $head = instanceHeadFromConstraintArgs($state, $classInfo['params'], $constraint->args);
    } catch (TypeError) {
        return null;
    }

    return [
        'instanceHead' => prune($state, $head),
        'ambient' => ambientEvidenceFor($state, $constraint),
    ];
}

/**
 * Resolve a constraint list into evidence expressions, using a concrete project
 * instance where the head is known and otherwise forwarding an ambient evidence
 * parameter. Returns null if any constraint cannot be resolved either way.
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @return list<AstNode>|null
 */
function tryResolveEvidenceExprs(
    TypeCheckState $state,
    array $constraints,
    ?Ast\AstNode $at = null,
): ?array {
    $exprs = [];
    foreach ($constraints as $constraint) {
        if (constraintIsErased($constraint)) {
            if (! erasedConstraintSatisfied($state, $constraint)) {
                return null;
            }

            continue;
        }

        $resolved = constraintInstanceHead($state, $constraint);
        if ($resolved === null) {
            return null;
        }

        if ($resolved['ambient'] !== null) {
            $exprs[] = new Ast\Variable($resolved['ambient']);

            continue;
        }

        $head = $resolved['instanceHead'];
        if ($head instanceof TVar) {
            return null;
        }

        if (! findProjectInstance($state, $constraint->class, $head)) {
            return null;
        }

        $exprs[] = evidenceRefFor($state, $constraint->class, $head, $at);
    }

    return $exprs;
}

/**
 * Indexes of the owning class's own dictionary group in `$evidence`, i.e. the
 * class and its superclasses at the instance head. A class-method scheme lists
 * the owning class last, so the group is the trailing run; these dictionaries
 * are only for projection inside the method body and are not parameters of the
 * method, while a method-local constraint's expansion (`Applicative f` giving
 * `Functor f`) is. Matching the run rather than the class name is what keeps
 * `traverse`'s `Functor f` when `f` unifies with the instance head.
 *
 * @param list<AstNode> $evidence
 * @return array<int, true>
 */
function ownerEvidenceIndexes(TypeCheckState $state, array $evidence, Ast\EvidenceRef $ev): array
{
    return ownerEvidenceRunIndexes(
        $state,
        $evidence,
        $ev->class,
        instanceConstraintArgsFromHeadAst($state, $ev->head),
    );
}

/**
 * The trailing run `$evidence` holds for the dictionary of `$class` at `$args`:
 * that constraint closed under its superclasses, which the projected method
 * reaches through the dictionary itself and so must not be handed again as an
 * argument. What identifies the run is its position and its sequence of classes:
 * a scheme lists method-local constraints before the owning class, and expanding
 * a constraint emits its superclasses before it, so the owning class's group is
 * exactly the trailing run. The head each evidence entry names cannot decide
 * this: a generic instance records the head it was declared at (`Typeable (f a)`)
 * rather than the wanted one (`Typeable (Dual a)`), and is still the same
 * dictionary the owner supplies.
 *
 * @param list<AstNode> $evidence
 * @param list<Type> $args
 * @return array<int, true>
 */
function ownerEvidenceRunIndexes(TypeCheckState $state, array $evidence, string $class, array $args): array
{
    $count = \count($evidence);
    $ownClass = $state->classes[$class] ?? null;
    if ($count === 0 || $ownClass === null || \count($ownClass['params']) !== \count($args)) {
        return [];
    }

    $expected = expandConstraintsWithSuperclasses($state, [
        new Ast\PendingConstraint($class, $args),
    ]);
    $size = \count($expected);
    if ($size === 0 || $size > $count) {
        return [];
    }

    $start = $count - $size;
    for ($i = 0; $i < $size; $i++) {
        $entry = evidenceEntryConstraint($state, $evidence[$start + $i]);
        if ($entry === null || $entry[0] !== $expected[$i]->class) {
            return [];
        }
    }

    $indexes = [];
    for ($i = $start; $i < $count; $i++) {
        $indexes[$i] = true;
    }

    return $indexes;
}

/**
 * The indexes of the group an ambient evidence parameter stands for, so a
 * method projected from a forwarded dictionary is called with the same
 * arguments as one projected from a concrete instance.
 *
 * @param list<AstNode> $evidence
 * @return array<int, true>
 */
function ambientOwnerEvidenceIndexes(TypeCheckState $state, array $evidence, string $evidenceName): array
{
    $ambient = ambientConstraintNamed($state, $evidenceName);
    if ($ambient === null) {
        return [];
    }

    return ownerEvidenceRunIndexes($state, $evidence, $ambient->class, $ambient->args);
}

/** The ambient constraint an evidence parameter stands for, if it names one. */
function ambientConstraintNamed(TypeCheckState $state, string $evidenceName): ?Ast\PendingConstraint
{
    foreach ($state->ambientConstraints as $ambient) {
        if ($ambient->evidence === $evidenceName) {
            return $ambient;
        }
    }

    return null;
}

/**
 * The class and head arguments an evidence entry names, whether it is a concrete
 * dictionary reference or an ambient evidence parameter; null when the entry is
 * neither.
 *
 * @return ?array{0: string, 1: list<Type>}
 */
function evidenceEntryConstraint(TypeCheckState $state, AstNode $entry): ?array
{
    if ($entry instanceof Ast\EvidenceRef) {
        return [$entry->class, instanceConstraintArgsFromHeadAst($state, $entry->head)];
    }

    if ($entry instanceof Ast\Variable) {
        $ambient = ambientConstraintNamed($state, $entry->name);
        if ($ambient !== null) {
            return [$ambient->class, $ambient->args];
        }
    }

    return null;
}

/**
 * Class arguments named by an evidence reference's head. A multi-parameter head
 * is the `__InstanceHead` marker applied to them; a single-parameter head is the
 * one argument itself.
 *
 * @return list<Type>
 */
function instanceConstraintArgsFromHeadAst(TypeCheckState $state, Ast\TypeNode $headAst): array
{
    $head = prune($state, declarationType($state, $headAst));

    if ($head instanceof TCon && $head->name === Ast\instanceHeadMarker()) {
        return $head->args;
    }

    return [$head];
}

/**
 * Alpha-equivalent key for a class's resolved instance head from its arguments:
 * the `__InstanceHead` marker application for a multi-parameter class, the one
 * argument otherwise, with fresh variable names normalized.
 *
 * @param list<Type> $args
 */
function instanceChainHeadKey(TypeCheckState $state, string $className, array $args): string
{
    $classInfo = $state->classes[$className] ?? null;
    if ($classInfo === null) {
        return '';
    }

    return freshenStableTypeKey(prune($state, instanceHeadFromConstraintArgs($state, $classInfo['params'], $args)));
}

/**
 * Prepend evidence dictionaries onto a call/value expression.
 *
 * Class-method references become {@see Ast\EvidenceMethod} (dictionary
 * projection). Ordinary constrained functions keep leading `Apply`s of dicts.
 *
 * @param list<AstNode> $evidence
 */
function prependEvidenceToCall(TypeCheckState $state, Ast\AstNode $expr, array $evidence): Ast\AstNode
{
    if (
        $expr instanceof Ast\Variable
        || $expr instanceof Ast\OperatorRef
        || $expr instanceof Ast\QualifiedRef
        || $expr instanceof Ast\ConstructorRef
    ) {
        $shadowedByLocal = ($expr instanceof Ast\Variable || $expr instanceof Ast\OperatorRef)
            && isset($state->localDeclNames[$expr->name]);
        foreach ($evidence as $ev) {
            if (
                ! $shadowedByLocal
                && $ev instanceof Ast\EvidenceRef
                && isClassMethodName($state, $ev->class, $expr->name)
            ) {
                $methodExpr = $expr;
                applyEvidenceMethodInfo($state, $methodExpr, [
                    'class' => $ev->class,
                    'method' => $expr->name,
                    'evidence' => '',
                    'implicit' => true,
                    'instanceHeadAst' => $ev->head,
                    'instanceModule' => $ev->evidenceModule,
                    'contextEvidence' => $ev->context,
                ]);

                $ownerIndexes = ownerEvidenceIndexes($state, $evidence, $ev);
                foreach ($evidence as $i => $other) {
                    if (isset($ownerIndexes[$i]) || $other === $ev) {
                        continue;
                    }
                    $methodExpr = new Ast\Apply($methodExpr, $other);
                }

                return $methodExpr;
            }

            if (
                ! $shadowedByLocal
                && $ev instanceof Ast\Variable
                && ($className = classNameForAmbientEvidence($state, $ev->name)) !== null
                && isClassMethodName($state, $className, $expr->name)
            ) {
                $methodExpr = $expr;
                applyEvidenceMethodInfo($state, $methodExpr, [
                    'class' => $className,
                    'method' => $expr->name,
                    'evidence' => $ev->name,
                    'implicit' => false,
                ]);

                $ownerIndexes = ambientOwnerEvidenceIndexes($state, $evidence, $ev->name);
                foreach ($evidence as $i => $other) {
                    if ($other === $ev || isset($ownerIndexes[$i])) {
                        continue;
                    }
                    $methodExpr = new Ast\Apply($methodExpr, $other);
                }

                return $methodExpr;
            }
        }

        $fn = $expr;
        foreach ($evidence as $ev) {
            $fn = new Ast\Apply($fn, $ev);
        }

        return $fn;
    }

    if ($expr instanceof Ast\EvidenceMethod) {
        $fn = $expr;
        foreach ($evidence as $ev) {
            $fn = new Ast\Apply($fn, $ev);
        }

        return $fn;
    }

    if ($expr instanceof Ast\Infix && $expr->resolvedIntrinsic === null && $expr->compilerIntrinsic === null) {
        $applied = new Ast\Apply(new Ast\Variable($expr->operator), $expr->left, $expr->line, $expr->col, $expr->endCol);

        return new Ast\Apply($applied, $expr->right, $expr->line, $expr->col, $expr->endCol);
    }

    if (! $expr instanceof Ast\Apply) {
        throw new \InvalidArgumentException('prependEvidenceToCall expects a call or reference, got ' . $expr::class);
    }

    $fn = $expr->function;
    foreach ($evidence as $ev) {
        $fn = new Ast\Apply($fn, $ev);
    }

    return new Ast\Apply($fn, $expr->argument, $expr->line, $expr->col, $expr->endCol);
}

function isClassMethodName(TypeCheckState $state, string $className, string $methodName): bool
{
    return isset($state->classes[$className]['methods'][$methodName]);
}

/**
 * Map an ambient evidence parameter name (`__ev_Bounded`, `__ev_Eq_1`) back to
 * its class, preferring an in-scope ambient constraint match.
 */
function classNameForAmbientEvidence(TypeCheckState $state, string $evidenceName): ?string
{
    foreach ($state->ambientConstraints as $ambient) {
        if ($ambient->evidence === $evidenceName) {
            return $ambient->class;
        }
    }

    if (! \str_starts_with($evidenceName, '__ev_')) {
        return null;
    }

    $rest = \substr($evidenceName, 5);
    if (isset($state->classes[$rest])) {
        return $rest;
    }

    if (\preg_match('/^(.+)_(\d+)$/', $rest, $m) === 1 && isset($state->classes[$m[1]])) {
        return $m[1];
    }

    return null;
}

/**
 * The ambient dictionaries a context resolution can name, as one key.
 *
 * A context resolves to variables for the givens of the body it is resolved
 * in, so two bodies with different givens cannot share an answer.
 */
function ambientEvidenceFingerprint(TypeCheckState $state): string
{
    $parts = [];
    foreach ([...$state->gadtAmbientConstraints, ...$state->ambientConstraints] as $ambient) {
        if (isset($ambient->class, $ambient->evidence)) {
            $parts[] = $ambient->class . ':' . $ambient->evidence;
        }
    }

    return \implode('|', $parts);
}

/**
 * A standalone copy of an evidence node, so one cached answer can be handed to
 * several call sites without them sharing the node.
 */
function cloneEvidenceNode(Ast\AstNode $node): Ast\AstNode
{
    return \unserialize(\serialize($node));
}

/**
 * Dictionaries that a project instance needs from its context
 * (`Eq Int` + `Ord Int` when selecting `Ord (Min Int)`).
 *
 * @return list<AstNode>
 */
function resolveProjectInstanceContextEvidence(
    TypeCheckState $state,
    string $className,
    Type|Ast\TypeNode $head,
    ?Ast\AstNode $at = null,
): array {
    $headType = $head instanceof Type ? prune($state, $head) : prune($state, astType($state, $head));

    $key = $className . '|' . freshenStableTypeKey($headType) . '#' . ambientEvidenceFingerprint($state);
    $cached = $state->projectInstanceContextEvidence[$key] ?? null;
    if ($cached !== null) {
        return \array_map(cloneEvidenceNode(...), \array_map(\unserialize(...), $cached));
    }

    assertProjectInstanceUnambiguous($state, $className, $headType, $at);

    $match = findProjectInstanceRecord($state, $className, $headType);
    if ($match === null) {
        return [];
    }

    /** @var array<string, Type> $headVars */
    $headVars = $match['mapping']['__headVars'] ?? [];
    $allowUnknownContextTypes = ($match['instance']['viaDeriving'] ?? false) !== true;
    // The instance applies, but its `TypeError` context says why the program
    // should not have reached it. The message is the diagnostic: GHC reports the
    // custom text at the use site instead of "no instance", and so does this.
    foreach ($match['instance']['constraints'] ?? [] as $constraintAst) {
        if (! isTypeErrorMessageConstraint($state, $constraintAst)) {
            continue;
        }

        $rendered = \count($constraintAst->args) === 1
            ? renderTypeErrorMessage(instantiateContextArg($state, $constraintAst->args[0], $headVars, $allowUnknownContextTypes))
            : null;
        throw typeFail(
            $state,
            $rendered ?? 'the instance\'s `TypeError` message is not a concrete message',
            $at,
        );
    }

    $raw = [];
    foreach ($match['instance']['constraints'] ?? [] as $constraintAst) {
        if (! $constraintAst instanceof Ast\TypeApp || ! $constraintAst->con instanceof Ast\TypeCon) {
            return [];
        }

        $ctxClass = $constraintAst->con->name;
        $args = [];
        foreach ($constraintAst->args as $arg) {
            $args[] = instantiateContextArg($state, $arg, $headVars, $allowUnknownContextTypes);
        }
        $raw[] = [
            'constraint' => new Ast\PendingConstraint($ctxClass, $args, ''),
            'declared' => $constraintAst,
        ];
    }

    $exprs = [];
    foreach ($raw as $rawEntry) {
        foreach (expandConstraintsWithSuperclasses($state, [$rawEntry['constraint']]) as $constraint) {
            $ctxHead = constraintHeadType($state, $constraint->args);

            $ambient = ambientEvidenceFor($state, $constraint);
            if ($ambient !== null) {
                $exprs[] = new Ast\Variable($ambient);

                continue;
            }

            if ($ctxHead instanceof TVar) {
                throw typeFail(
                    $state,
                    'ambiguous constraint `' . $constraint->class . ' '
                        . (isset($rawEntry['declared']->args[0])
                            ? Ast\dumpTypeInline($rawEntry['declared']->args[0])
                            : typeToString($ctxHead))
                        . '`; add a type signature',
                    $at,
                );
            }

            if (! findProjectInstance($state, $constraint->class, $ctxHead)) {
                return [];
            }

            $module = null;
            $ref = new Ast\EvidenceRef(
                $constraint->class,
                findProjectInstanceHeadAst($state, $constraint->class, $ctxHead, $module),
                resolveProjectInstanceContextEvidence($state, $constraint->class, $ctxHead, $at),
            );
            $ref->evidenceModule = $module;
            $exprs[] = $ref;
        }
    }

    $state->projectInstanceContextEvidence[$key] = \array_map(\serialize(...), $exprs);

    return $exprs;
}

/**
 * @param list<AstNode> $evidence
 */
function prependEvidenceAtRoot(TypeCheckState $state, Ast\AstNode $expr, array $evidence): Ast\AstNode
{
    if ($expr instanceof Ast\Apply) {
        $evidence = \array_values(\array_filter(
            $evidence,
            static fn (Ast\AstNode $ev): bool => ! \in_array(evidenceNodeKey($ev), appliedEvidenceKeys($expr), true),
        ));
        if ($evidence === []) {
            return $expr;
        }

        $expr->function = prependEvidenceAtRoot($state, $expr->function, $evidence);

        return $expr;
    }

    return prependEvidenceToCall($state, $expr, $evidence);
}

/**
 * A stable key for a dictionary expression, used to recognise one that a call
 * site already carries.
 */
function evidenceNodeKey(Ast\AstNode $ev): string
{
    return match ($ev::class) {
        Ast\EvidenceRef::class => 'ref:' . $ev->class . ':' . Ast\dumpTypeInline($ev->head),
        Ast\Variable::class => 'var:' . $ev->name,
        Ast\EvidenceMethod::class => 'method:' . $ev->class . ':' . $ev->method,
        default => 'other:' . $ev::class,
    };
}

/**
 * The keys of the dictionaries a call already hands to its callee: the leading
 * arguments of the application spine, up to the first real argument.
 *
 * @return list<string>
 */
function appliedEvidenceKeys(Ast\Apply $expr): array
{
    $keys = [];
    $args = [];
    $cursor = $expr;
    while ($cursor instanceof Ast\Apply) {
        $args[] = $cursor->argument;
        $cursor = $cursor->function;
    }

    foreach (\array_reverse($args) as $arg) {
        if (! $arg instanceof Ast\EvidenceRef
            && ! $arg instanceof Ast\EvidenceMethod
            && ! ($arg instanceof Ast\Variable && \str_starts_with($arg->name, '__ev_'))
        ) {
            break;
        }

        $keys[] = evidenceNodeKey($arg);
    }

    return $keys;
}

/**
 * The obligations this node carries, in the run that is checking it.
 *
 * The node is a key into the check's own table, not a field on the tree: a published AST has no
 * place for an unsettled obligation, and a rewrite that copies a node starts with none because the
 * copy is a different key. The state is the only way to ask, which is why no caller outside a
 * check can observe one.
 *
 * @return list<Ast\PendingConstraint>
 */
function pendingConstraintsOf(TypeCheckState $state, Ast\AstNode $node): array
{
    return $state->obligations->offsetExists($node) ? $state->obligations[$node][0] : [];
}

/** The solved dictionaries recorded beside this node's obligations, when it has any. */
function pendingDictsOf(TypeCheckState $state, Ast\AstNode $node): array
{
    return $state->obligations->offsetExists($node) ? $state->obligations[$node][1] : [];
}

/**
 * Record the obligations a node carries, or settle it with empty lists.
 *
 * Constraints and their solved dictionaries are written together, which is the invariant
 * {@see assertPendingDictsConsistentInExpr()} checks: a site with neither is detached, so the table
 * holds only outstanding work.
 *
 * @param list<Ast\PendingConstraint> $constraints
 * @param list<Ast\PendingConstraint> $dicts
 */
function setPendingObligations(
    TypeCheckState $state,
    Ast\AstNode $node,
    array $constraints,
    array $dicts = [],
): void {
    if ($constraints === [] && $dicts === []) {
        $state->obligations->offsetUnset($node);

        return;
    }

    improveConstraintsByFundeps($state, $constraints);

    $state->obligations[$node] = [$constraints, $dicts];
}

/**
 * Improve the constraints a body has recorded so far.
 *
 * A constraint is improved at the types it has when it is recorded, and a stack
 * layer is often unified later (`runWriter count` fixes `m` only when `runWriter`
 * takes it), so elaboration improves them again once the types are known.
 */
function improvePendingObligations(TypeCheckState $state): void
{
    $obligations = $state->obligations;
    $obligations->rewind();
    while ($obligations->valid()) {
        improveConstraintsByFundeps($state, $obligations->getInfo()[0] ?? []);
        $obligations->next();
    }
}

/**
 * What a use's functional dependencies determine: `class MonadReader r m | m -> r`
 * says a constraint's `m` fixes its `r`, so a wanted `MonadReader r (ReaderT Int m)`
 * names `r = Int` even though the expression never mentions it.
 *
 * @param list<Ast\PendingConstraint> $constraints
 */
function improveConstraintsByFundeps(TypeCheckState $state, array $constraints): void
{
    foreach ($constraints as $constraint) {
        improveConstraintFromInstances($state, $constraint);
    }
}

/**
 * Unify the positions `$wanted`'s class determines with what its instance says
 * they are, following the instance's own context so a layer underneath -- the
 * `WriterT` under a `StateT`, the `RWST` under an `IdentityT` -- is named too.
 */
function improveConstraintFromInstances(
    TypeCheckState $state,
    Ast\PendingConstraint $wanted,
    int $depth = 0,
): void {
    $fundeps = $state->classes[$wanted->class]['fundeps'] ?? [];
    if ($fundeps === [] || $depth > 8) {
        return;
    }

    $args = [];
    foreach ($wanted->args as $arg) {
        $args[] = prune($state, $arg);
    }

    // A dependency decides its positions only when every position it reads from
    // is known: `a b -> c` says nothing about `c` while `b` is open.
    $usable = [];
    foreach ($fundeps as $fundep) {
        $known = true;
        foreach ($fundep['from'] as $i) {
            $arg = $args[$i] ?? null;
            $known = $known && $arg instanceof Type && ! $arg instanceof TVar && ! $arg instanceof TVarApp;
        }
        if ($known) {
            $usable[] = $fundep;
        }
    }
    if ($usable === []) {
        return;
    }

    // An instance is a candidate when it agrees at every position the wanted
    // already fixes (`C Int String` at `C Int b`); the open ones are what the
    // dependency is asked to name.
    $candidates = [];
    foreach ($state->projectInstancesByClass[$wanted->class] ?? [] as $instance) {
        $instanceHead = $instance['instanceHead'] ?? null;
        if (! $instanceHead instanceof Ast\TypeNode) {
            continue;
        }

        $instanceArgs = $instanceHead instanceof Ast\TypeApp ? $instanceHead->args : [$instanceHead];
        if (\count($instanceArgs) !== \count($args)) {
            continue;
        }

        $bindings = [];
        $applies = true;
        foreach ($args as $i => $arg) {
            if ($arg instanceof TVar || $arg instanceof TVarApp) {
                continue;
            }
            $matched = matchInstanceHeadVars($state, $instanceArgs[$i], $arg);
            if ($matched === null) {
                $applies = false;
                break;
            }
            $bindings = [...$bindings, ...$matched];
        }
        if ($applies) {
            $candidates[] = [$instance, $bindings];
        }
    }

    // Two instances that agree where the wanted is fixed but not at a position a
    // dependency decides are a contradiction in the instance table, and
    // unification cannot be undone, so this pass picks no side: the ordinary
    // search reports the constraint.
    if (\count($candidates) !== 1) {
        return;
    }

    [$instance, $bindings] = $candidates[0];
    $instanceHead = $instance['instanceHead'];
    $instanceArgs = $instanceHead instanceof Ast\TypeApp ? $instanceHead->args : [$instanceHead];

    // Every decided position is checked before any of them is bound: unification
    // cannot be undone, so a later position that disagrees must not leave an
    // earlier one committed.
    $saved = $state->subst;
    try {
        bindFundepPositions($state, $usable, $args, $instanceArgs, $bindings);
    } catch (TypeError) {
        return;
    } finally {
        $state->subst = $saved;
    }

    bindFundepPositions($state, $usable, $args, $instanceArgs, $bindings);

    foreach ($instance['constraints'] ?? [] as $context) {
        if (! $context instanceof Ast\TypeApp || ! $context->con instanceof Ast\TypeCon) {
            continue;
        }

        $contextArgs = [];
        foreach ($context->args as $contextArg) {
            $contextArgs[] = instantiateContextArg($state, $contextArg, $bindings);
        }

        improveConstraintFromInstances(
            $state,
            new Ast\PendingConstraint($context->con->name, $contextArgs, ''),
            $depth + 1,
        );
    }
}

/**
 * Unify the positions the usable dependencies decide with the instance's.
 *
 * @param list<array{from: list<int>, to: list<int>}> $usable
 * @param list<Type> $args
 * @param list<Ast\TypeNode> $instanceArgs
 * @param array<string, Type> $bindings
 */
function bindFundepPositions(
    TypeCheckState $state,
    array $usable,
    array $args,
    array $instanceArgs,
    array $bindings,
): void {
    foreach ($usable as $fundep) {
        foreach ($fundep['to'] as $i) {
            unify(
                $state,
                $args[$i],
                instantiateContextArg($state, $instanceArgs[$i], $bindings),
            );
        }
    }
}

/** @return list<Ast\PendingConstraint> */
function pendingConstraintsFromExpr(TypeCheckState $state, Ast\AstNode $expr): array
{
    $pending = pendingConstraintsOf($state, $expr);
    if ($pending !== []) {
        return $pending;
    }

    if ($expr instanceof Ast\Apply) {
        return pendingConstraintsFromExpr($state, $expr->function);
    }

    return [];
}

/**
 * The pending constraints {@see pendingConstraintsFromExpr} returns together
 * with the solved dictionaries stored beside them.
 *
 * A scheme that carries its own solved list (§ Scheme::$dicts) hands it to the
 * node at instantiation, so a use site passes exactly the list the definition
 * was elaborated with. The second element is empty for a node whose constraints
 * came from somewhere that only produces obligations, and the caller then
 * solves them itself.
 *
 * @return array{0: list<Ast\PendingConstraint>, 1: list<Ast\PendingConstraint>}
 */
function pendingConstraintsAndDicts(TypeCheckState $state, Ast\AstNode $expr): array
{
    if ($state->obligations->offsetExists($expr)) {
        improvePendingObligations($state);

        return [$state->obligations[$expr][0], $state->obligations[$expr][1]];
    }

    if ($expr instanceof Ast\Apply) {
        return pendingConstraintsAndDicts($state, $expr->function);
    }

    return [[], []];
}

function clearPendingConstraints(TypeCheckState $state, Ast\AstNode $expr): void
{
    setPendingObligations($state, $expr, []);
    if ($expr instanceof Ast\Apply) {
        clearPendingConstraints($state, $expr->function);
    }
}

/**
 * Every pending constraint anywhere in an expression, deduplicated by class and
 * arguments, in first-seen order.
 *
 * The shallow {@see pendingConstraintsFromExpr} is enough for a local binding,
 * whose value is the constrained call itself, but a function body can carry
 * constraints in any sub-expression (`f x = if p then show x else "-"`), and
 * each of those has to become a dictionary parameter.
 *
 * With a state, constraints are keyed by the type their arguments have been
 * resolved to: two literals unified with the same variable are one `Num`
 * obligation, not two dictionary parameters.
 *
 * @return list<Ast\PendingConstraint>
 */
function pendingConstraintsDeep(Ast\AstNode $expr, ?TypeCheckState $state = null): array
{
    if ($state === null) {
        return [];
    }

    $found = [];
    $seen = [];
    $visit = static function (Ast\AstNode $node) use (&$found, &$seen, $state): void {
        foreach (pendingConstraintsOf($state, $node) as $constraint) {
            $args = \array_map(static fn (Type $arg): Type => prune($state, $arg), $constraint->args);
            $key = $constraint->class . ':' . constraintArgsKey($args);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $found[] = $constraint;
        }
    };

    walkAstValues($expr, $visit);

    return $found;
}

/**
 * Visit an expression and every walkable value below it. The tree nests nodes
 * in plain arrays, so one list level is flattened, and visited objects are
 * remembered because a node may be reachable twice.
 *
 * @param callable(Ast\AstNode): void $visit
 */
function walkAstValues(Ast\AstNode $expr, callable $visit): void
{
    $visited = [];
    $walk = static function (Ast\AstWalkable $root) use (&$walk, &$visited, $visit): void {
        if ($root instanceof Ast\AstNode) {
            if (isset($visited[\spl_object_id($root)])) {
                return;
            }

            $visited[\spl_object_id($root)] = true;
            $visit($root);
        }

        foreach ($root->childValues() as $child) {
            foreach (\is_array($child) ? $child : [$child] as $value) {
                if ($value instanceof Ast\AstWalkable) {
                    $walk($value);
                }
            }
        }
    };
    $walk($expr);
}

/**
 * Assert that every node still carrying pending constraints carries solved
 * dictionaries that describe the same obligations, or none at all.
 *
 * The two lists are written together -- the constraints a scheme was
 * instantiated with and the dictionaries that scheme was elaborated with -- and
 * the evidence passes read the second. A path that refreshes one without the
 * other leaves a list over variables the other never had (`Tag a` where the
 * definition took `Tag t122`), which the arity assertions cannot see because
 * both sides are still the same length. The walk runs on every elaborated body:
 * it reads the tree the elaborator just built and costs no measurable time.
 */
function assertPendingDictsConsistentInExpr(TypeCheckState $state, Ast\AstNode $expr): void
{
    walkAstValues($expr, static function (Ast\AstNode $node) use ($state): void {
        $pending = pendingConstraintsOf($state, $node);
        $dicts = pendingDictsOf($state, $node);
        if ($pending === [] || $dicts === []) {
            return;
        }

        $dictClasses = [];
        $dictVars = [];
        foreach ($dicts as $dict) {
            $dictClasses[$dict->class] = true;
            foreach ($dict->args as $arg) {
                $dictVars += typeVars($arg);
            }
        }

        $constraintClasses = [];
        $constraintVars = [];
        foreach ($pending as $constraint) {
            if (! constraintIsErased($constraint)) {
                $constraintClasses[$constraint->class] = true;
            }
            foreach ($constraint->args as $arg) {
                $constraintVars += typeVars($arg);
            }
        }

        $missing = \array_diff_key($constraintClasses, $dictClasses);
        $stray = \array_diff_key($dictVars, $constraintVars);

        foreach (\array_keys($stray) as $variable) {
            if (isQuantifiedVar($variable)) {
                unset($stray[$variable]);
            }
        }
        if ($missing !== [] || $stray !== []) {
            throw new \RuntimeException(
                'pending dictionary list does not match its constraints at line ' . $node->line
                . ': missing classes [' . \implode(',', \array_keys($missing)) . ']'
                . ', stray vars [' . \implode(',', \array_keys($stray)) . ']',
            );
        }
    });
}

/** @param list<Ast\PendingConstraint> $constraints */
function constraintsResolvable(TypeCheckState $state, array $constraints): bool
{
    foreach ($constraints as $constraint) {
        if (constraintIsErased($constraint)) {
            if (! erasedConstraintSatisfied($state, $constraint)) {
                return false;
            }

            continue;
        }

        $resolved = constraintInstanceHead($state, $constraint);
        if ($resolved === null) {
            return false;
        }

        if ($resolved['ambient'] !== null) {
            continue;
        }

        $head = $resolved['instanceHead'];
        if ($head instanceof TVar) {
            return false;
        }

        foreach (instanceLeafConstraints($state, $constraint) ?? [$constraint] as $leaf) {
            $leafHead = constraintHeadType($state, $leaf->args);
            if ($leafHead instanceof TVar && ambientEvidenceFor($state, $leaf) === null) {
                return false;
            }
        }

        if (! findProjectInstance($state, $constraint->class, $head)) {
            return false;
        }

        if (! findUniqueProjectInstance($state, $constraint->class, $head)) {
            return false;
        }
    }

    return true;
}
