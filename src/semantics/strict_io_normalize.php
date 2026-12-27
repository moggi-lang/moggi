<?php declare(strict_types=1);

namespace Moggi\Semantics\StrictIoNormalize;

use Moggi\Syntax\Ast;
use Moggi\Semantics\TypeExpr\TArrow;

use function Moggi\Semantics\IntrinsicRegistry\ioPrimopRole;
use function Moggi\Semantics\IoBoundary\functionReturnsIo;
use function Moggi\Semantics\IoBoundary\ioBindParts;
use function Moggi\Semantics\IoBoundary\ioThenParts;
use function Moggi\Semantics\IoBoundary\isIoMethodWithRole;
use function Moggi\Semantics\IoBoundary\isIoCheckedType;
use function Moggi\Semantics\IoBoundary\stripConstraints;
use function Moggi\Semantics\Kernel\pureRole;
use function Moggi\Semantics\Types\internalTypeToAstNode;
use function Moggi\Semantics\Types\peelForalls;

/**
 * Normalize typed IO expressions into explicit strict sequencing before IR.
 *
 * Moggi IO is strict effect sequencing: these nodes mean "perform the effect
 * now in order". This is not a State monad and not a state token
 * threading — there is no world value at runtime.
 */
function normalize(Ast\Program $program): Ast\Program
{
    foreach ($program->items as $item) {
        if ($item instanceof Ast\FunctionDecl) {
            $counter = 0;
            etaExpandIoBinding($item);
            $written = $item->body;
            $item->body = functionReturnsIo($item->type)
                ? normalizeIoBody($written, $counter)
                : normalizePureExpr($written, $counter);
            if ($written->sourceFile !== null) {
                Ast\markSourceFile($item->body, $written->sourceFile);
            }
        }
    }

    return $program;
}

/**
 * Expand parameterless IO bindings to the arity promised by their type before
 * lowering the body as an IO action.
 *
 * This handles both explicit lambdas (`f = \a -> \b -> body`) and eta-reduced
 * function values (`f = g`, where `f :: A -> IO B`). Without expansion, the
 * former is lowered as a pure expression and the latter as an IO action,
 * potentially dropping the intended function application.
 *
 * Arity comes from the declared type, not the body. Pure bindings are unchanged.
 */
function etaExpandIoBinding(Ast\FunctionDecl $item): void
{
    $arity = arrowArity($item->type);
    if ($arity === 0 || ! functionReturnsIo($item->type) || \count($item->params) >= $arity) {
        return;
    }

    $params = $item->params;
    $body = $item->body;
    while ($body instanceof Ast\Lambda) {
        foreach ($body->params as $param) {
            $params[] = $param instanceof Ast\LambdaParam ? $param->pattern : $param;
        }
        $body = $body->body;
    }

    while (\count($params) < $arity) {
        $name = '__eta' . (\count($params) + 1);
        $pattern = new Ast\PatVar($name, $item->line, $item->col, $item->endCol);
        $params[] = $pattern;
        $body = applyEtaArgument(
            $body,
            new Ast\Variable($name, $item->line, $item->col, $item->endCol),
            $item,
        );
    }

    $item->params = $params;
    $item->body = $body;
}

/**
 * Apply an eta-expansion argument below the scopes that bind names.
 *
 * `f x = body where ...` expands to `f x __eta = (body __eta) where ...`,
 * not `(body where ...) __eta`: the latter hides the `where` from IO
 * normalization, so action bindings in it lower as eager pure lets.
 */
function applyEtaArgument(
    Ast\AstNode $body,
    Ast\AstNode $argument,
    Ast\AstNode $location,
): Ast\AstNode {
    if ($body instanceof Ast\Where) {
        $body->expr = applyEtaArgument($body->expr, $argument, $location);

        return $body;
    }

    if ($body instanceof Ast\LetExpr) {
        $body->body = applyEtaArgument($body->body, $argument, $location);

        return $body;
    }

    $apply = new Ast\Apply(
        $body,
        $argument,
        $location->line,
        $location->col,
        $location->endCol,
    );
    $type = $body->inferredInternalType;
    if ($type !== null && ($type = peelForalls($type)) instanceof TArrow) {
        $apply->inferredInternalType = $type->to;
        $apply->inferredType = internalTypeToAstNode($type->to);
    }

    return $apply;
}

/** Number of leading arrows in a type, ignoring its constraints. */
function arrowArity(?Ast\TypeNode $type): int
{
    $cursor = $type === null ? null : stripConstraints($type);
    $arity = 0;
    while ($cursor instanceof Ast\TypeArrow) {
        ++$arity;
        $cursor = stripConstraints($cursor->to);
    }

    return $arity;
}

function normalizeIoBody(Ast\AstNode $expr, int &$counter): Ast\AstNode
{
    // A node this pass already produced is the answer: normalizing it again
    // would wrap an action in an action and give one effect two boxes.
    if ($expr instanceof Ast\IoStatementExpression) {
        return $expr;
    }

    if ($expr instanceof Ast\TypeAsc) {
        $inner = normalizeIoBody($expr->expr, $counter);
        if ($inner->line === 0 && $expr->line > 0) {
            $inner->setLocation($expr->line, $expr->col, $expr->endCol);
        }

        return $inner;
    }

    $bind = ioBindParts($expr);
    if ($bind !== null) {
        return ioBindToSequence($bind['left'], $bind['right'], $counter);
    }

    $then = ioThenParts($expr);
    if ($then !== null) {
        return new Ast\IoSequence([
            ...ioBodyAsStmts(normalizeIoBody($then['left'], $counter)),
            ...ioBodyAsStmts(normalizeIoBody($then['right'], $counter)),
        ], $expr->line, $expr->col, $expr->endCol);
    }

    if ($expr instanceof Ast\IntrinsicCall && ioPrimopRole($expr->name) === 'io-bind' && \count($expr->args) === 2) {
        return ioBindToSequence($expr->args[0], $expr->args[1], $counter);
    }

    $pure = ioPureApply($expr);
    if ($pure !== null) {
        return new Ast\IoPure(normalizePureExpr($pure, $counter), $expr->line, $expr->col, $expr->endCol);
    }

    if ($expr instanceof Ast\IntrinsicCall && ioPrimopRole($expr->name) === 'io-pure' && \count($expr->args) === 1) {
        return new Ast\IoPure(normalizePureExpr($expr->args[0], $counter), $expr->line, $expr->col, $expr->endCol);
    }

    if ($expr instanceof Ast\DoExpr) {
        if ($expr->desugared === null) {
            throw new \LogicException('IO do expression missing desugared form');
        }

        $normalized = normalizeIoBody($expr->desugared, $counter);
        if ($normalized->line === 0 && $expr->line > 0) {
            $normalized->setLocation($expr->line, $expr->col, $expr->endCol);
        }

        return $normalized;
    }

    if ($expr instanceof Ast\LetExpr) {
        return normalizeIoBindings($expr->bindings, $expr->body, $expr, $counter);
    }

    if ($expr instanceof Ast\Where) {
        return normalizeIoBindings($expr->bindings, $expr->expr, $expr, $counter);
    }

    if ($expr instanceof Ast\GuardsExpr) {
        foreach ($expr->clauses as $clause) {
            $clause->guard = normalizePureExpr($clause->guard, $counter);
            $clause->body = normalizeIoBody($clause->body, $counter);
        }

        return $expr;
    }

    if ($expr instanceof Ast\CaseExpr) {
        foreach ($expr->alts as $alt) {
            $alt->body = normalizeIoBody($alt->body, $counter);
        }

        return new Ast\IoCase(
            normalizePureExpr($expr->scrutinee, $counter),
            $expr->alts,
            $expr->exhaustive,
            $expr->line,
            $expr->col,
            $expr->endCol,
        );
    }

    return new Ast\IoAction(normalizePureExprBody($expr, $counter), $expr->line, $expr->col, $expr->endCol);
}

/**
 * Sequence a `let`/`where` group in front of the IO body it scopes.
 *
 * A `where` on an IO body used to normalize its bindings and then drop them,
 * leaving every reference in the body unresolved in IR. The bindings go in front
 * of the body as one `IoLet` group, whether their values are pure or actions: a
 * `let`-bound action is a value, as it is in Haskell.
 *
 * @param list<Ast\Binding> $bindings
 */
function normalizeIoBindings(array $bindings, Ast\AstNode $bodyExpr, Ast\AstNode $location, int &$counter): Ast\AstNode
{
    $stmts = [];
    $groupBindings = [];
    foreach ($bindings as $binding) {
        // One group stays one group: its members are mutually recursive, so a
        // value may name an action and an action may name a value.
        $binding->value = exprHasIoType($binding->value)
            ? normalizeIoBody($binding->value, $counter)
            : normalizePureExpr($binding->value, $counter);
        $groupBindings[] = $binding;
    }

    if ($groupBindings !== []) {
        $stmts[] = new Ast\IoLet($groupBindings);
    }

    $body = normalizeIoBody($bodyExpr, $counter);
    if ($body instanceof Ast\IoSequence) {
        \array_push($stmts, ...$body->stmts);
    } else {
        $stmts[] = new Ast\IoExpr($body);
    }

    return new Ast\IoSequence($stmts, $location->line, $location->col, $location->endCol);
}

function ioBindToSequence(Ast\AstNode $first, Ast\AstNode $fn, int &$counter): Ast\AstNode
{
    if ($fn instanceof Ast\Lambda && \count($fn->params) === 1) {
        $param = $fn->params[0];
        $pattern = $param instanceof Ast\LambdaParam ? $param->pattern : $param;

        if ($pattern instanceof Ast\PatVar
            && ($pattern->name === '__doUnit' || $pattern->name === '__doWild')) {
            return new Ast\IoSequence([
                ...ioBodyAsStmts(normalizeIoBody($first, $counter)),
                ...ioBodyAsStmts(normalizeIoBody($fn->body, $counter)),
            ]);
        }

        return new Ast\IoSequence([
            new Ast\IoBind($pattern, normalizeIoBody($first, $counter)),
            ...ioBodyAsStmts(normalizeIoBody($fn->body, $counter)),
        ]);
    }

    $name = '__ioValue' . $counter++;

    return new Ast\IoSequence([
        new Ast\IoBind(new Ast\PatVar($name), normalizeIoBody($first, $counter)),
        ...ioBodyAsStmts(normalizeIoBody(
            new Ast\Apply(
                normalizePureExpr($fn, $counter),
                new Ast\Variable($name),
            ),
            $counter,
        )),
    ]);
}

/** @return list<Ast\AstNode> */
function ioBodyAsStmts(Ast\AstNode $body): array
{
    if ($body instanceof Ast\IoSequence) {
        return $body->stmts;
    }

    return [new Ast\IoExpr($body)];
}

function normalizePureExpr(Ast\AstNode $expr, int &$counter): Ast\AstNode
{
    // An `IO` expression is a value, so an action held inside a pure expression
    // — a `let`-bound action, an argument, a lambda body — is normalised as the
    // action it is. Lowering boxes it where its value is wanted.
    if (exprHasIoType($expr) && ! $expr instanceof Ast\IoStatementExpression) {
        return normalizeIoBody($expr, $counter);
    }

    return normalizePureExprBody($expr, $counter);
}

/** The expression's own shape, with its subterms normalised where they sit. */
function normalizePureExprBody(Ast\AstNode $expr, int &$counter): Ast\AstNode
{
    return match ($expr::class) {
        Ast\Apply::class => (function () use ($expr, &$counter): Ast\AstNode {
            // The callee is applied, not evaluated as an action value: an overloaded
            // function's node can carry its instantiated result type (`IO a`) even
            // though it is only waiting for its evidence arguments.
            $expr->function = normalizePureExprBody($expr->function, $counter);
            $expr->argument = normalizePureExpr($expr->argument, $counter);

            return $expr;
        })(),
        Ast\Infix::class => (function () use ($expr, &$counter): Ast\AstNode {
            $expr->left = normalizePureExpr($expr->left, $counter);
            $expr->right = normalizePureExpr($expr->right, $counter);

            return $expr;
        })(),
        Ast\Lambda::class => (function () use ($expr, &$counter): Ast\AstNode {
            $expr->body = normalizePureExpr($expr->body, $counter);

            return $expr;
        })(),
        Ast\DoExpr::class => (function () use ($expr, &$counter): Ast\AstNode {
            if ($expr->desugared !== null) {
                $expr->desugared = normalizePureExpr($expr->desugared, $counter);
            }
            foreach ($expr->stmts as $stmt) {
                match ($stmt::class) {
                    Ast\DoBind::class,
                    Ast\DoExprStmt::class => $stmt->expr = normalizePureExpr($stmt->expr, $counter),
                    Ast\DoLet::class => (function () use ($stmt, &$counter): void {
                        foreach ($stmt->bindings as $binding) {
                            $binding->expr = normalizePureExpr($binding->expr, $counter);
                        }
                    })(),
                    default => null,
                };
            }

            return $expr;
        })(),
        Ast\LetExpr::class => (function () use ($expr, &$counter): Ast\AstNode {
            foreach ($expr->bindings as $binding) {
                $binding->value = normalizePureExpr($binding->value, $counter);
            }
            $expr->body = normalizePureExpr($expr->body, $counter);

            return $expr;
        })(),
        Ast\Where::class => (function () use ($expr, &$counter): Ast\AstNode {
            $expr->expr = normalizePureExpr($expr->expr, $counter);
            foreach ($expr->bindings as $binding) {
                $binding->value = normalizePureExpr($binding->value, $counter);
            }

            return $expr;
        })(),
        Ast\GuardsExpr::class => (function () use ($expr, &$counter): Ast\AstNode {
            foreach ($expr->clauses as $clause) {
                $clause->guard = normalizePureExpr($clause->guard, $counter);
                $clause->body = normalizePureExpr($clause->body, $counter);
            }

            return $expr;
        })(),
        Ast\CaseExpr::class => (function () use ($expr, &$counter): Ast\AstNode {
            $expr->scrutinee = normalizePureExpr($expr->scrutinee, $counter);
            foreach ($expr->alts as $alt) {
                $alt->body = normalizePureExpr($alt->body, $counter);
            }

            return $expr;
        })(),
        Ast\RecordCon::class => (function () use ($expr, &$counter): Ast\AstNode {
            foreach ($expr->fields as $field) {
                $field->expr = normalizePureExpr($field->expr, $counter);
            }

            return $expr;
        })(),
        Ast\RecordUpdate::class => (function () use ($expr, &$counter): Ast\AstNode {
            $expr->object = normalizePureExpr($expr->object, $counter);
            foreach ($expr->fields as $field) {
                $field->expr = normalizePureExpr($field->expr, $counter);
            }

            return $expr;
        })(),
        Ast\FieldAccess::class => (function () use ($expr, &$counter): Ast\AstNode {
            $expr->object = normalizePureExpr($expr->object, $counter);

            return $expr;
        })(),
        Ast\TypeAsc::class => (function () use ($expr, &$counter): Ast\AstNode {
            $expr->expr = normalizePureExpr($expr->expr, $counter);

            return $expr;
        })(),
        Ast\IntrinsicCall::class => (function () use ($expr, &$counter): Ast\AstNode {
            foreach ($expr->args as $i => $arg) {
                $expr->args[$i] = normalizePureExpr($arg, $counter);
            }

            return $expr;
        })(),
        Ast\Tuple::class,
        Ast\ListLit::class => (function () use ($expr, &$counter): Ast\AstNode {
            foreach ($expr->elements as $i => $element) {
                $expr->elements[$i] = normalizePureExpr($element, $counter);
            }

            return $expr;
        })(),
        default => $expr,
    };
}

function ioPureApply(Ast\AstNode $expr): ?Ast\AstNode
{
    if (! $expr instanceof Ast\Apply) {
        return null;
    }

    $method = $expr->function;
    if (! isIoMethodWithRole($method, pureRole())) {
        return null;
    }

    return $expr->argument;
}

function exprHasIoType(Ast\AstNode $expr): bool
{
    $type = $expr->inferredInternalType;

    return $type !== null && isIoCheckedType($type);
}
