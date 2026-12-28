<?php declare(strict_types=1);

namespace Moggi\Syntax\Parser;

use Moggi\Syntax\Ast;
use Moggi\Syntax\Lexer\TokenKind;

use function Moggi\Semantics\Kernel\boolFalseCtor;
use function Moggi\Semantics\Kernel\boolTrueCtor;
use function Moggi\Syntax\Ast\desugarLambdaPatterns;

/**
 * An integer literal, keeping the digits when they do not fit the host `int`:
 * `123456789012345678901234567890` must not become the clamped `int` before the
 * type checker can decide what type it denotes.
 */
function integerLit(string $lexeme, Token $token): Ast\IntegerLit
{
    $lit = spanned(new Ast\IntegerLit(integerLitValue($lexeme)), $token);
    if ((string) (int) $lexeme !== $lexeme) {
        $lit->digits = $lexeme;
    }

    return $lit;
}

function guardClauseBoundary(ParserState $state, int $continueLine): bool
{
    return isAt($state, TokenKind::Pipe) && peek($state)->line > $continueLine;
}

function startsUnaryOperand(ParserState $state, int $pos): bool
{
    if ($pos >= \count($state->tokens)) {
        return false;
    }

    return match ($state->tokens[$pos]->kind) {
        TokenKind::Integer,
        TokenKind::Float,
        TokenKind::StringLit,
        TokenKind::CharLit,
        TokenKind::VarId,
        TokenKind::ConId,
        TokenKind::LParen,
        TokenKind::LBracket,
        TokenKind::Backslash,
        TokenKind::KwLet,
        TokenKind::KwCase,
        TokenKind::KwDo,
        TokenKind::KwIf => true,
        TokenKind::Op => $state->tokens[$pos]->lexeme === '-',
        default => false,
    };
}

/**
 * Parse the `{ … }` of a record construction or update.
 *
 * Three spellings are accepted here beyond `label = expr`:
 *
 *  - a pun, `Foo{x}`, which is `Foo{x = x}`;
 *  - a field label under its module qualifier, `Foo{V2.x = e}`, which names the
 *    same field as `x` — the label itself carries no ambiguity;
 *  - `..`, as in `Foo{x = e, ..}`, which fills every remaining field from the
 *    binding of the same name. The checker expands it once it knows `Foo`'s
 *    fields.
 *
 * @return array{fields: list<Ast\RecordField>, wildcard: bool}
 */
function parseRecordConFields(ParserState $state): array
{
    expect($state, TokenKind::LBrace);
    $fields = [];
    $wildcard = false;

    while (! isAt($state, TokenKind::RBrace)) {
        if (isAt($state, TokenKind::Op, 0, '..')) {
            advance($state);
            $wildcard = true;

            if (isAt($state, TokenKind::Comma)) {
                advance($state);
            }

            continue;
        }

        // A label may be written under its module qualifier: `Foo{V2.x = e}`.
        if (isAt($state, TokenKind::ConId)
            && isAt($state, TokenKind::Op, 1, '.')
            && isAt($state, TokenKind::VarId, 2)
        ) {
            advance($state);
            advance($state);
        }

        $label = expect($state, TokenKind::VarId);
        if (isAt($state, TokenKind::Op, 0, '=')) {
            advance($state);
            $expr = parseNestedExpr($state);
        } else {
            $expr = spanned(new Ast\Variable($label->lexeme), $label);
        }
        $fields[] = new Ast\RecordField($label->lexeme, $expr, $label->line, $label->col, $label->col + \strlen($label->lexeme));

        if (isAt($state, TokenKind::Comma)) {
            advance($state);
        }
    }

    expect($state, TokenKind::RBrace);

    return ['fields' => $fields, 'wildcard' => $wildcard];
}

/**
 * Parse an expression in a position that cannot carry a `where` clause of its
 * own — a lambda body, an `if` branch, a do statement, a tuple or list element,
 * a record field, a view-pattern expression. A `where` written there belongs to
 * the enclosing declaration's right-hand side, so the depth counter keeps this
 * expression from absorbing it.
 *
 * @return Ast\AstNode
 */
function parseNestedExpr(ParserState $state): Ast\AstNode
{
    ++$state->exprDepth;

    try {
        return parseExprWithWhere($state);
    } finally {
        --$state->exprDepth;
    }
}

function parseExprWithWhere(ParserState $state): Ast\AstNode
{
    $expr = parseInfix($state, 0);

    if (! isAt($state, TokenKind::KwWhere)) {
        return $expr;
    }

    if ($state->exprDepth > 0) {
        return $expr;
    }

    if ($state->caseAltCol !== null && peek($state)->col <= $state->caseAltCol) {
        return $expr;
    }

    requireDeeperThanDecl($state, 'where');
    advance($state);

    return new Ast\Where($expr, parseBindings($state));
}

/**
 * Offside rule for continuation keywords (`in`, `where`): they close a
 * `let`/`where` block, so they may be dedented below the block's binders — but
 * never as deep as the declaration that encloses them. A token at the
 * declaration's own column starts a sibling declaration; accepting it here
 * would silently splice a following declaration into this item's expression.
 */
function requireDeeperThanDecl(ParserState $state, string $keyword): void
{
    if ($state->declCol <= 0) {
        return;
    }
    $token = peek($state);
    if ($token->col > $state->declCol) {
        return;
    }

    throw parseError(
        $state,
        \sprintf(
            '`%s` must be indented deeper than the enclosing declaration: '
            . 'dedenting it to the declaration\'s own column (%d) ends the declaration '
            . 'instead of continuing it',
            $keyword,
            $state->declCol,
        ),
        $token,
    );
}

/**
 * @return list<Ast\Binding>
 */
function parseBindings(ParserState $state): array
{
    skipDocComments($state);
    $blockCol = peek($state)->col;
    $savedApplyStopCol = $state->applyStopCol;
    $state->applyStopCol = $blockCol;

    try {
        $items = [parseLetItem($state)];

        while (true) {
            if (isAt($state, TokenKind::Semicolon)) {
                advance($state);
            }

            skipDocCommentsBefore($state, static function (ParserState $s) use ($blockCol): bool {
                return looksLikeLetItem($s) && peek($s)->col >= $blockCol;
            });

            if (! looksLikeLetItem($state)) {
                break;
            }

            if (peek($state)->col < $blockCol) {
                break;
            }

            $items[] = parseLetItem($state);
        }
    } finally {
        $state->applyStopCol = $savedApplyStopCol;
    }

    return desugarLetItems($items, [
        'source' => $state->source,
        'filename' => $state->filename,
    ]);
}

/**
 * @return array<string, mixed>
 */
function parseLetItem(ParserState $state): array
{
    if (looksLikeLocalSignature($state)) {
        $nameTok = expect($state, TokenKind::VarId);
        expectOp($state, '::');
        $type = parseType($state);

        return [
            'kind' => 'sig',
            'name' => $nameTok->lexeme,
            'type' => $type,
            'line' => $nameTok->line,
            'col' => $nameTok->col,
            'endCol' => $type->endCol !== 0 ? $type->endCol : $nameTok->col + \strlen($nameTok->lexeme),
        ];
    }

    if (($clause = tryParseInfixPatternClause($state)) !== null) {
        return [
            'kind' => 'fun',
            'name' => $clause->name,
            'params' => $clause->params,
            'body' => $clause->body,
            'line' => $clause->line,
            'col' => $clause->col,
            'endCol' => $clause->endCol,
        ];
    }

    if (looksLikeFunEquation($state)) {
        $nameTok = expect($state, TokenKind::VarId);
        $params = [];
        while (startsPattern($state)
            && ! isAt($state, TokenKind::Op, 0, '=')
            && ! isAt($state, TokenKind::Pipe)
        ) {
            $params[] = parsePatternAtom($state);
        }
        $body = parseFunctionBody($state);

        return [
            'kind' => 'fun',
            'name' => $nameTok->lexeme,
            'params' => $params,
            'body' => $body,
            'line' => $nameTok->line,
            'col' => $nameTok->col,
            'endCol' => $body->endCol !== 0 ? $body->endCol : $nameTok->col + \strlen($nameTok->lexeme),
        ];
    }

    $pattern = parsePattern($state);

    // `pat | g = v` binds with guards. The clauses may open on the next line,
    // indented past the pattern: `(keep, ids')` then `| g = …` under it.
    if (isAt($state, TokenKind::Pipe)) {
        $value = desugarStandaloneGuards(parseGuardBody($state));
    } else {
        expectOp($state, '=');
        $value = parseExprWithWhere($state);
    }

    return [
        'kind' => 'pat',
        'pattern' => $pattern,
        'value' => $value,
        'line' => $pattern->line,
        'col' => $pattern->col,
        'endCol' => $value->endCol !== 0 ? $value->endCol : $pattern->endCol,
    ];
}

function looksLikeGuardedPatternBinding(ParserState $state): bool
{
    if (looksLikeLocalSignature($state) || looksLikeFunEquation($state)) {
        return false;
    }

    if (! startsPattern($state)) {
        return false;
    }

    $saved = $state->pos;

    try {
        parsePattern($state);

        return isAt($state, TokenKind::Pipe);
    } catch (ParseError) {
        return false;
    } finally {
        $state->pos = $saved;
    }
}

function looksLikeLetItem(ParserState $state): bool
{
    return looksLikeLocalSignature($state)
        || looksLikeFunEquation($state)
        || looksLikeInfixPatternClause($state)
        || looksLikePatternBinding($state)
        || looksLikeGuardedPatternBinding($state);
}

/**
 * Whether the next item is a definition written as an infix application.
 *
 * The operands are patterns, so whether the item has this shape is decided by
 * parsing it; the cursor is put back either way.
 */
function looksLikeInfixPatternClause(ParserState $state): bool
{
    $saved = $state->pos;

    try {
        return tryParseInfixPatternClause($state) !== null;
    } finally {
        $state->pos = $saved;
    }
}

function looksLikeLocalSignature(ParserState $state): bool
{
    return isAt($state, TokenKind::VarId) && isAt($state, TokenKind::Op, 1, '::');
}

function looksLikeFunEquation(ParserState $state): bool
{
    if (! isAt($state, TokenKind::VarId)) {
        return false;
    }

    $saved = $state->pos;

    try {
        advance($state);
        while (startsPattern($state)
            && ! isAt($state, TokenKind::Op, 0, '=')
            && ! isAt($state, TokenKind::Pipe)
        ) {
            parsePatternAtom($state);
        }

        return isAt($state, TokenKind::Op, 0, '=') || isAt($state, TokenKind::Pipe);
    } catch (ParseError) {
        return false;
    } finally {
        $state->pos = $saved;
    }
}

/** Pattern binding `pat = expr` that is not a varid fun equation / signature. */
function looksLikePatternBinding(ParserState $state): bool
{
    if (looksLikeLocalSignature($state) || looksLikeFunEquation($state)) {
        return false;
    }

    if (! startsPattern($state)) {
        return false;
    }

    $saved = $state->pos;

    try {
        parsePattern($state);

        return isAt($state, TokenKind::Op, 0, '=') || isAt($state, TokenKind::Pipe);
    } catch (ParseError) {
        return false;
    } finally {
        $state->pos = $saved;
    }
}

/**
 * @return Ast\AstNode
 */
function parseLambda(ParserState $state): Ast\AstNode
{
    $start = expect($state, TokenKind::Backslash);

    if (isAt($state, TokenKind::KwCase)) {
        return parseLambdaCase($state, $start);
    }

    $params = [parseLambdaParam($state)];

    while (startsPattern($state)) {
        $params[] = parseLambdaParam($state);
    }

    expectOp($state, '->');
    $body = parseNestedExpr($state);

    return spannedRange(desugarLambdaPatterns($params, $body), $start, $body);
}

/**
 * `\case alternatives` — a lambda whose single parameter is matched at once.
 *
 * It means exactly `\x -> case x of alternatives`, so that is what it becomes,
 * with a generated name that no source variable captures.
 */
function parseLambdaCase(ParserState $state, Token $start): Ast\AstNode
{
    expect($state, TokenKind::KwCase);
    skipDocComments($state);
    $alternativeCol = peek($state)->col;
    $alternatives = parseCaseAlternatives($state);

    // Keep the readable base name unless the source already spells it.
    $scrutineeName = 'lambdaCaseScrutinee';
    $suffix = 1;
    while (\str_contains($state->source, $scrutineeName)) {
        $scrutineeName = 'lambdaCaseScrutinee' . $suffix++;
    }
    $scrutinee = new Ast\Variable($scrutineeName, $start->line, $start->col, $start->col);
    $case = spannedRange(new Ast\CaseExpr($scrutinee, $alternatives), $start, $scrutinee);
    $case = desugarCasePatternGuards($case);
    $lambda = spannedRange(
        new Ast\Lambda([new Ast\LambdaParam(new Ast\PatVar($scrutineeName, $start->line, $start->col, $start->col))], $case),
        $start,
        $case,
    );
    $lambda->caseAlternativeCol = $alternativeCol;
    $lambda->lambdaCase = true;

    return $lambda;
}

function parseLambdaParam(ParserState $state): Ast\LambdaParam
{
    // One parameter is one atomic pattern: `\Tick n -> …` takes the constructor
    // pattern `Tick` and then `n`, the way a clause does, rather than reading
    // `Tick n` as a single applied pattern.
    $pattern = parsePatternAtom($state);
    $type = null;

    if (isAt($state, TokenKind::Op, 0, '::')) {
        advance($state);
        $type = parseTypeAtom($state);
    }

    return spannedRange(new Ast\LambdaParam($pattern, $type), $pattern, $type ?? $pattern);
}

/**
 * @return Ast\AstNode
 */
function parseLet(ParserState $state): Ast\AstNode
{
    expect($state, TokenKind::KwLet);
    $bindings = parseBindings($state);
    requireDeeperThanDecl($state, 'in');
    expect($state, TokenKind::KwIn);
    // A `where` after the `in` body belongs to the enclosing declaration, not
    // to the `let`: taking it here would hide its bindings from the let's own
    // right-hand sides.
    $body = parseInfix($state, 0);

    return new Ast\LetExpr($bindings, $body);
}

/**
 * `if c then a else b`.
 *
 * `if` is syntax, not a function: it desugars to a `case` on the condition with
 * `True`/`False` alternatives. That keeps one
 * conditional form in the language — and one shape for the type checker and the
 * backends to optimize.
 *
 * @return Ast\AstNode
 */
function parseIf(ParserState $state): Ast\AstNode
{
    $start = expect($state, TokenKind::KwIf);
    $cond = parseNestedExpr($state);
    expectIfKeyword($state, TokenKind::KwThen, 'then');
    $then = parseNestedExpr($state);
    $else = expectIfKeyword($state, TokenKind::KwElse, 'else');
    $otherwise = parseNestedExpr($state);

    $alts = [
        new Ast\Alt(spanned(new Ast\PatCon(boolTrueCtor(), []), $start), $then),
        new Ast\Alt(spanned(new Ast\PatCon(boolFalseCtor(), []), $else), $otherwise),
    ];

    $case = new Ast\CaseExpr($cond, $alts);
    $case->ifParts = ['cond' => $cond, 'then' => $then, 'else' => $otherwise];

    return spannedRange($case, $start, $cond);
}

/**
 * Consume `then`/`else`.
 *
 * The offside check only runs once the keyword is actually present: a *missing*
 * keyword has to report itself, not whatever was at that column.
 */
function expectIfKeyword(ParserState $state, TokenKind $kind, string $name): Token
{
    if (! isAt($state, $kind)) {
        throw unexpected($state, "keyword `{$name}`");
    }

    requireDeeperThanDecl($state, $name);

    return expect($state, $kind);
}

/**
 * @return Ast\AstNode
 */
function parseCase(ParserState $state): Ast\AstNode
{
    $start = expect($state, TokenKind::KwCase);
    $state->parsingCaseScrutinee = true;
    $scrutinee = parseInfix($state, 0);
    $state->parsingCaseScrutinee = false;
    expectCaseOf($state, $scrutinee);
    $alts = parseCaseAlternatives($state);
    $case = spannedRange(new Ast\CaseExpr($scrutinee, $alts), $start, $scrutinee);

    return desugarCasePatternGuards($case);
}

/**
 * The alternatives of a `case`, up to the first token that is not one.
 *
 * The alternatives are the ones written at the case's own offside column (or
 * after an explicit semicolon), which is what keeps the `case` inside a larger
 * expression from taking the next declaration for another alternative.
 *
 * @return list<Ast\Alt>
 */
function parseCaseAlternatives(ParserState $state): array
{
    skipDocComments($state);
    $altCol = peek($state)->col;
    $prevAltCol = $state->caseAltCol;
    $state->caseAltCol = $altCol;
    $alts = [parseAlt($state)];

    $afterSemi = false;
    while (true) {
        if (isAt($state, TokenKind::Semicolon)) {
            advance($state);
            $afterSemi = true;
        }

        skipDocCommentsBefore($state, static function (ParserState $s) use ($altCol, $afterSemi): bool {
            return startsPattern($s)
                && (! startsTopLevelDecl($s) || startsCaseAlt($s))
                && ($afterSemi || peek($s)->col === $altCol);
        });

        if (! startsPattern($state)
            || (startsTopLevelDecl($state) && ! startsCaseAlt($state))) {
            break;
        }

        if (! $afterSemi && peek($state)->col !== $altCol) {
            break;
        }
        $afterSemi = false;

        $alts[] = parseAlt($state);
    }

    $state->caseAltCol = $prevAltCol;

    return $alts;
}

/**
 * @return Ast\AstNode
 */
function parseDo(ParserState $state): Ast\AstNode
{
    $start = expect($state, TokenKind::KwDo);
    $prevInDo = $state->inDoBlock;
    $prevDoCol = $state->doBlockCol;
    $state->inDoBlock = true;
    skipDocComments($state);
    $state->doBlockCol = peek($state)->col;
    $lastStmtStart = peek($state);
    $stmts = [parseDoStmt($state)];

    while (true) {
        if (isAt($state, TokenKind::Semicolon)) {
            advance($state);
        }

        skipDocCommentsBefore($state, static function (ParserState $s): bool {
            return startsDoStmt($s) && ! isFollowingTopLevelDecl($s);
        });

        // `where` never starts a statement. Written at the block's own column it
        // closes the block and belongs to whatever encloses it — the case
        // alternative whose body this block is, say.
        if (isAt($state, TokenKind::KwWhere)) {
            break;
        }

        if (! startsDoStmt($state) || isFollowingTopLevelDecl($state)) {
            break;
        }

        if (peek($state)->col < $state->doBlockCol) {
            break;
        }

        $lastStmtStart = peek($state);
        $stmts[] = parseDoStmt($state);
    }

    $state->inDoBlock = $prevInDo;
    $state->doBlockCol = $prevDoCol;

    $last = $stmts[\count($stmts) - 1];
    if ($last instanceof Ast\DoBind || $last instanceof Ast\DoLet) {
        throw parseError(
            $state,
            'the last statement in a `do` block must be an expression',
            $lastStmtStart,
            'parse/do-last-stmt',
        );
    }

    $expr = new Ast\DoExpr($stmts);

    return spannedRange($expr, $start, $expr);
}

function startsDoStmt(ParserState $state): bool
{
    if (isFollowingTopLevelDecl($state)) {
        return false;
    }

    if (isAt($state, TokenKind::KwLet)) {
        return true;
    }

    if (bindsWithArrow($state)) {
        return true;
    }

    return isExprStart($state);
}

/**
 * Whether the statement at the cursor is a `do` bind, `pat <- expr`.
 *
 * The pattern may be compound (`Just x <- …`, `(a, b) <- …`), so the arrow is
 * looked for after the whole pattern rather than one token ahead: parsing the
 * pattern and rewinding is the only way to know how far it reaches.
 */
function bindsWithArrow(ParserState $state): bool
{
    if (! startsPattern($state)) {
        return false;
    }

    $saved = $state->pos;

    try {
        parsePattern($state);

        return isAt($state, TokenKind::Op, 0, '<-');
    } catch (ParseError) {
        return false;
    } finally {
        $state->pos = $saved;
    }
}

/**
 * @return Ast\AstNode
 */
function parseDoStmt(ParserState $state): Ast\AstNode
{
    if (isAt($state, TokenKind::KwLet)) {
        advance($state);
        $bindings = parseDoBindings($state);
        $firstLine = isset($bindings[0]) ? $bindings[0]->line : 0;

        return new Ast\DoLet($bindings, $firstLine, 1);
    }

    if (bindsWithArrow($state)) {
        $pattern = parsePattern($state);
        advance($state);
        $expr = withDoExprStartLine($state, static fn (): Ast\AstNode => parseNestedExpr($state));

        return new Ast\DoBind($pattern, $expr, $pattern->line ?? 0, $pattern->col ?? 1);
    }

    $expr = withDoExprStartLine($state, static fn (): Ast\AstNode => parseNestedExpr($state));

    return new Ast\DoExprStmt($expr, $expr->line, $expr->col ?? 1);
}

/**
 * Parse one do statement with the line it starts on in place, then put the enclosing statement's
 * line back: a nested `do` sets its own, and without restoring it the enclosing expression would
 * take the next statement as an argument.
 */
function withDoExprStartLine(ParserState $state, callable $body): mixed
{
    $prev = $state->doExprStartLine;
    $state->doExprStartLine = peek($state)->line;

    try {
        return $body();
    } finally {
        $state->doExprStartLine = $prev;
    }
}

/**
 * @return array<int, Ast\DoBind>
 */
function parseDoBindings(ParserState $state): array
{
    skipDocComments($state);
    $blockCol = peek($state)->col;
    // A binding's right-hand side stops at the group's own column, exactly as it
    // does in `let … in`: with the enclosing statement's column as the stop, the
    // next binding's first token (`(a, b) = …`) reads as an argument of the
    // binding above it.
    $savedApplyStopCol = $state->applyStopCol;
    $state->applyStopCol = $blockCol;

    try {
        $items = [parseDoLetItem($state)];

        while (true) {
            if (isAt($state, TokenKind::Semicolon)) {
                advance($state);
            }

            skipDocCommentsBefore($state, static function (ParserState $s) use ($blockCol): bool {
                return looksLikeLetItem($s) && peek($s)->col >= $blockCol;
            });

            if (! looksLikeLetItem($state) || isFollowingTopLevelDecl($state)) {
                break;
            }

            if (peek($state)->col < $blockCol) {
                break;
            }

            $items[] = parseDoLetItem($state);
        }
    } finally {
        $state->applyStopCol = $savedApplyStopCol;
    }

    $bindings = desugarLetItems($items, [
        'source' => $state->source,
        'filename' => $state->filename,
    ]);

    return \array_map(
        static fn (Ast\Binding $b): Ast\DoBind => new Ast\DoBind(
            $b->pattern,
            $b->value,
            $b->line,
            $b->col,
            $b->endCol,
        ),
        $bindings,
    );
}

/**
 * @return array<string, mixed>
 */
function parseDoLetItem(ParserState $state): array
{
    return withDoExprStartLine($state, static fn (): array => parseLetItem($state));
}

/**
 * Whether the next token ends the current do statement. Case arms manage their own layout
 * (`stopBeforeCaseAlt` / `startsCaseAlt`), so a same-line argument (`Left err -> putStrLn err`)
 * is not a new statement; a token left of the case's offside column has left the case.
 */
function reachedDoExprBoundary(ParserState $state): bool
{
    if (! $state->inDoBlock || $state->doExprStartLine === null) {
        return false;
    }

    if (
        $state->stopBeforeCaseAlt
        && $state->caseAltBodyLine !== null
        && $state->doExprStartLine < $state->caseAltBodyLine
        && ($state->caseAltCol === null || peek($state)->col >= $state->caseAltCol)
    ) {
        return false;
    }

    if (peek($state)->line <= $state->doExprStartLine) {
        return false;
    }

    if ($state->doBlockCol !== null && peek($state)->col > $state->doBlockCol) {
        return false;
    }

    return startsDoStmt($state) || isFollowingTopLevelDecl($state);
}

function parseAlt(ParserState $state): Ast\Alt
{
    $state->inCaseAltPattern = true;
    $pattern = parsePattern($state);
    $state->inCaseAltPattern = false;

    if (isAt($state, TokenKind::Pipe)) {
        return new Ast\Alt($pattern, parseGuardBody($state, '->', caseAlt: true));
    }

    expectOp($state, '->');
    $arrowLine = $state->tokens[$state->pos - 1]->line;
    skipDocComments($state);

    if (peek($state)->line === $arrowLine
        && ! isExprStart($state)
        && caseAltBoundary($state, $arrowLine)) {
        throw incompleteCaseAltError($state, 'incomplete expression in case alternative');
    }

    $body = parseCaseAltBody($state);

    return new Ast\Alt($pattern, $body);
}

/**
 * @return Ast\AstNode
 */
function parseCaseAltBody(ParserState $state, bool $whereAllowed = true): Ast\AstNode
{
    skipDocComments($state);
    $prevStop = $state->stopBeforeCaseAlt;
    $prevLine = $state->caseAltBodyLine;
    $state->stopBeforeCaseAlt = true;
    $state->caseAltBodyLine = peek($state)->line;
    // An alternative's body is a right-hand side of its own: `pat -> exp where
    // decls`. It may therefore carry local definitions even when the `case` sits
    // inside another expression, as it does in a `do` statement.
    $prevDepth = $state->exprDepth;
    $state->exprDepth = 0;
    try {
        $body = $whereAllowed ? parseExprWithWhere($state) : parseInfix($state, 0);
    } finally {
        $state->exprDepth = $prevDepth;
    }
    $state->stopBeforeCaseAlt = $prevStop;
    $state->caseAltBodyLine = $prevLine;

    return $body;
}

/**
 * Whether the guard chain that starts at the next `|` ends with `->`.
 *
 * A case alternative with guards is `pat | guard -> body`, while a guarded
 * `let`/`where` binding is `name | guard = value`. Both start the same way, so
 * the separator decides which one a `|` opens: the next clause of a binding is
 * not read as the start of a case alternative.
 */
function guardChainEndsWithArrow(ParserState $state): bool
{
    $depth = 0;
    for ($i = 1; $i < 200; ++$i) {
        $token = peekAt($state, $i);
        if ($token->kind === TokenKind::Eof) {
            return false;
        }

        if ($token->kind === TokenKind::LParen
            || $token->kind === TokenKind::LBracket
            || $token->kind === TokenKind::LBrace) {
            ++$depth;

            continue;
        }

        if ($token->kind === TokenKind::RParen
            || $token->kind === TokenKind::RBracket
            || $token->kind === TokenKind::RBrace) {
            if ($depth === 0) {
                return false;
            }
            --$depth;

            continue;
        }

        if ($depth > 0) {
            continue;
        }

        if ($token->lexeme === '->') {
            return true;
        }

        if ($token->lexeme === '=') {
            return false;
        }
    }

    return false;
}

function caseAltBoundary(ParserState $state, int $continueLine): bool
{
    return startsCaseAlt($state) && peek($state)->line > $continueLine;
}

function startsCaseAlt(ParserState $state): bool
{
    // Nothing deeper than the case's alternative column is an alternative of it:
    // it is a continuation of the alternative being read — the `r` of
    // `fromException r`, say, which also parses as a pattern followed by `->`.
    if ($state->caseAltCol !== null && peek($state)->col > $state->caseAltCol) {
        return false;
    }

    if (! startsPattern($state)) {
        return false;
    }

    $saved = $state->pos;
    $savedInAltPattern = $state->inCaseAltPattern;
    $state->inCaseAltPattern = true;

    try {
        parsePattern($state);

        if (isAt($state, TokenKind::Op, 0, '->')) {
            return true;
        }

        // A `|` opens a guarded alternative when the chain ends with `->`, wherever
        // it sits: a case inside a list literal is still a case, and the bracket
        // depth says nothing about which construct the pipe belongs to. A list
        // comprehension's pipe is told apart by the chain — `[x | x <- xs]` ends
        // in `<-`, never in `->`.
        return isAt($state, TokenKind::Pipe) && guardChainEndsWithArrow($state);
    } catch (ParseError) {
        return false;
    } finally {
        $state->pos = $saved;
        $state->inCaseAltPattern = $savedInAltPattern;
    }
}

/**
 * @return Ast\AstNode
 */
function parseInfix(ParserState $state, int $minPrec): Ast\AstNode
{
    skipDocComments($state);

    $left = parseAscription($state);

    while (true) {
        if (isAt($state, TokenKind::Op)
            && ! isAt($state, TokenKind::Op, 0, '=')
            && ! isAt($state, TokenKind::Op, 0, '->')
            && ! isAt($state, TokenKind::Op, 0, '::')
            && ! isAt($state, TokenKind::Op, 0, '..')) {
            $op = peek($state)->lexeme;
            ['precedence' => $prec, 'assoc' => $assoc] = fixityFor($state, $op);

            if ($prec < $minPrec) {
                break;
            }

            $opToken = advance($state);

            // Inside a guard (`| d > now -> …`) the token after the operator can
            // look like `pat -> …`: `now -> d` is the guard's separator, not a
            // new alternative of the enclosing case.
            if (! $state->parsingGuardExpr && $state->stopBeforeCaseAlt && caseAltBoundary($state, $opToken->line)) {
                throw incompleteCaseAltError($state, 'incomplete expression in case alternative');
            }

            if ($state->stopBeforeGuardClause
                && $state->guardRhsLine !== null
                && guardClauseBoundary($state, $state->guardRhsLine)) {
                throw parseError($state, 'incomplete expression in guarded clause');
            }

            $nextMin = $assoc === 'infixr' ? $prec : $prec + 1;
            $right = parseInfix($state, $nextMin);
            $left = spannedRange(
                new Ast\Infix($op, $left, $right, breakAfterOperator: $right->line > $opToken->line),
                $left,
                $right,
            );

            continue;
        }

        $backticked = backtickOperatorAt($state);
        if ($backticked !== null) {
            $op = $backticked['name'];
            ['precedence' => $prec, 'assoc' => $assoc] = fixityFor($state, $op);

            if ($prec < $minPrec) {
                break;
            }

            $start = peek($state);
            while ($state->pos < $backticked['end']) {
                advance($state);
            }

            if (! $state->parsingGuardExpr && $state->stopBeforeCaseAlt && caseAltBoundary($state, $start->line)) {
                throw incompleteCaseAltError($state, 'incomplete expression in case alternative');
            }

            $nextMin = $assoc === 'infixr' ? $prec : $prec + 1;
            $right = parseInfix($state, $nextMin);

            $left = $backticked['module'] === null
                ? spannedRange(
                    new Ast\Infix($op, $left, $right, breakAfterOperator: $right->line > $start->line),
                    $left,
                    $right,
                )
                : spannedRange(
                    new Ast\Apply(
                        new Ast\Apply(
                            new Ast\QualifiedRef($backticked['module'], $backticked['short']),
                            $left,
                        ),
                        $right,
                    ),
                    $left,
                    $right,
                );

            continue;
        }

        break;
    }

    return $left;
}

function parseAscription(ParserState $state): Ast\AstNode
{
    $expr = parseApplication($state);

    while (isAt($state, TokenKind::Op, 0, '::')) {
        advance($state);
        $type = parseType($state);
        $expr = spannedRange(new Ast\TypeAsc($expr, $type), $expr, $expr);
    }

    return $expr;
}

function parseApplication(ParserState $state): Ast\AstNode
{
    $expr = parseProjection($state);

    while (true) {
        while (isArgumentStart($state) || skipDocCommentsBefore($state, isArgumentStart(...))) {
            if ($state->parsingCaseScrutinee && ! insideBrackets($state) && startsCaseAlt($state)) {
                break 2;
            }

            // In a guard, `pat ->` is the guard's separator (`| p then -> e`),
            // not a new alternative of the case that encloses the guard.
            if (! $state->parsingGuardExpr
                && $state->stopBeforeCaseAlt
                && $state->caseAltBodyLine !== null
                && peek($state)->line > $state->caseAltBodyLine
                && startsCaseAlt($state)) {
                break 2;
            }

            if ($state->stopBeforeGuardClause
                && $state->guardRhsLine !== null
                && peek($state)->line > $state->guardRhsLine
                && guardClauseBoundary($state, $state->guardRhsLine)) {
                break 2;
            }

            if (reachedDoExprBoundary($state)) {
                break 2;
            }

            // Offside rule for `do`: a token on a later line left of the block's
            // own statements has left the block. It is not an argument of the
            // statement before it — however it reads as one.
            if ($state->inDoBlock
                && $state->doBlockCol !== null
                && tokenStartsLine($state)
                && peek($state)->col < $state->doBlockCol) {
                break 2;
            }

            // A `\case` lambda ends with its alternatives: a token on a later line
            // at or left of them has left the lambda, not been applied to it.
            if ($expr instanceof Ast\Lambda
                && $expr->caseAlternativeCol !== null
                && tokenStartsLine($state)
                && peek($state)->col <= $expr->caseAlternativeCol) {
                break 2;
            }

            if (! $state->parsingGuardExpr
                && tokenStartsLine($state)
                && (startsTopLevelDecl($state)
                    || isFollowingTopLevelDecl($state)
                    || looksLikeParenOperatorMethodDecl($state)
                    || looksLikeParenOperatorTypedDecl($state)
                    || looksLikeInfixPatternClause($state)
                    || looksLikePatternBinding($state)
                    || looksLikeGuardedPatternBinding($state))) {
                break 2;
            }

            $arg = parseProjection($state);
            $expr = spannedRange(new Ast\Apply($expr, $arg), $expr, $arg);
        }

        break;
    }

    return $expr;
}

/**
 * One application argument: an atom, plus the projections that belong to it.
 *
 * Projection binds tighter than application, so `f p.age` is `f (p.age)` and
 * `p.address.city` chains left to right — the same binding `.` has in the host
 * languages users arrive from.
 */
function parseProjection(ParserState $state): Ast\AstNode
{
    $expr = parseAtom($state);

    while (true) {
        if (isAt($state, TokenKind::Op, 0, '.')
            && (isAt($state, TokenKind::VarId, 1) || isAt($state, TokenKind::ConId, 1))
            && isTightProjectionDot($state, peek($state), peekAt($state, 1))) {
            advance($state);
            $fieldToken = peek($state);
            if ($fieldToken->kind === TokenKind::ConId) {
                $name = advance($state)->lexeme;
                $module = qualifiedModuleFromExpr($expr);

                $candidate = $module !== null
                    ? $module . '.' . $name
                    : ($expr instanceof Ast\QualifiedRef ? $expr->module . '.' . $expr->name . '.' . $name : null);
                $synonym = $candidate !== null ? ($state->patternSynonyms[$candidate] ?? null) : null;
                if ($synonym !== null && ($synonym['builder'] ?? null) !== null) {
                    return \unserialize(\serialize($synonym['builder']));
                }

                if ($module === null) {
                    if (! $expr instanceof Ast\QualifiedRef) {
                        throw unexpected($state, 'record field');
                    }

                    $module = $expr->module . '.' . $expr->name;
                }
                $expr = spannedRange(new Ast\QualifiedRef($module, $name), $expr, $expr);

                continue;
            }

            $field = expect($state, TokenKind::VarId);
            $expr = spannedRange(new Ast\FieldAccess($expr, $field->lexeme), $expr, $field);

            continue;
        }

        if (isAt($state, TokenKind::LBrace)) {
            $brace = peek($state);
            $record = parseRecordConFields($state);
            $fields = $record['fields'];
            if ($expr instanceof Ast\QualifiedRef) {
                $expr = spannedRange(
                    new Ast\RecordCon($expr->module . '.' . $expr->name, $fields, wildcard: $record['wildcard']),
                    $expr,
                    $brace,
                );

                continue;
            }
            if ($fields === [] && ! $record['wildcard']) {
                throw parseError($state, 'a record update needs at least one field', $brace, 'parse/record-update');
            }
            $update = spannedRange(new Ast\RecordUpdate($expr, $fields), $brace, $brace);
            $update->wildcard = $record['wildcard'];
            $expr = $update;

            continue;
        }

        break;
    }

    return $expr;
}

/**
 * True when `.` is record/qualified projection (`receiver.field`) rather than
 * the infix composition operator exported by `Data.Function`.
 *
 * Record-dot rule: the dot must abut its receiver on the left
 * and the field name on the right. Whitespace on either side makes it the
 * ordinary `infixr 9 .` operator, so `f . g` composes while `f.g` projects.
 */
function isTightProjectionDot(ParserState $state, Token $dot, Token $field): bool
{
    $prev = $state->pos > 0 ? $state->tokens[$state->pos - 1] : null;
    if ($prev === null) {
        return false;
    }

    return $prev->line === $dot->line
        && $prev->col + \strlen($prev->lexeme) === $dot->col
        && $field->line === $dot->line
        && $dot->col + 1 === $field->col;
}

function qualifiedModuleFromExpr(Ast\AstNode $expr): ?string
{
    return match ($expr::class) {
        Ast\Variable::class,
        Ast\ConstructorRef::class => $expr->name,
        default => null,
    };
}

function isExprStart(ParserState $state): bool
{
    $kind = peek($state)->kind;

    return $kind === TokenKind::Integer
        || $kind === TokenKind::Float
        || $kind === TokenKind::StringLit
        || $kind === TokenKind::CharLit
        || $kind === TokenKind::VarId
        || $kind === TokenKind::ConId
        || $kind === TokenKind::LParen
        || $kind === TokenKind::LBracket
        || $kind === TokenKind::Backslash
        || $kind === TokenKind::KwLet
        || $kind === TokenKind::KwCase
        || $kind === TokenKind::KwDo
        || $kind === TokenKind::KwIf;
}

function isArgumentStart(ParserState $state): bool
{
    if (! $state->parsingGuardExpr
        && tokenStartsLine($state)
        && (isFollowingTopLevelDecl($state) || looksLikeParenOperatorMethodDecl($state) || looksLikeParenOperatorTypedDecl($state))) {
        return false;
    }

    if ($state->stopApplyAtLine !== null && peek($state)->line > $state->stopApplyAtLine) {
        return false;
    }

    // Inside a `let`/`where` block, a token that starts a line at or left of the
    // block's own column is the next binding, never an argument of this one.
    if ($state->applyStopCol !== null
        && tokenStartsLine($state)
        && peek($state)->col <= $state->applyStopCol) {
        return false;
    }

    return isExprStart($state);
}

/**
 * @return Ast\AstNode
 */
function parseAtom(ParserState $state): Ast\AstNode
{
    $token = peek($state);

    // An alternative whose body never started: the next thing on the line is
    // already the following alternative. A token that continues the same line as
    // the previous one is still part of the body, however far below the arrow it
    // sits — `2 | 1 /= 2 -> …` inside a nested `case` is one guard, not a cut.
    $previousToken = $state->tokens[$state->pos - 1] ?? null;
    if (! $state->parsingGuardExpr
        && $state->stopBeforeCaseAlt
        && $state->caseAltBodyLine !== null
        && $previousToken !== null
        && peek($state)->line > $previousToken->line
        && peek($state)->line > $state->caseAltBodyLine
        && caseAltBoundary($state, $state->caseAltBodyLine)) {
        throw incompleteCaseAltError($state, 'incomplete expression in case alternative');
    }

    if ($state->stopBeforeGuardClause
        && $state->guardRhsLine !== null
        && peek($state)->line > $state->guardRhsLine
        && guardClauseBoundary($state, $state->guardRhsLine)) {
        throw parseError($state, 'incomplete expression in guarded clause');
    }

    if ($token->kind === TokenKind::Op && $token->lexeme === '-' && startsUnaryOperand($state, $state->pos + 1)) {
        advance($state);
        // Negation takes an operand at its own precedence (6), so application and
        // `*`/`/` bind into it: `-abs x` negates `abs x`, and `-x * y` is `-(x * y)`.
        // Reading a single atom here made `-abs x` negate the function `abs` itself.
        $operand = parseInfix($state, 7);

        if ($operand instanceof Ast\IntegerLit) {
            $lexeme = $operand->digits ?? (string) $operand->value;
            $negated = spanned(new Ast\IntegerLit(integerLitValue('-' . $lexeme)), $token);
            if ($operand->digits !== null) {
                $negated->digits = '-' . $operand->digits;
            }

            return $negated;
        }

        if ($operand instanceof Ast\DoubleLit) {
            $negated = new Ast\DoubleLit(-$operand->value);
            $negated->lexeme = $operand->lexeme === null ? null : '-' . $operand->lexeme;

            return spanned($negated, $token);
        }

        return spanned(new Ast\Apply(new Ast\Variable('negate'), $operand), $token);
    }

    if ($token->kind === TokenKind::Backslash) {
        return parseLambda($state);
    }

    if ($token->kind === TokenKind::KwLet) {
        return parseLet($state);
    }

    if ($token->kind === TokenKind::KwCase) {
        return parseCase($state);
    }

    if ($token->kind === TokenKind::KwIf) {
        return parseIf($state);
    }

    if ($token->kind === TokenKind::KwDo) {
        return parseDo($state);
    }

    if ($token->kind === TokenKind::Integer) {
        advance($state);

        return integerLit($token->lexeme, $token);
    }

    if ($token->kind === TokenKind::Float) {
        advance($state);

        $literal = new Ast\DoubleLit((float) $token->lexeme);
        $literal->lexeme = $token->lexeme;

        return spanned($literal, $token);
    }

    if ($token->kind === TokenKind::StringLit) {
        advance($state);

        return spanned(new Ast\StringLit($token->lexeme), $token);
    }

    if ($token->kind === TokenKind::CharLit) {
        advance($state);

        return spanned(new Ast\CharLit((int) $token->lexeme), $token);
    }

    if ($token->kind === TokenKind::VarId) {
        advance($state);

        if ($token->lexeme === '_') {
            return spanned(new Ast\ExprHole(), $token);
        }

        if ($token->lexeme === '__LINE__') {
            return spanned(new Ast\IntegerLit($token->line), $token);
        }

        if ($token->lexeme === '__FILE__') {
            $file = \Moggi\Debug\normalizeDisplayPath(
                \Moggi\Debug\normalizeDisplayPath($state->filename),
            );

            return spanned(new Ast\StringLit($file), $token);
        }

        return spanned(new Ast\Variable($token->lexeme), $token);
    }

    if ($token->kind === TokenKind::ConId) {
        $name = $token->lexeme;
        advance($state);

        $synonym = $state->patternSynonyms[$name] ?? null;
        if ($synonym !== null && ($synonym['builder'] ?? null) !== null) {
            return spanned(\unserialize(\serialize($synonym['builder'])), $token);
        }

        if (isAt($state, TokenKind::LBrace)) {
            $record = parseRecordConFields($state);

            return spanned(new Ast\RecordCon($name, $record['fields'], wildcard: $record['wildcard']), $token);
        }

        return spanned(new Ast\ConstructorRef($name), $token);
    }

    if ($token->kind === TokenKind::LParen) {
        return parseParen($state);
    }

    if ($token->kind === TokenKind::LBracket) {
        return parseList($state);
    }

    throw unexpected($state, 'expression');
}

/**
 * The index of the `)` closing the `(` at `$open`.
 */
function matchingParenIndex(ParserState $state, int $open): ?int
{
    $depth = 0;
    $count = \count($state->tokens);
    for ($i = $open; $i < $count; $i++) {
        $kind = $state->tokens[$i]->kind;
        if ($kind === TokenKind::LParen) {
            ++$depth;
        } elseif ($kind === TokenKind::RParen) {
            --$depth;
            if ($depth === 0) {
                return $i;
            }
        }
    }

    return null;
}

/**
 * The backticked operator at the cursor, qualified or not.
 *
 * `a `f` b` is one name between backticks, and `a `Mod.f` b` is a qualified
 * one: the lexer gives `Mod.f` as `Mod`, `.`, `f`, so the name spans five
 * tokens rather than three. Both spell the application of that name to the two
 * operands; the qualification is part of how the name is found.
 *
 * @return array{end: int, name: string, module: ?string, short: string}|null
 *         `end` is exclusive; `module` is null for an unqualified name
 */
function backtickOperatorAt(ParserState $state): ?array
{
    if (! isAt($state, TokenKind::Backtick)) {
        return null;
    }

    $tokens = $state->tokens;
    $at = $state->pos + 1;
    $first = $tokens[$at] ?? null;
    if ($first === null || ($first->kind !== TokenKind::VarId && $first->kind !== TokenKind::ConId)) {
        return null;
    }

    $parts = [$first->lexeme];
    $at++;
    while (($tokens[$at] ?? null)?->kind === TokenKind::Op
        && $tokens[$at]->lexeme === '.'
        && (($tokens[$at + 1] ?? null)?->kind === TokenKind::VarId
            || ($tokens[$at + 1] ?? null)?->kind === TokenKind::ConId)) {
        $parts[] = $tokens[$at + 1]->lexeme;
        $at += 2;
    }

    if (($tokens[$at] ?? null)?->kind !== TokenKind::Backtick) {
        return null;
    }

    $short = \array_pop($parts);

    return [
        'end' => $at + 1,
        'name' => $short,
        'module' => $parts === [] ? null : \implode('.', $parts),
        'short' => $short,
    ];
}

/**
 * An operator starting at `$at`: a symbolic operator, or a backticked name.
 *
 * @return array{end: int, lexeme: string}|null `end` is exclusive
 */
function operatorTokensAt(ParserState $state, int $at): ?array
{
    $token = $state->tokens[$at] ?? null;
    if ($token === null) {
        return null;
    }

    if ($token->kind === TokenKind::Op) {
        return ['end' => $at + 1, 'lexeme' => $token->lexeme];
    }

    if ($token->kind === TokenKind::Backtick
        && ($state->tokens[$at + 1] ?? null)?->kind === TokenKind::VarId
        && ($state->tokens[$at + 2] ?? null)?->kind === TokenKind::Backtick
    ) {
        return ['end' => $at + 3, 'lexeme' => $state->tokens[$at + 1]->lexeme];
    }

    return null;
}

/**
 * Whether an operator may stand for a missing section operand. `-` is never a
 * right section (`(- 7)` and `(-7)` are negation: write `(subtract 7)`), but it
 * does close one (`(2 -)`). The type-signature and arrow tokens are not
 * operators an expression can be sectioned on.
 */
function isSectionOperator(string $lexeme, bool $leading): bool
{
    if ($lexeme === '-') {
        return ! $leading;
    }

    return ! \in_array($lexeme, ['::', '->', '=', '..'], true);
}

/**
 * Splice the missing operand of an operator section into the token stream as
 * `__section`, so `(* 2)` and `(2 *)` parse as the expression a hand-written
 * `\x -> …` would: precedence and associativity inside the section are then
 * the parser's, not the section's (`(a - b -)` is `(a - b) - x`, and
 * `(* 2 + 3)` is `\x -> x * 2 + 3`).
 *
 * @param int $open index of the `(`
 */
function spliceOperatorSection(ParserState $state, int $open): bool
{
    $close = matchingParenIndex($state, $open);
    if ($close === null || $close <= $open + 1 || commaInsideParens($state, $open, $close)) {
        return false;
    }

    // A lookahead parse can run over an expression whose section was already
    // spliced; the inserted token carries the marker so the section is still
    // recognized and no second operand is inserted.
    if (($state->tokens[$open + 1] ?? null)?->syntheticSection === true
        || ($state->tokens[$close - 1] ?? null)?->syntheticSection === true
    ) {
        return true;
    }

    $first = operatorTokensAt($state, $open + 1);
    if ($first !== null && $first['end'] < $close && isSectionOperator($first['lexeme'], leading: true)) {
        return spliceSectionVar($state, $open + 1);
    }

    foreach ([$close - 1, $close - 3] as $at) {
        $last = operatorTokensAt($state, $at);
        if ($last !== null && $last['end'] === $close && $at > $open + 1 && isSectionOperator($last['lexeme'], leading: false)) {
            return spliceSectionVar($state, $close);
        }
    }

    return false;
}

function spliceSectionVar(ParserState $state, int $at): bool
{
    $anchor = $state->tokens[$at] ?? $state->tokens[$at - 1] ?? null;
    if ($anchor === null) {
        return false;
    }

    \array_splice(
        $state->tokens,
        $at,
        0,
        [new Token(TokenKind::VarId, '__section', $anchor->line, $anchor->col, syntheticSection: true)],
    );
    // The splice shifts every later token index, so a depth table cached
    // before it no longer lines up with the token stream.
    $state->bracketDepthBefore = null;

    // The token list changed, so the cached per-index bracket depths no longer
    // line up with it: every index after $at now sits one token further along.
    // Left stale, `insideBrackets()` reports the wrong depth for the rest of the
    // file, and declarations after a spliced section stop being recognised.
    $state->bracketDepthBefore = null;

    return true;
}

/** A comma at the paren's own level means the parens hold a tuple, not a section. */
function commaInsideParens(ParserState $state, int $open, int $close): bool
{
    $depth = 0;
    for ($i = $open + 1; $i < $close; $i++) {
        $kind = $state->tokens[$i]->kind;
        if ($kind === TokenKind::LParen) {
            ++$depth;
        } elseif ($kind === TokenKind::RParen) {
            --$depth;
        } elseif ($kind === TokenKind::Comma && $depth === 0) {
            return true;
        }
    }

    return false;
}

/**
 * @return Ast\AstNode
 */
function parseParen(ParserState $state): Ast\AstNode
{
    $start = expect($state, TokenKind::LParen);

    if (isAt($state, TokenKind::RParen)) {
        advance($state);

        return spanned(new Ast\Tuple([]), $start);
    }

    if (isAt($state, TokenKind::Op) && peekAt($state, 1)->kind === TokenKind::RParen) {
        $opToken = advance($state);
        advance($state);

        return spanned(new Ast\OperatorRef($opToken->lexeme), $opToken);
    }

    $section = spliceOperatorSection($state, $state->pos - 1);

    $first = parseNestedExpr($state);

    if (isAt($state, TokenKind::Comma)) {
        $elements = [$first];
        while (isAt($state, TokenKind::Comma)) {
            advance($state);
            $elements[] = parseNestedExpr($state);
        }
        expect($state, TokenKind::RParen);

        return spannedRange(new Ast\Tuple($elements), $start, $elements[\count($elements) - 1]);
    }

    expect($state, TokenKind::RParen);

    if ($section) {
        $param = spanned(new Ast\PatVar('__section'), $start);

        $lambda = new Ast\Lambda([new Ast\LambdaParam($param, null)], $first);
        $lambda->section = true;

        return spannedRange($lambda, $start, $first);
    }

    return $first;
}

/**
 * @return Ast\AstNode
 */
function parseList(ParserState $state): Ast\AstNode
{
    $start = expect($state, TokenKind::LBracket);

    if (isAt($state, TokenKind::RBracket)) {
        advance($state);

        return spanned(new Ast\ListLit([]), $start);
    }

    $first = parseNestedExpr($state);

    if (isAt($state, TokenKind::Pipe)) {
        advance($state);

        return spanned(parseListComp($first, $state), $start);
    }

    if (isAt($state, TokenKind::Op, 0, '..')) {
        advance($state);

        // `[n ..]` runs from `n` with no end: the `enumFrom` form.
        if (isAt($state, TokenKind::RBracket)) {
            $end = advance($state);

            return spannedRange(Ast\desugarEnumFrom($first), $start, $end);
        }

        $last = parseNestedExpr($state);
        $end = expect($state, TokenKind::RBracket);

        return spannedRange(Ast\desugarEnumFromTo($first, $last), $start, $end);
    }

    if (isAt($state, TokenKind::Comma)) {
        advance($state);
        $second = parseExprWithWhere($state);

        if (isAt($state, TokenKind::Op, 0, '..')) {
            advance($state);

            // `[a, b ..]` runs on the step from `a` to `b`, with no end.
            if (isAt($state, TokenKind::RBracket)) {
                $end = advance($state);

                return spannedRange(Ast\desugarEnumFromThen($first, $second), $start, $end);
            }

            $last = parseExprWithWhere($state);
            $end = expect($state, TokenKind::RBracket);

            return spannedRange(Ast\desugarEnumFromThenTo($first, $second, $last), $start, $end);
        }

        $elements = [$first, $second];
        while (isAt($state, TokenKind::Comma)) {
            advance($state);
            $elements[] = parseExprWithWhere($state);
        }

        expect($state, TokenKind::RBracket);

        return spannedRange(new Ast\ListLit($elements), $start, $elements[\count($elements) - 1]);
    }

    expect($state, TokenKind::RBracket);

    return spannedRange(new Ast\ListLit([$first]), $start, $first);
}

/**
 * @return Ast\AstNode
 */
function parseListComp(Ast\AstNode $expr, ParserState $state): Ast\AstNode
{
    $qualifiers = [];

    while (! isAt($state, TokenKind::RBracket)) {
        if (isAt($state, TokenKind::KwLet)) {
            // `let x = e` as a qualifier binds `x` for the qualifiers after it.
            // It is the same as drawing `x` from the one-element list `[e]`, so
            // it desugars to a generator and needs no qualifier of its own.
            advance($state);
            foreach (parseBindings($state) as $binding) {
                $qualifiers[] = new Ast\QualGen(
                    $binding->pattern,
                    new Ast\ListLit([$binding->value]),
                );
            }
        } elseif (bindsWithArrow($state)) {
            $pattern = parsePattern($state);
            advance($state);
            $qualifiers[] = new Ast\QualGen($pattern, parseExprWithWhere($state));
        } else {
            $qualifiers[] = new Ast\QualGuard(parseExprWithWhere($state));
        }

        if (isAt($state, TokenKind::Comma)) {
            advance($state);

            continue;
        }

        break;
    }

    expect($state, TokenKind::RBracket);

    return Ast\desugarListComp($expr, $qualifiers);
}
