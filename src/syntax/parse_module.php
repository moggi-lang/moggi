<?php declare(strict_types=1);

namespace Moggi\Syntax\Parser;

use Moggi\Syntax\Ast;
use Moggi\Syntax\Ast\ImportDecl;
use Moggi\Syntax\Lexer\TokenKind;

use function Moggi\Syntax\Ast\moduleName;
use function Moggi\Syntax\isConstructorOperator;

/**
 * @return array{assoc: string, precedence: ?int, operators: array<int, string>}
 */
function parseFixityDecl(ParserState $state): array
{
    $token = peek($state);
    $assoc = match ($token->kind) {
        TokenKind::KwInfix => 'infix',
        TokenKind::KwInfixl => 'infixl',
        TokenKind::KwInfixr => 'infixr',
        default => throw unexpected($state, 'fixity declaration'),
    };
    advance($state);

    $precedence = null;
    if (isAt($state, TokenKind::Integer)) {
        $precedence = (int) advance($state)->lexeme;
    }

    $operators = [parseFixityOperator($state)];
    while (isAt($state, TokenKind::Comma)) {
        advance($state);
        $operators[] = parseFixityOperator($state);
    }

    return ['assoc' => $assoc, 'precedence' => $precedence, 'operators' => $operators];
}

function parseFixityOperator(ParserState $state): string
{
    if (isAt($state, TokenKind::Backtick)) {
        advance($state);
        $nameToken = isAt($state, TokenKind::ConId)
            ? advance($state)
            : expect($state, TokenKind::VarId);
        $name = $nameToken->lexeme;
        expect($state, TokenKind::Backtick);

        return $name;
    }

    if (isAt($state, TokenKind::Op)) {
        return advance($state)->lexeme;
    }

    throw unexpected($state, 'operator name');
}

function parseModuleDecl(ParserState $state): array
{
    expect($state, TokenKind::KwModule);
    $path = parseModulePath($state);
    $exports = null;

    if (isAt($state, TokenKind::LParen)) {
        $exports = parseModuleExportList($state);
        expect($state, TokenKind::KwWhere);
    } elseif (isAt($state, TokenKind::KwWhere)) {
        advance($state);
    }

    return [Ast\moduleName($path), $exports, null];
}

/**
 * Synthesize `module Main(main) where` for an omitted module header.
 *
 * @return array{module: string, exports: list<array{tag: string, name: string}>, implicitMain: true}
 */
function implicitMainModuleHeader(): array
{
    return [
        'module' => 'Main',
        'exports' => [['tag' => 'value', 'name' => 'main']],
        'implicitMain' => true,
    ];
}

/**
 * @return list<array{tag: string, name: string, path?: list<string>, children?: array{mode: string, names: list<string>}, section?: string}>
 */
function parseModuleExportList(ParserState $state): array
{
    expect($state, TokenKind::LParen);
    $exports = [];
    $currentSection = null;
    $afterComma = false;
    $pendingDoc = null;
    $flushPendingDoc = static function () use (&$exports, &$pendingDoc): void {
        if ($pendingDoc === null || $exports === []) {
            return;
        }
        $last = \count($exports) - 1;
        $exports[$last]['doc'] = isset($exports[$last]['doc'])
            ? $exports[$last]['doc'] . "\n" . $pendingDoc
            : $pendingDoc;
        $pendingDoc = null;
    };

    while (! isAt($state, TokenKind::RParen)) {
        while (true) {
            if (isAt($state, TokenKind::DocSection)) {
                $flushPendingDoc();
                $currentSection = advance($state)->lexeme;

                continue;
            }
            if (isDocTokenKind(peek($state)->kind)) {
                $token = advance($state);
                if ($token->kind === TokenKind::DocComment) {
                    $pendingDoc = $pendingDoc === null ? $token->lexeme : $pendingDoc . "\n" . $token->lexeme;
                }

                continue;
            }

            break;
        }
        if (isAt($state, TokenKind::RParen)) {
            break;
        }
        if (isAt($state, TokenKind::Comma)) {
            advance($state);
            $afterComma = true;

            continue;
        }
        if ($exports !== [] && ! $afterComma) {
            throw parseError($state, 'expected `,` between export items', peek($state));
        }
        $afterComma = false;

        $item = parseModuleExportItem($state, $currentSection);
        if ($pendingDoc !== null) {
            $item['doc'] = $pendingDoc;
            $pendingDoc = null;
        }
        $exports[] = $item;
    }

    $flushPendingDoc();
    expect($state, TokenKind::RParen);

    return $exports;
}

/**
 * @return array{tag: string, name: string, path?: list<string>, children?: array{mode: string, names: list<string>}, section?: string}
 */
function parseModuleExportItem(ParserState $state, ?string $section = null): array
{
    $start = peek($state);

    if (isAt($state, TokenKind::KwType)) {
        advance($state);
        $item = parseModuleExportItem($state, $section);
        $item['tag'] = 'type';
        $item['namespace'] = 'type';

        return $item;
    }

    if (isAt($state, TokenKind::KwPattern)) {
        advance($state);
        $item = parseModuleExportItem($state, $section);
        $item['tag'] = 'pattern';
        $item['namespace'] = 'pattern';

        return $item;
    }

    if (isAt($state, TokenKind::KwData)) {
        advance($state);
        $item = parseModuleExportItem($state, $section);
        $item['tag'] = 'data';
        $item['namespace'] = 'data';

        return $item;
    }

    if (isAt($state, TokenKind::KwModule)) {
        advance($state);
        $path = parseModulePath($state);
        $item = ['tag' => 'module', 'name' => moduleName($path), 'path' => $path];
        if ($section !== null) {
            $item['section'] = $section;
        }

        return exportItemWithSpan($item, $start);
    }

    if (isAt($state, TokenKind::LParen)) {
        $name = parseParenthesizedOperator($state);
        if (isConstructorOperator($name)) {
            $item = ['tag' => 'type', 'name' => $name];
            if (isAt($state, TokenKind::LParen)) {
                $item['children'] = parseModuleExportChildren($state);
            }
            if ($section !== null) {
                $item['section'] = $section;
            }

            return exportItemWithSpan($item, $start);
        }

        $item = ['tag' => 'value', 'name' => $name];
        if ($section !== null) {
            $item['section'] = $section;
        }

        return exportItemWithSpan($item, $start);
    }

    if (isAt($state, TokenKind::ConId)) {
        $name = advance($state)->lexeme;
        while (isAt($state, TokenKind::Op, 0, '.')
            && (isAt($state, TokenKind::ConId, 1) || isAt($state, TokenKind::VarId, 1))
        ) {
            advance($state);
            $name .= '.' . advance($state)->lexeme;
        }
        $item = ['tag' => 'type', 'name' => $name];
        if (isAt($state, TokenKind::LParen)) {
            $item['children'] = parseModuleExportChildren($state);
        }
        if ($section !== null) {
            $item['section'] = $section;
        }

        return exportItemWithSpan($item, $start);
    }

    $name = expect($state, TokenKind::VarId)->lexeme;
    while (isAt($state, TokenKind::Op, 0, '.')
        && (isAt($state, TokenKind::ConId, 1) || isAt($state, TokenKind::VarId, 1))
    ) {
        advance($state);
        $name .= '.' . advance($state)->lexeme;
    }

    $item = ['tag' => 'value', 'name' => $name];
    if ($section !== null) {
        $item['section'] = $section;
    }

    return exportItemWithSpan($item, $start);
}

/**
 * Record where an export item was written, so a diagnostic about it can point at the name.
 *
 * @param array<string, mixed> $item
 * @return array<string, mixed>
 */
function exportItemWithSpan(array $item, Token $start): array
{
    $item['line'] = $start->line;
    $item['col'] = $start->col;
    $item['endCol'] = $start->col + \max(0, \strlen($start->lexeme) - 1);

    return $item;
}

/**
 * @return array{mode: string, names: list<string>}
 */
function parseModuleExportChildren(ParserState $state): array
{
    expect($state, TokenKind::LParen);
    if (isAt($state, TokenKind::RParen)) {
        advance($state);

        return ['mode' => 'none', 'names' => []];
    }

    if (isAt($state, TokenKind::Op, 0, '..')) {
        advance($state);
        expect($state, TokenKind::RParen);

        return ['mode' => 'every', 'names' => []];
    }

    $names = [parseModuleExportChildName($state)];
    while (isAt($state, TokenKind::Comma)) {
        advance($state);
        if (isAt($state, TokenKind::RParen)) {
            break;
        }

        $names[] = parseModuleExportChildName($state);
    }

    expect($state, TokenKind::RParen);

    return ['mode' => 'listed', 'names' => $names];
}

function parseModuleExportChildName(ParserState $state): string
{
    if (isAt($state, TokenKind::LParen)) {
        return parseParenthesizedOperator($state);
    }

    if (isAt($state, TokenKind::VarId) || isAt($state, TokenKind::ConId)) {
        return advance($state)->lexeme;
    }

    throw unexpected($state, 'export name');
}

function parseParenthesizedOperator(ParserState $state): string
{
    expect($state, TokenKind::LParen);
    $name = expect($state, TokenKind::Op)->lexeme;
    expect($state, TokenKind::RParen);

    return $name;
}

function parseImportDecl(ParserState $state): ImportDecl
{
    expect($state, TokenKind::KwImport);
    if (isAt($state, TokenKind::KwQualified)) {
        throw parseError(
            $state,
            'use `import M qualified as Alias`, not `import qualified M`',
            peek($state),
        );
    }

    $pathStartToken = $state->tokens[$state->pos] ?? null;
    $path = parseModulePath($state);
    $lastPathToken = $state->tokens[$state->pos - 1] ?? null;
    $items = [];
    $kind = 'qualified';
    $asName = null;
    $qualifiedOnly = false;

    if (isAt($state, TokenKind::LBrace)) {
        throw unexpected($state, 'parenthesized import list `(…)`');
    } elseif (isAt($state, TokenKind::LParen)) {
        $kind = 'named';
        $items = parseImportItems($state);
    }

    if (isAt($state, TokenKind::KwQualified)) {
        advance($state);
        $qualifiedOnly = true;
    }

    if (isAt($state, TokenKind::KwAs) || isAt($state, TokenKind::VarId, 0, 'as')) {
        advance($state);
        $asName = expectImportAlias($state);
        if ($kind === 'qualified') {
            $kind = 'qualifiedAs';
        }
    }

    $hiding = [];
    if (isAt($state, TokenKind::KwHiding)) {
        $hiding = parseHidingList($state);
    }

    if ($items === [] && $hiding === [] && isAt($state, TokenKind::LParen)) {
        $kind = 'named';
        $items = parseImportItems($state);
    }

    $line = 0;
    $col = 0;
    $endCol = 0;
    if ($pathStartToken !== null) {
        $line = $pathStartToken->line;
        $col = $pathStartToken->col;
        $endToken = $lastPathToken ?? $pathStartToken;
        $endCol = $endToken->col + \max(0, \strlen($endToken->lexeme) - 1);
    }

    return new ImportDecl(
        $path,
        $kind,
        $items,
        $hiding,
        $asName,
        false,
        $qualifiedOnly,
        null,
        $line,
        $col,
        $endCol,
    );
}

/**
 * @return array{0: list<string>, 1: bool}
 */
function parseModulePath(ParserState $state): array
{
    $path = [expectModuleSegment($state)];

    while (isAt($state, TokenKind::Op, 0, '.')) {
        advance($state);
        $path[] = expectModuleSegment($state);
    }

    return $path;
}

function expectModuleSegment(ParserState $state): string
{
    if (isAt($state, TokenKind::ConId)) {
        return advance($state)->lexeme;
    }

    if (isAt($state, TokenKind::VarId)) {
        $token = peek($state);

        throw parseError(
            $state,
            "module name segments must start with an uppercase letter; found `{$token->lexeme}`",
            $token,
        );
    }

    throw unexpected($state, 'module name');
}

/**
 * @return list<array{name: string, asName: ?string}>
 */
function parseImportItems(ParserState $state): array
{
    expect($state, TokenKind::LParen);
    $items = [];

    if (! isAt($state, TokenKind::RParen)) {
        $items[] = parseImportItem($state);
        while (isAt($state, TokenKind::Comma)) {
            advance($state);
            $items[] = parseImportItem($state);
        }
    }

    expect($state, TokenKind::RParen);

    return $items;
}

function parseImportItem(ParserState $state): Ast\ImportItem
{
    $pattern = false;
    $typeNamespace = false;
    if (isAt($state, TokenKind::KwPattern)) {
        advance($state);
        $pattern = true;
    } elseif (isAt($state, TokenKind::KwType)) {
        advance($state);
        $typeNamespace = true;
    }

    $name = parseImportNameOnly($state);
    $asName = null;
    $methods = null;

    if (isAt($state, TokenKind::LParen)) {
        advance($state);
        if (isAt($state, TokenKind::Op, 0, '..')) {
            advance($state);
            $methods = 'every';
        } else {
            $methods = [];
            if (! isAt($state, TokenKind::RParen)) {
                $methods[] = parseImportChildName($state);
                while (isAt($state, TokenKind::Comma)) {
                    advance($state);
                    $methods[] = parseImportChildName($state);
                }
            }
        }
        expect($state, TokenKind::RParen);
    }

    if (isAt($state, TokenKind::KwAs) || isAt($state, TokenKind::VarId, 0, 'as')) {
        advance($state);
        $asName = expectImportName($state);
    }

    return new Ast\ImportItem(
        $name,
        $asName,
        methods: $methods,
        pattern: $pattern,
        typeNamespace: $typeNamespace,
    );
}

/**
 * The name of one import item, without any `(..)`/`(child, …)` group after it.
 *
 * An operator is parenthesized (`(<>)`), and so is the operator a type's child
 * list names (`NonEmpty((:|))`).
 */
function parseImportNameOnly(ParserState $state): string
{
    if (isAt($state, TokenKind::LParen)) {
        advance($state);
        $token = expect($state, TokenKind::Op);
        expect($state, TokenKind::RParen);

        return $token->lexeme;
    }

    return expectImportName($state);
}

function parseImportChildName(ParserState $state): string
{
    return parseImportNameOnly($state);
}

function parseHidingList(ParserState $state): array
{
    expect($state, TokenKind::KwHiding);
    expect($state, TokenKind::LParen);
    $names = [parseHidingEntry($state)];

    while (isAt($state, TokenKind::Comma)) {
        advance($state);
        $names[] = parseHidingEntry($state);
    }

    expect($state, TokenKind::RParen);

    return $names;
}

/**
 * One entry of a hiding list.
 *
 * A hiding list may name a whole group: `hiding (Item(..))` hides the type
 * together with every constructor, field selector and class method it brings.
 * The entry keeps its parentheses — `Item(..)` — so that the exporter, which
 * alone knows what the type declares, can expand it.
 */
function parseHidingEntry(ParserState $state): string
{
    $name = parseImportChildName($state);

    if (! isAt($state, TokenKind::LParen)) {
        return $name;
    }

    advance($state);
    $children = [];
    while (! isAt($state, TokenKind::RParen)) {
        $children[] = isAt($state, TokenKind::Op, 0, '..')
            ? advance($state)->lexeme
            : parseImportChildName($state);
        if (isAt($state, TokenKind::Comma)) {
            advance($state);
        }
    }
    expect($state, TokenKind::RParen);

    return $name . '(' . \implode(',', $children) . ')';
}

/**
 * An import alias.
 *
 * It may be dotted: `import GetOpt.Declarative.Types as GetOpt.Declarative`
 * re-exports a facade under the module name its users expect, and that name is
 * spelled like a module path.
 */
function expectImportAlias(ParserState $state): string
{
    $name = expectImportName($state);

    while (isAt($state, TokenKind::Op, 0, '.')
        && isAt($state, TokenKind::ConId, 1)
        && isTightProjectionDot($state, peek($state), peekAt($state, 1))
    ) {
        advance($state);
        $name .= '.' . advance($state)->lexeme;
    }

    return $name;
}

function expectImportName(ParserState $state): string
{
    if (isAt($state, TokenKind::VarId) || isAt($state, TokenKind::ConId)) {
        return advance($state)->lexeme;
    }

    throw unexpected($state, 'import name');
}

/**
 * @param list<Ast\AstNode> $priorItems
 */
function lateImportError(ParserState $state, array $priorItems): ParseError
{
    $message = 'all `import` declarations must appear at the top of the module, before `backend` declarations and other top-level items (foreign, data, type, function, etc.)';
    if ($priorItems !== []) {
        $prior = describeTopLevelDecl($priorItems[\count($priorItems) - 1]);
        $message = 'all `import` declarations must appear at the top of the module, before `backend` declarations and other top-level items (found `import` after ' . $prior . ')';
    }

    return parseError($state, $message, peek($state), 'parse/late-import');
}

function describeTopLevelDecl(Ast\AstNode $item): string
{
    return match (true) {
        $item instanceof Ast\ForeignTypeDecl => "foreign type declaration `{$item->name}`",
        $item instanceof Ast\ForeignImportDecl => "foreign {$item->kind} declaration `{$item->name}`",
        $item instanceof Ast\DataDecl => ($item->isNewtype ? 'newtype' : 'data') . " declaration `{$item->name}`",
        $item instanceof Ast\TypeSynonymDecl => "type synonym `{$item->name}`",
        $item instanceof Ast\FunctionDecl => $item->signatureOnly
            ? "type signature for `{$item->name}`"
            : "function declaration `{$item->name}`",
        $item instanceof Ast\ClassDecl => "class declaration `{$item->name}`",
        $item instanceof Ast\InstanceDecl => 'instance declaration',
        default => 'another top-level declaration',
    };
}
