<?php declare(strict_types=1);

namespace Moggi\Syntax\Lexer;

use Moggi\Syntax\Parser\Token;

use function Moggi\Errors\formatDiagnostic;

final class LexError extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $filename,
        public readonly string $source,
        private int $errorLine,
        private int $errorCol,
        private int $errorEndCol = 0,
        public readonly string $diagnosticCode = 'lex',
    ) {
        parent::__construct($message);
    }

    public function display(): string
    {
        return formatDiagnostic(
            $this->filename,
            'lex error',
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

enum TokenKind: string
{
    case Integer = 'integer';
    case Float = 'float';
    case StringLit = 'string';
    case CharLit = 'char';

    /** `'Red` — a promoted data constructor used as a type (DataKinds). Lexeme excludes the leading tick. */
    case PromotedCon = 'promoted_con';

    case VarId = 'varid';
    case ConId = 'conid';
    case KwData = 'kw_data';
    case KwNewtype = 'kw_newtype';
    case KwType = 'kw_type';
    case KwPattern = 'kw_pattern';
    case KwModule = 'kw_module';
    case KwPub = 'kw_pub';
    case KwAbstract = 'kw_abstract';
    case KwImport = 'kw_import';
    case KwQualified = 'kw_qualified';
    case KwHiding = 'kw_hiding';
    case KwAs = 'kw_as';
    case KwInfix = 'kw_infix';
    case KwInfixl = 'kw_infixl';
    case KwInfixr = 'kw_infixr';
    case KwLet = 'kw_let';
    case KwIn = 'kw_in';
    case KwWhere = 'kw_where';
    case KwCase = 'kw_case';
    case KwOf = 'kw_of';
    case KwIf = 'kw_if';
    case KwThen = 'kw_then';
    case KwElse = 'kw_else';
    case KwDo = 'kw_do';
    case KwClass = 'kw_class';
    case KwInstance = 'kw_instance';
    case KwDeriving = 'kw_deriving';
    case KwForeign = 'kw_foreign';
    case Backslash = 'backslash';
    case Backtick = 'backtick';
    case LParen = 'lparen';
    case RParen = 'rparen';
    case LBracket = 'lbracket';
    case RBracket = 'rbracket';
    case LBrace = 'lbrace';
    case RBrace = 'rbrace';
    case Comma = 'comma';
    case Semicolon = 'semicolon';
    case Pipe = 'pipe';
    case Op = 'op';

    /** Body of `{-# … #-}` (trimmed, without delimiters). */
    case Pragma = 'pragma';

    /** Doc comment `-- |` (may include continuation lines). */
    case DocComment = 'doc_comment';

    /** Export-list section heading `-- *`. */
    case DocSection = 'doc_section';

    /** End-of-line `-- ^` documentation. */
    case DocTrailing = 'doc_trailing';

    /** Block documentation `{-| … -}` or `{-^ … -}`. */
    case DocBlock = 'doc_block';

    case Eof = 'eof';
}

require_once __DIR__ . '/parser_types.php';

function isSmall(string $c): bool
{
    return ($c >= 'a' && $c <= 'z') || $c === '_';
}

function isLarge(string $c): bool
{
    return $c >= 'A' && $c <= 'Z';
}

function isDigit(string $c): bool
{
    return $c >= '0' && $c <= '9';
}

function isLetter(string $c): bool
{
    return isSmall($c) || isLarge($c);
}

function isIdCont(string $c): bool
{
    return isLetter($c) || isDigit($c) || $c === '\'';
}

/**
 * Printable label for the character that starts at byte `$i`.
 *
 * The lexer walks bytes, so a non-ASCII mistake would otherwise be reported as
 * `json_encode` of one continuation byte — which is not valid UTF-8, and prints
 * as nothing at all.
 */
function charLabel(string $source, int $i): string
{
    if (\preg_match('/^./us', \substr($source, $i, 4), $m) === 1) {
        return \json_encode($m[0], JSON_UNESCAPED_UNICODE);
    }

    return \sprintf('"\\x%02X"', \ord($source[$i]));
}

function isSymbol(string $c): bool
{
    return \str_contains('!#$%&*+./<=>?@\\^|-~:', $c);
}

/** @return array{kind: TokenKind, lexeme: string} */
function keyword(string $lexeme): array
{
    return match ($lexeme) {
        'data' => ['kind' => TokenKind::KwData, 'lexeme' => $lexeme],
        'newtype' => ['kind' => TokenKind::KwNewtype, 'lexeme' => $lexeme],
        'type' => ['kind' => TokenKind::KwType, 'lexeme' => $lexeme],
        'pattern' => ['kind' => TokenKind::KwPattern, 'lexeme' => $lexeme],
        'module' => ['kind' => TokenKind::KwModule, 'lexeme' => $lexeme],
        'pub' => ['kind' => TokenKind::KwPub, 'lexeme' => $lexeme],
        'abstract' => ['kind' => TokenKind::KwAbstract, 'lexeme' => $lexeme],
        'import' => ['kind' => TokenKind::KwImport, 'lexeme' => $lexeme],
        'qualified' => ['kind' => TokenKind::KwQualified, 'lexeme' => $lexeme],
        'hiding' => ['kind' => TokenKind::KwHiding, 'lexeme' => $lexeme],
        'infix' => ['kind' => TokenKind::KwInfix, 'lexeme' => $lexeme],
        'infixl' => ['kind' => TokenKind::KwInfixl, 'lexeme' => $lexeme],
        'infixr' => ['kind' => TokenKind::KwInfixr, 'lexeme' => $lexeme],
        'let' => ['kind' => TokenKind::KwLet, 'lexeme' => $lexeme],
        'in' => ['kind' => TokenKind::KwIn, 'lexeme' => $lexeme],
        'where' => ['kind' => TokenKind::KwWhere, 'lexeme' => $lexeme],
        'case' => ['kind' => TokenKind::KwCase, 'lexeme' => $lexeme],
        'of' => ['kind' => TokenKind::KwOf, 'lexeme' => $lexeme],
        'if' => ['kind' => TokenKind::KwIf, 'lexeme' => $lexeme],
        'then' => ['kind' => TokenKind::KwThen, 'lexeme' => $lexeme],
        'else' => ['kind' => TokenKind::KwElse, 'lexeme' => $lexeme],
        'do' => ['kind' => TokenKind::KwDo, 'lexeme' => $lexeme],
        'class' => ['kind' => TokenKind::KwClass, 'lexeme' => $lexeme],
        'instance' => ['kind' => TokenKind::KwInstance, 'lexeme' => $lexeme],
        'deriving' => ['kind' => TokenKind::KwDeriving, 'lexeme' => $lexeme],
        'foreign' => ['kind' => TokenKind::KwForeign, 'lexeme' => $lexeme],
        default => ['kind' => TokenKind::VarId, 'lexeme' => $lexeme],
    };
}

function lexError(string $message, string $source, string $filename, int $line, int $col, int $endCol = 0): LexError
{
    return new LexError($message, $filename, $source, $line, $col, $endCol);
}

/**
 * A Unicode scalar value is any code point in 0..0x10FFFF except the
 * surrogate range U+D800..U+DFFF (those only exist as UTF-16 surrogate
 * halves and can never stand on their own as a real character).
 */
function isUnicodeScalar(int $cp): bool
{
    return $cp >= 0 && $cp <= 0x10FFFF && ! ($cp >= 0xD800 && $cp <= 0xDFFF);
}

/**
 * Decodes a single UTF-8 sequence starting at $source[$i], advancing $i past
 * it, and returns the decoded scalar value. Callers are expected to only use
 * this on source that already passed the whole-source UTF-8 validity check
 * in lex(), so malformed sequences are not expected here; the error branches
 * exist purely as a defensive fallback.
 *
 * @param-out int $i
 */
function utf8DecodeScalar(string $source, int &$i, int $len): int
{
    $byte = \ord($source[$i]);

    if ($byte < 0x80) {
        ++$i;

        return $byte;
    }

    if (($byte & 0xE0) === 0xC0) {
        $extra = 1;
        $cp = $byte & 0x1F;
    } elseif (($byte & 0xF0) === 0xE0) {
        $extra = 2;
        $cp = $byte & 0x0F;
    } elseif (($byte & 0xF8) === 0xF0) {
        $extra = 3;
        $cp = $byte & 0x07;
    } else {
        throw new \RuntimeException('invalid UTF-8 lead byte');
    }

    if ($i + $extra >= $len) {
        throw new \RuntimeException('truncated UTF-8 sequence');
    }

    for ($k = 1; $k <= $extra; ++$k) {
        $cont = \ord($source[$i + $k]);
        if (($cont & 0xC0) !== 0x80) {
            throw new \RuntimeException('invalid UTF-8 continuation byte');
        }
        $cp = ($cp << 6) | ($cont & 0x3F);
    }

    $i += $extra + 1;

    return $cp;
}

/**
 * Parses a `\xHH` or `\u{HEX}` numeric escape. On entry $source[$i] must be
 * the backslash and $source[$i + 1] must be 'x' or 'u'; advances $i and $col
 * past the whole escape sequence and returns the decoded scalar value.
 *
 * @param-out int $i
 * @param-out int $col
 */
function lexNumericEscape(
    string $source,
    int &$i,
    int &$col,
    int $len,
    int $line,
    string $filename,
): int {
    $startCol = $col;
    $kind = $source[$i + 1];
    $i += 2;
    $col += 2;

    if ($kind === 'x') {
        // Greedy, like GHC: `\x` takes one or more hex digits, so `\x0300`
        // is U+0300 and `\x41` is `A`.
        $digits = '';
        while ($i < $len && \ctype_xdigit($source[$i])) {
            $digits .= $source[$i];
            ++$i;
            ++$col;
        }
        if ($digits === '') {
            throw lexError('invalid \\x escape: expected at least one hex digit', $source, $filename, $line, $startCol, $col);
        }
        $cp = \strlen($digits) > 6 ? 0x110000 : (int) \hexdec($digits);
    } else {
        if ($i >= $len || $source[$i] !== '{') {
            throw lexError('invalid \\u escape: expected { after \\u', $source, $filename, $line, $startCol, $col);
        }
        ++$i;
        ++$col;

        $digits = '';
        while ($i < $len && $source[$i] !== '}') {
            if (! \ctype_xdigit($source[$i])) {
                throw lexError('invalid \\u escape: expected hex digits inside { }', $source, $filename, $line, $startCol, $col);
            }
            $digits .= $source[$i];
            ++$i;
            ++$col;
        }

        if ($i >= $len) {
            throw lexError('invalid \\u escape: unterminated, expected }', $source, $filename, $line, $startCol, $col);
        }

        if ($digits === '') {
            throw lexError('invalid \\u escape: expected at least one hex digit inside { }', $source, $filename, $line, $startCol, $col);
        }

        ++$i;
        ++$col;

        $cp = \strlen($digits) > 6 ? 0x110000 : (int) \hexdec($digits);
    }

    if (! isUnicodeScalar($cp)) {
        throw lexError(
            \sprintf('invalid Unicode scalar value in numeric escape (U+%X is out of range or a surrogate)', $cp),
            $source,
            $filename,
            $line,
            $startCol,
            $col,
        );
    }

    return $cp;
}

/**
 * The named escapes of the Haskell report: the single-letter ones (`\a`, `\b`,
 * `\f`, `\v`, plus `\n` `\r` `\t` `\\` `\'` `\"`) and the ASCII mnemonics
 * (`\NUL`, `\SOH` … `\US`, `\SP`, `\DEL`).
 *
 * Returns the scalar and the number of source characters the escape spans
 * (backslash included), or null when `$source[$i]` starts no known escape.
 * Mnemonics are matched longest first, so `\SOH` wins over `\SO`.
 *
 * @return array{int, int}|null
 */
function lexNamedEscape(string $source, int $i): ?array
{
    static $names = null;
    if ($names === null) {
        $names = [
            'NUL' => 0, 'SOH' => 1, 'STX' => 2, 'ETX' => 3, 'EOT' => 4,
            'ENQ' => 5, 'ACK' => 6, 'BEL' => 7, 'BS' => 8, 'HT' => 9,
            'LF' => 10, 'VT' => 11, 'FF' => 12, 'CR' => 13, 'SO' => 14,
            'SI' => 15, 'DLE' => 16, 'DC1' => 17, 'DC2' => 18, 'DC3' => 19,
            'DC4' => 20, 'NAK' => 21, 'SYN' => 22, 'ETB' => 23, 'CAN' => 24,
            'EM' => 25, 'SUB' => 26, 'ESC' => 27, 'FS' => 28, 'GS' => 29,
            'RS' => 30, 'US' => 31, 'SP' => 32, 'DEL' => 127,
        ];
        \uksort($names, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
    }

    static $single = [
        'a' => 7, 'b' => 8, 'f' => 12, 'n' => 10, 'r' => 13, 't' => 9, 'v' => 11,
        '\\' => 92, '\'' => 39, '"' => 34,
    ];

    $next = $source[$i + 1] ?? '';
    if ($next === '') {
        return null;
    }
    if (isset($single[$next])) {
        return [$single[$next], 2];
    }
    foreach ($names as $name => $cp) {
        if (\substr_compare($source, $name, $i + 1, \strlen($name)) === 0) {
            return [$cp, \strlen($name) + 1];
        }
    }

    return null;
}

/**
 * `\<digits>`: a decimal code point, as Haskell writes `'\0'` and `'\127'`.
 */
function lexDecimalEscape(
    string $source,
    int &$i,
    int &$col,
    int $len,
    int $line,
    string $filename,
): int {
    $startCol = $col;
    $digits = '';

    for ($k = 0; $k < 7; ++$k) {
        if ($i >= $len || ! isDigit($source[$i])) {
            break;
        }
        $digits .= $source[$i];
        ++$i;
        ++$col;
    }

    $cp = \strlen($digits) > 6 ? 0x110000 : (int) $digits;

    if (! isUnicodeScalar($cp)) {
        throw lexError(
            \sprintf('invalid Unicode scalar value in numeric escape (U+%X is out of range or a surrogate)', $cp),
            $source,
            $filename,
            $line,
            $startCol,
            $col,
        );
    }

    return $cp;
}

/**
 * Lex `{-# … #-}` into a Pragma token whose lexeme is the trimmed body.
 *
 * @param-out int $i
 * @param-out int $line
 * @param-out int $col
 */
function lexPragma(
    string $source,
    int $len,
    int &$i,
    int &$line,
    int &$col,
    string $filename,
): Token {
    $startLine = $line;
    $startCol = $col;
    $i += 3;
    $col += 3;
    $bodyStart = $i;

    while ($i < $len) {
        if ($source[$i] === "\n") {
            ++$i;
            ++$line;
            $col = 1;

            continue;
        }

        if ($source[$i] === '#'
            && $i + 2 < $len
            && $source[$i + 1] === '-'
            && $source[$i + 2] === '}'
        ) {
            $body = \trim(\str_replace("\r\n", "\n", \substr($source, $bodyStart, $i - $bodyStart)));
            $i += 3;
            $col += 3;

            return new Token(TokenKind::Pragma, $body, $startLine, $startCol);
        }

        ++$i;
        ++$col;
    }

    throw lexError('unterminated pragma', $source, $filename, $startLine, $startCol);
}

/**
 * @param-out int $i
 * @param-out int $line
 * @param-out int $col
 */
function lexDocCommentLine(
    string $source,
    int $len,
    int &$i,
    int &$line,
    int &$col,
    int $startLine,
    int $startCol,
    TokenKind $kind,
): Token {
    $i += 4;
    $col += 4;
    $text = '';
    while ($i < $len && $source[$i] !== "\n") {
        $text .= $source[$i];
        ++$i;
        ++$col;
    }
    $text = \trim($text);
    // The first line has been read, even when it carried no text: a bare `-- |`
    // is a line of its own, and every continuation line after it starts a new one.
    $firstLineRead = true;

    if ($kind === TokenKind::DocComment || $kind === TokenKind::DocTrailing) {
        while ($i < $len && $source[$i] === "\n") {
            ++$i;
            ++$line;
            $col = 1;
            $nextStart = $i;
            if ($nextStart >= $len || $source[$nextStart] === "\n") {
                break;
            }
            $lineEnd = \strpos($source, "\n", $nextStart);
            $lineText = $lineEnd === false
                ? \substr($source, $nextStart)
                : \substr($source, $nextStart, $lineEnd - $nextStart);
            $lineText = \rtrim($lineText, "\r");

            // A new `-- |`, `-- ^` or `-- *` line opens another block, so it ends this one:
            // absorbing it would glue two docs together and print the second marker as text.
            $pattern = $kind === TokenKind::DocTrailing
                ? '/^[ \t]*--(?: \^)?(?!-|\|| [|^])(?: (.*))?$/'
                : '/^[ \t]*--(?!-|\|| [|^])(?: (.*))?$/';
            if (! \preg_match($pattern, $lineText, $m)) {
                break;
            }

            $contLine = $m[1] ?? '';
            $text .= ($firstLineRead ? "\n" : '') . $contLine;
            $firstLineRead = true;

            $i = $lineEnd === false ? $len : $lineEnd;
        }
    }

    return new Token($kind, $text, $startLine, $startCol);
}

/**
 * @param-out int $i
 * @param-out int $line
 * @param-out int $col
 */
function lexDocCommentBlock(
    string $source,
    int $len,
    int &$i,
    int &$line,
    int &$col,
    int $startLine,
    int $startCol,
    string $filename = '',
): Token {
    $i += 3;
    $col += 3;
    $text = '';
    $closed = false;
    while ($i < $len) {
        if ($source[$i] === '-' && $i + 1 < $len && $source[$i + 1] === '}') {
            $i += 2;
            $col += 2;
            $closed = true;

            break;
        }
        if ($source[$i] === "\n") {
            $text .= "\n";
            ++$i;
            ++$line;
            $col = 1;

            continue;
        }
        $text .= $source[$i];
        ++$i;
        ++$col;
    }

    if (! $closed) {
        throw lexError('unterminated documentation block', $source, $filename, $startLine, $startCol);
    }

    return new Token(TokenKind::DocBlock, \trim(\str_replace("\r\n", "\n", $text)), $startLine, $startCol);
}

/**
 * @param-out int $i
 * @param-out int $line
 * @param-out int $col
 */
function skipBlockComment(
    string $source,
    int $len,
    int &$i,
    int &$line,
    int &$col,
    int $startLine,
    int $startCol,
    string $filename,
): void {
    $i += 2;
    $col += 2;
    $depth = 1;

    while ($i < $len && $depth > 0) {
        $c = $source[$i];

        if ($c === "\n") {
            ++$i;
            ++$line;
            $col = 1;

            continue;
        }

        if ($c === '{' && $i + 1 < $len && $source[$i + 1] === '-') {
            $i += 2;
            $col += 2;
            ++$depth;

            continue;
        }

        if ($c === '-' && $i + 1 < $len && $source[$i + 1] === '}') {
            $i += 2;
            $col += 2;
            --$depth;

            continue;
        }

        ++$i;
        ++$col;
    }

    if ($depth > 0) {
        throw lexError('unterminated block comment', $source, $filename, $startLine, $startCol, $startCol + 1);
    }
}

/**
 * Drop the `-- *` tokens that head nothing.
 *
 * `-- *` heads a section of an export list (`docs/language.md`); anywhere else it
 * is an ordinary comment, exactly like a `--` line. The lexer cannot know where
 * the export list is while it scans, but the token stream does: it is the
 * parenthesized list after `module`. A section token outside that span is
 * dropped rather than left for the grammar, which has nowhere to put one — it
 * reported `expected keyword 'in', found export section heading` inside a `let`,
 * `expected expression, found end of file` at the end of a module, and the
 * formatter then had no comment text to print it from.
 *
 * @param list<Token> $tokens
 * @return list<Token>
 */
function dropSectionsOutsideExportList(array $tokens): array
{
    [$open, $close] = exportListSpan($tokens);

    $kept = [];
    foreach ($tokens as $index => $token) {
        $inExportList = $open !== null && $index >= $open && $index <= $close;
        if ($token->kind === TokenKind::DocSection && ! $inExportList) {
            continue;
        }
        $kept[] = $token;
    }

    return $kept;
}

/**
 * The indices of the `(` and `)` that hold a module's export list, or `[null,
 * null]` for a module with none.
 *
 * @param list<Token> $tokens
 * @return array{0: ?int, 1: ?int}
 */
function exportListSpan(array $tokens): array
{
    $docKinds = [
        TokenKind::Pragma,
        TokenKind::DocComment,
        TokenKind::DocSection,
        TokenKind::DocTrailing,
        TokenKind::DocBlock,
    ];

    $count = \count($tokens);
    $i = 0;
    while ($i < $count && \in_array($tokens[$i]->kind, $docKinds, true)) {
        ++$i;
    }

    if ($i >= $count || $tokens[$i]->kind !== TokenKind::KwModule) {
        return [null, null];
    }

    for (++$i; $i < $count; ++$i) {
        $kind = $tokens[$i]->kind;
        if ($kind === TokenKind::KwWhere || $kind === TokenKind::Eof) {
            return [null, null];
        }

        if ($kind !== TokenKind::LParen) {
            continue;
        }

        $depth = 0;
        for ($j = $i; $j < $count; ++$j) {
            if ($tokens[$j]->kind === TokenKind::LParen) {
                ++$depth;
            } elseif ($tokens[$j]->kind === TokenKind::RParen) {
                --$depth;
                if ($depth === 0) {
                    return [$i, $j];
                }
            }
        }

        return [null, null];
    }

    return [null, null];
}

/** @return list<Token> */
function lex(string $source, string $filename = ''): array
{
    if (! \mb_check_encoding($source, 'UTF-8')) {
        throw lexError('invalid UTF-8 in source', $source, $filename, 1, 1);
    }

    $tokens = [];
    $len = \strlen($source);
    $i = 0;
    $line = 1;
    $col = 1;

    while ($i < $len) {
        $c = $source[$i];

        if ($c === ' ' || $c === "\t" || $c === "\r") {
            ++$i;
            ++$col;

            continue;
        }

        if ($c === "\n") {
            ++$i;
            ++$line;
            $col = 1;

            continue;
        }

        if ($c === '-' && $i + 1 < $len && $source[$i + 1] === '-') {
            $third = $i + 2 < $len ? $source[$i + 2] : '';
            if ($third !== '>') {
                $startLine = $line;
                $startCol = $col;
                if ($i + 3 < $len && $source[$i + 2] === ' ' && $source[$i + 3] === '|') {
                    $tokens[] = lexDocCommentLine(
                        $source,
                        $len,
                        $i,
                        $line,
                        $col,
                        $startLine,
                        $startCol,
                        TokenKind::DocComment,
                    );

                    continue;
                }
                if ($i + 3 < $len && $source[$i + 2] === ' ' && $source[$i + 3] === '*') {
                    $tokens[] = lexDocCommentLine(
                        $source,
                        $len,
                        $i,
                        $line,
                        $col,
                        $startLine,
                        $startCol,
                        TokenKind::DocSection,
                    );

                    continue;
                }
                if ($i + 3 < $len && $source[$i + 2] === ' ' && $source[$i + 3] === '^') {
                    $tokens[] = lexDocCommentLine(
                        $source,
                        $len,
                        $i,
                        $line,
                        $col,
                        $startLine,
                        $startCol,
                        TokenKind::DocTrailing,
                    );

                    continue;
                }
                while ($i < $len && $source[$i] !== "\n") {
                    ++$i;
                }

                continue;
            }
        }

        if ($c === '{' && $i + 1 < $len && $source[$i + 1] === '-') {
            if ($i + 2 < $len && $source[$i + 2] === '#') {
                $tokens[] = lexPragma($source, $len, $i, $line, $col, $filename);

                continue;
            }

            if ($i + 2 < $len && ($source[$i + 2] === '|' || $source[$i + 2] === '^')) {
                $tokens[] = lexDocCommentBlock($source, $len, $i, $line, $col, $line, $col, $filename);

                continue;
            }

            skipBlockComment($source, $len, $i, $line, $col, $line, $col, $filename);

            continue;
        }

        $startLine = $line;
        $startCol = $col;

        if (isDigit($c)) {
            // `0x1F`, `0o17`, `0b101` — a radix prefix reads the digits that
            // follow in that base. The token then carries the decimal spelling,
            // so every later stage sees one spelling of an integer literal.
            if ($c === '0' && $i + 1 < $len) {
                $base = match (\strtolower($source[$i + 1])) {
                    'x' => 16,
                    'o' => 8,
                    'b' => 2,
                    default => 0,
                };
                if ($base !== 0) {
                    $isRadixDigit = static fn (string $ch): bool => match ($base) {
                        16 => \ctype_xdigit($ch),
                        8 => $ch >= '0' && $ch <= '7',
                        default => $ch === '0' || $ch === '1',
                    };
                    $end = $i + 2;
                    $digits = '';
                    while ($end < $len && $isRadixDigit($source[$end])) {
                        $digits .= $source[$end];
                        ++$end;
                    }
                    if ($digits !== '') {
                        $value = 0;
                        foreach (\str_split($digits) as $digit) {
                            $value = $value * $base + (int) \hexdec($digit);
                        }
                        $col += $end - $i;
                        $i = $end;
                        $tokens[] = new Token(TokenKind::Integer, (string) $value, $startLine, $startCol);

                        continue;
                    }
                }
            }

            $start = $i;
            while ($i < $len && isDigit($source[$i])) {
                ++$i;
                ++$col;
            }
            $isFloat = false;
            if ($i < $len && $source[$i] === '.' && $i + 1 < $len && isDigit($source[$i + 1])) {
                $isFloat = true;
                ++$i;
                ++$col;
                while ($i < $len && isDigit($source[$i])) {
                    ++$i;
                    ++$col;
                }
            }
            if ($i < $len && ($source[$i] === 'e' || $source[$i] === 'E')) {
                $afterSign = $i + 1;
                if ($afterSign < $len && ($source[$afterSign] === '+' || $source[$afterSign] === '-')) {
                    ++$afterSign;
                }
                if ($afterSign < $len && isDigit($source[$afterSign])) {
                    $isFloat = true;
                    $col += $afterSign - $i;
                    $i = $afterSign;
                    while ($i < $len && isDigit($source[$i])) {
                        ++$i;
                        ++$col;
                    }
                }
            }
            $kind = $isFloat ? TokenKind::Float : TokenKind::Integer;
            $tokens[] = new Token($kind, \substr($source, $start, $i - $start), $startLine, $startCol);

            continue;
        }

        if ($c === '"') {
            ++$i;
            ++$col;
            $value = '';
            while ($i < $len && $source[$i] !== '"') {
                if ($source[$i] === '\\' && $i + 1 < $len) {
                    $next = $source[$i + 1];

                    if ($next === 'x' || $next === 'u') {
                        $cp = lexNumericEscape($source, $i, $col, $len, $line, $filename);
                        $value .= \mb_chr($cp, 'UTF-8');

                        continue;
                    }

                    if (isDigit($next)) {
                        ++$i;
                        ++$col;
                        $cp = lexDecimalEscape($source, $i, $col, $len, $line, $filename);
                        $value .= \mb_chr($cp, 'UTF-8');

                        continue;
                    }

                    $named = lexNamedEscape($source, $i);
                    if ($named !== null) {
                        [$cp, $width] = $named;
                        $value .= \mb_chr($cp, 'UTF-8');
                        $i += $width;
                        $col += $width;

                        continue;
                    }

                    $value .= $next;
                    $i += 2;
                    $col += 2;

                    continue;
                }

                $start = $i;
                utf8DecodeScalar($source, $i, $len);
                $value .= \substr($source, $start, $i - $start);
                ++$col;
            }

            if ($i >= $len) {
                throw lexError('unterminated string literal', $source, $filename, $startLine, $startCol);
            }

            ++$i;
            ++$col;
            $tokens[] = new Token(TokenKind::StringLit, $value, $startLine, $startCol);

            continue;
        }

        if ($c === '\'') {
            // A promoted operator: `':<>:`. A quoted symbol that the next quote
            // closes (`':'`) is a character literal, and falls through below.
            if ($i + 1 < $len && $source[$i + 1] === ':') {
                $opStart = $i + 1;
                $opEnd = $opStart;
                while ($opEnd < $len && isSymbol($source[$opEnd])) {
                    ++$opEnd;
                }
                if ($opEnd >= $len || $source[$opEnd] !== '\'') {
                    $tokens[] = new Token(
                        TokenKind::Op,
                        \substr($source, $i, $opEnd - $i),
                        $startLine,
                        $startCol,
                    );
                    $col += $opEnd - $i;
                    $i = $opEnd;

                    continue;
                }
            }

            if ($i + 1 < $len && isLarge($source[$i + 1]) && ! ($i + 2 < $len && $source[$i + 2] === '\'')) {
                ++$i;
                ++$col;
                $start = $i;
                while ($i < $len && isIdCont($source[$i])) {
                    ++$i;
                    ++$col;
                }
                $lexeme = \substr($source, $start, $i - $start);
                $tokens[] = new Token(TokenKind::PromotedCon, $lexeme, $startLine, $startCol);

                continue;
            }

            ++$i;
            ++$col;
            $scalars = [];

            while ($i < $len && $source[$i] !== '\'' && $source[$i] !== "\n") {
                if ($source[$i] === '\\' && $i + 1 < $len) {
                    $next = $source[$i + 1];

                    if ($next === 'x' || $next === 'u') {
                        $scalars[] = lexNumericEscape($source, $i, $col, $len, $line, $filename);

                        continue;
                    }

                    if (isDigit($next)) {
                        ++$i;
                        ++$col;
                        $scalars[] = lexDecimalEscape($source, $i, $col, $len, $line, $filename);

                        continue;
                    }

                    $named = lexNamedEscape($source, $i);
                    $cp = $named === null ? null : $named[0];

                    if ($cp === null) {
                        throw lexError(
                            \sprintf('invalid escape sequence \\%s in character literal', $next),
                            $source,
                            $filename,
                            $line,
                            $col,
                            $col + 2,
                        );
                    }

                    $scalars[] = $cp;
                    $width = $named === null ? 2 : $named[1];
                    $i += $width;
                    $col += $width;

                    continue;
                }

                $scalars[] = utf8DecodeScalar($source, $i, $len);
                ++$col;
            }

            if ($i >= $len || $source[$i] !== '\'') {
                throw lexError('unterminated character literal', $source, $filename, $startLine, $startCol);
            }

            ++$i;
            ++$col;

            if (\count($scalars) === 0) {
                throw lexError('empty character literal', $source, $filename, $startLine, $startCol, $col);
            }

            if (\count($scalars) > 1) {
                throw lexError(
                    'character literal must contain exactly one Unicode scalar value',
                    $source,
                    $filename,
                    $startLine,
                    $startCol,
                    $col,
                );
            }

            $tokens[] = new Token(TokenKind::CharLit, (string) $scalars[0], $startLine, $startCol);

            continue;
        }

        if (isLarge($c)) {
            $start = $i;
            ++$i;
            ++$col;
            while ($i < $len && isIdCont($source[$i])) {
                ++$i;
                ++$col;
            }
            if ($i < $len && $source[$i] === '#') {
                ++$i;
                ++$col;
            }
            $lexeme = \substr($source, $start, $i - $start);
            $tokens[] = new Token(TokenKind::ConId, $lexeme, $startLine, $startCol);

            continue;
        }

        if (isSmall($c)) {
            $start = $i;
            ++$i;
            ++$col;
            while ($i < $len && isIdCont($source[$i])) {
                ++$i;
                ++$col;
            }
            if ($i < $len && $source[$i] === '#') {
                ++$i;
                ++$col;
            }
            $lexeme = \substr($source, $start, $i - $start);
            ['kind' => $kind, 'lexeme' => $kwLexeme] = keyword($lexeme);
            $tokens[] = new Token($kind, $kwLexeme, $startLine, $startCol);

            continue;
        }

        if ($c === '(') {
            $tokens[] = new Token(TokenKind::LParen, '(', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === ')') {
            $tokens[] = new Token(TokenKind::RParen, ')', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === '[') {
            $tokens[] = new Token(TokenKind::LBracket, '[', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === ']') {
            $tokens[] = new Token(TokenKind::RBracket, ']', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === '{') {
            $tokens[] = new Token(TokenKind::LBrace, '{', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === '}') {
            $tokens[] = new Token(TokenKind::RBrace, '}', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === ',') {
            $tokens[] = new Token(TokenKind::Comma, ',', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === ';') {
            $tokens[] = new Token(TokenKind::Semicolon, ';', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === '|') {
            if ($i + 2 < $len && $source[$i + 1] === '|' && $source[$i + 2] === '|') {
                $tokens[] = new Token(TokenKind::Op, '|||', $startLine, $startCol);
                $i += 3;
                $col += 3;

                continue;
            }

            if ($i + 1 < $len && $source[$i + 1] === '|') {
                $tokens[] = new Token(TokenKind::Op, '||', $startLine, $startCol);
                $i += 2;
                $col += 2;

                continue;
            }

            $tokens[] = new Token(TokenKind::Pipe, '|', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === '`') {
            $tokens[] = new Token(TokenKind::Backtick, '`', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if ($c === '\\' && ! ($i + 1 < $len && isSymbol($source[$i + 1]))) {
            $tokens[] = new Token(TokenKind::Backslash, '\\', $startLine, $startCol);
            ++$i;
            ++$col;

            continue;
        }

        if (isSymbol($c)) {
            $start = $i;
            ++$i;
            ++$col;
            while ($i < $len && isSymbol($source[$i])) {
                ++$i;
                ++$col;
            }
            $tokens[] = new Token(TokenKind::Op, \substr($source, $start, $i - $start), $startLine, $startCol);

            continue;
        }

        throw lexError(
            \sprintf('unexpected character %s', charLabel($source, $i)),
            $source,
            $filename,
            $line,
            $col,
        );
    }

    $tokens[] = new Token(TokenKind::Eof, '', $line, $col);

    return dropSectionsOutsideExportList($tokens);
}

/**
 * The token stream as introspection prints it: kind, lexeme, position, one token per line.
 *
 * Both `moggi compile F --tokens` and the suite's `tokens` golden come through here, so a flag and a
 * golden cannot describe the same stream differently.
 *
 * @param list<Token> $tokens
 */
function dump(array $tokens): string
{
    $lines = [];
    foreach ($tokens as $token) {
        $lines[] = \sprintf(
            '%s %s @ %d:%d',
            $token->kind->value,
            \json_encode($token->lexeme, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $token->line,
            $token->col,
        );
    }

    return \implode("\n", $lines) . "\n";
}
