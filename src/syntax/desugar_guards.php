<?php declare(strict_types=1);

namespace Moggi\Syntax\Parser;

use Moggi\Syntax\Ast;

use function Moggi\Semantics\Kernel\boolFalseCtor;
use function Moggi\Semantics\Kernel\boolTrueCtor;

/**
 * Pattern guards (`| pat <- expr`) are compiled into the case expressions they
 * mean. A failed match runs the rest of the guard chain instead of stopping:
 * the clause that follows, or, in a `case` arm, the alternatives below it.
 *
 * The source clauses are kept on the replacement node for the formatter, just
 * as `enumForm` keeps `[a .. b]` and `ifParts` keeps `if`.
 */

function hasPatternGuardClause(Ast\Guarded $clause): bool
{
    if ($clause->qualifiers === null) {
        return false;
    }
    foreach ($clause->qualifiers as $qualifier) {
        if ($qualifier instanceof Ast\GuardBind) {
            return true;
        }
    }

    return false;
}

function guardsHavePatternGuards(Ast\GuardsExpr $guards): bool
{
    foreach ($guards->clauses as $clause) {
        if ($clause instanceof Ast\Guarded && hasPatternGuardClause($clause)) {
            return true;
        }
    }

    return false;
}

function bodyHasPatternGuards(Ast\AstNode $body): bool
{
    if ($body instanceof Ast\GuardsExpr) {
        return guardsHavePatternGuards($body);
    }
    if ($body instanceof Ast\Where && $body->expr instanceof Ast\GuardsExpr) {
        return guardsHavePatternGuards($body->expr);
    }

    return false;
}

function patternGuardFailure(Ast\AstNode $clause): Ast\AstNode
{
    return new Ast\Apply(
        new Ast\Variable('error', $clause->line, $clause->col, $clause->col + 5),
        new Ast\StringLit('pattern guard failed', $clause->line, $clause->col, $clause->endCol),
        $clause->line,
        $clause->col,
        $clause->endCol,
    );
}

function copyCaseAlt(Ast\Alt $alt): Ast\Alt
{
    return new Ast\Alt(Ast\copyNode($alt->pattern), Ast\copyNode($alt->body));
}

function patternGuardIf(Ast\AstNode $condition, Ast\AstNode $then, Ast\AstNode $otherwise, Ast\AstNode $span): Ast\CaseExpr
{
    $alts = [
        new Ast\Alt(new Ast\PatCon(boolTrueCtor(), [], $span->line, $span->col, $span->endCol), $then),
        new Ast\Alt(new Ast\PatCon(boolFalseCtor(), [], $span->line, $span->col, $span->endCol), $otherwise),
    ];

    return new Ast\CaseExpr($condition, $alts, $span->line, $span->col, $span->endCol);
}

/**
 * Lower one guard chain into expression control flow. `$fallback` runs when
 * every clause fails.
 */
function desugarGuardsExpr(Ast\GuardsExpr $guards, Ast\AstNode $fallback): Ast\AstNode
{
    if (! guardsHavePatternGuards($guards)) {
        return $guards;
    }

    $next = $fallback;
    foreach (\array_reverse($guards->clauses) as $clause) {
        if (! $clause instanceof Ast\Guarded) {
            continue;
        }

        $body = $clause->body;
        if ($clause->qualifiers === null) {
            $next = patternGuardIf(
                $clause->guard,
                $body,
                Ast\copyNode($next),
                $clause,
            );

            continue;
        }

        $rest = $body;
        foreach (\array_reverse($clause->qualifiers) as $qualifier) {
            if ($qualifier instanceof Ast\GuardBind) {
                $case = new Ast\CaseExpr(
                    $qualifier->expr,
                    [
                        new Ast\Alt(Ast\copyNode($qualifier->pattern), $rest),
                        new Ast\Alt(
                            new Ast\PatWild($qualifier->line, $qualifier->col, $qualifier->endCol),
                            Ast\copyNode($next),
                        ),
                    ],
                    $qualifier->line,
                    $qualifier->col,
                    $qualifier->endCol,
                );
                $case->exhaustiveCheck = false;
                $rest = $case;

                continue;
            }

            $condition = $qualifier instanceof Ast\AstNode
                ? $qualifier
                : patternGuardFailure($clause);
            $rest = patternGuardIf(
                $condition,
                $rest,
                Ast\copyNode($next),
                $clause,
            );
        }
        $next = $rest;
    }

    $next->setGuardSource($guards);

    return $next;
}

function desugarGuardsBody(Ast\AstNode $body, Ast\AstNode $fallback): Ast\AstNode
{
    if ($body instanceof Ast\GuardsExpr) {
        return desugarGuardsExpr($body, $fallback);
    }
    if ($body instanceof Ast\Where && $body->expr instanceof Ast\GuardsExpr) {
        $inner = desugarGuardsExpr($body->expr, $fallback);

        return new Ast\Where(
            $inner,
            $body->bindings,
            $body->line,
            $body->col,
            $body->endCol,
        );
    }

    return $body;
}

function desugarStandaloneGuards(Ast\AstNode $body): Ast\AstNode
{
    if ($body instanceof Ast\GuardsExpr && guardsHavePatternGuards($body)) {
        $fallback = patternGuardFailure($body->clauses[0]);

        return desugarGuardsExpr($body, $fallback);
    }
    if ($body instanceof Ast\Where && $body->expr instanceof Ast\GuardsExpr
        && guardsHavePatternGuards($body->expr)) {
        $fallback = patternGuardFailure($body->expr->clauses[0]);

        return new Ast\Where(
            desugarGuardsExpr($body->expr, $fallback),
            $body->bindings,
            $body->line,
            $body->col,
            $body->endCol,
        );
    }

    return $body;
}

/**
 * Rewrite a `case` whose arms carry pattern guards so a failed guard match
 * continues with the alternatives that follow.
 */
function desugarCasePatternGuards(Ast\CaseExpr $case): Ast\CaseExpr
{
    $alts = $case->alts;
    $any = false;
    foreach ($alts as $alt) {
        if ($alt instanceof Ast\Alt && bodyHasPatternGuards($alt->body)) {
            $any = true;
            break;
        }
    }
    if (! $any) {
        return $case;
    }

    $transformed = \array_fill(0, \count($alts), null);
    $suffix = [];
    for ($i = \count($alts) - 1; $i >= 0; --$i) {
        $alt = $alts[$i];
        if ($alt instanceof Ast\Alt && bodyHasPatternGuards($alt->body)) {
            if ($suffix === []) {
                $fallback = patternGuardFailure($alt->body);
            } else {
                $fallback = new Ast\CaseExpr(
                    Ast\copyNode($case->scrutinee),
                    \array_map(copyCaseAlt(...), $suffix),
                    $case->line,
                    $case->col,
                    $case->endCol,
                );
                $fallback->exhaustiveCheck = false;
            }
            $alt = new Ast\Alt(
                $alt->pattern,
                desugarGuardsBody($alt->body, $fallback),
            );
        }
        $transformed[$i] = $alt;
        if ($alt instanceof Ast\Alt) {
            $suffix = [copyCaseAlt($alt), ...$suffix];
        }
    }

    $result = new Ast\CaseExpr($case->scrutinee, $transformed, $case->line, $case->col, $case->endCol);
    $result->exhaustive = $case->exhaustive;
    $result->exhaustiveCheck = $case->exhaustiveCheck;
    $result->ifParts = $case->ifParts;

    return $result;
}
