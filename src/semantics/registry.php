<?php declare(strict_types=1);

namespace Moggi\Semantics\Registry;

use Moggi\Modules\ImportContext;
use Moggi\Semantics\Deriving\ClassDeriveFacts;
use Moggi\Semantics\Kinds;
use Moggi\Semantics\Types\TypeCheckState;
use Moggi\Syntax\Ast;

use function Moggi\Semantics\Deriving\derivedProjectInstanceRecords;
use function Moggi\Semantics\Deriving\standaloneDerivingProjectRecords;
use function Moggi\Semantics\Foreign\foreignParamNames;
use function Moggi\Semantics\Types\associatedEquationsMapFromDecl;
use function Moggi\Semantics\Types\installTypeSynonymKind;
use function Moggi\Semantics\Types\instanceIntrinsicMethods;
use function Moggi\Semantics\Types\registerClass;
use function Moggi\Semantics\Types\registerClassMethodExportSchemes;
use function Moggi\Semantics\Types\registerConstructorAlias;
use function Moggi\Semantics\Types\registerData;
use function Moggi\Semantics\Types\registerForeignType;
use function Moggi\Semantics\Types\registerFunctionScheme;
use function Moggi\Semantics\Types\registerInferredFunctionPlaceholder;
use function Moggi\Semantics\Types\registerInferredSignatureScheme;
use function Moggi\Semantics\Types\registerTypeSynonym;
use function Moggi\Semantics\Types\substituteTypeAstParams;
use function Moggi\Semantics\Types\syncAssociatedFamiliesFromClasses;
use function Moggi\Semantics\Types\typeFail;
use function Moggi\Syntax\exportedChildrenSpec;
use function Moggi\Syntax\surfaceConstructorAlias;

/** Synthesize the `FunctionDecl` a foreign import registers its scheme through. */
function foreignFunctionDecl(Ast\ForeignImportDecl $item): Ast\FunctionDecl
{
    return new Ast\FunctionDecl(
        $item->name,
        $item->type,
        \array_map(
            static fn (string $param): Ast\PatVar => new Ast\PatVar($param),
            foreignParamNames($item->type),
        ),
        new Ast\SignatureOnly(),
        foreign: true,
    );
}

function applyImportContext(TypeCheckState $state, Ast\Program $program, ImportContext $importContext): void
{
    $interface = $importContext->interface;

    // A name this module declares itself shadows whatever an import spelled the
    // same way, exactly as a local type declaration does below. Without this an
    // import of `Data.List` (through `Prelude`) replaced `Data.Map`'s own
    // `lookup` with the list one, so `findWithDefault` and `member` lowered to
    // `Data.List.lookup` and crashed on a `Map` at run time. An instance method
    // is not a top-level declaration: it keeps resolving to the class method.
    $declaredValueNames = [];
    foreach ($program->items as $item) {
        if ($item instanceof Ast\FunctionDecl && ! $item->instanceMethod) {
            $declaredValueNames[$item->name] = true;
        } elseif ($item instanceof Ast\ForeignImportDecl) {
            $declaredValueNames[$item->name] = true;
        }
    }

    foreach ($interface->env() as $name => $scheme) {
        if (isset($declaredValueNames[$name])) {
            continue;
        }

        $state->env[$name] = $scheme;
    }

    // A name this module declares itself shadows whatever an import spelled the
    // same way. `Crypto.ECC` declares `type family Point curve`, while a module
    // in its import closure exports a `Point` of kind `Type`; filing the
    // imported kind here would put it in this module's own kind table, where
    // `kindEnvForState` prefers it to the declaration.
    $declaredTypeNames = [];
    foreach ($program->items as $item) {
        if ($item instanceof Ast\TypeSynonymDecl || $item instanceof Ast\DataDecl) {
            $declaredTypeNames[$item->name] = true;
        }
    }
    $state->declaredTypeNames = $declaredTypeNames;

    foreach ($interface->importedKinds() as $name => $kind) {
        if (isset($declaredTypeNames[$name])) {
            continue;
        }

        if (! isset($state->kindEnv[Kinds\canonicalTypeConName($name)])) {
            Kinds\registerTypeKind($state, $name, $kind);
        }
    }

    foreach ($interface->constructorRenames() as $local => $canonical) {
        $state->constructorRenames[$local] = $canonical;
    }

    $scopeModule = $state->currentModule ?? $state->module ?? '';
    foreach ($interface->typeSynonyms() as $name => $type) {
        $state->typeSynonyms[$name] = $type;
        installTypeSynonymKind($state, $name, $type);
        if (\is_string($scopeModule) && $scopeModule !== '' && isset($type['kind']) && $type['kind'] instanceof Kinds\Kind) {
            Kinds\registerModuleScopedTypeKind($state, $name, $type['kind'], $scopeModule);
        }

        // A synonym's body can name a family this module never imported; its
        // equations came along with the synonym and reduce it here.
        foreach ($type['support'] ?? [] as $supportName => $supportType) {
            if (isset($state->typeSynonyms[$supportName]) || isset($state->supportTypes[$supportName])) {
                continue;
            }
            $state->supportTypes[$supportName] = $supportType;
            installTypeSynonymKind($state, $supportName, $supportType);
        }
    }

    foreach ($interface->data() as $name => $info) {
        $state->data[$name] = $info;
        $state->data[$name]['imported'] = true;
        $declaring = \is_array($info) ? ($info['declaringModule'] ?? null) : null;
        if (! \is_string($declaring) || $declaring === '') {
            $declaring = ($info['result'] ?? null)?->module ?? '';
        }
        if (\is_string($declaring) && $declaring !== '') {
            $state->moduleData[$declaring][$name] = $info;
        }
        $kind = Kinds\kindFromDataInfo($info);
        Kinds\registerTypeKind($state, $name, $kind, $info['declaringModule'] ?? '');
        if (\is_string($scopeModule) && $scopeModule !== '') {
            Kinds\registerModuleScopedTypeKind($state, $name, $kind, $scopeModule);
        }
        Kinds\installPromotedFromDataInfo($state, $name, $info);
    }

    // Imported class associated types are visible names, while support data is
    // private to an exported representation. A support declaration must not
    // shadow a visible associated family of the same spelling.
    $associatedTypeNames = [];
    foreach ($program->items as $item) {
        if ($item instanceof Ast\ClassDecl) {
            foreach ($item->associatedTypes as $assoc) {
                $associatedTypeNames[$assoc->name] = true;
            }
        }
    }
    foreach ($importContext->classes as $classInfo) {
        if (\is_array($classInfo)) {
            foreach (\array_keys($classInfo['associatedTypes'] ?? []) as $associatedName) {
                $associatedTypeNames[(string) $associatedName] = true;
            }
        }
    }

    foreach ($interface->supportData() as $name => $info) {
        if (isset($state->data[$name])
            || isset($state->typeSynonyms[$name])
            || isset($state->supportTypes[$name])
            || isset($associatedTypeNames[$name])
        ) {
            continue;
        }
        $state->data[$name] = $info;
        $state->data[$name]['imported'] = true;
        $declaring = \is_array($info) ? ($info['declaringModule'] ?? null) : null;
        if (! \is_string($declaring) || $declaring === '') {
            $declaring = ($info['result'] ?? null)?->module ?? '';
        }
        Kinds\registerTypeKind($state, $name, Kinds\kindFromDataInfo($info), $declaring);
        Kinds\installPromotedFromDataInfo($state, $name, $info);
    }

    foreach ($importContext->classes as $name => $info) {
        $state->classes[$name] = $info;
    }
    $state->classParamKindsCache = null;
    syncAssociatedFamiliesFromClasses($state);

    $state->qualifiedModules = $interface->qualifiedModules;

    // A qualified import reaches its types by prefix, and the module that
    // declares one is the only place its kind can be read from: the flat
    // tables hold one kind per short name, so `Simple.Point` (arity one) and
    // `P256.Point` (arity zero) cannot both be there.
    foreach ($interface->qualifiedData() as $prefix => $types) {
        $namespace = $interface->qualifiedModules[$prefix] ?? null;
        foreach ($types as $name => $info) {
            $declaring = \is_array($info) ? ($info['declaringModule'] ?? null) : null;
            if (! \is_string($declaring) || $declaring === '') {
                $declaring = \is_string($namespace) ? $namespace : '';
            }
            if (\is_string($declaring) && $declaring !== '' && \is_array($info)) {
                $state->moduleData[$declaring][$name] = $info;
            }
            Kinds\registerModuleScopedTypeKind($state, $name, Kinds\kindFromDataInfo($info), $declaring);
        }
    }
    $state->qualifiedOrigins = $interface->qualifiedOrigins();
    $state->qualifiedEnv = $interface->qualifiedEnv();
    $state->qualifiedData = $interface->qualifiedData();
    $state->qualifiedTypeSynonyms = $interface->qualifiedTypeSynonyms();
    $state->intrinsicWrappers = $interface->intrinsicWrappers();

    $state->ambiguousImports = $interface->ambiguousNames();
    $state->classModuleScopes = $importContext->classScopes;

    // The import's call target is for names this module does not declare itself.
    // Otherwise a module that defines `lookup` and also imports it (a `Prelude`
    // re-export of `Data.List`) lowered its own calls to the imported function,
    // which is how `Data.Map.findWithDefault` came to call `Data.List.lookup` on
    // a `Map`.
    $externalFns = $interface->externalFns();
    foreach (\array_keys($declaredValueNames) as $name) {
        unset($externalFns[$name]);
    }
    $state->externalFns = $externalFns;

    $world = $importContext->instanceWorld;
    $state->instanceWorld = $world;
    $index = $world->index();
    $state->projectInstancesByClass = $index['byClass'];
    $state->projectInstancesByClassHead = $index['byClassHead'];
    $state->associatedEquations = $index['associatedEquations'];
    $state->ambiguousTypeNames = \array_fill_keys($world->ambiguousTypeNames(), true);

    $state->currentModule = $importContext->currentModule;
    $state->checkedInstances = [];
    $state->programModuleBackend = $program->moduleBackend;

    syncAssociatedFamiliesFromClasses($state);
}

/**
 * Enter every data type a program declares in the kind table, at its arity.
 *
 * A declaration may name a type declared further down the file:
 *
 *   data View m = OnEvent (Handlers m) (View m)
 *   data Handlers m = Handlers { … }
 *
 * The use is kind-checked while `View` is registered, before `Handlers` is, so
 * the whole file's names have to be in the table first. The declaration's own
 * body replaces the arity-only entry with the inferred kind
 * ({@see Types\registerData}).
 */
function registerLocalTypeArities(TypeCheckState $state, Ast\Program $program): void
{
    foreach ($program->items as $item) {
        if ($item instanceof Ast\DataDecl
            && ! isset($state->kindEnv[Kinds\canonicalTypeConName($item->name)])) {
            Kinds\registerTypeKind($state, $item->name, Kinds\dataKind(\count($item->params)));
        }
    }
}

function registerTypeDeclarations(TypeCheckState $state, Ast\Program $program): void
{
    registerLocalTypeArities($state, $program);

    // A field may name a record declared further down the module. The heads are
    // registered in source order, so the kind of a name that is not registered
    // yet is answered from its declaration when the field asks for it.
    $seenTypeSynonymNames = [];
    foreach ($program->items as $item) {
        if ($item instanceof Ast\DataDecl) {
            $state->pendingDataDecls[Kinds\canonicalTypeConName($item->name)] = $item;
        }
        if ($item instanceof Ast\TypeSynonymDecl && ! $item->isFamily) {
            if (isset($seenTypeSynonymNames[$item->name])) {
                throw typeFail($state, "duplicate type synonym `{$item->name}`", $item);
            }
            $seenTypeSynonymNames[$item->name] = true;
            $state->pendingTypeSynonymDecls[$item->name] = $item;
        }
    }

    // A local declaration shadows an imported one of the same name before any
    // field type is elaborated, so a type declared further down the module
    // still refers to this module's declaration.
    foreach ($program->items as $item) {
        if ($item instanceof Ast\DataDecl) {
            $shadowed = [];
            foreach ($item->constructors as $ctor) {
                $shadowed[$ctor->name] = true;
                foreach ($ctor->fields as $field) {
                    if ($field->name !== null && $field->name !== '' && ! \str_starts_with($field->name, '$')) {
                        $shadowed[$field->name] = true;
                    }
                }
            }
            shadowImportedType($state, $item->name, $shadowed);
            Kinds\forgetLocalTypeKind($state, $item->name);
        }

        if ($item instanceof Ast\TypeSynonymDecl) {
            shadowImportedType($state, $item->name);
            Kinds\forgetLocalTypeKind($state, $item->name);
        }
    }

    registerLocalPromotedConstructors($state, $program);

    foreach ($program->items as $item) {
        if ($item instanceof Ast\TypeSynonymDecl) {
            // A synonym referenced before its declaration was registered on
            // demand; do not register it a second time.
            if (! $item->isFamily) {
                if (! isset($state->pendingTypeSynonymDecls[$item->name])) {
                    continue;
                }
                unset($state->pendingTypeSynonymDecls[$item->name]);
            }
            registerTypeSynonym($state, $item);
        }

        if ($item instanceof Ast\ForeignTypeDecl) {
            registerForeignType($state, $item);
        }
    }

    foreach ($program->items as $item) {
        if ($item instanceof Ast\DataDecl) {
            registerData($state, $item);
            registerSurfaceConstructorAlias($state, $item, $program->exports);
        }

        if ($item instanceof Ast\ClassDecl) {
            if (! isset($state->classes[$item->name])) {
                registerClass($state, $item, $state->currentModule ?? '');
            }
            registerClassMethodExportSchemes($state, $item);
        }
    }
}

/**
 * Preinstall promoted constructors for the module's own data declarations.
 *
 * A type synonym's right-hand side can quote a constructor declared later in
 * the same module; the promoted entry must exist before the synonym is
 * elaborated so kind checking sees its arity and arguments.
 */
function registerLocalPromotedConstructors(TypeCheckState $state, Ast\Program $program): void
{
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\DataDecl) {
            continue;
        }
        foreach ($item->constructors as $ctor) {
            if (isset($state->promoted[$ctor->name]) || $ctor->isGadt()) {
                continue;
            }
            $argKinds = [];
            $promotable = true;
            foreach ($ctor->fields as $field) {
                $fieldName = $field->type instanceof Ast\TypeCon ? $field->type->name : null;
                if ($fieldName === null
                    || (! isset($state->data[$fieldName])
                        && ! isset($state->pendingDataDecls[Kinds\canonicalTypeConName($fieldName)]))
                ) {
                    $promotable = false;

                    break;
                }
                $argKinds[] = new Kinds\KCon($fieldName);
            }
            if (! $promotable) {
                continue;
            }
            $entry = ['data' => $item->name];
            if ($argKinds !== []) {
                $entry['argKinds'] = $argKinds;
            }
            $state->promoted[$ctor->name] = $entry;
        }
    }

}

/**
 * Drop the declaration an import put under a name this module declares itself.
 *
 * A spelling denotes one declaration per module, so `Data.Monoid` declares
 * `First` while `Data.Semigroup` exports a different `First`, and the module's
 * own declaration has to take the name over. Registration then judges a
 * duplicate against this module's own declarations only.
 */
function shadowImportedType(TypeCheckState $state, string $name, array $shadowedValues = []): void
{
    $here = $state->currentModule ?? $state->module ?? null;
    $syn = $state->typeSynonyms[$name] ?? null;
    if (\is_array($syn) && ($syn['family'] ?? false) !== true) {
        $declaredIn = $syn['module'] ?? null;
        if (! \is_string($declaredIn) || $declaredIn === '' || $declaredIn !== $here) {
            unset($state->typeSynonyms[$name]);
        }
    }

    $info = $state->data[$name] ?? null;
    if (! \is_array($info)) {
        return;
    }

    $declaredIn = $info['declaringModule'] ?? null;
    $fromElsewhere = \is_string($declaredIn) && $declaredIn !== ''
        && $declaredIn !== $here;

    if (($info['imported'] ?? false) !== true && ! $fromElsewhere) {
        return;
    }

    foreach (\array_keys($info['constructors'] ?? []) as $ctor) {
        if (! isset($shadowedValues[$ctor])) {
            continue;
        }
        unset(
            $state->env[$ctor],
            $state->constructorRenames[$ctor],
            $state->promoted[$ctor],
        );
    }
    foreach (\array_keys($info['fieldSelectors'] ?? []) as $field) {
        if (isset($shadowedValues[$field])) {
            unset($state->env[$field]);
        }
    }

    unset($state->data[$name]);
}

/**
 * Register the constructor alias a module's own export list declares, so the
 * name the module gives the type constructs and matches wherever the declaration
 * is in scope (`Data.Tuple`'s `Solo (Solo, MkSolo)` -- the rule is
 * `Syntax\surfaceConstructorAlias`).
 *
 * @param ?list<array{tag: string, name: string, path?: list<string>, children?: array{mode: string, names: list<string>}, section?: string}> $exports
 */
function registerSurfaceConstructorAlias(TypeCheckState $state, Ast\DataDecl $decl, ?array $exports): void
{
    $constructors = \array_keys($state->data[$decl->name]['constructors'] ?? []);
    $canonical = surfaceConstructorAlias(
        $decl->name,
        $constructors,
        exportedChildrenSpec($exports, $decl->name),
    );
    if ($canonical !== null) {
        registerConstructorAlias($state, $decl->name, $canonical, $decl->name);
    }
}

function registerFunctionSchemesFromProgram(TypeCheckState $state, Ast\Program $program): void
{
    $seenFunctions = [];
    $inferredFunctions = [];

    foreach ($program->items as $item) {
        if ($item instanceof Ast\FunctionDecl || $item instanceof Ast\ForeignImportDecl) {
            $state->localDeclNames[$item->name] = true;
        }
    }

    foreach ($program->items as $item) {
        if ($item instanceof Ast\ForeignImportDecl) {
            if (isset($seenFunctions[$item->name])) {
                throw typeFail($state, \sprintf('duplicate function `%s`', $item->name), $item);
            }
            $seenFunctions[$item->name] = true;
            registerFunctionScheme($state, foreignFunctionDecl($item));

            continue;
        }

        if (! $item instanceof Ast\FunctionDecl) {
            continue;
        }

        if (isset($seenFunctions[$item->name])) {
            throw typeFail($state, \sprintf('duplicate function `%s`', $item->name), $item);
        }
        $seenFunctions[$item->name] = true;

        if (Ast\hasDeclaredSignature($item)) {
            registerFunctionScheme($state, $item);
        } elseif ($item->inferredSignatureType !== null) {
            registerInferredSignatureScheme($state, $item);
        } elseif (! $item->signatureOnly) {
            $inferredFunctions[] = $item;
        }
    }

    foreach ($inferredFunctions as $function) {
        registerInferredFunctionPlaceholder($state, $function);
    }
}

/**
 * Build project-instance records (including associated equations) from a single program.
 *
 * This is the record shape a module is its own instance world in — the
 * single-module boundary `applyImportContext` falls back to, and the shape the
 * project collector produces for the same declarations (a record for every
 * instance declaration, plus the ones data declarations and standalone deriving
 * declarations contribute).
 *
 * `$dataDecls` is what a standalone `deriving instance` needs to answer for a type the program
 * does not declare itself: the project collector passes the whole project, the single-module
 * route passes the program's own declarations.
 *
 * @param array<string, Ast\DataDecl> $dataDecls every data/newtype the caller can name
 * @param array<string, string> $headModules `module::name` to the module that declares it, resolved
 *   the way that module resolves the spelling; answers an instance head whose type the instance's
 *   module imports and another module also declares
 * @return list<array{module: string, class: string, head: Ast\TypeNode, constraints: list<Ast\TypeNode>, intrinsicMethods: list<string>, associatedEquations: array<string, array{lhsArgs: list<Ast\TypeNode>, rhs: Ast\TypeNode}>}>
 */
function projectInstancesFromProgram(
    Ast\Program $program,
    ClassDeriveFacts $facts,
    ?string $moduleName = null,
    array $dataDecls = [],
    array $dataModules = [],
    array $headModules = [],
): array
{
    $instances = [];
    $mod = $moduleName ?? $program->module ?? '';
    $associatedDefaults = classAssociatedTypeDefaults($program);
    $localSynonyms = [];
    foreach ($program->items as $item) {
        if ($item instanceof Ast\TypeSynonymDecl && ! $item->isFamily) {
            $localSynonyms[$item->name] = true;
        }
    }
    foreach ($program->items as $item) {
        if ($item instanceof Ast\InstanceDecl) {
            $instances[] = [
                'module' => $mod,
                'class' => $item->class,
                'instanceHead' => $item->head,
                'constraints' => $item->constraints,
                'intrinsicMethods' => instanceIntrinsicMethods($item),
                'syntheticLiteral' => $item->syntheticLiteral,
                'associatedEquations' => associatedEquationsWithDefaults(
                    associatedEquationsMapFromDecl($item),
                    $associatedDefaults[$item->class] ?? null,
                    $item,
                ),
                'line' => $item->line,
                'col' => $item->col,
                'sourceFile' => $item->sourceFile,
            ];

            continue;
        }

        if ($item instanceof Ast\DataDecl && $item->derivingClasses !== []) {
            foreach (derivedProjectInstanceRecords($item, $mod, $facts) as $record) {
                $instances[] = $record;
            }

            continue;
        }

        if ($item instanceof Ast\StandaloneDerivingDecl) {
            foreach (standaloneDerivingProjectRecords($item, $mod, $facts, $dataDecls) as $record) {
                $instances[] = $record;
            }
        }
    }

    foreach ($instances as $index => $record) {
        $name = instanceHeadSpelling($record['instanceHead'] ?? null);
        if ($name === null) {
            continue;
        }
        $local = $dataModules[$mod . '::' . $name] ?? (isset($localSynonyms[$name]) ? $mod : null);
        if (! isset($record['headModule'])) {
            $instances[$index]['headModule'] = $local ?? $mod;
        }
        // `$headModules` answers what the instance's own module means by the
        // spelling. `$dataModules` holds one entry per spelling for the whole
        // project, so with two modules declaring `Version` it names whichever
        // the canonical order reached first -- not the declaration this
        // instance's module imports.
        $declaring = $local ?? $headModules[$mod . '::' . $name] ?? $dataModules[$name] ?? null;
        if (\is_string($declaring) && $declaring !== '') {
            $instances[$index]['headDeclaringModule'] = $declaring;
        }
    }

    return $instances;
}

/** The type constructor an instance head is spelled with, or null when it is not a name. */
function instanceHeadSpelling(mixed $head): ?string
{
    if ($head instanceof Ast\TypeCon
        || $head instanceof Ast\TypePromoted
        || $head instanceof Ast\TypeQualified
    ) {
        return $head->name;
    }

    if ($head instanceof Ast\TypeApp) {
        return instanceHeadSpelling($head->con);
    }

    return null;
}


/**
 * The default equation each class gives its associated types, keyed by class
 * name and then by family name.
 *
 * A class may write `type Arg e = ()`; an instance that leaves the type out
 * takes the default, so the instance record has to carry the equation before
 * anything reads it.
 *
 * @return array<string, array{params: list<string>, defaults: array<string, Ast\TypeNode>}>
 */
function classAssociatedTypeDefaults(Ast\Program $program): array
{
    $result = [];
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\ClassDecl) {
            continue;
        }

        $params = [];
        foreach ($item->params as $param) {
            $params[] = $param->name;
        }

        $defaults = [];
        foreach ($item->associatedTypes as $assoc) {
            if ($assoc->default !== null) {
                $defaults[$assoc->name] = $assoc->default;
            }
        }

        $result[$item->name] = ['params' => $params, 'defaults' => $defaults];
    }

    return $result;
}

/**
 * Add the equations an instance inherits from the class defaults.
 *
 * @param array<string, array{lhsArgs: list<Ast\TypeNode>, rhs: Ast\TypeNode}> $equations
 * @param ?array{params: list<string>, defaults: array<string, Ast\TypeNode>} $classInfo
 * @return array<string, array{lhsArgs: list<Ast\TypeNode>, rhs: Ast\TypeNode}>
 */
function associatedEquationsWithDefaults(array $equations, ?array $classInfo, Ast\InstanceDecl $decl): array
{
    if ($classInfo === null || $classInfo['defaults'] === []) {
        return $equations;
    }

    $paramCount = \count($classInfo['params']);
    $headArgs = instanceHeadArgumentTypes($decl->head, $paramCount);
    if ($paramCount === 0 || \count($headArgs) !== $paramCount) {
        return $equations;
    }

    foreach ($classInfo['defaults'] as $famName => $default) {
        if (isset($equations[$famName])) {
            continue;
        }

        $equations[$famName] = [
            'lhsArgs' => $headArgs,
            'rhs' => substituteTypeVariables($default, $classInfo['params'], $headArgs),
        ];
    }

    return $equations;
}

/**
 * The type arguments of an instance head, one per class parameter.
 *
 * @return list<Ast\TypeNode>
 */
function instanceHeadArgumentTypes(Ast\TypeNode $head, int $paramCount): array
{
    if ($paramCount === 1) {
        return [$head];
    }

    if ($head instanceof Ast\TypeApp && \count($head->args) === $paramCount) {
        return $head->args;
    }

    return [];
}

/**
 * Replace the class parameters a default mentions by the instance's head types:
 * `type Arg e = F e` on `instance C Bool` becomes `type Arg Bool = F Bool`.
 *
 * @param list<string> $paramNames
 * @param list<Ast\TypeNode> $headArgs
 */
function substituteTypeVariables(Ast\TypeNode $type, array $paramNames, array $headArgs): Ast\TypeNode
{
    $mapping = [];
    foreach ($paramNames as $i => $name) {
        if (isset($headArgs[$i])) {
            $mapping[$name] = $headArgs[$i];
        }
    }

    return substituteTypeAstParams($type, $mapping);
}
