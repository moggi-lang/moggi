<?php declare(strict_types=1);

namespace Moggi\Modules;

/**
 * Module compilation entry points: whole-project and single-file compiles,
 * built on top of `prepareProject`/`prepareProjectCached`.
 */

use Moggi\Cache;
use Moggi\IR\EntryPointKind;
use Moggi\IR\Module;
use Moggi\Pipeline\CompilationContext;
use Moggi\Pipeline\CompilePurpose;
use Moggi\Pipeline\PipelineRequest;
use Moggi\Pipeline\PipelineStage;
use Moggi\Semantics\Types\TypeError;
use Moggi\Syntax\Ast;
use Moggi\Syntax\Parser\ParseError;

use function Moggi\Backend\codegenWith;
use function Moggi\Backend\Meta\constructorArityMap;
use function Moggi\Backend\Jvm\Foreign\jvmInterfaceNamesFromPrograms;
use function Moggi\IR\Callables\table;
use function Moggi\IR\Dump\dump as dumpIr;
use function Moggi\IR\Validate\validateCallableLayouts;
use function Moggi\IR\Visit\collectIrCodegenUsage;
use function Moggi\Memory\pause;
use function Moggi\Memory\resume;
use function Moggi\Optimize\Specialize\specializeAcrossModules;
use function Moggi\Optimize\TreeShake\treeShakeModules;
use function Moggi\Pipeline\run as pipelineRun;

/** @param list<string> $paths @return array<string, string> relative output path => emitted artifact */
function compileProject(array $paths, string $rootDir, CompilationContext $context, bool $optimize = true, bool $strip = false): array
{
    return compileProjectCached($paths, $rootDir, $context, $optimize, $strip, withDumps: false)['emit'];
}

/**
 * The compiled product: the tree it writes, its entry, and whether it pruned.
 *
 * @param list<string> $paths
 * @return array{
 *   emit: array<string, string>,
 *   entryModule: ?string,
 *   entryRelative: ?string,
 *   pruned: bool
 * }
 */
function compileProjectProduct(array $paths, string $rootDir, CompilationContext $context, bool $optimize = true, bool $strip = false): array
{
    return compileProjectCached($paths, $rootDir, $context, $optimize, $strip, withDumps: false);
}

/**
 * The product plus the optimized IR of every module the compile lowered.
 *
 * @param list<string> $paths
 * @return array{
 *   emit: array<string, string>,
 *   opt-ir: array<string, string>,
 *   entryModule: ?string,
 *   entryRelative: ?string,
 *   pruned: bool
 * }
 */
function compileProjectBoth(array $paths, string $rootDir, CompilationContext $context, bool $optimize = true, bool $strip = false): array
{
    $compiled = compileProjectCached($paths, $rootDir, $context, $optimize, $strip, withDumps: true);

    return [...$compiled, 'opt-ir' => $compiled['dumps'] ?? []];
}

/**
 * The cached path behind every project entry point: two products, two keys.
 *
 * @param list<string> $paths
 * @return array<string, mixed>
 */
function compileProjectCached(array $paths, string $rootDir, CompilationContext $context, bool $optimize, bool $strip, bool $withDumps): array
{
    $emitKey = projectProductKey($paths, $rootDir, $context, $optimize, $strip, 'emit');
    $irKey = projectProductKey($paths, $rootDir, $context, $optimize, $strip, 'ir');

    $product = Cache\artifactGet($emitKey);
    if (\is_array($product)) {
        if (! $withDumps) {
            return $product;
        }
        $dumps = Cache\artifactGet($irKey);
        if (\is_array($dumps)) {
            return [...$product, 'dumps' => $dumps];
        }
    }

    pause();
    try {
        $prepared = prepareProjectCached($paths, $rootDir, $context, releaseChecked: Cache\cacheEnabled());
    } finally {
        resume();
    }

    if ($context->backendId !== 'jvm') {
        $prepared = $prepared->withoutParsedPrograms();
        \gc_mem_caches();
    }
    $compiled = compilePreparedProjectImpl($prepared, $context, $optimize, $strip, $withDumps);

    Cache\artifactPut($emitKey, $compiled['product']);
    if ($withDumps) {
        Cache\artifactPut($irKey, $compiled['dumps']);
    }

    return $withDumps ? [...$compiled['product'], 'dumps' => $compiled['dumps']] : $compiled['product'];
}

/** @param list<string> $paths */
function projectProductKey(array $paths, string $rootDir, CompilationContext $context, bool $optimize, bool $strip, string $product): string
{
    return Cache\hashContent(
        preparedProjectDiskKey($paths, $rootDir, $context)
            . '|opt=' . ($optimize ? '1' : '0')
            . '|strip=' . ($strip ? '1' : '0')
            . '|emit=' . $context->backend->emitCacheDiscriminator()
            . '|context=' . $context->cacheKey()
            . '|product=' . $product,
    );
}

/**
 * Compile a prepared project into backend artifacts.
 *
 * @return array{
 *   emit: array<string, string>,
 *   entryModule: ?string,
 *   entryRelative: ?string,
 *   pruned: bool
 * }
 */
function compilePreparedProject(PreparedProject $prepared, CompilationContext $context, bool $optimize = true, bool $strip = false): array
{
    return compilePreparedProjectImpl($prepared, $context, $optimize, $strip, false)['product'];
}

/**
 * @return array{
 *   product: array{
 *     emit: array<string, string>,
 *     entryModule: ?string,
 *     entryRelative: ?string,
 *     pruned: bool
 *   },
 *   dumps: array<string, string>
 * }
 */
function compilePreparedProjectImpl(PreparedProject $prepared, CompilationContext $context, bool $optimize = true, bool $strip = false, bool $withDumps = false): array
{
    $relativeByModule = [];
    foreach ($prepared->units as $moduleName => $unit) {
        if (($unit['synthetic'] ?? false) === true) {
            continue;
        }
        if (! isset($prepared->importContexts[$moduleName]) || ! $prepared->has($moduleName)) {
            continue;
        }

        $relativeByModule[$moduleName] = outputRelativePath($unit['path'], $prepared->rootPrefix);
    }

    $allModuleOutputPaths = [];
    foreach ($relativeByModule as $mn => $rel) {
        $allModuleOutputPaths[$mn] = $context->backend->artifactRelativePath($mn, $rel);
    }

    $lowerModule = function (string $moduleName) use ($prepared, $context, $optimize): Module {
        $unit = $prepared->units[$moduleName];
        $irCacheKey = isset($unit['cacheRelPath'])
            ? $context->moduleProductKey(
                $moduleName,
                ($unit['contentKey'] ?? '') . '|opt=' . ($optimize ? '1' : '0'),
                ($unit['declaresForeign'] ?? false) === true,
            )
            : null;
        if ($irCacheKey !== null) {
            $cachedIr = Cache\moduleGet($unit['cacheRelPath'], 'ir', $irCacheKey, $context->backendId);
            if ($cachedIr instanceof Module) {
                return $cachedIr;
            }
        }

        $typedProgram = $prepared->program($moduleName, $context);
        // Mark every exported function: importers compile against the arity
        // published from its source declaration, so the optimizer must not
        // change its parameter count. A library also keeps every export as a
        // tree-shake root; an executable shakes from `main` and keeps only the
        // exports the program actually reaches.
        $exportedValues = $unit['exports']['env'] ?? [];
        foreach ($typedProgram->items as $item) {
            if ($item instanceof Ast\FunctionDecl && isset($exportedValues[$item->name])) {
                $item->export = true;
            }
        }

        $artifacts = pipelineRun(new PipelineRequest(
            filename: $unit['path'],
            typedProgram: $typedProgram,
            optimize: $optimize,
            importContext: $prepared->importContexts[$moduleName],
            context: $context,
        ), PipelineStage::IrOpt);
        $optimized = $artifacts->irOpt
            ?? throw new \RuntimeException("pipeline produced no IR for module `{$moduleName}`");
        if ($irCacheKey !== null) {
            Cache\modulePut($unit['cacheRelPath'], 'ir', $irCacheKey, $optimized, $context->backendId);
        }

        return $optimized;
    };

    $entrySeeds = [];
    foreach (\array_keys($relativeByModule) as $moduleName) {
        if ($context->isEntry($moduleName)) {
            $entrySeeds[] = $moduleName;
        }
    }

    if ($entrySeeds === [] && $context->entries !== [] && $context->purpose === CompilePurpose::Executable) {
        throw new \LogicException(
            'this compilation declares entry point(s) ['
            . \implode(', ', \array_keys($context->entries))
            . '], none of which is a prepared module: there is no entry closure to write and no `main` to run',
        );
    }

    $pruned = $entrySeeds !== [];

    $layoutPlan = static function (string $moduleName) use ($prepared, $context, $allModuleOutputPaths): EmitPlan {
        $plan = $prepared->importContexts[$moduleName]->plan;
        if ($context->backendId === 'php') {
            $plan = $plan->withModuleOutputPaths($allModuleOutputPaths);
        }

        return $plan;
    };

    $optByModule = [];
    $pending = $pruned ? $entrySeeds : \array_keys($relativeByModule);

    $lowerPending = function () use (&$pending, &$optByModule, $relativeByModule, $lowerModule, $prepared, $layoutPlan, $pruned): void {
        while ($pending !== []) {
            $moduleName = \array_pop($pending);
            if (isset($optByModule[$moduleName]) || ! isset($relativeByModule[$moduleName])) {
                continue;
            }

            $optimizedIr = $lowerModule($moduleName);
            $optByModule[$moduleName] = $optimizedIr;

            if (! $pruned) {
                continue;
            }

            $importContext = $prepared->importContexts[$moduleName];
            foreach (\array_keys(moduleDependencies($importContext->interface, $layoutPlan($moduleName), $optimizedIr)) as $dependency) {
                $pending[] = $dependency;
            }
        }
    };
    $lowerPending();
    $externalFnsByModule = [];
    foreach ($prepared->importContexts as $moduleName => $importContext) {
        $externalFnsByModule[$moduleName] = $importContext->interface->externalFns();
    }

    if ($optimize) {
        for ($round = 0; ; ++$round) {
            $optByModule = specializeAcrossModules($optByModule, $externalFnsByModule)['modules'];

            if (! $pruned) {
                break;
            }

            $missing = [];
            foreach ($optByModule as $moduleName => $optimizedIr) {
                $importContext = $prepared->importContexts[$moduleName];
                foreach (\array_keys(moduleDependencies($importContext->interface, $layoutPlan($moduleName), $optimizedIr)) as $dependency) {
                    if (! isset($optByModule[$dependency]) && isset($relativeByModule[$dependency])) {
                        $missing[$dependency] = true;
                    }
                }
            }

            if ($missing === []) {
                break;
            }
            if ($round >= 8) {
                throw new \LogicException(
                    'specialization did not reach a fixed point after 8 rounds; still missing: '
                    . \implode(', ', \array_keys($missing)),
                );
            }

            $pending = \array_keys($missing);
            $lowerPending();
        }
    }

    if ($strip) {
        $optByModule = treeShakeModules(
            $optByModule,
            $context->purpose !== CompilePurpose::Executable,
        )['modules'];
    }

    foreach ($optByModule as $moduleName => $optimizedIr) {
        validateCallableLayouts(
            $optimizedIr,
            'post-specialize',
            $prepared->importContexts[$moduleName]->interface->callableArity(),
        );
    }

    $foreignInterfaces = $context->backendId === 'jvm'
        ? jvmInterfaceNamesFromPrograms(\array_filter(\array_map(
            static fn (array $unit): ?Ast\Program => $unit['program'] ?? null,
            \array_values($prepared->units),
        )))
        : [];

    $callableTables = [];
    $programConstructorArity = [];
    foreach ($optByModule as $moduleName => $optimizedIr) {
        $callableTables[(string) $moduleName] = table($optimizedIr->functions, (string) $moduleName);
        foreach (constructorArityMap($optimizedIr->data) as $name => $arity) {
            $programConstructorArity[resolvedSymbol((string) $moduleName, $name)] = $arity;
            if (! isset($programConstructorArity[$name])) {
                $programConstructorArity[$name] = $arity;
            }
        }
    }

    $emitOutputs = [];
    $optIrOutputs = [];

    $candidateOutputPaths = [];
    foreach ($optByModule as $moduleName => $optimizedIr) {
        if ($optimizedIr->entry === null && ! moduleDeclaresCode($optimizedIr)) {
            continue;
        }
        $candidateOutputPaths[$moduleName] = $allModuleOutputPaths[$moduleName]
            ?? throw new \LogicException("module `{$moduleName}` has no artifact to write");
    }

    /** @var array<string, array{unit: array<string, mixed>, outputRelative: string, plan: EmitPlan, ir: Module, irUsage: array{callees: array<string, true>, intrinsics: array<string, true>}}> $plans */
    $plans = [];
    $entryModule = null;
    $entryRelative = null;
    foreach ($optByModule as $moduleName => $optimizedIr) {
        $relative = $relativeByModule[$moduleName];
        if ($withDumps) {
            $optIrOutputs[\preg_replace('/\.mog$/', '.opt-ir', $relative) ?? $relative] = dumpIr($optimizedIr);
        }

        if (! isset($candidateOutputPaths[$moduleName])) {
            continue;
        }

        $unit = $prepared->units[$moduleName];
        $outputRelative = $candidateOutputPaths[$moduleName];
        $importContext = $prepared->importContexts[$moduleName];
        $irUsage = collectIrCodegenUsage($optimizedIr);

        $plans[$moduleName] = [
            'unit' => $unit,
            'outputRelative' => $outputRelative,
            'plan' => planEmission(
                $importContext->interface,
                $layoutPlan($moduleName),
                $optimizedIr,
                $irUsage['callees'],
                $outputRelative,
            ),
            'ir' => $optimizedIr,
            'irUsage' => $irUsage,
        ];

        if ($optimizedIr->entry !== null && $optimizedIr->entry->kind === EntryPointKind::Main) {
            if ($entryModule !== null) {
                throw new \LogicException(
                    "this compilation has two entry modules, `{$entryModule}` and `{$moduleName}`; "
                    . 'a project compiles one `main`',
                );
            }
            $entryModule = $moduleName;
            $entryRelative = $outputRelative;
        }
    }

    $written = $entryModule !== null
        ? emittedClosure(
            \array_map(static fn (array $planned): EmitPlan => $planned['plan'], $plans),
            $entryModule,
        )
        : \array_keys($plans);

    $emitProgramFingerprint = \hash('xxh128', \serialize([
        'backend' => $context->backendId,
        'discriminator' => $context->backend->emitCacheDiscriminator(),
        'optimize' => $optimize,
        'strip' => $strip,
        'foreignInterfaces' => $foreignInterfaces,
        'callables' => $callableTables,
    ]));

    foreach ($written as $moduleName) {
        $planned = $plans[$moduleName];
        $unit = $planned['unit'];
        $optimizedIr = $planned['ir'];
        $irUsage = $planned['irUsage'];
        $outputRelative = $planned['outputRelative'];

        $cacheRel = $unit['cacheRelPath'] ?? null;
        $emitCacheKey = null;
        if (\is_string($cacheRel) && $cacheRel !== '') {
            $emitCacheKey = $context->moduleProductKey(
                $moduleName,
                ($unit['contentKey'] ?? '')
                    . '|opt=' . ($optimize ? '1' : '0')
                    . '|strip=' . ($strip ? '1' : '0')
                    . '|emit-layout=' . $emitProgramFingerprint
                    . '|plan=' . \hash('xxh128', \serialize($planned['plan']))
                    . '|path=' . ($unit['path'] ?? ''),
                ($unit['declaresForeign'] ?? false) === true,
            );
            $cachedEmit = Cache\moduleGet($cacheRel, 'emit', $emitCacheKey, $context->backendId);
            if (\is_array($cachedEmit)) {
                foreach ($cachedEmit as $path => $bytes) {
                    if (\is_string($path) && \is_string($bytes)) {
                        $emitOutputs[$path] = $bytes;
                    }
                }

                continue;
            }
        }

        $emitted = codegenWith($context->backend, $optimizedIr, $unit['path'], [
            'namespace' => $unit['namespace'],
            'plan' => $planned['plan'],
            'outputRelative' => $outputRelative,
            'irUsage' => $irUsage,
            'artifactModuleName' => $moduleName,
            'callableTables' => $callableTables,
            'programConstructorArity' => $programConstructorArity,
            'foreignInterfaces' => $foreignInterfaces,
        ]);

        foreach ($emitted as $path => $bytes) {
            $emitOutputs[$path] = $bytes;
        }

        if ($emitCacheKey !== null && \is_string($cacheRel)) {
            Cache\modulePut($cacheRel, 'emit', $emitCacheKey, $emitted, $context->backendId);
        }
    }

    $emitOutputs = $context->backend->foldProgramEmit($emitOutputs);

    return [
        'product' => [
            'emit' => $emitOutputs,
            'entryModule' => $entryModule,
            'entryRelative' => $entryRelative,
            'pruned' => $pruned,
        ],
        'dumps' => $optIrOutputs,
    ];
}

/**
 * The modules a compile writes: the entry and everything its plan's module references reach.
 *
 * This is the one place that decides what the tree holds, for every target. An emitted reference
 * (a PHP require, a JVM or .NET class reference) can only name a module this returns, and a
 * module it returns is reachable from the entry, so a written tree is the entry's own closure and
 * no artifact can point at a file the same compile did not write.
 *
 * @param array<string, EmitPlan> $planByModule
 * @return list<string>
 * @throws \LogicException when a plan requires a module this compile does not emit
 */
function emittedClosure(array $planByModule, string $entryModule): array
{
    if (! isset($planByModule[$entryModule])) {
        throw new \LogicException("the entry module `{$entryModule}` has no emission plan");
    }

    $reachable = [$entryModule => true];
    $pending = [$entryModule];
    while ($pending !== []) {
        $moduleName = \array_pop($pending);
        foreach (\array_keys($planByModule[$moduleName]->requiredModules) as $dependency) {
            if (isset($reachable[$dependency])) {
                continue;
            }
            if (! isset($planByModule[$dependency])) {
                throw new \LogicException(
                    "module `{$moduleName}` requires `{$dependency}`, which this compilation does not emit",
                );
            }
            $reachable[$dependency] = true;
            $pending[] = $dependency;
        }
    }

    return \array_values(\array_filter(
        \array_keys($planByModule),
        static fn (string $moduleName): bool => isset($reachable[$moduleName]),
    ));
}

function moduleDeclaresCode(Module $module): bool
{
    return $module->functions !== []
        || $module->data !== []
        || $module->instanceEvidence !== [];
}

/** @throws ParseError|TypeError|\RuntimeException @return string|array<string, string> */
function compileModuleFile(
    string $path,
    CompilationContext $context,
    string $mode = 'php',
    bool $optimize = true,
    ?string $outputFile = null,
    ?Ast\Program $routingProgram = null,
): string|array {
    if ($mode === 'ir') {
        $moduleContext = moduleCompileContext($path, $context, $routingProgram);
        $artifacts = pipelineRun(new PipelineRequest(
            filename: $path,
            typedProgram: $moduleContext['typedProgram'],
            optimize: false,
            importContext: $moduleContext['importContext'],
            context: $context,
        ), PipelineStage::Ir);

        return dumpIr($artifacts->ir ?? throw new \RuntimeException('missing IR'));
    }

    $outputs = compileModuleFileOutputs($path, $context, $optimize, $outputFile, $routingProgram);

    return match ($mode) {
        'php', 'emit' => $outputs['emit'],
        'opt-ir' => $outputs['opt-ir'],
        default => throw new \InvalidArgumentException("unknown output mode `{$mode}`"),
    };
}

/**
 * @return array{emit: array<string, string>, opt-ir: string}
 */
function compileModuleFileOutputs(
    string $path,
    CompilationContext $context,
    bool $optimize = true,
    ?string $outputFile = null,
    ?Ast\Program $routingProgram = null,
): array {
    $moduleContext = moduleCompileContext($path, $context, $routingProgram);
    $artifacts = pipelineRun(new PipelineRequest(
        filename: $path,
        typedProgram: $moduleContext['typedProgram'],
        optimize: $optimize,
        importContext: $moduleContext['importContext'],
        context: $context,
    ), PipelineStage::IrOpt);
    $phpIr = $artifacts->irOpt
        ?? throw new \RuntimeException('pipeline produced no optimized IR');
    $projectRoot = projectRootFromPath($path);
    $fromOutputRelative = $outputFile !== null
        ? pathWithinProject($outputFile, $projectRoot)
        : $moduleContext['outputRelative'];
    $interface = $moduleContext['importContext']->interface;
    $plan = $moduleContext['importContext']->plan;
    if ($context->backendId === 'php') {
        $plan = $plan->withModuleOutputPaths(moduleOutputPathsForUnits(
            $moduleContext['units'],
            $moduleContext['rootPrefix'],
            $context->backendId,
        ));
    }

    $irUsage = collectIrCodegenUsage($phpIr);
    $plan = planEmission(
        $interface,
        $plan,
        $phpIr,
        $irUsage['callees'],
        $fromOutputRelative,
    );

    ProjectCache::releaseProjectCheckedModules();

    $emit = codegenWith($context->backend, $phpIr, $moduleContext['unit']['path'], [
        'namespace' => $moduleContext['unit']['namespace'],
        'plan' => $plan,
        'outputRelative' => $fromOutputRelative,
        'irUsage' => $irUsage,
        'artifactModuleName' => $moduleContext['typedProgram']->module,
    ]);

    return [
        'emit' => $context->backend->foldProgramEmit($emit),
        'opt-ir' => dumpIr($phpIr),
    ];
}

/**
 * @return array{
 *   unit: array<string, mixed>,
 *   checked: Ast\Program,
 *   importContext: ImportContext,
 *   outputRelative: string,
 *   rootPrefix: string,
 *   units: array<string, array<string, mixed>>
 * }
 */
function moduleCompileContext(string $path, CompilationContext $context, ?Ast\Program $routingProgram = null): array
{
    [$files, $root] = moduleFileClosureCached($path, $context->backendId);
    $realPath = resolvePath($path);
    $targetModule = $routingProgram?->module;

    if ($targetModule === null && \is_file($realPath)) {
        $targetModule = cachedModuleHeader($realPath)['module'] ?? null;
    }

    $prepared = prepareProjectCached($files, $root, $context, $targetModule);

    if ($targetModule === null) {
        throw new TypeError("file `{$path}` is not part of module project under `{$root}`");
    }

    $unit = $prepared->units[$targetModule];
    $outputRelative = mogPathToOutputRelative(
        $unit['path'],
        $prepared->rootPrefix,
        $context->backend->extension(),
    );

    return [
        'unit' => $unit,
        'typedProgram' => $prepared->checked[$targetModule],
        'importContext' => $prepared->importContexts[$targetModule],
        'outputRelative' => $outputRelative,
        'rootPrefix' => $prepared->rootPrefix,
        'units' => $prepared->units,
    ];
}
