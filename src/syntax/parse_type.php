<?php declare(strict_types=1);

namespace Moggi\Syntax\Parser;

use Moggi\Syntax\Ast;
use Moggi\Syntax\Lexer\TokenKind;

use function Moggi\Syntax\isConstructorOperator;

function parseKind(ParserState $state): Ast\KindNode
{
    $left = parseKindAtom($state);

    if (isAt($state, TokenKind::Op, 0, '->')) {
        advance($state);

        return new Ast\KindArrow($left, parseKind($state));
    }

    return $left;
}

function parseKindAtom(ParserState $state): Ast\KindNode
{
    if (isAt($state, TokenKind::LParen)) {
        advance($state);
        $kind = parseKind($state);
        expect($state, TokenKind::RParen);

        return $kind;
    }

    if (isAt($state, TokenKind::ConId, 0, 'Type')) {
        advance($state);

        return new Ast\KindType();
    }

    if (isAt($state, TokenKind::VarId)) {
        $token = advance($state);

        return new Ast\KindCon($token->lexeme, $token->line, $token->col, $token->col + \max(0, \strlen($token->lexeme) - 1));
    }

    if (isAt($state, TokenKind::ConId)) {
        $token = advance($state);

        return new Ast\KindCon($token->lexeme, $token->line, $token->col, $token->col + \max(0, \strlen($token->lexeme) - 1));
    }

    throw unexpected($state, 'kind');
}

/**
 * `$anyOperator` widens what may continue a type infix: inside parentheses
 * every operator but the ones that structure a type counts, so an application
 * such as `(3 <=? 5)` parses as one type. Outside them the operator has to be
 * a constructor operator or one of the compiler's type-level operators, since
 * there `|` and `=` still separate declarations.
 */
function parseType(ParserState $state, bool $anyOperator = false): Ast\TypeNode
{
    if (isForallStart($state)) {
        return parseForall($state);
    }

    $first = parseTypeInfix($state, $anyOperator);
    attachDocInsideType($state, $first);

    if (isAt($state, TokenKind::Comma)) {
        $before = $state->pos;
        $constraints = [$first];
        while (isAt($state, TokenKind::Comma)) {
            advance($state);
            $constraints[] = parseTypeInfix($state, $anyOperator);
        }

        if (isAt($state, TokenKind::Op) && peek($state)->lexeme === '=>') {
            advance($state);

            return new Ast\TypeConstrained($constraints, parseType($state));
        }

        $state->pos = $before;
    }

    if (isAt($state, TokenKind::Op) && peek($state)->lexeme === '=>') {
        advance($state);

        return new Ast\TypeConstrained([$first], parseType($state));
    }

    if (isAt($state, TokenKind::Op, 0, '->')) {
        advance($state);

        return new Ast\TypeArrow($first, parseType($state));
    }

    return $first;
}

/**
 * @return Ast\TypeNode
 */
function parseTypeNoConstraint(ParserState $state, bool $anyOperator = false): Ast\TypeNode
{
    if (isForallStart($state)) {
        return parseForall($state);
    }

    $first = parseTypeInfix($state, $anyOperator);
    attachDocInsideType($state, $first);

    if (isAt($state, TokenKind::Op, 0, '->')) {
        advance($state);

        return new Ast\TypeArrow($first, parseTypeNoConstraint($state));
    }

    return $first;
}

/**
 * Take a `-- ^` doc comment written inside a multi-line type, when the type continues.
 *
 * Argument documentation is written where the argument ends, which in a
 * signature is in front of the next arrow:
 *
 * > fromDyn :: Typeable a
 * >         => Dynamic      -- ^ the dynamically-typed object
 * >         -> a            -- ^ a default value
 *
 * The comment documents the argument, so it belongs to the type it follows and
 * not to the declaration: it is taken here when the type continues with `->` or
 * `=>`, which leaves the tree able to print it back where it was written. A
 * `-- ^` that ends the type (a record field, or the last argument of a
 * signature) is left for the declaration parser to attach.
 */
function attachDocInsideType(ParserState $state, Ast\TypeNode $previous): void
{
    $saved = $state->pos;
    $parts = [];
    while (isAt($state, TokenKind::DocTrailing) || isAt($state, TokenKind::DocBlock)) {
        $parts[] = advance($state)->lexeme;
    }

    $continues = isAt($state, TokenKind::Op)
        && (peek($state)->lexeme === '->' || peek($state)->lexeme === '=>');
    if ($parts === [] || ! $continues) {
        $state->pos = $saved;

        return;
    }

    $previous->doc = mergeDoc($previous->doc, \implode("\n", $parts));
}

/**
 * Infix type operators (`f :+: g`). Reserved ops (`->`, `=>`, `::`, …) are not
 * type operators.
 *
 * The type-level arithmetic keeps Haskell's fixities (`^` right-associative at
 * 8, `*` at 7, `+` and `-` at 6): their values are computed, so a left-to-right
 * parse of `2 + 3 * 4` would answer twenty rather than fourteen. Every other
 * operator keeps `infixl 9`, what GHC gives an operator with no fixity
 * declaration and what this parser has always done.
 *
 * @return Ast\TypeNode
 */
function parseTypeInfix(ParserState $state, bool $anyOperator = false, int $minPrecedence = 0): Ast\TypeNode
{
    $left = parseTypeAtom($state);

    while (
        isAt($state, TokenKind::Op)
        && canContinueTypeInfix(peek($state)->lexeme, $anyOperator)
    ) {
        $operator = promotedOperatorName(peek($state)->lexeme);
        [$precedence, $rightAssociative] = typeOperatorFixity($operator);
        if ($precedence < $minPrecedence) {
            break;
        }

        $opToken = advance($state);
        $right = parseTypeInfix($state, $anyOperator, $rightAssociative ? $precedence : $precedence + 1);
        $app = new Ast\TypeApp(new Ast\TypeCon($operator), [$left, $right]);
        $app->infixSpelling = true;
        $app->setLocation(
            $opToken->line,
            $opToken->col,
            $opToken->col + \max(0, \strlen($opToken->lexeme) - 1),
        );
        $left = $app;
    }

    return $left;
}

/**
 * Whether an operator token continues a type written infix.
 *
 * Constructor operators (`:+:`) and the compiler's type-level operators (`~`,
 * `&&`, `||`, `==`) always do. Inside parentheses every other operator does
 * too, except the ones that structure a type themselves (`->`, `=>`, `::`) or
 * separate declarations (`=`, `|`, `\\`, `@`, `.`): `(3 <=? 5)` is one applied
 * type, while in `data T = A Int | B` the `|` still ends the constructor.
 */
/**
 * Binding power and associativity of a type operator.
 *
 * Only the arithmetic names differ from the default: they are the ones whose
 * meaning depends on how a chain groups.
 *
 * @return array{0: int, 1: bool}
 */
/** `':<>:` names the family `:<>:`; an unquoted operator is itself. */
function promotedOperatorName(string $lexeme): string
{
    return \str_starts_with($lexeme, "'") ? \substr($lexeme, 1) : $lexeme;
}

function typeOperatorFixity(string $lexeme): array
{
    return match ($lexeme) {
        '^' => [8, true],
        '*' => [7, false],
        '+', '-' => [6, false],
        default => [9, false],
    };
}

function canContinueTypeInfix(string $lexeme, bool $anyOperator): bool
{
    if (\str_starts_with($lexeme, "'")) {
        return true;
    }

    if (isConstructorOperator($lexeme) || isTypeLevelOperator($lexeme)) {
        return true;
    }

    return $anyOperator
        && ! \in_array($lexeme, ['->', '=>', '::', '=', '|', '\\', '@', '.'], true);
}

/**
 * @return Ast\TypeNode
 */
function parseTypeAtom(ParserState $state): Ast\TypeNode
{
    // `!` marks a strict field in Haskell. Moggi's fields are already evaluated
    // strictly, so the annotation says nothing extra here: it is accepted and
    // ignored rather than rejected as a stray operator.
    while (isAt($state, TokenKind::Op, 0, '!')) {
        advance($state);
    }

    $headStart = peek($state);
    $head = parseTypeHead($state);

    $canApply = $head instanceof Ast\TypeCon
        || $head instanceof Ast\TypeQualified
        || $head instanceof Ast\TypeVar
        || $head instanceof Ast\TypePromoted
        || (
            $head instanceof Ast\TypeApp
            && $head->con instanceof Ast\TypeCon
            && isConstructorOperator($head->con->name)
        );
    if (! $canApply) {
        return $head;
    }

    $args = [];
    while (isTypeArgStart($state, $headStart->col)) {
        $args[] = parseTypeHead($state);
    }

    if (\count($args) === 0) {
        return $head;
    }

    if ($head instanceof Ast\TypeApp) {
        $app = new Ast\TypeApp($head->con, [...$head->args, ...$args]);
        $app->infixSpelling = $head->infixSpelling;
        if ($head->line !== 0) {
            $app->setLocation($head->line, $head->col, $head->endCol);
        }

        return $app;
    }

    $app = new Ast\TypeApp($head, $args);
    if ($head instanceof Ast\AstNode && $head->line !== 0) {
        $app->setLocation($head->line, $head->col, $head->endCol);
    }

    return $app;
}

function withTypeLocation(Ast\TypeNode $type, Token $token): Ast\TypeNode
{
    if ($type instanceof Ast\AstNode) {
        $type->setLocation($token->line, $token->col, $token->col + \max(0, \strlen($token->lexeme) - 1));
    }

    return $type;
}

/**
 * @return Ast\TypeNode
 */
function parseTypeHead(ParserState $state): Ast\TypeNode
{
    if (isAt($state, TokenKind::LBracket)) {
        advance($state);
        $inner = parseType($state);
        expect($state, TokenKind::RBracket);

        return new Ast\TypeApp(new Ast\TypeCon('List'), [$inner]);
    }

    if (isAt($state, TokenKind::PromotedCon)) {
        $token = advance($state);

        return withTypeLocation(new Ast\TypePromoted($token->lexeme), $token);
    }

    if (isAt($state, TokenKind::StringLit)) {
        $token = advance($state);
        $node = new Ast\TypeStringLit($token->lexeme);
        $node->setLocation(
            $token->line,
            $token->col,
            $token->col + \strlen($token->lexeme) + 1,
        );

        return $node;
    }

    if (isAt($state, TokenKind::CharLit)) {
        $token = advance($state);
        $node = new Ast\TypeCharLit((int) $token->lexeme);
        $node->setLocation($token->line, $token->col, $token->col + 2);

        return $node;
    }

    if (isAt($state, TokenKind::Op, 0, '-') && isAt($state, TokenKind::Integer, 1)) {
        $minus = advance($state);
        $int = advance($state);
        $node = new Ast\TypeNatLit($int->lexeme, true);
        $node->setLocation(
            $minus->line,
            $minus->col,
            $int->col + \max(0, \strlen($int->lexeme) - 1),
        );

        return $node;
    }

    if (isAt($state, TokenKind::Integer)) {
        $token = advance($state);
        $node = new Ast\TypeNatLit($token->lexeme, false);
        $node->setLocation(
            $token->line,
            $token->col,
            $token->col + \max(0, \strlen($token->lexeme) - 1),
        );

        return $node;
    }

    if (isAt($state, TokenKind::VarId) || isAt($state, TokenKind::ConId)) {
        $token = advance($state);
        if (isAt($state, TokenKind::Op, 0, '.') && isAt($state, TokenKind::ConId, 1)) {
            advance($state);
            $name = expect($state, TokenKind::ConId)->lexeme;

            return withTypeLocation(new Ast\TypeQualified($token->lexeme, $name), $token);
        }

        return withTypeLocation(
            $token->kind === TokenKind::VarId
                ? new Ast\TypeVar($token->lexeme)
                : new Ast\TypeCon($token->lexeme),
            $token,
        );
    }

    if (isAt($state, TokenKind::LParen)) {
        advance($state);
        if (isAt($state, TokenKind::RParen)) {
            advance($state);

            return new Ast\TypeUnit();
        }

        if (isAt($state, TokenKind::Op, 0, '->') && isAt($state, TokenKind::RParen, 1)) {
            $opToken = advance($state);
            expect($state, TokenKind::RParen);

            return withTypeLocation(new Ast\TypeCon('->'), $opToken);
        }

        if (
            isAt($state, TokenKind::Op)
            && isConstructorOperator(peek($state)->lexeme)
            && isAt($state, TokenKind::RParen, 1)
        ) {
            $opToken = advance($state);
            expect($state, TokenKind::RParen);

            return withTypeLocation(new Ast\TypeCon($opToken->lexeme), $opToken);
        }

        if (isAt($state, TokenKind::VarId) && isAt($state, TokenKind::Op, 1, '::')) {
            $name = expect($state, TokenKind::VarId)->lexeme;
            expectOp($state, '::');
            $kind = parseKind($state);
            expect($state, TokenKind::RParen);

            return new Ast\TypeKindAnnot($name, $kind);
        }

        $saved = $state->pos;
        $first = parseTypeNoConstraint($state, true);
        if (isAt($state, TokenKind::Comma)) {
            $elements = [$first];
            while (isAt($state, TokenKind::Comma)) {
                advance($state);
                $elements[] = parseTypeNoConstraint($state, true);
            }
            expect($state, TokenKind::RParen);

            if (isAt($state, TokenKind::Op) && peek($state)->lexeme === '=>') {
                advance($state);

                return new Ast\TypeConstrained($elements, parseType($state));
            }

            $tuple = new Ast\TypeApp(new Ast\TypeCon('Tuple' . \count($elements)), $elements);
            $tuple->tupleSugar = true;

            return $tuple;
        }

        if (isAt($state, TokenKind::RParen)) {
            advance($state);

            return $first;
        }

        $state->pos = $saved;
        $type = parseType($state);
        expect($state, TokenKind::RParen);

        return $type;
    }

    throw unexpected($state, 'type');
}

function isTypeArgStart(ParserState $state, ?int $headCol = null): bool
{
    // A type application may continue on the next line when the argument is
    // indented past the head, as layout lets it in Haskell:
    //
    // > TypeError
    // >   (msg)
    //
    // An argument at or left of the head starts nothing: at top level that is
    // the next declaration, and inside a `where` block it is a sibling item.
    if ($headCol !== null && peek($state)->col <= $headCol
        && $state->pos > 0 && $state->tokens[$state->pos - 1]->line !== peek($state)->line
    ) {
        return false;
    }

    if (isAt($state, TokenKind::Op, 0, '->')) {
        return false;
    }

    $kind = peek($state)->kind;

    if ($kind === TokenKind::ConId
        || $kind === TokenKind::PromotedCon
        || $kind === TokenKind::StringLit
        || $kind === TokenKind::CharLit
        || $kind === TokenKind::Integer
        || $kind === TokenKind::LParen
        || $kind === TokenKind::LBracket
    ) {
        return true;
    }

    // A negative literal is not an argument start: `-` is a type-level operator,
    // so `Div8 (n - 8)` is a subtraction and `n - 8` at type-argument position
    // has to mean the same thing. Haskell's rule is the same one — a negative
    // literal used as an argument is parenthesised, `Proxy (-1)` — and the
    // parenthesised form still parses, through {@see parseTypeHead}.
    if ($kind === TokenKind::VarId) {
        if (isAt($state, TokenKind::Op, 1, '::')) {
            return false;
        }

        if (isForallStart($state)) {
            return false;
        }

        if (looksLikeSameLineFunctionDecl($state)
            || looksLikeInfixFunctionDecl($state)
            || looksLikeBacktickFunctionDecl($state)) {
            return false;
        }

        return true;
    }

    return false;
}

/** Is the next token the `forall` of an explicit quantifier in type syntax? */
function isForallStart(ParserState $state): bool
{
    return isAt($state, TokenKind::VarId) && peek($state)->lexeme === 'forall';
}

/**
 * `forall a b. body`, `forall (a :: k). body`.
 *
 * `forall` is not a keyword: it is a `VarId` that starts a quantifier only here,
 * in type syntax, so a program may still name a value `forall`. The binder
 * list is non-empty and each binder is either a bare variable
 * or a kind-annotated one in parentheses; a single `.` ends the list.
 */
function parseForall(ParserState $state): Ast\TypeNode
{
    $head = parseForallHead($state);
    $node = new Ast\TypeForall($head['binders'], $head['kinds'], parseType($state));

    return withTypeLocation($node, $head['token']);
}

/**
 * The binder half of a `forall`, up to and including its `.`.
 *
 * Separate from {@see parseForall} because a GADT constructor's signature may
 * write a record field block between the quantifier and the result type
 * (`C :: forall a. { get :: a } -> T a`), where the body is not something the
 * ordinary type grammar can parse.
 *
 * @return array{binders: list<string>, kinds: list<?Ast\KindNode>, token: Token}
 */
function parseForallHead(ParserState $state): array
{
    $forallToken = advance($state);
    $binders = [];
    $kinds = [];

    while (true) {
        if (isAt($state, TokenKind::VarId)) {
            $binder = advance($state);
            $binders[] = $binder->lexeme;
            $kinds[] = null;

            continue;
        }

        if (
            isAt($state, TokenKind::LParen)
            && isAt($state, TokenKind::VarId, 1)
            && isAt($state, TokenKind::Op, 2, '::')
        ) {
            advance($state);
            $binder = expect($state, TokenKind::VarId);
            expectOp($state, '::');
            $kind = parseKind($state);
            expect($state, TokenKind::RParen);
            $binders[] = $binder->lexeme;
            $kinds[] = $kind;

            continue;
        }

        break;
    }

    if ($binders === []) {
        throw parseError($state, '`forall` needs at least one type variable: write `forall a. …`');
    }

    $seen = [];
    foreach ($binders as $binder) {
        if (isset($seen[$binder])) {
            throw parseError($state, "`forall` binds `{$binder}` twice; a binder may appear once");
        }
        $seen[$binder] = true;
    }

    if (! isAt($state, TokenKind::Op) || peek($state)->lexeme !== '.') {
        throw parseError($state, 'expected `.` after a `forall` binder list: write `forall a. …`');
    }
    advance($state);

    return ['binders' => $binders, 'kinds' => $kinds, 'token' => $forallToken];
}
