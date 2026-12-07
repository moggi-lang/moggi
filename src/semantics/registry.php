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

    foreach ($interface->env() as $name => $scheme) {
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

    foreach ($interface->typeSynonyms() as $name => $type) {
        $state->typeSynonyms[$name] = $type;
        installTypeSynonymKind($state, $name, $type);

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
        Kinds\registerTypeKind($state, $name, Kinds\kindFromDataInfo($info), $info['declaringModule'] ?? '');
        Kinds\installPromotedFromDataInfo($state, $name, $info);
    }

    foreach ($importContext->classes as $name => $info) {
        $state->classes[$name] = $info;
    }
    $state->classParamKindsCache = null;
    syncAssociatedFamiliesFromClasses($state);

    $state->qualifiedModules = $interface->qualifiedModules;
    $state->qualifiedOrigins = $interface->qualifiedOrigins();
    $state->qualifiedEnv = $interface->qualifiedEnv();
    $state->qualifiedData = $interface->qualifiedData();
    $state->qualifiedTypeSynonyms = $interface->qualifiedTypeSynonyms();
    $state->intrinsicWrappers = $interface->intrinsicWrappers();

    $state->ambiguousImports = $interface->ambiguousNames();
    $state->classModuleScopes = $importContext->classScopes;
    $state->externalFns = $interface->externalFns();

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

function registerTypeDeclarations(TypeCheckState $state, Ast\Program $program): void
{
    foreach ($program->items as $item) {
        if ($item instanceof Ast\DataDecl) {
            shadowImportedType($state, $item->name);
            registerData($state, $item);
            registerSurfaceConstructorAlias($state, $item, $program->exports);
        }

        if ($item instanceof Ast\TypeSynonymDecl) {
            shadowImportedType($state, $item->name);
            registerTypeSynonym($state, $item);
        }

        if ($item instanceof Ast\ForeignTypeDecl) {
            registerForeignType($state, $item);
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
 * Drop the declaration an import put under a name this module declares itself.
 *
 * A spelling denotes one declaration per module, so `Data.Monoid` declares
 * `First` while `Data.Semigroup` exports a different `First`, and the module's
 * own declaration has to take the name over. Registration then judges a
 * duplicate against this module's own declarations only.
 */
function shadowImportedType(TypeCheckState $state, string $name): void
{
    $info = $state->data[$name] ?? null;
    if (! \is_array($info)) {
        return;
    }

    $here = $state->currentModule ?? $state->module ?? null;
    $declaredIn = $info['declaringModule'] ?? null;
    $fromElsewhere = \is_string($declaredIn) && $declaredIn !== ''
        && $declaredIn !== $here;

    if (($info['imported'] ?? false) !== true && ! $fromElsewhere) {
        return;
    }

    foreach (\array_keys($info['constructors'] ?? []) as $ctor) {
        unset(
            $state->env[$ctor],
            $state->constructorRenames[$ctor],
            $state->promoted[$ctor],
        );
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
 * @return list<array{module: string, class: string, head: Ast\TypeNode, constraints: list<Ast\TypeNode>, intrinsicMethods: list<string>, associatedEquations: array<string, array{lhsArgs: list<Ast\TypeNode>, rhs: Ast\TypeNode}>}>
 */
function projectInstancesFromProgram(
    Ast\Program $program,
    ClassDeriveFacts $facts,
    ?string $moduleName = null,
    array $dataDecls = [],
    array $dataModules = [],
): array
{
    $instances = [];
    $mod = $moduleName ?? $program->module ?? '';
    foreach ($program->items as $item) {
        if ($item instanceof Ast\InstanceDecl) {
            $instances[] = [
                'module' => $mod,
                'class' => $item->class,
                'instanceHead' => $item->head,
                'constraints' => $item->constraints,
                'intrinsicMethods' => instanceIntrinsicMethods($item),
                'syntheticLiteral' => $item->syntheticLiteral,
                'associatedEquations' => associatedEquationsMapFromDecl($item),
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
        $local = $dataModules[$mod . '::' . $name] ?? null;
        if (! isset($record['headModule'])) {
            $instances[$index]['headModule'] = $local ?? $mod;
        }
        $declaring = $local ?? $dataModules[$name] ?? null;
        if (\is_string($declaring) && $declaring !== '') {
            $instances[$index]['headDeclaringModule'] = $declaring;
        }
    }

    return $instances;
}

/** The type constructor an instance head is spelled with, or null when it is not a name. */
function instanceHeadSpelling(mixed $head): ?string
{
    if ($head instanceof Ast\TypeCon || $head instanceof Ast\TypePromoted) {
        return $head->name;
    }

    if ($head instanceof Ast\TypeApp) {
        return instanceHeadSpelling($head->con);
    }

    return null;
}

