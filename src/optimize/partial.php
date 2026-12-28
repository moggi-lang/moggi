<?php declare(strict_types=1);

namespace Moggi\Optimize\Partial;

use Moggi\IR;
use Moggi\Syntax\Ast;

use Moggi\IR\Callables\CallableTable;
use function Moggi\IR\Callables\table;
use function Moggi\IR\Visit\freeLocalsInBlock;
use function Moggi\IR\Visit\mapGuards;
use function Moggi\IR\Visit\mapOperandChildren;
use function Moggi\IR\Visit\stmtDirectOperands;
use function Moggi\IR\Visit\stmtNestedBlocks;
use function Moggi\Optimize\GlobalPass\rewriteStmtOperands;
use function Moggi\Optimize\Interproc\indexFunctions;
use function Moggi\Optimize\Interproc\isSimpleLambda;
use function Moggi\Optimize\Interproc\maxTempInItems;
use function Moggi\Optimize\Support\mapStmtNestedBlocks;
use function Moggi\Optimize\Support\scheduleCall;
use function Moggi\Optimize\Support\tempUseCountsInItems;

/**
 * Legalize calls against published callable layouts: prepend hidden evidence
 * and capture slots, and convert under-supplied calls into explicit IR\Partial.
 *
 * Ensures emitters never need to construct partials or repair call layouts.
 *
 * Legalization is a fixed point, not a single rewrite, because a rewrite changes the layout it is
 * legalizing against. Prepending a capture to `call λ2(x)` names a local the enclosing `λ1` does
 * not otherwise use, so `λ1`'s own capture set grows — and with it the arity of every partial of
 * `λ1` an outer entry holds. Publishing the old arity beside the new body is the one place a
 * partial and the table could disagree (the `partial of λ1` / "published runtime arity" failure at
 * post-legalize), so each round rewrites the input functions against the layout the previous round
 * produced, and the loop ends only when the tree it returns publishes exactly the layout it was
 * built with. The arities come from {@see table()} — the same publication the emitters and the
 * layout check read — rather than from a second count kept here.
 *
 * @param list<IR\FunctionDecl> $functions
 */
function legalizeCallables(array $functions, bool $normalizeCaptures = false, ?CallableTable $previousTable = null): array
{
    if ($normalizeCaptures) {
        $functions = \array_map(
            static fn (IR\FunctionDecl $function): IR\FunctionDecl => $function->shape->kind->takesCaptures()
                ? $function->with([
                    'captures' => freeLocalsInBlock(
                        $function->body,
                        \array_fill_keys($function->params, true),
                    ),
                ])
                : $function,
            $functions,
        );
    }
    $table = table($functions);
    for ($round = 0, $limit = 2 * \count($functions) + 4; $round < $limit; ++$round) {
        $rewritten = \array_map(
            static fn (IR\FunctionDecl $function): IR\FunctionDecl => $function->withBody(
                new IR\Block(bindLambdaCapturesItems(
                    $function->body->items,
                    $table,
                    $round === 0 ? $previousTable : null,
                )),
            ),
            $functions,
        );

        $next = table($rewritten);

        if ($next->meta() == $table->meta() && $next->byEntry == $table->byEntry) {
            return $rewritten;
        }
        $table = $next;
    }

    throw new \RuntimeException(
        'callable legalization did not settle: every round grew a capture set, so the layout a '
        . 'partial is built against never became the layout the module publishes',
    );
}

/**
 * What the table publishes about the entry a callee names, or null when this module publishes no
 * such entry.
 *
 * A callee is a spelling, and the table is what decides which entry one names: `sig()` is the
 * publication's own lookup, which matches a qualified `Module::name` for this module as well as the
 * bare name, and answers null rather than a neighbour for anything else. The capture vector is
 * taken beside the signature because the signature's `captures` is the hidden slots with their
 * evidence taken out, while a call passes them in the one order the binder produced
 * (`CallableTable::meta()`), and prepending a different order would bind the wrong locals.
 *
 * @return array{sig: \Moggi\IR\Callables\CallableSig, captures: list<string>}|null
 */
function publishedLayout(CallableTable $table, string $callee): ?array
{
    $sig = $table->sig($callee);
    if ($sig === null) {
        return null;
    }

    return [
        'sig' => $sig,
        'captures' => $table->meta()[$sig->entryId]['captures'] ?? [],
    ];
}

/**
 * The capture vector the run published for the entry a spelling names.
 *
 * The published table is the only answer, so a pass never re-derives a layout from a name or a body;
 * an entry the module does not publish is reported rather than assumed capture-free.
 *
 * @return list<string>
 */
function publishedCaptures(CallableTable $table, string $entry): array
{
    $layout = publishedLayout($table, $entry);
    if ($layout === null) {
        throw new \RuntimeException('no published capture layout for `' . $entry . '`');
    }

    return $layout['captures'];
}

/**
 * A direct call that supplies fewer slots than its entry publishes is a partial: the runtime
 * holds the supplied prefix and waits for the rest. Making that an `IR\Partial` here keeps the
 * judgement in one place — the table's own arity — instead of in each emitter.
 *
 * @param list<IR\Operand> $args
 * @param array{sig: \Moggi\IR\Callables\CallableSig, captures: list<string>}|null $layout
 */
function underapplied(IR\Call $call, array $args, ?array $layout): ?IR\Partial
{
    $full = $layout === null ? null : $layout['sig']->runtimeArity();
    if ($full === null || \count($args) >= $full) {
        return null;
    }

    return new IR\Partial($call->callee, $full, $args, $call->srcLoc);
}

/**
 * Prepend the capture slots a direct call passes before its declared arguments.
 *
 * @param list<IR\Operand> $args
 * @param array{sig: \Moggi\IR\Callables\CallableSig, captures: list<string>}|null $layout
 * @return list<IR\Operand>
 */
function prependPublishedCaptures(array $args, ?array $layout): array
{
    if ($layout === null || $layout['captures'] === [] || \count($args) !== \count($layout['sig']->params)) {
        return $args;
    }

    return [
        ...\array_map(static fn (string $capture): IR\Operand => new IR\Local($capture), $layout['captures']),
        ...$args,
    ];
}

/**
 * @param list<IR\Stmt> $items
 * @return list<IR\Stmt>
 */
function bindLambdaCapturesItems(array $items, CallableTable $table, ?CallableTable $previousTable = null): array
{
    return \array_map(
        static fn (IR\Stmt $item): IR\Stmt => bindLambdaCapturesStmt($item, $table, $previousTable),
        $items,
    );
}

function bindLambdaCapturesStmt(IR\Stmt $stmt, CallableTable $table, ?CallableTable $previousTable = null): IR\Stmt
{
    if ($stmt instanceof IR\Call) {
        return legalizeCall($stmt, $table, $previousTable);
    }

    if ($stmt instanceof IR\IoCall) {
        $args = \array_map(
            static fn (IR\Operand $arg): IR\Operand => bindLambdaCapturesOperand($arg, $table, $previousTable),
            $stmt->args,
        );
        $args = prependPublishedCaptures($args, publishedLayout($table, $stmt->callee));

        return new IR\IoCall($stmt->callee, $args, $stmt->dest, $stmt->op, $stmt->srcLoc);
    }

    if ($stmt instanceof IR\IoAssignAction) {
        return new IR\IoAssignAction(
            $stmt->dest,
            new IR\Block(bindLambdaCapturesItems($stmt->body->items, $table, $previousTable)),
            bindLambdaCapturesOperand($stmt->result, $table, $previousTable),
            $stmt->srcLoc,
        );
    }

    if ($stmt instanceof IR\MatchStmt) {
        return new IR\MatchStmt(
            bindLambdaCapturesOperand($stmt->scrutinee, $table, $previousTable),
            legalizeMatchArms($stmt->arms, $table, $previousTable),
            $stmt->dest,
            $stmt->exhaustive,
        );
    }

    if ($stmt instanceof IR\MatchReturn) {
        return new IR\MatchReturn(
            bindLambdaCapturesOperand($stmt->scrutinee, $table, $previousTable),
            legalizeMatchArms($stmt->arms, $table, $previousTable),
            $stmt->exhaustive,
        );
    }

    if ($stmt instanceof IR\IoMatch) {
        return new IR\IoMatch(
            bindLambdaCapturesOperand($stmt->scrutinee, $table, $previousTable),
            legalizeMatchArms($stmt->arms, $table, $previousTable),
            $stmt->exhaustive,
        );
    }

    $rewrite = static fn (IR\Operand $operand): IR\Operand => bindLambdaCapturesOperand($operand, $table, $previousTable);

    $rewritten = $stmt instanceof IR\CallValue
        ? new IR\CallValue(
            legalizeCallee($rewrite($stmt->callee), \count($stmt->args), $table),
            \array_map($rewrite, $stmt->args),
            $stmt->dest,
            $stmt->srcLoc,
        )
        : rewriteStmtOperands($stmt, $rewrite);

    return mapStmtNestedBlocks(
        $rewritten,
        static fn (IR\Block $block): IR\Block => new IR\Block(bindLambdaCapturesItems($block->items, $table, $previousTable)),
    );
}

/**
 * A match's arms: their bodies, and — the part this pass used to miss — their guard preparation.
 *
 * A guarded arm lowers each guard's own work into the guard's block (`case x of Just n | p n -> …`
 * puts the call `p n` there), and that block is not one of the nested blocks the generic operand
 * rewriter walks. A captured lambda handed to a call in a guard stayed a bare reference, so the
 * layout check refused the module after legalization (`λ… is referenced bare`). Rewriting the
 * preparation here binds the same capture a body reference gets.
 *
 * @param list<IR\MatchArm> $arms
 * @return list<IR\MatchArm>
 */
function legalizeMatchArms(array $arms, CallableTable $table, ?CallableTable $previousTable = null): array
{
    $operand = static fn (IR\Operand $op): IR\Operand => bindLambdaCapturesOperand($op, $table, $previousTable);

    return \array_map(
        static fn (IR\MatchArm $arm): IR\MatchArm => new IR\MatchArm(
            $arm->pattern,
            new IR\Block(bindLambdaCapturesItems($arm->body->items, $table, $previousTable)),
            mapGuards(
                $arm->guards,
                $operand,
                static fn (IR\Stmt $inner): IR\Stmt => bindLambdaCapturesStmt($inner, $table, $previousTable),
            ),
        ),
        $arms,
    );
}

/**
 * A call by name: its arguments, its captures, then either the call or — when the vector is a
 * proper prefix of what the entry publishes — the partial that holds it.
 *
 * A call the lowering built carries exactly the declared value parameters, so arity alone says
 * whether its captures are missing: `|args| == |V|`. A vector that already carries its captures
 * is never a `Call` — it is a `Partial` whose published arity is the runtime one — so there is no
 * second shape to disambiguate.
 */
function legalizeCall(IR\Call $call, CallableTable $table, ?CallableTable $previousTable = null): IR\Stmt
{
    $args = \array_map(
        static fn (IR\Operand $arg): IR\Operand => bindLambdaCapturesOperand($arg, $table, $previousTable),
        $call->args,
    );
    $layout = publishedLayout($table, $call->callee);
    $args = prependPublishedCaptures($args, $layout);

    $partial = underapplied($call, $args, $layout);
    if ($partial !== null) {
        return new IR\Assign($call->dest, $partial);
    }

    return new IR\Call($call->callee, $args, $call->dest, $call->srcLoc);
}

/**
 * The callee of an application: a reference to a local entry applied to fewer slots than it
 * publishes is the partial that holds them, so the emitter never has to decide.
 */
function legalizeCallee(IR\Operand $callee, int $supplied, CallableTable $table): IR\Operand
{
    if ($callee instanceof IR\FnRef) {
        $layout = publishedLayout($table, $callee->name);
        $full = $layout === null ? null : $layout['sig']->runtimeArity();
        if ($full !== null && $supplied < $full) {
            return new IR\Partial($callee->name, $full, []);
        }

        return $callee;
    }

    return $callee;
}

/**
 * A partial of a lifted function counts its captures in `arity` as well, so one
 * built from the declared parameters alone is widened to the full arity.
 */
function bindCapturedPartial(IR\Partial $partial, CallableTable $table, ?CallableTable $previousTable = null): IR\Partial
{
    $args = \array_map(
        static fn (IR\Operand $arg): IR\Operand => bindLambdaCapturesOperand($arg, $table, $previousTable),
        $partial->args,
    );
    $layout = publishedLayout($table, $partial->fn);
    if ($layout === null) {
        return new IR\Partial($partial->fn, $partial->arity, $args);
    }

    $params = $layout['sig']->params;
    $captures = $layout['captures'];
    if ($captures === [] || $partial->arity !== \count($params)) {
        return new IR\Partial($partial->fn, $partial->arity, $args);
    }

    $arity = $partial->arity + \count($captures);
    $args = [
        ...\array_map(static fn (string $capture): IR\Operand => new IR\Local($capture), $captures),
        ...$args,
    ];

    return new IR\Partial($partial->fn, $arity, $args);
}

/**
 * A partial that already supplies every hidden slot, in the order the entry publishes them.
 *
 * Lowering records the names a closure closes over in the order its body reaches them, and a
 * dictionary the body reaches first can sit behind one it reaches later; the declaration takes the
 * slots in the order the callable table published. Reordering by name against that vector is what
 * keeps the two sides agreeing on which argument is which, so a slot is never handed another
 * slot's dictionary.
 */
function orderHiddenArgs(IR\Partial $partial, CallableTable $table, ?CallableTable $previousTable = null): IR\Partial
{
    $layout = publishedLayout($table, $partial->fn);
    if ($layout === null) {
        return $partial;
    }

    $vector = $layout['captures'];
    $hiddenCount = \count($vector);
    if ($hiddenCount === 0 || \count($partial->args) < $hiddenCount) {
        return $partial;
    }

    $hidden = \array_slice($partial->args, 0, $hiddenCount);
    $applied = \array_slice($partial->args, $hiddenCount);

    if ($previousTable !== null) {
        $previousLayout = publishedLayout($previousTable, $partial->fn);
        $previousVector = $previousLayout['captures'] ?? [];
        if ($previousVector !== []
            && $previousVector !== $vector
            && \count($previousVector) === $hiddenCount
            && \count(\array_unique($previousVector)) === $hiddenCount
            && \count(\array_diff($vector, $previousVector)) === 0
            && \count(\array_diff($previousVector, $vector)) === 0
        ) {
            $oldPosition = \array_flip($previousVector);
            $positional = [];
            foreach ($vector as $name) {
                $positional[] = $hidden[$oldPosition[$name]];
            }
            if ($positional !== $hidden) {
                return new IR\Partial($partial->fn, $partial->arity, [...$positional, ...$applied]);
            }
        }
    }

    $byName = [];
    foreach ($hidden as $arg) {
        if (! ($arg instanceof IR\Local) || ! \in_array($arg->name, $vector, true)) {
            return $partial;
        }

        $byName[$arg->name] = $arg;
    }

    $ordered = [];
    foreach ($vector as $name) {
        if (! isset($byName[$name])) {
            return $partial;
        }

        $ordered[] = $byName[$name];
    }

    $reordered = [...$ordered, ...$applied];
    foreach ($reordered as $index => $arg) {
        if ($arg !== $partial->args[$index]) {
            return new IR\Partial($partial->fn, $partial->arity, $reordered);
        }
    }

    return $partial;
}

function bindLambdaCapturesOperand(IR\Operand $operand, CallableTable $table, ?CallableTable $previousTable = null): IR\Operand
{
    if ($operand instanceof IR\FnRef) {
        $layout = publishedLayout($table, $operand->name);
        if ($layout !== null && $layout['captures'] !== []) {
            $captureArgs = \array_map(
                static fn (string $name): IR\Operand => new IR\Local($name),
                $layout['captures'],
            );
            $full = \count($layout['captures']) + \count($layout['sig']->params);

            return new IR\Partial($operand->name, $full, $captureArgs);
        }
    }

    return match ($operand::class) {
        IR\Partial::class => orderHiddenArgs(bindCapturedPartial($operand, $table, $previousTable), $table, $previousTable),
        IR\Intrinsic::class => new IR\Intrinsic(
            $operand->name,
            \array_map(static fn (IR\Operand $arg): IR\Operand => bindLambdaCapturesOperand($arg, $table, $previousTable), $operand->args),
            $operand->srcLoc,
        ),
        IR\ListLit::class => new IR\ListLit(
            \array_map(static fn (IR\Operand $arg): IR\Operand => bindLambdaCapturesOperand($arg, $table, $previousTable), $operand->elements),
        ),
        IR\DictMethod::class => new IR\DictMethod(
            bindLambdaCapturesOperand($operand->evidence, $table, $previousTable),
            $operand->method,
            $operand->localEvidence,
        ),
        default => $operand,
    };
}

/** @param list<IR\FunctionDecl> $functions */
function foldPartialApply(array $functions, string $moduleName = ''): array
{
    $index = indexFunctions($functions, $moduleName);

    return \array_map(
        static fn (IR\FunctionDecl $function): IR\FunctionDecl => $function->withBody(
            new IR\Block(foldPartialApplyItems($function->body->items, $index)),
        ),
        $functions,
    );
}

/**
 * @param list<IR\Stmt> $items
 * @param array<string, IR\FunctionDecl> $index
 * @return list<IR\Stmt>
 */
/**
 * How often each temp is read across these items, nested blocks included.
 *
 * The fusions below replace the statement that defines a partial with the expression that applies
 * it. That is only sound when the definition's temp is read exactly once — otherwise the other
 * readers are left naming a temp nothing defines.
 *
 * @param list<IR\Stmt> $items
 * @return array<int, int>
 */
function tempReadCounts(array $items): array
{
    $reads = [];
    foreach ($items as $item) {
        IR\Visit\walkStmt(
            $item,
            static function (): void {
            },
            static function (IR\Operand $operand) use (&$reads): void {
                if ($operand instanceof IR\Temp) {
                    $reads[$operand->id] = ($reads[$operand->id] ?? 0) + 1;
                }
            },
        );
    }

    return $reads;
}

function foldPartialApplyItems(array $items, array $index): array
{
    $fused = [];
    $reads = tempReadCounts($items);
    $nextTemp = maxTempInItems($items) + 1;

    for ($i = 0; $i < \count($items); ++$i) {
        $item = $items[$i];
        $next = $items[$i + 1] ?? null;

        if ($item instanceof IR\CallValue) {
            $folded = tryFoldCallValuePartial($item, $nextTemp);
            if ($folded !== null) {
                $fused = [...$fused, ...$folded];

                continue;
            }
        }

        if ($item instanceof IR\Assign && $next !== null && $next instanceof IR\CallValue) {
            $fusedAssign = ($reads[$item->dest] ?? 0) === 1
                ? tryFuseAssignPartialCallValue($item, $next, $nextTemp)
                : null;
            if ($fusedAssign !== null) {
                $fused = [...$fused, ...$fusedAssign];
                ++$i;

                continue;
            }
        }

        if ($item instanceof IR\Call && $next !== null && ($reads[$item->dest] ?? 0) === 1) {
            $fusedPair = tryFusePartialCall($item, $next, $index, $nextTemp);
            if ($fusedPair !== null) {
                $fused = [...$fused, ...$fusedPair];
                ++$i;

                continue;
            }
        }

        $fused[] = $item;
    }

    $fused = \array_map(
        static fn (IR\Stmt $item): IR\Stmt => mapStmtNestedBlocks(
            $item,
            static fn (IR\Block $block): IR\Block => new IR\Block(foldPartialApplyItems($block->items, $index)),
        ),
        $fused,
    );

    return $fused;
}

/**
 * The value a read of `$expr` applied to `$args` takes, scheduling the computation it stands for.
 *
 * A saturated application is a computation, so it becomes a `Call` statement in the block that reads
 * it — writing `$dest` when the reader owns one, a fresh temp otherwise — and the value returned is
 * that destination. An application below the partial's arity is already a value and schedules
 * nothing. A value-shaped call is what the canonical schema forbids, so this never builds one: a
 * caller gets back a `Temp` or a `Partial`, never a call.
 *
 * @param list<IR\Operand> $args applied to the partial
 * @param list<IR\Stmt> $out appended to, in evaluation order
 * @return IR\Operand|null the value, or null when `$expr` is not a partial application
 */
function appliedPartialValue(IR\Operand $expr, array $args, array &$out, int &$nextTemp, ?int $dest = null): ?IR\Operand
{
    if (! $expr instanceof IR\Partial) {
        return null;
    }

    $all = [...$expr->args, ...$args];
    if (\count($all) > $expr->arity) {
        return null;
    }
    if (\count($all) < $expr->arity) {
        return new IR\Partial($expr->fn, $expr->arity, $all);
    }

    [$value, $nextTemp] = scheduleCall($expr->fn, $all, $out, $nextTemp, null, $dest);

    return $value;
}

/**
 * A partial application folded into the statements a reader needs.
 *
 * The reader's own `dest` is written by the scheduled `Call` when the application saturates, so it
 * needs no statement; a `Ret` takes the temp; an under-applied application is a value and becomes the
 * reader alone.
 *
 * @param list<IR\Operand> $args applied to the partial
 * @return list<IR\Stmt>|null null when `$expr` is not a partial application
 */
function foldedApplicationItems(IR\Operand $expr, array $args, int &$nextTemp, ?int $dest): ?array
{
    $out = [];
    $value = appliedPartialValue($expr, $args, $out, $nextTemp, $dest);
    if ($value === null) {
        return null;
    }
    if ($dest !== null && $value instanceof IR\Temp && $value->id === $dest) {
        return $out;
    }
    $out[] = $dest === null ? new IR\Ret($value) : new IR\Assign($dest, $value);

    return $out;
}

/**
 * @return list<IR\Stmt>|null
 */
function tryFoldCallValuePartial(IR\CallValue $callValue, int &$nextTemp): ?array
{
    $partial = partialFromOperand($callValue->callee);
    if ($partial === null) {
        return null;
    }

    return foldedApplicationItems($partial, $callValue->args, $nextTemp, $callValue->dest);
}

/**
 * @return list<IR\Stmt>|null
 */
function tryFuseAssignPartialCallValue(IR\Assign $assign, IR\CallValue $callValue, int &$nextTemp): ?array
{
    if (! ($callValue->callee instanceof IR\Temp) || $callValue->callee->id !== $assign->dest) {
        return null;
    }

    $partial = partialFromOperand($assign->value);
    if ($partial === null) {
        return null;
    }

    return foldedApplicationItems($partial, $callValue->args, $nextTemp, $callValue->dest);
}

/**
 * @param array<string, IR\FunctionDecl> $index
 * @return list<IR\Stmt>|null
 */
function tryFusePartialCall(IR\Stmt $call, IR\Stmt $next, array $index, int &$nextTemp): ?array
{
    if ($next instanceof IR\CallValue) {
        return tryFusePartialCallValue($call, $next, $index, $nextTemp);
    }

    return null;
}

/**
 * @param array<string, IR\FunctionDecl> $index
 * @return list<IR\Stmt>|null
 */
function tryFusePartialCallValue(IR\Stmt $call, IR\CallValue $callValue, array $index, int &$nextTemp): ?array
{
    if (! ($callValue->callee instanceof IR\Temp) || $callValue->callee->id !== $call->dest) {
        return null;
    }

    $application = partialApplicationOfCall($call, $callValue->args, $index);
    if ($application === null) {
        $inner = resolveCallValueCalleeExpr($callValue->callee);
        $application = $inner === null ? null : [$inner, $callValue->args];
    }
    if ($application === null) {
        return null;
    }
    [$expr, $args] = $application;

    return foldedApplicationItems($expr, $args, $nextTemp, $callValue->dest);
}

/**
 * The partial application a call's callee stands for, with the arguments still to apply.
 *
 * The provider either returns a partial — applied to the call's own arguments — or is an identity the
 * call's single argument completes. Saturation belongs to the reader's block
 * ({@see appliedPartialValue}), so what this hands back is a partial and its arguments, never a call.
 *
 * @param list<IR\Operand> $args
 * @param array<string, IR\FunctionDecl> $index
 * @return array{0: IR\Operand, 1: list<IR\Operand>}|null
 */
function partialApplicationOfCall(IR\Stmt $call, array $args, array $index): ?array
{
    $provider = $index[$call->callee] ?? null;
    if ($provider !== null) {
        $partial = returnedPartialExpr($provider, $call->args);
        if ($partial !== null) {
            return [$partial, $args];
        }

        $identity = returnedIdentityArg($provider, $call->args);
        if ($identity !== null) {
            return [$identity, $args];
        }
    }

    return null;
}

/** @param list<IR\Operand> $providerArgs */
function returnedPartialExpr(IR\FunctionDecl $provider, array $providerArgs): ?IR\Operand
{
    $items = $provider->body->items;
    if (\count($items) !== 1 || ! ($items[0] instanceof IR\Ret)) {
        return null;
    }

    $value = $items[0]->value;
    if (! ($value instanceof IR\Partial)) {
        return null;
    }

    return substituteProviderParams($value, $provider, $providerArgs);
}

/**
 * Rewrite a partial lifted out of `$provider` so that its arguments name the
 * caller's values instead of the provider's parameters.
 *
 * `bindLambdaCaptures` turns a `@λN` value into `Partial(λN, arity, [captures])`
 * whose arguments are `Local`s of the *enclosing* function — for
 * `adder n = \x -> x + n` the body becomes `ret partial λ0(n)`. Fusing that
 * return with the call site's application (`t = call adder(10)` then
 * `call_value t(5)` → `call λ0(10, 5)`) is only sound when `n` is replaced by the
 * call's own argument, since the provider's parameter does not exist there.
 *
 * Returns `null` when the arguments cannot stand in for every captured name —
 * the call's argument count does not line up with the slots the provider reads,
 * or a capture is a `let`/pattern-bound local rather than one of them. The
 * caller then leaves the application to the runtime `__apply`, which builds the
 * closure inside the provider where the names still exist.
 *
 * The slots are {@see FunctionDecl::runtimeSlots()}, not `params`: a lifted
 * callable reads its own free locals as leading arguments, so a `__letrecN`
 * binder whose body closes over a local of the function around it (a dictionary
 * captured by a polymorphic recursive helper) declares fewer parameters than
 * the call supplies. Comparing against `params` alone rejected those calls, and
 * a rejected call here is a self call TCO never gets to see.
 *
 * @param list<IR\Operand> $providerArgs
 */
function substituteProviderParams(IR\Partial $expr, IR\FunctionDecl $provider, array $providerArgs): ?IR\Operand
{
    $slots = $provider->runtimeSlots();
    if (\count($slots) !== \count($providerArgs)) {
        return null;
    }

    $subst = \array_combine($slots, $providerArgs);
    $resolved = true;

    $substitute = null;
    $substitute = static function (IR\Operand $operand) use (&$substitute, $subst, &$resolved): IR\Operand {
        if ($operand instanceof IR\Local) {
            if (\array_key_exists($operand->name, $subst)) {
                return $subst[$operand->name];
            }
            $resolved = false;

            return $operand;
        }

        return mapOperandChildren($operand, $substitute);
    };

    $out = $substitute($expr);

    return $resolved ? $out : null;
}

/**
 * @param list<IR\Operand> $providerArgs
 * @return IR\Operand|null
 */
function returnedIdentityArg(IR\FunctionDecl $provider, array $providerArgs): ?IR\Operand
{
    if (\count($provider->params) !== 1 || \count($providerArgs) !== 1) {
        return null;
    }

    $items = $provider->body->items;
    if (\count($items) !== 1 || ! ($items[0] instanceof IR\Ret)) {
        return null;
    }

    $value = $items[0]->value;
    if (! ($value instanceof IR\Local) || $value->name !== $provider->params[0]) {
        return null;
    }

    return $providerArgs[0];
}

/**
 * Normalize known-arity applications into canonical Call / CallValue statements.
 *
 * Only module-level functions with complete surface-type parameter coverage;
 * never flatten beyond declared arity.
 *
 * @param list<IR\FunctionDecl> $functions
 * @return list<IR\FunctionDecl>
 */
function normalizeKnownApplies(array $functions, string $moduleName = ''): array
{
    $table = table($functions, $moduleName);

    return \array_map(
        static fn (IR\FunctionDecl $function): IR\FunctionDecl => $function->withBody(
            new IR\Block(normalizeApplyItems($function->body->items, $table, declaredParamArities($function))),
        ),
        $functions,
    );
}

/**
 * Map each parameter to the arity of its declared function type.
 *
 * Empty unless the declared surface type covers exactly the declared
 * parameters — instance methods and context-taking functions carry evidence
 * slots the surface type does not mention.
 *
 * @return array<string, int>
 */
function declaredParamArities(IR\FunctionDecl $function): array
{
    $type = $function->type;
    while ($type instanceof Ast\TypeConstrained) {
        $type = $type->body;
    }

    $paramTypes = [];
    while ($type instanceof Ast\TypeArrow) {
        $paramTypes[] = $type->from;
        $type = $type->to;
    }

    if ($paramTypes === [] || \count($paramTypes) !== \count($function->params)) {
        return [];
    }

    $out = [];
    foreach ($function->params as $i => $name) {
        $arrows = functionTypeArity($paramTypes[$i]);
        if ($arrows > 0) {
            $out[$name] = $arrows;
        }
    }

    return $out;
}

function functionTypeArity(Ast\TypeNode $type): int
{
    $arrows = 0;
    while ($type instanceof Ast\TypeArrow) {
        ++$arrows;
        $type = $type->to;
    }

    return $arrows;
}

/**
 * The statement shapes of a block, scope by scope: a known callee applied to fewer slots than it
 * declares is a `Partial`, and at full arity the application *is* a call statement, in the block
 * that reads it — a saturated apply becomes a statement of its own and may not be hoisted out of
 * the scope it was evaluated in.
 *
 * @param list<IR\Stmt> $items
 * @param array<string, int> $paramArities
 * @return list<IR\Stmt>
 */
function normalizeApplyItems(array $items, CallableTable $table, array $paramArities): array
{
    return fuseKnownApplyChains(
        \array_map(
            static fn (IR\Stmt $item): IR\Stmt => normalizeApplyStmt($item, $table, $paramArities),
            $items,
        ),
        $paramArities,
    );
}

/**
 * One application of a known-arity value, not one per argument.
 *
 * `apply2 f x y = f x y` with `f :: Int -> Int -> Int` lowers to two statements, the second applying the
 * temp the first defined. While the first link is *under*-applied the two are the same application: an
 * under-applied apply builds a partial value and runs no user code, so merging it with the adjacent
 * application keeps every argument's evaluation in the order it had — the producer's arguments, then the
 * consumer's — and runs the function at the same point.
 *
 * Nothing else is merged, and each refusal is a legality rule rather than a budget: an over-applied link
 * runs the function between the two argument lists, so merging would move that call past the consumer's
 * arguments; a temp with another reader is a value in its own right; a callee whose arity the pass does
 * not have is unknown; and a consumer that is not the very next statement would be reordered past
 * whatever sits between them.
 *
 * @param list<IR\Stmt> $items
 * @param array<string, int> $paramArities the arity each parameter's declared type gives its value
 * @return list<IR\Stmt>
 */
function fuseKnownApplyChains(array $items, array $paramArities): array
{
    $uses = tempUseCountsInItems($items);
    $out = [];
    foreach ($items as $item) {
        $last = \count($out) - 1;
        $previous = $last >= 0 ? $out[$last] : null;
        $declared = $previous instanceof IR\CallValue && $previous->callee instanceof IR\Local
            ? ($paramArities[$previous->callee->name] ?? null)
            : null;
        if ($declared !== null
            && $item instanceof IR\CallValue
            && $item->callee instanceof IR\Temp
            && $item->callee->id === $previous->dest
            && ($uses[$previous->dest] ?? 0) === 1
            && \count($previous->args) < $declared
            && \count($previous->args) + \count($item->args) <= $declared
        ) {
            $out[$last] = new IR\CallValue(
                $previous->callee,
                [...$previous->args, ...$item->args],
                $item->dest,
                $item->srcLoc,
            );

            continue;
        }

        $out[] = $item;
    }

    return $out;
}

/**
 * The statement shapes: a known callee applied to fewer slots than it declares is a `Partial`, and
 * at full arity the application *is* a call statement in the scope that reads it.
 *
 * @param array<string, int> $paramArities
 */
function normalizeApplyStmt(IR\Stmt $stmt, CallableTable $table, array $paramArities): IR\Stmt
{
    if ($stmt instanceof IR\CallValue && $stmt->callee instanceof IR\FnRef) {
        $layout = publishedLayout($table, $stmt->callee->name);
        $declared = $layout !== null && ! $layout['sig']->kind->takesCaptures()
            ? $layout['sig']->runtimeArity()
            : null;
        if ($declared !== null && \count($stmt->args) <= $declared) {
            if (\count($stmt->args) === $declared) {
                return new IR\Call($stmt->callee->name, $stmt->args, $stmt->dest, $stmt->srcLoc);
            }

            return new IR\Assign(
                $stmt->dest,
                new IR\Partial($stmt->callee->name, $declared, $stmt->args),
            );
        }
    }

    $mapBlock = static fn (IR\Block $block): IR\Block => new IR\Block(
        normalizeApplyItems($block->items, $table, $paramArities),
    );

    if ($stmt instanceof IR\MatchStmt || $stmt instanceof IR\MatchReturn) {
        $arms = [];
        foreach ($stmt->arms as $arm) {
            $guards = [];
            foreach ($arm->guards as $guard) {
                $guards[] = new IR\Guard($mapBlock($guard->prep), $guard->cond);
            }
            $arms[] = new IR\MatchArm($arm->pattern, $mapBlock($arm->body), $guards);
        }

        return $stmt instanceof IR\MatchReturn
            ? new IR\MatchReturn($stmt->scrutinee, $arms, $stmt->exhaustive)
            : new IR\MatchStmt($stmt->scrutinee, $arms, $stmt->dest, $stmt->exhaustive);
    }

    return mapStmtNestedBlocks($stmt, $mapBlock);
}

/**
 * Absorb a returned partial's missing arguments into the function's declared
 * parameters, accounting for captures in its effective arity.
 *
 * `$table`, when supplied, is the authority on how many slots the returned partial still needs:
 * the callee's published `runtimeArity()`. A result that is still under-applied stays a `Partial`
 * at that arity instead of becoming a saturated `Call`, which is what used to hand the legalizer a
 * completed vector whose length also looked like a source call's.
 *
 * @param list<string> $captures
 */
function specializePartialReturnFunction(IR\FunctionDecl $function, array $captures = [], ?CallableTable $table = null): IR\FunctionDecl
{
    // Importers bind a top-level source declaration to the runtime arity
    // published from its source parameters. Absorbing a returned partial into
    // new parameters would change that arity behind their back, so only
    // compiler-generated callables may be specialized this way.
    if ($function->shape->kind === IR\FunctionKind::Source) {
        return $function;
    }

    $items = $function->body->items;
    if (\count($items) !== 1 || ! ($items[0] instanceof IR\Ret)) {
        return $function;
    }

    $partial = partialFromOperand($items[0]->value);
    if ($partial === null) {
        return $function;
    }

    $layout = $table === null ? null : publishedLayout($table, $partial->fn);
    $runtimeArity = $layout === null ? $partial->arity : $layout['sig']->runtimeArity();

    if ($layout !== null && \count($partial->args) <= \count($layout['captures'])) {
        return $function;
    }

    $missing = $runtimeArity - \count($partial->args);
    if ($missing <= 0) {
        return $function;
    }

    $existing = $function->params;
    if (\count($captures) + \count($existing) >= $missing) {
        return $function;
    }

    $newParams = [...$existing];
    $wanted = \count($existing) + $missing;
    while (\count($newParams) < $wanted) {
        $newParams[] = freshPartialParamName($newParams);
    }

    $callArgs = [
        ...$partial->args,
        ...\array_map(static fn (string $param): IR\Operand => new IR\Local($param), \array_slice($newParams, \count($existing))),
    ];

    $body = [];
    $nextTemp = maxTempInItems($items) + 1;
    if (\count($callArgs) < $runtimeArity) {
        $body[] = new IR\Assign($nextTemp, new IR\Partial($partial->fn, $runtimeArity, $callArgs));
        $value = new IR\Temp($nextTemp);
    } else {
        [$value] = scheduleCall($partial->fn, $callArgs, $body, $nextTemp);
    }
    $body[] = new IR\Ret($value);

    return $function->with([
        'params' => $newParams,
        'body' => new IR\Block($body),
    ]);
}

function partialFromOperand(IR\Operand $value): ?IR\Partial
{
    return $value instanceof IR\Partial ? $value : null;
}

/** @param list<string> $existing */
function freshPartialParamName(array $existing): string
{
    $used = \array_fill_keys($existing, true);
    $i = 1;
    while (isset($used["_p{$i}"])) {
        ++$i;
    }

    return "_p{$i}";
}

function moduleUsesPartialApply(IR\Module $module): bool
{
    $lambdaIndex = indexFunctions($module->functions);

    foreach ($module->functions as $function) {
        if (blockNeedsRuntimeApply($function->body, $lambdaIndex)) {
            return true;
        }
    }

    return false;
}

/** @param array<string, IR\FunctionDecl> $lambdaIndex */
function blockNeedsRuntimeApply(IR\Block $block, array $lambdaIndex): bool
{
    foreach ($block->items as $item) {
        if (stmtNeedsRuntimeApply($item, $lambdaIndex)) {
            return true;
        }
    }

    return false;
}

/**
 * Walked generically over {@see stmtDirectOperands} / {@see stmtNestedBlocks}:
 * a hand-written `match` kept missing node kinds (declared `default => false`),
 * so `tail_recall` — and every other statement added later — silently answered
 * "no runtime apply" and codegen emitted `__apply` without importing it.
 *
 * @param array<string, IR\FunctionDecl> $lambdaIndex
 */
function stmtNeedsRuntimeApply(IR\Stmt $stmt, array $lambdaIndex): bool
{
    if ($stmt instanceof IR\CallValue && calleeNeedsRuntimeApply($stmt->callee, $lambdaIndex)) {
        return true;
    }

    foreach (stmtDirectOperands($stmt) as $operand) {
        if (operandExprNeedsRuntimeApply($operand, $lambdaIndex)) {
            return true;
        }
    }

    return \array_any(
        stmtNestedBlocks($stmt),
        static fn (IR\Block $nested): bool => blockNeedsRuntimeApply($nested, $lambdaIndex),
    );
}

/** @param array<string, IR\FunctionDecl> $lambdaIndex */
function exprNeedsRuntimeApply(IR\Operand $expr, array $lambdaIndex): bool
{
    return match ($expr::class) {
        IR\Intrinsic::class => \array_any(
            $expr->args,
            static fn (IR\Operand $arg): bool => operandExprNeedsRuntimeApply($arg, $lambdaIndex),
        ),
        IR\ListLit::class => \array_any(
            $expr->elements,
            static fn (IR\Operand $arg): bool => operandExprNeedsRuntimeApply($arg, $lambdaIndex),
        ),
        IR\Partial::class => \array_any(
            $expr->args,
            static fn (IR\Operand $arg): bool => operandExprNeedsRuntimeApply($arg, $lambdaIndex),
        ),
        default => false,
    };
}

/** @param array<string, IR\FunctionDecl> $lambdaIndex */
function operandExprNeedsRuntimeApply(IR\Operand $operand, array $lambdaIndex): bool
{
    return match ($operand::class) {
        IR\Partial::class, IR\Intrinsic::class, IR\ListLit::class
            => exprNeedsRuntimeApply($operand, $lambdaIndex),
        default => false,
    };
}

/**
 * Whether applying this callee has to go through the runtime `__apply`.
 *
 * @param array<string, IR\FunctionDecl> $lambdaIndex
 */
function calleeNeedsRuntimeApply(IR\Operand $callee, array $lambdaIndex): bool
{
    return match ($callee::class) {
        IR\Partial::class => false,
        IR\FnRef::class => ! (isset($lambdaIndex[$callee->name])
            && isSimpleLambda($lambdaIndex[$callee->name])),
        IR\Local::class, IR\Temp::class => true,
        IR\DictMethod::class => true,
        IR\Intrinsic::class, IR\ForeignCall::class => true,
        default => false,
    };
}

/** A callee that is itself a `Partial` is the application's own function value. */
function resolveCallValueCalleeExpr(IR\Operand $callee): ?IR\Operand
{
    return $callee instanceof IR\Partial ? $callee : null;
}
