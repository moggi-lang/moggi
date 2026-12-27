<?php declare(strict_types=1);

namespace Moggi\Semantics\IoEscape;

use Moggi\IR\ActionConvention;
use Moggi\IR\IoStatementKind;
use Moggi\Syntax\Ast;

use function Moggi\Modules\walkElaboration;
use function Moggi\Semantics\IoBoundary\functionReturnsIo;
use function Moggi\Semantics\IoBoundary\ioStatementForm;
use function Moggi\Semantics\IoBoundary\isIoStatementExpression;
use function Moggi\Semantics\IoBoundary\isIoType;
use function Moggi\Semantics\IoBoundary\isIoUnitType;
use function Moggi\Semantics\IoBoundary\stripConstraints;

function analyze(Ast\Program $program): Ast\Program
{
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\FunctionDecl) {
            continue;
        }

        if ($item->signatureOnly) {
            continue;
        }

        $returnsIo = functionReturnsIo($item->type) || returnsMonadicValue($item->type);

        // Every `IO` expression carries a form, wherever it sits: an action is a
        // value, so one can be held inside a body whose type is not `IO`.
        walkElaboration($item->body, static function (Ast\AstNode $node): void {
            if (isIoStatementExpression($node) && $node->ioForm === null) {
                annotateIoBodies($node);
            }
        });

        if (isIoStatementExpression($item->body)
            || ($returnsIo && $item->body instanceof Ast\GuardsExpr)) {
            annotateIoBodies($item->body);
        }

        if (! $returnsIo) {
            continue;
        }

        annotateFunction($item);
    }

    return $program;
}

/**
 * Publish every `do` statement's form, in the one place the shapes are both known.
 *
 * The walk is the statement list's structure, not lowering's: each statement's expression is
 * classified by {@see ioStatementForm()}, and a statement expression outside the four shapes this
 * boundary knows refuses by class and line. Bodies nested inside a statement (a `case` arm, a
 * nested `do`) are walked the same way.
 */
function annotateIoBodies(Ast\AstNode $expr): void
{
    if ($expr instanceof Ast\GuardsExpr) {
        foreach ($expr->clauses as $clause) {
            annotateIoBodies($clause->body);
        }

        return;
    }

    if (! $expr instanceof Ast\IoStatementExpression) {
        throw new \RuntimeException(
            'the IO body at line ' . $expr->line . ' is a `' . $expr::class
            . '`, which this compiler does not classify as a statement expression',
        );
    }

    $expr->ioForm = ioStatementForm($expr);

    if ($expr instanceof Ast\IoSequence) {
        annotateIoSequence($expr->stmts);

        return;
    }

    if ($expr instanceof Ast\IoCase) {
        foreach ($expr->alts as $alt) {
            annotateIoBodies($alt->body);
        }

        return;
    }

    if ($expr instanceof Ast\IoAction && $expr->expr instanceof Ast\IoSequence) {
        annotateIoBodies($expr->expr);
    }
}

/** @param list<Ast\AstNode> $stmts */
function annotateIoSequence(array $stmts): void
{
    foreach ($stmts as $stmt) {
        $stmt->ioKind = match (true) {
            $stmt instanceof Ast\IoLet => IoStatementKind::Let,
            $stmt instanceof Ast\IoBind => IoStatementKind::Bind,
            $stmt instanceof Ast\IoExpr => IoStatementKind::Expr,
            default => throw new \RuntimeException(
                'the `do` statement at line ' . $stmt->line . ' is a `' . $stmt::class
                . '`, which has no published disposition',
            ),
        };

        if ($stmt instanceof Ast\IoLet) {
            continue;
        }

        if ($stmt instanceof Ast\IoExpr && $stmt->expr instanceof Ast\GuardsExpr) {
            foreach ($stmt->expr->clauses as $clause) {
                annotateIoBodies($clause->body, $deferred);
            }

            continue;
        }

        if (! isIoStatementExpression($stmt->expr)) {
            throw new \RuntimeException(
                'the `do` statement at line ' . $stmt->line . ' is a `' . $stmt->expr::class
                . '`, which this compiler does not classify as a statement expression',
            );
        }

        $stmt->expr->ioForm = ioStatementForm($stmt->expr);

        if ($stmt->expr instanceof Ast\IoSequence || $stmt->expr instanceof Ast\IoCase) {
            annotateIoBodies($stmt->expr);
        } elseif ($stmt->expr instanceof Ast\IoAction
            && ($stmt->expr->expr instanceof Ast\IoSequence || $stmt->expr->expr instanceof Ast\IoCase)) {
            annotateIoBodies($stmt->expr->expr);
        }
    }
}

/**
 * The one producer of a declaration's result convention.
 *
 * A foreign import is the FFI worker: it performs the host call and answers with the value. Every
 * other declaration whose result is `IO a` — or a monadic variable application, which is an action
 * at any instantiation — answers with the action value instead.
 *
 * Nothing here looks at the body's shape, the module's name or the declaration's instance status.
 */
function annotateFunction(Ast\FunctionDecl $fn): void
{
    $fn->actionConvention = ($fn->foreign || isForeignIoBody($fn->body))
        ? ActionConvention::Executes
        : ActionConvention::ReturnsAction;

}

function isForeignIoBody(Ast\AstNode $body): bool
{
    if ($body instanceof Ast\ForeignCall) {
        return true;
    }

    return $body instanceof Ast\IoAction && $body->expr instanceof Ast\ForeignCall;
}

/**
 * The declared result is a *monadic* type variable applied to arguments (`f ()`, `m a`): at any
 * instantiation — `IO` included — such a value is a description of an action, which callers receive
 * boxed and run.
 *
 * A bare type variable (`b`, as `maybe` and `id` return) is deliberately not included: it is a plain
 * value at whatever type the call site chose, and only the call site's position says whether it is an
 * action to run or an action to hand on.
 */
function returnsMonadicValue(?Ast\AstNode $type): bool
{
    if ($type === null) {
        return false;
    }

    $result = stripConstraints($type);
    while ($result instanceof Ast\TypeArrow) {
        $result = $result->to;
    }

    return $result instanceof Ast\TypeApp && $result->con instanceof Ast\TypeVar;
}

