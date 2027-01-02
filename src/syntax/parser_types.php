<?php declare(strict_types=1);

namespace Moggi\Syntax\Parser;

use Moggi\Syntax\Lexer\TokenKind;

use function Moggi\Errors\formatDiagnostic;

/**
 * Lexer token. Replaces the previous `['kind'=>TokenKind,'lexeme'=>…,'line'=>…,'col'=>…]` arrays.
 *
 * `TokenKind` stays in `syntax/lexer.php`; this file only defines the token wrapper.
 */
final class Token
{
    public function __construct(
        public readonly TokenKind $kind,
        public readonly string $lexeme,
        public readonly int $line,
        public readonly int $col,
        public readonly ?int $endCol = null,
        /** Marker for the `__section` token an operator section inserts. */
        public readonly bool $syntheticSection = false,
    ) {
    }
}

/**
 * Mutable parser cursor threaded through the syntax parsers.
 *
 * Ephemeral flags (case/do/guard boundaries, backend map) live on the same
 * object so they share the handle without `&$state` array mutation.
 */
final class ParserState
{
    /**
     * @param list<Token> $tokens
     * @param array<string, array{assoc: string, prec: int}> $fixity
     * @param array<string, mixed> $backendMap
     */
    public function __construct(
        public array $tokens,
        public int $pos = 0,
        public array $fixity = [],
        public string $source = '',
        public string $filename = '',
        public array $backendMap = [],
        public bool $stopBeforeGuardClause = false,
        public ?int $guardRhsLine = null,
        public bool $parsingCaseScrutinee = false,
        public bool $inDoBlock = false,
        public ?int $doBlockCol = null,
        public ?int $doExprStartLine = null,
        public bool $inCaseAltPattern = false,
        /**
         * A guard expression is an expression, so a declaration can never begin
         * inside it. Without this, `| positive n = "yes"` reads `n` as the start
         * of a top-level `n = …` and ends the guard's application early.
         */
        public bool $parsingGuardExpr = false,
        public bool $stopBeforeCaseAlt = false,
        public ?int $caseAltBodyLine = null,
        public ?int $caseAltCol = null,
        public ?int $stopApplyAtLine = null,
        /**
         * Column of the `let`/`where` block being parsed, when one is open.
         * A token that starts a line at or left of that column starts the next
         * binding, so it may not be read as another argument of this one:
         * `c = 1` followed by `(a, b) = …` is two bindings, not `1 (a, b)`.
         */
        public ?int $applyStopCol = null,
        /**
         * Column of the first token of the top-level item being parsed (0 when
         * no item is open, e.g. header-only parses). Offside-continuation
         * keywords (`in`, `where`) may never be dedented to this column: doing
         * so ends the declaration instead of continuing it.
         */
        public int $declCol = 0,
        /**
         * Declarations the parser produced in addition to the one it returned.
         * A signature that names several functions (`a, b :: T`) stands for one
         * signature per name; the module loop drains this list before the item
         * it got back, so the names keep the order they were written in.
         *
         * @var list<\Moggi\Syntax\Ast\AstNode>
         */
        public array $pendingDecls = [],
        /**
         * How many nested expression positions (lambda body, `if` branch, do
         * statement, tuple or list element, record field…) enclose the parser.
         * Only the declaration's own right-hand side may carry a `where`, so a
         * non-zero depth stops a nested expression from swallowing the clause.
         */
        public int $exprDepth = 0,
    ) {
    }

    /**
     * Bracket depth before each token, built on first use and cached for the
     * token list. A declaration can never begin inside brackets, so the
     * declaration heuristics read this to reject shapes that only look like a
     * declaration from inside an expression — a list comprehension's
     * `[head ys | ys <- xss]` has the same `name arg… |` prefix as a guarded
     * clause `head ys | ys > 0 = …`.
     *
     * @var list<int>|null
     */
    public ?array $bracketDepthBefore = null;

    /**
     * Pattern synonyms by name, with their formal parameters and matcher.
     *
     * A use expands to the matcher as it is read, so the table must already
     * hold every synonym of the module: {@see parse()} parses a second time,
     * seeded with the table the first pass collected, when a module declares
     * any.
     *
     * @var array<string, array{params: list<string>, matcher: \Moggi\Syntax\Ast\AstNode}>
     */
    public array $patternSynonyms = [];
}

final class ParseError extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $filename,
        public readonly string $source,
        private int $errorLine,
        private int $errorCol,
        private int $errorEndCol = 0,
        public readonly string $diagnosticCode = 'parse',
    ) {
        parent::__construct($message);
    }

    public function display(): string
    {
        return formatDiagnostic(
            $this->filename,
            'parse error',
            $this->getMessage(),
            $this->source,
            $this->errorLine,
            $this->errorCol,
            $this->errorEndCol,
        );
    }

    public function line(): int
    {
        return $this->errorLine;
    }

    public function col(): int
    {
        return $this->errorCol;
    }

    public function endCol(): int
    {
        return $this->errorEndCol;
    }
}
