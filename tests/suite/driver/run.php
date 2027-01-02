<?php declare(strict_types=1);

use function Moggi\Platform\detectedCpuCount;
use function Moggi\Platform\workerLimitForMemory;

/**
 * Suite driver: discovery → selection → execution → reporting.
 *
 * One failing case never aborts the run (`--stop-on-failure` does), every non-passing case is
 * re-listed in the recap before the summary, and `--jobs N` runs the same selection in N workers.
 */

/** Print, unless this process is a `--shard` worker whose stdout is the parent's protocol stream. */
function suiteEcho(string $text): void
{
    if (($GLOBALS['moggi_test_worker'] ?? false) === true) {
        return;
    }

    progressSuspend();
    echo $text;
    terminalNotePrinted($text);
}

/**
 * Run one backend's selection and return its result set. `$onCase` sees every finished case as it
 * finishes — a `--shard` worker uses it to stream results to its parent.
 *
 * The grouped text is always built (so `--log` is the same document with the block on or off); with
 * the block off the terminal gets one line per case as it finishes.
 *
 * @param list<TestCase> $cases
 * @param null|callable(CaseResult): void $onCase
 * @return array{set: ResultSet, stopped: bool, plain: string}
 */
function runBackendCases(array $cases, string $backend, bool $multiBackend = false, ?callable $onCase = null): array
{
    global $testArgs;

    $args = $testArgs;
    $set = new ResultSet();
    $stopped = false;
    $currentGroup = null;
    $groupBuffer = [];
    $plain = '';

    $groupTotals = [];
    foreach ($cases as $case) {
        $groupTotals[$case->group] = ($groupTotals[$case->group] ?? 0) + 1;
    }
    $progressBackend = $multiBackend ? $backend : null;
    progressPlan($groupTotals, $progressBackend);

    $flush = static function () use (&$groupBuffer, &$currentGroup, &$plain): void {
        if ($currentGroup === null || $groupBuffer === []) {
            return;
        }
        $bufferSet = new ResultSet();
        foreach ($groupBuffer as $result) {
            $bufferSet->add($result);
        }
        $plain .= renderGroups($bufferSet);
        $groupBuffer = [];
    };

    foreach ($cases as $order => $case) {
        if ($case->group !== $currentGroup) {
            $flush();
            $currentGroup = $case->group;
            progressStart($case->group, $groupTotals[$case->group] ?? 0, $progressBackend);
        }

        $skip = caseSkipReason($case, $backend);
        if ($skip !== null) {
            $result = new CaseResult($case->name, $case->group, 'not-applicable', skipReason: $skip['reason'], order: $order);
            $set->add($result);
            $groupBuffer[] = $result;
            progressAdvance(false);
            if ($onCase !== null) {
                $onCase($result);
            }

            continue;
        }

        $started = \microtime(true);
        $GLOBALS['moggi_running_case'] = $case->name;

        try {
            $outcome = runTestCase($case, $backend, projectRootPath());
        } catch (\Throwable $e) {
            $outcome = ['passed' => false, 'message' => renderThrownDiagnostic($e)];
            if ($e instanceof TestFailure) {
                $outcome = ['passed' => false, 'message' => $e->getMessage()];
            }
        }
        $durationMs = (\microtime(true) - $started) * 1000.0;
        unset($GLOBALS['moggi_running_case']);

        releaseCaseMemos();

        $passed = (bool) ($outcome['passed'] ?? false);
        $message = (string) ($outcome['message'] ?? '');
        $skipOutcome = $outcome['skip'] ?? null;
        $status = 'pass';

        if (\is_string($skipOutcome) && $skipOutcome !== '') {
            $status = 'skip';
        } elseif (! $passed) {
            $status = ($outcome['timeout'] ?? false) === true ? 'timeout' : 'fail';
        }

        $result = new CaseResult(
            name: $case->name,
            group: $case->group,
            status: $status,
            message: $message,
            durationMs: $durationMs,
            skipReason: \is_string($skipOutcome) ? $skipOutcome : null,
            order: $order,
            native: ($outcome['native'] ?? false) === true,
        );

        recordCaseDuration($backend, $result);

        if ($result->isFailure() && $message !== '') {
            $result->logPath = writeCaseLog($case->name, $message);
            $result->repro = \sprintf('runtest --backend %s %s', $backend, $case->name);
        }

        $set->add($result);
        $groupBuffer[] = $result;
        progressAdvance($result->isFailure());
        if (! progressReported()) {
            suiteEcho(renderCaseLine($result, $multiBackend ? $backend : null));
        }
        if ($onCase !== null) {
            $onCase($result);
        }

        if ($testArgs['stopOnFailure'] && $result->isFailure()) {
            $stopped = true;

            break;
        }
    }

    $flush();

    \Moggi\Modules\ProjectCache::clearCheckedModules();

    return ['set' => $set, 'stopped' => $stopped, 'plain' => $plain];
}

/**
 * How many workers to use when `--jobs` was not given.
 *
 * Sharding is a wall-clock decision, not a reporting one: a TTY changes what the run draws, never
 * how the cases run, so a redirect or a pipe keeps the pool. Each worker costs a process launch, so
 * a selection only spreads when every worker gets more than one case; `--stop-on-failure` and an
 * explicit `--jobs N` are never second-guessed. An automatic count is clipped to what free memory
 * can hold.
 */
const WORKER_MEMORY_BUDGET_BYTES = 512 * 1024 * 1024;

function resolveAutoJobs(int $selectedTotal): void
{
    global $testArgs;

    $testArgs['jobsRequested'] = (int) $testArgs['jobs'];

    if ($testArgs['jobs'] !== 0) {
        return;
    }

    $workers = 1;
    if (! $testArgs['stopOnFailure']) {
        $workers = \max(1, \min(detectedCpuCount(), $selectedTotal));
        $affordable = workerLimitForMemory(WORKER_MEMORY_BUDGET_BYTES);
        if ($affordable !== null) {
            $workers = \min($workers, $affordable);
        }
        if ($selectedTotal < 2 * $workers) {
            $workers = 1;
        }
    }

    $testArgs['jobs'] = $workers;
}

function runSuite(): int
{
    global $testArgs;

    if ($testArgs['errors'] !== []) {
        foreach ($testArgs['errors'] as $error) {
            \fwrite(STDERR, "error: {$error}\n");
        }
        \fwrite(STDERR, testUsage());

        return 2;
    }

    $backends = $testArgs['backends'] === [] ? ['php'] : $testArgs['backends'];

    $nativeBackends = \array_filter($backends, static fn (string $b): bool => nativeToolchainLabel($b) !== null);
    if ($testArgs['native'] && $nativeBackends === []) {
        \fwrite(STDERR, "error: --native needs a backend with a native toolchain (php, jvm or dotnet)\n");

        return 2;
    }

    if ($testArgs['paths'] === [] && $testArgs['groups'] === [] && $testArgs['shard'] === null && ! $testArgs['list']
        && \in_array('php', $backends, true)) {
        $gate = libraryFormatGate();
        if ($gate !== null) {
            \fwrite(STDERR, $gate);

            return 1;
        }
    }

    \Moggi\Cache\ensureCache();
    registerFixtureLibraryRoots(MOGGI_PROJECT_ROOT);

    $cases = discoverTestCases();
    installCaseDeathReporter();

    try {
        $pathFilters = resolveTestSelectors($testArgs['paths'], $cases);
    } catch (\InvalidArgumentException $e) {
        \fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");

        return 2;
    }

    if ($testArgs['shard'] !== null) {
        return runShardMode($cases, $backends, $pathFilters);
    }

    if ($testArgs['list']) {
        return renderTestList($cases, $backends, $pathFilters, $testArgs['groups']);
    }

    $selectedTotal = 0;
    foreach ($backends as $backend) {
        $selectedTotal += \count(selectCases($cases, $pathFilters, $testArgs['groups'], $backend));
    }

    if ($selectedTotal === 0) {
        \fwrite(STDERR, "error: no tests are owned by the selected path(s)/groups\n");

        return 2;
    }

    resolveAutoJobs($selectedTotal);

    return runSelection($cases, $backends, $pathFilters);
}

/**
 * The library formatting gate, before any case runs.
 *
 * The suite's `format` fixtures each pin one construct; this is the whole library, which is the
 * corpus the formatter exists for. It runs once per full run, not once per backend or worker, and a
 * module the formatter refuses, destabilises or changes the meaning of fails the run with its name.
 * A path- or group-filtered run skips it: the selection is not claiming to cover the library.
 */
function libraryFormatGate(): ?string
{
    try {
        $failure = firstLibraryFormatFailure();
    } catch (\Throwable $e) {
        return 'format gate: ' . ($e instanceof \Moggi\Format\FormatError ? $e->display() : $e->getMessage()) . "\n";
    }

    return $failure === null ? null : 'format gate: ' . $failure;
}

/**
 * Elaborate the standard library once, in this process, before the workers start.
 *
 * A compiler whose sources changed drops the whole cache, and the next compile elaborates every
 * library module again -- seconds of work that every worker would otherwise do for itself, at the
 * same time, on the run's first case each. One warm-up here turns `--jobs N` cold starts into warm
 * ones; a serial selection is not warmed, because the case it is about to run pays for the library
 * itself and a warm-up in front of it would only add to that.
 *
 * A backend whose prepared library tree has to be built says so before it starts and then reports
 * the build's duration, so the seconds before the first case read as work rather than a stall.
 *
 * @param list<string> $backends
 */
function warmSharedCache(array $backends): void
{
    if ($backends === [] || ! \Moggi\Cache\cacheEnabled()) {
        return;
    }

    $projectRoot = projectRootPath();

    $dir = \Moggi\Cache\cacheScratchDir() . '/warmup-' . \getmypid();
    if (! \is_dir($dir) && ! @\mkdir($dir, 0777, true) && ! \is_dir($dir)) {
        return;
    }

    $source = $dir . '/Warmup.mog';
    if (@\file_put_contents($source, "module Warmup where\n\nx = 1\n") === false) {
        return;
    }

    $multiBackend = \count($backends) > 1;
    $missing = [];
    foreach ($backends as $backend) {
        if (! libBackendTreeReady($projectRoot, $backend)) {
            $missing[] = $backend;
        }
    }

    try {
        \Moggi\Compiler\compileFile($source, 'php');
    } catch (\Throwable) {
    }
    \Moggi\Modules\ProjectCache::clearCheckedModules();
    \Moggi\Modules\ProjectCache::clearPreparedProjects();
    if (\function_exists('gc_collect_cycles')) {
        gc_collect_cycles();
    }

    // Run the builds in this process one after another: each build is already isolated in a child
    // process by `writeLibBackendOutputs()`, and an in-process `pcntl_fork()` crashes this PHP
    // runtime at shutdown when a child exits.
    foreach ($missing as $backend) {
        suiteEcho(renderLibWarmupStart($backend, $multiBackend));
        $startedAt = \microtime(true);
        $wasBuilt = false;
        try {
            writeLibBackendOutputs($projectRoot, $backend, $wasBuilt);
        } catch (\Throwable) {
        }
        $elapsed = \microtime(true) - $startedAt;
        if ($wasBuilt || libBackendTreeReady($projectRoot, $backend)) {
            suiteEcho(renderLibWarmupDone($backend, true, $elapsed, $multiBackend));
        }
    }

    \Moggi\Modules\ProjectCache::clearCheckedModules();
    \Moggi\Modules\ProjectCache::clearPreparedProjects();

    @\unlink($source);
}


/**
 * Elaborate the standard library for each managed target the selection needs.
 *
 * A selected case may target jvm or dotnet, or a script case may mention one. The first compile
 * for such a target in a fresh cache elaborates its whole dependency closure and writes ~200 MB of
 * products. Every worker that reaches that case at the same time pays it again, so it is paid once
 * here instead.
 */
function warmBackendModuleProducts(
    array $cases,
    array $backends,
    array $pathFilters,
    array $groups,
): void {
    if (! \Moggi\Cache\cacheEnabled()) {
        return;
    }

    $needed = [];
    foreach ($backends as $backend) {
        if ($backend === 'jvm' || $backend === 'dotnet') {
            $needed[$backend] = true;
        }
    }
    foreach (selectCases($cases, $pathFilters, $groups, $backends[0] ?? 'php') as $case) {
        if (! $case->scriptCase) {
            continue;
        }
        foreach ($case->warmupBackends as $target) {
            $needed[$target] = true;
        }
    }
    if ($needed === []) {
        return;
    }

    $missing = [];
    foreach (\array_keys($needed) as $backend) {
        $marker = \Moggi\Cache\cacheBaseDir() . '/compile/' . $backend . '/.warm-complete';
        if (! \is_file($marker)) {
            $missing[] = $backend;
        }
    }

    if ($missing === []) {
        return;
    }

    $dir = \Moggi\Cache\cacheScratchDir() . '/warmup-backends-' . \getmypid();
    if (! \is_dir($dir) && ! @\mkdir($dir, 0777, true) && ! \is_dir($dir)) {
        return;
    }

    $source = $dir . '/Warmup.mog';
    if (@\file_put_contents($source, "module Warmup where\n\nx = 1\n") === false) {
        return;
    }

    $multiBackend = \count($missing) > 1;

    $warm = static function (string $backend) use ($source): bool {
        try {
            $libDir = \Moggi\Modules\bundledStdlibLibPath();
            $libDirs = $libDir === null ? [] : [$libDir];
            [$files, $projectDir] = \Moggi\Modules\projectSourceClosure([$source], $libDirs, $backend);
            $context = \Moggi\Pipeline\CompilationContext::for(
                $backend,
                \Moggi\Pipeline\CompilePurpose::Executable,
                ['Warmup'],
                [$projectDir, ...$libDirs],
                $files,
            );
            \Moggi\Modules\compileProjectBoth($files, $projectDir, $context, false, false);

            return true;
        } catch (\Throwable) {
            return false;
        }
    };

    // Keep the warm-up in this process instead of `pcntl_fork()`: this PHP runtime crashes at
    // shutdown after a forked child exits, and the warm-up is only two small library elaborations.
    foreach ($missing as $backend) {
        suiteEcho(renderLibWarmupStart($backend, $multiBackend));
        $startedAt = \microtime(true);
        $warmOk = $warm($backend);
        $elapsed = \microtime(true) - $startedAt;
        $tree = \Moggi\Cache\cacheBaseDir() . '/compile/' . $backend . '/lib';
        $marker = \Moggi\Cache\cacheBaseDir() . '/compile/' . $backend . '/.warm-complete';
        $ready = $warmOk && \Moggi\Paths\globPaths($tree . '/*') !== [];
        if ($ready) {
            @\mkdir(\dirname($marker), 0777, true);
            $ready = @\file_put_contents($marker, '') !== false;
        }
        suiteEcho(renderLibWarmupDone($backend, $ready, $elapsed, $multiBackend));
    }

    @\unlink($source);
    @\rmdir($dir);
}

/**
 * The backends whose staged library tree this run reads.
 *
 * The harness executes fixtures against the staged tree for PHP only (`execTreeRoot()`); the
 * managed targets build their own runnable artifact. Warming a tree for a target nothing reads
 * spends a full library build after every compiler edit, and a selection that only compiles never
 * opens the tree at all.
 *
 * @param list<string> $backends
 * @return list<string>
 */
function stagedTreeBackends(array $backends, bool $runsProgram): array
{
    return $runsProgram && \in_array('php', $backends, true) ? ['php'] : [];
}

/**
 * Whether this selection runs a PHP program — the only consumer of the staged tree.
 *
 * A fixture that runs is compiled into the tree (`compileFixtureEntry()`) so its imports resolve
 * against the library. Every other kind compares a compile product (`tokens` through `emit`, a
 * diagnostic) or runs a `.script`/`.exec.php` of its own, and never opens the tree.
 *
 * @param list<TestCase> $cases
 * @param list<array{path: string, directory: bool}> $pathFilters
 * @param list<string> $groups
 */
function selectionRunsProgram(array $cases, array $pathFilters, array $groups): bool
{
    foreach (selectCases($cases, $pathFilters, $groups, 'php') as $case) {
        if ($case->buildOnly || $case->scriptCase) {
            continue;
        }
        if ($case->goldenBeside($case->base(), 'stdout', 'php') !== null
            || $case->goldenBeside($case->base(), 'stderr', 'php') !== null
            || \is_file($case->base() . '.exec.php')) {
            return true;
        }
    }

    return false;
}

/**
 * Run the selection: one loop over the backends, and one report path whether the cases run in this
 * process or in a `--jobs` pool, so the two modes cannot drift apart in what they report.
 *
 * The progress block is the run's per-case report while it runs and the last one stays on screen,
 * frozen, with the recap and summary under it; an earlier backend's block is flushed as plain rows.
 *
 * @param list<TestCase> $cases
 * @param list<string> $backends
 * @param list<array{path: string, directory: bool}> $pathFilters
 */
function runSelection(array $cases, array $backends, array $pathFilters): int
{
    global $testArgs;

    $pool = $testArgs['jobs'] > 1
        ? ShardPool::forSelection($cases, $backends, $pathFilters, $testArgs['jobs'], \count($backends) > 1)
        : null;

    if ($pool === null) {
        suiteEcho(renderWorkerBanner(1, (int) $testArgs['jobsRequested']));
    } else {
        suiteEcho(renderWorkerBanner($pool->jobCount(), (int) $testArgs['jobsRequested']));
        warmSharedCache(stagedTreeBackends(
            $backends,
            selectionRunsProgram($cases, $pathFilters, $testArgs['groups']),
        ));
        warmBackendModuleProducts($cases, $backends, $pathFilters, $testArgs['groups']);
    }

    $lastBackend = null;
    foreach ($backends as $backend) {
        if (selectCases($cases, $pathFilters, $testArgs['groups'], $backend) !== []) {
            $lastBackend = $backend;
        }
    }

    $report = '';
    $jsonBackends = [];
    $runStarted = \microtime(true);
    $failed = false;
    $multi = \count($backends) > 1;

    foreach ($backends as $backend) {
        $selected = selectCases($cases, $pathFilters, $testArgs['groups'], $backend);
        if ($selected === []) {
            continue;
        }

        $streamedBackends = $pool !== null && ! progressReported();
        if ($multi) {
            $banner = backendBanner($backend);
            $report .= $banner;
            if (! $streamedBackends) {
                suiteEcho($banner);
            }
        }

        $startedAt = $pool === null ? \microtime(true) : $runStarted;

        if ($pool === null) {
            $outcome = runBackendCases($selected, $backend, $multi);
            $set = $outcome['set'];
            $report .= $outcome['plain'];
            if ($outcome['stopped']) {
                suiteEcho("note: stopped after the first failure (--stop-on-failure)\n");
            }
            if ($backend === $lastBackend) {
                progressFreeze();
            } else {
                progressFlushAll();
            }
        } else {
            $set = $pool->resultSet($backend);
            $report .= renderGroups($set);
        }

        if (! progressReported()) {
            suiteEcho(renderGroupRows($set));
        }

        [$tail, $jsonEntry, $backendFailedOut] = emitBackendTail($set, $backend, $startedAt);
        $report .= $tail;
        suiteEcho($tail);
        $jsonBackends[] = $jsonEntry;
        $failed = $failed || $backendFailedOut;
    }

    if ($pool !== null && $pool->deadWorkerCount() > 0) {
        $line = \sprintf(
            "note: %d of %d worker(s) died; the cases they had already reported are counted above\n",
            $pool->deadWorkerCount(),
            $pool->jobCount(),
        );
        $report .= $line;
        suiteEcho($line);
        $failed = true;
    }

    return finishRun($report, $jsonBackends, $backends, $failed, $runStarted);
}

/**
 * The recap (every non-passing case, re-listed) plus the summary line — one path for serial and
 * `--jobs N` runs.
 *
 * @return array{0: string, 1: array<string, mixed>, 2: bool}
 */
function emitBackendTail(ResultSet $set, string $backend, float $startedAt): array
{
    global $testArgs;

    $counts = $set->counts();
    $durationMs = \round((\microtime(true) - $startedAt) * 1000.0, 1);
    $out = '';

    $recap = renderRecap($set);
    if ($recap !== '') {
        $out .= "\n" . $recap;
    }

    $out .= renderSummary($counts, 'backend: ' . $backend, $durationMs);

    return [
        $out,
        renderJsonBackend($backend, $set, $counts, $durationMs, $startedAt),
        countsFailed($counts),
    ];
}

/**
 * Aggregate verdict, `--json` document, `--log` file and exit code.
 *
 * @param list<array<string, mixed>> $jsonBackends
 * @param list<string> $backends
 */
function finishRun(string $report, array $jsonBackends, array $backends, bool $failed, float $runStarted): int
{
    global $testArgs;

    writeDurationLedger();

    if (\count($backends) > 1) {
        $verdict = [];
        foreach ($jsonBackends as $entry) {
            $verdict[] = $entry['backend'] . ' ' . backendVerdict($entry['counts']);
            $failed = $failed || countsFailed($entry['counts']);
        }
        $line = 'ALL BACKENDS: ' . \implode(' · ', $verdict) . "\n";
        $report .= $line;
        suiteEcho($line);
    }

    if ($testArgs['json']) {
        $document = \count($jsonBackends) === 1
            ? ['schema' => 1, ...$jsonBackends[0], 'durationMs' => \round((\microtime(true) - $runStarted) * 1000.0, 1)]
            : [
                'schema' => 1,
                'backends' => $jsonBackends,
                'failed' => $failed,
                'durationMs' => \round((\microtime(true) - $runStarted) * 1000.0, 1),
            ];
        if ($testArgs['log'] !== null && ! \str_ends_with((string) $testArgs['log'], '.json')) {
            @\file_put_contents((string) $testArgs['log'], $report);
        }
        echo \json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        return $failed ? 1 : 0;
    }

    if ($testArgs['log'] !== null) {
        $written = @\file_put_contents((string) $testArgs['log'], $report);
        if ($written === false) {
            \fwrite(STDERR, "error: cannot write log {$testArgs['log']}\n");
        }
    }

    return $failed ? 1 : 0;
}
