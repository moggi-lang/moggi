<?php declare(strict_types=1);

namespace Moggi\Backend\Jvm;

/**
 * JVM language runtime ABI — FROZEN for the first execution slice.
 *
 * Do not expand facades / JDK surface until Closure, Partial, Dict, IO, and
 * Main entry can run `putStrLn (show (twice 21))` end-to-end.
 *
 * ── Representations (locked) ──────────────────────────────────────────
 *
 * Closure (Fn)
 *   Interface moggi.rt.Fn { Object invoke(Object[] args); }
 *   Top-level functions are static methods; as values they are compiler-owned
 *   TopLevelFn wrappers around those static methods.
 *
 * Partial application
 *   Class moggi.rt.Partial { int arity; Fn target; Object[] args; }
 *   RT.apply(callee, arg) saturates or extends Partial.
 *
 * ADT
 *   Class moggi.rt.Con { String tag; Object[] fields; }
 *   Constructors emit static factory methods returning Con.
 *
 * List
 *   null                    = Nil
 *   moggi.rt.MList(head,t)  = Cons  (tail is MList|null)
 *
 * Dictionary (typeclass evidence)
 *   Class moggi.rt.Dict { Object[] methods; }
 *   Resolved evidence is a static method returning Dict; arity is the instance
 *   context count (`Num a => Monoid (Sum a)` → one dict parameter). Constrained
 *   evidence closes context into method Partials.
 *
 * IO
 *   Class moggi.rt.IO { Object action; }
 *   RT.ioRun(IO) executes; Main entry runs IO mains via ioRun.
 *   RT.ioCatch / ioFinally / throwSomeException back IoCatch/IoFinally/IoThrow.
 *
 * Exceptions (SomeException#)
 *   Object[] { "__se", stableTag, payload, display } plus optional
 *   origin/context/show/type/contextDisplay/backtraceDesired at 4..9 — mirrors
 *   PHP's ten-slot wrapper.
 *   moggi.rt.MoggiException extends RuntimeException with:
 *     someException: Object[], throwSite: Object[]|null
 *   throwSite Object[] = {Integer siteId, String symbolId, String displayPath,
 *     Integer line, Integer col} — mirrors PHP Moggi\throwSite().
 *   Payload for ADTs is moggi.rt.Con (same as ordinary algebraic data).
 *   RT.formatExceptionReport / reportUncaught mirror PHP stderr reports
 *   (throwSite only — no runtime call-frame stacking).
 *
 * Scalars / Unit
 *   Int/Char → java.lang.Long (signed 64-bit).
 *              Bounded Int extremes remain i32-range (stdlib Data.Int).
 *   Integer# → java.math.BigInteger (arbitrary precision)
 *   Double    → java.lang.Double
 *   Bool     → java.lang.Boolean
 *   String   → java.lang.String
 *   Unit     → null (prefer null; Unit.INSTANCE is unused legacy)
 *
 * Main entry (JVM bridge on the entry module class)
 *   Moggi programs expose exactly: main :: IO ()
 *   public static void main(String[] args)
 *   - calls Moggi main ()Ljava/lang/Object;  (must be IO)
 *   - RT.ioRun(io); discard Unit
 *
 * Platform helpers back platform_* intrinsics (not foreign-importable).
 * Scalar arithmetic is IR intrinsics → bytecode
 * (box/unbox via Long/Double valueOf/longValue, not RT trampolines).
 *
 * JVM target policy:
 * - Target / minimum runtime: Java 21 LTS
 * - Preview features: never
 * - Bytecode: verified class files, major version 65
 * - Conservative emit only (ordinary classes/static methods/interfaces/invoke*)
 * - JVM-specific optimizations optional later; must not change language semantics
 */

use Moggi\Backend\Jvm\Classfile\ClassBuilder;
use Moggi\Backend\Jvm\Classfile\CodeBuilder;
use Moggi\Backend\Jvm\Classfile\ConstantPool;

require_once __DIR__ . '/classfile.php';

/** @return array<string, string> internalName => classfile bytes */
function languageRuntime(): array
{
    require_once __DIR__ . '/../managed/abi_facts.php';

    static $cached = null;
    if (\is_array($cached)) {
        return $cached;
    }

    $cached = [
        'moggi/rt/Fn' => buildFnInterface(),
        'moggi/rt/Partial' => buildPartialClass(),
        'moggi/rt/MList' => buildMListClass(),
        'moggi/rt/Con' => buildConClass(),
        'moggi/rt/IO' => buildIOClass(),
        'moggi/rt/ST' => buildSTClass(),
        'moggi/rt/STRef' => buildSTRefClass(),
        'moggi/rt/IORef' => buildIORefClass(),
        'moggi/rt/MVar' => buildMVarClass(),
        'moggi/rt/StmLock' => buildStmLockClass(),
        'moggi/rt/ForkTask' => buildForkTaskClass(),
        'moggi/rt/StableName' => buildStableNameClass(),
        'moggi/rt/Weak' => buildWeakClass(),
        'moggi/rt/ArrHole' => buildArrHoleClass(),
        'moggi/rt/ArrArray' => buildArrArrayClass(),
        'moggi/rt/ArrSTArray' => buildArrSTArrayClass(),
        'moggi/rt/ArrIOArray' => buildArrIOArrayClass(),
        'moggi/rt/NewSTArrayFn' => buildNewSTArrayFnClass(),
        'moggi/rt/ReadSTArrayFn' => buildReadSTArrayFnClass(),
        'moggi/rt/WriteSTArrayFn' => buildWriteSTArrayFnClass(),
        'moggi/rt/FreezeSTArrayFn' => buildFreezeSTArrayFnClass(),
        'moggi/rt/ThawArrayFn' => buildThawArrayFnClass(),
        'moggi/rt/StBindFn' => buildStBindFnClass(),
        'moggi/rt/NewRefFn' => buildNewRefFnClass(),
        'moggi/rt/ReadRefFn' => buildReadRefFnClass(),
        'moggi/rt/WriteRefFn' => buildWriteRefFnClass(),
        'moggi/rt/Dict' => buildDictClass(),
        'moggi/rt/MoggiException' => buildMoggiExceptionClass(),
        'moggi/rt/RT' => buildRTClass(),
        'moggi/rt/ConstFn' => buildConstFnClass(),
        'moggi/rt/Rec' => buildRecClass(),
        'moggi/rt/MFixCell' => buildMFixCellClass(),
        'moggi/rt/MFixPublish' => buildMFixPublishClass(),
        'moggi/rt/TopLevelFn' => buildTopLevelFnClass(),
        'moggi/rt/StaticFn' => buildStaticFnClass(),
        'moggi/rt/Word64' => buildWord64Class(),
        'moggi/rt/Platform' => buildPlatformClass(),
    ];

    $missing = \Moggi\Backend\Managed\missingJvmProtocol($cached);
    if ($missing !== []) {
        throw new \RuntimeException('the JVM runtime does not implement: ' . \implode(', ', $missing));
    }

    return $cached;
}

/**
 * @return array<string, string>
 */
function platformRuntime(): array
{
    return [];
}

function buildFnInterface(): string
{
    $cp = new ConstantPool();
    $thisC = $cp->class_('moggi/rt/Fn');
    $obj = $cp->class_('java/lang/Object');
    $mn = $cp->utf8('invoke');
    $md = $cp->utf8('([Ljava/lang/Object;)Ljava/lang/Object;');
    $method = \pack('n', 0x0401) . \pack('n', $mn) . \pack('n', $md) . \pack('n', 0);

    return \pack('N', 0xCAFEBABE) . \pack('n', 0) . \pack('n', 65) . $cp->write()
        . \pack('n', 0x0601) . \pack('n', $thisC) . \pack('n', $obj)
        . \pack('n', 0) . \pack('n', 0) . \pack('n', 1) . $method . \pack('n', 0);
}

function buildPartialClass(): string
{
    $b = new ClassBuilder('moggi/rt/Partial');
    $b->addField('arity', 'I', 0x0011);
    $b->addField('target', 'Lmoggi/rt/Fn;', 0x0011);
    $b->addField('args', '[Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(ILmoggi/rt/Fn;[Ljava/lang/Object;)V',
        0x0001,
        4,
        ['moggi/rt/Partial', 'int', 'moggi/rt/Fn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->iload(1);
            $c->putfield($cp->fieldRef('moggi/rt/Partial', 'arity', 'I'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/Partial', 'target', 'Lmoggi/rt/Fn;'));
            $c->aload(0);
            $c->aload(3);
            $c->putfield($cp->fieldRef('moggi/rt/Partial', 'args', '[Ljava/lang/Object;'));
            $c->return_();
        }
    );

    return $b->toBytes();
}

function buildMListClass(): string
{
    $b = new ClassBuilder('moggi/rt/MList');
    $b->addField('head', 'Ljava/lang/Object;', 0x0011);
    $b->addField('tail', 'Lmoggi/rt/MList;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;Lmoggi/rt/MList;)V',
        0x0001,
        3,
        ['moggi/rt/MList', 'java/lang/Object', 'moggi/rt/MList'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/MList', 'head', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/MList', 'tail', 'Lmoggi/rt/MList;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'equals',
        '(Ljava/lang/Object;)Z',
        0x0001,
        2,
        ['moggi/rt/MList', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(1);
            $c->instanceof_($cp->class_('moggi/rt/MList'));
            $c->ifne('compare');
            $c->iconst(0);
            $c->ireturn();

            $c->label('compare');
            $c->noteFrame(['moggi/rt/MList', 'java/lang/Object']);
            $c->aload(0);
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'listEq', '(Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Boolean;'), 2, true);
            $c->invokevirtual($cp->methodRef('java/lang/Boolean', 'booleanValue', '()Z'), 0, true);
            $c->ireturn();
        }
    );

    return $b->toBytes();
}

function buildConClass(): string
{
    $b = new ClassBuilder('moggi/rt/Con');
    $b->addField('tag', 'Ljava/lang/String;', 0x0011);
    $b->addField('fields', '[Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/String;[Ljava/lang/Object;)V',
        0x0001,
        3,
        ['moggi/rt/Con', 'java/lang/String', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'equals',
        '(Ljava/lang/Object;)Z',
        0x0001,
        2,
        ['moggi/rt/Con', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'valueEq', '(Ljava/lang/Object;Ljava/lang/Object;)Z'), 2, true);
            $c->ireturn();
        }
    );

    return $b->toBytes();
}

function buildIOClass(): string
{
    $b = new ClassBuilder('moggi/rt/IO');
    $b->addField('action', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/IO', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/IO', 'action', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    return $b->toBytes();
}

/**
 * An ST action: the same thunk-wrapper shape as `moggi/rt/IO` under a
 * distinct class, so the two media never mix. Building one is pure; each
 * run (`RT.stRun`) performs allocation and cell effects in bind order.
 */
function buildSTClass(): string
{
    $b = new ClassBuilder('moggi/rt/ST');
    $b->addField('action', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/ST', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/ST', 'action', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    return $b->toBytes();
}

/** A mutable cell in one state thread. The field is deliberately mutable. */
function buildSTRefClass(): string
{
    $b = new ClassBuilder('moggi/rt/STRef');
    $b->addField('v', 'Ljava/lang/Object;', 0x0001);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/STRef', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/STRef', 'v', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    return $b->toBytes();
}

/** Thunk for `stBind#`: run `m`, feed the value through `k`, run the result. */
function buildStBindFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/StBindFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('m', 'Lmoggi/rt/ST;', 0x0011);
    $b->addField('k', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Lmoggi/rt/ST;Ljava/lang/Object;)V',
        0x0001,
        3,
        ['moggi/rt/StBindFn', 'moggi/rt/ST', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/StBindFn', 'm', 'Lmoggi/rt/ST;'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/StBindFn', 'k', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        3,
        ['moggi/rt/StBindFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/StBindFn', 'm', 'Lmoggi/rt/ST;'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'stRun', '(Lmoggi/rt/ST;)Ljava/lang/Object;'), 1, true);
            $c->astore(2);
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(2);
            $c->aastore();
            $c->astore(2);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/StBindFn', 'k', 'Ljava/lang/Object;'));
            $c->aload(2);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->checkcast($cp->class_('moggi/rt/ST'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'stRun', '(Lmoggi/rt/ST;)Ljava/lang/Object;'), 1, true);
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Thunk for `newSTRef#`: allocate the cell when run. */
function buildNewRefFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/NewRefFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('x', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/NewRefFn', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/NewRefFn', 'x', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/NewRefFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/STRef'));
            $c->dup();
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/NewRefFn', 'x', 'Ljava/lang/Object;'));
            $c->invokespecial($cp->methodRef('moggi/rt/STRef', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Thunk for `readSTRef#`: read the cell when run. */
function buildReadRefFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/ReadRefFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('r', 'Lmoggi/rt/STRef;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Lmoggi/rt/STRef;)V',
        0x0001,
        2,
        ['moggi/rt/ReadRefFn', 'moggi/rt/STRef'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/ReadRefFn', 'r', 'Lmoggi/rt/STRef;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/ReadRefFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ReadRefFn', 'r', 'Lmoggi/rt/STRef;'));
            $c->getfield($cp->fieldRef('moggi/rt/STRef', 'v', 'Ljava/lang/Object;'));
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Thunk for `writeSTRef#`: replace the cell value when run, answering null (Unit). */
function buildWriteRefFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/WriteRefFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('r', 'Lmoggi/rt/STRef;', 0x0011);
    $b->addField('x', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Lmoggi/rt/STRef;Ljava/lang/Object;)V',
        0x0001,
        3,
        ['moggi/rt/WriteRefFn', 'moggi/rt/STRef', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/WriteRefFn', 'r', 'Lmoggi/rt/STRef;'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/WriteRefFn', 'x', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/WriteRefFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/WriteRefFn', 'r', 'Lmoggi/rt/STRef;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/WriteRefFn', 'x', 'Ljava/lang/Object;'));
            $c->putfield($cp->fieldRef('moggi/rt/STRef', 'v', 'Ljava/lang/Object;'));
            $c->aconst_null();
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/**
 * Marker for an array slot no value was ever written to. Every fresh slot
 * gets its own instance and the test is `instanceof`, so no singleton or
 * static initializer is needed; a read that finds one raises instead of
 * leaking the marker.
 */
function buildArrHoleClass(): string
{
    $b = new ClassBuilder('moggi/rt/ArrHole');
    $b->addMethod(
        '<init>',
        '()V',
        0x0001,
        1,
        ['moggi/rt/ArrHole'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->return_();
        }
    );

    return $b->toBytes();
}

/**
 * One of the three array holders (immutable `ArrArray`, mutable `ArrSTArray`
 * and `ArrIOArray` share the shape: opaque bounds, element count, slots).
 * The holder reference is final; the slot contents are mutated in place for
 * the mutable holders and copied on a copying freeze/thaw.
 */
function buildArrHolderClass(string $internal): string
{
    $b = new ClassBuilder($internal);
    $b->addField('bounds', 'Ljava/lang/Object;', 0x0011);
    $b->addField('n', 'I', 0x0011);
    $b->addField('elems', '[Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;I[Ljava/lang/Object;)V',
        0x0001,
        4,
        [$internal, 'java/lang/Object', 'int', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($internal): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef($internal, 'bounds', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->iload(2);
            $c->putfield($cp->fieldRef($internal, 'n', 'I'));
            $c->aload(0);
            $c->aload(3);
            $c->putfield($cp->fieldRef($internal, 'elems', '[Ljava/lang/Object;'));
            $c->return_();
        }
    );

    return $b->toBytes();
}

function buildArrArrayClass(): string
{
    return buildArrHolderClass('moggi/rt/ArrArray');
}

function buildArrSTArrayClass(): string
{
    return buildArrHolderClass('moggi/rt/ArrSTArray');
}

function buildArrIOArrayClass(): string
{
    return buildArrHolderClass('moggi/rt/ArrIOArray');
}

/**
 * The mutable `IO` cell: one value, replaced in place by `writeIORef#`.
 *
 * The field is the state, exactly like `STRef`'s, and it is not final: every
 * write goes through the runtime's own helper, which lives in `RT` rather than
 * in the cell class, so the JVM has to allow a `putfield` from another class.
 * What differs from `STRef` is which medium may reach the cell, which the
 * checker enforces through the type, not the runtime.
 */
function buildStableNameClass(): string
{
    $b = new ClassBuilder('moggi/rt/StableName');
    $b->addField('id', 'J', 0x0011);

    $b->addMethod(
        '<init>',
        '(J)V',
        0x0001,
        3,
        ['moggi/rt/StableName', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->lload(1);
            $c->putfield($cp->fieldRef('moggi/rt/StableName', 'id', 'J'), 2);
            $c->return_();
        }
    );

    return $b->toBytes();
}

/**
 * The machine MVar: a value cell ordered by two semaphores rather than a monitor.
 *
 * `full` holds the permit that says a value is present, `empty` the permit that
 * says a writer may store one. Taking acquires `full` and releases `empty`;
 * putting the reverse. `reading` serializes the value copy with take and put,
 * but a reader does not consume `full` while copying: another reader must still
 * see the value, and `tryRead` must not mistake an active reader for an empty
 * MVar. A blocked reader releases `reading` and parks briefly instead of
 * waiting on `full`, because acquiring that permit just to wait would make a
 * concurrent `tryTake` see an empty MVar.
 */
function buildMVarClass(): string
{
    $sem = 'Ljava/util/concurrent/Semaphore;';
    $b = new ClassBuilder('moggi/rt/MVar');
    $b->addField('full', $sem, 0x0011);
    $b->addField('empty', $sem, 0x0011);
    $b->addField('reading', $sem, 0x0011);
    $b->addField('value', 'Ljava/lang/Object;', 0x0001);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;Z)V',
        0x0001,
        3,
        ['moggi/rt/MVar', 'java/lang/Object', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($sem): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->new_($cp->class_('java/util/concurrent/Semaphore'));
            $c->dup();
            $c->iload(2);
            $c->invokespecial(
                $cp->methodRef('java/util/concurrent/Semaphore', '<init>', '(I)V'),
                1,
                false,
            );
            $c->putfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->aload(0);
            $c->new_($cp->class_('java/util/concurrent/Semaphore'));
            $c->dup();
            $c->iconst(1);
            $c->iload(2);
            $c->isub();
            $c->invokespecial(
                $cp->methodRef('java/util/concurrent/Semaphore', '<init>', '(I)V'),
                1,
                false,
            );
            $c->putfield($cp->fieldRef('moggi/rt/MVar', 'empty', $sem));
            $c->aload(0);
            $c->new_($cp->class_('java/util/concurrent/Semaphore'));
            $c->dup();
            $c->iconst(1);
            $c->invokespecial(
                $cp->methodRef('java/util/concurrent/Semaphore', '<init>', '(I)V'),
                1,
                false,
            );
            $c->putfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/MVar', 'value', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'take',
        '()Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/MVar', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($sem): void {
            $c->aconst_null();
            $c->astore(1);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'acquire', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'acquire', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'value', 'Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(0);
            $c->aconst_null();
            $c->putfield($cp->fieldRef('moggi/rt/MVar', 'value', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'empty', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(1);
            $c->areturn();
        }
    );

    $b->addMethod(
        'put',
        '(Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/MVar', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($sem): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'empty', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'acquire', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'acquire', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/MVar', 'value', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->return_();
        }
    );

    $b->addMethod(
        'read',
        '()Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/MVar', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($sem): void {
            $c->aconst_null();
            $c->astore(1);
            $c->label('retry');
            $c->noteFrame(['moggi/rt/MVar', 'java/lang/Object']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'acquire', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'tryAcquire', '()Z'),
                0,
                true,
            );
            $c->ifeq('wait');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'value', 'Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(1);
            $c->areturn();
            $c->label('wait');
            $c->noteFrame(['moggi/rt/MVar', 'java/lang/Object']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->ldc2_w($cp->long(1000000));
            $c->invokestatic(
                $cp->methodRef('java/util/concurrent/locks/LockSupport', 'parkNanos', '(J)V'),
                2,
                false,
            );
            $c->goto_('retry');
        }
    );

    $b->addMethod(
        'tryTake',
        '()Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/MVar', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($sem): void {
            $c->aconst_null();
            $c->astore(1);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'tryAcquire', '()Z'),
                0,
                true,
            );
            $c->ifeq('nothing');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'acquire', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'value', 'Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(0);
            $c->aconst_null();
            $c->putfield($cp->fieldRef('moggi/rt/MVar', 'value', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'empty', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(1);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/Platform', 'memJust', '(Ljava/lang/Object;)Lmoggi/rt/Con;'),
                1,
                true,
            );
            $c->areturn();
            $c->label('nothing');
            $c->noteFrame(['moggi/rt/MVar', 'java/lang/Object']);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/Platform', 'memNothing', '()Lmoggi/rt/Con;'),
                0,
                true,
            );
            $c->areturn();
        }
    );

    $b->addMethod(
        'tryRead',
        '()Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/MVar', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($sem): void {
            $c->aconst_null();
            $c->astore(1);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'acquire', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'tryAcquire', '()Z'),
                0,
                true,
            );
            $c->ifeq('nothing');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'value', 'Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(1);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/Platform', 'memJust', '(Ljava/lang/Object;)Lmoggi/rt/Con;'),
                1,
                true,
            );
            $c->areturn();
            $c->label('nothing');
            $c->noteFrame(['moggi/rt/MVar', 'java/lang/Object']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->invokestatic(
                $cp->methodRef('moggi/rt/Platform', 'memNothing', '()Lmoggi/rt/Con;'),
                0,
                true,
            );
            $c->areturn();
        }
    );

    $b->addMethod(
        'tryPut',
        '(Ljava/lang/Object;)Z',
        0x0001,
        2,
        ['moggi/rt/MVar', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($sem): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'empty', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'tryAcquire', '()Z'),
                0,
                true,
            );
            $c->ifeq('full');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'acquire', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/MVar', 'value', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->iconst(1);
            $c->ireturn();
            $c->label('full');
            $c->noteFrame(['moggi/rt/MVar', 'java/lang/Object']);
            $c->iconst(0);
            $c->ireturn();
        }
    );

    $b->addMethod(
        'isEmpty',
        '()Z',
        0x0001,
        1,
        ['moggi/rt/MVar'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($sem): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'acquire', '()V'),
                0,
                false,
            );
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'full', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'availablePermits', '()I'),
                0,
                true,
            );
            $c->ifeq('empty');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->iconst(0);
            $c->ireturn();
            $c->label('empty');
            $c->noteFrame(['moggi/rt/MVar']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MVar', 'reading', $sem));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/Semaphore', 'release', '()V'),
                0,
                false,
            );
            $c->iconst(1);
            $c->ireturn();
        }
    );

    return $b->toBytes();
}

/**
 * The body a forked JVM thread runs: the Moggi action, with an uncaught
 * exception reported exactly as the entry point reports one — printed, not
 * followed by `System.exit`, because the process belongs to the other threads.
 */
function buildForkTaskClass(): string
{
    $b = new ClassBuilder('moggi/rt/ForkTask');
    $b->implement('java/lang/Runnable');
    $b->addField('action', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/ForkTask', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/ForkTask', 'action', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'run',
        '()V',
        0x0001,
        2,
        ['moggi/rt/ForkTask', 'java/lang/Throwable'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->label('try_start');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ForkTask', 'action', 'Ljava/lang/Object;'));
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'ioRun', '(Ljava/lang/Object;)Ljava/lang/Object;'),
                1,
                true,
            );
            $c->pop_();
            $c->return_();
            $c->label('try_end');
            $c->label('handler');
            $c->assumeStackDelta(1);
            $c->noteFrame(['moggi/rt/ForkTask', 'top'], ['java/lang/Throwable']);
            $c->astore(1);
            $c->getstatic($cp->fieldRef('java/lang/System', 'err', 'Ljava/io/PrintStream;'));
            $c->aload(1);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'formatExceptionReport', '(Ljava/lang/Throwable;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->invokevirtual(
                $cp->methodRef('java/io/PrintStream', 'print', '(Ljava/lang/String;)V'),
                1,
                false,
            );
            $c->return_();
            $c->exception('try_start', 'try_end', 'handler', $cp->class_('java/lang/Throwable'));
        }
    );

    return $b->toBytes();
}

/**
 * One weak pointer. The key lives only through a host `WeakReference`; the
 * value is strong, and `self`/`pair` say how to rebuild the dereference result
 * without retaining the key in the common `mkWeakPtr` and `mkWeakPair` shapes.
 * `next` threads the runtime registry that finalizer polling walks. `value`,
 * `finalizer`, `finalized` and `next` are mutable because `Platform` writes
 * them after construction: the JVM only lets a class write a final field it
 * declares.
 */
function buildWeakClass(): string
{
    $b = new ClassBuilder('moggi/rt/Weak');
    $b->addField('key', 'Ljava/lang/ref/WeakReference;', 0x0011);
    $b->addField('value', 'Ljava/lang/Object;', 0x0001);
    $b->addField('finalizer', 'Ljava/lang/Object;', 0x0001);
    $b->addField('self', 'Z', 0x0011);
    $b->addField('pair', 'Z', 0x0011);
    $b->addField('finalized', 'Z', 0x0001);
    $b->addField('next', 'Lmoggi/rt/Weak;', 0x0001);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/ref/WeakReference;Ljava/lang/Object;Ljava/lang/Object;ZZ)V',
        0x0001,
        6,
        ['moggi/rt/Weak', 'java/lang/ref/WeakReference', 'java/lang/Object', 'java/lang/Object', 'int', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'key', 'Ljava/lang/ref/WeakReference;'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'value', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->aload(3);
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'finalizer', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->iload(4);
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'self', 'Z'));
            $c->aload(0);
            $c->iload(5);
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'pair', 'Z'));
            $c->iload(4);
            $c->ifeq('keepValue');
            $c->aload(0);
            $c->aconst_null();
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'value', 'Ljava/lang/Object;'));
            $c->label('keepValue');
            $c->noteFrame(['moggi/rt/Weak', 'java/lang/ref/WeakReference', 'java/lang/Object', 'java/lang/Object', 'int', 'int']);
            $c->return_();
        }
    );

    return $b->toBytes();
}

function buildIORefClass(): string
{
    $b = new ClassBuilder('moggi/rt/IORef');
    $b->addField('v', 'Ljava/lang/Object;', 0x0001);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/IORef', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/IORef', 'v', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    return $b->toBytes();
}

/** Thunk for `newSTArray#`: allocate the mutable array when run. */
function buildNewSTArrayFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/NewSTArrayFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('bounds', 'Ljava/lang/Object;', 0x0011);
    $b->addField('n', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;Ljava/lang/Object;)V',
        0x0001,
        3,
        ['moggi/rt/NewSTArrayFn', 'java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/NewSTArrayFn', 'bounds', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/NewSTArrayFn', 'n', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/NewSTArrayFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/NewSTArrayFn', 'bounds', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/NewSTArrayFn', 'n', 'Ljava/lang/Object;'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'stNewDirect', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/ArrSTArray;'), 2, true);
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Thunk for `readSTArray#`: read the slot when run. */
function buildReadSTArrayFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/ReadSTArrayFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('arr', 'Lmoggi/rt/ArrSTArray;', 0x0011);
    $b->addField('off', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;)V',
        0x0001,
        3,
        ['moggi/rt/ReadSTArrayFn', 'moggi/rt/ArrSTArray', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/ReadSTArrayFn', 'arr', 'Lmoggi/rt/ArrSTArray;'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/ReadSTArrayFn', 'off', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/ReadSTArrayFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ReadSTArrayFn', 'arr', 'Lmoggi/rt/ArrSTArray;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ReadSTArrayFn', 'off', 'Ljava/lang/Object;'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'stReadDirect', '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Thunk for `writeSTArray#`: replace the slot when run, answering null (Unit). */
function buildWriteSTArrayFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/WriteSTArrayFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('arr', 'Lmoggi/rt/ArrSTArray;', 0x0011);
    $b->addField('off', 'Ljava/lang/Object;', 0x0011);
    $b->addField('x', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;Ljava/lang/Object;)V',
        0x0001,
        4,
        ['moggi/rt/WriteSTArrayFn', 'moggi/rt/ArrSTArray', 'java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/WriteSTArrayFn', 'arr', 'Lmoggi/rt/ArrSTArray;'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/WriteSTArrayFn', 'off', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->aload(3);
            $c->putfield($cp->fieldRef('moggi/rt/WriteSTArrayFn', 'x', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/WriteSTArrayFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/WriteSTArrayFn', 'arr', 'Lmoggi/rt/ArrSTArray;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/WriteSTArrayFn', 'off', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/WriteSTArrayFn', 'x', 'Ljava/lang/Object;'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'stWriteDirect', '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Object;'), 3, true);
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Thunk for `freezeSTArray#`/`unsafeFreezeSTArray#`: snapshot (or share) the slots when run. */
function buildFreezeSTArrayFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/FreezeSTArrayFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('arr', 'Lmoggi/rt/ArrSTArray;', 0x0011);
    $b->addField('copy', 'Z', 0x0011);

    $b->addMethod(
        '<init>',
        '(Lmoggi/rt/ArrSTArray;Z)V',
        0x0001,
        3,
        ['moggi/rt/FreezeSTArrayFn', 'moggi/rt/ArrSTArray', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/FreezeSTArrayFn', 'arr', 'Lmoggi/rt/ArrSTArray;'));
            $c->aload(0);
            $c->iload(2);
            $c->putfield($cp->fieldRef('moggi/rt/FreezeSTArrayFn', 'copy', 'Z'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/FreezeSTArrayFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/FreezeSTArrayFn', 'arr', 'Lmoggi/rt/ArrSTArray;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/FreezeSTArrayFn', 'copy', 'Z'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'stFreezeDirect', '(Lmoggi/rt/ArrSTArray;Z)Lmoggi/rt/ArrArray;'), 2, true);
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Thunk for `thawArray#`/`unsafeThawArray#`: copy (or share) the slots into a mutable array when run. */
function buildThawArrayFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/ThawArrayFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('arr', 'Lmoggi/rt/ArrArray;', 0x0011);
    $b->addField('copy', 'Z', 0x0011);

    $b->addMethod(
        '<init>',
        '(Lmoggi/rt/ArrArray;Z)V',
        0x0001,
        3,
        ['moggi/rt/ThawArrayFn', 'moggi/rt/ArrArray', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/ThawArrayFn', 'arr', 'Lmoggi/rt/ArrArray;'));
            $c->aload(0);
            $c->iload(2);
            $c->putfield($cp->fieldRef('moggi/rt/ThawArrayFn', 'copy', 'Z'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/ThawArrayFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ThawArrayFn', 'arr', 'Lmoggi/rt/ArrArray;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ThawArrayFn', 'copy', 'Z'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'stThawDirect', '(Lmoggi/rt/ArrArray;Z)Lmoggi/rt/ArrSTArray;'), 2, true);
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Host throwable carrying a Moggi SomeException# (Object[] {__se, tag, payload}). */
function buildMoggiExceptionClass(): string
{
    $b = new ClassBuilder('moggi/rt/MoggiException', 'java/lang/RuntimeException');
    $b->addField('someException', '[Ljava/lang/Object;', 0x0001);
    $b->addField('throwSite', '[Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '([Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/MoggiException', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->aconst_null();
            $c->aconst_null();
            $c->invokespecial(
                $cp->methodRef(
                    'moggi/rt/MoggiException',
                    '<init>',
                    '([Ljava/lang/Object;[Ljava/lang/Object;Ljava/lang/Throwable;)V',
                ),
                3,
                false,
            );
            $c->return_();
        }
    );

    $b->addMethod(
        '<init>',
        '([Ljava/lang/Object;[Ljava/lang/Object;Ljava/lang/Throwable;)V',
        0x0001,
        5,
        ['moggi/rt/MoggiException', '[Ljava/lang/Object;', '[Ljava/lang/Object;', 'java/lang/Throwable'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(1);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'exceptionDisplay', '(Ljava/lang/Object;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->astore(4);

            $c->aload(0);
            $c->aload(4);
            $c->invokespecial(
                $cp->methodRef('java/lang/RuntimeException', '<init>', '(Ljava/lang/String;)V'),
                1,
                false,
            );

            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/MoggiException', 'someException', '[Ljava/lang/Object;'));

            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/MoggiException', 'throwSite', '[Ljava/lang/Object;'));

            $c->aload(3);
            $c->ifnull('done');
            $c->aload(3);
            $c->instanceof_($cp->class_('moggi/rt/MoggiException'));
            $c->ifne('done');
            $c->aload(0);
            $c->aload(3);
            $c->invokevirtual(
                $cp->methodRef('java/lang/Throwable', 'initCause', '(Ljava/lang/Throwable;)Ljava/lang/Throwable;'),
                1,
                false,
            );
            $c->pop_();
            $c->label('done');
            $c->noteFrame(
                ['moggi/rt/MoggiException', '[Ljava/lang/Object;', '[Ljava/lang/Object;', 'java/lang/Throwable', 'java/lang/String'],
            );
            $c->return_();
        },
    );

    return $b->toBytes();
}

function buildDictClass(): string
{
    $b = new ClassBuilder('moggi/rt/Dict');
    $b->addField('methods', '[Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '([Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/Dict', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/Dict', 'methods', '[Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'lookup',
        '(Ljava/lang/String;)Ljava/lang/Object;',
        0x0001,
        4,
        ['moggi/rt/Dict', 'java/lang/String'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iconst(0);
            $c->istore(2);

            $c->label('loop');
            $c->noteFrame(['moggi/rt/Dict', 'java/lang/String', 'int']);
            $c->iload(2);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Dict', 'methods', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->if_icmpge('missing');

            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Dict', 'methods', '[Ljava/lang/Object;'));
            $c->iload(2);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->aload(1);
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('next');

            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Dict', 'methods', '[Ljava/lang/Object;'));
            $c->iload(2);
            $c->iconst(1);
            $c->iadd();
            $c->aaload();
            $c->areturn();

            $c->label('next');
            $c->noteFrame(['moggi/rt/Dict', 'java/lang/String', 'int']);
            $c->iinc(2, 2);
            $c->goto_('loop');

            $c->label('missing');
            $c->noteFrame(['moggi/rt/Dict', 'java/lang/String', 'int']);
            $c->new_($cp->class_('java/lang/IllegalArgumentException'));
            $c->dup();
            $c->ldc($cp->string_('Dict.lookup: missing method'));
            $c->invokespecial($cp->methodRef('java/lang/IllegalArgumentException', '<init>', '(Ljava/lang/String;)V'), 1, false);
            $c->athrow();
        }
    );

    return $b->toBytes();
}

/** Fn that ignores arguments and returns a constant — used by RT.ioPure. */
function buildConstFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/ConstFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('value', 'Ljava/lang/Object;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;)V',
        0x0001,
        2,
        ['moggi/rt/ConstFn', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/ConstFn', 'value', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/ConstFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ConstFn', 'value', 'Ljava/lang/Object;'));
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/**
 * Memoising self-reference backing the strict fixpoint (`RT.fix`).
 *
 * `Rec.invoke(args)` stands for `fix f` applied to `args`: the first time it is
 * reached it computes `f(this)` and remembers the result, then forwards `args`
 * to that value. The recursion is therefore only forced when `f` actually uses
 * the reference, which is what makes `fix` work under strict evaluation.
 *
 * `fn` is kept as Object (not Fn) so partially applied wrappers work too.
 */
function buildRecClass(): string
{
    $b = new ClassBuilder('moggi/rt/Rec');
    $b->implement('moggi/rt/Fn');
    $b->addField('fn', 'Ljava/lang/Object;', 0x0011);
    $b->addField('value', 'Ljava/lang/Object;', 0x0001);
    $b->addField('done', 'I', 0x0001);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/Object;)V',
        0x0001,
        3,
        ['moggi/rt/Rec', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/Rec', 'fn', 'Ljava/lang/Object;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        4,
        ['moggi/rt/Rec', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Rec', 'done', 'I'));
            $c->ifne('computed');

            $c->aload(0);
            $c->iconst(1);
            $c->putfield($cp->fieldRef('moggi/rt/Rec', 'done', 'I'));
            $c->aload(0);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Rec', 'fn', 'Ljava/lang/Object;'));
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(0);
            $c->aastore();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->putfield($cp->fieldRef('moggi/rt/Rec', 'value', 'Ljava/lang/Object;'));

            $c->label('computed');
            $c->noteFrame(['moggi/rt/Rec', '[Ljava/lang/Object;']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Rec', 'value', 'Ljava/lang/Object;'));
            $c->aload(1);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/**
 * Cell behind `mfix#`: the self-reference of `Control.Monad.Fix.mfix`.
 *
 * `invoke(args)` answers the published fixed point of `args` — or the fixed
 * point itself when no argument arrives — but only once the builder has
 * published it. Before that there is nothing to forward to, so it raises
 * `ErrorCall` naming the demand rather than answering a placeholder; the
 * builder's state distinguishes a value that was never published from one
 * still being defined.
 */
function buildMFixCellClass(): string
{
    $b = new ClassBuilder('moggi/rt/MFixCell');
    $b->implement('moggi/rt/Fn');
    $b->addField('value', 'Ljava/lang/Object;', 0x0001);
    $b->addField('state', 'I', 0x0001);

    $b->addMethod(
        '<init>',
        '()V',
        0x0001,
        1,
        ['moggi/rt/MFixCell', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        3,
        ['moggi/rt/MFixCell', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MFixCell', 'state', 'I'));
            $c->iconst(2);
            $c->if_icmpne('notReady');

            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MFixCell', 'value', 'Ljava/lang/Object;'));
            $c->aload(1);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->areturn();

            $c->label('notReady');
            $c->noteFrame(['moggi/rt/MFixCell', '[Ljava/lang/Object;']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MFixCell', 'state', 'I'));
            $c->ifeq('unpublished');
            $c->ldc($cp->string_('the recursive value is demanded while it is being defined'));
            $c->goto_('fail');
            $c->label('unpublished');
            $c->noteFrame(['moggi/rt/MFixCell', '[Ljava/lang/Object;']);
            $c->ldc($cp->string_('the recursive value was demanded before it was initialized'));
            $c->label('fail');
            $c->noteFrame(['moggi/rt/MFixCell', '[Ljava/lang/Object;'], ['java/lang/String']);
            $c->iconst(0);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'throwErrorCall', '(Ljava/lang/String;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/**
 * The builder's publisher for `mfix#`: it records the fixed point in its cell
 * and answers the value it was given, so the builder can hand it straight to
 * the monad's own constructor (`Just (publish x)`).
 */
function buildMFixPublishClass(): string
{
    $b = new ClassBuilder('moggi/rt/MFixPublish');
    $b->implement('moggi/rt/Fn');
    $b->addField('cell', 'Lmoggi/rt/MFixCell;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Lmoggi/rt/MFixCell;)V',
        0x0001,
        2,
        ['moggi/rt/MFixPublish', 'moggi/rt/MFixCell', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/MFixPublish', 'cell', 'Lmoggi/rt/MFixCell;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/MFixPublish', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MFixPublish', 'cell', 'Lmoggi/rt/MFixCell;'));
            $c->aload(1);
            $c->iconst(0);
            $c->aaload();
            $c->putfield($cp->fieldRef('moggi/rt/MFixCell', 'value', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/MFixPublish', 'cell', 'Lmoggi/rt/MFixCell;'));
            $c->iconst(2);
            $c->putfield($cp->fieldRef('moggi/rt/MFixCell', 'state', 'I'));
            $c->aload(1);
            $c->iconst(0);
            $c->aaload();
            $c->areturn();
        }
    );

    return $b->toBytes();
}

function buildTopLevelFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/TopLevelFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('arity', 'I', 0x0011);
    $b->addField('target', 'Lmoggi/rt/Fn;', 0x0011);

    $b->addMethod(
        '<init>',
        '(ILmoggi/rt/Fn;)V',
        0x0001,
        3,
        ['moggi/rt/TopLevelFn', 'int', 'moggi/rt/Fn'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->iload(1);
            $c->putfield($cp->fieldRef('moggi/rt/TopLevelFn', 'arity', 'I'));
            $c->aload(0);
            $c->aload(2);
            $c->putfield($cp->fieldRef('moggi/rt/TopLevelFn', 'target', 'Lmoggi/rt/Fn;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/TopLevelFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/TopLevelFn', 'target', 'Lmoggi/rt/Fn;'));
            $c->aload(1);
            $c->invokeinterface(
                $cp->ifaceMethodRef('moggi/rt/Fn', 'invoke', '([Ljava/lang/Object;)Ljava/lang/Object;'),
                1,
                true,
            );
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/**
 * One `Fn` over any static method, so a function value needs no class of its own.
 *
 * A method handle already carries the target's own signature, so one adapter serves every target:
 * `TopLevelFn` applies the value's arity (it is what keeps `RT.Apply` arity-aware), and
 * `invokeWithArguments` performs the argument adaptation the per-target wrapper used to spell out
 * with array loads and an `invokestatic`.
 */
function buildStaticFnClass(): string
{
    $b = new ClassBuilder('moggi/rt/StaticFn');
    $b->implement('moggi/rt/Fn');
    $b->addField('target', 'Ljava/lang/invoke/MethodHandle;', 0x0011);

    $b->addMethod(
        '<init>',
        '(Ljava/lang/invoke/MethodHandle;)V',
        0x0001,
        2,
        ['moggi/rt/StaticFn', 'java/lang/invoke/MethodHandle'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/Object', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/StaticFn', 'target', 'Ljava/lang/invoke/MethodHandle;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'invoke',
        '([Ljava/lang/Object;)Ljava/lang/Object;',
        0x0001,
        2,
        ['moggi/rt/StaticFn', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/StaticFn', 'target', 'Ljava/lang/invoke/MethodHandle;'));
            $c->aload(1);
            $c->invokevirtual(
                $cp->methodRef('java/lang/invoke/MethodHandle', 'invokeWithArguments', '([Ljava/lang/Object;)Ljava/lang/Object;'),
                1,
                true,
            );
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Append a String constant to the StringBuilder on top of the stack. */
function rtAppendString(CodeBuilder $c, ConstantPool $cp, string $s): void
{
    $c->ldc($cp->string_($s));
    $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
}

/** Append a char to the StringBuilder on top of the stack. */
function rtAppendChar(CodeBuilder $c, ConstantPool $cp, int $ch): void
{
    $c->bipush($ch);
    $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(C)Ljava/lang/StringBuilder;'), 1, true);
}

/** Append the int on top of the stack to the StringBuilder under it. */
function rtAppendInt(CodeBuilder $c, ConstantPool $cp): void
{
    $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(I)Ljava/lang/StringBuilder;'), 1, true);
}

/** Append the String on top of the stack to the StringBuilder under it. */
function rtAppendTop(CodeBuilder $c, ConstantPool $cp): void
{
    $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
}

/**
 * Frame renderers for formatExceptionReport.
 *
 * A frame the baked `moggi/rt/Frames` table knows is printed in `.mog` terms;
 * the runtime's own frames are skipped. The native cause stack is rendered
 * raw and unfiltered.
 */
function addRtFrameAppenders(ClassBuilder $b): void
{
    $mgLocals = [
        'java/lang/StringBuilder', 'java/lang/Throwable', '[Ljava/lang/Object;', '[Ljava/lang/StackTraceElement;',
        'int', 'int', 'int', 'java/lang/StackTraceElement', 'java/lang/String', 'java/lang/String', 'java/lang/String',
    ];

    $b->addMethod(
        'appendMoggFrames',
        '(Ljava/lang/StringBuilder;Ljava/lang/Throwable;[Ljava/lang/Object;)V',
        0x0009,
        11,
        ['java/lang/StringBuilder', 'java/lang/Throwable', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($mgLocals): void {
            $c->aload(1);
            $c->ifnonnull('has_t');
            $c->return_();

            $c->label('has_t');
            $c->noteFrame(['java/lang/StringBuilder', 'java/lang/Throwable', '[Ljava/lang/Object;']);
            $c->aload(1);
            $c->invokevirtual($cp->methodRef('java/lang/Throwable', 'getCause', '()Ljava/lang/Throwable;'), 0, true);
            $c->dup();
            $c->ifnonnull('walk');
            $c->pop_();
            $c->aload(1);
            $c->label('walk');
            $c->noteFrame(
                ['java/lang/StringBuilder', 'java/lang/Throwable', '[Ljava/lang/Object;'],
                ['java/lang/Throwable'],
            );
            $c->invokevirtual($cp->methodRef('java/lang/Throwable', 'getStackTrace', '()[Ljava/lang/StackTraceElement;'), 0, true);
            $c->astore(3);
            $c->iconst(0);
            $c->istore(5);
            $c->iconst(0);
            $c->istore(4);
            $c->aconst_null();
            $c->astore(7);
            $c->aconst_null();
            $c->astore(8);
            $c->aconst_null();
            $c->astore(9);

            $c->aload(2);
            $c->ifnull('no_site');
            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            rtAppendString($c, $cp, '  at ');
            $c->aload(2);
            $c->iconst(1);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            rtAppendTop($c, $cp);
            rtAppendString($c, $cp, ' (');
            $c->aload(2);
            $c->iconst(2);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'displaySourcePath', '(Ljava/lang/String;)Ljava/lang/String;'), 1, true);
            rtAppendTop($c, $cp);
            rtAppendChar($c, $cp, 58);
            $c->aload(2);
            $c->iconst(3);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/Integer'));
            $c->invokevirtual($cp->methodRef('java/lang/Integer', 'intValue', '()I'), 0, true);
            rtAppendInt($c, $cp);
            rtAppendChar($c, $cp, 58);
            $c->aload(2);
            $c->iconst(4);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/Integer'));
            $c->invokevirtual($cp->methodRef('java/lang/Integer', 'intValue', '()I'), 0, true);
            rtAppendInt($c, $cp);
            rtAppendString($c, $cp, ")\n");
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->astore(10);
            $c->bipush(49);
            $c->istore(6);
            $c->goto_('loop');

            $c->label('no_site');
            $c->noteFrame([
                'java/lang/StringBuilder', 'java/lang/Throwable', '[Ljava/lang/Object;', '[Ljava/lang/StackTraceElement;',
                'int', 'int', 'top', 'java/lang/StackTraceElement', 'java/lang/String', 'java/lang/String', 'top',
            ]);
            $c->aconst_null();
            $c->astore(10);
            $c->bipush(50);
            $c->istore(6);

            $c->label('loop');
            $c->noteFrame($mgLocals);
            $c->iload(4);
            $c->aload(3);
            $c->arraylength();
            $c->if_icmpge('end');

            $c->aload(3);
            $c->iload(4);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/StackTraceElement'));
            $c->astore(7);

            $c->aload(7);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getClassName', '()Ljava/lang/String;'), 0, true);
            $c->ldc($cp->string_('moggi.rt.'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'startsWith', '(Ljava/lang/String;)Z'), 1, true);
            $c->ifne('next');

            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->aload(7);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getClassName', '()Ljava/lang/String;'), 0, true);
            rtAppendTop($c, $cp);
            rtAppendChar($c, $cp, 35);
            $c->aload(7);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getMethodName', '()Ljava/lang/String;'), 0, true);
            rtAppendTop($c, $cp);
            rtAppendChar($c, $cp, 35);
            $c->aload(7);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getLineNumber', '()I'), 0, true);
            rtAppendInt($c, $cp);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->astore(9);

            $c->aload(9);
            $c->invokestatic($cp->methodRef('moggi/rt/Frames', 'lookup', '(Ljava/lang/String;)Ljava/lang/String;'), 1, true);
            $c->astore(8);
            $c->aload(8);
            $c->ifnull('next');

            $c->aload(10);
            $c->ifnull('use_frame');
            $c->aload(8);
            $c->aload(10);
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('use_frame');
            $c->goto_('next');

            $c->label('use_frame');
            $c->noteFrame($mgLocals);
            $c->iload(5);
            $c->iload(6);
            $c->if_icmplt('append');
            $c->goto_('counted');

            $c->label('append');
            $c->noteFrame($mgLocals);
            $c->aload(0);
            $c->aload(8);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->pop_();

            $c->label('counted');
            $c->noteFrame($mgLocals);
            $c->iinc(5, 1);

            $c->label('next');
            $c->noteFrame($mgLocals);
            $c->iinc(4, 1);
            $c->goto_('loop');

            $c->label('end');
            $c->noteFrame($mgLocals);
            $c->iload(6);
            $c->iload(5);
            $c->if_icmplt('elide');
            $c->goto_('done');

            $c->label('elide');
            $c->noteFrame($mgLocals);
            $c->aload(0);
            rtAppendString($c, $cp, '  ... ');
            $c->iload(5);
            $c->iload(6);
            $c->isub();
            rtAppendInt($c, $cp);
            rtAppendString($c, $cp, " more\n");
            $c->pop_();

            $c->label('done');
            $c->noteFrame($mgLocals);
            $c->return_();
        }
    );

    $hostLocals = [
        'java/lang/StringBuilder', 'java/lang/Throwable', '[Ljava/lang/StackTraceElement;',
        'int', 'int', 'int', 'java/lang/StackTraceElement',
    ];

    $b->addMethod(
        'appendHostFrames',
        '(Ljava/lang/StringBuilder;Ljava/lang/Throwable;)V',
        0x0009,
        8,
        ['java/lang/StringBuilder', 'java/lang/Throwable'],
        static function (CodeBuilder $c, ConstantPool $cp) use ($hostLocals): void {
            $c->aload(1);
            $c->ifnonnull('has_t');
            $c->return_();

            $c->label('has_t');
            $c->noteFrame(['java/lang/StringBuilder', 'java/lang/Throwable']);
            $c->aload(1);
            $c->invokevirtual($cp->methodRef('java/lang/Throwable', 'getStackTrace', '()[Ljava/lang/StackTraceElement;'), 0, true);
            $c->astore(2);
            $c->bipush(50);
            $c->istore(5);
            $c->iconst(0);
            $c->istore(4);
            $c->iconst(0);
            $c->istore(3);
            $c->aconst_null();
            $c->astore(6);

            $c->label('loop');
            $c->noteFrame($hostLocals);
            $c->iload(3);
            $c->aload(2);
            $c->arraylength();
            $c->if_icmpge('done');

            $c->aload(2);
            $c->iload(3);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/StackTraceElement'));
            $c->astore(6);

            $c->aload(6);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getClassName', '()Ljava/lang/String;'), 0, true);
            $c->ldc($cp->string_('java.lang.invoke.'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'startsWith', '(Ljava/lang/String;)Z'), 1, true);
            $c->ifne('next');

            $c->aload(6);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getLineNumber', '()I'), 0, true);
            $c->ifle('next');
            $c->aload(6);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getFileName', '()Ljava/lang/String;'), 0, true);
            $c->ifnull('next');
            $c->aload(6);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getFileName', '()Ljava/lang/String;'), 0, true);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'isEmpty', '()Z'), 0, true);
            $c->ifne('next');

            $c->iload(4);
            $c->iload(5);
            $c->if_icmpge('elide');

            $c->aload(0);
            rtAppendString($c, $cp, '  #');
            $c->iload(4);
            rtAppendInt($c, $cp);
            rtAppendChar($c, $cp, 32);
            $c->aload(6);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getClassName', '()Ljava/lang/String;'), 0, true);
            rtAppendTop($c, $cp);
            rtAppendChar($c, $cp, 46);
            $c->aload(6);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getMethodName', '()Ljava/lang/String;'), 0, true);
            rtAppendTop($c, $cp);
            $c->aload(6);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getFileName', '()Ljava/lang/String;'), 0, true);
            $c->ldc($cp->string_('.mog'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'endsWith', '(Ljava/lang/String;)Z'), 1, true);
            $c->ifeq('no_location');

            $c->aload(0);
            rtAppendString($c, $cp, ' (');
            $c->aload(6);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getFileName', '()Ljava/lang/String;'), 0, true);
            rtAppendTop($c, $cp);
            rtAppendChar($c, $cp, 58);
            $c->aload(6);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getLineNumber', '()I'), 0, true);
            rtAppendInt($c, $cp);
            rtAppendChar($c, $cp, 41);
            $c->pop_();

            $c->label('no_location');
            $c->noteFrame($hostLocals, ['java/lang/StringBuilder']);
            $c->aload(0);
            rtAppendChar($c, $cp, 10);
            $c->pop_();
            $c->pop_();
            $c->iinc(4, 1);

            $c->label('next');
            $c->noteFrame($hostLocals);
            $c->iinc(3, 1);
            $c->goto_('loop');

            $c->label('elide');
            $c->noteFrame($hostLocals);
            $c->aload(0);
            rtAppendString($c, $cp, '  ... ');
            $c->aload(2);
            $c->arraylength();
            $c->iload(3);
            $c->isub();
            rtAppendInt($c, $cp);
            rtAppendString($c, $cp, " more\n");
            $c->pop_();

            $c->label('done');
            $c->noteFrame($hostLocals);
            $c->return_();
        }
    );

    $b->addMethod(
        'callStackFrames',
        '()Ljava/lang/String;',
        0x0009,
        6,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $locals = ['java/lang/StringBuilder', '[Ljava/lang/StackTraceElement;', 'int', 'java/lang/StackTraceElement', 'java/lang/String', 'java/lang/String'];

            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->astore(0);
            $c->aload(0);
            rtAppendString($c, $cp, "-\t-\t-\t-\t0\t0\n");
            $c->pop_();
            $c->invokestatic(
                $cp->methodRef('java/lang/Thread', 'currentThread', '()Ljava/lang/Thread;'),
                0,
                true,
            );
            $c->invokevirtual(
                $cp->methodRef('java/lang/Thread', 'getStackTrace', '()[Ljava/lang/StackTraceElement;'),
                0,
                true,
            );
            $c->astore(1);
            $c->iconst(0);
            $c->istore(2);
            $c->aconst_null();
            $c->astore(3);
            $c->aconst_null();
            $c->astore(4);
            $c->aconst_null();
            $c->astore(5);

            $c->label('loop');
            $c->noteFrame($locals);
            $c->iload(2);
            $c->aload(1);
            $c->arraylength();
            $c->if_icmpge('done');

            $c->aload(1);
            $c->iload(2);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/StackTraceElement'));
            $c->astore(3);

            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->aload(3);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getClassName', '()Ljava/lang/String;'), 0, true);
            rtAppendTop($c, $cp);
            rtAppendChar($c, $cp, 35);
            $c->aload(3);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getMethodName', '()Ljava/lang/String;'), 0, true);
            rtAppendTop($c, $cp);
            rtAppendChar($c, $cp, 35);
            $c->aload(3);
            $c->invokevirtual($cp->methodRef('java/lang/StackTraceElement', 'getLineNumber', '()I'), 0, true);
            rtAppendInt($c, $cp);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/Frames', 'lookupCallSite', '(Ljava/lang/String;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->astore(4);
            $c->aload(4);
            $c->ifnull('next');

            $c->aload(4);
            $c->aload(5);
            $c->invokestatic($cp->methodRef('java/util/Objects', 'equals', '(Ljava/lang/Object;Ljava/lang/Object;)Z'), 2, true);
            $c->ifne('next');
            $c->aload(4);
            $c->astore(5);

            $c->aload(0);
            $c->aload(4);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->pop_();

            $c->label('next');
            $c->noteFrame($locals);
            $c->iinc(2, 1);
            $c->goto_('loop');

            $c->label('done');
            $c->noteFrame($locals);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->areturn();
        }
    );
}

/**
 * throwSite / formatExceptionReport helpers (PHP runtime parity; the PHP side
 * is `src/backend/php/_runtime.php`).
 * throwSite Object[] = {Integer siteId, String symbolId, String displayPath,
 *   Integer line, Integer col}.
 */
function addRtLogicalExceptionMethods(ClassBuilder $b): void
{
    $b->addMethod(
        'throwSite',
        '(ILjava/lang/String;Ljava/lang/String;II)[Ljava/lang/Object;',
        0x0009,
        5,
        ['int', 'java/lang/String', 'java/lang/String', 'int', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iconst(5);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->iload(0);
            $c->invokestatic($cp->methodRef('java/lang/Integer', 'valueOf', '(I)Ljava/lang/Integer;'), 1, true);
            $c->aastore();
            $c->dup();
            $c->iconst(1);
            $c->aload(1);
            $c->aastore();
            $c->dup();
            $c->iconst(2);
            $c->aload(2);
            $c->aastore();
            $c->dup();
            $c->iconst(3);
            $c->iload(3);
            $c->invokestatic($cp->methodRef('java/lang/Integer', 'valueOf', '(I)Ljava/lang/Integer;'), 1, true);
            $c->aastore();
            $c->dup();
            $c->iconst(4);
            $c->iload(4);
            $c->invokestatic($cp->methodRef('java/lang/Integer', 'valueOf', '(I)Ljava/lang/Integer;'), 1, true);
            $c->aastore();
            $c->areturn();
        },
    );

    $b->addMethod(
        'srcLoc',
        '(Ljava/lang/String;Ljava/lang/String;Ljava/lang/String;II)[Ljava/lang/Object;',
        0x0009,
        6,
        ['java/lang/String', 'java/lang/String', 'java/lang/String', 'int', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'isEmpty', '()Z'), 0, true);
            $c->ifeq('with_mod');
            $c->aload(1);
            $c->astore(5);
            $c->goto_('have_sym');
            $c->label('with_mod');
            $c->noteFrame(['java/lang/String', 'java/lang/String', 'java/lang/String', 'int', 'int']);
            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->bipush(46);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(C)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(1);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->astore(5);
            $c->label('have_sym');
            $c->noteFrame(['java/lang/String', 'java/lang/String', 'java/lang/String', 'int', 'int', 'java/lang/String']);
            $c->iconst(0);
            $c->aload(5);
            $c->aload(2);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'displaySourcePath', '(Ljava/lang/String;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->iload(3);
            $c->iload(4);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'throwSite', '(ILjava/lang/String;Ljava/lang/String;II)[Ljava/lang/Object;'),
                5,
                true,
            );
            $c->areturn();
        },
    );

    $b->addMethod(
        'exceptionAttachWrapper',
        '([Ljava/lang/Object;Lmoggi/rt/MoggiException;)[Ljava/lang/Object;',
        0x0009,
        2,
        ['[Ljava/lang/Object;', 'moggi/rt/MoggiException'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->iconst(10);
            $c->invokestatic(
                $cp->methodRef('java/util/Arrays', 'copyOf', '([Ljava/lang/Object;I)[Ljava/lang/Object;'),
                2,
                true,
            );
            $c->dup();
            $c->iconst(4);
            $c->aload(1);
            $c->aastore();
            $c->areturn();
        }
    );

    $b->addMethod(
        'displaySourcePath',
        '(Ljava/lang/String;)Ljava/lang/String;',
        0x0009,
        4,
        ['java/lang/String'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->ifnonnull('nonnull');
            $c->ldc($cp->string_(''));
            $c->areturn();
            $c->label('nonnull');
            $c->noteFrame(['java/lang/String']);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'isEmpty', '()Z'), 0, true);
            $c->ifne('as_is');
            $c->aload(0);
            $c->ldc($cp->string_('<interactive>'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('normalize');
            $c->label('as_is');
            $c->noteFrame(['java/lang/String']);
            $c->aload(0);
            $c->areturn();

            $c->label('normalize');
            $c->noteFrame(['java/lang/String']);
            $c->aload(0);
            $c->bipush(92);
            $c->bipush(47);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'replace', '(CC)Ljava/lang/String;'), 2, true);
            $c->astore(1);

            foreach (['/lib/', '/libraries/', '/tests/'] as $i => $marker) {
                $found = 'found_' . $i;
                $next = 'next_' . $i;
                $c->aload(1);
                $c->ldc($cp->string_($marker));
                $c->invokevirtual($cp->methodRef('java/lang/String', 'indexOf', '(Ljava/lang/String;)I'), 1, true);
                $c->istore(2);
                $c->iload(2);
                $c->iconst(0);
                $c->if_icmplt($next);
                $c->aload(1);
                $c->iload(2);
                $c->iconst(1);
                $c->opcode(0x60, -1);
                $c->invokevirtual($cp->methodRef('java/lang/String', 'substring', '(I)Ljava/lang/String;'), 1, true);
                $c->areturn();
                $c->label($next);
                $c->noteFrame(['java/lang/String', 'java/lang/String', 'int']);
            }

            foreach (['lib/', 'libraries/', 'tests/'] as $i => $marker) {
                $ok = 'rel_ok_' . $i;
                $next = 'rel_next_' . $i;
                $c->aload(1);
                $c->ldc($cp->string_($marker));
                $c->invokevirtual($cp->methodRef('java/lang/String', 'startsWith', '(Ljava/lang/String;)Z'), 1, true);
                $c->ifeq($next);
                $c->aload(1);
                $c->areturn();
                $c->label($next);
                $c->noteFrame(['java/lang/String', 'java/lang/String', 'int']);
            }

            $c->new_($cp->class_('java/io/File'));
            $c->dup();
            $c->aload(1);
            $c->invokespecial($cp->methodRef('java/io/File', '<init>', '(Ljava/lang/String;)V'), 1, false);
            $c->invokevirtual($cp->methodRef('java/io/File', 'getName', '()Ljava/lang/String;'), 0, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'appendFrameReport',
        '(Ljava/lang/StringBuilder;[Ljava/lang/Object;)V',
        0x0009,
        6,
        ['java/lang/StringBuilder', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(1);
            $c->ifnonnull('have');
            $c->return_();
            $c->label('have');
            $c->noteFrame(['java/lang/StringBuilder', '[Ljava/lang/Object;']);
            $c->aload(1);
            $c->arraylength();
            $c->iconst(5);
            $c->if_icmplt('done');

            $c->aload(1);
            $c->iconst(1);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->astore(2);
            $c->aload(1);
            $c->iconst(2);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'displaySourcePath', '(Ljava/lang/String;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->astore(3);
            $c->aload(1);
            $c->iconst(3);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/Integer'));
            $c->invokevirtual($cp->methodRef('java/lang/Integer', 'intValue', '()I'), 0, true);
            $c->istore(4);

            $c->aload(3);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'isEmpty', '()Z'), 0, true);
            $c->ifne('no_file');
            $c->iload(4);
            $c->ifle('no_file');

            $c->aload(0);
            $c->ldc($cp->string_('  at '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(2);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'isEmpty', '()Z'), 0, true);
            $c->ifeq('use_sym');
            $c->ldc($cp->string_('<unknown>'));
            $c->goto_('have_sym');
            $c->label('use_sym');
            $c->noteFrame(
                ['java/lang/StringBuilder', '[Ljava/lang/Object;', 'java/lang/String', 'java/lang/String', 'int'],
                ['java/lang/StringBuilder'],
            );
            $c->aload(2);
            $c->label('have_sym');
            $c->noteFrame(
                ['java/lang/StringBuilder', '[Ljava/lang/Object;', 'java/lang/String', 'java/lang/String', 'int'],
                ['java/lang/StringBuilder', 'java/lang/String'],
            );
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->ldc($cp->string_(' ('));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(3);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->bipush(58);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(C)Ljava/lang/StringBuilder;'), 1, true);
            $c->iload(4);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(I)Ljava/lang/StringBuilder;'), 1, true);
            $c->bipush(58);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(C)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(1);
            $c->iconst(4);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/Integer'));
            $c->invokevirtual($cp->methodRef('java/lang/Integer', 'intValue', '()I'), 0, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(I)Ljava/lang/StringBuilder;'), 1, true);
            $c->bipush(41);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(C)Ljava/lang/StringBuilder;'), 1, true);
            $c->bipush(10);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(C)Ljava/lang/StringBuilder;'), 1, true);
            $c->pop_();
            $c->return_();

            $c->label('no_file');
            $c->noteFrame(['java/lang/StringBuilder', '[Ljava/lang/Object;', 'java/lang/String', 'java/lang/String', 'int']);
            $c->aload(2);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'isEmpty', '()Z'), 0, true);
            $c->ifne('done');
            $c->aload(0);
            $c->ldc($cp->string_('  at '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(2);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->bipush(10);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(C)Ljava/lang/StringBuilder;'), 1, true);
            $c->pop_();
            $c->label('done');
            $c->noteFrame(['java/lang/StringBuilder', '[Ljava/lang/Object;', 'top', 'top', 'top']);
            $c->return_();
        }
    );

    addRtFrameAppenders($b);

    $b->addMethod(
        'formatExceptionReport',
        '(Ljava/lang/Throwable;)Ljava/lang/String;',
        0x0009,
        6,
        ['java/lang/Throwable'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $throwable = $cp->class_('java/lang/Throwable');
            $meInit = $cp->methodRef(
                'moggi/rt/MoggiException',
                '<init>',
                '([Ljava/lang/Object;[Ljava/lang/Object;Ljava/lang/Throwable;)V',
            );

            $c->label('try_start');
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/MoggiException'));
            $c->ifne('is_me');
            $c->new_($cp->class_('moggi/rt/MoggiException'));
            $c->dup();
            $c->aload(0);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'normalizeHostException', '(Ljava/lang/Throwable;)[Ljava/lang/Object;'),
                1,
                true,
            );
            $c->aconst_null();
            $c->aload(0);
            $c->invokespecial($meInit, 3, false);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'formatExceptionReport', '(Ljava/lang/Throwable;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->areturn();

            $c->label('is_me');
            $c->noteFrame(['java/lang/Throwable']);
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/MoggiException'));
            $c->astore(1);

            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->astore(2);

            $c->aload(1);
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'someException', '[Ljava/lang/Object;'));
            $c->iconst(1);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->astore(3);

            $c->aload(2);
            $c->ldc($cp->string_('moggi: '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(1);
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'someException', '[Ljava/lang/Object;'));
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'formatExceptionInfo', '([Ljava/lang/Object;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->bipush(10);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(C)Ljava/lang/StringBuilder;'), 1, true);
            $c->pop_();

            $c->aload(1);
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'someException', '[Ljava/lang/Object;'));
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'exceptionContextDisplay', '(Ljava/lang/Object;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->astore(5);
            $c->aload(5);
            $c->ldc($cp->string_('HasCallStack backtrace:'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'contains', '(Ljava/lang/CharSequence;)Z'), 1, true);
            $c->ifne('suppress_frames');
            $c->aload(5);
            $c->ldc($cp->string_('Native stack backtrace:'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'contains', '(Ljava/lang/CharSequence;)Z'), 1, true);
            $c->ifne('suppress_frames');

            $c->aload(3);
            $c->ldc($cp->string_('ErrorCall'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('no_call_stack_header');
            $c->aload(1);
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'throwSite', '[Ljava/lang/Object;'));
            $c->ifnull('no_call_stack_header');
            $c->aload(2);
            rtAppendString($c, $cp, "\nCallStack (from HasCallStack):\n");
            $c->pop_();
            $c->label('no_call_stack_header');
            $c->noteFrame([
                'java/lang/Throwable', 'moggi/rt/MoggiException', 'java/lang/StringBuilder',
                'java/lang/String', 'top',
            ]);

            $c->aload(3);
            $c->ldc($cp->string_('ErrorCall'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('append_frames');
            $c->aload(1);
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'throwSite', '[Ljava/lang/Object;'));
            $c->ifnonnull('append_frames');
            $c->goto_('after_frames');
            $c->label('append_frames');
            $c->noteFrame([
                'java/lang/Throwable', 'moggi/rt/MoggiException', 'java/lang/StringBuilder',
                'java/lang/String', 'top',
            ]);

            $c->aload(2);
            $c->aload(1);
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'throwSite', '[Ljava/lang/Object;'));
            $c->invokestatic(
                $cp->methodRef(
                    'moggi/rt/RT',
                    'appendFrameReport',
                    '(Ljava/lang/StringBuilder;[Ljava/lang/Object;)V',
                ),
                2,
                false,
            );

            $c->aload(2);
            $c->aload(1);
            $c->aload(1);
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'throwSite', '[Ljava/lang/Object;'));
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'appendMoggFrames', '(Ljava/lang/StringBuilder;Ljava/lang/Throwable;[Ljava/lang/Object;)V'),
                3,
                false,
            );

            $c->label('suppress_frames');
            $c->label('after_frames');
            $c->noteFrame([
                'java/lang/Throwable', 'moggi/rt/MoggiException', 'java/lang/StringBuilder',
                'java/lang/String', 'top',
            ]);

            $c->aload(1);
            $c->invokevirtual($cp->methodRef('java/lang/Throwable', 'getCause', '()Ljava/lang/Throwable;'), 0, true);
            $c->astore(4);
            $c->aload(4);
            $c->ifnull('no_host');

            $c->noteFrame([
                'java/lang/Throwable', 'moggi/rt/MoggiException', 'java/lang/StringBuilder',
                'java/lang/String', 'java/lang/Throwable',
            ]);
            $c->aload(2);
            $c->ldc($cp->string_('caused by: '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(4);
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'getClass', '()Ljava/lang/Class;'), 0, true);
            $c->invokevirtual($cp->methodRef('java/lang/Class', 'getName', '()Ljava/lang/String;'), 0, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->ldc($cp->string_(': '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(4);
            $c->invokevirtual($cp->methodRef('java/lang/Throwable', 'getMessage', '()Ljava/lang/String;'), 0, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->bipush(10);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(C)Ljava/lang/StringBuilder;'), 1, true);
            $c->pop_();
            $c->aload(2);
            $c->aload(4);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'appendHostFrames', '(Ljava/lang/StringBuilder;Ljava/lang/Throwable;)V'),
                2,
                false,
            );

            $c->label('no_host');
            $c->noteFrame([
                'java/lang/Throwable', 'moggi/rt/MoggiException', 'java/lang/StringBuilder',
                'java/lang/String', 'java/lang/Throwable',
            ]);
            $c->aload(2);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->areturn();
            $c->label('try_end');

            $c->label('handler');
            $c->exception('try_start', 'try_end', 'handler', $throwable);
            $c->assumeStackDelta(1);
            $c->noteFrame(['java/lang/Throwable'], ['java/lang/Throwable']);
            $c->pop_();
            $c->ldc($cp->string_("moggi: error: failed to format exception report\n"));
            $c->areturn();
        }
    );

    $b->addMethod(
        'reportUncaught',
        '(Ljava/lang/Throwable;)V',
        0x0009,
        5,
        ['java/lang/Throwable'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/MoggiException'));
            $c->ifeq('not_exit');
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/MoggiException'));
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'someException', '[Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(1);
            $c->iconst(1);
            $c->aaload();
            $c->ldc($cp->string_('ExitCode'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('not_exit');
            $c->aload(1);
            $c->iconst(2);
            $c->aaload();
            $c->astore(2);
            $c->aload(2);
            $c->instanceof_($cp->class_('moggi/rt/Con'));
            $c->ifeq('not_exit');
            $c->aload(2);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(3);
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->ldc($cp->string_('ExitSuccess'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('check_failure');
            $c->iconst(0);
            $c->invokestatic($cp->methodRef('java/lang/System', 'exit', '(I)V'), 1, false);
            $c->return_();
            $c->label('check_failure');
            $c->noteFrame([
                'java/lang/Throwable', '[Ljava/lang/Object;', 'java/lang/Object', 'moggi/rt/Con',
            ]);
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->ldc($cp->string_('ExitFailure'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('not_exit');
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iconst(0);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/Long'));
            $c->invokevirtual($cp->methodRef('java/lang/Long', 'longValue', '()J'), 0, true);
            $c->l2i();
            $c->invokestatic($cp->methodRef('java/lang/System', 'exit', '(I)V'), 1, false);
            $c->return_();
            $c->label('not_exit');
            $c->noteFrame(['java/lang/Throwable', 'top', 'top', 'top']);
            $c->getstatic($cp->fieldRef('java/lang/System', 'err', 'Ljava/io/PrintStream;'));
            $c->aload(0);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'formatExceptionReport', '(Ljava/lang/Throwable;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->invokevirtual($cp->methodRef('java/io/PrintStream', 'print', '(Ljava/lang/String;)V'), 1, false);
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('java/lang/System', 'exit', '(I)V'), 1, false);
            $c->return_();
        }
    );
}

function buildRTClass(): string
{
    $b = new ClassBuilder('moggi/rt/RT');

    addRtLogicalExceptionMethods($b);

    $b->addMethod(
        'identical',
        '(Ljava/lang/Object;Ljava/lang/Object;)Z',
        0x0009,
        2,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->if_acmpne('notSame');
            $c->iconst(1);
            $c->ireturn();
            $c->label('notSame');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->iconst(0);
            $c->ireturn();
        },
    );

    $b->addMethod(
        'apply',
        '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        8,
        ['java/lang/Object', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/Partial'));
            $c->ifeq('tryTopLevel');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;']);
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/Partial'));
            $c->astore(2);
            $c->goto_('havePartial');

            $c->label('tryTopLevel');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;']);
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/TopLevelFn'));
            $c->ifeq('tryFn');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;']);
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/TopLevelFn'));
            $c->astore(3);
            $c->new_($cp->class_('moggi/rt/Partial'));
            $c->dup();
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/TopLevelFn', 'arity', 'I'));
            $c->aload(3);
            $c->iconst(0);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->invokespecial($cp->methodRef('moggi/rt/Partial', '<init>', '(ILmoggi/rt/Fn;[Ljava/lang/Object;)V'), 3, false);
            $c->astore(2);
            $c->goto_('havePartial');

            $c->label('tryFn');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;']);
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/Fn'));
            $c->ifeq('fail');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;']);
            $c->aload(1);
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/Fn'));
            $c->swap();
            $c->invokeinterface($cp->ifaceMethodRef('moggi/rt/Fn', 'invoke', '([Ljava/lang/Object;)Ljava/lang/Object;'), 1, true);
            $c->areturn();

            $c->label('havePartial');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'moggi/rt/Partial']);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'arity', 'I'));
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'args', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->isub();
            $c->istore(3);
            $c->aload(1);
            $c->arraylength();
            $c->istore(4);
            $c->iload(4);
            $c->iload(3);
            $c->if_icmpge('enoughArgs');
            $c->new_($cp->class_('moggi/rt/Partial'));
            $c->dup();
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'arity', 'I'));
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'target', 'Lmoggi/rt/Fn;'));
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'args', '[Ljava/lang/Object;'));
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'concatArgs', '([Ljava/lang/Object;[Ljava/lang/Object;)[Ljava/lang/Object;'), 2, true);
            $c->invokespecial($cp->methodRef('moggi/rt/Partial', '<init>', '(ILmoggi/rt/Fn;[Ljava/lang/Object;)V'), 3, false);
            $c->areturn();

            $c->label('enoughArgs');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'moggi/rt/Partial', 'int', 'int']);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'args', '[Ljava/lang/Object;'));
            $c->aload(1);
            $c->iload(3);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'concatTake', '([Ljava/lang/Object;[Ljava/lang/Object;I)[Ljava/lang/Object;'), 3, true);
            $c->astore(5);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'target', 'Lmoggi/rt/Fn;'));
            $c->aload(5);
            $c->invokeinterface($cp->ifaceMethodRef('moggi/rt/Fn', 'invoke', '([Ljava/lang/Object;)Ljava/lang/Object;'), 1, true);
            $c->astore(6);
            $c->iload(4);
            $c->iload(3);
            $c->if_icmpne('applyRest');
            $c->aload(6);
            $c->areturn();

            $c->label('applyRest');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'moggi/rt/Partial', 'int', 'int', '[Ljava/lang/Object;', 'java/lang/Object']);
            $c->aload(6);
            $c->aload(1);
            $c->iload(3);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'dropArgs', '([Ljava/lang/Object;I)[Ljava/lang/Object;'), 2, true);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->areturn();

            $c->label('fail');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;']);
            $c->new_($cp->class_('java/lang/IllegalArgumentException'));
            $c->dup();
            $c->ldc($cp->string_('RT.apply: not a Fn or Partial'));
            $c->invokespecial($cp->methodRef('java/lang/IllegalArgumentException', '<init>', '(Ljava/lang/String;)V'), 1, false);
            $c->athrow();
        }
    );

    $b->addMethod(
        'apply1',
        '(Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        5,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $object = $cp->class_('java/lang/Object');
            $partial = $cp->class_('moggi/rt/Partial');

            $c->aload(0);
            $c->instanceof_($partial);
            $c->ifeq('general');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->checkcast($partial);
            $c->astore(2);

            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'arity', 'I'));
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'args', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->isub();
            $c->istore(3);

            $c->iload(3);
            $c->iconst(1);
            $c->if_icmplt('general');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Partial', 'int']);

            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'args', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->iconst(1);
            $c->iadd();
            $c->anewarray($object);
            $c->astore(4);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'args', '[Ljava/lang/Object;'));
            $c->iconst(0);
            $c->aload(4);
            $c->iconst(0);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'args', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->invokestatic($cp->methodRef('java/lang/System', 'arraycopy', '(Ljava/lang/Object;ILjava/lang/Object;II)V'), 5, false);
            $c->aload(4);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'args', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->aload(1);
            $c->aastore();

            $c->iload(3);
            $c->iconst(1);
            $c->if_icmpne('extend');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Partial', 'int', '[Ljava/lang/Object;']);

            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'target', 'Lmoggi/rt/Fn;'));
            $c->aload(4);
            $c->invokeinterface($cp->ifaceMethodRef('moggi/rt/Fn', 'invoke', '([Ljava/lang/Object;)Ljava/lang/Object;'), 1, true);
            $c->areturn();

            $c->label('extend');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Partial', 'int', '[Ljava/lang/Object;']);
            $c->new_($partial);
            $c->dup();
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'arity', 'I'));
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Partial', 'target', 'Lmoggi/rt/Fn;'));
            $c->aload(4);
            $c->invokespecial($cp->methodRef('moggi/rt/Partial', '<init>', '(ILmoggi/rt/Fn;[Ljava/lang/Object;)V'), 3, false);
            $c->areturn();

            $c->label('general');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->iconst(1);
            $c->anewarray($object);
            $c->dup();
            $c->iconst(0);
            $c->aload(1);
            $c->aastore();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'concatArgs',
        '([Ljava/lang/Object;[Ljava/lang/Object;)[Ljava/lang/Object;',
        0x0009,
        4,
        ['[Ljava/lang/Object;', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->arraylength();
            $c->aload(1);
            $c->arraylength();
            $c->iadd();
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->astore(2);
            $c->aload(0);
            $c->iconst(0);
            $c->aload(2);
            $c->iconst(0);
            $c->aload(0);
            $c->arraylength();
            $c->invokestatic($cp->methodRef('java/lang/System', 'arraycopy', '(Ljava/lang/Object;ILjava/lang/Object;II)V'), 5, false);
            $c->aload(1);
            $c->iconst(0);
            $c->aload(2);
            $c->aload(0);
            $c->arraylength();
            $c->aload(1);
            $c->arraylength();
            $c->invokestatic($cp->methodRef('java/lang/System', 'arraycopy', '(Ljava/lang/Object;ILjava/lang/Object;II)V'), 5, false);
            $c->aload(2);
            $c->areturn();
        }
    );

    $b->addMethod(
        'concatTake',
        '([Ljava/lang/Object;[Ljava/lang/Object;I)[Ljava/lang/Object;',
        0x0009,
        4,
        ['[Ljava/lang/Object;', '[Ljava/lang/Object;', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->arraylength();
            $c->iload(2);
            $c->iadd();
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->astore(3);
            $c->aload(0);
            $c->iconst(0);
            $c->aload(3);
            $c->iconst(0);
            $c->aload(0);
            $c->arraylength();
            $c->invokestatic($cp->methodRef('java/lang/System', 'arraycopy', '(Ljava/lang/Object;ILjava/lang/Object;II)V'), 5, false);
            $c->aload(1);
            $c->iconst(0);
            $c->aload(3);
            $c->aload(0);
            $c->arraylength();
            $c->iload(2);
            $c->invokestatic($cp->methodRef('java/lang/System', 'arraycopy', '(Ljava/lang/Object;ILjava/lang/Object;II)V'), 5, false);
            $c->aload(3);
            $c->areturn();
        }
    );

    $b->addMethod(
        'dropArgs',
        '([Ljava/lang/Object;I)[Ljava/lang/Object;',
        0x0009,
        3,
        ['[Ljava/lang/Object;', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->iload(1);
            $c->aload(0);
            $c->arraylength();
            $c->invokestatic($cp->methodRef('java/util/Arrays', 'copyOfRange', '([Ljava/lang/Object;II)[Ljava/lang/Object;'), 3, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'dictMethod',
        '(Ljava/lang/Object;Ljava/lang/String;)Ljava/lang/Object;',
        0x0009,
        2,
        ['java/lang/Object', 'java/lang/String'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/Dict'));
            $c->aload(1);
            $c->invokevirtual($cp->methodRef('moggi/rt/Dict', 'lookup', '(Ljava/lang/String;)Ljava/lang/Object;'), 1, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'dictCall',
        '(Ljava/lang/Object;Ljava/lang/String;[Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        3,
        ['java/lang/Object', 'java/lang/String', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'dictMethod', '(Ljava/lang/Object;Ljava/lang/String;)Ljava/lang/Object;'), 2, true);
            $c->aload(2);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'cons',
        '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;',
        0x0009,
        2,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/MList'));
            $c->dup();
            $c->aload(0);
            $c->aload(1);
            $c->checkcast($cp->class_('moggi/rt/MList'));
            $c->invokespecial($cp->methodRef('moggi/rt/MList', '<init>', '(Ljava/lang/Object;Lmoggi/rt/MList;)V'), 2, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'listAppend',
        '(Lmoggi/rt/MList;Lmoggi/rt/MList;)Lmoggi/rt/MList;',
        0x0009,
        4,
        ['moggi/rt/MList', 'moggi/rt/MList'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->ifnonnull('append_loop');
            $c->noteFrame(['moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(1);
            $c->areturn();

            $c->label('append_loop');
            $c->noteFrame(['moggi/rt/MList', 'moggi/rt/MList']);
            $c->aconst_null();
            $c->astore(2);
            $c->aload(0);
            $c->astore(3);

            $c->label('append_scan');
            $c->noteFrame(['moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(3);
            $c->ifnull('append_rebuild');
            $c->noteFrame(['moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'head', 'Ljava/lang/Object;'));
            $c->aload(2);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'cons', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;'), 2, true);
            $c->astore(2);
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'tail', 'Lmoggi/rt/MList;'));
            $c->astore(3);
            $c->goto_('append_scan');

            $c->label('append_rebuild');
            $c->noteFrame(['moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(1);
            $c->astore(3);

            $c->label('append_emit');
            $c->noteFrame(['moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(2);
            $c->ifnull('append_done');
            $c->noteFrame(['moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'head', 'Ljava/lang/Object;'));
            $c->aload(3);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'cons', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;'), 2, true);
            $c->astore(3);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'tail', 'Lmoggi/rt/MList;'));
            $c->astore(2);
            $c->goto_('append_emit');

            $c->label('append_done');
            $c->noteFrame(['moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(3);
            $c->areturn();
        }
    );

    $b->addMethod(
        'valueEq',
        '(Ljava/lang/Object;Ljava/lang/Object;)Z',
        0x0009,
        6,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->if_acmpne('ve_not_same');
            $c->iconst(1);
            $c->ireturn();

            $c->label('ve_not_same');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->ifnonnull('ve_left_some');
            $c->iconst(0);
            $c->ireturn();

            $c->label('ve_left_some');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(1);
            $c->ifnonnull('ve_right_some');
            $c->iconst(0);
            $c->ireturn();

            $c->label('ve_right_some');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/MList'));
            $c->ifeq('ve_not_list');
            $c->aload(1);
            $c->instanceof_($cp->class_('moggi/rt/MList'));
            $c->ifeq('ve_not_list');
            $c->aload(0);
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'listEq', '(Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Boolean;'), 2, true);
            $c->invokevirtual($cp->methodRef('java/lang/Boolean', 'booleanValue', '()Z'), 0, true);
            $c->ireturn();

            $c->label('ve_not_list');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/Con'));
            $c->ifeq('ve_not_con');
            $c->aload(1);
            $c->instanceof_($cp->class_('moggi/rt/Con'));
            $c->ifeq('ve_not_con');
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(2);
            $c->aload(1);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(3);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('ve_false');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->if_icmpne('ve_false');
            $c->iconst(0);
            $c->istore(4);
            $c->label('ve_field_loop');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con', 'int']);
            $c->iload(4);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->if_icmpge('ve_true');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iload(4);
            $c->aaload();
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iload(4);
            $c->aaload();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'valueEq', '(Ljava/lang/Object;Ljava/lang/Object;)Z'), 2, true);
            $c->ifeq('ve_false');
            $c->iinc(4, 1);
            $c->goto_('ve_field_loop');

            $c->label('ve_true');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con', 'int']);
            $c->iconst(1);
            $c->ireturn();

            $c->label('ve_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->iconst(0);
            $c->ireturn();

            $c->label('ve_not_con');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('ve_fallback');
            $c->aload(1);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('ve_fallback');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(2);
            $c->aload(1);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(3);
            $c->aload(2);
            $c->arraylength();
            $c->istore(4);
            $c->aload(3);
            $c->arraylength();
            $c->istore(5);
            $c->iload(4);
            $c->iload(5);
            $c->if_icmpne('ve_tuple_false');
            $c->iconst(0);
            $c->istore(4);
            $c->label('ve_tuple_loop');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', '[Ljava/lang/Object;', '[Ljava/lang/Object;', 'int', 'int']);
            $c->iload(4);
            $c->aload(2);
            $c->arraylength();
            $c->if_icmpge('ve_tuple_true');
            $c->aload(2);
            $c->iload(4);
            $c->aaload();
            $c->aload(3);
            $c->iload(4);
            $c->aaload();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'valueEq', '(Ljava/lang/Object;Ljava/lang/Object;)Z'), 2, true);
            $c->ifeq('ve_tuple_false');
            $c->iinc(4, 1);
            $c->goto_('ve_tuple_loop');

            $c->label('ve_tuple_true');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', '[Ljava/lang/Object;', '[Ljava/lang/Object;', 'int', 'int']);
            $c->iconst(1);
            $c->ireturn();

            $c->label('ve_tuple_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', '[Ljava/lang/Object;', '[Ljava/lang/Object;', 'int', 'int']);
            $c->iconst(0);
            $c->ireturn();

            $c->label('ve_fallback');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->aload(1);
            $c->invokestatic($cp->methodRef('java/util/Objects', 'equals', '(Ljava/lang/Object;Ljava/lang/Object;)Z'), 2, true);
            $c->ireturn();
        }
    );

    $b->addMethod(
        'listEq',
        '(Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Boolean;',
        0x0009,
        4,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->astore(2);
            $c->aload(1);
            $c->astore(3);

            $c->label('eq_loop');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->aload(2);
            $c->ifnonnull('eq_left_some');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->aload(3);
            $c->ifnonnull('eq_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->areturn();

            $c->label('eq_left_some');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->aload(3);
            $c->ifnull('eq_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->aload(2);
            $c->checkcast($cp->class_('moggi/rt/MList'));
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'head', 'Ljava/lang/Object;'));
            $c->aload(3);
            $c->checkcast($cp->class_('moggi/rt/MList'));
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'head', 'Ljava/lang/Object;'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'valueEq', '(Ljava/lang/Object;Ljava/lang/Object;)Z'), 2, true);
            $c->ifeq('eq_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->aload(2);
            $c->checkcast($cp->class_('moggi/rt/MList'));
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'tail', 'Lmoggi/rt/MList;'));
            $c->astore(2);
            $c->aload(3);
            $c->checkcast($cp->class_('moggi/rt/MList'));
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'tail', 'Lmoggi/rt/MList;'));
            $c->astore(3);
            $c->goto_('eq_loop');

            $c->label('eq_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->iconst(0);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'orderingFromInt',
        '(I)Lmoggi/rt/Con;',
        0x0009,
        2,
        ['int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iload(0);
            $c->iflt('lt');
            $c->iload(0);
            $c->ifne('gt');
            $c->ldc($cp->string_('EQ'));
            $c->goto_('mk');
            $c->label('lt');
            $c->noteFrame(['int']);
            $c->ldc($cp->string_('LT'));
            $c->goto_('mk');
            $c->label('gt');
            $c->noteFrame(['int']);
            $c->ldc($cp->string_('GT'));
            $c->label('mk');
            $c->noteFrame(['int'], ['java/lang/String']);
            $c->iconst(0);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'con', '(Ljava/lang/String;[Ljava/lang/Object;)Lmoggi/rt/Con;'), 2, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'orderingToInt',
        '(Lmoggi/rt/Con;)I',
        0x0009,
        2,
        ['moggi/rt/Con'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->astore(1);
            $c->aload(1);
            $c->ldc($cp->string_('LT'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('not_lt');
            $c->iconst(-1);
            $c->ireturn();
            $c->label('not_lt');
            $c->noteFrame(['moggi/rt/Con', 'java/lang/String']);
            $c->aload(1);
            $c->ldc($cp->string_('GT'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('eq');
            $c->iconst(1);
            $c->ireturn();
            $c->label('eq');
            $c->noteFrame(['moggi/rt/Con', 'java/lang/String']);
            $c->iconst(0);
            $c->ireturn();
        }
    );

    $b->addMethod(
        'isOrderingCon',
        '(Lmoggi/rt/Con;)Z',
        0x0009,
        2,
        ['moggi/rt/Con'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->astore(1);
            $c->aload(1);
            $c->ldc($cp->string_('LT'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifne('yes');
            $c->aload(1);
            $c->ldc($cp->string_('EQ'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifne('yes');
            $c->aload(1);
            $c->ldc($cp->string_('GT'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifne('yes');
            $c->iconst(0);
            $c->ireturn();
            $c->label('yes');
            $c->noteFrame(['moggi/rt/Con', 'java/lang/String']);
            $c->iconst(1);
            $c->ireturn();
        }
    );

    $b->addMethod(
        'valueCompare',
        '(Ljava/lang/Object;Ljava/lang/Object;)I',
        0x0009,
        6,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->if_acmpne('not_same');
            $c->iconst(0);
            $c->ireturn();

            $c->label('not_same');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->ifnonnull('left_some');
            $c->iconst(-1);
            $c->ireturn();

            $c->label('left_some');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(1);
            $c->ifnonnull('right_some');
            $c->iconst(1);
            $c->ireturn();

            $c->label('right_some');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/MList'));
            $c->ifeq('not_list');
            $c->aload(1);
            $c->instanceof_($cp->class_('moggi/rt/MList'));
            $c->ifeq('not_list');
            $c->aload(0);
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'listCompare', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/Con;'), 2, true);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingToInt', '(Lmoggi/rt/Con;)I'), 1, true);
            $c->ireturn();

            $c->label('not_list');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/Con'));
            $c->ifeq('not_con');
            $c->aload(1);
            $c->instanceof_($cp->class_('moggi/rt/Con'));
            $c->ifeq('not_con');
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(2);
            $c->aload(1);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(3);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('tags_differ');
            $c->iconst(0);
            $c->istore(4);
            $c->goto_('same_tag');

            $c->label('tags_differ');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con']);
            $c->aload(2);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'isOrderingCon', '(Lmoggi/rt/Con;)Z'), 1, true);
            $c->ifeq('lex_tags');
            $c->aload(3);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'isOrderingCon', '(Lmoggi/rt/Con;)Z'), 1, true);
            $c->ifeq('lex_tags');
            $c->aload(2);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingToInt', '(Lmoggi/rt/Con;)I'), 1, true);
            $c->aload(3);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingToInt', '(Lmoggi/rt/Con;)I'), 1, true);
            $c->isub();
            $c->ireturn();

            $c->label('lex_tags');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con']);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'compareTo', '(Ljava/lang/String;)I'), 1, true);
            $c->ireturn();

            $c->label('same_tag');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con', 'int']);
            $c->iconst(0);
            $c->istore(5);
            $c->label('field_loop');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con', 'int', 'int']);
            $c->iload(5);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->if_icmpge('fields_done');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iload(5);
            $c->aaload();
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iload(5);
            $c->aaload();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'valueCompare', '(Ljava/lang/Object;Ljava/lang/Object;)I'), 2, true);
            $c->istore(4);
            $c->iload(4);
            $c->ifeq('field_next');
            $c->iload(4);
            $c->ireturn();
            $c->label('field_next');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con', 'int', 'int']);
            $c->iinc(5, 1);
            $c->goto_('field_loop');
            $c->label('fields_done');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con', 'int', 'int']);
            $c->iconst(0);
            $c->ireturn();

            $c->label('not_con');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('vc_not_tuple');
            $c->aload(1);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('vc_not_tuple');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(2);
            $c->aload(1);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(3);
            $c->iconst(0);
            $c->istore(4);
            $c->iconst(0);
            $c->istore(5);
            $c->label('vc_tup_loop');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', '[Ljava/lang/Object;', '[Ljava/lang/Object;', 'int', 'int']);
            $c->iload(5);
            $c->aload(2);
            $c->arraylength();
            $c->if_icmpge('vc_tup_lendiff');
            $c->iload(5);
            $c->aload(3);
            $c->arraylength();
            $c->if_icmpge('vc_tup_lendiff');
            $c->aload(2);
            $c->iload(5);
            $c->aaload();
            $c->aload(3);
            $c->iload(5);
            $c->aaload();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'valueCompare', '(Ljava/lang/Object;Ljava/lang/Object;)I'), 2, true);
            $c->istore(4);
            $c->iload(4);
            $c->ifeq('vc_tup_next');
            $c->iload(4);
            $c->ireturn();
            $c->label('vc_tup_next');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', '[Ljava/lang/Object;', '[Ljava/lang/Object;', 'int', 'int']);
            $c->iinc(5, 1);
            $c->goto_('vc_tup_loop');
            $c->label('vc_tup_lendiff');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', '[Ljava/lang/Object;', '[Ljava/lang/Object;', 'int', 'int']);
            $c->aload(2);
            $c->arraylength();
            $c->aload(3);
            $c->arraylength();
            $c->isub();
            $c->ireturn();
            $c->label('vc_not_tuple');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->instanceof_($cp->class_('java/lang/Comparable'));
            $c->ifeq('fallback');
            $c->aload(0);
            $c->checkcast($cp->class_('java/lang/Comparable'));
            $c->aload(1);
            $c->invokeinterface($cp->ifaceMethodRef('java/lang/Comparable', 'compareTo', '(Ljava/lang/Object;)I'), 1, true);
            $c->ireturn();

            $c->label('fallback');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->aload(1);
            $c->invokestatic($cp->methodRef('java/util/Objects', 'equals', '(Ljava/lang/Object;Ljava/lang/Object;)Z'), 2, true);
            $c->ifeq('fallback_gt');
            $c->iconst(0);
            $c->ireturn();
            $c->label('fallback_gt');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->iconst(1);
            $c->ireturn();
        }
    );

    $b->addMethod(
        'listCompare',
        '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/Con;',
        0x0009,
        5,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->astore(2);
            $c->aload(1);
            $c->astore(3);

            $c->label('cmp_loop');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->aload(2);
            $c->ifnonnull('left_some');
            $c->aload(3);
            $c->ifnonnull('right_only');
            $c->iconst(0);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingFromInt', '(I)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();

            $c->label('right_only');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->iconst(-1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingFromInt', '(I)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();

            $c->label('left_some');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->aload(3);
            $c->ifnonnull('both_some');
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingFromInt', '(I)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();

            $c->label('both_some');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object']);
            $c->aload(2);
            $c->checkcast($cp->class_('moggi/rt/MList'));
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'head', 'Ljava/lang/Object;'));
            $c->aload(3);
            $c->checkcast($cp->class_('moggi/rt/MList'));
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'head', 'Ljava/lang/Object;'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'valueCompare', '(Ljava/lang/Object;Ljava/lang/Object;)I'), 2, true);
            $c->istore(4);
            $c->iload(4);
            $c->ifeq('heads_eq');
            $c->iload(4);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingFromInt', '(I)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();

            $c->label('heads_eq');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'int']);
            $c->aload(2);
            $c->checkcast($cp->class_('moggi/rt/MList'));
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'tail', 'Lmoggi/rt/MList;'));
            $c->astore(2);
            $c->aload(3);
            $c->checkcast($cp->class_('moggi/rt/MList'));
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'tail', 'Lmoggi/rt/MList;'));
            $c->astore(3);
            $c->goto_('cmp_loop');
        }
    );

    $b->addMethod(
        'maybeCompare',
        '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/Con;',
        0x0009,
        6,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(2);
            $c->aload(1);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(3);

            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->ldc($cp->string_('Nothing'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->istore(4);
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->ldc($cp->string_('Nothing'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->istore(5);

            $c->iload(4);
            $c->ifeq('left_just');
            $c->iload(5);
            $c->ifeq('left_nothing_right_just');
            $c->iconst(0);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingFromInt', '(I)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();

            $c->label('left_nothing_right_just');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con', 'int', 'int']);
            $c->iconst(-1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingFromInt', '(I)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();

            $c->label('left_just');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con', 'int', 'int']);
            $c->iload(5);
            $c->ifeq('both_just');
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingFromInt', '(I)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();

            $c->label('both_just');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con', 'int', 'int']);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iconst(0);
            $c->aaload();
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iconst(0);
            $c->aaload();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'valueCompare', '(Ljava/lang/Object;Ljava/lang/Object;)I'), 2, true);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'orderingFromInt', '(I)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'maybeEq',
        '(Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Boolean;',
        0x0009,
        4,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->if_acmpne('maybeCompare#');
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->areturn();

            $c->label('maybeCompare#');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(0);
            $c->ifnull('maybe_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->aload(1);
            $c->ifnull('maybe_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);

            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(2);
            $c->aload(1);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(3);

            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('maybe_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con']);

            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->if_icmpne('maybe_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con']);

            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->ifne('maybe_just');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con']);
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->areturn();

            $c->label('maybe_just');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'moggi/rt/Con', 'moggi/rt/Con']);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iconst(0);
            $c->aaload();
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iconst(0);
            $c->aaload();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'valueEq', '(Ljava/lang/Object;Ljava/lang/Object;)Z'), 2, true);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->areturn();

            $c->label('maybe_false');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->iconst(0);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'boxInt',
        '(J)Ljava/lang/Long;',
        0x0009,
        2,
        ['long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'valueOf', '(J)Ljava/lang/Long;'), 2, 1);
            $c->areturn();
        }
    );

    $b->addMethod(
        'unboxInt',
        '(Ljava/lang/Object;)J',
        0x0009,
        2,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->checkcast($cp->class_('java/lang/Long'));
            $c->invokevirtual($cp->methodRef('java/lang/Long', 'longValue', '()J'), 0, 2);
            $c->lreturn();
        }
    );

    $b->addMethod(
        'ioRun',
        '(Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        1,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->ifnull('nullAction');
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/IO'));
            $c->getfield($cp->fieldRef('moggi/rt/IO', 'action', 'Ljava/lang/Object;'));
            $c->iconst(0);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->areturn();
            $c->label('nullAction');
            $c->noteFrame(['java/lang/Object']);
            $c->aconst_null();
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionWrap',
        '(Ljava/lang/String;Ljava/lang/String;Ljava/lang/String;Ljava/lang/String;Ljava/lang/Object;Ljava/lang/Object;)[Ljava/lang/Object;',
        0x0009,
        7,
        ['java/lang/String', 'java/lang/String', 'java/lang/String', 'java/lang/String', 'java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iconst(10);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->ldc($cp->string_('__se'));
            $c->aastore();
            $c->dup();
            $c->iconst(1);
            $c->aload(0);
            $c->aastore();
            $c->dup();
            $c->iconst(2);
            $c->aload(4);
            $c->aastore();
            $c->dup();
            $c->iconst(3);
            $c->aload(1);
            $c->aastore();
            $c->dup();
            $c->iconst(6);
            $c->aload(2);
            $c->aastore();
            $c->dup();
            $c->iconst(7);
            $c->aload(3);
            $c->aastore();
            $c->dup();
            $c->iconst(9);
            $c->aload(5);
            $c->aastore();
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionBacktraceDesired',
        '(Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        4,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('default_true');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(1);
            $c->arraylength();
            $c->iconst(10);
            $c->if_icmplt('default_true');
            $c->aload(1);
            $c->iconst(9);
            $c->aaload();
            $c->astore(2);
            $c->aload(2);
            $c->ifnull('default_true');
            $c->aload(2);
            $c->areturn();
            $c->label('default_true');
            $c->noteFrame(['java/lang/Object']);
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionContext',
        '(Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        3,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aconst_null();
            $c->astore(1);
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('nothing');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(1);
            $c->arraylength();
            $c->iconst(6);
            $c->if_icmplt('nothing');
            $c->aload(1);
            $c->iconst(5);
            $c->aaload();
            $c->astore(2);
            $c->aload(2);
            $c->ifnull('nothing');
            $c->ldc($cp->string_('Just'));
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(2);
            $c->aastore();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'con', '(Ljava/lang/String;[Ljava/lang/Object;)Lmoggi/rt/Con;'), 2, true);
            $c->areturn();
            $c->label('nothing');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;']);
            $c->ldc($cp->string_('Nothing'));
            $c->iconst(0);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'con', '(Ljava/lang/String;[Ljava/lang/Object;)Lmoggi/rt/Con;'), 2, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionAddContext',
        '(Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;)[Ljava/lang/Object;',
        0x0009,
        6,
        ['java/lang/Object', 'java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(2);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(3);
            $c->aload(3);
            $c->iconst(10);
            $c->invokestatic($cp->methodRef('java/util/Arrays', 'copyOf', '([Ljava/lang/Object;I)[Ljava/lang/Object;'), 2, true);
            $c->astore(4);
            $c->aload(4);
            $c->iconst(5);
            $c->aload(0);
            $c->aastore();
            $c->aload(4);
            $c->iconst(8);
            $c->aload(1);
            $c->aastore();
            $c->aload(4);
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionClearContext',
        '(Ljava/lang/Object;)[Ljava/lang/Object;',
        0x0009,
        4,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('not_array');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(1);
            $c->iconst(10);
            $c->invokestatic($cp->methodRef('java/util/Arrays', 'copyOf', '([Ljava/lang/Object;I)[Ljava/lang/Object;'), 2, true);
            $c->astore(2);
            $c->aload(2);
            $c->iconst(5);
            $c->aconst_null();
            $c->aastore();
            $c->aload(2);
            $c->iconst(8);
            $c->aconst_null();
            $c->aastore();
            $c->aload(2);
            $c->areturn();

            $c->label('as_is');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;']);
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->areturn();

            $c->label('not_array');
            $c->noteFrame(['java/lang/Object']);
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionUnwrap',
        '(Ljava/lang/String;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        4,
        ['java/lang/String', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(1);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('nothing');
            $c->aload(1);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(2);
            $c->aload(2);
            $c->arraylength();
            $c->iconst(3);
            $c->if_icmplt('nothing');
            $c->aload(2);
            $c->iconst(0);
            $c->aaload();
            $c->ldc($cp->string_('__se'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('nothing');
            $c->aload(2);
            $c->iconst(1);
            $c->aaload();
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('nothing');

            $c->ldc($cp->string_('Just'));
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(2);
            $c->iconst(2);
            $c->aaload();
            $c->aastore();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'con', '(Ljava/lang/String;[Ljava/lang/Object;)Lmoggi/rt/Con;'), 2, true);
            $c->areturn();

            $c->label('nothing');
            $c->noteFrame(['java/lang/String', 'java/lang/Object', 'top']);
            $c->ldc($cp->string_('Nothing'));
            $c->iconst(0);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'con', '(Ljava/lang/String;[Ljava/lang/Object;)Lmoggi/rt/Con;'), 2, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionDisplay',
        '(Ljava/lang/Object;)Ljava/lang/String;',
        0x0009,
        4,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('fallback');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(1);
            $c->arraylength();
            $c->iconst(3);
            $c->if_icmplt('fallback');
            $c->aload(1);
            $c->iconst(0);
            $c->aaload();
            $c->ldc($cp->string_('__se'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('fallback');

            $c->aload(1);
            $c->arraylength();
            $c->iconst(4);
            $c->if_icmplt('from_payload');
            $c->aload(1);
            $c->iconst(3);
            $c->aaload();
            $c->ifnull('from_payload');
            $c->aload(1);
            $c->iconst(3);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();

            $c->label('from_payload');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'top', 'top']);
            $c->aload(1);
            $c->iconst(1);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->astore(2);
            $c->aload(1);
            $c->iconst(2);
            $c->aaload();
            $c->astore(3);
            $c->aload(2);
            $c->aload(3);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'exceptionDisplayMessage', '(Ljava/lang/String;Ljava/lang/Object;)Ljava/lang/String;'),
                2,
                true,
            );
            $c->areturn();

            $c->label('fallback');
            $c->noteFrame(['java/lang/Object', 'top', 'top', 'top']);
            $c->ldc($cp->string_('SomeException'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionShow',
        '(Ljava/lang/Object;)Ljava/lang/String;',
        0x0009,
        4,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('not_array');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(1);
            $c->arraylength();
            $c->iconst(7);
            $c->if_icmplt('fallback');
            $c->aload(1);
            $c->iconst(6);
            $c->aaload();
            $c->instanceof_($cp->class_('java/lang/String'));
            $c->ifeq('fallback');
            $c->aload(1);
            $c->iconst(6);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();

            $c->label('fallback');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'top']);
            $c->aload(0);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'exceptionDisplay', '(Ljava/lang/Object;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->areturn();

            $c->label('not_array');
            $c->noteFrame(['java/lang/Object']);
            $c->aload(0);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'exceptionDisplay', '(Ljava/lang/Object;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionType',
        '(Ljava/lang/Object;)Ljava/lang/String;',
        0x0009,
        4,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('not_array');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(1);
            $c->arraylength();
            $c->iconst(8);
            $c->if_icmplt('tag_fallback');
            $c->aload(1);
            $c->iconst(7);
            $c->aaload();
            $c->instanceof_($cp->class_('java/lang/String'));
            $c->ifeq('tag_fallback');
            $c->aload(1);
            $c->iconst(7);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->astore(2);
            $c->aload(2);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'isEmpty', '()Z'), 0, true);
            $c->ifne('tag_fallback');
            $c->aload(2);
            $c->areturn();

            $c->label('tag_fallback');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'top']);
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('no_tag');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(1);
            $c->arraylength();
            $c->iconst(2);
            $c->if_icmplt('no_tag');
            $c->aload(1);
            $c->iconst(1);
            $c->aaload();
            $c->instanceof_($cp->class_('java/lang/String'));
            $c->ifeq('no_tag');
            $c->aload(1);
            $c->iconst(1);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();

            $c->label('no_tag');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'top']);
            $c->ldc($cp->string_('SomeException'));
            $c->areturn();

            $c->label('not_array');
            $c->noteFrame(['java/lang/Object']);
            $c->ldc($cp->string_('SomeException'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionContextDisplay',
        '(Ljava/lang/Object;)Ljava/lang/String;',
        0x0009,
        4,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('not_array');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(1);
            $c->arraylength();
            $c->iconst(9);
            $c->if_icmplt('empty');
            $c->aload(1);
            $c->iconst(8);
            $c->aaload();
            $c->instanceof_($cp->class_('java/lang/String'));
            $c->ifeq('empty');
            $c->aload(1);
            $c->iconst(8);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();

            $c->label('empty');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'top']);
            $c->ldc($cp->string_(''));
            $c->areturn();

            $c->label('not_array');
            $c->noteFrame(['java/lang/Object']);
            $c->ldc($cp->string_(''));
            $c->areturn();
        }
    );

    $b->addMethod(
        'formatExceptionInfo',
        '([Ljava/lang/Object;)Ljava/lang/String;',
        0x0009,
        4,
        ['[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->astore(1);

            $c->aload(1);
            $c->ldc($cp->string_('Uncaught exception '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(0);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'exceptionType', '(Ljava/lang/Object;)Ljava/lang/String;'), 1, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->ldc($cp->string_(":\n\n"));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(0);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'exceptionDisplay', '(Ljava/lang/Object;)Ljava/lang/String;'), 1, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->pop_();

            $c->aload(0);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'exceptionContextDisplay', '(Ljava/lang/Object;)Ljava/lang/String;'),
                1,
                true,
            );
            $c->astore(2);
            $c->aload(2);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'isEmpty', '()Z'), 0, true);
            $c->ifne('done');
            $c->aload(1);
            $c->ldc($cp->string_("\n\n"));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(2);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->pop_();

            $c->label('done');
            $c->noteFrame(['[Ljava/lang/Object;', 'java/lang/StringBuilder', 'java/lang/String']);
            $c->aload(1);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'exceptionDisplayMessage',
        '(Ljava/lang/String;Ljava/lang/Object;)Ljava/lang/String;',
        0x0009,
        4,
        ['java/lang/String', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(1);
            $c->instanceof_($cp->class_('moggi/rt/Con'));
            $c->ifeq('not_con');
            $c->aload(1);
            $c->checkcast($cp->class_('moggi/rt/Con'));
            $c->astore(2);

            $c->aload(0);
            $c->ldc($cp->string_('ErrorCall'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('try_ioe');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'tag', 'Ljava/lang/String;'));
            $c->ldc($cp->string_('ErrorCall'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('try_ioe');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iconst(0);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();

            $c->label('try_ioe');
            $c->noteFrame(['java/lang/String', 'java/lang/Object', 'moggi/rt/Con']);
            $c->aload(0);
            $c->ldc($cp->string_('IOException'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('try_host');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->iconst(4);
            $c->if_icmplt('try_host');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iconst(3);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();

            $c->label('try_host');
            $c->noteFrame(['java/lang/String', 'java/lang/Object', 'moggi/rt/Con']);
            $c->aload(0);
            $c->ldc($cp->string_('HostException'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('tag_fallback');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->iconst(3);
            $c->if_icmplt('host_legacy');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iconst(2);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();
            $c->label('host_legacy');
            $c->noteFrame(['java/lang/String', 'java/lang/Object', 'moggi/rt/Con']);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->arraylength();
            $c->iconst(1);
            $c->if_icmplt('tag_fallback');
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/Con', 'fields', '[Ljava/lang/Object;'));
            $c->iconst(0);
            $c->aaload();
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();

            $c->label('not_con');
            $c->noteFrame(['java/lang/String', 'java/lang/Object']);
            $c->aload(1);
            $c->instanceof_($cp->class_('java/lang/String'));
            $c->ifeq('tag_fallback');
            $c->aload(1);
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();

            $c->label('tag_fallback');
            $c->noteFrame(['java/lang/String', 'java/lang/Object', 'top']);
            $c->aload(0);
            $c->areturn();
        }
    );

    $b->addMethod(
        'throwSomeException',
        '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        5,
        ['java/lang/Object', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $meInit = $cp->methodRef(
                'moggi/rt/MoggiException',
                '<init>',
                '([Ljava/lang/Object;[Ljava/lang/Object;Ljava/lang/Throwable;)V',
            );

            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/MoggiException'));
            $c->ifeq('not_me');
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/MoggiException'));
            $c->athrow();

            $c->label('not_me');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;']);
            $c->aload(0);
            $c->instanceof_($cp->class_('[Ljava/lang/Object;'));
            $c->ifeq('wrap_host');
            $c->aload(0);
            $c->checkcast($cp->class_('[Ljava/lang/Object;'));
            $c->astore(3);
            $c->aload(3);
            $c->arraylength();
            $c->iconst(3);
            $c->if_icmplt('wrap_host');
            $c->aload(3);
            $c->iconst(0);
            $c->aaload();
            $c->ldc($cp->string_('__se'));
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'equals', '(Ljava/lang/Object;)Z'), 1, true);
            $c->ifeq('wrap_host');

            $c->iconst(4);
            $c->aload(3);
            $c->arraylength();
            $c->if_icmpge('fresh_se');
            $c->aload(3);
            $c->iconst(4);
            $c->aaload();
            $c->instanceof_($cp->class_('moggi/rt/MoggiException'));
            $c->ifeq('fresh_se');
            $c->aload(3);
            $c->iconst(4);
            $c->aaload();
            $c->checkcast($cp->class_('moggi/rt/MoggiException'));
            $c->dup();
            $c->aload(3);
            $c->putfield($cp->fieldRef('moggi/rt/MoggiException', 'someException', '[Ljava/lang/Object;'));
            $c->athrow();

            $c->label('fresh_se');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'top', '[Ljava/lang/Object;']);
            $c->new_($cp->class_('moggi/rt/MoggiException'));
            $c->dup();
            $c->aload(3);
            $c->aload(1);
            $c->aconst_null();
            $c->invokespecial($meInit, 3, false);
            $c->athrow();

            $c->label('wrap_host');
            $c->noteFrame(['java/lang/Object', '[Ljava/lang/Object;', 'top', 'top']);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->astore(4);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'getClass', '()Ljava/lang/Class;'), 0, true);
            $c->invokevirtual($cp->methodRef('java/lang/Class', 'getName', '()Ljava/lang/String;'), 0, true);
            $c->astore(2);
            $c->ldc($cp->string_('HostException'));
            $c->iconst(3);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->ldc($cp->string_('jvm'));
            $c->aastore();
            $c->dup();
            $c->iconst(1);
            $c->aload(2);
            $c->aastore();
            $c->dup();
            $c->iconst(2);
            $c->aload(4);
            $c->aastore();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'con', '(Ljava/lang/String;[Ljava/lang/Object;)Lmoggi/rt/Con;'), 2, true);
            $c->astore(4);
            $c->ldc($cp->string_('HostException'));
            $c->aconst_null();
            $c->aconst_null();
            $c->ldc($cp->string_('base:Moggi.IO.Exception.HostException'));
            $c->aload(4);
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'exceptionWrap', '(Ljava/lang/String;Ljava/lang/String;Ljava/lang/String;Ljava/lang/String;Ljava/lang/Object;Ljava/lang/Object;)[Ljava/lang/Object;'),
                6,
                true,
            );
            $c->astore(3);
            $c->new_($cp->class_('moggi/rt/MoggiException'));
            $c->dup();
            $c->aload(3);
            $c->aload(1);
            $c->aconst_null();
            $c->invokespecial($meInit, 3, false);
            $c->athrow();
        }
    );

    $b->addMethod(
        'throwErrorCall',
        '(Ljava/lang/String;[Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        4,
        ['java/lang/String', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->ldc($cp->string_('ErrorCall'));
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(0);
            $c->aastore();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'con', '(Ljava/lang/String;[Ljava/lang/Object;)Lmoggi/rt/Con;'), 2, true);
            $c->astore(2);
            $c->ldc($cp->string_('ErrorCall'));
            $c->aload(0);
            $c->aload(0);
            $c->ldc($cp->string_('base:Moggi.Exception.Type.ErrorCall'));
            $c->aload(2);
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'exceptionWrap', '(Ljava/lang/String;Ljava/lang/String;Ljava/lang/String;Ljava/lang/String;Ljava/lang/Object;Ljava/lang/Object;)[Ljava/lang/Object;'),
                6,
                true,
            );
            $c->astore(2);
            $c->new_($cp->class_('moggi/rt/MoggiException'));
            $c->dup();
            $c->aload(2);
            $c->aload(1);
            $c->aconst_null();
            $c->invokespecial(
                $cp->methodRef(
                    'moggi/rt/MoggiException',
                    '<init>',
                    '([Ljava/lang/Object;[Ljava/lang/Object;Ljava/lang/Throwable;)V',
                ),
                3,
                false,
            );
            $c->athrow();
        }
    );

    $b->addMethod(
        'naturalFromInteger',
        '(Ljava/math/BigInteger;[Ljava/lang/Object;)Ljava/math/BigInteger;',
        0x0009,
        3,
        ['java/math/BigInteger', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/math/BigInteger', 'signum', '()I'), 1, false);
            $c->iflt('natural_negative');
            $c->aload(0);
            $c->areturn();
            $c->label('natural_negative');
            $c->noteFrame(['java/math/BigInteger', '[Ljava/lang/Object;']);
            $c->ldc($cp->string_('arithmetic underflow'));
            $c->aload(1);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'throwErrorCall', '(Ljava/lang/String;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->checkcast($cp->class_('java/math/BigInteger'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'normalizeHostException',
        '(Ljava/lang/Throwable;)[Ljava/lang/Object;',
        0x0009,
        6,
        ['java/lang/Throwable'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->instanceof_($cp->class_('moggi/rt/MoggiException'));
            $c->ifeq('not_me');
            $c->aload(0);
            $c->checkcast($cp->class_('moggi/rt/MoggiException'));
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'someException', '[Ljava/lang/Object;'));
            $c->areturn();

            $c->label('not_me');
            $c->noteFrame(['java/lang/Throwable']);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/Throwable', 'getMessage', '()Ljava/lang/String;'), 0, true);
            $c->astore(1);
            $c->aload(1);
            $c->ifnonnull('have_msg');
            $c->ldc($cp->string_(''));
            $c->astore(1);

            $c->label('have_msg');
            $c->noteFrame(['java/lang/Throwable', 'java/lang/String']);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/Object', 'getClass', '()Ljava/lang/Class;'), 0, true);
            $c->invokevirtual($cp->methodRef('java/lang/Class', 'getName', '()Ljava/lang/String;'), 0, true);
            $c->astore(2);
            $c->ldc($cp->string_('HostException'));
            $c->iconst(3);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->ldc($cp->string_('jvm'));
            $c->aastore();
            $c->dup();
            $c->iconst(1);
            $c->aload(2);
            $c->aastore();
            $c->dup();
            $c->iconst(2);
            $c->aload(1);
            $c->aastore();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'con', '(Ljava/lang/String;[Ljava/lang/Object;)Lmoggi/rt/Con;'), 2, true);
            $c->astore(3);
            $c->ldc($cp->string_('HostException'));
            $c->aconst_null();
            $c->aconst_null();
            $c->ldc($cp->string_('base:Moggi.IO.Exception.HostException'));
            $c->aload(3);
            $c->iconst(1);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'exceptionWrap', '(Ljava/lang/String;Ljava/lang/String;Ljava/lang/String;Ljava/lang/String;Ljava/lang/Object;Ljava/lang/Object;)[Ljava/lang/Object;'),
                6,
                true,
            );
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioCatch',
        '(Lmoggi/rt/IO;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        5,
        ['moggi/rt/IO', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $throwable = $cp->class_('java/lang/Throwable');
            $meInit = $cp->methodRef(
                'moggi/rt/MoggiException',
                '<init>',
                '([Ljava/lang/Object;[Ljava/lang/Object;Ljava/lang/Throwable;)V',
            );
            $c->label('try_start');
            $c->aload(0);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'ioRun', '(Ljava/lang/Object;)Ljava/lang/Object;'), 1, true);
            $c->areturn();
            $c->label('try_end');

            $c->label('handler');
            $c->exception('try_start', 'try_end', 'handler', $throwable);
            $c->assumeStackDelta(1);
            $c->noteFrame(
                ['moggi/rt/IO', 'java/lang/Object'],
                ['java/lang/Throwable'],
            );
            $c->astore(2);
            $c->aload(2);
            $c->instanceof_($cp->class_('moggi/rt/MoggiException'));
            $c->ifeq('wrap');
            $c->aload(2);
            $c->checkcast($cp->class_('moggi/rt/MoggiException'));
            $c->astore(3);
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'someException', '[Ljava/lang/Object;'));
            $c->aload(3);
            $c->invokestatic(
                $cp->methodRef(
                    'moggi/rt/RT',
                    'exceptionAttachWrapper',
                    '([Ljava/lang/Object;Lmoggi/rt/MoggiException;)[Ljava/lang/Object;',
                ),
                2,
                true,
            );
            $c->astore(4);
            $c->goto_('dispatch');

            $c->label('wrap');
            $c->noteFrame(
                ['moggi/rt/IO', 'java/lang/Object', 'java/lang/Throwable'],
            );
            $c->new_($cp->class_('moggi/rt/MoggiException'));
            $c->dup();
            $c->aload(2);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'normalizeHostException', '(Ljava/lang/Throwable;)[Ljava/lang/Object;'),
                1,
                true,
            );
            $c->aconst_null();
            $c->aload(2);
            $c->invokespecial($meInit, 3, false);
            $c->astore(3);
            $c->aload(3);
            $c->getfield($cp->fieldRef('moggi/rt/MoggiException', 'someException', '[Ljava/lang/Object;'));
            $c->aload(3);
            $c->invokestatic(
                $cp->methodRef(
                    'moggi/rt/RT',
                    'exceptionAttachWrapper',
                    '([Ljava/lang/Object;Lmoggi/rt/MoggiException;)[Ljava/lang/Object;',
                ),
                2,
                true,
            );
            $c->astore(4);

            $c->label('dispatch');
            $c->noteFrame(
                ['moggi/rt/IO', 'java/lang/Object', 'java/lang/Throwable', 'moggi/rt/MoggiException', '[Ljava/lang/Object;'],
            );
            $c->aload(1);
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(4);
            $c->aastore();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->checkcast($cp->class_('moggi/rt/IO'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'ioRun', '(Ljava/lang/Object;)Ljava/lang/Object;'), 1, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioFinally',
        '(Lmoggi/rt/IO;Lmoggi/rt/IO;)Ljava/lang/Object;',
        0x0009,
        5,
        ['moggi/rt/IO', 'moggi/rt/IO'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $throwable = $cp->class_('java/lang/Throwable');
            $c->aconst_null();
            $c->astore(2);
            $c->aconst_null();
            $c->astore(3);

            $c->label('try1_start');
            $c->aload(0);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'ioRun', '(Ljava/lang/Object;)Ljava/lang/Object;'), 1, true);
            $c->astore(3);
            $c->goto_('after_try1');
            $c->label('try1_end');

            $c->label('catch1');
            $c->exception('try1_start', 'try1_end', 'catch1', $throwable);
            $c->assumeStackDelta(1);
            $c->noteFrame(
                ['moggi/rt/IO', 'moggi/rt/IO', 'java/lang/Throwable', 'java/lang/Object'],
                ['java/lang/Throwable'],
            );
            $c->astore(2);

            $c->label('after_try1');
            $c->noteFrame(['moggi/rt/IO', 'moggi/rt/IO', 'java/lang/Throwable', 'java/lang/Object']);

            $c->label('try2_start');
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'ioRun', '(Ljava/lang/Object;)Ljava/lang/Object;'), 1, true);
            $c->pop_();
            $c->goto_('after_try2');
            $c->label('try2_end');

            $c->label('catch2');
            $c->exception('try2_start', 'try2_end', 'catch2', $throwable);
            $c->assumeStackDelta(1);
            $c->noteFrame(
                ['moggi/rt/IO', 'moggi/rt/IO', 'java/lang/Throwable', 'java/lang/Object'],
                ['java/lang/Throwable'],
            );
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'normalizeHostException', '(Ljava/lang/Throwable;)[Ljava/lang/Object;'),
                1,
                true,
            );
            $c->aconst_null();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'throwSomeException', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->areturn();

            $c->label('after_try2');
            $c->noteFrame(['moggi/rt/IO', 'moggi/rt/IO', 'java/lang/Throwable', 'java/lang/Object']);
            $c->aload(2);
            $c->ifnull('ok');
            $c->aload(2);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'normalizeHostException', '(Ljava/lang/Throwable;)[Ljava/lang/Object;'),
                1,
                true,
            );
            $c->aconst_null();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'throwSomeException', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->areturn();

            $c->label('ok');
            $c->noteFrame(['moggi/rt/IO', 'moggi/rt/IO', 'java/lang/Throwable', 'java/lang/Object']);
            $c->aload(3);
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioPure',
        '(Ljava/lang/Object;)Lmoggi/rt/IO;',
        0x0009,
        3,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'constFn', '(Ljava/lang/Object;)Lmoggi/rt/Fn;'),
                1,
                true,
            );
            $c->astore(1);
            $c->new_($cp->class_('moggi/rt/IO'));
            $c->dup();
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/IO', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stPure',
        '(Ljava/lang/Object;)Lmoggi/rt/ST;',
        0x0009,
        3,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'constFn', '(Ljava/lang/Object;)Lmoggi/rt/Fn;'),
                1,
                true,
            );
            $c->astore(1);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stBind',
        '(Lmoggi/rt/ST;Ljava/lang/Object;)Lmoggi/rt/ST;',
        0x0009,
        3,
        ['moggi/rt/ST', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/StBindFn'));
            $c->dup();
            $c->aload(0);
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/StBindFn', '<init>', '(Lmoggi/rt/ST;Ljava/lang/Object;)V'), 2, false);
            $c->astore(2);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stRun',
        '(Lmoggi/rt/ST;)Ljava/lang/Object;',
        0x0009,
        1,
        ['moggi/rt/ST'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->ifnull('done');
            $c->noteFrame(['moggi/rt/ST']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ST', 'action', 'Ljava/lang/Object;'));
            $c->iconst(0);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->areturn();
            $c->label('done');
            $c->noteFrame(['moggi/rt/ST']);
            $c->aconst_null();
            $c->areturn();
        }
    );

    $b->addMethod(
        'stToIO',
        '(Lmoggi/rt/ST;)Lmoggi/rt/IO;',
        0x0009,
        3,
        ['moggi/rt/ST'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/IO'));
            $c->dup();
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ST', 'action', 'Ljava/lang/Object;'));
            $c->invokespecial($cp->methodRef('moggi/rt/IO', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioNewRef',
        '(Ljava/lang/Object;)Lmoggi/rt/IORef;',
        0x0009,
        2,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/IORef'));
            $c->dup();
            $c->aload(0);
            $c->invokespecial($cp->methodRef('moggi/rt/IORef', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioReadRef',
        '(Lmoggi/rt/IORef;)Ljava/lang/Object;',
        0x0009,
        1,
        ['moggi/rt/IORef'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/IORef', 'v', 'Ljava/lang/Object;'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioWriteRef',
        '(Lmoggi/rt/IORef;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        3,
        ['moggi/rt/IORef', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->putfield($cp->fieldRef('moggi/rt/IORef', 'v', 'Ljava/lang/Object;'));
            $c->aconst_null();
            $c->areturn();
        }
    );

    $b->addMethod(
        'stNewRef',
        '(Ljava/lang/Object;)Lmoggi/rt/ST;',
        0x0009,
        3,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/NewRefFn'));
            $c->dup();
            $c->aload(0);
            $c->invokespecial($cp->methodRef('moggi/rt/NewRefFn', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->astore(1);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stReadRef',
        '(Lmoggi/rt/STRef;)Lmoggi/rt/ST;',
        0x0009,
        3,
        ['moggi/rt/STRef'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/ReadRefFn'));
            $c->dup();
            $c->aload(0);
            $c->invokespecial($cp->methodRef('moggi/rt/ReadRefFn', '<init>', '(Lmoggi/rt/STRef;)V'), 1, false);
            $c->astore(1);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stWriteRef',
        '(Lmoggi/rt/STRef;Ljava/lang/Object;)Lmoggi/rt/ST;',
        0x0009,
        3,
        ['moggi/rt/STRef', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/WriteRefFn'));
            $c->dup();
            $c->aload(0);
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/WriteRefFn', '<init>', '(Lmoggi/rt/STRef;Ljava/lang/Object;)V'), 2, false);
            $c->astore(2);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'arrCheckedSize',
        '(Ljava/lang/Object;)I',
        0x0009,
        3,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->checkcast($cp->class_('java/lang/Long'));
            $c->invokevirtual($cp->methodRef('java/lang/Long', 'longValue', '()J'), 0, 2);
            $c->lstore(1);
            $c->lload(1);
            $c->lconst(0);
            $c->lcmp();
            $c->iflt('neg');
            $c->lload(1);
            $c->l2i();
            $c->i2l();
            $c->lload(1);
            $c->lcmp();
            $c->ifne('large');
            $c->lload(1);
            $c->l2i();
            $c->ireturn();
            $c->label('neg');
            $c->noteFrame(['java/lang/Object', 'long']);
            $c->lload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrayNegSize', '(J)V'), 2, false);
            $c->iconst(0);
            $c->ireturn();
            $c->label('large');
            $c->noteFrame(['java/lang/Object', 'long']);
            $c->lload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrayTooLarge', '(J)V'), 2, false);
            $c->iconst(0);
            $c->ireturn();
        }
    );

    $b->addMethod(
        'arrOffset',
        '(Ljava/lang/Object;)I',
        0x0009,
        3,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->checkcast($cp->class_('java/lang/Long'));
            $c->invokevirtual($cp->methodRef('java/lang/Long', 'longValue', '()J'), 0, 2);
            $c->l2i();
            $c->ireturn();
        }
    );

    $b->addMethod(
        'arrAllocSlots',
        '(I)[Ljava/lang/Object;',
        0x0009,
        3,
        ['int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iload(0);
            $c->iconst(0);
            $c->if_icmpge('ok');
            $c->iload(0);
            $c->i2l();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrayNegSize', '(J)V'), 2, false);
            $c->aconst_null();
            $c->areturn();
            $c->label('ok');
            $c->noteFrame(['int']);
            $c->iload(0);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->astore(1);
            $c->iconst(0);
            $c->istore(2);
            $c->label('loop');
            $c->noteFrame(['int', '[Ljava/lang/Object;', 'int']);
            $c->iload(2);
            $c->iload(0);
            $c->if_icmpge('done');
            $c->aload(1);
            $c->iload(2);
            $c->new_($cp->class_('moggi/rt/ArrHole'));
            $c->dup();
            $c->invokespecial($cp->methodRef('moggi/rt/ArrHole', '<init>', '()V'), 0, false);
            $c->aastore();
            $c->iload(2);
            $c->iconst(1);
            $c->iadd();
            $c->istore(2);
            $c->goto_('loop');
            $c->label('done');
            $c->noteFrame(['int', '[Ljava/lang/Object;', 'int']);
            $c->aload(1);
            $c->areturn();
        }
    );

    $b->addMethod(
        'arrRangeCheck',
        '(IILjava/lang/String;)V',
        0x0009,
        3,
        ['int', 'int', 'java/lang/String'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iload(1);
            $c->iconst(0);
            $c->if_icmpge('nonneg');
            $c->aload(2);
            $c->iload(1);
            $c->i2l();
            $c->iload(0);
            $c->i2l();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrayRange', '(Ljava/lang/String;JJ)V'), 5, false);
            $c->return_();
            $c->label('nonneg');
            $c->noteFrame(['int', 'int', 'java/lang/String']);
            $c->iload(1);
            $c->iload(0);
            $c->if_icmplt('ok');
            $c->aload(2);
            $c->iload(1);
            $c->i2l();
            $c->iload(0);
            $c->i2l();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrayRange', '(Ljava/lang/String;JJ)V'), 5, false);
            $c->return_();
            $c->label('ok');
            $c->noteFrame(['int', 'int', 'java/lang/String']);
            $c->return_();
        }
    );

    $b->addMethod(
        'arrReadSlot',
        '([Ljava/lang/Object;ILjava/lang/String;)Ljava/lang/Object;',
        0x0009,
        3,
        ['[Ljava/lang/Object;', 'int', 'java/lang/String'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->iload(1);
            $c->aaload();
            $c->dup();
            $c->instanceof_($cp->class_('moggi/rt/ArrHole'));
            $c->ifeq('ok');
            $c->pop_();
            $c->aload(2);
            $c->iload(1);
            $c->i2l();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrayHole', '(Ljava/lang/String;J)V'), 4, false);
            $c->aconst_null();
            $c->areturn();
            $c->label('ok');
            $c->noteFrame(['[Ljava/lang/Object;', 'int', 'java/lang/String'], ['java/lang/Object']);
            $c->areturn();
        }
    );

    $b->addMethod(
        'arrCopySlots',
        '([Ljava/lang/Object;I)[Ljava/lang/Object;',
        0x0009,
        3,
        ['[Ljava/lang/Object;', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iload(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->astore(2);
            $c->aload(0);
            $c->iconst(0);
            $c->aload(2);
            $c->iconst(0);
            $c->iload(1);
            $c->invokestatic($cp->methodRef('java/lang/System', 'arraycopy', '(Ljava/lang/Object;ILjava/lang/Object;II)V'), 5, false);
            $c->aload(2);
            $c->areturn();
        }
    );

    $b->addMethod(
        'arrayNegSize',
        '(J)V',
        0x0009,
        2,
        ['long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->ldc($cp->string_('array: negative size '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->lload(0);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(J)Ljava/lang/StringBuilder;'), 2, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->aconst_null();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'throwErrorCall', '(Ljava/lang/String;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->pop_();
            $c->return_();
        }
    );

    $b->addMethod(
        'arrayTooLarge',
        '(J)V',
        0x0009,
        2,
        ['long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->ldc($cp->string_('array: size '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->lload(0);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(J)Ljava/lang/StringBuilder;'), 2, true);
            $c->ldc($cp->string_(' exceeds the maximum array size'));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->aconst_null();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'throwErrorCall', '(Ljava/lang/String;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->pop_();
            $c->return_();
        }
    );

    $b->addMethod(
        'arrayRange',
        '(Ljava/lang/String;JJ)V',
        0x0009,
        5,
        ['java/lang/String', 'long', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->ldc($cp->string_('array '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->ldc($cp->string_(': offset '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->lload(1);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(J)Ljava/lang/StringBuilder;'), 2, true);
            $c->ldc($cp->string_(' out of range for size '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->lload(3);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(J)Ljava/lang/StringBuilder;'), 2, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->aconst_null();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'throwErrorCall', '(Ljava/lang/String;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->pop_();
            $c->return_();
        }
    );

    $b->addMethod(
        'arrayHole',
        '(Ljava/lang/String;J)V',
        0x0009,
        3,
        ['java/lang/String', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('java/lang/StringBuilder'));
            $c->dup();
            $c->invokespecial($cp->methodRef('java/lang/StringBuilder', '<init>', '()V'), 0, false);
            $c->ldc($cp->string_('array '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->ldc($cp->string_(': undefined element at offset '));
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(Ljava/lang/String;)Ljava/lang/StringBuilder;'), 1, true);
            $c->lload(1);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'append', '(J)Ljava/lang/StringBuilder;'), 2, true);
            $c->invokevirtual($cp->methodRef('java/lang/StringBuilder', 'toString', '()Ljava/lang/String;'), 0, true);
            $c->aconst_null();
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'throwErrorCall', '(Ljava/lang/String;[Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->pop_();
            $c->return_();
        }
    );

    $b->addMethod(
        'arrayNew',
        '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/ArrArray;',
        0x0009,
        3,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrCheckedSize', '(Ljava/lang/Object;)I'), 1, true);
            $c->istore(2);
            $c->new_($cp->class_('moggi/rt/ArrArray'));
            $c->dup();
            $c->aload(0);
            $c->iload(2);
            $c->iload(2);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrAllocSlots', '(I)[Ljava/lang/Object;'), 1, true);
            $c->invokespecial($cp->methodRef('moggi/rt/ArrArray', '<init>', '(Ljava/lang/Object;I[Ljava/lang/Object;)V'), 3, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'arraySize',
        '(Lmoggi/rt/ArrArray;)Ljava/lang/Long;',
        0x0009,
        1,
        ['moggi/rt/ArrArray'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'n', 'I'));
            $c->i2l();
            $c->invokestatic($cp->methodRef('java/lang/Long', 'valueOf', '(J)Ljava/lang/Long;'), 2, 1);
            $c->areturn();
        }
    );

    $b->addMethod(
        'arrayBounds',
        '(Lmoggi/rt/ArrArray;)Ljava/lang/Object;',
        0x0009,
        1,
        ['moggi/rt/ArrArray'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'bounds', 'Ljava/lang/Object;'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'arrayRead',
        '(Lmoggi/rt/ArrArray;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        3,
        ['moggi/rt/ArrArray', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'n', 'I'));
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrOffset', '(Ljava/lang/Object;)I'), 1, true);
            $c->istore(2);
            $c->iload(2);
            $c->ldc($cp->string_('read'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrRangeCheck', '(IILjava/lang/String;)V'), 3, false);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'elems', '[Ljava/lang/Object;'));
            $c->iload(2);
            $c->ldc($cp->string_('read'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrReadSlot', '([Ljava/lang/Object;ILjava/lang/String;)Ljava/lang/Object;'), 3, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stNewDirect',
        '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/ArrSTArray;',
        0x0009,
        3,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrCheckedSize', '(Ljava/lang/Object;)I'), 1, true);
            $c->istore(2);
            $c->new_($cp->class_('moggi/rt/ArrSTArray'));
            $c->dup();
            $c->aload(0);
            $c->iload(2);
            $c->iload(2);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrAllocSlots', '(I)[Ljava/lang/Object;'), 1, true);
            $c->invokespecial($cp->methodRef('moggi/rt/ArrSTArray', '<init>', '(Ljava/lang/Object;I[Ljava/lang/Object;)V'), 3, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stNewArray',
        '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/ST;',
        0x0009,
        3,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/NewSTArrayFn'));
            $c->dup();
            $c->aload(0);
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/NewSTArrayFn', '<init>', '(Ljava/lang/Object;Ljava/lang/Object;)V'), 2, false);
            $c->astore(2);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stReadDirect',
        '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        3,
        ['moggi/rt/ArrSTArray', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'n', 'I'));
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrOffset', '(Ljava/lang/Object;)I'), 1, true);
            $c->istore(2);
            $c->iload(2);
            $c->ldc($cp->string_('read'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrRangeCheck', '(IILjava/lang/String;)V'), 3, false);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'elems', '[Ljava/lang/Object;'));
            $c->iload(2);
            $c->ldc($cp->string_('read'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrReadSlot', '([Ljava/lang/Object;ILjava/lang/String;)Ljava/lang/Object;'), 3, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stReadArray',
        '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;)Lmoggi/rt/ST;',
        0x0009,
        3,
        ['moggi/rt/ArrSTArray', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/ReadSTArrayFn'));
            $c->dup();
            $c->aload(0);
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/ReadSTArrayFn', '<init>', '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;)V'), 2, false);
            $c->astore(2);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stWriteDirect',
        '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        4,
        ['moggi/rt/ArrSTArray', 'java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'n', 'I'));
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrOffset', '(Ljava/lang/Object;)I'), 1, true);
            $c->istore(3);
            $c->iload(3);
            $c->ldc($cp->string_('write'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrRangeCheck', '(IILjava/lang/String;)V'), 3, false);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'elems', '[Ljava/lang/Object;'));
            $c->iload(3);
            $c->aload(2);
            $c->aastore();
            $c->aconst_null();
            $c->areturn();
        }
    );

    $b->addMethod(
        'stWriteArray',
        '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/ST;',
        0x0009,
        4,
        ['moggi/rt/ArrSTArray', 'java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/WriteSTArrayFn'));
            $c->dup();
            $c->aload(0);
            $c->aload(1);
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/WriteSTArrayFn', '<init>', '(Lmoggi/rt/ArrSTArray;Ljava/lang/Object;Ljava/lang/Object;)V'), 3, false);
            $c->astore(3);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(3);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'sameRef',
        '(Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Boolean;',
        0x0009,
        2,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->if_acmpne('different');
            $c->iconst(1);
            $c->goto_('done');
            $c->label('different');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object']);
            $c->iconst(0);
            $c->label('done');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object'], ['int']);
            $c->invokestatic($cp->methodRef('java/lang/Boolean', 'valueOf', '(Z)Ljava/lang/Boolean;'), 1, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stSizeArray',
        '(Lmoggi/rt/ArrSTArray;)Ljava/lang/Long;',
        0x0009,
        1,
        ['moggi/rt/ArrSTArray'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'n', 'I'));
            $c->i2l();
            $c->invokestatic($cp->methodRef('java/lang/Long', 'valueOf', '(J)Ljava/lang/Long;'), 2, 1);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stBoundsArray',
        '(Lmoggi/rt/ArrSTArray;)Ljava/lang/Object;',
        0x0009,
        1,
        ['moggi/rt/ArrSTArray'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'bounds', 'Ljava/lang/Object;'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'stFreezeDirect',
        '(Lmoggi/rt/ArrSTArray;Z)Lmoggi/rt/ArrArray;',
        0x0009,
        3,
        ['moggi/rt/ArrSTArray', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iload(1);
            $c->ifeq('share');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'elems', '[Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'n', 'I'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrCopySlots', '([Ljava/lang/Object;I)[Ljava/lang/Object;'), 2, true);
            $c->astore(2);
            $c->goto_('build');
            $c->label('share');
            $c->noteFrame(['moggi/rt/ArrSTArray', 'int']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'elems', '[Ljava/lang/Object;'));
            $c->astore(2);
            $c->label('build');
            $c->noteFrame(['moggi/rt/ArrSTArray', 'int', '[Ljava/lang/Object;']);
            $c->new_($cp->class_('moggi/rt/ArrArray'));
            $c->dup();
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'bounds', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrSTArray', 'n', 'I'));
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ArrArray', '<init>', '(Ljava/lang/Object;I[Ljava/lang/Object;)V'), 3, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stFreezeArray',
        '(Lmoggi/rt/ArrSTArray;Z)Lmoggi/rt/ST;',
        0x0009,
        3,
        ['moggi/rt/ArrSTArray', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/FreezeSTArrayFn'));
            $c->dup();
            $c->aload(0);
            $c->iload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/FreezeSTArrayFn', '<init>', '(Lmoggi/rt/ArrSTArray;Z)V'), 2, false);
            $c->astore(2);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stThawDirect',
        '(Lmoggi/rt/ArrArray;Z)Lmoggi/rt/ArrSTArray;',
        0x0009,
        3,
        ['moggi/rt/ArrArray', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iload(1);
            $c->ifeq('share');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'elems', '[Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'n', 'I'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrCopySlots', '([Ljava/lang/Object;I)[Ljava/lang/Object;'), 2, true);
            $c->astore(2);
            $c->goto_('build');
            $c->label('share');
            $c->noteFrame(['moggi/rt/ArrArray', 'int']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'elems', '[Ljava/lang/Object;'));
            $c->astore(2);
            $c->label('build');
            $c->noteFrame(['moggi/rt/ArrArray', 'int', '[Ljava/lang/Object;']);
            $c->new_($cp->class_('moggi/rt/ArrSTArray'));
            $c->dup();
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'bounds', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'n', 'I'));
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ArrSTArray', '<init>', '(Ljava/lang/Object;I[Ljava/lang/Object;)V'), 3, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'stThawArray',
        '(Lmoggi/rt/ArrArray;Z)Lmoggi/rt/ST;',
        0x0009,
        3,
        ['moggi/rt/ArrArray', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/ThawArrayFn'));
            $c->dup();
            $c->aload(0);
            $c->iload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/ThawArrayFn', '<init>', '(Lmoggi/rt/ArrArray;Z)V'), 2, false);
            $c->astore(2);
            $c->new_($cp->class_('moggi/rt/ST'));
            $c->dup();
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ST', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioNewArray',
        '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/ArrIOArray;',
        0x0009,
        3,
        ['java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrCheckedSize', '(Ljava/lang/Object;)I'), 1, true);
            $c->istore(2);
            $c->new_($cp->class_('moggi/rt/ArrIOArray'));
            $c->dup();
            $c->aload(0);
            $c->iload(2);
            $c->iload(2);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrAllocSlots', '(I)[Ljava/lang/Object;'), 1, true);
            $c->invokespecial($cp->methodRef('moggi/rt/ArrIOArray', '<init>', '(Ljava/lang/Object;I[Ljava/lang/Object;)V'), 3, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioReadArray',
        '(Lmoggi/rt/ArrIOArray;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        3,
        ['moggi/rt/ArrIOArray', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'n', 'I'));
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrOffset', '(Ljava/lang/Object;)I'), 1, true);
            $c->istore(2);
            $c->iload(2);
            $c->ldc($cp->string_('read'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrRangeCheck', '(IILjava/lang/String;)V'), 3, false);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'elems', '[Ljava/lang/Object;'));
            $c->iload(2);
            $c->ldc($cp->string_('read'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrReadSlot', '([Ljava/lang/Object;ILjava/lang/String;)Ljava/lang/Object;'), 3, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioWriteArray',
        '(Lmoggi/rt/ArrIOArray;Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        4,
        ['moggi/rt/ArrIOArray', 'java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'n', 'I'));
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrOffset', '(Ljava/lang/Object;)I'), 1, true);
            $c->istore(3);
            $c->iload(3);
            $c->ldc($cp->string_('write'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrRangeCheck', '(IILjava/lang/String;)V'), 3, false);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'elems', '[Ljava/lang/Object;'));
            $c->iload(3);
            $c->aload(2);
            $c->aastore();
            $c->aconst_null();
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioSizeArray',
        '(Lmoggi/rt/ArrIOArray;)Ljava/lang/Long;',
        0x0009,
        1,
        ['moggi/rt/ArrIOArray'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'n', 'I'));
            $c->i2l();
            $c->invokestatic($cp->methodRef('java/lang/Long', 'valueOf', '(J)Ljava/lang/Long;'), 2, 1);
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioBoundsArray',
        '(Lmoggi/rt/ArrIOArray;)Ljava/lang/Object;',
        0x0009,
        1,
        ['moggi/rt/ArrIOArray'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'bounds', 'Ljava/lang/Object;'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioFreezeArray',
        '(Lmoggi/rt/ArrIOArray;Z)Lmoggi/rt/ArrArray;',
        0x0009,
        3,
        ['moggi/rt/ArrIOArray', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iload(1);
            $c->ifeq('share');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'elems', '[Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'n', 'I'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrCopySlots', '([Ljava/lang/Object;I)[Ljava/lang/Object;'), 2, true);
            $c->astore(2);
            $c->goto_('build');
            $c->label('share');
            $c->noteFrame(['moggi/rt/ArrIOArray', 'int']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'elems', '[Ljava/lang/Object;'));
            $c->astore(2);
            $c->label('build');
            $c->noteFrame(['moggi/rt/ArrIOArray', 'int', '[Ljava/lang/Object;']);
            $c->new_($cp->class_('moggi/rt/ArrArray'));
            $c->dup();
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'bounds', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrIOArray', 'n', 'I'));
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ArrArray', '<init>', '(Ljava/lang/Object;I[Ljava/lang/Object;)V'), 3, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'ioThawArray',
        '(Lmoggi/rt/ArrArray;Z)Lmoggi/rt/ArrIOArray;',
        0x0009,
        3,
        ['moggi/rt/ArrArray', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->iload(1);
            $c->ifeq('share');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'elems', '[Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'n', 'I'));
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'arrCopySlots', '([Ljava/lang/Object;I)[Ljava/lang/Object;'), 2, true);
            $c->astore(2);
            $c->goto_('build');
            $c->label('share');
            $c->noteFrame(['moggi/rt/ArrArray', 'int']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'elems', '[Ljava/lang/Object;'));
            $c->astore(2);
            $c->label('build');
            $c->noteFrame(['moggi/rt/ArrArray', 'int', '[Ljava/lang/Object;']);
            $c->new_($cp->class_('moggi/rt/ArrIOArray'));
            $c->dup();
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'bounds', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/ArrArray', 'n', 'I'));
            $c->aload(2);
            $c->invokespecial($cp->methodRef('moggi/rt/ArrIOArray', '<init>', '(Ljava/lang/Object;I[Ljava/lang/Object;)V'), 3, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'constFn',
        '(Ljava/lang/Object;)Lmoggi/rt/Fn;',
        0x0009,
        2,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/ConstFn'));
            $c->dup();
            $c->aload(0);
            $c->invokespecial($cp->methodRef('moggi/rt/ConstFn', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'fix',
        '(Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        4,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/Rec'));
            $c->dup();
            $c->aload(0);
            $c->invokespecial($cp->methodRef('moggi/rt/Rec', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->astore(1);

            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(1);
            $c->aastore();
            $c->astore(2);

            $c->aload(0);
            $c->aload(2);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->areturn();
        }
    );

    $b->addMethod(
        'mfix',
        '(Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        4,
        ['java/lang/Object', 'moggi/rt/MFixCell', 'moggi/rt/MFixPublish', 'java/lang/Object', 'java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/MFixCell'));
            $c->dup();
            $c->invokespecial($cp->methodRef('moggi/rt/MFixCell', '<init>', '()V'), 0, false);
            $c->astore(1);

            $c->new_($cp->class_('moggi/rt/MFixPublish'));
            $c->dup();
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/MFixPublish', '<init>', '(Lmoggi/rt/MFixCell;)V'), 1, false);
            $c->astore(2);

            $c->aload(1);
            $c->iconst(1);
            $c->putfield($cp->fieldRef('moggi/rt/MFixCell', 'state', 'I'));

            $c->aload(0);
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(1);
            $c->aastore();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'ioRun', '(Ljava/lang/Object;)Ljava/lang/Object;'),
                1,
                true,
            );
            $c->astore(3);

            $c->aload(2);
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(3);
            $c->aastore();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->astore(4);

            $c->aload(3);
            $c->areturn();
        }
    );

    $b->addMethod(
        'mfixValue',
        '(Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Object;',
        0x0009,
        6,
        [
            'java/lang/Object',
            'java/lang/Object',
            'java/lang/Object',
            'moggi/rt/MFixCell',
            'moggi/rt/MFixPublish',
            'java/lang/Object',
            'java/lang/Object',
        ],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/MFixCell'));
            $c->dup();
            $c->invokespecial($cp->methodRef('moggi/rt/MFixCell', '<init>', '()V'), 0, false);
            $c->astore(3);

            $c->new_($cp->class_('moggi/rt/MFixPublish'));
            $c->dup();
            $c->aload(3);
            $c->invokespecial($cp->methodRef('moggi/rt/MFixPublish', '<init>', '(Lmoggi/rt/MFixCell;)V'), 1, false);
            $c->astore(4);

            $c->aload(3);
            $c->iconst(1);
            $c->putfield($cp->fieldRef('moggi/rt/MFixCell', 'state', 'I'));

            $c->aconst_null();
            $c->astore(6);

            $c->aload(0);
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(3);
            $c->aastore();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->astore(5);

            $c->aload(1);
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(5);
            $c->aastore();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->checkcast($cp->class_('java/lang/Boolean'));
            $c->invokevirtual($cp->methodRef('java/lang/Boolean', 'booleanValue', '()Z'), 0, true);
            $c->ifeq('noValue');

            $c->aload(4);
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(2);
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(5);
            $c->aastore();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->aastore();
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'apply', '(Ljava/lang/Object;[Ljava/lang/Object;)Ljava/lang/Object;'),
                2,
                true,
            );
            $c->astore(6);

            $c->label('noValue');
            $c->noteFrame([
                'java/lang/Object',
                'java/lang/Object',
                'java/lang/Object',
                'moggi/rt/MFixCell',
                'moggi/rt/MFixPublish',
                'java/lang/Object',
                'java/lang/Object',
            ]);
            $c->aload(5);
            $c->areturn();
        }
    );

    $b->addMethod(
        'con',
        '(Ljava/lang/String;[Ljava/lang/Object;)Lmoggi/rt/Con;',
        0x0009,
        2,
        ['java/lang/String', '[Ljava/lang/Object;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/Con'));
            $c->dup();
            $c->aload(0);
            $c->aload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/Con', '<init>', '(Ljava/lang/String;[Ljava/lang/Object;)V'), 2, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'streamToList',
        '(Ljava/util/stream/Stream;)Lmoggi/rt/MList;',
        0x0009,
        4,
        ['java/util/stream/Stream'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokeinterface($cp->ifaceMethodRef('java/util/stream/Stream', 'iterator', '()Ljava/util/Iterator;'), 0, true);
            $c->astore(1);
            $c->aconst_null();
            $c->astore(2);

            $c->label('loop');
            $c->noteFrame(['java/util/stream/Stream', 'java/util/Iterator', 'moggi/rt/MList']);
            $c->aload(1);
            $c->invokeinterface($cp->ifaceMethodRef('java/util/Iterator', 'hasNext', '()Z'), 0, true);
            $c->ifeq('done');
            $c->noteFrame(['java/util/stream/Stream', 'java/util/Iterator', 'moggi/rt/MList']);
            $c->aload(1);
            $c->invokeinterface($cp->ifaceMethodRef('java/util/Iterator', 'next', '()Ljava/lang/Object;'), 0, true);
            $c->aload(2);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'cons', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;'), 2, true);
            $c->astore(2);
            $c->goto_('loop');

            $c->label('done');
            $c->noteFrame(['java/util/stream/Stream', 'java/util/Iterator', 'moggi/rt/MList']);
            $c->aconst_null();
            $c->astore(3);
            $c->label('rev');
            $c->noteFrame(['java/util/stream/Stream', 'java/util/Iterator', 'moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(2);
            $c->ifnull('revDone');
            $c->noteFrame(['java/util/stream/Stream', 'java/util/Iterator', 'moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'head', 'Ljava/lang/Object;'));
            $c->aload(3);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'cons', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;'), 2, true);
            $c->astore(3);
            $c->aload(2);
            $c->getfield($cp->fieldRef('moggi/rt/MList', 'tail', 'Lmoggi/rt/MList;'));
            $c->astore(2);
            $c->goto_('rev');

            $c->label('revDone');
            $c->noteFrame(['java/util/stream/Stream', 'java/util/Iterator', 'moggi/rt/MList', 'moggi/rt/MList']);
            $c->aload(3);
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/**
 * Minimal platform helpers for platform_* intrinsics when a JDK API is not a
 * clean 1:1 foreign. Prefer `foreign import jvm` of java.* paths; keep this tiny.
 */
function buildPlatformClass(): string
{
    $b = new ClassBuilder('moggi/rt/Platform');
    $b->addField('argv', '[Ljava/lang/String;', 0x000a);

    $b->addField('progArgv', 'Lmoggi/rt/MList;', 0x000a);

    $b->addField('envOverrides', 'Lmoggi/rt/MList;', 0x000a);

    $b->addField('stdin', 'Ljava/io/BufferedReader;', 0x000a);

    $b->addField('stableCounter', 'J', 0x000a);

    $b->addField('weakHead', 'Lmoggi/rt/Weak;', 0x000a);

    $b->addMethod(
        'stdin',
        '()Ljava/lang/Object;',
        0x0009,
        0,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'stdin', 'Ljava/io/BufferedReader;'));
            $c->dup();
            $c->ifnonnull('have');
            $c->pop_();
            $c->new_($cp->class_('java/io/BufferedReader'));
            $c->dup();
            $c->new_($cp->class_('java/io/InputStreamReader'));
            $c->dup();
            $c->getstatic($cp->fieldRef('java/lang/System', 'in', 'Ljava/io/InputStream;'));
            $c->getstatic($cp->fieldRef('java/nio/charset/StandardCharsets', 'UTF_8', 'Ljava/nio/charset/Charset;'));
            $c->invokespecial(
                $cp->methodRef('java/io/InputStreamReader', '<init>', '(Ljava/io/InputStream;Ljava/nio/charset/Charset;)V'),
                2,
                false,
            );
            $c->invokespecial($cp->methodRef('java/io/BufferedReader', '<init>', '(Ljava/io/Reader;)V'), 1, false);
            $c->dup();
            $c->putstatic($cp->fieldRef('moggi/rt/Platform', 'stdin', 'Ljava/io/BufferedReader;'));
            $c->areturn();

            $c->label('have');
            $c->noteFrame([], ['java/io/BufferedReader']);
            $c->areturn();
        }
    );

    $b->addMethod(
        'setArgs',
        '([Ljava/lang/String;)V',
        0x0009,
        1,
        ['[Ljava/lang/String;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->putstatic($cp->fieldRef('moggi/rt/Platform', 'argv', '[Ljava/lang/String;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'useUtf8Console',
        '()V',
        0x0009,
        0,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            foreach (
                [
                    ['out', 'java/lang/System', 'setOut', 'java/io/FileDescriptor', 'out'],
                    ['err', 'java/lang/System', 'setErr', 'java/io/FileDescriptor', 'err'],
                ] as [$field, $system, $setter, $fdOwner, $fdField]
            ) {
                $c->new_($cp->class_('java/io/PrintStream'));
                $c->dup();
                $c->new_($cp->class_('java/io/FileOutputStream'));
                $c->dup();
                $c->getstatic($cp->fieldRef($fdOwner, $fdField, 'Ljava/io/FileDescriptor;'));
                $c->invokespecial($cp->methodRef('java/io/FileOutputStream', '<init>', '(Ljava/io/FileDescriptor;)V'), 1, false);
                $c->iconst(1);
                $c->getstatic($cp->fieldRef('java/nio/charset/StandardCharsets', 'UTF_8', 'Ljava/nio/charset/Charset;'));
                $c->invokespecial(
                    $cp->methodRef('java/io/PrintStream', '<init>', '(Ljava/io/OutputStream;ZLjava/nio/charset/Charset;)V'),
                    3,
                    false,
                );
                $c->invokestatic($cp->methodRef($system, $setter, '(Ljava/io/PrintStream;)V'), 1, false);
            }
            $c->return_();
        }
    );

    $b->addMethod(
        'argv',
        '()Lmoggi/rt/MList;',
        0x0009,
        4,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'argv', '[Ljava/lang/String;'));
            $c->astore(0);
            $c->aload(0);
            $c->ifnonnull('haveArgs');
            $c->aconst_null();
            $c->areturn();

            $c->label('haveArgs');
            $c->noteFrame(['[Ljava/lang/String;']);
            $c->aconst_null();
            $c->astore(1);
            $c->aload(0);
            $c->arraylength();
            $c->istore(2);

            $c->label('loop');
            $c->noteFrame(['[Ljava/lang/String;', 'moggi/rt/MList', 'int']);
            $c->iload(2);
            $c->ifeq('done');
            $c->iinc(2, -1);
            $c->aload(0);
            $c->iload(2);
            $c->aaload();
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'cons', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;'), 2, true);
            $c->astore(1);
            $c->goto_('loop');

            $c->label('done');
            $c->noteFrame(['[Ljava/lang/String;', 'moggi/rt/MList', 'int']);
            $c->aload(1);
            $c->areturn();
        }
    );

    $b->addMethod(
        'progName',
        '()Ljava/lang/String;',
        0x0009,
        0,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('java/io/File'));
            $c->dup();
            $c->invokestatic($cp->ifaceMethodRef('java/lang/ProcessHandle', 'current', '()Ljava/lang/ProcessHandle;'), 0, true);
            $c->invokeinterface(
                $cp->ifaceMethodRef('java/lang/ProcessHandle', 'info', '()Ljava/lang/ProcessHandle$Info;'),
                0,
                true,
            );
            $c->invokeinterface(
                $cp->ifaceMethodRef('java/lang/ProcessHandle$Info', 'command', '()Ljava/util/Optional;'),
                0,
                true,
            );
            $c->ldc($cp->string_('java'));
            $c->invokevirtual($cp->methodRef('java/util/Optional', 'orElse', '(Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->checkcast($cp->class_('java/lang/String'));
            $c->invokespecial($cp->methodRef('java/io/File', '<init>', '(Ljava/lang/String;)V'), 2, false);
            $c->invokevirtual($cp->methodRef('java/io/File', 'getName', '()Ljava/lang/String;'), 1, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'progArgv',
        '()Lmoggi/rt/MList;',
        0x0009,
        0,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'progArgv', 'Lmoggi/rt/MList;'));
            $c->ifnonnull('have');

            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'progName', '()Ljava/lang/String;'), 0, true);
            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'argv', '()Lmoggi/rt/MList;'), 0, true);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'cons', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;'),
                2,
                true,
            );
            $c->putstatic($cp->fieldRef('moggi/rt/Platform', 'progArgv', 'Lmoggi/rt/MList;'));

            $c->label('have');
            $c->noteFrame([], []);
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'progArgv', 'Lmoggi/rt/MList;'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'setProgArgv',
        '(Lmoggi/rt/MList;)V',
        0x0009,
        1,
        ['Lmoggi/rt/MList;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->putstatic($cp->fieldRef('moggi/rt/Platform', 'progArgv', 'Lmoggi/rt/MList;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'envEntries',
        '()Lmoggi/rt/MList;',
        0x0009,
        4,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->invokestatic($cp->methodRef('java/lang/System', 'getenv', '()Ljava/util/Map;'), 0, true);
            $c->invokeinterface($cp->ifaceMethodRef('java/util/Map', 'keySet', '()Ljava/util/Set;'), 0, true);
            $c->iconst(0);
            $c->anewarray($cp->class_('java/lang/String'));
            $c->invokeinterface(
                $cp->ifaceMethodRef('java/util/Set', 'toArray', '([Ljava/lang/Object;)[Ljava/lang/Object;'),
                1,
                true,
            );
            $c->checkcast($cp->class_('[Ljava/lang/String;'));
            $c->astore(0);
            $c->aconst_null();
            $c->astore(1);
            $c->aload(0);
            $c->arraylength();
            $c->istore(2);
            $c->aconst_null();
            $c->astore(3);

            $c->label('loop');
            $c->noteFrame(['[Ljava/lang/String;', 'moggi/rt/MList', 'int', 'java/lang/String'], []);
            $c->iload(2);
            $c->ifeq('done');
            $c->iinc(2, -1);
            $c->aload(0);
            $c->iload(2);
            $c->aaload();
            $c->astore(3);
            $c->aload(3);
            $c->ldc($cp->string_('='));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'concat', '(Ljava/lang/String;)Ljava/lang/String;'), 2, true);
            $c->aload(3);
            $c->invokestatic($cp->methodRef('java/lang/System', 'getenv', '(Ljava/lang/String;)Ljava/lang/String;'), 1, true);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'concat', '(Ljava/lang/String;)Ljava/lang/String;'), 2, true);
            $c->aload(1);
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'cons', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;'),
                2,
                true,
            );
            $c->astore(1);
            $c->goto_('loop');

            $c->label('done');
            $c->noteFrame(['[Ljava/lang/String;', 'moggi/rt/MList', 'int', 'java/lang/String'], []);
            $c->aload(1);
            $c->areturn();
        }
    );

    $b->addMethod(
        'envOverrides',
        '()Lmoggi/rt/MList;',
        0x0009,
        0,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'envOverrides', 'Lmoggi/rt/MList;'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'setenv',
        '(Ljava/lang/String;Ljava/lang/String;)V',
        0x0009,
        2,
        ['Ljava/lang/String;', 'Ljava/lang/String;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->ldc($cp->string_('='));
            $c->invokevirtual($cp->methodRef('java/lang/String', 'concat', '(Ljava/lang/String;)Ljava/lang/String;'), 2, true);
            $c->aload(1);
            $c->invokevirtual($cp->methodRef('java/lang/String', 'concat', '(Ljava/lang/String;)Ljava/lang/String;'), 2, true);
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'envOverrides', 'Lmoggi/rt/MList;'));
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'cons', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;'),
                2,
                true,
            );
            $c->putstatic($cp->fieldRef('moggi/rt/Platform', 'envOverrides', 'Lmoggi/rt/MList;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'unsetenv',
        '(Ljava/lang/String;)V',
        0x0009,
        1,
        ['Ljava/lang/String;'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'envOverrides', 'Lmoggi/rt/MList;'));
            $c->invokestatic(
                $cp->methodRef('moggi/rt/RT', 'cons', '(Ljava/lang/Object;Ljava/lang/Object;)Lmoggi/rt/MList;'),
                2,
                true,
            );
            $c->putstatic($cp->fieldRef('moggi/rt/Platform', 'envOverrides', 'Lmoggi/rt/MList;'));
            $c->return_();
        }
    );

    $b->addMethod(
        'executablePath',
        '()Ljava/lang/String;',
        0x0009,
        0,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->invokestatic($cp->ifaceMethodRef('java/lang/ProcessHandle', 'current', '()Ljava/lang/ProcessHandle;'), 0, true);
            $c->invokeinterface(
                $cp->ifaceMethodRef('java/lang/ProcessHandle', 'info', '()Ljava/lang/ProcessHandle$Info;'),
                0,
                true,
            );
            $c->invokeinterface(
                $cp->ifaceMethodRef('java/lang/ProcessHandle$Info', 'command', '()Ljava/util/Optional;'),
                0,
                true,
            );
            $c->ldc($cp->string_('java'));
            $c->invokevirtual($cp->methodRef('java/util/Optional', 'orElse', '(Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'performGC',
        '()Ljava/lang/Object;',
        0x0009,
        0,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->invokestatic($cp->methodRef('java/lang/System', 'gc', '()V'), 0, false);
            $c->aconst_null();
            $c->areturn();
        }
    );

    $b->addMethod(
        'performMajorGC',
        '()Ljava/lang/Object;',
        0x0009,
        0,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->invokestatic($cp->methodRef('java/lang/System', 'gc', '()V'), 0, false);
            $c->aconst_null();
            $c->areturn();
        }
    );

    $b->addMethod(
        'makeStableName',
        '(Ljava/lang/Object;)Lmoggi/rt/StableName;',
        0x0009,
        3,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'stableCounter', 'J'), 2);
            $c->lconst(1);
            $c->ladd();
            $c->dup2();
            $c->putstatic($cp->fieldRef('moggi/rt/Platform', 'stableCounter', 'J'), 2);
            $c->lstore(1);
            $c->new_($cp->class_('moggi/rt/StableName'));
            $c->dup();
            $c->lload(1);
            $c->invokespecial($cp->methodRef('moggi/rt/StableName', '<init>', '(J)V'), 1, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'hashStableName',
        '(Lmoggi/rt/StableName;)J',
        0x0009,
        1,
        ['moggi/rt/StableName'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/StableName', 'id', 'J'), 2);
            $c->lreturn();
        }
    );

    $b->addMethod(
        'eqStableName',
        '(Lmoggi/rt/StableName;Lmoggi/rt/StableName;)Z',
        0x0009,
        2,
        ['moggi/rt/StableName', 'moggi/rt/StableName'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/StableName', 'id', 'J'), 2);
            $c->aload(1);
            $c->getfield($cp->fieldRef('moggi/rt/StableName', 'id', 'J'), 2);
            $c->lcmp();
            $c->ifne('notEqual');
            $c->iconst(1);
            $c->ireturn();
            $c->label('notEqual');
            $c->noteFrame(['moggi/rt/StableName', 'moggi/rt/StableName']);
            $c->iconst(0);
            $c->ireturn();
        }
    );

    $b->addMethod(
        'mkWeak',
        '(Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;Z)Lmoggi/rt/Weak;',
        0x0009,
        6,
        ['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->aload(1);
            $c->if_acmpne('notSelf');
            $c->iconst(1);
            $c->goto_('selfDone');
            $c->label('notSelf');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'int']);
            $c->iconst(0);
            $c->label('selfDone');
            $c->noteFrame(['java/lang/Object', 'java/lang/Object', 'java/lang/Object', 'int'], ['int']);
            $c->iload(3);
            $c->iconst(1);
            $c->isub();
            $c->imul();
            $c->istore(4);

            $c->new_($cp->class_('moggi/rt/Weak'));
            $c->dup();
            $c->new_($cp->class_('java/lang/ref/WeakReference'));
            $c->dup();
            $c->aload(0);
            $c->invokespecial($cp->methodRef('java/lang/ref/WeakReference', '<init>', '(Ljava/lang/Object;)V'), 1, false);
            $c->aload(1);
            $c->aload(2);
            $c->iload(4);
            $c->iload(3);
            $c->invokespecial($cp->methodRef('moggi/rt/Weak', '<init>', '(Ljava/lang/ref/WeakReference;Ljava/lang/Object;Ljava/lang/Object;ZZ)V'), 5, false);
            $c->astore(5);
            $c->aload(5);
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'weakHead', 'Lmoggi/rt/Weak;'));
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'next', 'Lmoggi/rt/Weak;'));
            $c->aload(5);
            $c->putstatic($cp->fieldRef('moggi/rt/Platform', 'weakHead', 'Lmoggi/rt/Weak;'));
            $c->aload(5);
            $c->areturn();
        }
    );

    $b->addMethod(
        'memNothing',
        '()Lmoggi/rt/Con;',
        0x0009,
        2,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/Con'));
            $c->dup();
            $c->ldc($cp->string_('Nothing'));
            $c->iconst(0);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->invokespecial($cp->methodRef('moggi/rt/Con', '<init>', '(Ljava/lang/String;[Ljava/lang/Object;)V'), 2, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'memJust',
        '(Ljava/lang/Object;)Lmoggi/rt/Con;',
        0x0009,
        1,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->new_($cp->class_('moggi/rt/Con'));
            $c->dup();
            $c->ldc($cp->string_('Just'));
            $c->iconst(1);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(0);
            $c->aastore();
            $c->invokespecial($cp->methodRef('moggi/rt/Con', '<init>', '(Ljava/lang/String;[Ljava/lang/Object;)V'), 2, false);
            $c->areturn();
        }
    );

    $b->addMethod(
        'runFinalizer',
        '(Lmoggi/rt/Weak;)V',
        0x0009,
        2,
        ['moggi/rt/Weak'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aconst_null();
            $c->astore(1);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'finalized', 'Z'));
            $c->ifne('done');
            $c->aload(0);
            $c->iconst(1);
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'finalized', 'Z'));
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'finalizer', 'Ljava/lang/Object;'));
            $c->astore(1);
            $c->aload(0);
            $c->aconst_null();
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'finalizer', 'Ljava/lang/Object;'));
            $c->aload(0);
            $c->aconst_null();
            $c->putfield($cp->fieldRef('moggi/rt/Weak', 'value', 'Ljava/lang/Object;'));
            $c->aload(1);
            $c->ifnull('done');
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/RT', 'ioRun', '(Ljava/lang/Object;)Ljava/lang/Object;'), 1, true);
            $c->pop_();
            $c->label('done');
            $c->noteFrame(['moggi/rt/Weak', 'java/lang/Object']);
            $c->return_();
        }
    );

    $b->addMethod(
        'runWeakFinalizers',
        '()V',
        0x0009,
        1,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/Platform', 'weakHead', 'Lmoggi/rt/Weak;'));
            $c->astore(0);
            $c->label('loop');
            $c->noteFrame(['moggi/rt/Weak']);
            $c->aload(0);
            $c->ifnull('done');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'finalized', 'Z'));
            $c->ifne('next');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'key', 'Ljava/lang/ref/WeakReference;'));
            $c->invokevirtual($cp->methodRef('java/lang/ref/WeakReference', 'get', '()Ljava/lang/Object;'), 0, true);
            $c->ifnonnull('next');
            $c->aload(0);
            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'runFinalizer', '(Lmoggi/rt/Weak;)V'), 1, false);
            $c->label('next');
            $c->noteFrame(['moggi/rt/Weak']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'next', 'Lmoggi/rt/Weak;'));
            $c->astore(0);
            $c->goto_('loop');
            $c->label('done');
            $c->noteFrame(['moggi/rt/Weak']);
            $c->return_();
        }
    );

    $b->addMethod(
        'deRefWeak',
        '(Lmoggi/rt/Weak;)Ljava/lang/Object;',
        0x0009,
        2,
        ['moggi/rt/Weak'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aconst_null();
            $c->astore(1);
            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'runWeakFinalizers', '()V'), 0, false);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'finalized', 'Z'));
            $c->ifne('nothing');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'key', 'Ljava/lang/ref/WeakReference;'));
            $c->invokevirtual($cp->methodRef('java/lang/ref/WeakReference', 'get', '()Ljava/lang/Object;'), 0, true);
            $c->astore(1);
            $c->aload(1);
            $c->ifnull('nothing');
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'pair', 'Z'));
            $c->ifeq('single');
            $c->iconst(2);
            $c->anewarray($cp->class_('java/lang/Object'));
            $c->dup();
            $c->iconst(0);
            $c->aload(1);
            $c->aastore();
            $c->dup();
            $c->iconst(1);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'value', 'Ljava/lang/Object;'));
            $c->aastore();
            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'memJust', '(Ljava/lang/Object;)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();
            $c->label('single');
            $c->noteFrame(['moggi/rt/Weak', 'java/lang/Object']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'self', 'Z'));
            $c->ifeq('value');
            $c->aload(1);
            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'memJust', '(Ljava/lang/Object;)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();
            $c->label('value');
            $c->noteFrame(['moggi/rt/Weak', 'java/lang/Object']);
            $c->aload(0);
            $c->getfield($cp->fieldRef('moggi/rt/Weak', 'value', 'Ljava/lang/Object;'));
            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'memJust', '(Ljava/lang/Object;)Lmoggi/rt/Con;'), 1, true);
            $c->areturn();
            $c->label('nothing');
            $c->noteFrame(['moggi/rt/Weak', 'java/lang/Object']);
            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'memNothing', '()Lmoggi/rt/Con;'), 0, true);
            $c->areturn();
        }
    );

    $b->addMethod(
        'finalizeWeak',
        '(Lmoggi/rt/Weak;)Ljava/lang/Object;',
        0x0009,
        1,
        ['moggi/rt/Weak'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'runWeakFinalizers', '()V'), 0, false);
            $c->aload(0);
            $c->invokestatic($cp->methodRef('moggi/rt/Platform', 'runFinalizer', '(Lmoggi/rt/Weak;)V'), 1, false);
            $c->aconst_null();
            $c->areturn();
        }
    );

    return $b->toBytes();
}

/** Unsigned 64-bit helpers; bit patterns stored as signed Java long. */
function buildWord64Class(): string
{
    $b = new ClassBuilder('moggi/rt/Word64');

    $b->addMethod(
        'eq',
        '(JJ)Z',
        0x0009,
        4,
        ['long', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->lload(2);
            $c->lcmp();
            $c->ifeq('yes');
            $c->iconst(0);
            $c->ireturn();
            $c->label('yes');
            $c->noteFrame(['long', 'long']);
            $c->iconst(1);
            $c->ireturn();
        }
    );
    $b->addMethod(
        'ne',
        '(JJ)Z',
        0x0009,
        4,
        ['long', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->lload(2);
            $c->lcmp();
            $c->ifne('yes');
            $c->iconst(0);
            $c->ireturn();
            $c->label('yes');
            $c->noteFrame(['long', 'long']);
            $c->iconst(1);
            $c->ireturn();
        }
    );
    $b->addMethod(
        'compare',
        '(JJ)I',
        0x0009,
        4,
        ['long', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->lload(2);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'compareUnsigned', '(JJ)I'), 4, true);
            $c->ireturn();
        }
    );

    foreach (['add' => 'ladd', 'subtract' => 'lsub', 'multiply' => 'lmul'] as $name => $op) {
        $b->addMethod(
            $name,
            '(JJ)J',
            0x0009,
            4,
            ['long', 'long'],
            static function (CodeBuilder $c, ConstantPool $cp) use ($op): void {
                $c->lload(0);
                $c->lload(2);
                $c->{$op}();
                $c->lreturn();
            }
        );
    }

    $b->addMethod(
        'divide',
        '(JJ)J',
        0x0009,
        4,
        ['long', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->lload(2);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'divideUnsigned', '(JJ)J'), 4, 2);
            $c->lreturn();
        }
    );
    $b->addMethod(
        'remainder',
        '(JJ)J',
        0x0009,
        4,
        ['long', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->lload(2);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'remainderUnsigned', '(JJ)J'), 4, 2);
            $c->lreturn();
        }
    );
    $b->addMethod(
        'and',
        '(JJ)J',
        0x0009,
        4,
        ['long', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->lload(2);
            $c->land();
            $c->lreturn();
        }
    );
    $b->addMethod(
        'or',
        '(JJ)J',
        0x0009,
        4,
        ['long', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->lload(2);
            $c->opcode(0x81, -2);
            $c->lreturn();
        }
    );
    $b->addMethod(
        'xor',
        '(JJ)J',
        0x0009,
        4,
        ['long', 'long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->lload(2);
            $c->opcode(0x83, -2);
            $c->lreturn();
        }
    );
    $b->addMethod(
        'shiftLeft',
        '(JI)J',
        0x0009,
        3,
        ['long', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->iload(2);
            $c->bipush(63);
            $c->opcode(0x7e, -1);
            $c->opcode(0x79, -2);
            $c->lreturn();
        }
    );
    $b->addMethod(
        'shiftRight',
        '(JI)J',
        0x0009,
        3,
        ['long', 'int'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->iload(2);
            $c->bipush(63);
            $c->opcode(0x7e, -1);
            $c->opcode(0x7b, -2);
            $c->lreturn();
        }
    );
    $b->addMethod(
        'bitCount',
        '(J)I',
        0x0009,
        2,
        ['long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'bitCount', '(J)I'), 2, true);
            $c->ireturn();
        }
    );
    $b->addMethod(
        'numberOfLeadingZeros',
        '(J)I',
        0x0009,
        2,
        ['long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'numberOfLeadingZeros', '(J)I'), 2, true);
            $c->ireturn();
        }
    );
    $b->addMethod(
        'numberOfTrailingZeros',
        '(J)I',
        0x0009,
        2,
        ['long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'numberOfTrailingZeros', '(J)I'), 2, true);
            $c->ireturn();
        }
    );
    $b->addMethod(
        'toString',
        '(J)Ljava/lang/String;',
        0x0009,
        2,
        ['long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'toUnsignedString', '(J)Ljava/lang/String;'), 2, true);
            $c->areturn();
        }
    );
    $b->addMethod(
        'toBigInteger',
        '(J)Ljava/math/BigInteger;',
        0x0009,
        3,
        ['long'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->lload(0);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'toUnsignedString', '(J)Ljava/lang/String;'), 2, true);
            $c->astore(2);
            $c->new_($cp->class_('java/math/BigInteger'));
            $c->dup();
            $c->aload(2);
            $c->invokespecial($cp->methodRef('java/math/BigInteger', '<init>', '(Ljava/lang/String;)V'), 1, false);
            $c->areturn();
        }
    );
    $b->addMethod(
        'fromBigInteger',
        '(Ljava/math/BigInteger;)J',
        0x0009,
        1,
        ['java/math/BigInteger'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/math/BigInteger', 'longValue', '()J'), 0, 2);
            $c->lreturn();
        }
    );

    return $b->toBytes();
}

/**
 * The process-wide STM critical section.
 *
 * One reentrant lock for the whole process: `atomically` holds it while a
 * transaction runs, so transactions are serialized with respect to each other.
 * `enter` answers the lock's hold count for the calling thread — 1 when the call
 * took the lock, 2 or more when the thread already held it — which is how the
 * library reports a nested transaction instead of deadlocking on itself.
 */
function buildStmLockClass(): string
{
    $lock = 'Ljava/util/concurrent/locks/ReentrantLock;';
    $threadLocal = 'Ljava/lang/ThreadLocal;';
    $b = new ClassBuilder('moggi/rt/StmLock');
    $b->addField('LOCK', $lock, 0x000A);
    $b->addField('DEPTH', $threadLocal, 0x000A);
    $b->addField('REGISTRY', 'Ljava/util/concurrent/ConcurrentHashMap;', 0x000A);

    $b->addMethod(
        '<clinit>',
        '()V',
        0x0008,
        1,
        [],
        static function (CodeBuilder $c, ConstantPool $cp) use ($lock, $threadLocal): void {
            $c->new_($cp->class_('java/util/concurrent/locks/ReentrantLock'));
            $c->dup();
            $c->invokespecial(
                $cp->methodRef('java/util/concurrent/locks/ReentrantLock', '<init>', '()V'),
                0,
                false,
            );
            $c->putstatic($cp->fieldRef('moggi/rt/StmLock', 'LOCK', $lock));
            $c->new_($cp->class_('java/lang/ThreadLocal'));
            $c->dup();
            $c->invokespecial(
                $cp->methodRef('java/lang/ThreadLocal', '<init>', '()V'),
                0,
                false,
            );
            $c->putstatic($cp->fieldRef('moggi/rt/StmLock', 'DEPTH', $threadLocal));
            $c->new_($cp->class_('java/util/concurrent/ConcurrentHashMap'));
            $c->dup();
            $c->invokespecial(
                $cp->methodRef('java/util/concurrent/ConcurrentHashMap', '<init>', '()V'),
                0,
                false,
            );
            $c->putstatic($cp->fieldRef('moggi/rt/StmLock', 'REGISTRY', 'Ljava/util/concurrent/ConcurrentHashMap;'));
            $c->return_();
        },
    );

    $b->addMethod(
        'enter',
        '()I',
        0x0009,
        2,
        [],
        static function (CodeBuilder $c, ConstantPool $cp) use ($threadLocal): void {
            $c->getstatic($cp->fieldRef('moggi/rt/StmLock', 'DEPTH', $threadLocal));
            $c->invokevirtual(
                $cp->methodRef('java/lang/ThreadLocal', 'get', '()Ljava/lang/Object;'),
                0,
                true,
            );
            $c->checkcast($cp->class_('[I'));
            $c->astore(0);
            $c->aload(0);
            $c->ifnonnull('ready');
            $c->iconst(1);
            $c->newarray(10);
            $c->astore(0);
            $c->getstatic($cp->fieldRef('moggi/rt/StmLock', 'DEPTH', $threadLocal));
            $c->aload(0);
            $c->invokevirtual(
                $cp->methodRef('java/lang/ThreadLocal', 'set', '(Ljava/lang/Object;)V'),
                1,
                false,
            );
            $c->label('ready');
            $c->noteFrame(['[I']);
            $c->aload(0);
            $c->iconst(0);
            $c->dup2();
            $c->iaload();
            $c->iconst(1);
            $c->iadd();
            $c->iastore();
            $c->aload(0);
            $c->iconst(0);
            $c->iaload();
            $c->ireturn();
        },
    );

    $b->addMethod(
        'leave',
        '()V',
        0x0009,
        2,
        [],
        static function (CodeBuilder $c, ConstantPool $cp) use ($threadLocal): void {
            $c->getstatic($cp->fieldRef('moggi/rt/StmLock', 'DEPTH', $threadLocal));
            $c->invokevirtual(
                $cp->methodRef('java/lang/ThreadLocal', 'get', '()Ljava/lang/Object;'),
                0,
                true,
            );
            $c->checkcast($cp->class_('[I'));
            $c->astore(0);
            $c->aload(0);
            $c->ifnull('done');
            $c->aload(0);
            $c->iconst(0);
            $c->dup2();
            $c->iaload();
            $c->iconst(1);
            $c->isub();
            $c->iastore();
            $c->label('done');
            $c->noteFrame(['[I']);
            $c->return_();
        },
    );

    $b->addMethod(
        'lock',
        '()V',
        0x0009,
        1,
        [],
        static function (CodeBuilder $c, ConstantPool $cp) use ($lock): void {
            $c->getstatic($cp->fieldRef('moggi/rt/StmLock', 'LOCK', $lock));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/locks/ReentrantLock', 'lock', '()V'),
                0,
                false,
            );
            $c->return_();
        },
    );

    $b->addMethod(
        'unlock',
        '()V',
        0x0009,
        1,
        [],
        static function (CodeBuilder $c, ConstantPool $cp) use ($lock): void {
            $c->getstatic($cp->fieldRef('moggi/rt/StmLock', 'LOCK', $lock));
            $c->invokevirtual(
                $cp->methodRef('java/util/concurrent/locks/ReentrantLock', 'unlock', '()V'),
                0,
                false,
            );
            $c->return_();
        },
    );

    $b->addMethod(
        'bind',
        '(Ljava/lang/Object;)V',
        0x0009,
        2,
        ['java/lang/Object'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/StmLock', 'REGISTRY', 'Ljava/util/concurrent/ConcurrentHashMap;'));
            $c->invokestatic($cp->methodRef('java/lang/Thread', 'currentThread', '()Ljava/lang/Thread;'), 0, true);
            $c->invokevirtual($cp->methodRef('java/lang/Thread', 'getId', '()J'), 0, 2);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'valueOf', '(J)Ljava/lang/Long;'), 2, true);
            $c->aload(0);
            $c->invokevirtual($cp->methodRef('java/util/concurrent/ConcurrentHashMap', 'put', '(Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Object;'), 2, true);
            $c->pop_();
            $c->return_();
        },
    );

    $b->addMethod(
        'signal',
        '(JLjava/lang/Object;)V',
        0x0009,
        4,
        [],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/StmLock', 'REGISTRY', 'Ljava/util/concurrent/ConcurrentHashMap;'));
            $c->lload(0);
            $c->invokestatic($cp->methodRef('java/lang/Long', 'valueOf', '(J)Ljava/lang/Long;'), 2, true);
            $c->invokevirtual($cp->methodRef('java/util/concurrent/ConcurrentHashMap', 'get', '(Ljava/lang/Object;)Ljava/lang/Object;'), 1, true);
            $c->astore(3);
            $c->aload(3);
            $c->ifnull('done');
            $c->aload(3);
            $c->checkcast($cp->class_('moggi/rt/MVar'));
            $c->aload(2);
            $c->invokevirtual($cp->methodRef('moggi/rt/MVar', 'tryPut', '(Ljava/lang/Object;)Z'), 1, true);
            $c->pop_();
            $c->label('done');
            $c->noteFrame([]);
            $c->return_();
        },
    );

    return $b->toBytes();
}
