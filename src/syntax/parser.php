<?php declare(strict_types=1);

namespace Moggi\Syntax\Parser;

use Moggi\Syntax\Ast;
use Moggi\Syntax\Lexer\TokenKind;

require_once __DIR__ . '/fixity.php';
require_once __DIR__ . '/parser_types.php';
require_once __DIR__ . '/parse_util.php';
require_once __DIR__ . '/parse_type.php';
require_once __DIR__ . '/parse_pattern.php';
require_once __DIR__ . '/parse_module.php';
require_once __DIR__ . '/foreign_parse.php';
require_once __DIR__ . '/parse_decl.php';
require_once __DIR__ . '/parse_expr.php';
require_once __DIR__ . '/desugar_binds.php';
require_once __DIR__ . '/desugar_guards.php';

/**
 * @param list<Token> $tokens
 * @return array{
 *   module: ?string,
 *   imports: list<array<string, mixed>>,
 *   exports: mixed,
 *   localFixity: array<string, array{assoc: string, prec: int}>,
 *   language: array<string, true>,
 *   backendMap: array<string, string>
 * }
 */
function parseModuleHeader(array $tokens, string $source = '', string $filename = ''): array
{
    $localFixity = collectFixity($tokens, $source, $filename);
    $state = new ParserState($tokens, 0, $localFixity, $source, $filename);
    $pragmas = parseHeaderPragmas($state);
    $language = $pragmas['language'];

    $moduleDoc = consumeLeadingDoc($state);

    $module = null;
    $exports = null;
    $moduleBackend = null;
    $implicitMain = false;
    $moduleNameToken = null;
    if (isAt($state, TokenKind::KwModule)) {
        $moduleNameToken = isAt($state, TokenKind::ConId, 1) ? peekAt($state, 1) : null;
        [$module, $exports, $moduleBackend] = parseModuleDecl($state);
    } else {
        $implicit = implicitMainModuleHeader();
        $module = $implicit['module'];
        $exports = $implicit['exports'];
        $implicitMain = true;
    }

    $imports = [];
    while (true) {
        $importDoc = null;
        if ($imports === []) {
            skipModuleHeaderDocs($state);
        } else {
            $importDoc = consumeLeadingDoc($state);
        }
        if (! isAt($state, TokenKind::KwImport)) {
            break;
        }
        $import = parseImportDecl($state);
        if ($importDoc !== null && $importDoc !== '') {
            $import->doc = $importDoc;
        }
        $imports[] = $import;
    }

    return [
        'module' => $module,
        'imports' => $imports,
        'exports' => $exports,
        'localFixity' => $localFixity,
        'backendMap' => $pragmas['backendMap'],
        'moduleBackend' => $moduleBackend,
        'implicitMain' => $implicitMain,
        'language' => $language,
        'moduleDoc' => $moduleDoc,
        'headerSpan' => $moduleNameToken === null ? null : [
            'line' => $moduleNameToken->line,
            'col' => $moduleNameToken->col,
            'endCol' => $moduleNameToken->col + \max(0, \strlen($moduleNameToken->lexeme) - 1),
        ],
    ];
}

/**
 * @param list<Token> $tokens
 * @param array<string, array{assoc: string, prec: int}> $importedFixity
 * @param array<string, array{assoc: string, prec: int}>|null $localFixity
 * @param list<Ast\ImportDecl> $imports
 * @return Ast\Program
 */
function parse(
    array $tokens,
    string $source = '',
    string $filename = '',
    array $importedFixity = [],
    ?array $localFixity = null,
    array $imports = [],
    array $importedPatternSynonyms = [],
): Ast\Program {
    [$program, $patternSynonyms] = parseOnce(
        $tokens,
        $source,
        $filename,
        $importedFixity,
        $localFixity,
        $imports,
        $importedPatternSynonyms,
    );
    if ($patternSynonyms === []) {
        return $program;
    }

    [$reparsed] = parseOnce(
        $tokens,
        $source,
        $filename,
        $importedFixity,
        $localFixity,
        $imports,
        $patternSynonyms,
    );

    return $reparsed;
}

/**
 * One parse pass.
 *
 * Pattern synonyms are registered as their declarations are read, so a pass
 * only expands the uses that follow a declaration. Parsing again with the
 * collected table expands the uses that came first: the second pass reports
 * the same syntax errors as the first, and only its program is kept.
 *
 * @param list<Token> $tokens
 * @param array<string, array{assoc: string, prec: int}> $importedFixity
 * @param array<string, array{assoc: string, prec: int}>|null $localFixity
 * @param list<Ast\ImportDecl> $imports
 * @param array<string, array{params: list<string>, matcher: Ast\AstNode}> $patternSynonyms
 * @return array{0: Ast\Program, 1: array<string, array{params: list<string>, matcher: Ast\AstNode}>}
 */
function parseOnce(
    array $tokens,
    string $source = '',
    string $filename = '',
    array $importedFixity = [],
    ?array $localFixity = null,
    array $imports = [],
    array $patternSynonyms = [],
): array {
    $localFixity ??= collectFixity($tokens, $source, $filename);
    $state = new ParserState(
        $tokens,
        0,
        mergeFixity($importedFixity, $localFixity),
        $source,
        $filename,
    );
    $state->patternSynonyms = $patternSynonyms;
    $pragmas = parseHeaderPragmas($state);
    $language = $pragmas['language'];

    $moduleDoc = consumeLeadingDoc($state);
    $module = null;
    $exports = null;
    $moduleBackend = null;
    $implicitMain = false;
    $moduleToken = isAt($state, TokenKind::KwModule) ? peek($state) : null;
    if ($moduleToken !== null) {
        [$module, $exports, $moduleBackend] = parseModuleDecl($state);
    } else {
        $implicit = implicitMainModuleHeader();
        $module = $implicit['module'];
        $exports = $implicit['exports'];
        $implicitMain = true;
    }

    if ($imports !== []) {
        while (isAt($state, TokenKind::KwImport)) {
            skipModuleHeaderDocs($state);
            parseImportDecl($state);
        }
    } else {
        while (true) {
            $importDoc = null;
            $beforeDocs = $state->pos;
            if ($imports === []) {
                skipModuleHeaderDocs($state);
            } else {
                $importDoc = consumeLeadingDoc($state);
            }
            if (! isAt($state, TokenKind::KwImport)) {
                $state->pos = $beforeDocs;
                break;
            }
            $import = parseImportDecl($state);
            if ($importDoc !== null && $importDoc !== '') {
                $import->doc = $importDoc;
            }
            $imports[] = $import;
        }
    }

    $backendMap = $pragmas['backendMap'];

    $items = [];
    $fixityDocs = [];
    $fixityDecls = [];
    $state->backendMap = $backendMap;

    while (! isAt($state, TokenKind::Eof)) {
        if (isAt($state, TokenKind::KwImport)) {
            throw lateImportError($state, $items);
        }

        while (isAt($state, TokenKind::Pragma) && isSkippableDeclarationPragma(peek($state))) {
            advance($state);
        }

        skipDocSections($state);
        $leadingDoc = consumeLeadingDoc($state);

        if (isAt($state, TokenKind::KwInfix)
            || isAt($state, TokenKind::KwInfixl)
            || isAt($state, TokenKind::KwInfixr)) {
            $decl = parseFixityDecl($state);
            $trailingDoc = consumeTrailingDoc($state);
            $doc = mergeDoc($leadingDoc, $trailingDoc);
            $precedence = (int) ($decl['precedence'] ?? 9);
            $fixityDecls[] = [
                'operators' => $decl['operators'],
                'assoc' => $decl['assoc'],
                'precedence' => $precedence,
            ];
            if ($doc !== null && $doc !== '') {
                $fixityDocs[] = [
                    'doc' => $doc,
                    'operators' => $decl['operators'],
                    'assoc' => $decl['assoc'],
                    'precedence' => $precedence,
                ];
            }

            continue;
        }

        $state->declCol = peek($state)->col;
        if (looksLikeSharedSignature($state)) {
            $shared = parseSharedSignature($state);
            $trailingDoc = consumeTrailingDoc($state);
            attachDoc($shared[0], $leadingDoc, $trailingDoc);
            foreach ($shared as $one) {
                $items[] = $one;
            }

            continue;
        }
        if (looksLikePatternBinding($state)) {
            $bound = parseTopLevelPatternBinding($state);
            $trailingDoc = consumeTrailingDoc($state);
            attachDoc($bound[0], $leadingDoc, $trailingDoc);
            foreach ($bound as $one) {
                $items[] = $one;
            }

            continue;
        }

        $item = parseTopLevel($state);
        $trailingDoc = consumeTrailingDoc($state);
        foreach ($state->pendingDecls as $pending) {
            attachDoc($pending, $leadingDoc, $trailingDoc);
            $items[] = $pending;
        }
        $state->pendingDecls = [];
        attachDoc($item, $leadingDoc, $trailingDoc);
        $items[] = $item;
    }

    $program = new Ast\Program(
        mergeFunctionClauses(pairSignaturesWithDefinitions($items), $source, $filename),
        $module,
        $imports,
        $exports,
        null,
        [],
        [],
        $moduleBackend,
        $backendMap,
        [],
        $implicitMain,
        $language,
        $moduleDoc,
        $fixityDocs,
        $fixityDecls,
    );
    if ($moduleToken !== null) {
        $program->setLocation($moduleToken->line, $moduleToken->col, $moduleToken->col);
    }

    return [$program, $state->patternSynonyms];
}

/**
 * Consume leading `{-# LANGUAGE … #-}` pragmas.
 *
 * @return array<string, true>
 */
/**
 * The pragmas that may precede the module header: `{-# LANGUAGE … #-}` and
 * `{-# BACKEND … #-}`. Any other pragma is rejected here.
 *
 * @return array{language: array<string, true>, backendMap: array<string, string>}
 */
function parseHeaderPragmas(ParserState $state): array
{
    $language = [];
    $backendMap = [];
    while (isAt($state, TokenKind::Pragma)) {
        $token = advance($state);
        $body = \trim($token->lexeme);
        if (\preg_match('/^BACKEND\b(.*)$/is', $body, $m) === 1) {
            foreach (parseBackendPragma($state, $token, $m[1]) as $backend => $module) {
                $backendMap[$backend] = $module;
            }

            continue;
        }
        foreach (languageExtensionsFromPragma($state, $token) as $ext) {
            $language[$ext] = true;
        }
    }

    return ['language' => $language, 'backendMap' => $backendMap];
}

/**
 * @return list<string>
 */
function languageExtensionsFromPragma(ParserState $state, Token $token): array
{
    $body = \trim($token->lexeme);
    if ($body === '') {
        throw parseError($state, 'empty pragma', $token, 'parse/pragma');
    }

    if (! \preg_match('/^LANGUAGE\b(.*)$/is', $body, $m)) {
        throw parseError($state, "unsupported pragma `{$body}`", $token, 'parse/pragma');
    }

    $rest = \trim($m[1]);
    if ($rest === '') {
        throw parseError($state, 'LANGUAGE pragma needs at least one extension', $token, 'parse/pragma');
    }

    $extensions = [];
    foreach (\preg_split('/\s*,\s*/', $rest) ?: [] as $raw) {
        $name = \trim($raw);
        if ($name === '') {
            continue;
        }
        if ($name !== 'NoImplicitPrelude') {
            throw parseError($state, "unknown LANGUAGE extension `{$name}`", $token, 'parse/pragma');
        }
        $extensions[] = $name;
    }

    if ($extensions === []) {
        throw parseError($state, 'LANGUAGE pragma needs at least one extension', $token, 'parse/pragma');
    }

    return $extensions;
}

/**
 * @param list<Token> $tokens
 * @return array<string, array{assoc: string, prec: int}>
 */
function collectFixity(array $tokens, string $source = '', string $filename = ''): array
{
    $fixity = [];
    $count = \count($tokens);

    for ($pos = 0; $pos < $count; ++$pos) {
        $kind = $tokens[$pos]->kind;
        if ($kind !== TokenKind::KwInfix
            && $kind !== TokenKind::KwInfixl
            && $kind !== TokenKind::KwInfixr) {
            continue;
        }

        $state = new ParserState($tokens, $pos, [], $source, $filename);
        $decl = parseFixityDecl($state);
        $precedence = $decl['precedence'] ?? 9;
        foreach ($decl['operators'] as $operator) {
            $fixity[$operator] = ['assoc' => $decl['assoc'], 'precedence' => $precedence];
        }

        $pos = $state->pos - 1;
    }

    return $fixity;
}

/**
 * Intermediate accumulator used only while merging same-named equations.
 * Not an AST node — finalize collapses it back into FunctionDecl.
 *
 * @param list<Ast\AstNode> $items
 * @return list<Ast\AstNode>
 */
/**
 * Put every signature-only declaration directly in front of its definition.
 *
 * {@see mergeFunctionClauses()} pairs a signature with the definition that
 * follows it, so the two have to be neighbours. A signature that names several
 * functions (`a, b :: T`) queues one signature-only item per name, and the
 * names' definitions then sit behind each other's signatures. Moving each
 * signature next to the first definition it types restores the adjacency the
 * merge expects. A signature with no definition is left at the end.
 *
 * @param list<Ast\AstNode> $items
 * @return list<Ast\AstNode>
 */
function pairSignaturesWithDefinitions(array $items): array
{
    $ordered = [];
    $waiting = [];

    foreach ($items as $item) {
        if ($item instanceof Ast\FunctionDecl && $item->signatureOnly) {
            $waiting[$item->name] = $item;

            continue;
        }

        if ($item instanceof Ast\FunctionDecl && isset($waiting[$item->name])) {
            $ordered[] = $waiting[$item->name];
            unset($waiting[$item->name]);
        }

        $ordered[] = $item;
    }

    foreach ($waiting as $signature) {
        $ordered[] = $signature;
    }

    return $ordered;
}

function mergeFunctionClauses(array $items, string $source = '', string $filename = ''): array
{
    $merged = [];
    /** @var ?array{name: string, type: ?Ast\AstNode, span: ?array{0: int, 1: int, 2: int}, clauses: list<array{params: array<int, Ast\AstNode>, body: Ast\AstNode}>} $pending */
    $pending = null;
    $context = ['source' => $source, 'filename' => $filename];

    // `a, b :: t` parses as one signature per name. The bindings of those names
    // can sit several declarations away -- a tuple binding defines them all, and
    // plain definitions keep the group's order -- so a signature is paired with
    // the binding of its own name here. The binding then carries the signature
    // and the group prints once, in front of it.
    $sharedTypes = [];
    $sharedOnly = [];
    foreach ($items as $index => $item) {
        if (! $item instanceof Ast\FunctionDecl
            || ! $item->signatureOnly
            || $item->sharedSignatureNames === null
        ) {
            continue;
        }
        foreach ($items as $otherIndex => $other) {
            if ($otherIndex === $index || ! $other instanceof Ast\FunctionDecl || $other->signatureOnly) {
                continue;
            }
            if ($other->name === $item->name) {
                $sharedTypes[$item->name] = $item;
                $sharedOnly[$index] = true;

                break;
            }
        }
    }

    foreach ($items as $index => $item) {
        if (isset($sharedOnly[$index])) {
            continue;
        }

        if (! ($item instanceof Ast\FunctionDecl)) {
            if ($pending !== null) {
                $merged[] = finalizeSharedSignature(finalizeFunctionDecl($pending, $context), $pending);
                $pending = null;
            }
            $merged[] = $item;

            continue;
        }

        if ($pending !== null && $pending['name'] === $item->name) {
            $pendingIsSigOnly = \count($pending['clauses']) === 1
                && $pending['clauses'][0]['body'] instanceof Ast\SignatureOnly;
            $incomingIsSigOnly = $item->signatureOnly || $item->body instanceof Ast\SignatureOnly;
            if ($pendingIsSigOnly && ! $incomingIsSigOnly) {
                $pending['clauses'] = [['params' => $item->params, 'body' => $item->body]];
            } else {
                $pending['clauses'][] = ['params' => $item->params, 'body' => $item->body];
            }
            $pending['declarationSpan'] ??= declarationSpan($item);
            $pending['infix'] = $pending['infix'] || $item->infixDefinition;
            if ($pending['sharedSignatureNames'] === null && $item->sharedSignatureNames !== null) {
                $pending['sharedSignatureNames'] = $item->sharedSignatureNames;
                $pending['sharedSignaturePosition'] = $item->sharedSignaturePosition;
            }
            if ($pending['type'] === null && $item->type !== null) {
                $pending['type'] = $item->type;
            }
            if ($item->doc !== null) {
                if ($pendingIsSigOnly && ! $incomingIsSigOnly) {
                    $pending['doc'] = mergeDoc($pending['doc'] ?? null, $item->doc);
                } elseif (($pending['doc'] ?? null) === null) {
                    $pending['doc'] = $item->doc;
                } elseif (! $incomingIsSigOnly) {
                    $pending['doc'] = mergeDoc($pending['doc'], $item->doc);
                }
            }
            if (($pending['sourcePatternBinding'] ?? null) === null && $item->sourcePatternBinding !== null) {
                $pending['sourcePatternBinding'] = $item->sourcePatternBinding;
            }
            if ($item->patternBindingContinuation) {
                $pending['patternBindingContinuation'] = true;
            }

            continue;
        }

        if ($pending !== null) {
            $merged[] = finalizeSharedSignature(finalizeFunctionDecl($pending, $context), $pending);
        }

        $seed = $sharedTypes[$item->name] ?? null;
        $pending = [
            'name' => $item->name,
            'type' => $seed === null ? $item->type : $seed->type,
            'doc' => $seed === null ? $item->doc : $seed->doc,
            'declarationSpan' => declarationSpan($item),
            'infix' => $item->infixDefinition,
            'sharedSignatureNames' => $seed === null
                ? $item->sharedSignatureNames
                : $seed->sharedSignatureNames,
            'sharedSignaturePosition' => $seed === null
                ? $item->sharedSignaturePosition
                : $seed->sharedSignaturePosition,
            'sourcePatternBinding' => $item->sourcePatternBinding,
            'patternBindingContinuation' => $item->patternBindingContinuation,
            'clauses' => [['params' => $item->params, 'body' => $item->body]],
        ];
    }

    if ($pending !== null) {
        $merged[] = finalizeSharedSignature(finalizeFunctionDecl($pending, $context), $pending);
    }

    return $merged;
}

/**
 * Give a merged declaration the group of a signature that covered several names.
 *
 * `a, b :: τ` parses as one signature per name, and each of them merges with
 * the binding of its own name. The group travels with the signature so that the
 * declaration that ends up with it can print the comma form once.
 *
 * @param array{sharedSignatureNames?: ?list<string>, sharedSignaturePosition?: int} $fn
 */
function finalizeSharedSignature(Ast\FunctionDecl $decl, array $fn): Ast\FunctionDecl
{
    if (($fn['sharedSignatureNames'] ?? null) !== null) {
        $decl->sharedSignatureNames = $fn['sharedSignatureNames'];
        $decl->sharedSignaturePosition = $fn['sharedSignaturePosition'] ?? 0;
    }

    return $decl;
}

/**
 * @param array{name: string, type: ?Ast\AstNode, doc: ?string, clauses: list<array{params: array<int, Ast\AstNode>, body: Ast\AstNode}>} $fn
 * @param array{source: string, filename: string} $context
 */
function finalizeFunctionDecl(array $fn, array $context): Ast\FunctionDecl
{
    if (\count($fn['clauses']) === 1) {
        $body = $fn['clauses'][0]['body'];
        if ($body instanceof Ast\SignatureOnly) {
            $type = $fn['type'] ?? throw parseError(
                new ParserState([], 0, [], $context['source'], $context['filename']),
                "signature-only function `{$fn['name']}` requires a type annotation",
            );

            $decl = new Ast\FunctionDecl($fn['name'], $type, [], $body, true);
            locateDeclaration($decl, $fn);
            $decl->doc = $fn['doc'] ?? null;
            $decl->infixDefinition = $fn['infix'] ?? false;
            $decl->sourcePatternBinding = $fn['sourcePatternBinding'] ?? null;
            $decl->patternBindingContinuation = $fn['patternBindingContinuation'] ?? false;

            return $decl;
        }

        $body = desugarStandaloneGuards($body);
        $decl = new Ast\FunctionDecl($fn['name'], $fn['type'], $fn['clauses'][0]['params'], $body);
        locateDeclaration($decl, $fn);
        $decl->doc = $fn['doc'] ?? null;
        $decl->infixDefinition = $fn['infix'] ?? false;
        $decl->sourcePatternBinding = $fn['sourcePatternBinding'] ?? null;
        $decl->patternBindingContinuation = $fn['patternBindingContinuation'] ?? false;

        return $decl;
    }

    $decl = desugarMultiClauseFunction($fn, $context);
    $decl->doc = $fn['doc'] ?? null;
    $decl->sourcePatternBinding = $fn['sourcePatternBinding'] ?? null;
    $decl->patternBindingContinuation = $fn['patternBindingContinuation'] ?? false;

    return $decl;
}

/**
 * A declaration's own span, if the parser recorded one.
 *
 * @return ?array{0: int, 1: int, 2: int}
 */
function declarationSpan(Ast\AstNode $decl): ?array
{
    return $decl->line === 0 ? null : [$decl->line, $decl->col, $decl->endCol];
}

/**
 * @param array{name: string, type: ?Ast\AstNode, doc: ?string, span: ?array{0: int, 1: int, 2: int}, clauses: list<array{params: array<int, Ast\AstNode>, body: Ast\AstNode}>} $fn
 */
function locateDeclaration(Ast\AstNode $decl, array $fn): void
{
    $span = $fn['declarationSpan'] ?? null;
    if ($span !== null) {
        $decl->setLocation($span[0], $span[1], $span[2]);
    }
}

/**
 * @param array{name: string, type: ?Ast\AstNode, clauses: list<array{params: array<int, Ast\AstNode>, body: Ast\AstNode}>} $fn
 * @param array{source: string, filename: string} $context
 */
function desugarMultiClauseFunction(array $fn, array $context): Ast\FunctionDecl
{
    $clauses = $fn['clauses'];
    $paramCount = \count($clauses[0]['params']);

    foreach ($clauses as $clause) {
        if (\count($clause['params']) !== $paramCount) {
            $at = $clause['params'][0] ?? null;
            if ($at instanceof Ast\AstNode) {
                throw parseError(
                    new ParserState([], 0, [], $context['source'], $context['filename']),
                    "function `{$fn['name']}` has inconsistent clause arities",
                    new Token(TokenKind::Eof, '', $at->line, $at->col),
                    'parse/clause-arity',
                );
            }

            throw new ParseError(
                "function `{$fn['name']}` has inconsistent clause arities",
                $context['filename'],
                $context['source'],
                1,
                1,
                1,
                'parse/clause-arity',
            );
        }
    }

    $slots = functionParamSlotNames($clauses[0]['params']);
    $params = \array_map(
        static fn (string $slot): Ast\PatVar => new Ast\PatVar($slot),
        $slots,
    );

    $decl = new Ast\FunctionDecl($fn['name'], $fn['type'], $params, desugarClauseDispatch($clauses, $slots));
    $decl->clauses = $clauses;
    $decl->infixDefinition = $fn['infix'] ?? false;
    locateDeclaration($decl, $fn);

    return $decl;
}

/** @param array<int, Ast\AstNode> $patterns @return list<string> */
function functionParamSlotNames(array $patterns): array
{
    $names = [];
    foreach ($patterns as $i => $pattern) {
        if ($pattern instanceof Ast\PatVar) {
            $names[] = $pattern->name;

            continue;
        }

        $names[] = '_p' . $i;
    }

    return $names;
}
