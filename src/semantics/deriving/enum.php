<?php declare(strict_types=1);

namespace Moggi\Semantics\Deriving;

use Moggi\Semantics\Types\TypeCheckState;
use Moggi\Syntax\Ast;

use function Moggi\Semantics\Types\typeFail;

/**
 * Stock `deriving Enum` for nullary-constructor enumerations.
 *
 * A single-field newtype is not an enumeration, and GHC still derives its
 * `Enum` instance — by delegating to the representation type, so that
 * `toEnum n` is `C (toEnum n)` and `fromEnum (C x)` is `fromEnum x`. That is the
 * same delegation `deriving newtype` performs, so it is asked for here rather
 * than spelled a second time.
 */
function deriveEnum(
    TypeCheckState $state,
    Ast\DataDecl $decl,
    Ast\DerivingClassRef $ref,
): DerivedInstance {
    if (enumDelegatesToNewtype($decl)) {
        return deriveViaNewtype($state, $decl, $ref);
    }

    assertNullaryConstructors($state, $decl, $ref, 'Enum');
    if ($decl->params !== []) {
        throw typeFail(
            $state,
            'cannot derive Enum: type has parameters (Enum requires a nullary type)',
            $ref,
        );
    }

    $ctors = $decl->constructors;
    $head = dataDeclHeadAst($decl);

    return new DerivedInstance(
        'Enum',
        $head,
        [],
        [
            methodDecl('fromEnum', [new Ast\PatVar('__x')], synthesizeFromEnum($ctors, '__x'), $ref),
            methodDecl('toEnum', [new Ast\PatVar('__i')], synthesizeToEnum($ctors, '__i'), $ref),
            methodDecl('succ', [new Ast\PatVar('__x')], synthesizeSucc($ctors, '__x'), $ref),
            methodDecl('pred', [new Ast\PatVar('__x')], synthesizePred($ctors, '__x'), $ref),
        ],
        $ref,
        strategy: 'Stock',
    );
}

/**
 * Whether `deriving Enum` on this declaration delegates to the representation
 * type instead of enumerating constructors.
 *
 * A single-field newtype is not an enumeration, and GHC still derives its `Enum`
 * instance by delegating. Asking this one question here keeps the generated
 * instance, the project-instance stub and the derive decision itself describing
 * the same instance.
 */
function enumDelegatesToNewtype(Ast\DataDecl $decl): bool
{
    return $decl->isNewtype
        && \count($decl->constructors) === 1
        && \count(constructorDeriveFields($decl->constructors[0])) === 1;
}

/** @param list<Ast\ConstructorDecl> $ctors */
function synthesizeFromEnum(array $ctors, string $x): Ast\AstNode
{
    $alts = [];
    foreach ($ctors as $i => $ctor) {
        $alts[] = new Ast\Alt(
            new Ast\PatCon($ctor->name, []),
            new Ast\IntegerLit($i),
        );
    }

    return new Ast\CaseExpr(new Ast\Variable($x), $alts);
}

/** @param list<Ast\ConstructorDecl> $ctors */
function synthesizeToEnum(array $ctors, string $i): Ast\AstNode
{
    $alts = [];
    foreach ($ctors as $k => $ctor) {
        $alts[] = new Ast\Alt(
            new Ast\PatLit($k),
            new Ast\ConstructorRef($ctor->name),
        );
    }
    $alts[] = new Ast\Alt(
        new Ast\PatWild(),
        applyVar('error', new Ast\StringLit('Enum.toEnum: out of range')),
    );

    return new Ast\CaseExpr(new Ast\Variable($i), $alts);
}

/** @param list<Ast\ConstructorDecl> $ctors */
function synthesizeSucc(array $ctors, string $x): Ast\AstNode
{
    $alts = [];
    $n = \count($ctors);
    foreach ($ctors as $i => $ctor) {
        $body = $i + 1 < $n
            ? new Ast\ConstructorRef($ctors[$i + 1]->name)
            : applyVar('error', new Ast\StringLit('Enum.succ: bad argument'));
        $alts[] = new Ast\Alt(new Ast\PatCon($ctor->name, []), $body);
    }

    return new Ast\CaseExpr(new Ast\Variable($x), $alts);
}

/** @param list<Ast\ConstructorDecl> $ctors */
function synthesizePred(array $ctors, string $x): Ast\AstNode
{
    $alts = [];
    foreach ($ctors as $i => $ctor) {
        $body = $i > 0
            ? new Ast\ConstructorRef($ctors[$i - 1]->name)
            : applyVar('error', new Ast\StringLit('Enum.pred: bad argument'));
        $alts[] = new Ast\Alt(new Ast\PatCon($ctor->name, []), $body);
    }

    return new Ast\CaseExpr(new Ast\Variable($x), $alts);
}
