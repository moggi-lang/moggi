<?php declare(strict_types=1);

namespace Moggi\Modules;

use Moggi\IR;
use Moggi\Semantics\Kinds\Kind;
use Moggi\Semantics\TypeExpr\Scheme;
use Moggi\Semantics\Types\TypeCheckState;
use Moggi\Semantics\Types\TypeError;
use Moggi\Syntax\Ast;


use function Moggi\Backend\backendById;
use function Moggi\Backend\Php\Naming\basePhpFunctionName;
use function Moggi\Backend\Php\Naming\phpSafeNamespaceAliases;
use function Moggi\Errors\appendDidYouMean;
use function Moggi\Semantics\Exhaustiveness\trueBindingOrigins;
use function Moggi\Semantics\IoBoundary\functionReturnsIo;
use function Moggi\Semantics\Kinds\dataKind;
use function Moggi\Semantics\Kinds\kindFromDataInfo;
use function Moggi\Semantics\Kinds\registerTypeKind;
use function Moggi\Semantics\Types\evidenceFunctionName;
use function Moggi\Semantics\Types\isCoercionClass;
use function Moggi\Syntax\Ast\moduleName;
use function Moggi\Syntax\exportedChildrenSpec;
use function Moggi\Syntax\surfaceConstructorAlias;

/**
 * @return array{
 *   origins: array<string, array{namespace: string, phpName: string, module: string}>,
 *   arity: array<string, int>
 * }
 */
function moduleEvidenceMeta(
    Ast\Program $program,
    string $moduleName,
    string $namespace,
    string $cacheKey = '',
): array {
    static $cache = [];
    $key = $cacheKey !== ''
        ? $cacheKey
        : ($moduleName . "\0" . $namespace . "\0" . \spl_object_id($program));
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $origins = [];
    $arity = [];
    foreach ($program->instanceEvidence as $ev) {
        if (\is_array($ev)) {
            $name = $ev['evidenceName'] ?? null;
            if (! \is_string($name)) {
                continue;
            }
            $arity[$name] = \count($ev['contextParams'] ?? []);
            $origins[$name] = [
                'namespace' => $namespace,
                'phpName' => $name,
                'module' => $moduleName,
            ];

            continue;
        }
        $arity[$ev->evidenceName] = \count($ev->contextParams);
        $origins[$ev->evidenceName] = [
            'namespace' => $namespace,
            'phpName' => $ev->evidenceName,
            'module' => $moduleName,
        ];
    }

    foreach ($program->items as $item) {
        if (! $item instanceof Ast\InstanceDecl) {
            continue;
        }
        $name = evidenceFunctionName($item->class, $item->head, $moduleName);
        if (! isset($origins[$name])) {
            $origins[$name] = [
                'namespace' => $namespace,
                'phpName' => $name,
                'module' => $moduleName,
            ];
        }
        if (! isset($arity[$name])) {
            $arity[$name] = \count($item->constraints);
        }
    }

    return $cache[$key] = ['origins' => $origins, 'arity' => $arity];
}

/**
 * Evidence origins/arity for one unit, merging its pre-check program with its
 * checked program.
 *
 * The pre-check AST carries hand-written `instance` declarations, but inline
 * `deriving (…)` clauses only expand into evidence functions during type
 * checking, so their factories exist solely on the checked program. Scanning
 * just one of the two misses cases: the pre-check program misses every derived
 * instance (`instance Eq (WrapA)` synthesized from `deriving`), while the
 * checked program can drop declarations the pre-check tree still holds.
 *
 * @param array<string, mixed> $unit
 * @return array{origins: array<string, array{namespace: string, phpName: string, module: string}>, arity: array<string, int>}
 */
function unitEvidenceMeta(array $unit, string $moduleName, string $namespace, string $cacheKey = ''): array
{
    $facts = $unit['facts']['evidence'] ?? null;
    if (\is_array($facts) && isset($facts['origins'], $facts['arity'])) {
        return $facts;
    }

    $metas = [];
    foreach (['program', 'checkedProgram'] as $slot) {
        $program = $unit[$slot] ?? null;
        if (! ($program instanceof Ast\Program)) {
            continue;
        }

        $key = $cacheKey === '' ? '' : $cacheKey . "\0" . $slot;
        $metas[] = moduleEvidenceMeta($program, $moduleName, $namespace, $key);
    }

    return mergeEvidenceMetas($metas);
}

/**
 * First-wins merge of evidence metas (the pre-check tree first, so
 * hand-written instances keep their spellings over elaborated ones).
 *
 * @param list<array{origins: array<string, array{namespace: string, phpName: string, module: string}>, arity: array<string, int>}> $metas
 * @return array{origins: array<string, array{namespace: string, phpName: string, module: string}>, arity: array<string, int>}
 */
function mergeEvidenceMetas(array $metas): array
{
    $origins = [];
    $arity = [];
    foreach ($metas as $meta) {
        foreach ($meta['origins'] as $evName => $origin) {
            if (isset($origins[$evName])) {
                continue;
            }
            $origins[$evName] = $origin;
            if (! isset($meta['arity'][$evName])) {
                throw new \LogicException(
                    "evidence `{$evName}` was published by module `{$origin['module']}` without a runtime arity",
                );
            }
            $arity[$evName] = $meta['arity'][$evName];
        }
    }

    return ['origins' => $origins, 'arity' => $arity];
}

/**
 * Runtime arity of every evidence factory a unit publishes.
 *
 * The checked program is authoritative: elaborating an instance adds the superclass dictionaries its
 * pre-check declaration does not spell, so `instance Monoid (Dual a)` takes two slots where the
 * parsed declaration shows one. A name only the parsed tree carries (a module this run did not
 * check) keeps its declared count.
 *
 * @param array<string, mixed> $unit
 * @return array<string, int>
 */
/**
 * Identity of a unit's parsed tree and the spelling its evidence names are built under.
 *
 * The key a caller passes to {@see unitEvidenceArities()} so that the superclass expansion of its
 * instances is computed once even though every importing module asks for it. It is the same shape
 * the importing loop already builds for `unitEvidenceMeta()`.
 *
 * @param array<string, mixed> $unit
 */
function unitEvidenceMemoKey(array $unit, string $moduleName, string $namespace): string
{
    return $moduleName . "\0" . $namespace . "\0" . \hash(
        'xxh3',
        (string) ($unit['source'] ?? '') . "\0" . (string) ($unit['path'] ?? ''),
    );
}

function unitEvidenceArities(
    array $unit,
    string $moduleName,
    string $namespace,
    string $cacheKey = '',
    array $classes = [],
): array {
    $checked = $unit['facts']['evidenceChecked']['arity'] ?? null;
    if (! \is_array($checked)) {
        $program = $unit['checkedProgram'] ?? null;
        $checked = $program instanceof Ast\Program
            ? moduleEvidenceMeta(
                $program,
                $moduleName,
                $namespace,
                $cacheKey === '' ? '' : $cacheKey . "\0checkedProgram",
            )['arity']
            : [];
    }

    $parsed = unitEvidenceMeta($unit, $moduleName, $namespace, $cacheKey)['arity'];
    if ($classes !== []) {
        $parsed = withExpandedInstanceArities($unit, $parsed, $classes, $cacheKey, $moduleName);
    }

    return $checked + $parsed;
}

/**
 * Replace the arity of every hand-written instance with its superclass-expanded dictionary count.
 *
 * The pre-check tree counts the constraints an instance spells, but a factory's slots are the
 * instance context *closed under its classes' superclasses*: `instance Ord a => Ord (List a)`
 * takes `Eq a` and `Ord a`, so it publishes two slots, and the checker elaborates calls that way.
 * A module checked in this run publishes the checked count; this is the same number for a module
 * only parsed, using the class declarations every unit in the compilation carries.
 *
 * A compilation asks for this once per importing module for *every* unit in the build, so the
 * expansion is memoised: it is a function of the unit's source (its parsed tree) and of the class
 * declarations it is expanded against, and nothing else, which is what `$memoKey` and the class
 * fingerprint together identify. Two modules importing the same unit reuse one expansion instead
 * of walking its instances again.
 *
 * @param array<string, mixed> $unit
 * @param array<string, int> $arity
 * @param array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}> $classes
 * @param string $memoKey stable identity of the unit's parsed tree, or '' to skip the memo
 * @return array<string, int>
 */
function withExpandedInstanceArities(
    array $unit,
    array $arity,
    array $classes,
    string $memoKey = '',
    string $module = '',
): array {
    static $memo = [];

    $key = $memoKey === '' ? '' : $memoKey . "\0" . classesFingerprint($classes);
    if ($key !== '' && isset($memo[$key])) {
        return $memo[$key] + $arity;
    }

    $program = $unit['program'] ?? null;
    if (! $program instanceof Ast\Program) {
        return $arity;
    }

    $expanded = [];
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\InstanceDecl) {
            continue;
        }

        $expanded[evidenceFunctionName($item->class, $item->head, $module)] = parsedInstanceEvidenceArity($item, $classes);
    }

    if ($key !== '') {
        if (\count($memo) >= 4096) {
            $memo = [];
        }
        $memo[$key] = $expanded;
    }

    return $expanded + $arity;
}

/**
 * What a set of class declarations says about expansion, in one string.
 *
 * Only the class names, their parameter counts and their superclass heads reach
 * {@see parsedInstanceEvidenceArity()}, so those are what has to distinguish two class tables.
 *
 * @param array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}> $classes
 */
function classesFingerprint(array $classes): string
{
    if ($classes === []) {
        return '';
    }

    $parts = [];
    foreach ($classes as $name => $info) {
        $heads = [];
        foreach ($info['superclasses'] ?? [] as $superclass) {
            $heads[] = $superclass instanceof Ast\TypeApp && $superclass->con instanceof Ast\TypeCon
                ? $superclass->con->name
                : ($superclass instanceof Ast\TypeCon ? $superclass->name : '?');
        }

        $parts[] = $name . ':' . \count($info['params'] ?? []) . ':' . \implode('&', $heads);
    }

    return \hash('xxh3', \implode(',', $parts));
}

/**
 * Every class a module declares, with its parameter names and superclass nodes.
 *
 * @return array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}>
 */
function programClasses(Ast\Program $program): array
{
    /** @var \WeakMap<Ast\Program, array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}>>|null $cache */
    static $cache = null;
    $cache ??= new \WeakMap();
    if (isset($cache[$program])) {
        return $cache[$program];
    }

    $classes = [];
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\ClassDecl) {
            continue;
        }

        $classes[$item->name] ??= [
            'params' => \array_map(static fn (Ast\ClassParam $param): string => $param->name, $item->params),
            'superclasses' => $item->superclasses,
        ];
    }

    return $cache[$program] = $classes;
}

/**
 * Class declarations of a whole compilation, keyed by class name.
 *
 * This is what the parsed publication path needs and the checker already has: the superclass
 * relations that turn an instance's written context into its runtime dictionary slots. The
 * parsed tree is enough; the class modules keep their declarations even when the closure is
 * prepared shallow, without checked bodies.
 *
 * @param array<string, array<string, mixed>> $units
 * @return array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}>
 */
function classSuperclassTable(array $units): array
{
    $table = [];
    foreach ($units as $unit) {
        if (! \is_array($unit)) {
            continue;
        }

        foreach (['program', 'checkedProgram'] as $slot) {
            $program = $unit[$slot] ?? null;
            if (! $program instanceof Ast\Program) {
                continue;
            }

            foreach (programClasses($program) as $name => $info) {
                $table[$name] ??= $info;
            }
        }
    }

    return $table;
}

/**
 * Canonical key of a surface type under a variable mapping, for recognising the same dictionary
 * obligation twice while an instance context is expanded.
 *
 * @param array<string, string> $vars variable name => key of the type it stands for
 */
function parsedTypeKey(Ast\TypeNode $type, array $vars = []): string
{
    if ($type instanceof Ast\TypeVar || $type instanceof Ast\TypeKindAnnot) {
        return $vars[$type->name] ?? 'v:' . $type->name;
    }

    if ($type instanceof Ast\TypeCon) {
        return 'c:' . $type->name;
    }

    if ($type instanceof Ast\TypeQualified) {
        return 'q:' . $type->module . '.' . $type->name;
    }

    if ($type instanceof Ast\TypeApp) {
        return 'a(' . parsedTypeKey($type->con, $vars) . ';'
            . \implode(',', \array_map(
                static fn (Ast\TypeNode $arg): string => parsedTypeKey($arg, $vars),
                $type->args,
            )) . ')';
    }

    if ($type instanceof Ast\TypeArrow) {
        return 'f(' . parsedTypeKey($type->from, $vars) . '->' . parsedTypeKey($type->to, $vars) . ')';
    }

    if ($type instanceof Ast\TypeUnit) {
        return 'unit';
    }

    if ($type instanceof Ast\TypeStringLit) {
        return 's:' . $type->value;
    }

    if ($type instanceof Ast\TypeCharLit) {
        return 'ch:' . $type->value;
    }

    if ($type instanceof Ast\TypeNatLit) {
        return 'n:' . ($type->negative ? '-' : '') . $type->digits;
    }

    if ($type instanceof Ast\TypePromoted) {
        return 'p:' . $type->name;
    }

    if ($type instanceof Ast\TypeForall) {
        return 'forall(' . \implode(',', $type->binders) . ';' . parsedTypeKey($type->body, $vars) . ')';
    }

    return 'x:' . $type::class;
}

/**
 * One dictionary obligation as `class` and one key per class parameter.
 *
 * @param array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}> $classes
 * @return array{class: string, keys: list<string>}
 */
function parsedConstraintObligation(Ast\TypeApp $constraint, array $classes): array
{
    $className = $constraint->con instanceof Ast\TypeCon ? $constraint->con->name : '';
    $params = $classes[$className]['params'] ?? [];

    $keys = [];
    foreach ($params as $index => $_param) {
        $arg = $constraint->args[$index] ?? null;
        $keys[] = $arg instanceof Ast\TypeNode ? parsedTypeKey($arg) : '?';
    }

    return ['class' => $className, 'keys' => $keys];
}

/**
 * @param array{class: string, keys: list<string>} $obligation
 */
function parsedConstraintKey(array $obligation): string
{
    return $obligation['class'] . '(' . \implode(',', $obligation['keys']) . ')';
}

/**
 * Superclass obligation of one constraint, with the class's parameters substituted by the keys of
 * the arguments the constraint was written at. Null when the superclass is not an application of
 * a class (nothing the runtime passes as a dictionary).
 *
 * @param array<string, string> $paramKeys
 * @param array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}> $classes
 * @return array{class: string, keys: list<string>}|null
 */
function parsedSuperclassObligation(Ast\TypeNode $super, array $paramKeys, array $classes): ?array
{
    $node = $super;
    $quantified = [];
    while ($node instanceof Ast\TypeForall) {
        foreach ($node->binders as $binder) {
            $quantified[$binder] = 'v:' . $binder;
        }
        $node = $node->body;
    }

    if (! $node instanceof Ast\TypeApp || ! $node->con instanceof Ast\TypeCon) {
        return null;
    }

    $mapping = [...$quantified, ...$paramKeys];
    $className = $node->con->name;
    $params = $classes[$className]['params'] ?? [];

    $keys = [];
    foreach ($params as $index => $_param) {
        $arg = $node->args[$index] ?? null;
        $keys[] = $arg instanceof Ast\TypeNode ? parsedTypeKey($arg, $mapping) : '?';
    }

    return ['class' => $className, 'keys' => $keys];
}

/**
 * Whether every obligation in a context is present, closing through superclasses.
 *
 * This is the parsed twin of `constraintsSuperclassClosed()`, and it matters for the same reason
 * expansion has a fast path there: a context that already names its superclass dictionaries is
 * emitted as written, so expanding again would add a duplicate slot the checker never passes.
 *
 * @param array{class: string, keys: list<string>} $obligation
 * @param array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}> $classes
 * @param array<string, true> $present
 * @param array<string, true> $visited
 */
function parsedSuperclassesPresent(array $obligation, array $classes, array $present, array &$visited): bool
{
    $key = parsedConstraintKey($obligation);
    if (isset($visited[$key])) {
        return true;
    }
    $visited[$key] = true;

    $info = $classes[$obligation['class']] ?? null;
    if ($info === null) {
        return true;
    }

    $paramKeys = $info['params'] === []
        ? []
        : (\array_combine($info['params'], $obligation['keys']) ?: []);

    foreach ($info['superclasses'] as $super) {
        $superObligation = parsedSuperclassObligation($super, $paramKeys, $classes);
        if ($superObligation === null) {
            continue;
        }

        if (! isset($present[parsedConstraintKey($superObligation)])) {
            return false;
        }

        if (! parsedSuperclassesPresent($superObligation, $classes, $present, $visited)) {
            return false;
        }
    }

    return true;
}

/**
 * Dictionary slots an instance factory takes, expanded from its written context.
 *
 * Mirrors the checker's `expandConstraintsWithSuperclasses()` on surface syntax: one obligation
 * per written constraint, each preceded by the superclass obligations it needs, deduplicated
 * within that constraint but never across constraints (definition-time multiplicity is part of the
 * ABI).
 *
 * @param array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}> $classes
 */
function parsedInstanceEvidenceArity(Ast\InstanceDecl $decl, array $classes): int
{
    $obligations = [];
    foreach ($decl->constraints as $constraint) {
        if (! $constraint instanceof Ast\TypeApp || ! $constraint->con instanceof Ast\TypeCon) {
            continue;
        }

        $className = $constraint->con->name;
        if ($className === '~' || $className === '~~' || isCoercionClass($className)) {
            continue;
        }

        $obligations[] = parsedConstraintObligation($constraint, $classes);
    }

    $present = [];
    foreach ($obligations as $obligation) {
        $present[parsedConstraintKey($obligation)] = true;
    }

    $closed = true;
    foreach ($obligations as $obligation) {
        $visited = [];
        if (! parsedSuperclassesPresent($obligation, $classes, $present, $visited)) {
            $closed = false;

            break;
        }
    }

    if ($closed) {
        return \count($obligations);
    }

    $arity = 0;
    foreach ($obligations as $obligation) {
        $seen = [];
        $add = function (array $current) use ($classes, &$arity, &$seen, &$add): void {
            $key = parsedConstraintKey($current);
            if (isset($seen[$key])) {
                return;
            }

            $info = $classes[$current['class']] ?? null;
            if ($info !== null) {
                $paramKeys = $info['params'] === []
                    ? []
                    : (\array_combine($info['params'], $current['keys']) ?: []);
                foreach ($info['superclasses'] as $super) {
                    $superObligation = parsedSuperclassObligation($super, $paramKeys, $classes);
                    if ($superObligation !== null) {
                        $add($superObligation);
                    }
                }
            }

            $seen[$key] = true;
            ++$arity;
        };
        $add($obligation);
    }

    return $arity;
}

/**
 * A module's action facts: the entries that answer with an action value, and the subset lowering
 * gives a worker.
 *
 * `actionReturn` is the result convention `IoEscape\annotateFunction()` decided and nothing else, so
 * a caller knows to run what the entry returns. `workers` is the part of that set whose result is
 * literally `IO a` — the only shape with a body to move into `__w_<name>`. An entry returning a
 * monadic variable answers with an action but is called through its entry, with no worker allocated.
 *
 * Both sets are read in this one walk, so the worker an importer is told exists and the worker a
 * module lowers are one answer, not two that happen to agree.
 *
 * @param list<Ast\AstNode> $items
 * @return array{actionReturn: array<string, true>, workers: array<string, true>}
 */
function actionEntryFacts(array $items): array
{
    $actionReturn = [];
    $workers = [];
    foreach ($items as $item) {
        if (! $item instanceof Ast\FunctionDecl
            || $item->actionConvention !== IR\ActionConvention::ReturnsAction) {
            continue;
        }

        $actionReturn[$item->name] = true;
        if (functionReturnsIo($item->type)) {
            $workers[$item->name] = true;
        }
    }

    return ['actionReturn' => $actionReturn, 'workers' => $workers];
}

/**
 * A module's action facts, from what it published or from the program it was checked as.
 *
 * A unit with neither published nothing and was not checked in this run, so there is no answer to
 * read: refusing names the module rather than answering "no workers", which an importer would
 * believe and then emit a call to a worker no module lowered.
 *
 * @param array<string, array<string, mixed>> $units
 * @return array{actionReturn: array<string, true>, workers: array<string, true>}
 */
function moduleActionFacts(array $units, string $moduleName): array
{
    /** @var array<string, array{actionReturn: array<string, true>, workers: array<string, true>}> $cache */
    static $cache = [];

    $unit = $units[$moduleName] ?? null;
    if (! \is_array($unit)) {
        throw new \RuntimeException("module `{$moduleName}` is not part of this compilation");
    }

    $actionReturn = $unit['facts']['actionReturn'] ?? null;
    $workers = $unit['facts']['workers'] ?? null;
    if (\is_array($actionReturn) && \is_array($workers)) {
        return ['actionReturn' => $actionReturn, 'workers' => $workers];
    }

    $key = $moduleName . "\0" . \hash('xxh3', (string) ($unit['source'] ?? '') . "\0" . (string) ($unit['path'] ?? ''));
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $program = $unit['checkedProgram'] ?? null;
    if (! $program instanceof Ast\Program) {
        throw new \RuntimeException(
            "module `{$moduleName}` published no action facts and was not checked in this run",
        );
    }

    return $cache[$key] = actionEntryFacts($program->items);
}

/** @return array<string, true> */
function moduleActionReturnFnNames(array $units, string $moduleName): array
{
    return moduleActionFacts($units, $moduleName)['actionReturn'];
}

/**
 * The worker an imported entry is run through, when its declaring module publishes one.
 *
 * The declaring module owns the fact — an entry has a worker exactly when its facts name it — so
 * the importer reads the set and names the symbol here, rather than deciding from the scheme and
 * spelling the worker itself.
 *
 * @param array<string, array<string, mixed>> $units
 * @param array{module: string, phpName: string} $origin
 */
function importedWorkerSymbol(array $units, array $origin): ?string
{
    if (! isset(moduleActionFacts($units, $origin['module'])['workers'][$origin['phpName']])) {
        return null;
    }

    return resolvedSymbol($origin['module'], IR\Callables\workerName($origin['phpName']));
}

/**
 * A module's bindings whose body is the host boolean `true`, keyed `<Module>::<name>` — the fact the
 * guard desugaring reads instead of recognising `otherwise` by spelling. `actionConvention` has a sibling
 * accessor above for the same reason: the fact is computed where the definition is visible.
 *
 * @param array<string, array<string, mixed>> $units
 * @return array<string, true>
 */
function moduleTrueBindingOrigins(array $units, string $moduleName): array
{
    /** @var array<string, array<string, true>> $cache */
    static $cache = [];

    $unit = $units[$moduleName] ?? null;
    $key = \is_array($unit)
        ? $moduleName . "\0" . \hash('xxh3', (string) ($unit['source'] ?? '') . "\0" . (string) ($unit['path'] ?? ''))
        : $moduleName;
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $facts = \is_array($unit) ? ($unit['facts']['trueBindings'] ?? null) : null;
    if (\is_array($facts)) {
        return $facts;
    }

    $program = \is_array($unit) ? ($unit['checkedProgram'] ?? null) : null;

    return $cache[$key] = $program instanceof Ast\Program
        ? trueBindingOrigins($program->items, $moduleName)
        : [];
}

/**
 * Every unit's true bindings, qualified, so a reference resolved into any imported module can be
 * recognised without knowing which module the reference came from.
 *
 * @param array<string, array<string, mixed>> $units
 * @return array<string, true>
 */
function moduleTrueBindingOriginsAll(array $units): array
{
    $origins = [];
    foreach (\array_keys($units) as $unitName) {
        $origins += moduleTrueBindingOrigins($units, (string) $unitName);
    }

    return $origins;
}

/**
 * Elaboration facts a checked module publishes for importers, compact enough
 * to load without the checked program itself: merged instance-evidence
 * metadata (hand-written instances from the parsed tree plus derived ones,
 * which exist only post-check), the checked-only evidence arities, and the
 * elaborated function facts (`actionConvention`, guard bindings, runtime arities)
 * that never reach the exported schemes. Computed with the same readers the
 * live path uses, so the values are identical by construction.
 *
 * @param array<string, mixed> $unit
 * @return array{
 *   evidence: array{origins: array<string, array{namespace: string, phpName: string, module: string}>, arity: array<string, int>},
 *   evidenceChecked: array{origins: array<string, array{namespace: string, phpName: string, module: string}>, arity: array<string, int>},
 *   actionReturn: array<string, true>,
 *   workers: array<string, true>,
 *   trueBindings: array<string, true>,
 *   callables: array{entries: array<string, array{evidence: int, params: int, arity: int}>}
 * }
 */
function preparedModuleFacts(array $unit, Ast\Program $checked, string $moduleName): array
{
    $namespace = (string) ($unit['namespace'] ?? '');
    $metas = [];
    $parsed = $unit['program'] ?? null;
    if ($parsed instanceof Ast\Program) {
        $metas[] = moduleEvidenceMeta($parsed, $moduleName, $namespace);
    }
    $checkedMeta = moduleEvidenceMeta($checked, $moduleName, $namespace);
    $metas[] = $checkedMeta;

    $evidence = mergeEvidenceMetas($metas);

    $actions = actionEntryFacts($checked->items);

    return [
        'evidence' => $evidence,
        'evidenceChecked' => $checkedMeta,
        'actionReturn' => $actions['actionReturn'],
        'workers' => $actions['workers'],
        'trueBindings' => trueBindingOrigins($checked->items, $moduleName),
        'callables' => callableFactsFromProgram(
            $checked,
            $checkedMeta['arity'] + $evidence['arity'],
        ),
    ];
}

/**
 * The callable layout a module publishes for its exported entries — the same shape the in-module
 * table publishes (`IR\Callables\CallableSig`), narrowed to what an importer can use: the runtime
 * arity and its evidence/value split, under the entry's own name in the defining module.
 *
 * Publishing it here is what makes an imported entry's arity a published fact rather than a
 * guess. Before this record the importer looked the entry up by the name it imported it under, so
 * a re-export that renamed the entry found nothing and fell back to counting the scheme's arrows,
 * which disagrees with the declared arity of every eta-reduced definition.
 *
 * Imported entries are source declarations, so their capture layout is empty: `|E| + |V|` is the
 * whole runtime vector. `evidence` and `params` are published separately so an importer can tell
 * a hidden slot from a value parameter without re-deriving either.
 *
 * @param array<string, int> $evidenceArities evidence factory name => dictionary count
 * @return array{entries: array<string, array{evidence: int, params: int, arity: int}>}
 */
function callableFactsFromProgram(Ast\Program $program, array $evidenceArities = []): array
{
    $entries = [];
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\FunctionDecl || $item->signatureOnly) {
            continue;
        }

        $arity = \count($item->params);
        $evidence = 0;
        foreach ($item->constraints as $constraint) {
            if ($constraint->evidence !== '') {
                ++$evidence;
            }
        }

        $entries[$item->name] = [
            'evidence' => $evidence,
            'params' => $arity - $evidence,
            'arity' => $arity,
        ];
    }

    foreach (programConstructorArities($program) as $name => $arity) {
        $entries[$name] ??= ['evidence' => 0, 'params' => $arity, 'arity' => $arity];
    }

    foreach ($evidenceArities as $name => $arity) {
        $entries[$name] ??= evidenceCallableLayout($arity);
    }

    return ['entries' => $entries];
}

/**
 * Runtime arity of every constructor a program declares: its field count.
 *
 * A type whose single constructor the surface lets callers spell as the type name itself publishes
 * that spelling too, so both names resolve to one layout.
 *
 * @return array<string, int>
 */
function programConstructorArities(Ast\Program $program): array
{
    $arities = [];
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\DataDecl) {
            continue;
        }

        $declared = [];
        foreach ($item->constructors as $constructor) {
            $declared[] = $constructor->name;
            $arities[$constructor->name] = $constructor->runtimeFieldCount();
        }

        $alias = surfaceConstructorAlias(
            $item->name,
            $declared,
            exportedChildrenSpec($program->exports, $item->name),
        );
        if ($alias !== null && isset($arities[$alias])) {
            $arities[$item->name] ??= $arities[$alias];
        }
    }

    return $arities;
}

/**
 * The callable half of a module's facts, from its parsed declarations.
 *
 * A single-file compile prepares the standard library *shallow*: interfaces without checked
 * bodies. A parsed declaration still states two of the three facts the record needs — its declared
 * parameter count (an eta-reduced definition declares fewer parameters than its scheme has arrows)
 * and, from the exported scheme, how many evidence slots the checker published
 * (`runtimeConstraintCount`). Their sum is the same `|E| + |V|` the full check publishes, so an
 * importer reads one arity whether the library was checked in this process or not.
 *
 * @param array<string, mixed> $exports the module's collected exports (`env` holds the schemes)
 * @param array<string, int> $evidenceArities evidence factory name => dictionary count
 * @return array{entries: array<string, array{evidence: int, params: int, arity: int}>}
 */
function parsedCallableFacts(Ast\Program $program, array $exports, array $evidenceArities = []): array
{
    $env = $exports['env'] ?? null;
    $entries = [];
    foreach ($program->items as $item) {
        if (! $item instanceof Ast\FunctionDecl || $item->signatureOnly) {
            continue;
        }

        $params = \count($item->params);
        $scheme = \is_array($env) ? ($env[$item->name] ?? null) : null;
        $evidence = $scheme instanceof Scheme ? $scheme->runtimeConstraintCount : 0;

        $entries[$item->name] = [
            'evidence' => $evidence,
            'params' => $params,
            'arity' => $evidence + $params,
        ];
    }

    foreach (programConstructorArities($program) as $name => $arity) {
        $entries[$name] ??= ['evidence' => 0, 'params' => $arity, 'arity' => $arity];
    }

    foreach ($program->items as $item) {
        if (! $item instanceof Ast\DataDecl) {
            continue;
        }
        foreach ($item->constructors as $constructor) {
            if (! $constructor->isRecord()) {
                continue;
            }
            foreach ($constructor->fields as $field) {
                $name = $field->name ?? '';
                if (! \is_string($name) || $name === '') {
                    continue;
                }
                $entries[$name] ??= ['evidence' => 0, 'params' => 1, 'arity' => 1];
            }
        }
    }
    foreach ($evidenceArities as $name => $arity) {
        $entries[$name] ??= evidenceCallableLayout($arity);
    }

    return ['entries' => $entries];
}

/**
 * The layout of an evidence factory: it takes one dictionary per instance-context constraint and no
 * value parameters.
 *
 * @return array{evidence: int, params: int, arity: int}
 */
function evidenceCallableLayout(int $dictionaryCount): array
{
    return ['evidence' => $dictionaryCount, 'params' => 0, 'arity' => $dictionaryCount];
}

/**
 * The tree a unit's callable record is rendered from: its checked program when it has one, else its
 * parsed program.
 *
 * @param array<string, mixed> $unit
 */
function unitCallableProgram(array $unit, string $moduleName): Ast\Program
{
    $program = $unit['checkedProgram'] ?? $unit['program'] ?? null;
    if (! $program instanceof Ast\Program) {
        throw new \LogicException(
            "module `{$moduleName}` has neither a checked nor a parsed program to publish callables from",
        );
    }

    return $program;
}

/**
 * The callable layouts a unit publishes for its callable entries.
 *
 * `facts.callables` is the record, and {@see unitCallableProgram()} names the one tree it is
 * rendered from: the checked program once the unit has one, the parsed program before that. The
 * two trees are not interchangeable — checking a backend facade synthesizes its foreign bindings,
 * so the parsed declarations are a strict subset of the checked ones — which is why the choice is
 * made once, here and in {@see publishCallableFacts()}, rather than at each reader.
 *
 * @param array<string, mixed> $unit
 * @param array<string, array<string, mixed>> $units
 * @return array<string, array{evidence: int, params: int, arity: int}>
 */
function unitCallableEntries(array $unit, array $units, string $moduleName): array
{
    $entries = $unit['facts']['callables']['entries'] ?? null;
    if (\is_array($entries)) {
        return $entries;
    }

    $namespace = (string) ($unit['namespace'] ?? '');
    $program = unitCallableProgram($unit, $moduleName);

    $exports = $unit['exports'] ?? null;
    if (! \is_array($exports)) {
        $localTypes = $unit['localTypes'] ?? null;
        if (! \is_array($localTypes)) {
            throw new \LogicException(
                "module `{$moduleName}` has neither exports nor a type environment, so it publishes no "
                . 'function layouts',
            );
        }
        $exports = collectExports($program, $localTypes, $units, $moduleName);
    }

    return parsedCallableFacts(
        $program,
        $exports,
        unitEvidenceArities(
            $unit,
            $moduleName,
            $namespace,
            unitEvidenceMemoKey($unit, $moduleName, $namespace),
            classSuperclassTable($units),
        ),
    )['entries'];
}

/**
 * The layout a module publishes for one of its callable entries, looked up by the name the defining
 * module uses.
 *
 * Every entry an importer can call has one — a function (its declared parameters, with the
 * constraint slots the check published), a data constructor (its field count) or an evidence factory
 * (its dictionary count) — so a consumer reads one record. A name the module does not publish is a
 * producer defect: the entry exists in the module's exports, so its layout has to exist too.
 *
 * @param array<string, array<string, mixed>> $units
 * @return array{evidence: int, params: int, arity: int}
 */
function publishedCallableLayout(array $units, string $moduleName, string $name): array
{
    $unit = $units[$moduleName] ?? null;
    if (! \is_array($unit)) {
        throw new \LogicException(
            "callable `{$moduleName}::{$name}` has no unit in this compilation, so it publishes no layout",
        );
    }

    $entry = unitCallableEntries($unit, $units, $moduleName)[$name] ?? null;
    if (! \is_array($entry) || ! isset($entry['evidence'], $entry['params'], $entry['arity'])) {
        throw new \LogicException(
            "module `{$moduleName}` publishes no callable layout for `{$name}`; a function, data "
            . 'constructor and evidence factory each have to publish one where the module is checked '
            . 'or parsed',
        );
    }

    return [
        'evidence' => (int) $entry['evidence'],
        'params' => (int) $entry['params'],
        'arity' => (int) $entry['arity'],
    ];
}

/**
 * Runtime arity of an imported function: the vector its definition publishes, not the arrow count of
 * its type. The two differ for eta-reduced definitions — `($) f = f` has type `(a -> b) -> a -> b`
 * but a single parameter — and handing such a function more arguments than it declares has to go
 * through the runtime `__apply` trampoline instead of a direct call.
 *
 * `$name` is the entry's name in `$moduleName`, not the name the importing file selected it as: a
 * re-export renames the entry, and the defining module knows only its own spelling.
 *
 * @param array<string, array<string, mixed>> $units
 */
function externalFunctionRuntimeArity(array $units, ?string $moduleName, string $name): int
{
    if ($moduleName === null) {
        throw new \LogicException("imported entry `{$name}` has no declaring module, so it publishes no layout");
    }

    return publishedCallableLayout($units, $moduleName, $name)['arity'];
}

/**
 * Everything a module needs from the modules it imports: the facts, published
 * as one `ImportInterface`, and the target layout those facts were resolved
 * against, as an `EmitPlan` the emitter renders from.
 *
 * @param list<Ast\ImportDecl> $imports
 * @param array<string, array<string, mixed>> $units
 */
function buildImportContext(
    array $imports,
    array $units,
    string $currentModule,
    string $currentOutputRelative,
    string $rootPrefix,
    string $backendId,
    InstanceWorld $instanceWorld,
): ImportContext {
    $classes = classSuperclassTable($units);
    /** @var \WeakMap<InstanceWorld, array<string, array<string, ImportSymbol>>> $shared */
    static $shared = null;
    $shared ??= new \WeakMap();
    $memo = $shared[$instanceWorld] ?? [];
    $planPhpImports = $backendId === 'php';
    $outputExtension = backendById($backendId)->extension();
    /** @var array<string, ImportSymbol> $symbols the one table: every fact about every imported spelling */
    $symbols = [];
    $qualifiedModules = [];
    $moduleAsNames = [];
    $moduleOutputPaths = [];
    $namespaceModules = [];
    $implicitNames = [];
    $qualifiedData = [];
    $hiddenData = [];
    $supportData = [];
    $qualifiedTypeSynonyms = [];
    $importedKinds = [];

    foreach ($imports as $import) {
        $importLine = $import->line;
        $importCol = $import->col;
        $importEndCol = $import->endCol;
        $targetName = moduleName($import->path);
        if (! isset($units[$targetName])) {
            throw new TypeError(
                appendDidYouMean(
                    "unknown module `{$targetName}`",
                    $targetName,
                    \array_keys($units),
                ),
                $units[$currentModule]['path'] ?? '',
                $units[$currentModule]['source'] ?? '',
                $importLine,
                $importCol,
                $importEndCol,
            );
        }

        $target = $units[$targetName];
        $namespace = $target['namespace'];

        try {
            $exports = $target['exports'] ?? collectExports(
                $target['program'],
                $target['localTypes'],
                $units,
                $targetName,
            );
        } catch (TypeError $e) {
            if ($e->filename !== '') {
                throw $e;
            }

            throw new TypeError(
                $e->getMessage(),
                $units[$currentModule]['path'],
                $units[$currentModule]['source'],
                $importLine,
                $importCol,
                $importEndCol,
            );
        }

        $localPrefix = $import->asName ?? $targetName;
        $qualifiedModules[$localPrefix] = $targetName;

        if ($targetName !== $currentModule) {
            if (! (($target['synthetic'] ?? false) === true)) {
                $targetOutputRelative = mogPathToOutputRelative($target['path'], $rootPrefix, $outputExtension);
                $moduleOutputPaths[$targetName] = $targetOutputRelative;
            }
        }

        $namespaceModules[$namespace] = $targetName;

        try {
            $selected = selectImportedNames($import, $exports);
        } catch (TypeError $e) {
            if ($e->filename !== '') {
                throw $e;
            }

            throw new TypeError(
                $e->getMessage(),
                $units[$currentModule]['path'],
                $units[$currentModule]['source'],
                $importLine,
                $importCol,
                $importEndCol,
            );
        }

        $symbolTable = null;
        $exportsKey = exportsCacheKey($target, $targetName);
        if ($exportsKey !== null) {
            $importMemoKey = $exportsKey . "\0" . importSpecKey($import, $localPrefix) . "\0" . $backendId;
            $memo[$importMemoKey] ??= importedSymbolTable($selected, $units, $targetName, $localPrefix);
            $symbolTable = $memo[$importMemoKey];
            $shared[$instanceWorld] = $memo;
        }

        foreach ($selected['data'] as $name => $info) {
            if (($info['hidden'] ?? false) === true) {
                continue;
            }
            if ((! isset($info['declaringModule']) || $info['declaringModule'] === '')
                && isset($info['result'])
                && \is_object($info['result'])
                && isset($info['result']->module)
            ) {
                $info['declaringModule'] = $info['result']->module;
            }
            $qualifiedData[$localPrefix][$name] = $info;
        }

        foreach ($selected['hiddenData'] ?? [] as $name => $info) {
            if ((! isset($info['declaringModule']) || $info['declaringModule'] === '')
                && isset($info['result'])
                && \is_object($info['result'])
                && isset($info['result']->module)
            ) {
                $info['declaringModule'] = $info['result']->module;
            }
            $hiddenData[$name] = $info;
        }

        foreach ($selected['data'] as $name => $info) {
            if (($info['hidden'] ?? false) === true) {
                $supportData[$name] ??= $info;
            }
            collectImportedSupportData($info, $units, $supportData);
        }
        foreach ($selected['hiddenData'] ?? [] as $name => $info) {
            collectImportedSupportData($info, $units, $supportData);
        }

        foreach ($selected['typeSynonyms'] as $name => $type) {
            $qualifiedTypeSynonyms[$localPrefix][$name] = $type;
        }

        // Kinds come from everything the module declares: a scheme is typed with types the import
        // list omits (`runState` mentions `StateT`), and an instance head is placed by arity.
        foreach ($exports['data'] ?? [] as $name => $info) {
            if (\is_array($info)) {
                $importedKinds[$name] ??= kindFromDataInfo($info);
            }
        }

        foreach ($exports['typeSynonyms'] ?? [] as $name => $info) {
            $kind = $info['kind'] ?? null;
            if ($kind instanceof Kind) {
                $importedKinds[$name] ??= $kind;
            }
        }

        foreach ($selected['patternSynonyms'] ?? [] as $name => $definition) {
            $symbols[$name] = ($symbols[$name] ?? new ImportSymbol())
                ->withPatternSynonym($definition, $import->qualifiedOnly);
        }

        foreach ($selected['env'] as $name => $scheme) {
            $origin = (! $scheme->classMethod && isset($selected['origins'][$name]))
                ? $selected['origins'][$name]
                : null;
            $existing = $symbols[$name] ?? null;
            $memorized = $symbolTable[$name] ?? null;
            if ($existing === null && $memorized !== null && ! $import->qualifiedOnly) {
                $symbols[$name] = $memorized;
                if (! $scheme->classMethod && $origin !== null && $planPhpImports) {
                    recordOriginOutputPath($moduleOutputPaths, $origin, $currentModule, $units, $rootPrefix, $outputExtension);
                }
                if ($import->implicit) {
                    $implicitNames[$name] = true;
                }

                continue;
            }

            $reExported = ! $scheme->classMethod && $origin !== null && $origin['module'] !== $targetName;
            $qualifiedSymbol = $origin === null ? null : resolvedSymbol($origin['module'], $origin['phpName']);
            $symbols[$name] = ($existing ?? new ImportSymbol())->withQualified(
                $localPrefix,
                new ImportQualified(
                    module: $targetName,
                    scheme: $scheme,
                    originModule: $reExported ? $origin['module'] : null,
                    originName: $reExported ? $origin['phpName'] : null,
                    symbol: $qualifiedSymbol,
                    layout: $qualifiedSymbol === null
                        ? null
                        : publishedCallableLayout($units, $origin['module'], $origin['phpName']),
                ),
            );
            if (! $scheme->classMethod) {
                if ($origin !== null && $planPhpImports) {
                    recordOriginOutputPath($moduleOutputPaths, $origin, $currentModule, $units, $rootPrefix, $outputExtension);
                }
                if (isset($selected['intrinsicWrappers'][$name])) {
                    $symbols[$name] = $symbols[$name]->withIntrinsicWrapper($selected['intrinsicWrappers'][$name]);
                }
            }

            if ($import->qualifiedOnly) {
                if ($origin !== null && $symbols[$name]->symbol === null) {
                    $symbols[$name] = $symbols[$name]->withSymbol(
                        resolvedSymbol($origin['module'], $origin['phpName']),
                        $origin['module'],
                        publishedCallableLayout($units, $origin['module'], $origin['phpName']),
                    );
                    if (isset(moduleActionReturnFnNames($units, $origin['module'])[$origin['phpName']])) {
                        $symbols[$name] = $symbols[$name]->withActionReturn();
                    }
                    $worker = importedWorkerSymbol($units, $origin);
                    if ($worker !== null) {
                        $symbols[$name] = $symbols[$name]->withWorker($worker);
                    }
                }

                continue;
            }

            if ($existing !== null) {
                if ($import->implicit && $existing->scheme !== null) {
                    continue;
                }

                if ($existing->scheme?->classMethod !== $scheme->classMethod) {
                } elseif (! isset($implicitNames[$name])
                    && ! ($existing->scheme?->classMethod && $scheme->classMethod)
                    && ($existing->originModule !== ($selected['origins'][$name]['module'] ?? null))) {
                    $symbols[$name] = $symbols[$name]->withAmbiguousOrigins(\array_values(\array_unique([
                        ...($existing->ambiguousOrigins !== []
                            ? $existing->ambiguousOrigins
                            : [$existing->originModule ?? '']),
                        $selected['origins'][$name]['module'] ?? '',
                    ])));
                }
            }

            if ($symbols[$name]->ambiguousOrigins !== []) {
                continue;
            }

            $symbols[$name] = $symbols[$name]->withScheme($scheme);
            if ($import->implicit) {
                $implicitNames[$name] = true;
            }

            if ($scheme->classMethod || $origin === null) {
                continue;
            }

            $symbols[$name] = $symbols[$name]->withSymbol(
                resolvedSymbol($origin['module'], $origin['phpName']),
                $origin['module'],
                publishedCallableLayout($units, $origin['module'], $origin['phpName']),
            );
            if (isset(moduleActionReturnFnNames($units, $origin['module'])[$origin['phpName']])) {
                $symbols[$name] = $symbols[$name]->withActionReturn();
            }
            $worker = importedWorkerSymbol($units, $origin);
            if ($worker !== null) {
                $symbols[$name] = $symbols[$name]->withWorker($worker);
            }
        }

        if ($targetName !== $currentModule) {
            $targetMeta = unitEvidenceMeta($target, $targetName, $namespace);
            $targetArities = unitEvidenceArities(
                $target,
                $targetName,
                $namespace,
                unitEvidenceMemoKey($target, $targetName, $namespace),
                $classes,
            );
            foreach ($targetMeta['origins'] as $evName => $origin) {
                $symbols[$evName] = ($symbols[$evName] ?? new ImportSymbol())->withSymbol(
                    resolvedSymbol($origin['module'], $origin['phpName']),
                    $origin['module'],
                    evidenceCallableLayout(
                        $targetArities[$evName]
                            ?? throw new \LogicException(
                                "evidence `{$evName}` was published by module `{$targetName}` without a runtime arity",
                            ),
                    ),
                );
            }
        }

        if (! $import->qualifiedOnly) {
            foreach ($selected['constructorRenames'] as $local => $canonical) {
                $symbols[$local] = ($symbols[$local] ?? new ImportSymbol())->withConstructorName($canonical);
            }
        }

        // A qualified import names its types through its prefix and no other
        // way: `import Data.Semigroup qualified as Semigroup` must not bring
        // `Product` into unqualified scope, where the ternary
        // `Data.Functor.Product.Product` already stands. The prefix tables above
        // are what `Semigroup.Product` reads.
        // A qualified import is not a source of unqualified names, but a
        // signature it brings in may mention a type its own list omits
        // (`eqTypeRep` names `a :~: b`), so the declaration is still recorded.
        // It must not replace one that a plain import already put here, though:
        // `import Data.Semigroup qualified as Semigroup` would otherwise answer
        // for `Product`, which `Data.Functor.Product` is what the module meant.
        foreach ($selected['typeSynonyms'] as $name => $type) {
            $existing = $symbols[$name] ?? null;
            if ($import->qualifiedOnly && $existing !== null
                && ($existing->typeSynonym !== null || $existing->data !== null)
            ) {
                continue;
            }
            $symbols[$name] = ($existing ?? new ImportSymbol())->withTypeSynonym($type);
        }

        foreach ($selected['data'] as $name => $info) {
            if (($info['hidden'] ?? false) === true) {
                continue;
            }
            $existing = $symbols[$name] ?? null;
            if ($import->qualifiedOnly && $existing !== null
                && ($existing->data !== null || $existing->typeSynonym !== null)
            ) {
                continue;
            }
            $symbols[$name] = ($existing ?? new ImportSymbol())->withData($info);
        }

        if ($planPhpImports && ($import->kind === 'glob' || $import->kind === 'named')) {
            foreach ($exports['qualifiedModules'] as $prefix => $originModule) {
                $qualifiedModules[$prefix] = $originModule;
            }

            foreach ($exports['moduleAsNames'] as $originNamespace => $asName) {
                $moduleAsNames[$originNamespace] = $asName;
            }
        } elseif ($import->kind === 'glob' || $import->kind === 'named') {
            foreach ($exports['qualifiedModules'] as $prefix => $originModule) {
                $qualifiedModules[$prefix] = $originModule;
            }
        }

        if ($planPhpImports && $import->asName !== null) {
            $moduleAsNames[$namespace] = $import->asName;
        }
    }

    if ($planPhpImports) {
        $moduleAsNames = phpSafeNamespaceAliases($moduleAsNames);
    }

    foreach ($units as $unitName => $unit) {
        if ($unitName === $currentModule) {
            continue;
        }

        $cacheKey = unitEvidenceMemoKey($unit, $unitName, $unit['namespace']);
        foreach (
            evidenceSymbolTable($unit, $unitName, $unit['namespace'], $cacheKey, $classes, $backendId)
            as $evName => [$evidenceSymbol, $origin]
        ) {
            $symbol = $evidenceSymbol->symbol
                ?? throw new \LogicException("evidence `{$evName}` was published without a symbol");
            $layout = $evidenceSymbol->layout
                ?? throw new \LogicException("evidence `{$evName}` was published without a runtime arity");
            $existing = $symbols[$evName] ?? new ImportSymbol();
            if ($existing->symbol === null || $existing->layout === null) {
                $symbols[$evName] = $existing->withSymbol(
                    $symbol,
                    $evidenceSymbol->originModule,
                    $layout,
                );
            }
            if ($planPhpImports) {
                recordOriginOutputPath(
                    $moduleOutputPaths,
                    $origin,
                    $currentModule,
                    $units,
                    $rootPrefix,
                    $outputExtension,
                );
            }
        }
    }

    return new ImportContext(
        instanceWorld: $instanceWorld,
        interface: new ImportInterface(
            module: $currentModule,
            symbols: $symbols,
            qualifiedModules: $qualifiedModules,
            trueBindings: moduleTrueBindingOriginsAll($units),
            qualifiedData: $qualifiedData,
            qualifiedTypeSynonyms: $qualifiedTypeSynonyms,
            importedKinds: $importedKinds,
            hiddenData: $hiddenData,
            supportData: $supportData,
        ),
        plan: EmitPlan::forTarget(
            $backendId,
            $currentOutputRelative,
            $planPhpImports ? $moduleOutputPaths : [],
            $moduleAsNames,
            $namespaceModules,
        ),
    );
}

/**
 * Identity of one import as the table it contributes sees it: the spec the selected names are read
 * under, which is everything that decides what an imported spelling means. The target module and the
 * exports it reads are the other half, and are the key the export product is memoised under.
 */
/**
 * Collect private data declarations that an exported data type's hidden
 * representation mentions, so the importing module can resolve derived
 * instance contexts that name those types.
 *
 * @param array<string, mixed> $info
 * @param array<string, array<string, mixed>> $units
 * @param array<string, array<string, mixed>> $supportData
 * @param array<string, true> $seen
 */
function collectImportedSupportData(
    array $info,
    array $units,
    array &$supportData,
    array $seen = [],
): void {
    $names = [];
    foreach ($info['constructors'] ?? [] as $ctor) {
        foreach ($ctor['fieldTypes'] ?? [] as $fieldType) {
            if (! $fieldType instanceof \Moggi\Semantics\TypeExpr\Type) {
                continue;
            }
            $stack = [$fieldType];
            while ($stack !== []) {
                $current = \array_pop($stack);
                if ($current instanceof \Moggi\Semantics\TypeExpr\TCon) {
                    $names[$current->name] = true;
                }
                foreach (\Moggi\Semantics\Types\typeChildren($current) as $child) {
                    $stack[] = $child;
                }
            }
        }
    }

    foreach (\array_keys($names) as $hiddenName) {
        if (isset($seen[$hiddenName]) || isset($supportData[$hiddenName])) {
            continue;
        }
        $seen[$hiddenName] = true;

        $hiddenInfo = null;
        $hiddenDeclaring = null;
        $owner = $info['declaringModule'] ?? null;
        if (\is_string($owner) && $owner !== '') {
            $candidate = $units[$owner]['localTypes']['data'][$hiddenName] ?? null;
            if (\is_array($candidate)) {
                $hiddenInfo = $candidate;
                $hiddenDeclaring = $owner;
            }
        }
        if (! \is_array($hiddenInfo)) {
            foreach ($units as $unitName => $candidateUnit) {
                $candidate = $candidateUnit['localTypes']['data'][$hiddenName] ?? null;
                if (\is_array($candidate)) {
                    $hiddenInfo = $candidate;
                    $hiddenDeclaring = \is_string($candidate['declaringModule'] ?? null)
                        && $candidate['declaringModule'] !== ''
                        ? $candidate['declaringModule']
                        : (($candidate['result'] ?? null)?->module ?? $unitName);

                    break;
                }
            }
        }
        if (! \is_array($hiddenInfo)) {
            continue;
        }
        $actualDeclaring = null;
        foreach ($units as $unitName => $candidateUnit) {
            $candidateProgram = $candidateUnit['program'] ?? null;
            if (! $candidateProgram instanceof Ast\Program) {
                continue;
            }
            foreach ($candidateProgram->items as $candidateItem) {
                if ($candidateItem instanceof Ast\DataDecl && $candidateItem->name === $hiddenName) {
                    $actualDeclaring = $unitName;

                    break 2;
                }
            }
        }
        if ($actualDeclaring !== null) {
            $hiddenDeclaring = $actualDeclaring;
        }
        if (! \is_string($hiddenInfo['declaringModule'] ?? null) || $hiddenInfo['declaringModule'] === '') {
            $hiddenInfo['declaringModule'] = $hiddenDeclaring;
        } elseif ($actualDeclaring !== null) {
            $hiddenInfo['declaringModule'] = $actualDeclaring;
        }
        $hiddenInfo['hidden'] = true;
        $supportData[$hiddenName] = $hiddenInfo;
        collectImportedSupportData($hiddenInfo, $units, $supportData, $seen);
    }
}

function importSpecKey(Ast\ImportDecl $import, string $localPrefix): string
{
    return \implode("\0", [
        $import->kind,
        $localPrefix,
        $import->qualifiedOnly ? '1' : '0',
        $import->implicit ? '1' : '0',
        \implode(',', $import->hiding),
    ]);
}

/**
 * The symbols one import gives every name it selects, built once per import spec per compilation.
 *
 * A module's spelling of an imported name is a function of the import spec and the target's exports
 * -- the type, the prefix it was reached through, the declaring module and layout behind it -- and of
 * nothing about the importing module, so every module that imports a target the same way reads the
 * same table instead of rebuilding one symbol per name for itself.
 *
 * @param array<string, mixed> $selected
 * @param array<string, array<string, mixed>> $units
 * @return array<string, ImportSymbol>
 */
function importedSymbolTable(
    array $selected,
    array $units,
    string $targetName,
    string $localPrefix,
): array {
    $table = [];
    foreach ($selected['env'] as $name => $scheme) {
        $origin = (! $scheme->classMethod && isset($selected['origins'][$name]))
            ? $selected['origins'][$name]
            : null;
        $reExported = ! $scheme->classMethod && $origin !== null && $origin['module'] !== $targetName;
        $qualifiedSymbol = $origin === null ? null : resolvedSymbol($origin['module'], $origin['phpName']);
        $symbol = (new ImportSymbol())->withQualified(
            $localPrefix,
            new ImportQualified(
                module: $targetName,
                scheme: $scheme,
                originModule: $reExported ? $origin['module'] : null,
                originName: $reExported ? $origin['phpName'] : null,
                symbol: $qualifiedSymbol,
                layout: $qualifiedSymbol === null
                    ? null
                    : publishedCallableLayout($units, $origin['module'], $origin['phpName']),
            ),
        );
        if (! $scheme->classMethod && isset($selected['intrinsicWrappers'][$name])) {
            $symbol = $symbol->withIntrinsicWrapper($selected['intrinsicWrappers'][$name]);
        }
        $symbol = $symbol->withScheme($scheme);
        if ($scheme->classMethod || $origin === null) {
            $table[$name] = $symbol;

            continue;
        }

        $symbol = $symbol->withSymbol(
            $qualifiedSymbol,
            $origin['module'],
            publishedCallableLayout($units, $origin['module'], $origin['phpName']),
        );
        if (isset(moduleActionReturnFnNames($units, $origin['module'])[$origin['phpName']])) {
            $symbol = $symbol->withActionReturn();
        }
        $worker = importedWorkerSymbol($units, $origin);
        if ($worker !== null) {
            $symbol = $symbol->withWorker($worker);
        }

        $table[$name] = $symbol;
    }

    return $table;
}

/**
 * How many unit evidence tables the process keeps: enough for the standard library closure and the
 * workspace modules of the projects compiled against it, so an editing session's trail stays bounded.
 */
const EVIDENCE_SYMBOL_TABLES_KEPT = 128;

/**
 * The symbols one unit's evidence factories publish, built once and shared by every module in the
 * compilation that imports that unit.
 *
 * Every importing module asks for this for every unit in the build, and the answer is a function of
 * the unit's evidence metadata, its arities, the target and the class declarations those arities
 * expand against -- never of the importer. The key is therefore the unit's source identity, the
 * target and the class fingerprint, the same inputs {@see withExpandedInstanceArities()} keys on.
 *
 * @param array<string, mixed> $unit
 * @param array<string, array{params: list<string>, superclasses: list<Ast\TypeNode>}> $classes
 * @return array<string, array{0: ImportSymbol, 1: array{module: string, namespace: string, phpName: string}}>
 */
function evidenceSymbolTable(
    array $unit,
    string $unitName,
    string $namespace,
    string $cacheKey,
    array $classes,
    string $backendId,
): array {
    static $memo = [];

    $key = $cacheKey . "\0" . $backendId . "\0" . classesFingerprint($classes)
        . "\0" . (isset($unit['checkedProgram']) ? 'checked' : 'parsed')
        . "\0" . \hash('xxh3', \serialize($unit['facts']['evidence'] ?? null));
    if (isset($memo[$key])) {
        return $memo[$key];
    }

    $meta = unitEvidenceMeta($unit, $unitName, $namespace, $cacheKey);
    $unitArities = unitEvidenceArities($unit, $unitName, $namespace, $cacheKey, $classes);
    $table = [];
    foreach ($meta['origins'] as $evName => $origin) {
        $table[$evName] = [
            (new ImportSymbol())->withSymbol(
                resolvedSymbol($origin['module'], $origin['phpName']),
                $origin['module'],
                evidenceCallableLayout(
                    $unitArities[$evName]
                        ?? throw new \LogicException(
                            "evidence `{$evName}` was published by module `{$unitName}` without a runtime arity",
                        ),
                ),
            ),
            $origin,
        ];
    }

    if (\count($memo) >= EVIDENCE_SYMBOL_TABLES_KEPT) {
        $memo = [];
    }

    return $memo[$key] = $table;
}

/**
 * Remember where an entry's declaring module is written, for the target that
 * links files. The relative path from this module's artifact is computed when
 * the plan is rendered, from whichever spelling the caller settled on.
 *
 * @param array<string, string> $moduleOutputPaths
 * @param array{module: string, namespace: string, phpName: string} $origin
 * @param array<string, array<string, mixed>> $units
 */
function recordOriginOutputPath(
    array &$moduleOutputPaths,
    array $origin,
    string $currentModule,
    array $units,
    string $rootPrefix,
    string $outputExtension,
): void {
    $originModule = $origin['module'];

    if ($originModule === $currentModule
        || ! isset($units[$originModule])
        || isset($moduleOutputPaths[$originModule])
    ) {
        return;
    }

    $moduleOutputPaths[$originModule] = mogPathToOutputRelative(
        $units[$originModule]['path'],
        $rootPrefix,
        $outputExtension,
    );
}

/** @param list<string> $lines @return list<string> */
function dedupeUseLines(array $lines): array
{
    $seen = [];
    $out = [];
    foreach ($lines as $line) {
        if (isset($seen[$line])) {
            continue;
        }

        $seen[$line] = true;
        $out[] = $line;
    }

    \sort($out, SORT_STRING);

    return $out;
}

function functionUseLine(string $localName, string $resolvedName): string
{
    $parsed = parseResolvedSymbol($resolvedName);
    $namespace = $parsed === null ? '' : moduleNameToNamespace($parsed['module']);
    $rawBase = $parsed === null ? $resolvedName : $parsed['name'];
    $base = basePhpFunctionName($rawBase);
    $localMangled = basePhpFunctionName($localName);
    $resolved = $namespace === '' ? $base : "{$namespace}\\{$base}";

    if ($localMangled === $base) {
        return "function {$resolved}";
    }

    return "function {$resolved} as {$localMangled}";
}
