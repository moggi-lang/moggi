<?php declare(strict_types=1);

namespace Moggi\Semantics\Types;

use Moggi\Syntax\Ast;

use function Moggi\Patterns\Walk\patternBoundNames;
use function Moggi\Patterns\Walk\patternVariableNames;

/**
 * Strongly connected components of a let/where binding group.
 *
 * Components are in dependency order (producers before consumers). Each entry
 * carries whether the component is recursive (self-edge or mutual cycle).
 *
 * @param list<Ast\Binding> $bindings
 * @return list<array{indices: list<int>, recursive: bool}>
 */
function bindingGroupSccs(array $bindings): array
{
    $n = \count($bindings);
    if ($n === 0) {
        return [];
    }

    
    $binderIndex = [];
    for ($i = 0; $i < $n; ++$i) {
        foreach (patternVariableNames($bindings[$i]->pattern) as $name) {
            $binderIndex[$name][] = $i;
        }
    }

    
    $deps = [];
    for ($i = 0; $i < $n; ++$i) {
        $deps[$i] = [];
        foreach (letExprFreeVars($bindings[$i]->value, []) as $free) {
            foreach ($binderIndex[$free] ?? [] as $j) {
                $deps[$i][$j] = $j;
            }
        }
    }

    $components = [];
    foreach (tarjanScc($deps) as $indices) {
        $recursive = \count($indices) > 1
            || ($indices !== [] && isset($deps[$indices[0]][$indices[0]]));
        $components[] = [
            'indices' => $indices,
            'recursive' => $recursive,
        ];
    }

    return $components;
}

/**
 * Strongly connected components of a module's top-level declarations, in
 * dependency order (producers before consumers).
 *
 * An edge runs from a declaration to every other declaration of the module its
 * body uses; a name that is not declared here -- an import, a constructor, a
 * primop -- induces no edge. `recursive` marks a component whose members need
 * each other, which is the unit a signature has to be discovered for jointly.
 * The returned indices are positions in `$items`, so a caller keeps its own item
 * list. Call it after `deriving` and instances have expanded that list.
 *
 * @param array<int, Ast\AstNode> $items
 * @return list<array{indices: list<int>, recursive: bool}>
 */
function topLevelBindingSccs(array $items): array
{
    
    $declarations = [];
    
    $itemOf = [];
    
    $binderIndex = [];
    foreach ($items as $itemIndex => $item) {
        if (! $item instanceof Ast\FunctionDecl || $item->signatureOnly) {
            continue;
        }

        $dense = \count($declarations);
        $declarations[$dense] = $item;
        $itemOf[$dense] = $itemIndex;
        $binderIndex[$item->name][] = $dense;
    }

    if ($declarations === []) {
        return [];
    }

    
    $deps = [];
    foreach ($declarations as $i => $fn) {
        $bound = [];
        foreach ($fn->params as $param) {
            foreach (patternBoundNames($param) as $name) {
                $bound[$name] = true;
            }
        }

        $deps[$i] = [];
        foreach (letExprFreeVars($fn->body, $bound) as $free) {
            foreach ($binderIndex[$free] ?? [] as $j) {
                $deps[$i][$j] = $j;
            }
        }
    }

    $components = [];
    foreach (tarjanScc($deps) as $indices) {
        $recursive = \count($indices) > 1
            || ($indices !== [] && isset($deps[$indices[0]][$indices[0]]));
        $components[] = [
            'indices' => \array_map(static fn (int $dense): int => $itemOf[$dense], $indices),
            'recursive' => $recursive,
        ];
    }

    return $components;
}

/**
 * @param array<int, array<int, int>> $deps
 * @return list<list<int>>
 */
function tarjanScc(array $deps): array
{
    $n = \count($deps);
    $index = 0;
    
    $indices = [];
    
    $lowlink = [];
    
    $onStack = [];
    
    $stack = [];
    
    $sccs = [];

    $strongconnect = function (int $v) use (
        &$strongconnect,
        &$index,
        &$indices,
        &$lowlink,
        &$onStack,
        &$stack,
        &$sccs,
        $deps,
    ): void {
        $indices[$v] = $index;
        $lowlink[$v] = $index;
        ++$index;
        $stack[] = $v;
        $onStack[$v] = true;

        foreach ($deps[$v] as $w) {
            if (! isset($indices[$w])) {
                $strongconnect($w);
                $lowlink[$v] = \min($lowlink[$v], $lowlink[$w]);
            } elseif (isset($onStack[$w])) {
                $lowlink[$v] = \min($lowlink[$v], $indices[$w]);
            }
        }

        if ($lowlink[$v] === $indices[$v]) {
            $component = [];
            do {
                $w = \array_pop($stack);
                unset($onStack[$w]);
                $component[] = $w;
            } while ($w !== $v);
            $sccs[] = \array_reverse($component);
        }
    };

    for ($v = 0; $v < $n; ++$v) {
        if (! isset($indices[$v])) {
            $strongconnect($v);
        }
    }

    return $sccs;
}

/**
 * Free variable names in a `do` block, relative to `$bound`.
 *
 * The block is walked as written, before it is desugared: a bind's pattern
 * scopes over the statements after it and a `let` statement's names scope over
 * those statements and over its own right-hand sides. A name used by a later
 * statement is still a dependency of the enclosing binding, which is what the
 * group analysis needs to see a recursive local function.
 *
 * @param list<Ast\AstNode> $stmts
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function letExprFreeVarsInDoStmts(array $stmts, array $bound): array
{
    if ($stmts === []) {
        return [];
    }

    $first = $stmts[0];
    $rest = \array_slice($stmts, 1);

    return match ($first::class) {
        Ast\DoBind::class => letExprFreeVarsSet($first->expr, $bound)
            + letPatternFreeVarsSet($first->pattern, $bound)
            + letExprFreeVarsInDoStmts($rest, $bound + patternBoundNames($first->pattern)),
        Ast\DoLet::class => (static function () use ($first, $rest, $bound): array {
            $local = $bound;
            foreach ($first->bindings as $bind) {
                $local += patternBoundNames($bind->pattern);
            }

            $free = [];
            foreach ($first->bindings as $bind) {
                $free += letExprFreeVarsSet($bind->expr, $local);
            }

            return $free + letExprFreeVarsInDoStmts($rest, $local);
        })(),
        Ast\DoExprStmt::class => letExprFreeVarsSet($first->expr, $bound)
            + letExprFreeVarsInDoStmts($rest, $bound),
        default => letExprFreeVarsSet($first, $bound),
    };
}

/**
 * Free variable names in an expression, relative to `$bound`.
 *
 * @param array<string, true> $bound
 * @return list<string>
 */
function letExprFreeVars(Ast\AstNode $expr, array $bound = []): array
{
    return \array_keys(letExprFreeVarsSet($expr, $bound));
}

/**
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function letExprFreeVarsSet(Ast\AstNode $expr, array $bound): array
{
    return match ($expr::class) {
        Ast\IntegerLit::class,
        Ast\DoubleLit::class,
        Ast\StringLit::class,
        Ast\CharLit::class,
        Ast\ConstructorRef::class,
        Ast\OperatorRef::class,
        Ast\EvidenceRef::class,
        Ast\ExprHole::class => [],
        Ast\Variable::class,
        Ast\QualifiedRef::class => isset($bound[$expr->name]) ? [] : [$expr->name => true],
        Ast\TypeAsc::class => letExprFreeVarsSet($expr->expr, $bound),
        Ast\Apply::class => letExprFreeVarsSet($expr->function, $bound)
            + letExprFreeVarsSet($expr->argument, $bound),
        // The operator is a free name too: `xs `go` ys` in a `where` block is a
        // use of that block's `go`, and a group whose only self-reference is
        // written infix is still recursive. A name no binding of the group
        // spells induces no dependency, so an imported or class method operator
        // costs nothing.
        Ast\Infix::class => letExprFreeVarsSet($expr->left, $bound)
            + letExprFreeVarsSet($expr->right, $bound)
            + (isset($bound[$expr->operator]) ? [] : [$expr->operator => true]),
        Ast\Lambda::class => letExprFreeVarsInLambdaParams($expr->params, $bound)
            + letExprFreeVarsSet(
                $expr->body,
                $bound + patternBoundNamesInLambdaParams($expr->params),
            ),
        Ast\LetExpr::class => letExprFreeVarsInBindingGroup($expr->bindings, $expr->body, $bound),
        Ast\Where::class => letExprFreeVarsInBindingGroup($expr->bindings, $expr->expr, $bound),
        Ast\CaseExpr::class => letExprFreeVarsInCase($expr, $bound),
        Ast\GuardsExpr::class => (static function () use ($expr, $bound): array {
            $free = [];
            foreach ($expr->clauses as $clause) {
                $free += letExprFreeVarsSet($clause->guard, $bound);
                $free += letExprFreeVarsSet($clause->body, $bound);
            }

            return $free;
        })(),
        Ast\Tuple::class,
        Ast\ListLit::class => letExprFreeVarsInList($expr->elements, $bound),
        Ast\RecordCon::class => letExprFreeVarsInList(
            \array_map(static fn (Ast\RecordField $f): Ast\AstNode => $f->expr, $expr->fields),
            $bound,
        ),
        Ast\RecordUpdate::class => letExprFreeVarsInList(
            [$expr->object, ...\array_map(static fn (Ast\RecordField $f): Ast\AstNode => $f->expr, $expr->fields)],
            $bound,
        ),
        Ast\FieldAccess::class => letExprFreeVarsSet($expr->object, $bound),
        Ast\IntrinsicCall::class,
        Ast\ForeignCall::class => letExprFreeVarsInList($expr->args, $bound),
        // Before inference a `do` has no desugared form yet, so its statements
        // are walked directly: a where-binding that a do statement names is a
        // dependency of the binding, and the group has to order it first.
        Ast\DoExpr::class => $expr->desugared !== null
            ? letExprFreeVarsSet($expr->desugared, $bound)
            : letExprFreeVarsInDoStmts($expr->stmts, $bound),
        Ast\EvidenceMethod::class => isset($bound[$expr->evidence]) ? [] : [$expr->evidence => true],
        // The strict-IO shapes: an action held by a binding is walked like the
        // expression it holds, so a group of IO bindings keeps its order.
        Ast\IoAction::class,
        Ast\IoPure::class,
        Ast\IoExpr::class => letExprFreeVarsSet($expr->expr, $bound),
        Ast\IoBind::class => letExprFreeVarsSet(
            $expr->expr,
            $bound + patternBoundNames($expr->pattern),
        ) + letPatternFreeVarsSet($expr->pattern, $bound),
        Ast\IoCase::class => letExprFreeVarsSet($expr->scrutinee, $bound)
            + letExprFreeVarsInCaseArms($expr->alts, $bound),
        Ast\IoSequence::class => letExprFreeVarsInIoStmts($expr->stmts, $bound),
        Ast\IoLet::class => (static function () use ($expr, $bound): array {
            $local = $bound;
            foreach ($expr->bindings as $bind) {
                $local += patternBoundNames($bind->pattern);
            }

            $free = [];
            foreach ($expr->bindings as $bind) {
                $free += letPatternFreeVarsSet($bind->pattern, $local);
                $free += letExprFreeVarsSet($bind->value, $local);
            }

            return $free;
        })(),
        default => [],
    };
}

/**
 * Free variable names in a strict-IO statement list, relative to `$bound`.
 *
 * Same scoping as {@see letExprFreeVarsInDoStmts()}: a bind's pattern and a
 * `let` statement's names scope over the statements after them, and a `let`'s
 * names scope over its own right-hand sides too.
 *
 * @param list<Ast\AstNode> $stmts
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function letExprFreeVarsInIoStmts(array $stmts, array $bound): array
{
    if ($stmts === []) {
        return [];
    }

    $first = $stmts[0];
    $rest = \array_slice($stmts, 1);

    return match ($first::class) {
        Ast\IoBind::class => letExprFreeVarsSet($first->expr, $bound)
            + letPatternFreeVarsSet($first->pattern, $bound)
            + letExprFreeVarsInIoStmts($rest, $bound + patternBoundNames($first->pattern)),
        Ast\IoLet::class => (static function () use ($first, $rest, $bound): array {
            $local = $bound;
            foreach ($first->bindings as $bind) {
                $local += patternBoundNames($bind->pattern);
            }

            $free = [];
            foreach ($first->bindings as $bind) {
                $free += letPatternFreeVarsSet($bind->pattern, $local);
                $free += letExprFreeVarsSet($bind->value, $local);
            }

            return $free + letExprFreeVarsInIoStmts($rest, $local);
        })(),
        Ast\IoExpr::class => letExprFreeVarsSet($first->expr, $bound)
            + letExprFreeVarsInIoStmts($rest, $bound),
        default => letExprFreeVarsSet($first, $bound) + letExprFreeVarsInIoStmts($rest, $bound),
    };
}

/**
 * @param list<Ast\Alt> $alts
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function letExprFreeVarsInCaseArms(array $alts, array $bound): array
{
    $free = [];
    foreach ($alts as $alt) {
        $free += letPatternFreeVarsSet($alt->pattern, $bound);
        $free += letExprFreeVarsSet($alt->body, $bound + patternBoundNames($alt->pattern));
    }

    return $free;
}

/**
 * @param list<Ast\LambdaParam|Ast\AstNode> $params
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function letExprFreeVarsInLambdaParams(array $params, array $bound): array
{
    $free = [];
    foreach ($params as $param) {
        $pattern = $param instanceof Ast\LambdaParam ? $param->pattern : $param;
        $free += letPatternFreeVarsSet($pattern, $bound);
    }

    return $free;
}

/**
 * @param list<Ast\LambdaParam|Ast\AstNode> $params
 * @return array<string, true>
 */
function patternBoundNamesInLambdaParams(array $params): array
{
    $bound = [];
    foreach ($params as $param) {
        $pattern = $param instanceof Ast\LambdaParam ? $param->pattern : $param;
        foreach (patternBoundNames($pattern) as $name => $_) {
            $bound[$name] = true;
        }
    }

    return $bound;
}

/**
 * @param list<Ast\Binding> $bindings
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function letExprFreeVarsInBindingGroup(array $bindings, Ast\AstNode $body, array $bound): array
{
    $local = $bound;
    foreach ($bindings as $binding) {
        foreach (patternBoundNames($binding->pattern) as $name => $_) {
            $local[$name] = true;
        }
    }

    $free = [];
    foreach ($bindings as $binding) {
        $free += letPatternFreeVarsSet($binding->pattern, $local);
        $free += letExprFreeVarsSet($binding->value, $local);
    }

    return $free + letExprFreeVarsSet($body, $local);
}

/**
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function letExprFreeVarsInCase(Ast\CaseExpr $expr, array $bound): array
{
    $free = letExprFreeVarsSet($expr->scrutinee, $bound);
    foreach ($expr->alts as $alt) {
        // A view pattern's expression is evaluated at the match, so a name it
        // uses is a free variable of the alternative, exactly like the body's.
        $free += letPatternFreeVarsSet($alt->pattern, $bound);
        $free += letExprFreeVarsSet($alt->body, $bound + patternBoundNames($alt->pattern));
    }

    return $free;
}

/**
 * Free variables of the expressions a pattern evaluates (its view functions).
 *
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function letPatternFreeVarsSet(Ast\AstNode $pattern, array $bound): array
{
    if ($pattern instanceof Ast\PatView) {
        return letExprFreeVarsSet($pattern->expression, $bound + patternBoundNames($pattern->pattern))
            + letPatternFreeVarsSet($pattern->pattern, $bound);
    }

    if ($pattern instanceof Ast\PatAs) {
        return letPatternFreeVarsSet($pattern->pattern, $bound + [$pattern->name => true]);
    }

    if ($pattern instanceof Ast\PatCon) {
        $free = [];
        foreach ($pattern->args as $arg) {
            $free += letPatternFreeVarsSet($arg, $bound);
        }

        return $free;
    }

    if ($pattern instanceof Ast\PatRecord) {
        $free = [];
        foreach ($pattern->fields as $field) {
            $free += letPatternFreeVarsSet($field->pattern, $bound);
        }

        return $free;
    }

    if ($pattern instanceof Ast\PatTuple) {
        $free = [];
        foreach ($pattern->elements as $element) {
            $free += letPatternFreeVarsSet($element, $bound);
        }

        return $free;
    }

    if ($pattern instanceof Ast\PatCons) {
        return letPatternFreeVarsSet($pattern->head, $bound)
            + letPatternFreeVarsSet($pattern->tail, $bound);
    }

    return [];
}

/**
 * @param list<Ast\AstNode> $exprs
 * @param array<string, true> $bound
 * @return array<string, true>
 */
function letExprFreeVarsInList(array $exprs, array $bound): array
{
    $free = [];
    foreach ($exprs as $expr) {
        $free += letExprFreeVarsSet($expr, $bound);
    }

    return $free;
}

/**
 * Peel a local `TypeAsc` wrapper used for signatures attached to bindings.
 *
 * @return array{0: Ast\AstNode, 1: ?Ast\TypeNode}
 */
function peelBindingAnnotation(Ast\AstNode $value): array
{
    if ($value instanceof Ast\TypeAsc) {
        return [$value->expr, $value->type];
    }

    return [$value, null];
}
