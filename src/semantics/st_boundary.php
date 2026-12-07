<?php declare(strict_types=1);

namespace Moggi\Semantics\StBoundary;

use Moggi\Semantics\TypeExpr\TCon;
use Moggi\Semantics\TypeExpr\TVar;
use Moggi\Semantics\Types\TypeError;
use Moggi\Syntax\Ast;

use function Moggi\Semantics\IntrinsicRegistry\isStIntrinsic;
use function Moggi\Semantics\IntrinsicRegistry\primopArity;
use function Moggi\Semantics\IntrinsicRegistry\stPrimopRole;
use function Moggi\Semantics\IoBoundary\stripConstraints;
use function Moggi\Semantics\IoBoundary\typeMentionsIo;
use function Moggi\Semantics\Kinds\canonicalTypeConName;
use function Moggi\Semantics\TypeExpr\collectTypeVars;
use function Moggi\Semantics\Types\typeAstVars;

/** Validate ST surface constraints on a typed program. */
function validate(Ast\Program $program, string $source = '', string $filename = ''): void
{
    foreach ($program->items as $item) {
        validateItem($item, $source, $filename);
    }
}

function validateItem(Ast\AstNode $item, string $source, string $filename): void
{
    match (\get_class($item)) {
        Ast\FunctionDecl::class => validateFunction($item, $source, $filename),
        Ast\ClassDecl::class => validateClass($item, $source, $filename),
        Ast\DataDecl::class => validateData($item, $source, $filename),
        Ast\TypeSynonymDecl::class => validateTypeSynonym($item, $source, $filename),
        Ast\ForeignImportDecl::class => validateForeign($item, $source, $filename),
        default => null,
    };
}

/**
 * A class method's signature is a promise every instance must keep, so the
 * same surface rule applies to it. An instance method is flattened into a
 * top-level declaration and checked there. A method is never a record
 * selector, so it may not publish an ST value.
 */
function validateClass(Ast\ClassDecl $item, string $source, string $filename): void
{
    foreach ($item->methods as $method) {
        validateFunctionTypeStSurface($method->type, $item, false, $source, $filename);

        if ($method->body !== null) {
            walkRunStChecks($method->body, $source, $filename);
        }
    }
}

function validateTypeSynonym(Ast\TypeSynonymDecl $item, string $source, string $filename): void
{
    if ($item->type === null) {
        return;
    }

    if (synonymHead($item->type) !== null
        && canonicalTypeConName(synonymHead($item->type)) === $item->name) {
        return;
    }

    validateTypeNoStBound($item->type, \array_fill_keys($item->params, true), $item, $source, $filename);
}

/** The head constructor of a synonym RHS (`STRef#` for `type STRef s a = STRef# s a`). */
function synonymHead(Ast\TypeNode $type): ?string
{
    while ($type instanceof Ast\TypeApp && $type->con instanceof Ast\TypeNode) {
        $type = $type->con;
    }

    return $type instanceof Ast\TypeCon ? $type->name : null;
}

function validateFunction(Ast\FunctionDecl $fn, string $source, string $filename): void
{
    if ($fn->signatureOnly) {
        return;
    }

    if ($fn->type !== null) {
        validateFunctionTypeStSurface($fn->type, $fn, $fn->generatedSelector, $source, $filename);
    }

    walkRunStChecks($fn->body, $source, $filename);
}

function validateData(Ast\DataDecl $item, string $source, string $filename): void
{
    if (isTransparentPrimopWrapper($item)) {
        return;
    }

    // A field may carry a thread the declaration itself binds (`data Grid s`
    // with an `STArray s` field): the value then always comes with its thread,
    // and the selectors take that thread from it. A thread that is not a
    // parameter (`data Sneaky = MkSneaky (STRef s Int)`) is still an escape.
    $bound = [];
    foreach ($item->params as $param) {
        $bound[$param->name] = true;
    }

    foreach ($item->constructors as $ctor) {
        foreach ($ctor->fields as $field) {
            validateTypeNoStBound($field->type, $bound, $field->type, $source, $filename);
        }
    }
}

/**
 * A newtype that *is* its primop's public spelling (`newtype ST s a =
 * MkST (ST# s a)`): a single constructor with a single field whose head is
 * the primop the declaration canonically names. Transparent rather than
 * hiding — confinement applies at use sites through the name itself — so
 * it is exempt. Anything else (`newtype Sneaky = MkSneaky (STRef# s a)`)
 * stays rejected: that would smuggle a cell behind an innocent name.
 *
 * A library may also publish a *second* spelling of a machine type under a
 * name of its own ({@see transparentPrimopAliases}): the newtype that carries
 * that name is the same transparent wrapper, one field over the primop type,
 * so it costs nothing at run time and is confined exactly like the type it
 * names.
 */
function isTransparentPrimopWrapper(Ast\DataDecl $item): bool
{
    if (\count($item->constructors) !== 1) {
        return false;
    }

    $fields = $item->constructors[0]->fields;
    if (\count($fields) !== 1) {
        return false;
    }

    $head = synonymHead($fields[0]->type);
    if ($head === null) {
        return false;
    }

    $canonical = canonicalTypeConName($head);
    if ($canonical === $item->name) {
        return true;
    }

    return (transparentPrimopAliases()[$item->name] ?? null) === $canonical;
}

/**
 * The library's secondary spellings of a confined machine type: a public name
 * and the primop type it is a one-field wrapper over.
 *
 * `Data.Array.Byte` names the machine's mutable array of bytes
 * `MutableByteArray`: a byte array *is* a mutable array seen through the index
 * type `Int` and the element type `Word8`, so the wrapper is over `STArray# s
 * Int Word8` and not over an id of its own. `System.Random.Array` names the
 * same machine array `MutableArray`, which is `random`'s name for it, so the
 * wrapper is over a bare `STArray#` there. Registering a name here is what
 * makes the wrapper transparent, and {@see typeMentionsSt} confines it exactly
 * like the id it wraps.
 *
 * @return array<string, string> public name → canonical primop type name
 */
function transparentPrimopAliases(): array
{
    static $table = null;

    return $table ??= [
        'MutableByteArray' => canonicalTypeConName('STArray#'),
        'MutableArray' => canonicalTypeConName('STArray#'),
    ];
}

function validateForeign(Ast\ForeignImportDecl $item, string $source, string $filename): void
{
    if ($item->type !== null && typeMentionsSt($item->type)) {
        fail('foreign imports cannot mention ST (no foreign ST actions in this version)', $item, $source, $filename);
    }
}

function validateFunctionTypeStSurface(
    Ast\TypeNode $type,
    Ast\AstNode $owner,
    bool $selector,
    string $source,
    string $filename,
): void {
    $fn = $owner;
    $result = stripConstraints($type);
    $return = $result;
    while ($return instanceof Ast\TypeArrow) {
        $return = $return->to;
    }

    $returnsSt = isStType($return);

    if ($returnsSt && typeMentionsIo($return)) {
        fail('ST-returning types cannot mention IO', at($return, $fn), $source, $filename);
    }

    $cursor = stripConstraints($type);
    while ($cursor instanceof Ast\TypeArrow) {
        if ($returnsSt && typeMentionsIo($cursor->from)) {
            fail('ST-returning functions cannot take IO arguments', at($cursor->from, $fn), $source, $filename);
        }
        $cursor = $cursor->to;
    }

    if (! $returnsSt) {
        validateReturnTypeStSurface($type, $return, $fn, $selector, $source, $filename);
    } elseif (isNestedStType($return)) {
        fail('nested ST actions are not supported', at($return, $fn), $source, $filename);
    }
}

/**
 * The node to blame: the type itself when the checker left it located,
 * else the function (inferred types carry no source positions).
 */
function at(Ast\AstNode $node, Ast\AstNode $owner): Ast\AstNode
{
    return $node->line > 0 ? $node : $owner;
}

/**
 * A non-ST result may mention a thread only when the same declaration binds it:
 * a data field when the declaration's parameters bind it, a synonym when the
 * synonym's parameters do. `RealWorld#` and a bare ST constructor have no
 * variable to bind, so they never pass.
 *
 * @param array<string, true> $bound
 */
function validateTypeNoStBound(Ast\TypeNode $type, array $bound, Ast\AstNode $at, string $source, string $filename): void
{
    $threads = stThreadVarsIn($type);
    if ($threads === [] && typeMentionsSt($type)) {
        fail('ST values are forbidden outside an ST-returning function', $at, $source, $filename);
    }

    foreach (\array_keys($threads) as $thread) {
        if ($thread === '' || ! isset($bound[$thread])) {
            fail('ST values are forbidden outside an ST-returning function', $at, $source, $filename);
        }
    }
}

/**
 * A pure signature may have an ST result only as a generated record selector:
 * `gChars :: Grid s -> STArray s Int Char` takes the thread from the value it
 * is given, so the caller already holds it and nothing escapes. A function the
 * checker did not generate as a selector cannot prove its result belongs to the
 * caller's thread -- `sneak :: Box s -> STRef s Int` can make a cell in a run
 * of its own, and so can a hand-written stand-in for a field name -- so it is
 * refused however its arguments are shaped. A signature with no thread-carrying
 * argument (`bad :: STRef s Int`) has no thread in scope at all.
 */
function validateReturnTypeStSurface(
    Ast\TypeNode $signature,
    Ast\TypeNode $return,
    Ast\AstNode $owner,
    bool $selector,
    string $source,
    string $filename,
): void {
    $threads = stThreadVarsIn($return);
    if ($threads === []) {
        if (typeMentionsSt($return)) {
            fail('ST values are forbidden outside an ST-returning function', at($return, $owner), $source, $filename);
        }

        return;
    }

    $available = [];
    $cursor = stripConstraints($signature);
    while ($cursor instanceof Ast\TypeArrow) {
        foreach (\array_keys(typeAstVars($cursor->from)) as $name) {
            $available[$name] = true;
        }
        $cursor = $cursor->to;
    }

    foreach (\array_keys($threads) as $thread) {
        if ($thread === '' || ! isset($available[$thread])) {
            fail('ST values are forbidden outside an ST-returning function', at($return, $owner), $source, $filename);
        }
    }

    if (! $selector) {
        fail(
            'a pure result may carry an ST value only through a record selector of the data declaration that binds its thread',
            at($return, $owner),
            $source,
            $filename,
        );
    }
}

/**
 * The thread variables an ST mention carries, keyed by name of the type
 * variable bound to the thread. The empty key stands for a thread that is not a
 * variable -- `RealWorld#`, a concrete type, or a bare ST constructor -- which
 * no declaration can bind.
 *
 * @return array<string, true>
 */
function stThreadVarsIn(Ast\TypeNode $type): array
{
    $vars = [];
    stThreadVarsInto($type, $vars);

    return $vars;
}

/** @param array<string, true> $vars */
function stThreadVarsInto(Ast\TypeNode $type, array &$vars): void
{
    if ($type instanceof Ast\TypeCon) {
        if (typeMentionsSt($type)) {
            $vars[''] = true;
        }

        return;
    }

    if ($type instanceof Ast\TypeApp) {
        // The type application may be n-ary or left-nested; flatten the spine so
        // the thread argument is read from the whole application, not from the
        // node that happens to carry the last argument.
        $head = $type;
        $args = [];
        while ($head instanceof Ast\TypeApp) {
            \array_unshift($args, ...$head->args);
            $head = $head->con;
        }

        if ($head instanceof Ast\TypeCon && takesThreadArgument($head->name)) {
            $thread = $args[0] ?? null;
            $vars[$thread instanceof Ast\TypeVar ? $thread->name : ''] = true;
        }

        // `TypeRep a` and `Proxy a` describe `a`; an ST index there is metadata,
        // not a confined value, exactly as `typeMentionsSt` treats it.
        if (isStMetadataApplication($type)) {
            return;
        }

        foreach ($args as $arg) {
            stThreadVarsInto($arg, $vars);
        }

        return;
    }

    if ($type instanceof Ast\TypeArrow) {
        stThreadVarsInto($type->from, $vars);
        stThreadVarsInto($type->to, $vars);

        return;
    }

    if ($type instanceof Ast\TypeConstrained) {
        foreach ($type->constraints as $constraint) {
            stThreadVarsInto($constraint, $vars);
        }
        stThreadVarsInto($type->body, $vars);
    }
}

/** Whether the type constructor's first argument is its state thread. */
function takesThreadArgument(string $name): bool
{
    return isStTypeConName($name)
        || isStRefTypeConName($name)
        || isStArrayTypeConName($name)
        || isset(transparentPrimopAliases()[$name]);
}

/** The ST type constructor: the kernel id `ST#`, or the name the library publishes it under. */
function isStTypeConName(string $name): bool
{
    return $name === 'ST#' || $name === canonicalTypeConName('ST#');
}

function isStRefTypeConName(string $name): bool
{
    return $name === 'STRef#' || $name === canonicalTypeConName('STRef#');
}

/**
 * The mutable array type constructor: the kernel id `STArray#`, or the name
 * the array library publishes it under. An `STArray` value is confined like a
 * cell: it may only appear inside `ST` (or behind the transparent `STArray`
 * newtype itself), never in a pure result, a data field, or a synonym.
 */
function isStArrayTypeConName(string $name): bool
{
    return $name === 'STArray#' || $name === canonicalTypeConName('STArray#');
}

function isRealWorldTypeConName(string $name): bool
{
    return $name === 'RealWorld#' || $name === canonicalTypeConName('RealWorld#');
}

function isStType(Ast\TypeNode $type): bool
{
    return $type instanceof Ast\TypeApp
        && $type->con instanceof Ast\TypeCon
        && isStTypeConName($type->con->name);
}

function isNestedStType(Ast\TypeNode $type): bool
{
    if (! isStType($type)) {
        return false;
    }

    $inner = $type->args[1] ?? null;

    return $inner instanceof Ast\TypeNode && isStType($inner);
}

/**
 * A `TypeRep a` or `Proxy a` application: `a` is the type being described or
 * tagged, not a value of that type, so an ST index here is metadata and not a
 * confined value.
 */
function isStMetadataApplication(Ast\TypeApp $type): bool
{
    $head = $type->con;
    while ($head instanceof Ast\TypeApp) {
        $head = $head->con;
    }

    if (! $head instanceof Ast\TypeCon) {
        return false;
    }

    $name = canonicalTypeConName($head->name);

    return $name === 'TypeRep' || $name === 'Proxy';
}

function typeMentionsSt(Ast\TypeNode $type): bool
{
    if ($type instanceof Ast\TypeCon) {
        return isStTypeConName($type->name)
            || isStRefTypeConName($type->name)
            || isStArrayTypeConName($type->name)
            || isset(transparentPrimopAliases()[$type->name])
            || isRealWorldTypeConName($type->name);
    }

    if ($type instanceof Ast\TypeApp) {
        return typeMentionsSt($type->con)
            || (! isStMetadataApplication($type)
                && \array_any($type->args, static fn (Ast\TypeNode $arg): bool => typeMentionsSt($arg)));
    }

    if ($type instanceof Ast\TypeArrow) {
        return typeMentionsSt($type->from) || typeMentionsSt($type->to);
    }

    if ($type instanceof Ast\TypeConstrained) {
        return \array_any($type->constraints, static fn (Ast\TypeNode $c): bool => typeMentionsSt($c))
            || typeMentionsSt($type->body);
    }

    return false;
}

/**
 * Check every ST eliminator use in a body, in any function kind: each ST
 * primop must be saturated, and each `runST#` must not let its thread
 * escape. All other ST values are inert descriptions and need no check —
 * confinement is enforced on types (signatures, fields, synonyms), where
 * an escape would have to surface.
 */
function walkRunStChecks(Ast\AstNode $expr, string $source, string $filename): void
{
    if ($expr instanceof Ast\IntrinsicCall && isStIntrinsic($expr->name)) {
        validateStPrimop($expr, $source, $filename);
        if ($expr->name === 'runST#') {
            checkRunStEscape($expr, $source, $filename);
        }
    }

    foreach (childExpressions($expr) as $child) {
        walkRunStChecks($child, $source, $filename);
    }
}

/**
 * An ST primop's arity is the one its scheme declares, so the check cannot
 * disagree with the signature the checker resolved.
 */
function validateStPrimop(Ast\IntrinsicCall $expr, string $source, string $filename): void
{
    $role = stPrimopRole($expr->name);
    $arity = primopArity($expr->name);
    if ($role === null || $arity === null) {
        fail('unknown ST intrinsic', $expr, $source, $filename);
    }

    if (\count($expr->args) !== $arity) {
        fail(
            \sprintf('%s expects %d argument%s', $expr->name, $arity, $arity === 1 ? '' : 's'),
            $expr,
            $source,
            $filename,
        );
    }
}

/**
 * The `runST#` escape check: with argument type `ST s a`, the thread
 * variable `s` must not occur free in `a`, so no cell of that thread can
 * leave it.
 */
function checkRunStEscape(Ast\IntrinsicCall $expr, string $source, string $filename): void
{
    $arg = $expr->args[0] ?? null;
    if (! $arg instanceof Ast\AstNode) {
        return;
    }

    $argType = $arg->inferredInternalType;
    if (! $argType instanceof TCon
        || ! isStTypeConName($argType->name)
        || \count($argType->args) < 2
    ) {
        fail('runST# argument must have type ST s a', $arg, $source, $filename);
    }

    $thread = $argType->args[0];
    $result = $argType->args[1];
    if (! $thread instanceof TVar) {
        fail('runST# cannot run the shared RealWorld thread', $expr, $source, $filename);
    }

    if (isset(collectTypeVars($result, [])[$thread->name])) {
        fail(
            'runST# would let the state thread escape (thread variable occurs in the result type)',
            $expr,
            $source,
            $filename,
        );
    }
}

/** @return list<Ast\AstNode> */
function childExpressions(Ast\AstNode $expr): array
{
    $children = [];
    foreach (\get_object_vars($expr) as $key => $value) {
        if ($key === 'inferredType' || $key === 'inferredInternalType') {
            continue;
        }

        if ($value instanceof Ast\AstNode) {
            $children[] = $value;
        } elseif (\is_array($value)) {
            foreach ($value as $child) {
                if ($child instanceof Ast\AstNode) {
                    $children[] = $child;
                }
            }
        }
    }

    return $children;
}

function fail(string $message, Ast\AstNode $at, string $source, string $filename): never
{
    throw new TypeError(
        $message,
        $filename,
        $source,
        $at->line,
        $at->col,
        $at->endCol,
    );
}
