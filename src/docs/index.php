<?php declare(strict_types=1);

namespace Moggi\Docs;

use function Moggi\Cache\atomicWrite;
use function Moggi\Cache\compileDir;
use function Moggi\CLI\resolveLibraryDirs;

use function Moggi\Modules\isSyntheticCompilerModuleName;
use function Moggi\Modules\outputRelativePath;

use Moggi\Modules\PreparedProject;

use Moggi\Pipeline\CompilationContext;

use function Moggi\Modules\syntheticLocalTypes;
use function Moggi\Paths\canonicalSeparators;

use Moggi\Semantics\TypeExpr\Scheme;
use Moggi\Syntax\Ast;

/**
 * Version of the docs search-index schema.
 *
 * The index is stored under `compile/docs-index/`, inside the half of the cache
 * the fingerprint owns: it is only valid for the compiler state that produced it,
 * and clear it with the entries it was built beside.
 */
function docIndexSchemaVersion(): int
{
    return 3;
}

final class DocEntity
{
    /**
     * @param list<string> $aliases Other modules that re-export this entity
     */
    public function __construct(
        public readonly string $module,
        public readonly string $name,
        /** module|value|type|class|ctor|field|foreign|primop */
        public readonly string $kind,
        public readonly ?string $signature,
        public readonly ?string $doc,
        public readonly ?string $section,
        public readonly string $href,
        public readonly array $aliases = [],
        /** Parent type or class name for constructors, fields, and methods. */
        public readonly ?string $parentName = null,
        /** data|newtype|synonym|primtype|class|ctor|method|instance|primop */
        public readonly ?string $declKind = null,
        public readonly ?int $sourceLine = null,
        public readonly ?string $sourcePath = null,
        public readonly ?string $fixity = null,
    ) {
    }
}

final class DocIndex
{
    /**
     * @param array<string, list<DocEntity>> $byModule
     * @param list<DocEntity> $all
     * @param list<DocEntity> $search deduplicated entities for moogle
     * @param array<string, array<string, string>> $facadeBackends facade module => backend id => impl module
     * @param array<string, array{facade: string, backend: string}> $implFacades impl module => facade info
     */
    public function __construct(
        public readonly array $byModule,
        public readonly array $all,
        public readonly array $search = [],
        public readonly array $facadeBackends = [],
        public readonly array $implFacades = [],
        public readonly string $rootPrefix = '',
    ) {
    }
}

/**
 * Resolve one module's checked program without retaining the whole closure.
 *
 * A prepared project that released its checked products (documentation uses
 * this when the module cache is enabled) holds them only on disk. Loading one
 * module at a time keeps a documentation pass below the memory needed by the
 * full checked library, where a single large typed module can expand to
 * hundreds of megabytes.
 */
function checkedProgramForIndexing(
    string $moduleName,
    array $checkedPrograms,
    ?PreparedProject $prepared,
    ?CompilationContext $context,
): ?Ast\Program {
    if (isset($checkedPrograms[$moduleName])) {
        return $checkedPrograms[$moduleName];
    }
    if ($prepared === null) {
        return null;
    }
    if (isset($prepared->checked[$moduleName])) {
        return $prepared->checked[$moduleName];
    }
    if ($context === null || ! $prepared->has($moduleName)) {
        return null;
    }

    try {
        return $prepared->program($moduleName, $context);
    } catch (\RuntimeException) {
        return null;
    }
}

/**
 * The index is the last reader of the programs it documents: each one is emptied
 * before this returns (see {@see releaseIndexedPrograms()}), so a caller renders
 * pages from the index and must not go back to `ParsedModule::$program`.
 *
 * @param array<string, ParsedModule> $modules
 * @param array<string, Ast\Program> $checkedPrograms
 */
function buildIndex(
    array $modules,
    array $checkedPrograms = [],
    ?PreparedProject $prepared = null,
    ?string $sourceRoot = null,
    ?CompilationContext $context = null,
): DocIndex {
    $byModule = [];
    $all = [];
    $canonical = [];
    $checkedModuleNames = [];
    $exportSequences = [];
    $rootPrefix = ($sourceRoot !== null && $sourceRoot !== '')
        ? \rtrim(\str_replace('\\', '/', $sourceRoot), '/') . '/'
        : ($prepared?->rootPrefix ?? '');

    foreach ($modules as $moduleName => $parsed) {
        if (isBackendImplModule($moduleName)) {
            continue;
        }

        $program = $parsed->program;
        $checked = checkedProgramForIndexing($moduleName, $checkedPrograms, $prepared, $context);
        if ($checked !== null) {
            $checkedModuleNames[$moduleName] = true;
        }
        $exportFilter = docExportFilter($program);
        $unit = $prepared?->units[$moduleName] ?? null;
        $localFixity = $unit['localFixity'] ?? [];
        $effectiveFixity = $unit['fixity'] ?? [];
        $moduleSourcePath = relativeSourcePath($parsed->path, $rootPrefix);
        $moduleSource = $parsed->source;

        $entities = [];
        $modHref = modulePageName($moduleName) . '#' . anchorId($moduleName, $moduleName);
        $entities[] = new DocEntity(
            $moduleName,
            $moduleName,
            'module',
            null,
            moduleDocWithFixity($program->moduleDoc, $program->fixityDocs),
            null,
            $modHref,
        );

        foreach ($program->items as $item) {
            if ($item instanceof Ast\FunctionDecl) {
                if (! isExportedValue($exportFilter, $program, $item->name)) {
                    continue;
                }
                $entity = makeEntity(
                    $moduleName,
                    $item->name,
                    'value',
                    valueDocSignature($item->name, $item->type, $checked, $moduleSource),
                    nodeDoc($item->doc),
                    exportSectionForName($program, $item->name),
                    null,
                    'function',
                    declarationSourceLine($moduleSource, $item->name, $item->line),
                    $moduleSourcePath,
                    fixityForName($item->name, $localFixity, $effectiveFixity),
                );
                $entities[] = $entity;
                rememberCanonical($canonical, $entity);

                continue;
            }

            if ($item instanceof Ast\DataDecl) {
                if (! isExportedType($exportFilter, $item->name)) {
                    continue;
                }
                $declKind = $item->isNewtype ? 'newtype' : 'data';
                $entity = makeEntity(
                    $moduleName,
                    $item->name,
                    'type',
                    dataTypeHeadSignature($item),
                    nodeDoc($item->doc),
                    exportSectionForName($program, $item->name),
                    null,
                    $declKind,
                    declarationSourceLine($moduleSource, $item->name, $item->line),
                    $moduleSourcePath,
                );
                $entities[] = $entity;
                rememberCanonical($canonical, $entity);
                foreach ($item->constructors as $ctor) {
                    if (! isExportedCtor(
                        $exportFilter,
                        $program,
                        $item->name,
                        $ctor->name,
                        $checked?->constructorRenames ?? [],
                    )) {
                        continue;
                    }
                    $ctorEntity = makeEntity(
                        $moduleName,
                        $ctor->name,
                        'ctor',
                        constructorSignature($item, $ctor),
                        nodeDoc($ctor->doc),
                        exportSectionForName($program, $ctor->name),
                        $item->name,
                        'ctor',
                        $ctor->line,
                        $moduleSourcePath,
                    );
                    $entities[] = $ctorEntity;
                    rememberCanonical($canonical, $ctorEntity);
                }

                continue;
            }

            if ($item instanceof Ast\TypeSynonymDecl) {
                if (! isExportedType($exportFilter, $item->name)) {
                    continue;
                }
                $sig = 'type ' . $item->name
                    . (\count($item->params) > 0 ? ' ' . \implode(' ', $item->params) : '')
                    . ' = ' . surfaceTypeSignature($item->type);
                $entity = makeEntity(
                    $moduleName,
                    $item->name,
                    'type',
                    $sig,
                    nodeDoc($item->doc),
                    exportSectionForName($program, $item->name),
                    null,
                    'synonym',
                    declarationSourceLine($moduleSource, $item->name, $item->line),
                    $moduleSourcePath,
                );
                $entities[] = $entity;
                rememberCanonical($canonical, $entity);

                continue;
            }

            if ($item instanceof Ast\ClassDecl) {
                if (! isExportedType($exportFilter, $item->name)) {
                    continue;
                }
                $entity = makeEntity(
                    $moduleName,
                    $item->name,
                    'class',
                    classDeclHeader($item),
                    nodeDoc($item->doc),
                    exportSectionForName($program, $item->name),
                    null,
                    'class',
                    declarationSourceLine($moduleSource, $item->name, $item->line),
                    $moduleSourcePath,
                );
                $entities[] = $entity;
                rememberCanonical($canonical, $entity);
                foreach ($item->methods as $method) {
                    if (! isExportedValue($exportFilter, $program, $method->name)) {
                        continue;
                    }
                    $methodEntity = makeEntity(
                        $moduleName,
                        $method->name,
                        'value',
                        valueDocSignature($method->name, $method->type, $checked, $moduleSource),
                        nodeDoc($method->doc),
                        exportSectionForName($program, $method->name),
                        $item->name,
                        'method',
                        declarationSourceLine($moduleSource, $method->name),
                        $moduleSourcePath,
                        fixityForName($method->name, $localFixity, $effectiveFixity),
                    );
                    $entities[] = $methodEntity;
                    rememberCanonical($canonical, $methodEntity);
                }

                continue;
            }

            if ($item instanceof Ast\InstanceDecl) {
                $parent = instanceParentTypeName($item->head);

                if ($parent === null
                    || (! isExportedType($exportFilter, $item->class)
                        && ! isExportedType($exportFilter, $parent))
                ) {
                    continue;
                }

                $instName = instanceEntityName($item);
                $instEntity = makeEntity(
                    $moduleName,
                    $instName,
                    'instance',
                    instanceDeclSignature($item),
                    nodeDoc($item->doc),
                    null,
                    $parent,
                    'instance',
                    $item->line,
                    $moduleSourcePath,
                );
                $entities[] = $instEntity;

                continue;
            }

            if ($item instanceof Ast\ForeignTypeDecl) {
                if (! isExportedValue($exportFilter, $program, $item->name)) {
                    continue;
                }
                $entity = makeEntity(
                    $moduleName,
                    $item->name,
                    'foreign-type',
                    $item->name . ' = "' . $item->hostType . '"',
                    nodeDoc($item->doc),
                    exportSectionForName($program, $item->name),
                    null,
                    'foreign',
                    declarationSourceLine($moduleSource, $item->name, $item->line),
                    $moduleSourcePath,
                );
                $entities[] = $entity;
                rememberCanonical($canonical, $entity);

                continue;
            }

            if ($item instanceof Ast\ForeignTypeDecl) {
                if (! isExportedValue($exportFilter, $program, $item->name)) {
                    continue;
                }
                $entity = makeEntity(
                    $moduleName,
                    $item->name,
                    'foreign_type',
                    '',
                    nodeDoc($item->doc),
                    exportSectionForName($program, $item->name),
                    null,
                    'foreign',
                    declarationSourceLine($moduleSource, $item->name, $item->line),
                    $moduleSourcePath,
                );
                $entities[] = $entity;
                rememberCanonical($canonical, $entity);

                continue;
            }

            if ($item instanceof Ast\ForeignImportDecl) {
                if (! isExportedValue($exportFilter, $program, $item->name)) {
                    continue;
                }
                $entity = makeEntity(
                    $moduleName,
                    $item->name,
                    'foreign',
                    valueDocSignature($item->name, $item->type, $checked, $moduleSource),
                    nodeDoc($item->doc),
                    exportSectionForName($program, $item->name),
                    null,
                    'foreign',
                    declarationSourceLine($moduleSource, $item->name, $item->line),
                    $moduleSourcePath,
                );
                $entities[] = $entity;
                rememberCanonical($canonical, $entity);
            }
        }

        $sequence = exportListSequence($moduleSource, $program->exports ?? []);
        $exportSequences[$moduleName] = $sequence;
        foreach (moduleNamedChunkEntities($moduleName, $moduleSource, $moduleSourcePath, $sequence) as $chunkEntity) {
            $entities[] = $chunkEntity;
        }

        if (isSyntheticCompilerModuleName($moduleName)) {
            foreach (entitiesFromSyntheticUnit($moduleName, syntheticLocalTypes($moduleName)) as $entity) {
                $entities[] = $entity;
                rememberCanonical($canonical, $entity);
            }
        }

        unset($checked);

        $isSynthetic = isSyntheticCompilerModuleName($moduleName);
        $hasIndexedBody = \count($entities) > 1 || $program->fixityDocs !== [];
        if (! $isSynthetic && ! $hasIndexedBody && ($program->exports === null || $program->exports === [])) {
            continue;
        }

        $byModule[$moduleName] = $entities;
        foreach ($entities as $entity) {
            $all[] = $entity;
        }
    }

    if ($prepared !== null) {
        $context ?? throw new \RuntimeException(
            'documenting a prepared project needs the CompilationContext it was prepared with',
        );
        attachReexportAliases($canonical, $modules, $prepared, $checkedModuleNames, $context);
        syncCanonicalIntoByModule($byModule, $all, $canonical);
        addReexportModuleEntries($byModule, $canonical, $modules, $prepared, $all, $checkedModuleNames, $context);
    }

    orderModuleEntitiesByExportList($byModule, $modules, $exportSequences);
    \ksort($byModule);

    $search = searchEntitiesFromCanonical($canonical);
    foreach ($byModule as $entities) {
        foreach ($entities as $entity) {
            if ($entity->kind === 'module') {
                $search[] = $entity;
            }
        }
    }
    \usort($search, static fn (DocEntity $a, DocEntity $b): int => $a->module <=> $b->module ?: $a->name <=> $b->name);

    [$facadeBackends, $implFacades] = facadeBackendMaps($modules);

    releaseIndexedPrograms($modules, $checkedPrograms);

    return new DocIndex($byModule, $all, $search, $facadeBackends, $implFacades, $rootPrefix);
}

/**
 * Empty the programs an index was just built from.
 *
 * The index keeps strings, and pages render from it, so the tree each module was
 * documented from is dead the moment the index exists -- and it is by far the
 * largest thing a documentation pass holds: a library's typed AST runs to
 * hundreds of megabytes, because one derived instance body (a 15-tuple `compare`)
 * is tens of thousands of nodes. Keeping them resident made documenting base and
 * then a library that depends on it need more memory than the compiler does.
 *
 * @param array<string, ParsedModule> $modules
 * @param array<string, Ast\Program>  $checkedPrograms
 */
function releaseIndexedPrograms(array $modules, array $checkedPrograms = []): void
{
    $seen = [];
    $programs = [];
    foreach ($modules as $parsed) {
        $programs[] = $parsed->program;
    }
    foreach ($checkedPrograms as $checked) {
        if ($checked instanceof Ast\Program) {
            $programs[] = $checked;
        }
    }

    foreach ($programs as $program) {
        if (isset($seen[\spl_object_id($program)])) {
            continue;
        }
        $seen[\spl_object_id($program)] = true;
        $program->items = [];
        $program->core = null;
        $program->interface = null;
        $program->instanceEvidence = [];
        $program->exportedInferredSchemes = [];
    }
}

/**
 * Whether a module's source belongs to the root being documented, rather than a
 * library root it was type-checked against.
 *
 * `rootPrefix` is a documented root with a trailing separator, so this is a
 * prefix match. An empty prefix means the root is unknown, and nothing is
 * excluded. The comparison is spelled one way on every host: a path from the
 * filesystem keeps the host's separator, while a prepared root prefix is
 * canonical, so on Windows the two share no prefix until both are canonicalized
 * — and a documented module would be dropped as if it were a dependency's.
 */
function sourceUnderRoot(string $path, string $rootPrefix): bool
{
    return $rootPrefix === ''
        || $path === ''
        || \str_starts_with(canonicalSeparators($path), canonicalSeparators($rootPrefix));
}

/**
 * A module's source path with the documented root removed, spelled with `/` on
 * every host, or `null` when there is no path to speak of.
 *
 * The unit's path comes from `realpath` and so keeps the host's separator, while
 * the prepared root prefix is canonical: on Windows the prefix test fails and a
 * naive subtraction hands back the absolute `C:\…` path, which then names a
 * source page that is not the file's and links nowhere. `outputRelativePath` is
 * this rule spelled once — the artifact tree asks the same question about the
 * same two paths — so a path outside the root keeps its own structure instead of
 * losing characters to a prefix it does not have.
 */
function relativeSourcePath(string $path, string $rootPrefix): ?string
{
    if ($path === '') {
        return null;
    }

    return outputRelativePath($path, $rootPrefix);
}

/**
 * Documentation chunks written with Haddock's named-chunk syntax.
 *
 * @param list<array{kind: string, name: string, section: ?string, line: int}> $sequence
 * @return list<DocEntity>
 */
function moduleNamedChunkEntities(
    string $module,
    string $source,
    ?string $sourcePath,
    array $sequence,
): array {
    $sections = [];
    foreach ($sequence as $entry) {
        if ($entry['kind'] === 'chunk') {
            $sections[$entry['name']] ??= $entry['section'];
        }
    }
    if ($sections === []) {
        return [];
    }

    $chunks = extractNamedChunks($source);
    $entities = [];
    foreach ($sections as $name => $section) {
        $doc = $chunks[$name] ?? null;
        if ($doc === null) {
            continue;
        }
        $chunkName = '$' . $name;
        $entities[] = new DocEntity(
            $module,
            $chunkName,
            'chunk',
            null,
            $doc,
            $section,
            modulePageName($module) . '#' . anchorId($module, $chunkName),
            [],
            null,
            null,
            null,
            $sourcePath,
        );
    }

    return $entities;
}

function docScanSource(string $source): string
{
    return \str_replace(["\r\n", "\r"], "\n", $source);
}

/**
 * Consume a nested block comment at `$start` (`{-`).
 *
 * @return array{end: int, content: string}
 */
function scanDocBlockComment(string $source, int $length, int $start, int &$line): array
{
    $depth = 1;
    $i = $start + 2;
    while ($i < $length && $depth > 0) {
        $ch = $source[$i];
        if ($ch === "\n") {
            ++$line;
            ++$i;
        } elseif ($ch === '{' && $i + 1 < $length && $source[$i + 1] === '-') {
            ++$depth;
            $i += 2;
        } elseif ($ch === '-' && $i + 1 < $length && $source[$i + 1] === '}') {
            --$depth;
            $i += 2;
        } else {
            ++$i;
        }
    }
    $contentLength = $depth > 0 ? \max(0, $i - $start - 2) : \max(0, $i - $start - 4);

    return ['end' => $i, 'content' => \substr($source, $start + 2, $contentLength)];
}

/**
 * Skip a double-quoted string or a simple character literal at `$i`.
 * A promoted constructor tick (`'Foo`) is not a character literal.
 *
 * @param-out int $i
 * @param-out int $line
 */
function skipDocQuoted(string $source, int $length, int &$i, int &$line): bool
{
    $quote = $source[$i];
    if ($quote === '"') {
        ++$i;
        while ($i < $length) {
            $ch = $source[$i];
            if ($ch === '\\') {
                if ($i + 1 < $length && $source[$i + 1] === "\n") {
                    ++$line;
                }
                $i += 2;

                continue;
            }
            if ($ch === '"') {
                ++$i;

                return true;
            }
            if ($ch === "\n") {
                ++$line;
            }
            ++$i;
        }

        return true;
    }
    if ($quote !== "'") {
        return false;
    }
    if ($i + 3 < $length && $source[$i + 1] === '\\' && $source[$i + 3] === "'") {
        $i += 4;

        return true;
    }
    if ($i + 2 < $length && $source[$i + 2] === "'" && $source[$i + 1] !== "\n") {
        $i += 3;

        return true;
    }

    return false;
}

/** Replace block comments and quoted literals with spaces, keeping newlines and line comments. */
function maskDocNonLineComments(string $source, int $start = 0): string
{
    $masked = $source;
    $length = \strlen($source);
    $i = \max(0, $start);
    while ($i < $length) {
        $ch = $source[$i];
        if ($ch === '-' && $i + 1 < $length && $source[$i + 1] === '-') {
            $newline = \strpos($source, "\n", $i);
            if ($newline === false) {
                break;
            }
            $i = $newline;

            continue;
        }
        if ($ch === '{' && $i + 1 < $length && $source[$i + 1] === '-') {
            $commentStart = $i;
            $dummyLine = 0;
            $comment = scanDocBlockComment($source, $length, $i, $dummyLine);
            $i = $comment['end'];
            for ($k = $commentStart; $k < $i; ++$k) {
                if ($masked[$k] !== "\n") {
                    $masked[$k] = ' ';
                }
            }

            continue;
        }
        if ($ch === '"' || $ch === "'") {
            $stringStart = $i;
            $next = $i;
            $dummyLine = 0;
            if (skipDocQuoted($source, $length, $next, $dummyLine)) {
                $i = $next;
                for ($k = $stringStart; $k < $i; ++$k) {
                    if ($masked[$k] !== "\n") {
                        $masked[$k] = ' ';
                    }
                }

                continue;
            }
        }
        ++$i;
    }

    return $masked;
}

/**
 * Locate the module header export list and body in normalized source.
 *
 * @return array{exportRange: ?array{0: int, 1: int}, bodyOffset: int}
 */
function moduleLayoutNormalized(string $source): array
{
    $length = \strlen($source);
    $line = 1;
    $index = 0;
    $moduleSeen = false;
    $depth = 0;
    $startLine = null;
    $endLine = null;
    $bodyOffset = 0;

    while ($index < $length) {
        $ch = $source[$index];
        if ($ch === "\n") {
            ++$line;
            ++$index;

            continue;
        }
        if ($ch === '-' && $index + 1 < $length && $source[$index + 1] === '-') {
            $newline = \strpos($source, "\n", $index);
            if ($newline === false) {
                break;
            }
            $index = $newline;

            continue;
        }
        if ($ch === '{' && $index + 1 < $length && $source[$index + 1] === '-') {
            $comment = scanDocBlockComment($source, $length, $index, $line);
            $index = $comment['end'];

            continue;
        }
        if ($ch === '"' || $ch === "'") {
            $next = $index;
            if (skipDocQuoted($source, $length, $next, $line)) {
                $index = $next;

                continue;
            }
        }
        if (! $moduleSeen) {
            if (\substr($source, $index, 6) === 'module'
                && ($index === 0 || \preg_match('/[A-Za-z0-9_]/', $source[$index - 1]) !== 1)
                && ($index + 6 >= $length || \preg_match('/[A-Za-z0-9_]/', $source[$index + 6]) !== 1)
            ) {
                $moduleSeen = true;
                $index += 6;

                continue;
            }
            ++$index;

            continue;
        }
        if ($depth > 0) {
            if ($ch === '(') {
                ++$depth;
            } elseif ($ch === ')') {
                --$depth;
                if ($depth === 0) {
                    $endLine = $line;
                }
            }
            ++$index;

            continue;
        }
        if ($ch === '(') {
            $depth = 1;
            if ($startLine === null) {
                $startLine = $line;
            }
            ++$index;

            continue;
        }
        if (\substr($source, $index, 5) === 'where'
            && ($index === 0 || \preg_match('/[A-Za-z0-9_]/', $source[$index - 1]) !== 1)
            && ($index + 5 >= $length || \preg_match('/[A-Za-z0-9_]/', $source[$index + 5]) !== 1)
        ) {
            $bodyOffset = $index + 5;

            break;
        }
        ++$index;
    }

    $range = $startLine !== null && $endLine !== null ? [$startLine, $endLine] : null;

    return ['exportRange' => $range, 'bodyOffset' => $bodyOffset];
}

/** @return array<string, string> name => documentation text */
function extractNamedChunks(string $source): array
{
    $source = docScanSource($source);
    $layout = moduleLayoutNormalized($source);
    $chunks = [];
    $length = \strlen($source);
    $i = 0;
    $line = 1;
    $atLineStart = true;

    while ($i < $length) {
        $ch = $source[$i];
        if ($ch === "\n") {
            ++$line;
            ++$i;
            $atLineStart = true;

            continue;
        }
        if ($atLineStart) {
            if ($ch === ' ' || $ch === "\t") {
                ++$i;

                continue;
            }
            $atLineStart = false;
            if ($ch === '{' && $i + 1 < $length && $source[$i + 1] === '-') {
                $comment = scanDocBlockComment($source, $length, $i, $line);
                if (\preg_match('/^[ \t]*\$([A-Za-z0-9_]+)\b(.*)$/s', $comment['content'], $match) === 1) {
                    $doc = \trim($match[2]);
                    if ($doc !== '') {
                        $chunks[$match[1]] = $doc;
                    }
                }
                $i = $comment['end'];

                continue;
            }
        }
        if ($ch === '-' && $i + 1 < $length && $source[$i + 1] === '-') {
            $newline = \strpos($source, "\n", $i);
            if ($newline === false) {
                break;
            }
            $i = $newline;

            continue;
        }
        if ($ch === '{' && $i + 1 < $length && $source[$i + 1] === '-') {
            $comment = scanDocBlockComment($source, $length, $i, $line);
            $i = $comment['end'];

            continue;
        }
        if ($ch === '"' || $ch === "'") {
            $next = $i;
            if (skipDocQuoted($source, $length, $next, $line)) {
                $i = $next;

                continue;
            }
        }
        ++$i;
    }

    $body = \substr(maskDocNonLineComments($source, $layout['bodyOffset']), $layout['bodyOffset']);
    $current = null;
    $content = [];
    $flush = static function () use (&$chunks, &$current, &$content): void {
        if ($current !== null) {
            $doc = \trim(\implode("\n", $content));
            if ($doc !== '') {
                $chunks[$current] = $doc;
            }
        }
        $current = null;
        $content = [];
    };

    foreach (\explode("\n", $body) as $lineText) {
        if (\preg_match('/^[ \t]*--[ \t]*\$([A-Za-z0-9_]+)[ \t]*$/', $lineText, $match) === 1) {
            $flush();
            $current = $match[1];

            continue;
        }
        if ($current !== null && \preg_match('/^[ \t]*--(?:[ \t](.*))?$/', \rtrim($lineText), $lineMatch) === 1) {
            $content[] = $lineMatch[1] ?? '';

            continue;
        }
        $flush();
    }
    $flush();

    return $chunks;
}

/**
 * Exported names and named chunk references in source order.
 *
 * The parsed export list gives the names, sections, and lines. Named chunk
 * references are not tokens, so the export list text is scanned for them.
 *
 * @param list<array<string, mixed>> $exports
 * @return list<array{kind: string, name: string, section: ?string, line: int}>
 */
function exportListSequence(string $source, array $exports = []): array
{
    $entries = [];
    foreach ($exports as $export) {
        if (($export['name'] ?? '') !== '') {
            $entries[] = [
                'kind' => 'name',
                'name' => (string) $export['name'],
                'section' => isset($export['section']) ? (string) $export['section'] : null,
                'line' => (int) ($export['line'] ?? 0),
            ];
        }
    }

    $source = docScanSource($source);
    $range = moduleLayoutNormalized($source)['exportRange'];
    if ($range !== null) {
        [$startLine, $endLine] = $range;
        $lines = \explode("\n", maskDocNonLineComments($source, 0));
        $section = null;
        for ($line = $startLine; $line <= $endLine; ++$line) {
            $trimmed = \trim($lines[$line - 1] ?? '');
            if (\preg_match('/^--\s*\*+\s*(.*)$/', $trimmed, $sectionMatch) === 1) {
                $section = \trim($sectionMatch[1]);
            } elseif (\preg_match('/^--\s*\$([A-Za-z0-9_]+)/', $trimmed, $chunkMatch) === 1) {
                $entries[] = [
                    'kind' => 'chunk',
                    'name' => $chunkMatch[1],
                    'section' => $section,
                    'line' => $line,
                ];
            }
        }
    }

    \usort($entries, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);

    return $entries;
}

/**
 * Put each module's entities in export-list order, as Haddock documents them.
 *
 * @param array<string, list<DocEntity>> $byModule
 * @param array<string, ParsedModule> $modules
 * @param array<string, list<array{kind: string, name: string, section: ?string, line: int}>> $sequences
 */
function orderModuleEntitiesByExportList(array &$byModule, array $modules, array $sequences = []): void
{
    foreach ($byModule as $moduleName => &$entities) {
        $parsed = $modules[$moduleName] ?? null;
        if ($parsed === null) {
            continue;
        }
        $sequence = $sequences[$moduleName] ?? exportListSequence($parsed->source, $parsed->program->exports ?? []);
        if ($sequence === []) {
            continue;
        }

        $nameRanks = [];
        $chunkRanks = [];
        foreach ($sequence as $position => $entry) {
            if ($entry['kind'] === 'chunk') {
                $chunkRanks[$entry['name']] ??= $position;
            } else {
                $nameRanks[$entry['name']] ??= $position;
            }
        }

        $ranked = [];
        foreach ($entities as $index => $entity) {
            if ($entity->kind === 'module' && $entity->name === $moduleName) {
                $rank = -1;
            } elseif ($entity->kind === 'module') {
                $rank = $nameRanks[$entity->name] ?? (1000000 + $index);
            } elseif ($entity->kind === 'chunk') {
                $rank = $chunkRanks[\ltrim($entity->name, '$')] ?? (1000000 + $index);
            } elseif ($entity->parentName !== null) {
                $rank = $nameRanks[$entity->parentName] ?? $nameRanks[$entity->name] ?? (1000000 + $index);
            } else {
                $rank = $nameRanks[$entity->name] ?? (1000000 + $index);
            }
            $ranked[] = ['rank' => $rank, 'index' => $index, 'entity' => $entity];
        }

        \usort(
            $ranked,
            static fn (array $a, array $b): int => $a['rank'] <=> $b['rank'] ?: $a['index'] <=> $b['index'],
        );
        $entities = \array_map(static fn (array $row): DocEntity => $row['entity'], $ranked);
    }
}

function declarationSourceLine(string $source, string $name, int $fallback = 0): int
{
    if ($fallback > 0) {
        return $fallback;
    }

    $pattern = docSourceNamePattern($name);
    $lineNo = 1;
    foreach (\preg_split('/\r\n|\n|\r/', $source) ?: [] as $line) {
        if (\preg_match('/^\s*' . $pattern . '\s*::/', $line) === 1
            || \preg_match('/^\s*' . $pattern . '\s*,/', $line) === 1
            || \preg_match('/,\s*' . $pattern . '\s*::/', $line) === 1
            || \preg_match('/,\s*' . $pattern . '\s*,/', $line) === 1) {
            return $lineNo;
        }
        ++$lineNo;
    }

    return $fallback;
}

function docSourceNamePattern(string $name): string
{
    if (\preg_match('/^\w+$/', $name) === 1) {
        return \preg_quote($name, '/');
    }

    return '\(' . \preg_quote($name, '/') . '\)';
}

function signatureFromSource(string $source, string $name): ?string
{
    $pattern = docSourceNamePattern($name);
    $lines = \preg_split('/\r\n|\n|\r/', $source) ?: [];
    $lineCount = \count($lines);
    for ($i = 0; $i < $lineCount; ++$i) {
        $line = $lines[$i];
        $matched = null;
        if (\preg_match('/^\s*' . $pattern . '\s*::\s*(.*)$/', $line, $match) === 1) {
            $matched = $match[1];
        } elseif (\preg_match('/,\s*' . $pattern . '\s*::\s*(.*)$/', $line, $match) === 1) {
            $matched = $match[1];
        }
        if ($matched === null) {
            continue;
        }

        $typePart = \rtrim($matched);
        while ($i + 1 < $lineCount && signatureTypeContinues($typePart)) {
            ++$i;
            $typePart .= ' ' . \trim($lines[$i]);
        }

        return $name . ' :: ' . $typePart;
    }

    return null;
}

function signatureTypeContinues(string $typePart): bool
{
    $paren = 0;
    $bracket = 0;
    foreach (\str_split($typePart) as $ch) {
        if ($ch === '(') {
            ++$paren;
        } elseif ($ch === ')') {
            --$paren;
        } elseif ($ch === '[') {
            ++$bracket;
        } elseif ($ch === ']') {
            --$bracket;
        }
    }

    return $paren > 0 || $bracket > 0 || \str_ends_with(\rtrim($typePart), '=>');
}

/**
 * @param array<string, array{assoc: string, prec: int}> $localFixity
 * @param array<string, array{assoc: string, prec: int}> $effectiveFixity
 */
function fixityForName(string $name, array $localFixity, array $effectiveFixity): ?string
{
    $info = $localFixity[$name] ?? $effectiveFixity[$name] ?? null;
    if ($info === null) {
        return null;
    }

    return $info['assoc'] . ' ' . (string) $info['precedence'];
}

function valueDocSignature(
    string $name,
    ?Ast\TypeNode $annotated,
    ?Ast\Program $checked,
    ?string $source = null,
): ?string {
    $base = null;

    if ($checked !== null && isset($checked->exportedInferredSchemes[$name])) {
        $base = $name . ' :: ' . schemeToString($checked->exportedInferredSchemes[$name]);
    } elseif ($annotated !== null && $source !== null && astTypeUsesDictEncoding($annotated)) {
        $base = signatureFromSource($source, $name);
    }

    if ($base === null && $annotated !== null) {
        $surface = surfaceTypeSignature($annotated);
        $base = $surface !== null ? $name . ' :: ' . $surface : null;
    } elseif ($base === null && $checked !== null) {
        foreach ($checked->items as $item) {
            if ($item instanceof Ast\FunctionDecl && $item->name === $name && $item->type !== null) {
                $surface = surfaceTypeSignature($item->type);
                $base = $surface !== null ? $name . ' :: ' . $surface : null;

                break;
            }
        }
    }

    return $base;
}

/** @param array<string, DocEntity> $canonical */
function rememberCanonical(array &$canonical, DocEntity $entity): void
{
    if ($entity->kind === 'module') {
        return;
    }

    $canonical[canonicalKey($entity)] = $entity;
}

function canonicalKey(DocEntity $entity): string
{
    return $entity->module . "\0" . $entity->kind . "\0" . $entity->name;
}

/**
 * @param array<string, DocEntity> $canonical
 * @param array<string, ParsedModule> $modules
 */
function attachReexportAliases(
    array &$canonical,
    array $modules,
    PreparedProject $prepared,
    array $checkedPrograms,
    CompilationContext $context,
): void {
    $units = $prepared->units;
    foreach ($modules as $moduleName => $_parsed) {
        if (! isset($units[$moduleName])) {
            continue;
        }

        $unit = $units[$moduleName];
        $exports = collectExportsForDocs(
            $unit['program'],
            $unit['localTypes'] ?? [],
            $units,
            $moduleName,
            $checkedPrograms,
        );
        if ($exports === null) {
            continue;
        }

        foreach ($exports['env'] as $name => $_scheme) {
            $home = canonicalValueForReexport(
                $name,
                $unit['program'],
                $units,
                $exports,
                $canonical,
            );
            if ($home === null) {
                continue;
            }

            $key = canonicalKey($home);
            if (! isset($canonical[$key])) {
                continue;
            }

            $entity = $canonical[$key];
            $aliases = \array_values(\array_unique([...$entity->aliases, $moduleName]));
            $canonical[$key] = copyDocEntity($entity, ['aliases' => $aliases]);
        }

        foreach (['data', 'typeSynonyms'] as $bucket) {
            foreach ($exports[$bucket] ?? [] as $name => $_info) {
                $home = canonicalTypeForReexport(
                    $name,
                    $unit['program'],
                    $units,
                    $exports,
                    $canonical,
                );
                if ($home === null) {
                    continue;
                }

                $key = canonicalKey($home);
                if (! isset($canonical[$key])) {
                    continue;
                }

                $entity = $canonical[$key];
                $aliases = \array_values(\array_unique([...$entity->aliases, $moduleName]));
                $canonical[$key] = copyDocEntity($entity, ['aliases' => $aliases]);
            }
        }

        attachClassReexportAliases($canonical, $unit['program'], $moduleName);
    }
}

/**
 * @param array<string, list<DocEntity>> $byModule
 * @param array<string, DocEntity> $canonical
 * @param array<string, ParsedModule> $modules
 * @param list<DocEntity> $all
 */
function addReexportModuleEntries(
    array &$byModule,
    array $canonical,
    array $modules,
    PreparedProject $prepared,
    array &$all,
    array $checkedPrograms,
    CompilationContext $context,
): void {
    $units = $prepared->units;
    foreach ($modules as $moduleName => $_parsed) {
        if (! isset($units[$moduleName], $byModule[$moduleName])) {
            continue;
        }

        $unit = $units[$moduleName];
        $exports = collectExportsForDocs(
            $unit['program'],
            $unit['localTypes'] ?? [],
            $units,
            $moduleName,
            $checkedPrograms,
        );
        if ($exports === null) {
            continue;
        }

        $extra = [];
        $existing = [];
        foreach ($byModule[$moduleName] as $entity) {
            if ($entity->kind !== 'module') {
                $existing[$entity->name] = true;
            }
        }

        foreach ($exports['env'] as $name => $_scheme) {
            if (isset($existing[$name])) {
                continue;
            }
            $home = canonicalValueForReexport(
                $name,
                $unit['program'],
                $units,
                $exports,
                $canonical,
            );
            if ($home === null) {
                continue;
            }

            appendReexportedEntity(
                $home,
                $moduleName,
                $byModule,
                exportSectionForName($unit['program'], $name),
                $extra,
                $existing,
            );
        }

        foreach (['data', 'typeSynonyms'] as $bucket) {
            foreach ($exports[$bucket] ?? [] as $name => $_info) {
                if (isset($existing[$name])) {
                    continue;
                }
                $home = canonicalTypeForReexport(
                    $name,
                    $unit['program'],
                    $units,
                    $exports,
                    $canonical,
                );
                if ($home === null) {
                    continue;
                }
                appendReexportedEntity(
                    $home,
                    $moduleName,
                    $byModule,
                    exportSectionForName($unit['program'], $name),
                    $extra,
                    $existing,
                );
            }
        }

        foreach (reexportedClassHomes($unit['program'], $canonical, $moduleName) as $home) {
            if (isset($existing[$home->name])) {
                continue;
            }
            appendReexportedEntity(
                $home,
                $moduleName,
                $byModule,
                exportSectionForName($unit['program'], $home->name),
                $extra,
                $existing,
            );
        }

        if ($extra === []) {
            continue;
        }

        $merged = [...$byModule[$moduleName], ...$extra];
        \usort($merged, static fn (DocEntity $a, DocEntity $b): int => $a->name <=> $b->name);
        $byModule[$moduleName] = $merged;
        foreach ($extra as $entity) {
            $all[] = $entity;
        }
    }
}

/**
 * @param array<string, DocEntity> $canonical
 * @return list<DocEntity>
 */
function searchEntitiesFromCanonical(array $canonical): array
{
    $entities = \array_values($canonical);
    \usort($entities, static fn (DocEntity $a, DocEntity $b): int => $a->module <=> $b->module ?: $a->name <=> $b->name);

    return $entities;
}

/**
 * @param list<array{doc: string, operators: list<string>, assoc: string, prec: int}> $fixityDocs
 */
function moduleDocWithFixity(?string $moduleDoc, array $fixityDocs): ?string
{
    $parts = [];
    if ($moduleDoc !== null && $moduleDoc !== '') {
        $parts[] = $moduleDoc;
    }

    foreach ($fixityDocs as $entry) {
        $ops = \implode(', ', $entry['operators']);
        $header = $entry['assoc'] . ' ' . $entry['precedence'] . ' ' . $ops;
        $doc = \trim($entry['doc'] ?? '');
        $parts[] = $doc !== '' ? $doc . "\n\n" . $header : $header;
    }

    if ($parts === []) {
        return null;
    }

    return \implode("\n\n", $parts);
}

/**
 * @param array<string, list<DocEntity>> $byModule
 * @param list<DocEntity> $all
 * @param array<string, DocEntity> $canonical
 */
function syncCanonicalIntoByModule(array &$byModule, array &$all, array $canonical): void
{
    $allByKey = [];
    foreach ($all as $index => $entity) {
        $allByKey[canonicalKey($entity)] = $index;
    }

    foreach ($byModule as $moduleName => $entities) {
        $updated = [];
        foreach ($entities as $entity) {
            $key = canonicalKey($entity);
            $updated[] = $canonical[$key] ?? $entity;
            if (isset($allByKey[$key])) {
                $all[$allByKey[$key]] = $canonical[$key] ?? $entity;
            }
        }
        $byModule[$moduleName] = $updated;
    }
}

function nodeDoc(?string $doc): ?string
{
    return ($doc !== null && $doc !== '') ? $doc : null;
}

function exportSectionForName(Ast\Program $program, string $name): ?string
{
    if ($program->exports === null) {
        return null;
    }

    foreach ($program->exports as $item) {
        if (($item['name'] ?? '') !== $name) {
            continue;
        }
        if (isset($item['section'])) {
            return (string) $item['section'];
        }
    }

    return null;
}

/** @return list<string> */
function reexportedClassNames(Ast\Program $program): array
{
    $local = [];
    foreach ($program->items as $item) {
        if ($item instanceof Ast\ClassDecl) {
            $local[$item->name] = true;
        }
    }

    $names = [];
    foreach ($program->exports ?? [] as $item) {
        if (($item['tag'] ?? '') !== 'type') {
            continue;
        }
        $name = $item['name'];
        if (! isset($local[$name])) {
            $names[] = $name;
        }
    }

    return $names;
}

/**
 * @param array<string, DocEntity> $canonical
 * @return list<DocEntity>
 */
function reexportedClassHomes(Ast\Program $program, array $canonical, string $facadeModule): array
{
    $classesByName = [];
    foreach ($canonical as $entity) {
        if ($entity->kind === 'class') {
            $classesByName[$entity->name] = $entity;
        }
    }

    $homes = [];
    foreach (reexportedClassNames($program) as $name) {
        $home = $classesByName[$name] ?? null;
        if ($home === null || $home->module === $facadeModule) {
            continue;
        }
        $homes[] = $home;
    }

    return $homes;
}

/** @param array<string, DocEntity> $canonical */
function attachClassReexportAliases(array &$canonical, Ast\Program $program, string $facadeModule): void
{
    foreach (reexportedClassHomes($program, $canonical, $facadeModule) as $home) {
        $key = canonicalKey($home);
        if (! isset($canonical[$key])) {
            continue;
        }

        $entity = $canonical[$key];
        $aliases = \array_values(\array_unique([...$entity->aliases, $facadeModule]));
        $canonical[$key] = copyDocEntity($entity, ['aliases' => $aliases]);
    }
}

function makeEntity(
    string $module,
    string $name,
    string $kind,
    ?string $signature,
    ?string $doc,
    ?string $section,
    ?string $parentName = null,
    ?string $declKind = null,
    ?int $sourceLine = null,
    ?string $sourcePath = null,
    ?string $fixity = null,
): DocEntity {
    $href = entityHref($module, $name, $declKind, $parentName);

    return new DocEntity(
        $module,
        $name,
        $kind,
        $signature,
        $doc,
        $section,
        $href,
        [],
        $parentName,
        $declKind,
        $sourceLine,
        $sourcePath,
        $fixity,
    );
}

/**
 * @param array<string, mixed> $overrides
 */
function copyForReexport(DocEntity $entity, string $facadeModule, ?string $section): DocEntity
{
    return copyDocEntity($entity, [
        'module' => $facadeModule,
        'href' => entityHref($facadeModule, $entity->name, $entity->declKind, $entity->parentName),
        'section' => $section ?? $entity->section,
        'aliases' => \array_values(\array_diff($entity->aliases, [$facadeModule])),
    ]);
}

/**
 * @param list<DocEntity> $extra
 * @param array<string, bool> $existing
 * @param array<string, list<DocEntity>> $byModule
 */
function appendReexportedEntity(
    DocEntity $home,
    string $facadeModule,
    array $byModule,
    ?string $section,
    array &$extra,
    array &$existing,
): void {
    foreach (reexportEntityBundle($home, $facadeModule, $byModule, $section) as $entity) {
        if (isset($existing[$entity->name]) && $entity->parentName === null) {
            continue;
        }
        $extra[] = $entity;
        if ($entity->parentName === null) {
            $existing[$entity->name] = true;
        }
    }
}

/**
 * @param array<string, list<DocEntity>> $byModule
 * @return list<DocEntity>
 */
function reexportEntityBundle(
    DocEntity $home,
    string $facadeModule,
    array $byModule,
    ?string $section,
): array {
    $bundle = [copyForReexport($home, $facadeModule, $section)];
    if (! \in_array($home->kind, ['type', 'class'], true)) {
        return $bundle;
    }

    foreach ($byModule[$home->module] ?? [] as $child) {
        if ($child->parentName !== $home->name || $child->module !== $home->module) {
            continue;
        }
        $bundle[] = copyForReexport($child, $facadeModule, null);
    }

    return $bundle;
}

function entityHrefMatchesModule(DocEntity $entity): bool
{
    return \str_starts_with($entity->href, modulePageName($entity->module));
}

function copyDocEntity(DocEntity $entity, array $overrides = []): DocEntity
{
    return new DocEntity(
        $overrides['module'] ?? $entity->module,
        $overrides['name'] ?? $entity->name,
        $overrides['kind'] ?? $entity->kind,
        \array_key_exists('signature', $overrides) ? $overrides['signature'] : $entity->signature,
        \array_key_exists('doc', $overrides) ? $overrides['doc'] : $entity->doc,
        \array_key_exists('section', $overrides) ? $overrides['section'] : $entity->section,
        $overrides['href'] ?? $entity->href,
        $overrides['aliases'] ?? $entity->aliases,
        \array_key_exists('parentName', $overrides) ? $overrides['parentName'] : $entity->parentName,
        \array_key_exists('declKind', $overrides) ? $overrides['declKind'] : $entity->declKind,
        \array_key_exists('sourceLine', $overrides) ? $overrides['sourceLine'] : $entity->sourceLine,
        \array_key_exists('sourcePath', $overrides) ? $overrides['sourcePath'] : $entity->sourcePath,
        \array_key_exists('fixity', $overrides) ? $overrides['fixity'] : $entity->fixity,
    );
}

/**
 * The entities of a machine module's compiler-owned kernel.
 *
 * @param array<string, mixed> $localTypes a `syntheticLocalTypes()` table
 * @return list<DocEntity>
 */
function entitiesFromSyntheticUnit(string $moduleName, array $localTypes): array
{
    $entities = [];
    $typeNames = \array_keys($localTypes['data'] ?? []);
    \sort($typeNames);

    foreach ($typeNames as $typeName) {
        $info = $localTypes['data'][$typeName] ?? [];
        $constructors = \is_array($info['constructors'] ?? null) ? $info['constructors'] : [];
        $entities[] = makeEntity(
            $moduleName,
            $typeName,
            'type',
            $constructors === []
                ? 'primitive type ' . $typeName
                : 'data ' . $typeName . ' = ' . \implode(' | ', \array_keys($constructors)),
            null,
            null,
            null,
            $constructors === [] ? 'primtype' : 'data',
        );

        foreach (\array_keys($constructors) as $constructor) {
            $entities[] = makeEntity(
                $moduleName,
                $constructor,
                'ctor',
                $constructor . ' :: ' . $typeName,
                null,
                null,
                $typeName,
                'ctor',
            );
        }
    }

    foreach ($localTypes['typeSynonyms'] ?? [] as $name => $info) {
        $rhs = $info['rhs'] ?? null;
        $entities[] = makeEntity(
            $moduleName,
            $name,
            'type',
            'type ' . $name . ' = ' . ($rhs instanceof Ast\TypeNode ? surfaceTypeSignature($rhs) : '?'),
            null,
            null,
            null,
            'synonym',
        );
    }

    $constructors = [];
    foreach ($localTypes['data'] ?? [] as $info) {
        foreach (\array_keys(\is_array($info['constructors'] ?? null) ? $info['constructors'] : []) as $name) {
            $constructors[$name] = true;
        }
    }

    $valueNames = \array_keys($localTypes['env'] ?? []);
    \sort($valueNames);
    foreach ($valueNames as $name) {
        if (isset($constructors[$name])) {
            continue;
        }
        $scheme = $localTypes['env'][$name] ?? null;
        if (! $scheme instanceof Scheme) {
            continue;
        }
        $entities[] = makeEntity(
            $moduleName,
            $name,
            'primop',
            $name . ' :: ' . schemeToString($scheme),
            null,
            null,
            null,
            'primop',
        );
    }

    return $entities;
}

function entityHref(
    string $module,
    string $name,
    ?string $declKind = null,
    ?string $parentName = null,
): string {
    return modulePageName($module) . '#' . entityAnchorId($module, $name, $declKind, $parentName);
}

function modulePageName(string $moduleName): string
{
    return \str_replace('.', '-', $moduleName) . '.html';
}

/** @return array<string, mixed> */
function entityToSearchRow(DocEntity $entity): array
{
    return [
        'module' => $entity->module,
        'name' => $entity->name,
        'kind' => $entity->kind,
        'signature' => $entity->signature,
        'doc' => $entity->doc,
        'section' => $entity->section,
        'href' => $entity->href,
        'aliases' => $entity->aliases,
    ];
}

/**
 * Browser-facing search payload (no per-module duplicate blob).
 *
 * @return array{version: int, revision: string, search: list<array<string, mixed>>}
 */
function searchIndexToJson(DocIndex $index): array
{
    $search = [];
    foreach ($index->search as $entity) {
        $search[] = entityToSearchRow($entity);
    }

    return [
        'version' => docIndexSchemaVersion(),
        'revision' => searchIndexRevision($search),
        'search' => $search,
    ];
}

/** @param list<array<string, mixed>> $search */
function searchIndexRevision(array $search): string
{
    $payload = \json_encode($search, JSON_UNESCAPED_UNICODE);

    return \hash('crc32b', $payload !== false ? $payload : '');
}

/**
 * @return array{
 *   version: int,
 *   modules: array<string, list<array<string, mixed>>>,
 *   search: list<array<string, mixed>>,
 *   facadeBackends: array<string, array<string, string>>,
 *   implFacades: array<string, array{backend: string, facade: string}>,
 *   rootPrefix: string
 * }
 */
function indexToJson(DocIndex $index): array
{
    $modules = [];
    foreach ($index->byModule as $moduleName => $entities) {
        $rows = [];
        foreach ($entities as $entity) {
            $rows[] = [
                'module' => $entity->module,
                'name' => $entity->name,
                'kind' => $entity->kind,
                'signature' => $entity->signature,
                'doc' => $entity->doc,
                'section' => $entity->section,
                'href' => $entity->href,
                'aliases' => $entity->aliases,
                'parentName' => $entity->parentName,
                'declKind' => $entity->declKind,
                'sourceLine' => $entity->sourceLine,
                'sourcePath' => $entity->sourcePath,
                'fixity' => $entity->fixity,
            ];
        }
        $modules[$moduleName] = $rows;
    }

    $search = [];
    foreach ($index->search as $entity) {
        $search[] = entityToSearchRow($entity);
    }

    return ['version' => docIndexSchemaVersion(), 'modules' => $modules, 'search' => $search,
        'facadeBackends' => $index->facadeBackends,
        'implFacades' => $index->implFacades,
        'rootPrefix' => $index->rootPrefix];
}

/**
 * @param array{
 *   version: int,
 *   modules: array<string, list<array<string, mixed>>>,
 *   search?: list<array<string, mixed>>,
 *   facadeBackends?: array<string, array<string, string>>,
 *   implFacades?: array<string, array{backend: string, facade: string}>,
 *   rootPrefix?: string
 * } $data
 */
function indexFromJson(array $data): DocIndex
{
    $byModule = [];
    $all = [];
    foreach ($data['modules'] as $moduleName => $rows) {
        $entities = [];
        foreach ($rows as $row) {
            $entity = entityFromRow($row);
            $entities[] = $entity;
            $all[] = $entity;
        }
        $byModule[$moduleName] = $entities;
    }

    $search = [];
    foreach ($data['search'] ?? [] as $row) {
        $search[] = entityFromRow($row);
    }

    return new DocIndex(
        $byModule,
        $all,
        $search,
        isset($data['facadeBackends']) && \is_array($data['facadeBackends'])
            ? normalizeFacadeBackends($data['facadeBackends'])
            : [],
        isset($data['implFacades']) && \is_array($data['implFacades'])
            ? normalizeImplFacades($data['implFacades'])
            : [],
        isset($data['rootPrefix']) && \is_string($data['rootPrefix']) ? $data['rootPrefix'] : '',
    );
}

/** @param array<mixed, mixed> $raw @return array<string, array<string, string>> */
function normalizeFacadeBackends(array $raw): array
{
    $out = [];
    foreach ($raw as $facade => $map) {
        if (! \is_string($facade) || ! \is_array($map)) {
            continue;
        }
        $backends = [];
        foreach ($map as $backend => $impl) {
            if (\is_string($backend) && \is_string($impl)) {
                $backends[$backend] = $impl;
            }
        }
        if ($backends !== []) {
            $out[$facade] = $backends;
        }
    }

    return $out;
}

/** @param array<mixed, mixed> $raw @return array<string, array{facade: string, backend: string}> */
function normalizeImplFacades(array $raw): array
{
    $out = [];
    foreach ($raw as $impl => $info) {
        if (! \is_string($impl) || ! \is_array($info)) {
            continue;
        }
        $facade = $info['facade'] ?? null;
        $backend = $info['backend'] ?? null;
        if (\is_string($facade) && \is_string($backend)) {
            $out[$impl] = ['facade' => $facade, 'backend' => $backend];
        }
    }

    return $out;
}

/** @param array<string, mixed> $row */
function entityFromRow(array $row): DocEntity
{
    return new DocEntity(
        (string) $row['module'],
        (string) $row['name'],
        (string) $row['kind'],
        isset($row['signature']) ? (string) $row['signature'] : null,
        isset($row['doc']) ? (string) $row['doc'] : null,
        isset($row['section']) ? (string) $row['section'] : null,
        (string) $row['href'],
        isset($row['aliases']) && \is_array($row['aliases'])
            ? \array_values(\array_map('strval', $row['aliases']))
            : [],
        isset($row['parentName']) ? (string) $row['parentName'] : null,
        isset($row['declKind']) ? (string) $row['declKind'] : null,
        isset($row['sourceLine']) ? (int) $row['sourceLine'] : null,
        isset($row['sourcePath']) ? (string) $row['sourcePath'] : null,
        isset($row['fixity']) ? (string) $row['fixity'] : null,
    );
}

/**
 * The index file one documented tree writes under this context.
 *
 * The context is the one the caller declared — target, purpose, entries and
 * roots — not one extended with the sources the closure happened to resolve:
 * the index carries its own source fingerprint, so the file it writes must not
 * move when a header-only edit changes the closure. `sources` is the one input
 * that cannot be here: the documented closure is a function of the input path
 * and the roots, so a caller that happened to analyse another file first would
 * otherwise move the index and rebuild it — for the language server, which
 * seeds this from the standard library and analyses a file per request, that
 * was a full index build per analysis.
 */
function indexCachePath(string $inputPath, array $libDirs, CompilationContext $context): string
{
    $resolvedLibDirs = resolveLibraryDirs($libDirs);
    $key = \hash(
        'xxh3',
        $inputPath . '|' . \implode(',', $resolvedLibDirs) . '|docs-v' . docIndexSchemaVersion()
            . '|' . $context->inputsKey(),
    );

    return compileDir() . '/docs-index/' . \substr($key, 0, 16) . '.json';
}

function loadOrBuildIndex(
    string $inputPath,
    array $libDirs,
    CompilationContext $context,
    bool $rebuild = false,
    ?string &$sourceFingerprint = null,
): DocIndex {
    $docClosure = resolveDocFileClosure($inputPath, $libDirs, $context->backendId);
    $files = $docClosure[1];
    $mtimeFingerprint = docSourceFingerprintMtime($files);
    $cachePath = indexCachePath($inputPath, $libDirs, $context);
    $context = $context->withSources($files);
    if (! $rebuild && \is_file($cachePath)) {
        $raw = \file_get_contents($cachePath);
        if (\is_string($raw)) {
            $data = \json_decode($raw, true);
            if (\is_array($data) && ($data['version'] ?? 0) === docIndexSchemaVersion()) {
                $cachedSource = (string) ($data['sourceFingerprint'] ?? '');
                if (($data['mtimeFingerprint'] ?? '') === $mtimeFingerprint
                    || $cachedSource === docSourceFingerprint($files)) {
                    try {
                        $index = indexFromJson($data);
                        $sourceFingerprint = $cachedSource !== ''
                            ? $cachedSource
                            : docSourceFingerprint($files);

                        return $index;
                    } catch (\Throwable) {
                    }
                }
            }
        }
    }

    $contentFingerprint = docSourceFingerprint($files);
    $sourceFingerprint = $contentFingerprint;

    $project = loadDocProject($inputPath, $context, $libDirs, $docClosure);
    $prepared = $project['prepared'];
    $modules = $project['modules'];
    \fwrite(STDERR, 'mogdoc: loaded ' . \count($modules) . " module(s)\n");
    \fwrite(STDERR, 'mogdoc: type-checked ' . \count($prepared->checked) . " module(s)\n");
    $index = buildIndex($modules, $prepared->checked, $prepared, docRootFor($inputPath), $context);
    \fwrite(STDERR, 'mogdoc: indexed ' . \count($index->search) . " searchable entries\n");
    $payload = \json_encode(
        [
            ...indexToJson($index),
            'mtimeFingerprint' => $mtimeFingerprint,
            'sourceFingerprint' => $contentFingerprint,
        ],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
    );
    if ($payload !== false) {
        atomicWrite($cachePath, $payload);
    }

    return $index;
}
