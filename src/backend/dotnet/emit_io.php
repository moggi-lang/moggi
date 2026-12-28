<?php declare(strict_types=1);

namespace Moggi\Backend\DotNet\Codegen;


use Moggi\Debug\SourceMapBuilder;
use Moggi\IR;
use function Moggi\Backend\Meta\lambdaCaptureNamesInBlock;
use function Moggi\IR\Visit\boundLocalsInBlock;
use function Moggi\IR\Visit\collectLocalsInBlock;
use function Moggi\IR\Visit\collectLocalsInOperand;
use function Moggi\IR\Visit\stmtNestedBlocks;
use function Moggi\IR\Visit\walkBlock;
use function Moggi\IR\Visit\walkOperand;

/**
 * @param array<string, int> $functionArity
 * @param array<string, string> $externalFns
 * @param array<string, array{captures: list<string>, params: list<string>}> $lambdaMeta
 */
function emitPendingIoThunkMethods(
    ClassIlBuilder $b,
    string $owner,
    array $functionArity,
    array $externalFns,
    array $lambdaMeta,
    IoThunkRegistry $ioThunkRegistry,
    array $newtypeConstructors = [],
    array $localCallables = [],
    ?SourceMapBuilder $sourceMap = null,
): void {
    while (($pending = $ioThunkRegistry->pending()) !== []) {
        $ioThunkRegistry->markEmitted();
        foreach ($pending as $spec) {
            $params = $spec['captures'];
            $arity = \count($params);
            $name = $spec['name'];
            $body = $spec['body'];
            $result = $spec['result'];

            $m = new MethodIl();
            $env = new EmitEnv($m, $owner, $functionArity, $externalFns, $lambdaMeta, $ioThunkRegistry, $newtypeConstructors, $sourceMap, $localCallables);
            foreach ($params as $i => $p) {
                $env->locals[$p] = 'arg:' . $i;
            }
            emitBlock($env, $body);
            emitOperand($env, $result);
            $m->emit('ret');

            $b->addMethod($m->render($name, \array_fill(0, $arity, 'object'), 'object', false, $sourceMap, $owner));
        }
    }
}

function emitIoCall(EmitEnv $env, IR\IoCall $stmt): void
{
    $op = $stmt->op;

    if ($op instanceof IR\IoIntrinsic) {
        emitIntrinsic($env, new IR\Intrinsic($op->name, $stmt->args));
        if ($stmt->dest !== null) {
            $env->m->store($env->localSlot('t' . $stmt->dest));
        } else {
            $env->m->emit('pop');
        }

        return;
    }

    if ($op instanceof IR\IoForeign && \is_string($op->runtime) && \str_starts_with($op->runtime, 'foreign:')) {
        $foreign = $op->call;
        $call = new IR\ForeignCall(
            $foreign->backend,
            $foreign->kind,
            $foreign->path,
            $foreign->dispatch,
            $stmt->args,
            $foreign->classPath,
            $foreign->member,
            $foreign->ioWrap,
            $foreign->phpValueBox,
            $foreign->handleBox,
            $foreign->handleUnboxArgs,
            $foreign->nativeSig,
        );
        emitForeign($env, $call);
        if ($stmt->dest !== null) {
            $env->m->store($env->localSlot('t' . $stmt->dest));
        } else {
            $env->m->emit('pop');
        }

        return;
    }

    emitStaticCall($env, $stmt->callee, $stmt->args);
    if ($stmt->dest !== null) {
        $env->m->store($env->localSlot('t' . $stmt->dest));
    } else {
        $env->m->emit('pop');
    }
}

/**
 * Box a delayed IO action: body/result → IO(Fn). Registers a synthetic static
 * IO thunk on the owning type, closing over free locals as positional captures.
 */
function emitIoAssignAction(EmitEnv $env, IR\IoAssignAction $stmt): void
{
    $assigned = [];
    $collectAssigned = static function (IR\Block $block) use (&$assigned, &$collectAssigned): void {
        foreach ($block->items as $item) {
            if ($item instanceof IR\LetStmt) {
                $assigned[$item->name] = true;
            }
            $definedTemp = match ($item::class) {
                IR\Assign::class,
                IR\Call::class,
                IR\CallValue::class,
                IR\DictCall::class,
                IR\MatchStmt::class,
                IR\IoAssignAction::class => $item->dest,
                IR\IoRun::class, IR\IoCall::class,
                IR\IoThrow::class, IR\IoCatch::class, IR\IoFinally::class => $item->dest,
                default => null,
            };
            if ($definedTemp !== null) {
                $assigned['t' . $definedTemp] = true;
            }
            foreach (stmtNestedBlocks($item) as $nested) {
                $collectAssigned($nested);
            }
        }
    };
    $collectAssigned($stmt->body);
    // A match arm's pattern binders are locals of the body too. Once the optimizer folds
    // `let x = __fieldN(s)` into `arm Con x`, they are no longer `let` statements the walk
    // above sees, and counting them as captures would read an unbound name.
    $assigned += boundLocalsInBlock($stmt->body);

    $captures = [];
    foreach ([...collectLocalsInBlock($stmt->body), ...collectLocalsInOperand($stmt->result)] as $name) {
        if (! isset($assigned[$name])) {
            $captures[$name] = true;
        }
    }
    foreach (lambdaCaptureNamesInBlock($stmt->body, $env->lambdaMeta) as $capture) {
        if (! isset($assigned[$capture])) {
            $captures[$capture] = true;
        }
    }
    $temps = [];
    walkBlock(
        $stmt->body,
        static function (IR\Stmt $_stmt): void {
        },
        static function (IR\Operand $op) use (&$temps): void {
            if ($op instanceof IR\Temp) {
                $temps[$op->id] = true;
            }
        },
    );
    walkOperand($stmt->result, static function (IR\Operand $op) use (&$temps): void {
        if ($op instanceof IR\Temp) {
            $temps[$op->id] = true;
        }
    });
    foreach (\array_keys($temps) as $tempId) {
        $key = 't' . $tempId;
        if (! isset($assigned[$key])) {
            $captures[$key] = true;
        }
    }
    $captures = \array_keys($captures);

    $spec = $env->ioThunkRegistry?->register($captures, $stmt->body, $stmt->result)
        ?? throw new \RuntimeException('DotNet emit: missing IO thunk registry');

    if ($captures === []) {
        emitTopLevelFnValue($env, $spec['name'], 0);
    } else {
        $arity = \count($captures);
        $env->m->emit("ldc.i4 {$arity}");
        emitTopLevelFnValue($env, $spec['name'], $arity);
        $captureArgs = \array_map(
            static fn (string $capture): IR\Operand => new IR\Local($capture),
            $captures,
        );
        pushObjectArray($env, $captureArgs);
        $env->m->emit('newobj instance void Moggi.Rt.Partial::.ctor(int32, class Moggi.Rt.Fn, object[])');
    }
    $actionSlot = $env->freshLocal();
    $env->m->store($actionSlot);
    $env->m->load($actionSlot);
    $env->m->emit('newobj instance void Moggi.Rt.IO::.ctor(object)');
    $env->m->store($env->localSlot('t' . $stmt->dest));
}

function emitIntrinsicState(EmitEnv $env, IR\Intrinsic $op): bool
{
    $args = $op->args;
    switch ($op->name) {
        case 'ioPure#':
        case 'ioBind#':
            throw new \RuntimeException(
                "intrinsic `{$op->name}` must be erased by strict IO normalization before DotNet emit",
            );
        case 'forkIO#':
            emitOperand($env, $args[0]);
            $env->m->emit('call int64 Moggi.Rt.Concurrent::Fork(object)');
            $env->m->emit('box int64');

            return true;
        case 'threadDelay#':
            emitOperand($env, $args[0]);
            unboxInt($env);
            $env->m->emit('call void Moggi.Rt.Concurrent::ThreadDelay(int64)');
            $env->m->emit('ldnull');

            return true;
        case 'yield#':
            $env->m->emit('call void Moggi.Rt.Concurrent::Yield()');
            $env->m->emit('ldnull');

            return true;
        case 'newMVar#':
            emitOperand($env, $args[0]);
            $env->m->emit('call class Moggi.Rt.MVar Moggi.Rt.MVar::New(object)');

            return true;
        case 'newEmptyMVar#':
            $env->m->emit('call class Moggi.Rt.MVar Moggi.Rt.MVar::Empty()');

            return true;
        case 'takeMVar#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.MVar');
            $env->m->emit('call object Moggi.Rt.MVar::Take(class Moggi.Rt.MVar)');

            return true;
        case 'tryTakeMVar#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.MVar');
            $env->m->emit('call object Moggi.Rt.MVar::TryTake(class Moggi.Rt.MVar)');

            return true;
        case 'putMVar#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.MVar');
            emitOperand($env, $args[1]);
            $env->m->emit('call void Moggi.Rt.MVar::Put(class Moggi.Rt.MVar, object)');
            $env->m->emit('ldnull');

            return true;
        case 'tryPutMVar#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.MVar');
            emitOperand($env, $args[1]);
            $env->m->emit('call bool Moggi.Rt.MVar::TryPut(class Moggi.Rt.MVar, object)');
            $env->m->emit('box bool');

            return true;
        case 'readMVar#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.MVar');
            $env->m->emit('call object Moggi.Rt.MVar::Read(class Moggi.Rt.MVar)');

            return true;
        case 'isEmptyMVar#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.MVar');
            $env->m->emit('call bool Moggi.Rt.MVar::IsEmpty(class Moggi.Rt.MVar)');
            $env->m->emit('box bool');

            return true;
        case 'tryReadMVar#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.MVar');
            $env->m->emit('call object Moggi.Rt.MVar::TryRead(class Moggi.Rt.MVar)');

            return true;
        case 'sameMVar#':
            emitOperand($env, $args[0]);
            emitOperand($env, $args[1]);
            $env->m->emit('call bool [System.Runtime]System.Object::Equals(object, object)');
            $env->m->emit('box bool');

            return true;
        case 'myThreadId#':
            $env->m->emit('call class [System.Private.CoreLib]System.Threading.Thread [System.Private.CoreLib]System.Threading.Thread::get_CurrentThread()');
            $env->m->emit('callvirt instance int32 [System.Private.CoreLib]System.Threading.Thread::get_ManagedThreadId()');
            $env->m->emit('conv.i8');
            $env->m->emit('box int64');

            return true;
        case 'stmEnter#':
            $env->m->emit('call int32 Moggi.Rt.Stm::Enter()');
            $env->m->emit('conv.i8');
            $env->m->emit('box int64');

            return true;
        case 'stmLeave#':
            $env->m->emit('call void Moggi.Rt.Stm::Leave()');
            $env->m->emit('ldnull');

            return true;
        case 'stmLock#':
            $env->m->emit('call void Moggi.Rt.Stm::Lock()');
            $env->m->emit('ldnull');

            return true;
        case 'stmUnlock#':
            $env->m->emit('call void Moggi.Rt.Stm::Unlock()');
            $env->m->emit('ldnull');

            return true;
        case 'threadBind#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.MVar');
            $env->m->emit('call void Moggi.Rt.Stm::Bind(object)');
            $env->m->emit('ldnull');

            return true;
        case 'threadSignal#':
            emitOperand($env, $args[0]);
            unboxInt($env);
            emitOperand($env, $args[1]);
            $env->m->emit('call void Moggi.Rt.Stm::Signal(int64, object)');
            $env->m->emit('ldnull');

            return true;
        case 'stPure#':
            emitOperand($env, $args[0]);
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StPure(object)');

            return true;
        case 'stBind#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ST');
            emitOperand($env, $args[1]);
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StBind(class Moggi.Rt.ST, object)');

            return true;
        case 'runST#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ST');
            $env->m->emit('call object Moggi.Rt.RT::StRun(class Moggi.Rt.ST)');

            return true;
        case 'stToIO#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ST');
            $env->m->emit('call class Moggi.Rt.IO Moggi.Rt.RT::StToIO(class Moggi.Rt.ST)');

            return true;
        case 'newSTRef#':
            emitOperand($env, $args[0]);
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StNewRef(object)');

            return true;
        case 'readSTRef#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.STRef');
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StReadRef(class Moggi.Rt.STRef)');

            return true;
        case 'writeSTRef#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.STRef');
            emitOperand($env, $args[1]);
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StWriteRef(class Moggi.Rt.STRef, object)');

            return true;
        case 'newIORef#':
            emitOperand($env, $args[0]);
            $env->m->emit('call class Moggi.Rt.IORef Moggi.Rt.RT::IoNewRef(object)');

            return true;
        case 'readIORef#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.IORef');
            $env->m->emit('call object Moggi.Rt.RT::IoReadRef(class Moggi.Rt.IORef)');

            return true;
        case 'writeIORef#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.IORef');
            emitOperand($env, $args[1]);
            $env->m->emit('call object Moggi.Rt.RT::IoWriteRef(class Moggi.Rt.IORef, object)');

            return true;
        case 'platformProgArgv#':
            $env->m->emit('call class Moggi.Rt.MList Moggi.Rt.Platform::ProgArgv()');

            return true;
        case 'platformSetProgArgv#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.MList');
            $env->m->emit('call void Moggi.Rt.Platform::SetProgArgv(class Moggi.Rt.MList)');
            $env->m->emit('ldnull');

            return true;
        case 'platformEnvEntries#':
            $env->m->emit('call class Moggi.Rt.MList Moggi.Rt.Platform::EnvEntries()');

            return true;
        case 'platformEnvOverrides#':
            $env->m->emit('call class Moggi.Rt.MList Moggi.Rt.Platform::EnvOverrides()');

            return true;
        case 'platformSetenv#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass string');
            emitOperand($env, $args[1]);
            $env->m->emit('castclass string');
            $env->m->emit('call void Moggi.Rt.Platform::Setenv(string, string)');
            $env->m->emit('ldnull');

            return true;
        case 'platformUnsetenv#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass string');
            $env->m->emit('call void Moggi.Rt.Platform::Unsetenv(string)');
            $env->m->emit('ldnull');

            return true;
        case 'platformExecutablePath#':
            $env->m->emit('call string Moggi.Rt.Platform::ExecutablePath()');

            return true;
        case 'performGC#':
            $env->m->emit('call object Moggi.Rt.Platform::PerformGC()');

            return true;
        case 'performMajorGC#':
            $env->m->emit('call object Moggi.Rt.Platform::PerformMajorGC()');

            return true;
        case 'makeStableName#':
            emitOperand($env, $args[0]);
            $env->m->emit('call class Moggi.Rt.StableName Moggi.Rt.Platform::MakeStableName(object)');

            return true;
        case 'hashStableName#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.StableName');
            $env->m->emit('call int64 Moggi.Rt.Platform::HashStableName(class Moggi.Rt.StableName)');
            $env->m->emit('box int64');

            return true;
        case 'eqStableName#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.StableName');
            emitOperand($env, $args[1]);
            $env->m->emit('castclass Moggi.Rt.StableName');
            $env->m->emit('call bool Moggi.Rt.Platform::EqStableName(class Moggi.Rt.StableName, class Moggi.Rt.StableName)');
            $env->m->emit('box bool');

            return true;
        case 'mkWeak#':
        case 'mkWeakPair#':
            emitOperand($env, $args[0]);
            emitOperand($env, $args[1]);
            emitOperand($env, $args[2]);
            $env->m->emit($op->name === 'mkWeakPair#' ? 'ldc.i4.1' : 'ldc.i4.0');
            $env->m->emit('call class Moggi.Rt.Weak Moggi.Rt.Platform::MkWeak(object, object, object, bool)');

            return true;
        case 'deRefWeak#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.Weak');
            $env->m->emit('call object Moggi.Rt.Platform::DeRefWeak(class Moggi.Rt.Weak)');

            return true;
        case 'finalizeWeak#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.Weak');
            $env->m->emit('call object Moggi.Rt.Platform::FinalizeWeak(class Moggi.Rt.Weak)');

            return true;
        case 'unsafePerformIO#':
            emitOperand($env, $args[0]);
            $env->m->emit('call object Moggi.Rt.RT::IoRun(object)');

            return true;
        case 'arrayNew#':
            emitOperand($env, $args[0]);
            emitOperand($env, $args[1]);
            $env->m->emit('call class Moggi.Rt.ArrArray Moggi.Rt.RT::ArrayNew(object, object)');

            return true;
        case 'arraySize#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrArray');
            $env->m->emit('call object Moggi.Rt.RT::ArraySize(class Moggi.Rt.ArrArray)');

            return true;
        case 'arrayBounds#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrArray');
            $env->m->emit('call object Moggi.Rt.RT::ArrayBounds(class Moggi.Rt.ArrArray)');

            return true;
        case 'arrayRead#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrArray');
            emitOperand($env, $args[1]);
            $env->m->emit('call object Moggi.Rt.RT::ArrayRead(class Moggi.Rt.ArrArray, object)');

            return true;
        case 'newSTArray#':
            emitOperand($env, $args[0]);
            emitOperand($env, $args[1]);
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StNewArray(object, object)');

            return true;
        case 'readSTArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrSTArray');
            emitOperand($env, $args[1]);
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StReadArray(class Moggi.Rt.ArrSTArray, object)');

            return true;
        case 'writeSTArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrSTArray');
            emitOperand($env, $args[1]);
            emitOperand($env, $args[2]);
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StWriteArray(class Moggi.Rt.ArrSTArray, object, object)');

            return true;
        case 'sizeSTArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrSTArray');
            $env->m->emit('call object Moggi.Rt.RT::StSizeArray(class Moggi.Rt.ArrSTArray)');

            return true;
        case 'boundsSTArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrSTArray');
            $env->m->emit('call object Moggi.Rt.RT::StBoundsArray(class Moggi.Rt.ArrSTArray)');

            return true;
        case 'sameSTArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrSTArray');
            emitOperand($env, $args[1]);
            $env->m->emit('castclass Moggi.Rt.ArrSTArray');
            $env->m->emit('ceq');
            $env->m->emit('box bool');

            return true;
        case 'freezeSTArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrSTArray');
            $env->m->emit('ldc.i4.1');
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StFreezeArray(class Moggi.Rt.ArrSTArray, bool)');

            return true;
        case 'thawArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrArray');
            $env->m->emit('ldc.i4.1');
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StThawArray(class Moggi.Rt.ArrArray, bool)');

            return true;
        case 'unsafeFreezeSTArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrSTArray');
            $env->m->emit('ldc.i4.0');
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StFreezeArray(class Moggi.Rt.ArrSTArray, bool)');

            return true;
        case 'unsafeThawArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrArray');
            $env->m->emit('ldc.i4.0');
            $env->m->emit('call class Moggi.Rt.ST Moggi.Rt.RT::StThawArray(class Moggi.Rt.ArrArray, bool)');

            return true;
        case 'newIOArray#':
            emitOperand($env, $args[0]);
            emitOperand($env, $args[1]);
            $env->m->emit('call class Moggi.Rt.ArrIOArray Moggi.Rt.RT::IoNewArray(object, object)');

            return true;
        case 'readIOArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrIOArray');
            emitOperand($env, $args[1]);
            $env->m->emit('call object Moggi.Rt.RT::IoReadArray(class Moggi.Rt.ArrIOArray, object)');

            return true;
        case 'writeIOArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrIOArray');
            emitOperand($env, $args[1]);
            emitOperand($env, $args[2]);
            $env->m->emit('call object Moggi.Rt.RT::IoWriteArray(class Moggi.Rt.ArrIOArray, object, object)');

            return true;
        case 'sizeIOArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrIOArray');
            $env->m->emit('call object Moggi.Rt.RT::IoSizeArray(class Moggi.Rt.ArrIOArray)');

            return true;
        case 'boundsIOArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrIOArray');
            $env->m->emit('call object Moggi.Rt.RT::IoBoundsArray(class Moggi.Rt.ArrIOArray)');

            return true;
        case 'sameIOArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrIOArray');
            emitOperand($env, $args[1]);
            $env->m->emit('castclass Moggi.Rt.ArrIOArray');
            $env->m->emit('ceq');
            $env->m->emit('box bool');

            return true;
        case 'freezeIOArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrIOArray');
            $env->m->emit('ldc.i4.1');
            $env->m->emit('call class Moggi.Rt.ArrArray Moggi.Rt.RT::IoFreezeArray(class Moggi.Rt.ArrIOArray, bool)');

            return true;
        case 'thawIOArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrArray');
            $env->m->emit('ldc.i4.1');
            $env->m->emit('call class Moggi.Rt.ArrIOArray Moggi.Rt.RT::IoThawArray(class Moggi.Rt.ArrArray, bool)');

            return true;
        case 'unsafeFreezeIOArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrIOArray');
            $env->m->emit('ldc.i4.0');
            $env->m->emit('call class Moggi.Rt.ArrArray Moggi.Rt.RT::IoFreezeArray(class Moggi.Rt.ArrIOArray, bool)');

            return true;
        case 'unsafeThawIOArray#':
            emitOperand($env, $args[0]);
            $env->m->emit('castclass Moggi.Rt.ArrArray');
            $env->m->emit('ldc.i4.0');
            $env->m->emit('call class Moggi.Rt.ArrIOArray Moggi.Rt.RT::IoThawArray(class Moggi.Rt.ArrArray, bool)');

            return true;
    }

    return false;
}
