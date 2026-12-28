<?php declare(strict_types=1);

namespace Moggi\Modules;

use Moggi\Semantics\TypeExpr\Scheme;
use Moggi\Semantics\Types\TypeError;
use Moggi\Syntax\Ast;

use function Moggi\Errors\appendDidYouMean;
use function Moggi\Semantics\Types\ambiguousImportMessage;
use function Moggi\Syntax\exportedChildrenSpec;
use function Moggi\Syntax\isConstructorName;
use function Moggi\Syntax\surfaceConstructorAlias;

function moduleNameToNamespace(string $moduleName): string
{
    $parts = \explode('.', $moduleName);

    return \implode('\\', $parts);
}

/** Backend-neutral cross-module symbol: `Data.String::unpack`. */
function resolvedSymbol(string $moduleName, string $name): string
{
    return $moduleName . '::' . $name;
}

/** @return ?array{module: string, name: string} */
function parseResolvedSymbol(string $resolved): ?array
{
    $pos = \strpos($resolved, '::');
    if ($pos === false) {
        return null;
    }

    return [
        'module' => \substr($resolved, 0, $pos),
        'name' => \substr($resolved, $pos + 2),
    ];
}

/**
 * Is this a `Module::name` symbol, or an already-qualified `Module\name` path?
 *
 * A bare operator can contain a backslash of its own (`Data.List`'s list
 * difference, `\\`), so "contains a backslash" is not enough: what precedes the
 * last backslash has to look like a module path, or `(\\)` gets split in half.
 */
function isQualifiedSymbol(string $name): bool
{
    if (\str_contains($name, '::')) {
        return true;
    }
    if (! \str_contains($name, '\\')) {
        return false;
    }

    $prefix = \substr($name, 0, (int) \strrpos($name, '\\'));

    return $prefix !== ''
        && \preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\[A-Za-z_][A-Za-z0-9_]*)*$/', $prefix) === 1;
}

/**
 * Per-module export memo, keyed by what actually decides a module's exports.
 *
 * Exports are a function of the module's own tree and of the trees it imports — which is what the
 * module's content key is the Merkle over — plus the backend whose facade half it compiles with.
 * Keyed that way an entry stays valid for the next project in the process, which is where the reuse
 * pays: a worker compiles hundreds of unrelated fixtures over one standard library, and every one
 * of them asks for the same modules' exports. It cannot answer with a stale result for a module
 * re-checked in this process, because a re-check changes the content key.
 *
 * The memo is bounded and evicts least-recently-used: the entries are worth keeping only while the
 * same modules keep coming back, and a worker must not grow this without limit.
 */
final class ExportsCache
{
    /** @var array<string, array<string, mixed>> */
    private static array $entries = [];

    private const MAX_ENTRIES = 256;

    /** @return ?array<string, mixed> */
    public static function get(string $key): ?array
    {
        $exports = self::$entries[$key] ?? null;
        if ($exports !== null) {
            unset(self::$entries[$key]);
            self::$entries[$key] = $exports;
        }

        return $exports;
    }

    /** @param array<string, mixed> $exports */
    public static function remember(string $key, array $exports): void
    {
        unset(self::$entries[$key]);
        self::$entries[$key] = $exports;
        while (\count(self::$entries) > self::MAX_ENTRIES) {
            \array_shift(self::$entries);
        }
    }

    public static function clear(): void
    {
        self::$entries = [];
    }
}

/**
 * @param array{env: array<string, mixed>, data: array<string, mixed>, typeSynonyms: array<string, mixed>} $localTypes
 * @param array<string, array<string, mixed>> $units
 * @return array{
 *   env: array<string, Scheme>,
 *   typeSynonyms: array<string, array<string, mixed>>,
 *   data: array<string, array<string, mixed>>,
 *   origins: array<string, array{module: string, namespace: string, phpName: string}>,
 *   qualifiedModules: array<string, string>,
 *   moduleAsNames: array<string, string>
 * }
 */
function collectExports(Ast\Program $program, array $localTypes, array $units, string $moduleName): array
{
    $cacheKey = exportsCacheKey($units[$moduleName] ?? [], $moduleName);

    if (isSyntheticCompilerModuleName($moduleName)) {
        if (isset($units[$moduleName]['exports']) && \is_array($units[$moduleName]['exports'])) {
            return $units[$moduleName]['exports'];
        }

        return syntheticExports($moduleName, $localTypes);
    }

    if ($cacheKey !== null) {
        $cached = ExportsCache::get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }
    }

    $exports = collectExportsUncached($program, $localTypes, $units, $moduleName);
    if ($cacheKey !== null) {
        ExportsCache::remember($cacheKey, $exports);
    }

    return $exports;
}

/**
 * What a module's exports are a function of, as a memo key: its content — a Merkle over its own and
 * its imports' sources — the backend it compiles for (facade half, backend map), and its name, which
 * a source can repeat across projects. A unit with no content key is a hand-built one (an IR
 * fixture, a single module compiled outside a project): there is nothing stable to key it by, so it
 * is computed every time.
 *
 * @param array<string, mixed> $unit
 */
function exportsCacheKey(array $unit, string $moduleName): ?string
{
    $content = $unit['contentKey'] ?? null;
    if (! \is_string($content) || $content === '') {
        return null;
    }

    return $content . '|' . ($unit['compileBackend'] ?? '') . '|' . $moduleName;
}

/**
 * A `foreign type` declaration the backend provides.
 *
 * @param array<string, mixed> $available
 * @param array<string, mixed> $localTypes
 */
function exposeForeignType(array &$available, array $localTypes, string $name): void
{
    if (isset($localTypes['data'][$name])) {
        $available['data'][$name] = $localTypes['data'][$name];
    }
}

/**
 * A declared value: a `foreign import`, or a function (which also keeps its intrinsic wrapper).
 *
 * @param array<string, mixed> $available
 * @param array<string, mixed> $localTypes
 */
function exposeDeclaredValue(
    array &$available,
    array $localTypes,
    string $moduleName,
    string $namespace,
    string $name,
    bool $keepIntrinsicWrapper = false,
): void {
    $scheme = $localTypes['env'][$name] ?? null;
    if ($scheme === null) {
        return;
    }

    $available['env'][$name] = $scheme;
    $available['origins'][$name] = exportOrigin($moduleName, $namespace, $name);
    if ($keepIntrinsicWrapper && isset($localTypes['intrinsicWrappers'][$name])) {
        $available['intrinsicWrappers'][$name] = $localTypes['intrinsicWrappers'][$name];
    }
}

/**
 * The methods of a class declaration, whose schemes carry `classMethod`.
 *
 * @param array<string, mixed> $available
 * @param array<string, mixed> $localTypes
 */
function exposeClassMethods(array &$available, array $localTypes, Ast\ClassDecl $decl): void
{
    foreach ($decl->methods as $method) {
        $scheme = $localTypes['env'][$method->name] ?? null;
        if ($scheme === null || ! $scheme->classMethod) {
            continue;
        }

        $available['env'][$method->name] = $scheme;
    }

    foreach (classAssociatedTypeNames($decl) as $associatedName) {
        $available['ambientTypes'][$associatedName] = true;
    }
    $available['classes'][$decl->name] = \array_map(
        static fn (Ast\ClassMethodSig $method): string => $method->name,
        $decl->methods,
    );
    $available['classAssociatedTypes'][$decl->name] = classAssociatedTypeNames($decl);
}

/**
 * A type synonym, exported whole (it has no constructors).
 *
 * @param array<string, mixed> $available
 * @param array<string, mixed> $localTypes
 */
function exposeTypeSynonym(array &$available, array $localTypes, string $name): void
{
    $available['typeSynonyms'][$name] = $localTypes['typeSynonyms'][$name];
}

/**
 * The declarations a synonym's body names, for an importer that never imported
 * them.
 *
 * The body of `type a <=? b = OrdCond (Compare a b) 'True 'True 'False` is
 * written in the module that declares `OrdCond`, but it expands wherever `<=?`
 * is imported. Reduction then needs `OrdCond`'s equations, so they travel with
 * the synonym entry (transitively) and are installed privately on import.
 *
 * @param array<string, array<string, mixed>> $types every type synonym in scope for the closure
 * @return array<string, array<string, mixed>>
 */
function typeEntrySupport(array $types, string $name, array &$seen): array
{
    $entry = $types[$name] ?? null;
    if ($entry === null || isset($seen[$name])) {
        return [];
    }
    $seen[$name] = true;

    $support = [$name => $entry];
    foreach ($entry['support'] ?? [] as $dependency => $dependencyEntry) {
        $seen[$dependency] = true;
        $support[$dependency] = $dependencyEntry;
    }

    foreach (typeEntryReferencedNames($entry) as $dependency => $_) {
        foreach (typeEntrySupport($types, $dependency, $seen) as $supportName => $supportEntry) {
            $support[$supportName] = $supportEntry;
        }
    }

    return $support;
}

/**
 * The type names an entry's right-hand sides mention.
 *
 * @param array<string, mixed> $entry
 * @return array<string, true>
 */
function typeEntryReferencedNames(array $entry): array
{
    $names = [];
    if (($entry['rhs'] ?? null) instanceof Ast\TypeNode) {
        collectTypeAstNames($entry['rhs'], $names);
    }

    foreach ($entry['family']['equations'] ?? [] as $equation) {
        foreach ($equation['lhsArgs'] ?? [] as $arg) {
            if ($arg instanceof Ast\TypeNode) {
                collectTypeAstNames($arg, $names);
            }
        }
        if (($equation['rhs'] ?? null) instanceof Ast\TypeNode) {
            collectTypeAstNames($equation['rhs'], $names);
        }
    }

    return $names;
}

/**
 * @param array<string, true> $names
 */
function collectTypeAstNames(Ast\AstWalkable $node, array &$names): void
{
    if ($node instanceof Ast\TypeCon || $node instanceof Ast\TypePromoted) {
        $names[$node->name] = true;
    }

    foreach ($node->childValues() as $child) {
        foreach (\is_array($child) ? $child : [$child] as $value) {
            if ($value instanceof Ast\AstWalkable) {
                collectTypeAstNames($value, $names);
            }
        }
    }
}

/**
 * A data declaration together with every constructor it brings into scope.
 *
 * @param array<string, mixed> $available
 * @param array<string, mixed> $localTypes
 */
function exposeDataType(
    array &$available,
    array $localTypes,
    string $moduleName,
    string $namespace,
    Ast\DataDecl $decl,
): void {
    $name = $decl->name;
    $available['data'][$name] = $localTypes['data'][$name];

    $ctorNames = isset($localTypes['data'][$name]['constructors'])
        ? \array_keys($localTypes['data'][$name]['constructors'])
        : allConstructors($decl);
    foreach ($ctorNames as $ctorName) {
        if (isset($localTypes['env'][$ctorName])) {
            $available['env'][$ctorName] = $localTypes['env'][$ctorName];
            $available['origins'][$ctorName] = exportOrigin($moduleName, $namespace, $ctorName);
        }
    }

    $fields = [];
    foreach ($decl->constructors as $ctor) {
        foreach ($ctor->fields as $field) {
            if ($field->name !== null && $field->name !== '' && ! \str_starts_with($field->name, '$')) {
                $fields[$field->name] = true;
            }
        }
    }
    foreach ([...\array_keys($fields), ...\array_keys($localTypes['data'][$name]['fieldSelectors'] ?? [])] as $fieldName) {
        if (! isset($localTypes['env'][$fieldName])) {
            continue;
        }
        $available['env'][$fieldName] = $localTypes['env'][$fieldName];
        $available['origins'][$fieldName] = exportOrigin($moduleName, $namespace, $fieldName);
    }
}

/**
 * Record one pattern synonym, with everything its expansion will need.
 *
 * A synonym is not a declaration of a value: its matcher and builder are
 * written in this module's scope, so an importing module can only check the
 * expansion if the declarations those expressions name come with it. They are
 * collected here, once, and travel as the definition's `support`.
 *
 * @param array<string, mixed> $available
 * @param array{env: array<string, mixed>, data: array<string, mixed>, typeSynonyms: array<string, mixed>} $localTypes
 * @param array<string, array<string, mixed>> $units
 */
function exposePatternSynonym(
    array &$available,
    array $localTypes,
    array $units,
    string $moduleName,
    Ast\PatternSynonymDecl $decl,
): void {
    if ($decl->matcher === null) {
        return;
    }

    $available['patternSynonyms'][$decl->name] = [
        'name' => $decl->name,
        'params' => $decl->params,
        'matcher' => $decl->matcher,
        'builder' => $decl->builder,
        'module' => $moduleName,
        'support' => patternSynonymSupport($decl->matcher, $decl->builder, $localTypes, $units, $moduleName),
    ];
}

/**
 * The declarations a synonym's matcher and builder name.
 *
 * The pattern side contributes the constructors it matches (`IsApp`) and the
 * functions its view expressions call (`splitApp`); the builder contributes the
 * values it builds with (`repOf`, `RepApp`). A parameter is bound by the
 * matcher, so it is never a reference.
 *
 * @param array{env: array<string, mixed>, data: array<string, mixed>, typeSynonyms?: array<string, mixed>} $localTypes
 * @param array<string, array<string, mixed>> $units
 * @return array{env: array<string, mixed>, origins: array<string, array{module: string, namespace: string, phpName: string}>, data: array<string, mixed>, typeSynonyms: array<string, mixed>, intrinsicWrappers: array<string, string>}
 */
function patternSynonymSupport(
    Ast\AstNode $matcher,
    ?Ast\AstNode $builder,
    array $localTypes,
    array $units,
    string $moduleName,
): array {
    $names = [];
    collectPatternSynonymPatternNames($matcher, $names);
    collectPatternSynonymExpressionNames($matcher, $names);
    if ($builder !== null) {
        collectExpressionReferenceNames($builder, $names);
    }

    $origins = [];
    if ($names !== [] && isset($units[$moduleName])) {
        $origins = classModuleConstructorOrigins(
            $units,
            $moduleName,
            classModuleValueOrigins($units, $moduleName, $names),
            $names,
        );
    }

    $namespace = moduleNameToNamespace($moduleName);
    $support = [
        'env' => [],
        'origins' => [],
        'data' => [],
        'typeSynonyms' => [],
        'intrinsicWrappers' => [],
    ];

    foreach (\array_keys($names) as $name) {
        $scheme = $localTypes['env'][$name] ?? null;
        if ($scheme !== null && ! $scheme->classMethod) {
            $support['env'][$name] = $scheme;
            $support['origins'][$name] = $origins[$name] ?? exportOrigin($moduleName, $namespace, $name);
            if (isset($localTypes['intrinsicWrappers'][$name])) {
                $support['intrinsicWrappers'][$name] = $localTypes['intrinsicWrappers'][$name];
            }
        }

        if (isset($localTypes['typeSynonyms'][$name])) {
            $support['typeSynonyms'][$name] = $localTypes['typeSynonyms'][$name];
        }

        foreach ($localTypes['data'] ?? [] as $typeName => $info) {
            if (isset($info['constructors'][$name])) {
                $support['data'][$typeName] = $info;

                break;
            }
        }
    }

    return $support;
}

/**
 * Constructors a pattern names, including the ones inside its view expressions.
 *
 * @param array<string, true> $names
 */
function collectPatternSynonymPatternNames(Ast\AstWalkable $node, array &$names): void
{
    if ($node instanceof Ast\PatCon || $node instanceof Ast\PatRecord) {
        $names[$node->name] = true;
    }

    foreach ($node->childValues() as $child) {
        foreach (\is_array($child) ? $child : [$child] as $value) {
            if ($value instanceof Ast\AstWalkable) {
                collectPatternSynonymPatternNames($value, $names);
            }
        }
    }
}

/**
 * Free names of every view expression and of the builder.
 *
 * @param array<string, true> $names
 */
function collectPatternSynonymExpressionNames(Ast\AstWalkable $node, array &$names): void
{
    if ($node instanceof Ast\PatView) {
        collectExpressionReferenceNames($node->expression, $names);
    }

    foreach ($node->childValues() as $child) {
        foreach (\is_array($child) ? $child : [$child] as $value) {
            if ($value instanceof Ast\AstWalkable) {
                collectPatternSynonymExpressionNames($value, $names);
            }
        }
    }
}

/**
 * The values, constructors and operators one expression refers to.
 *
 * @param array<string, true> $names
 */
function collectExpressionReferenceNames(Ast\AstNode $expr, array &$names): void
{
    $evidenceParameter = static fn (Ast\EvidenceMethod $method): ?string
        => $method->evidence === '' ? null : $method->evidence;
    foreach (\Moggi\IR\freeVarsExpr($expr, [], $evidenceParameter) as $name) {
        $names[$name] = true;
    }
    foreach (classScopeConstructorRefs($expr) as $name => $_) {
        $names[$name] = true;
    }
    foreach (classScopeOperatorRefs($expr) as $name => $_) {
        $names[$name] = true;
    }
}

/**
 * Add one exported pattern synonym, refusing a name the module does not declare.
 *
 * @param array<string, mixed> $exports
 * @param array<string, mixed> $available
 * @param array<string, mixed> $item the export item, for its source position
 * @param array<string, array<string, mixed>> $units
 */
function addExportedPatternSynonym(
    array &$exports,
    array $available,
    string $name,
    string $moduleName,
    array $item = [],
    array $units = [],
): void {
    $unit = $units[$moduleName] ?? [];
    if (! isset($available['patternSynonyms'][$name])) {
        throw exportError(
            appendDidYouMean(
                "module `{$moduleName}` cannot export unknown pattern synonym `{$name}`",
                $name,
                \array_keys($available['patternSynonyms'] ?? []),
            ),
            $item,
            $unit,
        );
    }

    $definition = $available['patternSynonyms'][$name];
    if (isset($exports['patternSynonyms'][$name])) {
        if (($exports['patternSynonyms'][$name]['module'] ?? null) === ($definition['module'] ?? null)) {
            return;
        }

        throw exportError("duplicate export `{$name}` in module `{$moduleName}`", $item, $unit);
    }

    if (($definition['module'] ?? null) !== $moduleName) {
        $definition['exportedBy'] = \array_values(\array_unique([
            ...($definition['exportedBy'] ?? []),
            $moduleName,
        ]));
    }

    $exports['patternSynonyms'][$name] = $definition;
}

/**
 * Copy the declarations one imported synonym's expansion needs into a selection.
 *
 * They are ordinary facts about names the selection already carries, so they
 * are merged as such; an entry the import itself selected wins.
 *
 * @param array<string, mixed> $selected
 * @param array<string, mixed> $definition
 */
function mergePatternSynonymSupport(array &$selected, array $definition): void
{
    foreach ($definition['support'] ?? [] as $fact => $entries) {
        foreach ($entries as $name => $value) {
            if ($fact === 'data' && \is_array($value)) {
                $value['hidden'] = true;
            }
            if (! isset($selected[$fact][$name])) {
                $selected[$fact][$name] = $value;
            }
        }
    }
}

/**
 * @param array{env: array<string, mixed>, data: array<string, mixed>, typeSynonyms: array<string, mixed>} $localTypes
 * @param array<string, array<string, mixed>> $units
 * @return array{
 *   env: array<string, Scheme>,
 *   typeSynonyms: array<string, array<string, mixed>>,
 *   data: array<string, array<string, mixed>>,
 *   origins: array<string, array{module: string, namespace: string, phpName: string}>,
 *   qualifiedModules: array<string, string>,
 *   moduleAsNames: array<string, string>
 * }
 */
function collectExportsUncached(Ast\Program $program, array $localTypes, array $units, string $moduleName): array
{
    $exports = [
        'env' => [],
        'typeSynonyms' => [],
        'data' => [],
        'origins' => [],
        'intrinsicWrappers' => [],
        'constructorRenames' => [],
        'ambientTypes' => [],
        'classes' => [],
        'classAssociatedTypes' => [],
        'patternSynonyms' => [],
        'qualifiedModules' => [],
        'moduleAsNames' => [],
        'ambiguous' => [],
    ];

    $namespace = moduleNameToNamespace($moduleName);
    $available = [
        'env' => [],
        'typeSynonyms' => [],
        'data' => [],
        'origins' => [],
        'intrinsicWrappers' => [],
        'patternSynonyms' => [],
        'classes' => [],
        'classAssociatedTypes' => [],
        'qualifiedModules' => [],
        'moduleAsNames' => [],
        'ambiguous' => [],
    ];

    foreach ($program->items as $item) {
        match ($item::class) {
            Ast\ForeignTypeDecl::class => exposeForeignType($available, $localTypes, $item->name),
            Ast\ForeignImportDecl::class => exposeDeclaredValue(
                $available,
                $localTypes,
                $moduleName,
                $namespace,
                $item->name,
            ),
            Ast\FunctionDecl::class => exposeDeclaredValue(
                $available,
                $localTypes,
                $moduleName,
                $namespace,
                $item->name,
                keepIntrinsicWrapper: true,
            ),
            Ast\ClassDecl::class => exposeClassMethods($available, $localTypes, $item),
            Ast\TypeSynonymDecl::class => exposeTypeSynonym($available, $localTypes, $item->name),
            Ast\PatternSynonymDecl::class => exposePatternSynonym($available, $localTypes, $units, $moduleName, $item),
            Ast\DataDecl::class => exposeDataType($available, $localTypes, $moduleName, $namespace, $item),
            default => null,
        };
    }

    $declared = $available['env'];
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\InstanceDecl) {
            continue;
        }

        foreach ($item->methods as $method) {
            $name = $method->name;
            $scheme = $localTypes['env'][$name] ?? null;
            if ($scheme === null || isset($declared[$name])) {
                continue;
            }
            if (($available['env'][$name] ?? null)?->classMethod) {
                continue;
            }

            $available['env'][$name] = $scheme;
            $available['origins'][$name] = exportOrigin($moduleName, $namespace, $name);
        }
    }

    // A body can name a family declared further down the same file, and an
    // imported one too, so the closure is taken once here, after every local
    // declaration is exposed. The lookup is every local synonym plus the ones
    // the imports select; imports themselves stay out of `$available` until an
    // export item asks for one.
    $supportSources = $available['typeSynonyms'];
    if ($supportSources !== []) {
        foreach ($program->imports as $import) {
            $targetName = Ast\moduleName($import->path);
            $target = $units[$targetName] ?? null;
            if ($target === null) {
                continue;
            }
            $targetExports = collectExports($target['program'], $target['localTypes'], $units, $targetName);
            foreach (selectImportedNames($import, $targetExports)['typeSynonyms'] as $importedName => $importedEntry) {
                $supportSources[$importedName] ??= $importedEntry;
            }
        }
    }
    foreach ($available['typeSynonyms'] as $availableName => $availableEntry) {
        $seen = [$availableName => true];
        $support = [];
        foreach (typeEntryReferencedNames($availableEntry) as $dependency => $_) {
            foreach (typeEntrySupport($supportSources, $dependency, $seen) as $supportName => $supportEntry) {
                $support[$supportName] = $supportEntry;
            }
        }
        $available['typeSynonyms'][$availableName]['support'] = $support;
    }

    // An export list may name an entity through the module it comes from:
    // `module M (Util.formatException)`, or with the defining module's own path
    // (`Test.MSpec.Core.Spec.Monad.Spec`). The qualifier says where the name
    // comes from, not what it is called, so the entity is resolved through the
    // matching import and exported under its own name.
    if ($program->exports !== null) {
        foreach ($program->exports as $index => $item) {
            $exportName = $item['name'] ?? null;
            // `module Data.Array.MArray` names a module, not an entity in one.
            if (($item['tag'] ?? '') === 'module') {
                continue;
            }
            if (! \is_string($exportName) || ! \str_contains($exportName, '.')) {
                continue;
            }

            $split = \strrpos($exportName, '.');
            $alias = \substr($exportName, 0, $split);
            $localName = \substr($exportName, $split + 1);

            $targetName = null;
            foreach ($program->imports as $import) {
                $candidate = Ast\moduleName($import->path);
                if ($import->asName === $alias || $candidate === $alias) {
                    $targetName = $candidate;
                    break;
                }
            }

            if ($targetName === null || ! isset($units[$targetName])) {
                continue;
            }

            $targetExports = collectExports(
                $units[$targetName]['program'],
                $units[$targetName]['localTypes'],
                $units,
                $targetName,
            );
            foreach (['env', 'data', 'typeSynonyms', 'origins', 'intrinsicWrappers', 'classes', 'classAssociatedTypes'] as $table) {
                if (isset($targetExports[$table][$localName]) && ! isset($available[$table][$localName])) {
                    $available[$table][$localName] = $targetExports[$table][$localName];
                }
            }

            $program->exports[$index]['name'] = $localName;
            if (isset($targetExports['data'][$localName])
                || isset($targetExports['typeSynonyms'][$localName])
                || isset($targetExports['classes'][$localName])
            ) {
                $program->exports[$index]['tag'] = 'type';
            } elseif (isset($targetExports['env'][$localName])) {
                $program->exports[$index]['tag'] = 'value';
            }
        }
    }

    $exportItems = $program->exports;
    if ($exportItems === null) {
        exportAllLocalDeclarations($exports, $program, $available, $moduleName, $units);

        return $exports;
    }

    if ($program->implicitMain
        && \count($exportItems) === 1
        && ($exportItems[0]['tag'] ?? '') === 'value'
        && ($exportItems[0]['name'] ?? null) === 'main'
        && ! isset($available['env']['main'])
    ) {
        return $exports;
    }

    $importsMerged = false;
    foreach ($exportItems as $item) {
        if (($item['tag'] ?? '') === 'module') {
            addExportedModule($exports, $program, $item, $available, $units, $moduleName);

            continue;
        }

        if (($item['tag'] ?? '') === 'pattern') {
            addExportedPatternSynonym($exports, $available, $item['name'], $moduleName, $item, $units);

            continue;
        }

        if (($item['tag'] ?? '') === 'data' && isset($available['patternSynonyms'][$item['name']])) {
            addExportedPatternSynonym($exports, $available, $item['name'], $moduleName, $item, $units);

            continue;
        }

        if (($item['tag'] ?? '') === 'value'
            && ! isset($available['env'][$item['name']])
            && isset($available['patternSynonyms'][$item['name']])
        ) {
            addExportedPatternSynonym($exports, $available, $item['name'], $moduleName, $item, $units);

            continue;
        }

        $exportsBeforeItem = $exports;
        try {
            if ($item['tag'] === 'value' && ! isset($available['env'][$item['name']])
                && (isset($available['typeSynonyms'][$item['name']])
                    || isset($available['data'][$item['name']]))
            ) {
                addExportedType($exports, $available, $program, $item, $moduleName, $units);

                continue;
            }

            if ($item['tag'] === 'value') {
                addExportedValue($exports, $available, $item['name'], $moduleName, $item, $units);
                if (isset($available['patternSynonyms'][$item['name']])) {
                    addExportedPatternSynonym($exports, $available, $item['name'], $moduleName, $item, $units);
                }
                if (isset($available['typeSynonyms'][$item['name']]) || isset($available['data'][$item['name']])) {
                    addExportedType($exports, $available, $program, $item, $moduleName, $units);
                }

                continue;
            }

            addExportedType($exports, $available, $program, $item, $moduleName, $units);
        } catch (TypeError $e) {
            if ($importsMerged) {
                throw $e;
            }

            $exports = $exportsBeforeItem;
            mergeImportExportsIntoAvailable($available, $program->imports, $units, $moduleName);
            $importsMerged = true;

            if ($item['tag'] === 'value' && ! isset($available['env'][$item['name']])
                && (isset($available['typeSynonyms'][$item['name']])
                    || isset($available['data'][$item['name']]))
            ) {
                addExportedType($exports, $available, $program, $item, $moduleName, $units);

                continue;
            }

            if ($item['tag'] === 'value') {
                addExportedValue($exports, $available, $item['name'], $moduleName, $item, $units);
                if (isset($available['patternSynonyms'][$item['name']])) {
                    addExportedPatternSynonym($exports, $available, $item['name'], $moduleName, $item, $units);
                }
                if (isset($available['typeSynonyms'][$item['name']]) || isset($available['data'][$item['name']])) {
                    addExportedType($exports, $available, $program, $item, $moduleName, $units);
                }

                continue;
            }

            addExportedType($exports, $available, $program, $item, $moduleName, $units);
        }
    }

    return $exports;
}

/**
 * `module M` export: re-export everything selected by imports of M
 * (or all locals when M is the current module).
 *
 * @param array<string, mixed> $exports
 * @param array{tag: string, name: string, path?: list<string>, children?: array{mode: string, names: list<string>}, section?: string} $item
 * @param array<string, mixed> $available
 * @param array<string, array<string, mixed>> $units
 */
function addExportedModule(
    array &$exports,
    Ast\Program $program,
    array $item,
    array $available,
    array $units,
    string $moduleName,
): void {
    $target = $item['name'];

    $matched = false;
    if ($target === $moduleName) {
        exportAllLocalDeclarations($exports, $program, $available, $moduleName, $units);
        $matched = true;
    }

    foreach ($program->imports as $import) {
        // `module A` re-exports what `import M as A` brought in.
        if (Ast\moduleName($import->path) !== $target && $import->asName !== $target) {
            continue;
        }
        if ($target === $moduleName && $import->asName !== $target) {
            continue;
        }

        $matched = true;
        // The re-exported module is the import's module, even when the export
        // list names it through the alias.
        $targetModule = Ast\moduleName($import->path);
        if (! isset($units[$targetModule])) {
            throw new TypeError("unknown module `{$targetModule}`");
        }

        $targetUnit = $units[$targetModule];
        $targetExports = collectExports(
            $targetUnit['program'],
            $targetUnit['localTypes'],
            $units,
            $targetModule,
        );
        $selected = selectImportedNames($import, $targetExports);
        // Several imports may share one alias (`import A as Imports`,
        // `import B as Imports`), so a `module Imports` re-export meets the same
        // type-level entity more than once. One entity named twice is one
        // export; a value is left to the strict merge, which still reports two
        // different `foo`s.
        foreach (['data', 'typeSynonyms', 'patternSynonyms', 'classes', 'classAssociatedTypes', 'ambientTypes'] as $table) {
            foreach (\array_keys($selected[$table] ?? []) as $name) {
                if (isset($exports[$table][$name])) {
                    unset($selected[$table][$name]);
                }
            }
        }
        mergeSelectedIntoExportsStrict($exports, $selected, $moduleName, $item, $units[$moduleName] ?? []);
    }

    if (! $matched) {
        $unit = $units[$moduleName] ?? [];
        $span = exportItemSpan($item);

        throw new TypeError(
            "module `{$moduleName}` cannot re-export module `{$target}`; it is not imported",
            $unit['path'] ?? '',
            $unit['source'] ?? '',
            $span['line'],
            $span['col'],
            $span['endCol'],
        );
    }
}

/**
 * The source position of an export-list item, as the header parser recorded it.
 *
 * @param array<string, mixed> $item
 * @return array{line: int, col: int, endCol: int}
 */
function exportItemSpan(array $item): array
{
    return [
        'line' => (int) ($item['line'] ?? 0),
        'col' => (int) ($item['col'] ?? 0),
        'endCol' => (int) ($item['endCol'] ?? 0),
    ];
}

/**
 * A diagnostic about an export item, placed at the item's own source position.
 *
 * @param array<string, mixed> $item the export item (or synthesized declaration item) it is about
 * @param array<string, mixed> $unit the unit the item was written in
 */
function exportError(string $message, array $item, array $unit): TypeError
{
    $span = exportItemSpan($item);

    return new TypeError(
        $message,
        $unit['path'] ?? '',
        $unit['source'] ?? '',
        $span['line'],
        $span['col'],
        $span['endCol'],
    );
}

/**
 * An export item for a declaration exported whole (no export list), so a diagnostic about it points
 * at the declaration rather than nowhere.
 *
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function declarationExportItem(string $tag, string $name, Ast\AstNode $decl, array $extra = []): array
{
    return [
        'tag' => $tag,
        ...$extra,
        'name' => $name,
        'line' => $decl->line,
        'col' => $decl->col,
        'endCol' => $decl->endCol,
    ];
}

/** Field selectors an import item exposes for one data declaration. */
function selectedFieldSelectors(array $info, Ast\ImportItem $item): array
{
    $selectors = $info['fieldSelectors'] ?? [];
    if ($item->methods === null) {
        return [];
    }
    if ($item->methods === 'every') {
        return $selectors;
    }

    return \array_intersect_key($selectors, \array_fill_keys($item->methods, true));
}

/**
 * @param array<string, mixed> $exports
 * @param array<string, mixed> $selected
 * @param array<string, mixed> $item   the re-export item that pulled `$selected` in
 * @param array<string, mixed> $unit   the re-exporting module, for the diagnostic's filename
 */
function mergeSelectedIntoExportsStrict(
    array &$exports,
    array $selected,
    string $moduleName,
    array $item = [],
    array $unit = [],
): void {
    $span = exportItemSpan($item);
    $duplicateExport = static fn (string $name): TypeError => new TypeError(
        "duplicate export `{$name}` in module `{$moduleName}`",
        $unit['path'] ?? '',
        $unit['source'] ?? '',
        $span['line'],
        $span['col'],
        $span['endCol'],
    );

    foreach ($selected['env'] as $name => $scheme) {
        if (isset($exports['env'][$name])) {
            if (exportOriginsMatch(
                $exports['origins'][$name] ?? null,
                $selected['origins'][$name] ?? null,
            )) {
                continue;
            }

            throw $duplicateExport($name);
        }

        $exports['env'][$name] = $scheme;
        if (isset($selected['origins'][$name])) {
            $exports['origins'][$name] = $selected['origins'][$name];
        }
        if (isset($selected['intrinsicWrappers'][$name])) {
            $exports['intrinsicWrappers'][$name] = $selected['intrinsicWrappers'][$name];
        }
    }

    foreach ($selected['data'] as $name => $info) {
        if (isset($exports['data'][$name])) {
            // The same type reached through two imports (a module re-export of
            // several aliases, say) is one export; the entries need only carry
            // the same content, not the same key order.
            if ($exports['data'][$name] == $info) {
                continue;
            }

            throw $duplicateExport($name);
        }

        $exports['data'][$name] = $info;
    }

    foreach ($selected['typeSynonyms'] as $name => $info) {
        if (isset($exports['typeSynonyms'][$name])) {
            if ($exports['typeSynonyms'][$name] == $info) {
                continue;
            }

            throw $duplicateExport($name);
        }

        $exports['typeSynonyms'][$name] = $info;
    }

    foreach ($selected['patternSynonyms'] ?? [] as $name => $definition) {
        if (isset($exports['patternSynonyms'][$name])) {
            if ($exports['patternSynonyms'][$name] === $definition) {
                continue;
            }

            throw $duplicateExport($name);
        }

        $exports['patternSynonyms'][$name] = $definition;
    }

    // Classes and ambient types are type-level entities of their own, so a
    // `module M` re-export has to carry them, not only their methods.
    foreach ($selected['classes'] ?? [] as $name => $methods) {
        if (isset($exports['classes'][$name])) {
            if ($exports['classes'][$name] === $methods) {
                continue;
            }

            throw $duplicateExport($name);
        }

        $exports['classes'][$name] = $methods;
    }

    foreach ($selected['classAssociatedTypes'] ?? [] as $name => $associatedTypes) {
        if (! isset($exports['classAssociatedTypes'][$name])) {
            $exports['classAssociatedTypes'][$name] = $associatedTypes;
        }
    }

    foreach ($selected['ambientTypes'] ?? [] as $name => $_) {
        if (isset($exports['ambientTypes'][$name])) {
            continue;
        }

        $exports['ambientTypes'][$name] = true;
    }
}

/** @param ?array<string, mixed> $a @param ?array<string, mixed> $b */
function exportOriginsMatch(?array $a, ?array $b): bool
{
    if ($a === null && $b === null) {
        return true;
    }
    if ($a === null || $b === null) {
        return false;
    }

    return ($a['module'] ?? null) === ($b['module'] ?? null)
        && ($a['phpName'] ?? null) === ($b['phpName'] ?? null);
}

/** @param list<Ast\ImportDecl> $imports */
function mergeImportExportsIntoAvailable(array &$available, array $imports, array $units, string $moduleName): void
{
    foreach ($imports as $import) {
        $targetName = Ast\moduleName($import->path);
        $unit = $units[$moduleName] ?? [];
        $importError = static function (string $message) use ($import, $unit): TypeError {
            return new TypeError(
                $message,
                $unit['path'] ?? '',
                $unit['source'] ?? '',
                $import->line,
                $import->col,
                $import->endCol,
            );
        };
        if (! isset($units[$targetName])) {
            throw $importError("unknown module `{$targetName}`");
        }

        $target = $units[$targetName];
        try {
            $targetExports = collectExports($target['program'], $target['localTypes'], $units, $targetName);
        } catch (TypeError $e) {
            if ($e->filename !== '') {
                throw $e;
            }
            throw $importError($e->getMessage());
        }
        if (! $import->qualifiedOnly) {
            try {
                $selected = selectImportedNames($import, $targetExports);
            } catch (TypeError $e) {
                if ($e->filename !== '') {
                    throw $e;
                }
                throw $importError($e->getMessage());
            }
            mergeIntoExports($available, $selected, $moduleName);
        }

        // `import M as A` reaches names both unqualified and as `A.x`, and an
        // import list after the alias (`import M as A (x)`) keeps that: the list
        // says which names, the alias says under which prefix as well.
        if ($import->asName !== null) {
            $available['qualifiedModules'][$import->asName] = $targetName;
            $available['moduleAsNames'][$target['namespace']] = $import->asName;
        }
    }
}

/** @return array<string, array<string, mixed>> */
function exportedTypeItems(Ast\Program $program): array
{
    $types = [];
    if ($program->exports === null) {
        foreach ($program->items as $item) {
            if ($item instanceof Ast\DataDecl
                || $item instanceof Ast\TypeSynonymDecl
                || $item instanceof Ast\ForeignTypeDecl
            ) {
                $types[$item->name] = ['tag' => 'type', 'name' => $item->name];
            }
        }

        return $types;
    }

    foreach ($program->exports as $item) {
        if ($item['tag'] === 'type') {
            $types[$item['name']] = $item;
        }
    }

    return $types;
}

/**
 * @param array<string, mixed> $exports
 * @param array<string, array<string, mixed>> $units
 */
function exportAllLocalDeclarations(
    array &$exports,
    Ast\Program $program,
    array $available,
    string $moduleName,
    array $units = [],
): void {
    foreach ($program->items as $item) {
        match ($item::class) {
            Ast\FunctionDecl::class => isset($available['env'][$item->name])
                ? addExportedValue(
                    $exports,
                    $available,
                    $item->name,
                    $moduleName,
                    declarationExportItem('value', $item->name, $item),
                    $units,
                )
                : null,
            Ast\DataDecl::class => addExportedType(
                $exports,
                $available,
                $program,
                declarationExportItem('type', $item->name, $item, ['children' => ['mode' => 'every', 'names' => []]]),
                $moduleName,
                $units,
            ),
            Ast\ForeignTypeDecl::class,
            Ast\TypeSynonymDecl::class => addExportedType(
                $exports,
                $available,
                $program,
                declarationExportItem('type', $item->name, $item),
                $moduleName,
                $units,
            ),
            Ast\ClassDecl::class => exportAllClassMethods(
                $exports,
                $available,
                $item,
                $moduleName,
                $units,
            ),
            Ast\PatternSynonymDecl::class => isset($available['patternSynonyms'][$item->name])
                ? addExportedPatternSynonym(
                    $exports,
                    $available,
                    $item->name,
                    $moduleName,
                    declarationExportItem('pattern', $item->name, $item),
                    $units,
                )
                : null,
            default => null,
        };
    }
}

/**
 * No export list means everything is exported: a class goes out with all its
 * methods, the way `Box(..)` spells it. A method that never made it into
 * scope (the same name declared by two classes of this module) stays home
 * instead of failing the export; the ambiguity is reported where the method
 * is used.
 *
 * @param array<string, mixed> $exports
 * @param array<string, mixed> $available
 * @param array<string, array<string, mixed>> $units
 */
function exportAllClassMethods(
    array &$exports,
    array $available,
    Ast\ClassDecl $decl,
    string $moduleName,
    array $units = [],
): void {
    $methods = \array_map(
        static fn (Ast\ClassMethodSig $method): string => $method->name,
        $decl->methods,
    );
    $associatedTypes = classAssociatedTypeNames($decl);
    $exports['classes'][$decl->name] = [...$methods, ...$associatedTypes];
    $exports['classAssociatedTypes'][$decl->name] = $associatedTypes;
    foreach ($associatedTypes as $associatedName) {
        $exports['ambientTypes'][$associatedName] = true;
    }
    $item = declarationExportItem(
        'type',
        $decl->name,
        $decl,
        ['children' => ['mode' => 'every', 'names' => []]],
    );
    foreach ($methods as $methodName) {
        if (! isset($available['env'][$methodName])) {
            continue;
        }
        addExportedValue($exports, $available, $methodName, $moduleName, $item, $units);
    }
}

/**
 * @param array<string, mixed> $exports
 * @param array<string, mixed> $item  the export item being added, for its source position
 * @param array<string, array<string, mixed>> $units
 */
function addExportedValue(
    array &$exports,
    array $available,
    string $name,
    string $moduleName,
    array $item = [],
    array $units = [],
): void {
    $unit = $units[$moduleName] ?? [];

    if (isset($available['ambiguous'][$name])) {
        throw exportError(
            ambiguousImportMessage($name, $available['ambiguous'][$name]),
            $item,
            $unit,
        );
    }

    if (! isset($available['env'][$name])) {
        throw exportError(
            appendDidYouMean(
                "module `{$moduleName}` cannot export unknown value `{$name}`",
                $name,
                \array_keys($available['env'] ?? []),
            ),
            $item,
            $unit,
        );
    }

    if (isset($exports['env'][$name])) {
        if (exportOriginsMatch(
            $exports['origins'][$name] ?? null,
            $available['origins'][$name] ?? null,
        )) {
            return;
        }

        throw exportError("duplicate export `{$name}` in module `{$moduleName}`", $item, $unit);
    }

    $exports['env'][$name] = $available['env'][$name];
    if (isset($available['origins'][$name])) {
        $exports['origins'][$name] = $available['origins'][$name];
    }
    if (isset($available['intrinsicWrappers'][$name])) {
        $exports['intrinsicWrappers'][$name] = $available['intrinsicWrappers'][$name];
    }
}

/** @param array<string, mixed> $exports */
function addExportedType(
    array &$exports,
    array $available,
    Ast\Program $program,
    array $item,
    string $moduleName,
    array $units = [],
): void {
    $name = $item['name'];
    $unit = $units[$moduleName] ?? [];
    if (isset($available['data'][$name])) {
        if (isset($exports['data'][$name])) {
            throw exportError("duplicate export `{$name}` in module `{$moduleName}`", $item, $unit);
        }

        $childrenSpec = $item['children'] ?? ['mode' => 'none', 'names' => []];
        if (isset($available['data'][$name]['foreign']) && ($childrenSpec['mode'] ?? 'none') !== 'none') {
            throw exportError("foreign type `{$name}` has no constructors to export", $item, $unit);
        }

        $children = exportItemChildren($program, $available, $item, $moduleName);
        foreach ($children as $childName) {
            addExportedValue($exports, $available, $childName, $moduleName, $item, $units);
            $ctor = $available['data'][$name]['constructors'][$childName] ?? null;
            if (\is_array($ctor) && isset($ctor['aliasOf'])) {
                $exports['constructorRenames'][$childName] = $ctor['aliasOf'];
            }
        }
        $info = $available['data'][$name];
        foreach (recordFieldLabelsForExport($program, $name) as $label) {
            if (isset($exports['env'][$label])) {
                $info['fieldSelectors'][$label] = true;
            }
        }
        $info['fieldSelectors'] = \array_intersect_key(
            $info['fieldSelectors'] ?? [],
            \array_fill_keys($children, true),
        );
        $exports['data'][$name] = $info;

        return;
    }

    if (isset($available['typeSynonyms'][$name])) {
        if (isset($exports['typeSynonyms'][$name])) {
            throw exportError("duplicate export `{$name}` in module `{$moduleName}`", $item, $unit);
        }

        // Every synonym entry carries its closure by the time it is exported:
        // a local one from `collectExportsUncached`, an imported one from the
        // module that declared it.
        $exports['typeSynonyms'][$name] = $available['typeSynonyms'][$name];

        $children = $item['children'] ?? ['mode' => 'none', 'names' => []];
        $exportsPattern = $children['mode'] === 'every'
            || ($children['mode'] === 'listed' && \in_array($name, $children['names'], true));
        if ($exportsPattern && isset($available['patternSynonyms'][$name])) {
            addExportedPatternSynonym($exports, $available, $name, $moduleName, $item, $units);
        }

        return;
    }

    if (isBuiltinTupleExportName($name) || isBuiltinKindExportName($name) || isBuiltinConstraintExportName($name)) {
        if (isset($exports['ambientTypes'][$name]) || isset($exports['typeSynonyms'][$name]) || isset($exports['data'][$name])) {
            throw exportError("duplicate export `{$name}` in module `{$moduleName}`", $item, $unit);
        }
        $children = $item['children'] ?? ['mode' => 'none', 'names' => []];
        if ($children['mode'] === 'listed' && $children['names'] !== []) {
            throw exportError("built-in `{$name}` has no constructors to export", $item, $unit);
        }
        $exports['ambientTypes'][$name] = true;

        return;
    }

    if (isset($available['ambientTypes'][$name])) {
        $exports['ambientTypes'][$name] = true;

        return;
    }

    $classMethods = $available['classes'][$name] ?? classMethodsForExport($program, $name);
    if ($classMethods === null) {
        $classMethods = classMethodsFromUnits($units, $name);
    }
    if ($classMethods !== null) {
        // An associated type is a class child too: Haskell lets a module write
        // `C (AssocType)`, and the name arrives with the class rather than as a
        // value, so it is exportable but not added to the value environment.
        $associatedTypes = $available['classAssociatedTypes'][$name] ?? classAssociatedTypesForExport($program, $name);
        if ($associatedTypes === null) {
            $associatedTypes = classAssociatedTypesFromUnits($units, $name);
        }
        $exportedMethods = exportItemChildNames($item, [...$classMethods, ...$associatedTypes]);
        $exports['classes'][$name] = $exportedMethods;
        $exports['classAssociatedTypes'][$name] = $associatedTypes;
        foreach ($exportedMethods as $methodName) {
            if (\in_array($methodName, $associatedTypes, true)) {
                $exports['ambientTypes'][$methodName] = true;
                continue;
            }
            if (! \in_array($methodName, $classMethods, true)) {
                continue;
            }
            addExportedValue($exports, $available, $methodName, $moduleName, $item, $units);
        }

        return;
    }

    if (isset($item['children']) && $item['children']['mode'] === 'listed') {
        foreach ($item['children']['names'] as $methodName) {
            addExportedValue($exports, $available, $methodName, $moduleName, $item, $units);
        }

        return;
    }

    throw exportError(
        appendDidYouMean(
            "module `{$moduleName}` cannot export unknown type or class `{$name}`",
            $name,
            [...\array_keys($available['data'] ?? []), ...\array_keys($available['typeSynonyms'] ?? [])],
        ),
        $item,
        $unit,
    );
}

/**
 * `Type` is the builtin kind of ordinary types, parsed as a keyword wherever a
 * kind is expected. `Data.Kind` re-exports it without any declaration
 * introducing the name, the same situation as the builtin `TupleN` types.
 */
function isBuiltinKindExportName(string $name): bool
{
    // `Symbol` is the compiler's kind of type-level strings: a signature writes
    // `(s :: Symbol)` without importing anything, so `GHC.TypeLits` re-exports
    // the name the way `Data.Kind` re-exports `Type`.
    return $name === 'Type' || $name === 'Symbol';
}

/**
 * `~` and `~~` are the compiler's builtin equality constraints: they are
 * written in a signature without any declaration introducing the names, so
 * `Data.Type.Equality` re-exports them as `type (~)` and `type (~~)` the same
 * way `Data.Kind` re-exports `Type`. They are type-level names only; there is
 * no value `~` or `~~`.
 */
function isBuiltinConstraintExportName(string $name): bool
{
    return $name === '~' || $name === '~~';
}

function isBuiltinTupleExportName(string $name): bool
{
    if (! \preg_match('/^Tuple([1-9][0-9]?)$/', $name, $m)) {
        return false;
    }
    $arity = (int) $m[1];

    return $arity >= 2 && $arity <= 64;
}

/**
 * Both names of an aliased constructor are exportable even when the AST only
 * declares one. What says so is the module's own export list --
 * `Syntax\surfaceConstructorAlias` -- so `Data.Tuple`'s `Solo (Solo, MkSolo)`
 * exports `Solo` as well as the `MkSolo` the declaration wrote.
 *
 * @param list<string> $constructors
 * @param ?array{mode: string, names: list<string>} $children the export item's child list
 * @return list<string>
 */
function withSurfaceConstructorAliases(string $typeName, array $constructors, ?array $children): array
{
    return surfaceConstructorAlias($typeName, $constructors, $children) === null
        ? $constructors
        : [...$constructors, $typeName];
}

/** @return list<string> */
function exportItemChildren(Ast\Program $program, array $available, array $item, string $moduleName): array
{
    if (isset($available['data'][$item['name']]['constructors'])) {
        $constructors = withSurfaceConstructorAliases(
            $item['name'],
            \array_keys($available['data'][$item['name']]['constructors']),
            $item['children'] ?? null,
        );
    } else {
        $constructors = constructorsForExport($program, $item['name']);
    }

    if ($constructors === null) {
        throw new TypeError("module `{$moduleName}` cannot export constructors for unknown data type `{$item['name']}`");
    }

    $boundFields = [];
    foreach (recordFieldLabelsForExport($program, $item['name']) as $label) {
        if (isset($available['env'][$label])) {
            $boundFields[$label] = true;
        }
    }

    return exportItemChildNames($item, [
        ...$constructors,
        ...\array_keys($available['data'][$item['name']]['fieldSelectors'] ?? []),
        ...\array_keys($boundFields),
    ]);
}

/** @param list<string> $all @return list<string> */
function exportItemChildNames(array $item, array $all): array
{
    $children = $item['children'] ?? ['mode' => 'none', 'names' => []];
    if ($children['mode'] === 'none') {
        return [];
    }

    if ($children['mode'] === 'every') {
        return $all;
    }

    $available = \array_fill_keys($all, true);
    foreach ($children['names'] as $name) {
        if (! isset($available[$name])) {
            throw new TypeError(appendDidYouMean(
                "`{$item['name']}` has no exported child `{$name}`",
                $name,
                $all,
            ));
        }
    }

    return $children['names'];
}

/**
 * The field labels a record declaration names, which `T(..)` exports beside the
 * constructors.
 *
 * @return list<string>
 */
function recordFieldLabelsForExport(Ast\Program $program, string $typeName): array
{
    $names = [];
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\DataDecl || $item->name !== $typeName) {
            continue;
        }

        foreach ($item->constructors as $ctor) {
            foreach ($ctor->fields as $field) {
                if ($field->name !== null && $field->name !== '' && ! \str_starts_with($field->name, '$')) {
                    $names[$field->name] = true;
                }
            }
        }
    }

    return \array_keys($names);
}

/** @return list<string>|null */
function constructorsForExport(Ast\Program $program, string $typeName): ?array
{
    foreach ($program->items as $item) {
        if ($item instanceof Ast\DataDecl && $item->name === $typeName) {
            return withSurfaceConstructorAliases(
                $typeName,
                allConstructors($item),
                exportedChildrenSpec($program->exports, $typeName),
            );
        }
    }

    return null;
}

/** @return list<string>|null */
function classMethodsForExport(Ast\Program $program, string $className): ?array
{
    foreach ($program->items as $item) {
        if ($item instanceof Ast\ClassDecl && $item->name === $className) {
            return \array_map(static fn (Ast\ClassMethodSig $method): string => $method->name, $item->methods);
        }
    }

    return null;
}

/** @return list<string> a class declaration's associated type names */
function classAssociatedTypeNames(Ast\ClassDecl $decl): array
{
    return \array_map(
        static fn (Ast\AssociatedTypeDecl $type): string => $type->name,
        $decl->associatedTypes,
    );
}

/** @return list<string>|null */
function classAssociatedTypesForExport(Ast\Program $program, string $className): ?array
{
    foreach ($program->items as $item) {
        if ($item instanceof Ast\ClassDecl && $item->name === $className) {
            return classAssociatedTypeNames($item);
        }
    }

    return null;
}

/** @param array<string, array<string, mixed>> $units @return list<string>|null */
function classAssociatedTypesFromUnits(array $units, string $className): ?array
{
    foreach ($units as $unit) {
        $program = $unit['program'] ?? null;
        if (! $program instanceof Ast\Program) {
            continue;
        }

        $found = classAssociatedTypesForExport($program, $className);
        if ($found !== null) {
            return $found;
        }
    }

    return null;
}

/** @param array<string, array<string, mixed>> $units @return list<string>|null */
function classMethodsFromUnits(array $units, string $className): ?array
{
    foreach ($units as $unit) {
        $program = $unit['program'] ?? null;
        if (! $program instanceof Ast\Program) {
            continue;
        }

        $found = classMethodsForExport($program, $className);
        if ($found !== null) {
            return $found;
        }
    }

    return null;
}

/** @return array{module: string, namespace: string, phpName: string} */
function exportOrigin(string $moduleName, string $namespace, string $phpName): array
{
    return ['module' => $moduleName, 'namespace' => $namespace, 'phpName' => $phpName];
}

/**
 * @param array{
 *   env: array<string, mixed>,
 *   typeSynonyms: array<string, mixed>,
 *   data: array<string, mixed>,
 *   origins: array<string, array{module: string, namespace: string, phpName: string}>,
 *   patternSynonyms?: array<string, array<string, mixed>>,
 *   qualifiedModules: array<string, string>,
 *   moduleAsNames: array<string, string>
 * } $exports
 * @param array{env: array<string, mixed>, typeSynonyms: array<string, mixed>, data: array<string, mixed>, origins: array<string, array{module: string, namespace: string, phpName: string}>} $selected
 */
function mergeIntoExports(array &$exports, array $selected, string $moduleName): void
{
    foreach ($selected['env'] as $name => $scheme) {
        if (isset($exports['env'][$name])) {
            $existing = $exports['origins'][$name] ?? null;
            $incoming = $selected['origins'][$name] ?? null;
            if ($existing !== null && $incoming !== null
                && ($existing['module'] ?? null) !== $moduleName
                && ($incoming['module'] ?? null) !== $moduleName
                && ($existing['module'] ?? null) !== ($incoming['module'] ?? null)
            ) {
                $exports['ambiguous'][$name] = [
                    'origins' => \array_values(\array_unique([
                        ...($exports['ambiguous'][$name]['origins'] ?? [$existing['module']]),
                        $incoming['module'],
                    ])),
                ];
                unset($exports['env'][$name], $exports['origins'][$name]);
            }

            continue;
        }

        $exports['env'][$name] = $scheme;
        if (isset($selected['origins'][$name])) {
            $exports['origins'][$name] = $selected['origins'][$name];
        }
        if (isset($selected['intrinsicWrappers'][$name])) {
            $exports['intrinsicWrappers'][$name] = $selected['intrinsicWrappers'][$name];
        }
    }

    foreach ($selected['typeSynonyms'] as $name => $type) {
        if (isset($exports['typeSynonyms'][$name])) {
            continue;
        }

        $exports['typeSynonyms'][$name] = $type;
    }

    foreach ($selected['data'] as $name => $info) {
        if (isset($exports['data'][$name])) {
            continue;
        }

        $exports['data'][$name] = $info;
    }

    foreach ($selected['patternSynonyms'] ?? [] as $name => $definition) {
        if (! isset($exports['patternSynonyms'][$name])) {
            $exports['patternSynonyms'][$name] = $definition;
        }
    }

    foreach ($selected['classes'] ?? [] as $name => $methods) {
        if (! isset($exports['classes'][$name])) {
            $exports['classes'][$name] = $methods;
        }
    }

    foreach ($selected['classAssociatedTypes'] ?? [] as $name => $associatedTypes) {
        if (! isset($exports['classAssociatedTypes'][$name])) {
            $exports['classAssociatedTypes'][$name] = $associatedTypes;
        }
    }

    foreach ($selected['ambientTypes'] ?? [] as $name => $_) {
        if (! isset($exports['ambientTypes'][$name])) {
            $exports['ambientTypes'][$name] = true;
        }
    }
}

/** @return list<string> */
function allConstructors(Ast\DataDecl $dataDecl): array
{
    return \array_map(
        static fn (Ast\ConstructorDecl $ctor): string => $ctor->name,
        $dataDecl->constructors,
    );
}

/**
 * @param array{
 *   env: array<string, mixed>,
 *   typeSynonyms: array<string, mixed>,
 *   data: array<string, mixed>,
 *   origins: array<string, array{module: string, namespace: string, phpName: string}>
 * } $exports
 * @return array{
 *   env: array<string, mixed>,
 *   typeSynonyms: array<string, mixed>,
 *   data: array<string, mixed>,
 *   constructorRenames: array<string, string>,
 *   origins: array<string, array{module: string, namespace: string, phpName: string}>
 * }
 */
/**
 * Add the named children of an imported class or type (methods or constructors)
 * to the selection. Every one of them is an `env` entry in the export.
 *
 * @param array<string, mixed> $selected
 * @param array<string, mixed> $exports
 * @param list<string> $all
 * @param list<string> $names
 */
function selectImportedChildren(array &$selected, array $exports, array $all, array $names, string $missing): void
{
    $available = \array_fill_keys($all, true);
    foreach ($names as $name) {
        if (! isset($available[$name])) {
            throw new TypeError(appendDidYouMean("{$missing} `{$name}`", $name, $all));
        }
        if (! isset($exports['env'][$name])) {
            continue;
        }
        $selected['env'][$name] = $exports['env'][$name];
        if (isset($exports['origins'][$name])) {
            $selected['origins'][$name] = $exports['origins'][$name];
        }
        if (isset($exports['intrinsicWrappers'][$name])) {
            $selected['intrinsicWrappers'][$name] = $exports['intrinsicWrappers'][$name];
        }
    }
}

/**
 * The two scopes an `import … hiding (…)` removes.
 *
 * A hiding entry may name a whole group: `hiding (Item(..))` hides the type, its
 * constructors and its field selectors, and `hiding (C(..))` hides a class with
 * its methods. The parser keeps such an entry as `Item(..)`; this expands it
 * against the exporting module's tables. Children live in their own scope: a
 * constructor named `Progress` inside `Event` must not also hide the unrelated
 * type synonym `Progress` that the module exports under the same name.
 *
 * @param array<string, mixed> $exports
 * @param list<string> $entries
 * @return array{top: array<string, true>, children: array<string, true>, all: array<string, true>}
 */
function hidingScopes(array $exports, array $entries): array
{
    $top = [];
    $children = [];
    foreach ($entries as $entry) {
        $open = \strpos($entry, '(');
        if ($open === false) {
            $top[$entry] = true;

            continue;
        }

        $base = \substr($entry, 0, $open);
        $childList = \substr($entry, $open + 1, \strlen($entry) - $open - 2);
        $top[$base] = true;

        $names = $childList === '..'
            ? [
                ...\array_keys($exports['data'][$base]['constructors'] ?? []),
                ...\array_keys($exports['data'][$base]['fieldSelectors'] ?? []),
                ...($exports['classes'][$base] ?? []),
            ]
            : \array_map('trim', \explode(',', $childList));

        foreach ($names as $name) {
            $children[$name] = true;
        }
    }

    return [
        'top' => $top,
        'children' => $children,
        'all' => $top + $children,
    ];
}

/**
 * The set of value-namespace names an `import … hiding (…)` removes.
 *
 * @param array<string, mixed> $exports
 * @param list<string> $entries
 * @return array<string, true>
 */
function hidingNames(array $exports, array $entries): array
{
    return hidingScopes($exports, $entries)['all'];
}

function selectImportedNames(Ast\ImportDecl $import, array $exports): array
{
    $selected = [
        'env' => [],
        'typeSynonyms' => [],
        'data' => [],
        'hiddenData' => [],
        'constructorRenames' => [],
        'ambientTypes' => [],
        'origins' => [],
        'intrinsicWrappers' => [],
        'patternSynonyms' => [],
        'classes' => [],
        'classAssociatedTypes' => [],
    ];
    $scopes = hidingScopes($exports, $import->hiding);
    $hiding = $scopes['top'];
    $hiddenValues = $scopes['all'];

    if ($import->kind === 'glob') {
        foreach ($exports['env'] as $name => $scheme) {
            if (! isset($hiddenValues[$name])) {
                $selected['env'][$name] = $scheme;
                if (isset($exports['origins'][$name])) {
                    $selected['origins'][$name] = $exports['origins'][$name];
                }
                if (isset($exports['intrinsicWrappers'][$name])) {
                    $selected['intrinsicWrappers'][$name] = $exports['intrinsicWrappers'][$name];
                }
            }
        }

        foreach ($exports['typeSynonyms'] as $name => $type) {
            if (! isset($hiding[$name])) {
                $selected['typeSynonyms'][$name] = $type;
            }
        }

        foreach ($exports['data'] as $name => $info) {
            if (! isset($hiding[$name])) {
                $selected['data'][$name] = $info;
                continue;
            }

            // Hiding the type constructor does not hide its constructors or
            // field selectors. A record update through a visible field still
            // needs this declaration's field order and constructor arity, but
            // the type name itself must stay out of unqualified type scope.
            foreach ([
                ...\array_keys($info['constructors'] ?? []),
                ...\array_keys($info['fieldSelectors'] ?? []),
            ] as $child) {
                if (! isset($hiddenValues[$child]) && isset($exports['env'][$child])) {
                    $selected['hiddenData'][$name] = $info;

                    break;
                }
            }
        }

        foreach ($exports['patternSynonyms'] ?? [] as $name => $definition) {
            if (! isset($hiding[$name])) {
                $selected['patternSynonyms'][$name] = $definition;
                mergePatternSynonymSupport($selected, $definition);
            }
        }

        foreach ($exports['ambientTypes'] ?? [] as $name => $_) {
            if (! isset($hiding[$name])) {
                $selected['ambientTypes'][$name] = true;
            }
        }

        foreach ($exports['constructorRenames'] ?? [] as $alias => $canonical) {
            if (! isset($hiddenValues[$alias]) && isset($selected['env'][$alias])) {
                $selected['constructorRenames'][$alias] = $canonical;
            }
        }

        // A class is a type-level entity of its own: `module M` must re-export
        // it, not just its methods.
        foreach ($exports['classes'] ?? [] as $name => $methods) {
            if (! isset($hiding[$name])) {
                $selected['classes'][$name] = $methods;
            }
        }

        foreach ($exports['classAssociatedTypes'] ?? [] as $name => $associatedTypes) {
            if (! isset($hiding[$name])) {
                $selected['classAssociatedTypes'][$name] = $associatedTypes;
            }
        }

        return $selected;
    }

    if ($import->kind === 'named') {
        foreach ($import->items as $item) {
            $name = $item->name;
            $localName = $item->asName ?? $name;
            if (isset($hiding[$localName])) {
                continue;
            }

            if ($item->pattern) {
                $definition = $exports['patternSynonyms'][$name] ?? null;
                if ($definition === null) {
                    throw new TypeError(appendDidYouMean(
                        'module `' . Ast\moduleName($import->path) . "` does not export pattern `{$name}`",
                        $name,
                        \array_keys($exports['patternSynonyms'] ?? []),
                    ));
                }

                $selected['patternSynonyms'][$localName] = $definition;
                mergePatternSynonymSupport($selected, $definition);

                continue;
            }

            $matched = false;

            if (! $item->typeNamespace && isset($exports['env'][$name])) {
                $selected['env'][$localName] = $exports['env'][$name];
                if (isset($exports['origins'][$name])) {
                    $selected['origins'][$localName] = $exports['origins'][$name];
                }
                if (isset($exports['intrinsicWrappers'][$name])) {
                    $selected['intrinsicWrappers'][$localName] = $exports['intrinsicWrappers'][$name];
                }
                if ($localName !== $name && isConstructorName($name)) {
                    $selected['constructorRenames'][$localName] = $name;
                }
                if (isset($exports['constructorRenames'][$name])) {
                    $selected['constructorRenames'][$localName] = $exports['constructorRenames'][$name];
                }
                $matched = true;
            }

            if (isset($exports['typeSynonyms'][$name])) {
                $selected['typeSynonyms'][$localName] = $exports['typeSynonyms'][$name];
                $matched = true;
            }

            if (isset($exports['data'][$name])) {
                $info = $exports['data'][$name];
                $info['fieldSelectors'] = selectedFieldSelectors($info, $item);
                $selected['data'][$localName] = $info;
                $matched = true;
            }

            if (! $item->typeNamespace && isset($exports['patternSynonyms'][$name])) {
                $selected['patternSynonyms'][$localName] = $exports['patternSynonyms'][$name];
                mergePatternSynonymSupport($selected, $exports['patternSynonyms'][$name]);
                $matched = true;
            }

            if (isset($exports['ambientTypes'][$name])) {
                $selected['ambientTypes'][$localName] = true;
                $matched = true;
            }

            $classMethods = $exports['classes'][$name] ?? null;
            if ($classMethods !== null) {
                $selectedMethods = ($item->methods === null || $item->methods === 'every')
                    ? $classMethods
                    : \array_values(\array_intersect($classMethods, $item->methods));
                selectImportedChildren(
                    $selected,
                    $exports,
                    $classMethods,
                    ($item->methods === null || $item->methods === 'every') ? $classMethods : $item->methods,
                    "class `{$name}` has no method",
                );
                $selected['classes'][$localName] = $selectedMethods;
                if (isset($exports['classAssociatedTypes'][$name])) {
                    $selected['classAssociatedTypes'][$localName] = $exports['classAssociatedTypes'][$name];
                }
                $matched = true;
            }

            $children = [
                ...(isset($exports['data'][$name]['constructors'])
                    ? \array_keys($exports['data'][$name]['constructors'])
                    : []),
                ...\array_keys($exports['data'][$name]['fieldSelectors'] ?? []),
            ];
            if ($children !== [] && $item->methods !== null) {
                selectImportedChildren(
                    $selected,
                    $exports,
                    $children,
                    $item->methods === 'every' ? $children : $item->methods,
                    "`{$name}` has no constructor",
                );
            }

            if (! $matched) {
                $moduleName = Ast\moduleName($import->path);
                $exported = [
                    ...\array_keys($exports['env'] ?? []),
                    ...\array_keys($exports['typeSynonyms'] ?? []),
                    ...\array_keys($exports['data'] ?? []),
                    ...\array_keys($exports['patternSynonyms'] ?? []),
                    ...\array_keys($exports['ambientTypes'] ?? []),
                    ...\array_keys($exports['classes'] ?? []),
                ];

                throw new TypeError(appendDidYouMean(
                    "module `{$moduleName}` does not export `{$name}`",
                    $name,
                    \array_values(\array_unique($exported)),
                ));
            }
        }

        return $selected;
    }

    foreach ($exports['env'] as $name => $scheme) {
        if (! isset($hiddenValues[$name])) {
            $selected['env'][$name] = $scheme;
            if (isset($exports['origins'][$name])) {
                $selected['origins'][$name] = $exports['origins'][$name];
            }
            if (isset($exports['intrinsicWrappers'][$name])) {
                $selected['intrinsicWrappers'][$name] = $exports['intrinsicWrappers'][$name];
            }
        }
    }

    foreach ($exports['typeSynonyms'] as $name => $type) {
        if (! isset($hiding[$name])) {
            $selected['typeSynonyms'][$name] = $type;
        }
    }

    foreach ($exports['data'] as $name => $info) {
        if (! isset($hiding[$name])) {
            $selected['data'][$name] = $info;
            continue;
        }

        foreach ([
            ...\array_keys($info['constructors'] ?? []),
            ...\array_keys($info['fieldSelectors'] ?? []),
        ] as $child) {
            if (! isset($hiddenValues[$child]) && isset($exports['env'][$child])) {
                $selected['hiddenData'][$name] = $info;

                break;
            }
        }
    }

    foreach ($exports['classes'] ?? [] as $name => $methods) {
        if (! isset($hiding[$name])) {
            $selected['classes'][$name] = $methods;
        }
    }

    foreach ($exports['patternSynonyms'] ?? [] as $name => $definition) {
        if (! isset($hiding[$name])) {
            $selected['patternSynonyms'][$name] = $definition;
            mergePatternSynonymSupport($selected, $definition);
        }
    }

    foreach ($exports['ambientTypes'] ?? [] as $name => $_) {
        if (! isset($hiding[$name])) {
            $selected['ambientTypes'][$name] = true;
        }
    }

    foreach ($exports['constructorRenames'] ?? [] as $alias => $canonical) {
        if (! isset($hiddenValues[$alias]) && isset($selected['env'][$alias])) {
            $selected['constructorRenames'][$alias] = $canonical;
        }
    }

    return $selected;
}
