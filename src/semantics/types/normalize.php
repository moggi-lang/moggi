<?php declare(strict_types=1);

namespace Moggi\Semantics\Types;

use function Moggi\Semantics\TypeExpr\canonicalNatDigits;

use Moggi\Semantics\TypeExpr\TArrow;
use Moggi\Semantics\TypeExpr\TCon;
use Moggi\Semantics\TypeExpr\TCharLit;
use Moggi\Semantics\TypeExpr\TNatLit;
use Moggi\Semantics\TypeExpr\TPromoted;
use Moggi\Semantics\TypeExpr\TStringLit;
use Moggi\Semantics\TypeExpr\TUnit;
use Moggi\Semantics\TypeExpr\TVar;
use Moggi\Semantics\TypeExpr\TVarApp;
use Moggi\Semantics\TypeExpr\Type;
use Moggi\Syntax\Ast;

/**
 * Shared type normalization: prune (var/kind subst), expand synonyms, and
 * optionally reduce associated families. Eq solving, Generic derive, and tests
 * should all go through this rather than ad-hoc expanders.
 *
 * @param array<string, true> $expanding synonym names currently being expanded
 * @param bool $reduceFamilies when false, leave associated family apps stuck
 *   (needed during unify / apply so `Rep Foo x` stays nominal opposite `Rep a b`)
 */
function normalizeType(
    TypeCheckState $state,
    Type $type,
    array $expanding = [],
    bool $reduceFamilies = true,
): Type {
    $type = prune($state, $type);

    if ($type instanceof TArrow) {
        $from = normalizeType($state, $type->from, $expanding, $reduceFamilies);
        $to = normalizeType($state, $type->to, $expanding, $reduceFamilies);

        return $from === $type->from && $to === $type->to
            ? $type
            : new TArrow($from, $to);
    }

    if ($type instanceof TCon && $type->name === '->' && \count($type->args) === 2) {
        return new TArrow(
            normalizeType($state, $type->args[0], $expanding, $reduceFamilies),
            normalizeType($state, $type->args[1], $expanding, $reduceFamilies),
        );
    }

    if (! $type instanceof TCon) {
        return mapTypeChildren(
            $type,
            static fn (Type $child): Type => normalizeType($state, $child, $expanding, $reduceFamilies),
        );
    }

    $args = [];
    $changed = false;
    foreach ($type->args as $arg) {
        $normalized = normalizeType($state, $arg, $expanding, $reduceFamilies);
        $args[] = $normalized;
        if ($normalized !== $arg) {
            $changed = true;
        }
    }
    if ($changed) {
        $type = new TCon($type->name, $args, $type->module);
    }

    $familyReduced = reduceTypeFamily($state, $type);
    if ($familyReduced !== null) {
        return normalizeType($state, $familyReduced, $expanding, $reduceFamilies);
    }

    if (isReducibleFamily($state, $type->name)) {
        return $type;
    }

    if ($reduceFamilies) {
        $reduced = reduceAssociatedFamily($state, $type);
        if ($reduced !== null) {
            return normalizeType($state, $reduced, $expanding, $reduceFamilies);
        }
    }

    $syn = $state->typeSynonyms[$type->name] ?? $state->supportTypes[$type->name] ?? null;
    if ($syn === null || isset($syn['family'])) {
        return $type;
    }
    if (! synonymIsNamedBy($type, $syn)) {
        return $type;
    }

    if (isset($expanding[$type->name])) {
        return $type;
    }

    $params = $syn['params'];
    $arity = \count($params);

    if (\count($args) < $arity) {
        return $type;
    }

    return expandSynonymInNormalizedType($state, $type->name, $syn, $args, $expanding, $reduceFamilies);
}

/**
 * Reduce associated type family applications (forward only, non-injective).
 * Returns null when the head is not an associated family or is under-applied /
 * does not yet match any equation (e.g. still polymorphic).
 * Errors on overlapping equations (coherence).
 */
function reduceAssociatedFamily(TypeCheckState $state, TCon $type): ?Type
{
    $family = $state->associatedFamilies[$type->name] ?? null;
    if ($family === null) {
        return null;
    }

    $arity = \count($family['params']);
    $args = $type->args;
    if (\count($args) < $arity) {
        return null;
    }

    $headArgs = \array_slice($args, 0, $arity);
    $remaining = \array_slice($args, $arity);
    $className = $family['class'];
    $equations = $state->associatedEquations[$className][$type->name] ?? [];

    $matches = [];
    foreach ($equations as $eq) {
        $mapping = matchAssociatedEquationArgs($state, $eq['lhsArgs'], $headArgs);
        if ($mapping !== null) {
            $matches[] = ['eq' => $eq, 'mapping' => $mapping];
        }
    }

    if ($matches === []) {
        return null;
    }

    if (\count($matches) > 1) {
        throw typeFail(
            $state,
            "overlapping associated type equations for `{$type->name}`"
                . ' (class `' . $className . '`)',
        );
    }

    $match = $matches[0];
    /** @var array<string, Type> $typeMapping */
    $typeMapping = $match['mapping'];
    $astMapping = [];
    foreach ($typeMapping as $var => $t) {
        $astMapping[$var] = internalTypeToAst($t, $state->subst);
    }

    $rhsAst = substituteTypeAstParams($match['eq']['rhs'], $astMapping);
    $reduced = typeAstToInternalForNormalize($state, $rhsAst, []);

    if ($remaining !== []) {
        $reduced = prune($state, $reduced);
        if (! $reduced instanceof TCon) {
            throw typeFail(
                $state,
                "associated type `{$type->name}` reduced to a non-constructor type that cannot take arguments",
            );
        }
        $reduced = new TCon($reduced->name, [...$reduced->args, ...$remaining], $reduced->module);
    }

    return $reduced;
}

/**
 * Match associated equation LHS args against concrete (normalized) head args.
 * Unlike matchInstanceHeadVars, constructor names are checked (needed for
 * nullary heads like `Bool`).
 *
 * @param list<Ast\TypeNode> $lhsArgs
 * @param list<Type> $targetArgs
 * @return array<string, Type>|null
 */
function matchAssociatedEquationArgs(TypeCheckState $state, array $lhsArgs, array $targetArgs): ?array
{
    if (\count($lhsArgs) !== \count($targetArgs)) {
        return null;
    }

    $mapping = [];
    foreach ($lhsArgs as $i => $lhs) {
        $sub = matchAssociatedTypePattern($state, $lhs, $targetArgs[$i]);
        if ($sub === null) {
            return null;
        }
        foreach ($sub as $name => $bound) {
            if (isset($mapping[$name])) {
                if (typeToString(prune($state, $mapping[$name])) !== typeToString(prune($state, $bound))) {
                    return null;
                }

                continue;
            }
            $mapping[$name] = $bound;
        }
    }

    return $mapping;
}

/**
 * @return array<string, Type>|null
 */
function matchAssociatedTypePattern(TypeCheckState $state, Ast\TypeNode $pattern, Type $target): ?array
{
    $target = prune($state, $target);

    if ($pattern instanceof Ast\TypeVar) {
        if ($pattern->name === '_') {
            return [];
        }

        return [$pattern->name => $target];
    }

    if ($pattern instanceof Ast\TypePromoted) {
        return $target instanceof TPromoted
            && $target->name === $pattern->name
            && $target->args === []
            ? []
            : null;
    }

    if ($pattern instanceof Ast\TypeStringLit) {
        return $target instanceof TStringLit && $target->value === $pattern->value ? [] : null;
    }

    if ($pattern instanceof Ast\TypeCharLit) {
        return $target instanceof TCharLit && $target->value === $pattern->value ? [] : null;
    }

    if ($pattern instanceof Ast\TypeNatLit) {
        return $target instanceof TNatLit && $target->digits === $pattern->digits ? [] : null;
    }

    if ($pattern instanceof Ast\TypeUnit) {
        return $target instanceof TUnit ? [] : null;
    }

    if ($pattern instanceof Ast\TypeArrow) {
        if ($target instanceof TArrow) {
            $fromTarget = $target->from;
            $toTarget = $target->to;
        } elseif ($target instanceof TCon && $target->name === '->' && \count($target->args) === 2) {
            $fromTarget = $target->args[0];
            $toTarget = $target->args[1];
        } else {
            return null;
        }

        $subFrom = matchAssociatedTypePattern($state, $pattern->from, $fromTarget);
        if ($subFrom === null) {
            return null;
        }
        $subTo = matchAssociatedTypePattern($state, $pattern->to, $toTarget);
        if ($subTo === null) {
            return null;
        }
        foreach ($subTo as $name => $bound) {
            $subFrom[$name] = $bound;
        }

        return $subFrom;
    }

    if ($pattern instanceof Ast\TypeQualified) {
        $syn = $state->qualifiedTypeSynonyms[$pattern->module][$pattern->name] ?? null;
        if (\is_array($syn) && ! isset($syn['family'])
            && ($syn['params'] ?? []) === []
            && ($syn['rhs'] ?? null) instanceof Ast\TypeNode
        ) {
            $expanded = matchAssociatedTypePattern($state, $syn['rhs'], $target);
            if ($expanded !== null) {
                return $expanded;
            }
        }
        $declaring = qualifiedTypeDeclaringModule($state, $pattern->module, $pattern->name);
        if ($target instanceof TCon && $target->name === $pattern->name && $target->args === []
            && (! \is_string($declaring) || $declaring === '' || ! \is_string($target->module ?? null) || $target->module === '' || $target->module === $declaring)
        ) {
            return [];
        }

        return null;
    }

    if ($pattern instanceof Ast\TypeCon) {
        $syn = $state->typeSynonyms[$pattern->name] ?? null;
        if (\is_array($syn) && ! isset($syn['family'])
            && ($syn['params'] ?? []) === []
            && ($syn['rhs'] ?? null) instanceof Ast\TypeNode
        ) {
            $expanded = matchAssociatedTypePattern($state, $syn['rhs'], $target);
            if ($expanded !== null) {
                return $expanded;
            }
        }
        if ($target instanceof TCon && $target->name === $pattern->name && $target->args === []) {
            return [];
        }

        if (($syn['body'] ?? null) instanceof Type) {
            $bodyAst = internalTypeToAst($syn['body'], $state->subst);
            if (! ($bodyAst instanceof Ast\TypeCon && $bodyAst->name === $pattern->name)) {
                return matchAssociatedTypePattern($state, $bodyAst, $target);
            }
        }

        return null;
    }

    if ($pattern instanceof Ast\TypeApp) {
        $flat = flattenTypeAppPattern($pattern);
        if ($flat === null) {
            return null;
        }
        [$headName, $argPatterns] = $flat;
        $headAst = $pattern;
        while ($headAst instanceof Ast\TypeApp) {
            $headAst = $headAst->con;
        }
        if ($headAst instanceof Ast\TypeCon) {
            $syn = $state->typeSynonyms[$headAst->name] ?? null;
            if (\is_array($syn) && ! isset($syn['family'])
                && ($syn['params'] ?? null) !== null
                && \count($syn['params']) === \count($argPatterns)
                && ($syn['rhs'] ?? null) instanceof Ast\TypeNode
            ) {
                $synMapping = [];
                foreach ($syn['params'] as $i => $paramName) {
                    $synMapping[$paramName] = $argPatterns[$i];
                }
                $expanded = matchAssociatedTypePattern(
                    $state,
                    substituteTypeAstParams($syn['rhs'], $synMapping),
                    $target,
                );
                if ($expanded !== null) {
                    return $expanded;
                }
            }
        }
        // A promoted constructor application (`'S n`) is a `TPromoted` in a
        // written type and can arrive as a `TCon` from an elaborated one; a
        // family equation matches either spelling of the same constructor.
        if (! ($target instanceof TCon || $target instanceof TPromoted)
            || $target->name !== $headName
        ) {
            return null;
        }
        if (\count($argPatterns) !== \count($target->args)) {
            return null;
        }

        $mapping = [];
        foreach ($argPatterns as $i => $argPat) {
            $sub = matchAssociatedTypePattern($state, $argPat, $target->args[$i]);
            if ($sub === null) {
                return null;
            }
            foreach ($sub as $name => $bound) {
                $mapping[$name] = $bound;
            }
        }

        return $mapping;
    }

    return null;
}

/** Whether a name denotes a declared closed type family. */
function isTypeFamilyDeclared(TypeCheckState $state, string $name): bool
{
    return isset($state->typeSynonyms[$name]['family']);
}

/**
 * A family the compiler can reduce here, whether the module imported it or it
 * arrived as a synonym's private support. Reduction is not scope: a name a
 * program cannot spell still answers inside an imported synonym's body.
 */
function isReducibleFamily(TypeCheckState $state, string $name): bool
{
    return isTypeFamilyDeclared($state, $name)
        || isset($state->supportTypes[$name]['family']);
}

/**
 * Reduce a closed type family application, or nothing when it is stuck.
 *
 * Equations are tried in the order the declaration writes them and the first
 * match wins. That order is the whole semantics of a closed family, and it is
 * what makes `a ~ a` followed by `_ ~ _` decidable: the catch-all is simply the
 * last equation to be tried.
 *
 * `Compare` is reduced by the compiler once its equations (there are none) fail:
 * ordering two literals has no finite set of equations, so the ordering
 * primitive is built in wherever the name is declared. It answers for `Nat` and
 * `Symbol` literals and is otherwise stuck, like any application whose equations
 * do not match. The four `Nat` arithmetic names are reduced the same way, for
 * the same reason — the shared tail below answers for them by name (see
 * {@see reduceNatArithmetic}).
 */
function reduceTypeFamily(TypeCheckState $state, TCon $type): ?Type
{
    $family = $state->typeSynonyms[$type->name]['family']
        ?? $state->supportTypes[$type->name]['family']
        ?? null;

    // A primitive (`+`, `-`, `Compare`, `Text`) is not a declaration a module
    // carries: the compiler answers for it by name on the whole application,
    // so an imported equation's `M (n - 2)` still subtracts two literals even
    // though `-` is not in the importing module's scope. A declared family is
    // matched on its parameter arity and recurses through its equations below.
    $headArgs = $type->args;
    $remaining = [];
    if ($family !== null) {
        $arity = \count($family['params']);
        if (\count($type->args) < $arity) {
            return null;
        }

        $headArgs = \array_slice($type->args, 0, $arity);
        $remaining = \array_slice($type->args, $arity);
    }

    // `TypeError msg` is @base@'s user-written compile error: it has no
    // equations because its whole meaning is to report `msg` where it is used.
    // It reduces to an error once the message is concrete and stays stuck while
    // the message still mentions a variable, as GHC's does.
    if ($family !== null && $type->name === 'TypeError' && \count($headArgs) === 1) {
        $rendered = renderTypeErrorMessage($headArgs[0]);
        if ($rendered !== null) {
            throw typeFail($state, $rendered);
        }

        return null;
    }

    foreach ($family['equations'] ?? [] as $equation) {
        $mapping = matchAssociatedEquationArgs($state, $equation['lhsArgs'], $headArgs);
        if ($mapping === null) {
            continue;
        }

        $astMapping = [];
        foreach ($mapping as $var => $matched) {
            $astMapping[$var] = internalTypeToAst($matched, $state->subst);
        }
        $rhsAst = substituteTypeAstParams($equation['rhs'], $astMapping);

        // A recursive equation only terminates when a recursive call makes
        // structural progress: `F a ('S n) = F a n` passes the `n` inside the
        // matched `'S n`, so it reduces however many other arguments are
        // variables. A call built from the same variable (`Mod8 n = Mod8 (n
        // - 64)`) has no smaller argument and would unfold forever, so the
        // application is left stuck. Decided here, before the right-hand side
        // is elaborated, because elaborating it would reduce the recursive
        // call and never return.
        if (! everyRecursiveCallProgresses($state, $rhsAst, $type->name, $headArgs)) {
            return null;
        }

        $reduced = typeAstToInternalForNormalize($state, $rhsAst, []);

        if ($remaining !== []) {
            $reduced = prune($state, $reduced);
            if (! $reduced instanceof TCon) {
                throw typeFail(
                    $state,
                    "type family `{$type->name}` reduced to a non-constructor type that cannot take arguments",
                );
            }
            $reduced = new TCon($reduced->name, [...$reduced->args, ...$remaining], $reduced->module);
        }

        return $reduced;
    }

    // The compiler's primitive type functions answer by name whatever the
    // module imported: `+`, `-`, `*`, `^`, `Div`, `Mod`, `Log2`, the ordering
    // names, and the `Symbol`/`Char` functions. This is the same tail a
    // declared family reaches when its equations do not match.
    if (\count($headArgs) === 2) {
        $arithmetic = reduceNatArithmetic($type->name, $headArgs[0], $headArgs[1]);
        if ($arithmetic !== null) {
            return $arithmetic;
        }
    }

    $literal = reduceLiteralFamily($type->name, $headArgs);
    if ($literal !== null) {
        return $literal;
    }

    if (\in_array($type->name, ['Compare', 'CmpNat', 'CmpSymbol', 'CmpChar'], true)
        && \count($headArgs) === 2
    ) {
        return compareTypeLiterals($headArgs[0], $headArgs[1]);
    }

    return null;
}

/**
 * Whether every direct recursive call in a substituted right-hand side is
 * smaller than the application it replaces.
 *
 * A family that does not recurse has nothing to check. A call that repeats the
 * application (`F n = F n`) or builds its argument out of the same variable
 * (`Mod8 n = Mod8 (n - 64)`) has no smaller argument and answers false: the
 * application stays stuck rather than unfolding forever.
 *
 * @param list<Type> $args the application's arguments, as matched
 */
function everyRecursiveCallProgresses(
    TypeCheckState $state,
    Ast\TypeNode $rhs,
    string $family,
    array $args,
): bool {
    // Both sides are read back through the same converter, so an elaborated
    // promoted constructor (`TCon 'S`) and a written one (`TPromoted 'S`) are
    // compared in one representation.
    $oldArgs = [];
    foreach ($args as $arg) {
        $oldArgs[] = normalizeType(
            $state,
            typeAstToInternalForNormalize($state, internalTypeToAst($arg, $state->subst), []),
        );
    }

    $calls = [];
    collectFamilyApplications($rhs, $family, $calls);

    foreach ($calls as $call) {
        $newArgs = [];
        foreach ($call as $argAst) {
            // An argument that itself applies the family is not something to
            // measure here; leave the whole application stuck.
            $nested = [];
            collectFamilyApplications($argAst, $family, $nested);
            if ($nested !== []) {
                return false;
            }

            // Normalize after converting: a primitive family (`-`) reached
            // through a support entry is not in `typeSynonyms`, and the
            // normalizer is what reduces it by name.
            $newArgs[] = normalizeType(
                $state,
                typeAstToInternalForNormalize($state, $argAst, []),
            );
        }

        if (! familyCallProgresses($newArgs, $oldArgs)) {
            return false;
        }
    }

    return true;
}

/** Every application of `$family` in an equation, with its arguments. @param list<list<Ast\TypeNode>> $calls */
function collectFamilyApplications(Ast\AstWalkable $node, string $family, array &$calls): void
{
    if ($node instanceof Ast\TypeApp
        && $node->con instanceof Ast\TypeCon
        && $node->con->name === $family
    ) {
        $calls[] = $node->args;
    }

    foreach ($node->childValues() as $child) {
        foreach (\is_array($child) ? $child : [$child] as $value) {
            if ($value instanceof Ast\AstWalkable) {
                collectFamilyApplications($value, $family, $calls);
            }
        }
    }
}

/**
 * Whether a recursive call is smaller than the application it replaces: some
 * argument is a smaller `Nat` literal, or a strict subterm of the argument in
 * that position (`n` for `'S n`).
 *
 * @param list<Type> $newArgs
 * @param list<Type> $oldArgs
 */
function familyCallProgresses(array $newArgs, array $oldArgs): bool
{
    foreach ($newArgs as $index => $new) {
        $old = $oldArgs[$index] ?? null;
        if ($old === null) {
            continue;
        }

        if ($new instanceof TNatLit && $old instanceof TNatLit
            && compareNatDigits($new->digits, $old->digits) < 0
        ) {
            return true;
        }

        if (occursStrictlyIn($new, $old)) {
            return true;
        }
    }

    return false;
}

/** Whether `$needle` is a strict subterm of `$haystack`. */
function occursStrictlyIn(Type $needle, Type $haystack): bool
{
    foreach (typeChildren($haystack) as $child) {
        if (occursIn($needle, $child)) {
            return true;
        }
    }

    return false;
}

/** Whether `$needle` is `$haystack` or a subterm of it, compared structurally. */
function occursIn(Type $needle, Type $haystack): bool
{
    if (typeToString($needle) === typeToString($haystack)) {
        return true;
    }

    foreach (typeChildren($haystack) as $child) {
        if (occursIn($needle, $child)) {
            return true;
        }
    }

    return false;
}

/**
 * The text of a `TypeError` message, or nothing when it is not yet concrete.
 *
 * `base` promotes the constructors of `ErrorMessage` (`'Text`, `'ShowType`,
 * `':<>:`, `':$$:`); Moggi declares them as families of kind `ErrorMessage`
 * because a data declaration cannot have a `Symbol` field, so both spellings
 * arrive here as an application node and are read by name. A part that is still
 * a variable leaves the whole message unconcrete, which keeps the application
 * stuck rather than reporting a half-built message.
 */
function renderTypeErrorMessage(Type $message): ?string
{
    $head = match (true) {
        $message instanceof TCon, $message instanceof TPromoted => $message->name,
        default => null,
    };
    if ($head === null) {
        return null;
    }
    $args = $message->args;

    if ($head === 'Text' && \count($args) === 1 && $args[0] instanceof TStringLit) {
        return $args[0]->value;
    }

    if ($head === 'ShowType' && \count($args) === 1) {
        return typeToString($args[0]);
    }

    if (($head === ':<>:' || $head === ':$$:') && \count($args) === 2) {
        $left = renderTypeErrorMessage($args[0]);
        $right = renderTypeErrorMessage($args[1]);
        if ($left === null || $right === null) {
            return null;
        }

        return $left . ($head === ':$$:' ? "\n" : '') . $right;
    }

    return null;
}

/** The `Ordering` a comparison of two type literals has, or nothing when they do not compare. */
function compareTypeLiterals(Type $left, Type $right): ?TPromoted
{
    if ($left instanceof TNatLit && $right instanceof TNatLit) {
        $order = compareNatDigits($left->digits, $right->digits);

        return new TPromoted($order < 0 ? 'LT' : ($order > 0 ? 'GT' : 'EQ'));
    }

    if ($left instanceof TStringLit && $right instanceof TStringLit) {
        $order = \strcmp($left->value, $right->value);

        return new TPromoted($order < 0 ? 'LT' : ($order > 0 ? 'GT' : 'EQ'));
    }

    // Characters order by scalar value, which is also code-point order.
    if ($left instanceof TCharLit && $right instanceof TCharLit) {
        $order = $left->value <=> $right->value;

        return new TPromoted($order < 0 ? 'LT' : ($order > 0 ? 'GT' : 'EQ'));
    }

    return null;
}

/**
 * The value of a built-in `Nat` arithmetic application, or nothing when it is
 * stuck.
 *
 * `+`, `-`, `*` and `^` are GHC's type-level arithmetic. Their equations could
 * never enumerate the literal pairs, so the compiler answers for them wherever
 * the name is declared, like `Compare`. The answer is a canonical literal, which
 * is what lets a type indexed by `8 + 8` be the same type as one indexed by 16;
 * anything that is not two `Nat` literals stays stuck, so a family written over
 * a variable still reduces only once that variable is known.
 */
function reduceNatArithmetic(string $name, Type $left, Type $right): ?Type
{
    if (! $left instanceof TNatLit || ! $right instanceof TNatLit) {
        return null;
    }

    return match ($name) {
        '+' => new TNatLit(natSum($left->digits, $right->digits)),
        '-' => new TNatLit(natDifference($left->digits, $right->digits)),
        '*' => new TNatLit(natProduct($left->digits, $right->digits)),
        '^' => natPower($left->digits, $right->digits),
        // `Div x 0` and `Mod x 0` have no value, so they stay stuck.
        'Div' => $right->digits === '0'
            ? null
            : new TNatLit(natDivMod($left->digits, $right->digits)[0]),
        'Mod' => $right->digits === '0'
            ? null
            : new TNatLit(natDivMod($left->digits, $right->digits)[1]),
        default => null,
    };
}

/**
 * The value of a one-argument or symbol-shaped built-in type function, or
 * nothing when it is stuck.
 *
 * `Log2` and the `Symbol`/`Char` functions are GHC's, and their equations could
 * not be written down for the same reason the arithmetic ones could not: the
 * arguments are literals, not constructors. `UnconsSymbol` is left out because
 * its answer is a promoted @Maybe@ of a promoted pair, and Moggi promotes only
 * the data constructors a program declares.
 *
 * @param list<Type> $args
 */
function reduceLiteralFamily(string $name, array $args): ?Type
{
    return match ($name) {
        'Log2' => \count($args) === 1 && $args[0] instanceof TNatLit && $args[0]->digits !== '0'
            ? new TNatLit(natLog2($args[0]->digits))
            : null,
        'AppendSymbol' => \count($args) === 2 && $args[0] instanceof TStringLit && $args[1] instanceof TStringLit
            ? new TStringLit($args[0]->value . $args[1]->value)
            : null,
        'ConsSymbol' => \count($args) === 2 && $args[0] instanceof TCharLit && $args[1] instanceof TStringLit
            ? new TStringLit(utf8Scalar($args[0]->value) . $args[1]->value)
            : null,
        'CharToNat' => \count($args) === 1 && $args[0] instanceof TCharLit
            ? new TNatLit((string) $args[0]->value)
            : null,
        'NatToChar' => \count($args) === 1 && $args[0] instanceof TNatLit
            ? natToCharLiteral($args[0]->digits)
            : null,
        default => null,
    };
}

/**
 * A `Char` literal for a `Nat` literal, or nothing when the number is not one.
 *
 * Values past the Unicode range and the surrogate halves have no character, so
 * the application stays stuck rather than inventing one.
 */
function natToCharLiteral(string $digits): ?TCharLit
{
    if (\strlen($digits) > 7 || compareNatDigits($digits, '1114111') > 0) {
        return null;
    }

    $value = (int) $digits;
    if ($value >= 0xD800 && $value <= 0xDFFF) {
        return null;
    }

    return new TCharLit($value);
}

/**
 * Quotient and remainder of two canonical digit strings.
 *
 * Schoolbook long division: one quotient digit per dividend digit, found by
 * subtracting the divisor at most nine times.
 *
 * @return array{0: string, 1: string}
 */
function natDivMod(string $dividend, string $divisor): array
{
    $quotient = '';
    $remainder = '0';

    for ($i = 0; $i < \strlen($dividend); $i++) {
        $remainder = canonicalNatDigits(($remainder === '0' ? '' : $remainder) . $dividend[$i]);
        $digit = 0;
        while (compareNatDigits($remainder, $divisor) >= 0) {
            $remainder = natDifference($remainder, $divisor);
            $digit++;
        }
        $quotient .= \chr(48 + $digit);
    }

    return [canonicalNatDigits($quotient), $remainder];
}

/**
 * The base-2 logarithm of a canonical digit string, rounded down.
 *
 * Repeated halving counts the bits; the caller has excluded zero, which has no
 * logarithm.
 */
function natLog2(string $digits): string
{
    $count = '0';
    $value = $digits;

    while (compareNatDigits($value, '1') > 0) {
        $value = natDivMod($value, '2')[0];
        $count = natSum($count, '1');
    }

    return $count;
}

/** The UTF-8 bytes of a Unicode scalar, as a `Symbol` holds them. */
function utf8Scalar(int $value): string
{
    if ($value < 0x80) {
        return \chr($value);
    }

    if ($value < 0x800) {
        return \chr(0xC0 | ($value >> 6)) . \chr(0x80 | ($value & 0x3F));
    }

    if ($value < 0x10000) {
        return \chr(0xE0 | ($value >> 12))
            . \chr(0x80 | (($value >> 6) & 0x3F))
            . \chr(0x80 | ($value & 0x3F));
    }

    return \chr(0xF0 | ($value >> 18))
        . \chr(0x80 | (($value >> 12) & 0x3F))
        . \chr(0x80 | (($value >> 6) & 0x3F))
        . \chr(0x80 | ($value & 0x3F));
}

/** Sum of two canonical digit strings. */
function natSum(string $left, string $right): string
{
    $result = '';
    $carry = 0;
    $i = \strlen($left) - 1;
    $j = \strlen($right) - 1;

    while ($i >= 0 || $j >= 0 || $carry !== 0) {
        $sum = $carry
            + ($i >= 0 ? \ord($left[$i]) - 48 : 0)
            + ($j >= 0 ? \ord($right[$j]) - 48 : 0);
        $result = \chr(48 + $sum % 10) . $result;
        $carry = \intdiv($sum, 10);
        $i--;
        $j--;
    }

    return $result;
}

/**
 * Difference of two canonical digit strings, stopping at zero.
 *
 * @see https://www.haskell.org/onlinereport/haskell2010/haskellch6.html — GHC's
 *   `(-)` on `Nat` saturates, and so does this one: `3 - 8` is `0`, not a kind
 *   error about a negative number.
 */
function natDifference(string $left, string $right): string
{
    if (compareNatDigits($left, $right) < 0) {
        return '0';
    }

    $result = '';
    $borrow = 0;
    $j = \strlen($right) - 1;

    for ($i = \strlen($left) - 1; $i >= 0; $i--) {
        $digit = (\ord($left[$i]) - 48) - $borrow - ($j >= 0 ? \ord($right[$j]) - 48 : 0);
        if ($digit < 0) {
            $digit += 10;
            $borrow = 1;
        } else {
            $borrow = 0;
        }
        $result = \chr(48 + $digit) . $result;
        $j--;
    }

    return canonicalNatDigits($result);
}

/** Product of two canonical digit strings. */
function natProduct(string $left, string $right): string
{
    if ($left === '0' || $right === '0') {
        return '0';
    }

    $columns = \array_fill(0, \strlen($left) + \strlen($right), 0);
    for ($i = \strlen($left) - 1; $i >= 0; $i--) {
        for ($j = \strlen($right) - 1; $j >= 0; $j--) {
            $product = (\ord($left[$i]) - 48) * (\ord($right[$j]) - 48) + $columns[$i + $j + 1];
            $columns[$i + $j + 1] = $product % 10;
            $columns[$i + $j] += \intdiv($product, 10);
        }
    }

    $digits = '';
    foreach ($columns as $column) {
        $digits .= \chr(48 + $column);
    }

    return canonicalNatDigits($digits);
}

/**
 * A power whose exponent is a small literal, or nothing when it is too large to
 * answer.
 *
 * The exponent bounds keep a stray `2 ^ 100000000` from turning a type error
 * into a compiler that never returns: past those sizes the application stays
 * stuck, and using it as a type then reports the family as unreduced.
 */
function natPower(string $base, string $exponent): ?Type
{
    if (\strlen($exponent) > 6) {
        return null;
    }

    $remaining = (int) $exponent;
    $result = '1';
    $factor = $base;

    while ($remaining > 0) {
        if ($remaining % 2 === 1) {
            $result = natProduct($result, $factor);
        }
        $remaining = \intdiv($remaining, 2);
        if ($remaining > 0) {
            $factor = natProduct($factor, $factor);
        }
        if (\strlen($result) > 100000 || \strlen($factor) > 100000) {
            return null;
        }
    }

    return new TNatLit($result);
}

/** Compare two canonical digit strings as natural numbers. */
function compareNatDigits(string $left, string $right): int
{
    if (\strlen($left) !== \strlen($right)) {
        return \strlen($left) <=> \strlen($right);
    }

    return \strcmp($left, $right) <=> 0;
}

/**
 * @return array{0: string, 1: list<Ast\TypeNode>}|null
 */
function flattenTypeAppPattern(Ast\TypeNode $pattern): ?array
{
    if ($pattern instanceof Ast\TypeCon) {
        return [$pattern->name, []];
    }

    if (! $pattern instanceof Ast\TypeApp) {
        return null;
    }

    $args = [];
    $type = $pattern;
    while ($type instanceof Ast\TypeApp) {
        for ($i = \count($type->args) - 1; $i >= 0; $i--) {
            $args[] = $type->args[$i];
        }
        $type = $type->con;
    }

    if ($type instanceof Ast\TypeCon || $type instanceof Ast\TypePromoted) {
        return [$type->name, \array_reverse($args)];
    }

    return null;
}

/**
 * Whether the synonym table's entry for a name is the declaration this
 * constructor names.
 *
 * A module may declare `type TypeRep = …` beside an imported `TypeRep` (base's
 * `Data.Typeable` does). A type written as `I.TypeRep a` carries the module it
 * came from, so expanding the local entry for it would substitute a different
 * type's body.
 *
 * @param array<string, mixed> $syn a `typeSynonyms` entry
 */
function synonymIsNamedBy(TCon $type, array $syn): bool
{
    $declaredIn = $syn['module'] ?? null;
    if (! \is_string($declaredIn) || $declaredIn === '' || $type->module === null) {
        return true;
    }

    return $type->module === $declaredIn;
}

/**
 * Expand a fully-applied (or over-applied) synonym, then re-normalize.
 *
 * @param array{params: list<string>, rhs: Ast\TypeNode} $syn
 * @param list<Type> $args
 * @param array<string, true> $expanding
 */
/**
 * The synonym body applied to the arguments its parameters did not consume.
 *
 * @param list<Type> $extra
 */
function appendTypeArgs(TypeCheckState $state, Type $head, array $extra, string $name): Type
{
    if ($extra === []) {
        return $head;
    }
    $head = prune($state, $head);
    if (! $head instanceof TCon) {
        throw typeFail(
            $state,
            "type synonym `{$name}` expanded to a non-constructor type that cannot take arguments",
        );
    }

    return new TCon($head->name, [...$head->args, ...$extra], $head->module);
}

function expandSynonymInNormalizedType(
    TypeCheckState $state,
    string $name,
    array $syn,
    array $args,
    array $expanding,
    bool $reduceFamilies = true,
): Type {
    $params = $syn['params'];
    $arity = \count($params);

    $body = $syn['body'] ?? null;
    if ($body !== null) {
        $bodyMapping = [];
        for ($i = 0; $i < $arity; ++$i) {
            $bodyMapping[$params[$i]] = $args[$i];
        }

        return normalizeType(
            $state,
            appendTypeArgs($state, substitute($body, $bodyMapping), \array_slice($args, $arity), $name),
            [...$expanding, $name => true],
            $reduceFamilies,
        );
    }

    $mapping = [];
    for ($i = 0; $i < $arity; ++$i) {
        $mapping[$params[$i]] = internalTypeToAst($args[$i], $state->subst);
    }

    $rhsExpanding = [...$expanding, $name => true];
    $expandedAst = substituteTypeAstParams($syn['rhs'], $mapping);
    $head = typeAstToInternalForNormalize($state, $expandedAst, $rhsExpanding);
    $remaining = \array_slice($args, $arity);

    if ($remaining !== []) {
        $head = prune($state, $head);
        if (! $head instanceof TCon) {
            throw typeFail(
                $state,
                "type synonym `{$name}` expanded to a non-constructor type that cannot take arguments",
            );
        }
        $head = new TCon($head->name, [...$head->args, ...$remaining], $head->module);
    }

    return normalizeType($state, $head, $rhsExpanding, $reduceFamilies);
}

/**
 * Lenient AST→internal conversion for synonym RHS during normalize.
 * Resolves MagicHash primitives; expands nested synonyms; detects cycles.
 *
 * @param array<string, true> $expanding
 */
function typeAstToInternalForNormalize(TypeCheckState $state, Ast\TypeNode $type, array $expanding): Type
{
    return match ($type::class) {
        Ast\TypeVar::class => new TVar($type->name),
        Ast\TypeUnit::class => new TUnit(),
        Ast\TypeCon::class => (static function () use ($state, $type, $expanding): Type {
            $prim = primitiveTypeRepresentation($type->name);
            if ($prim !== null) {
                return $prim;
            }
            if (isset($state->typeSynonyms[$type->name])) {
                if (isset($expanding[$type->name])) {
                    throw typeFail($state, "cyclic type synonym `{$type->name}`");
                }

                return normalizeType($state, new TCon($type->name), $expanding);
            }

            return new TCon($type->name);
        })(),
        Ast\TypePromoted::class => new TPromoted($type->name),
        Ast\TypeStringLit::class => new TStringLit($type->value),
        Ast\TypeCharLit::class => new TCharLit($type->value),
        Ast\TypeNatLit::class => new TNatLit(
            canonicalNatDigits($type->digits),
        ),
        Ast\TypeApp::class => (static function () use ($state, $type, $expanding): Type {
            if ($type->con instanceof Ast\TypePromoted) {
                $args = [];
                foreach ($type->args as $argAst) {
                    $args[] = typeAstToInternalForNormalize($state, $argAst, $expanding);
                }

                return new TPromoted($type->con->name, $args);
            }

            $headName = match (true) {
                $type->con instanceof Ast\TypeCon,
                $type->con instanceof Ast\TypeVar => $type->con->name,
                default => throw new \InvalidArgumentException(
                    'unexpected synonym RHS type app head: ' . $type->con::class,
                ),
            };
            $args = [];
            foreach ($type->args as $argAst) {
                $args[] = typeAstToInternalForNormalize($state, $argAst, $expanding);
            }
            if ($type->con instanceof Ast\TypeVar) {
                return new TVarApp($type->con->name, $args);
            }
            $prim = primitiveTypeRepresentation($headName);
            if ($prim !== null) {
                return $prim;
            }
            if (isset($state->typeSynonyms[$headName])) {
                return normalizeType($state, new TCon($headName, $args), $expanding);
            }

            return new TCon($headName, $args);
        })(),
        Ast\TypeArrow::class => new TArrow(
            typeAstToInternalForNormalize($state, $type->from, $expanding),
            typeAstToInternalForNormalize($state, $type->to, $expanding),
        ),
        Ast\TypeConstrained::class => typeAstToInternalForNormalize($state, $type->body, $expanding),
        default => throw new \InvalidArgumentException(
            'unexpected synonym RHS type node: ' . $type::class,
        ),
    };
}
