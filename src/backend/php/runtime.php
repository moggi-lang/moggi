<?php declare(strict_types=1);

namespace Moggi;

if (!\defined('STDIN')) {
    \define('STDIN', \fopen('php://stdin', 'rb'));
}
if (!\defined('STDOUT')) {
    \define('STDOUT', \fopen('php://stdout', 'wb'));
}
if (!\defined('STDERR')) {
    \define('STDERR', \fopen('php://stderr', 'wb'));
}

/**
 * Apply one or more arguments to a partial application or a PHP callable.
 *
 * A partial application is a plain value, not a deferred computation: Moggi is
 * strict, so every argument in the cell is already evaluated and supplying the
 * last one calls the target there and then. Cells are
 * `['__partial', arity, callableName, ...appliedArgs]`; a callable array has no
 * `__partial` head and is invoked directly.
 *
 * Hot path. Every unsaturated curried call funnels through here, so the
 * saturation cases are spelled out for the shapes the backends actually emit
 * (one remaining argument is by far the most common) and the partial-extension
 * case grows the cell in place instead of rebuilding it with array_slice.
 *
 * `$fn` is a by-value parameter, so `$fn[] = ...` is safe: PHP copies on write
 * only if the caller still holds a reference to the same cell.
 *
 * The parameter is `callable|array`, not just `callable`: a partial cell is an
 * array that is *not* callable, so the `array` member is what admits it, while
 * `callable` is what rejects a stray int/float/null/object. Both members carry
 * weight. Because the type check runs at the boundary, the body needs no
 * `is_callable()` of its own — a non-array argument is callable by construction.
 *
 * @param callable|array<int|string, mixed> $fn
 */
function __apply(callable|array $fn, mixed ...$args): mixed
{
    if (\is_array($fn)) {
        if (($fn[0] ?? null) !== '__partial') {
            return $fn(...$args);
        }

        $arity = $fn[1];
        $applied = \count($fn) - 3;
        $incoming = \count($args);

        if ($applied + $incoming < $arity) {
            if ($incoming === 1) {
                $fn[] = $args[0];

                return $fn;
            }
            foreach ($args as $arg) {
                $fn[] = $arg;
            }

            return $fn;
        }

        $need = $arity - $applied;
        $name = $fn[2];

        if ($need <= 0) {
            $result = $name(...\array_slice($fn, 3, $arity));

            return __applyRemaining($result, $incoming === 0 ? [] : $args);
        }

        if ($applied === 0) {
            $result = $name(...\array_slice($args, 0, $arity));

            return __applyRemaining($result, $incoming === $arity ? [] : \array_slice($args, $arity));
        }

        if ($incoming === $need) {
            if ($need === 1) {
                $last = $args[0];

                return match ($applied) {
                    1 => $name($fn[3], $last),
                    2 => $name($fn[3], $fn[4], $last),
                    3 => $name($fn[3], $fn[4], $fn[5], $last),
                    default => $name(...[...\array_slice($fn, 3), $last]),
                };
            }

            $result = [];
            if ($applied === 1) {
                $result[0] = $fn[3];
                $i = 1;
            } elseif ($applied === 2) {
                $result[0] = $fn[3];
                $result[1] = $fn[4];
                $i = 2;
            } elseif ($applied === 3) {
                $result[0] = $fn[3];
                $result[1] = $fn[4];
                $result[2] = $fn[5];
                $i = 3;
            } else {
                $i = 0;
                for (; $i < $applied; ++$i) {
                    $result[$i] = $fn[$i + 3];
                }
            }
            for ($j = 0; $j < $need; ++$j) {
                $result[$i++] = $args[$j];
            }

            return $name(...$result);
        }

        $all = [...\array_slice($fn, 3), ...\array_slice($args, 0, $need)];
        $result = $name(...$all);

        return __applyRemaining($result, \array_slice($args, $need));
    }

    $callable = $fn;
    if (! ($callable instanceof \Closure) && ! (\is_string($callable) && ! \str_contains($callable, '::'))) {
        $callable = \Closure::fromCallable($callable);
    }

    $ref = new \ReflectionFunction($callable);
    $arity = $ref->getNumberOfParameters();
    $incoming = \count($args);
    if ($ref->isVariadic() && $incoming >= 1) {
        return $callable(...$args);
    }
    if ($incoming < $arity) {
        return ['__partial', $arity, $callable, ...$args];
    }
    if ($incoming === $arity) {
        return $callable(...$args);
    }

    $result = $callable(...\array_slice($args, 0, $arity));

    return __applyRemaining($result, \array_slice($args, $arity));
}

/**
 * Apply arguments left over after one curried stage saturated.
 *
 * A stage that returns a partial cell or a callable hands the stage on, so
 * composition applied by `foldr` works. A stage that returns a plain value
 * keeps the existing permissive contract: extra arguments are ignored.
 *
 * @param list<mixed> $args
 */
function __applyRemaining(mixed $result, array $args): mixed
{
    if ($args === []) {
        return $result;
    }
    if (\is_array($result) && ($result[0] ?? null) === '__partial') {
        return __apply($result, ...$args);
    }
    if (\is_callable($result)) {
        return __apply($result, ...$args);
    }

    return $result;
}

/**
 * The arity of a callable, caching the lookup for closures and function names.
 *
 * Used once per byte-wise walk to choose a direct call over `__apply`; the
 * lookup happens outside the byte loop.
 */
function __callableArity(callable $fn): int
{
    static $closureArity = null;
    static $functionArity = [];

    if ($fn instanceof \Closure) {
        $closureArity ??= new \WeakMap();
        $arity = $closureArity[$fn] ?? null;
        if ($arity === null) {
            $arity = (new \ReflectionFunction($fn))->getNumberOfParameters();
            $closureArity[$fn] = $arity;
        }

        return $arity;
    }

    if (\is_string($fn) && ! \str_contains($fn, '::')) {
        $arity = $functionArity[$fn] ?? null;
        if ($arity === null) {
            $arity = (new \ReflectionFunction($fn))->getNumberOfParameters();
            $functionArity[$fn] = $arity;
        }

        return $arity;
    }

    return (new \ReflectionFunction(\Closure::fromCallable($fn)))->getNumberOfParameters();
}

/** A direct one-byte callback for a saturated function value, or null. */
function __mapCallback(callable|array $fn): ?callable
{
    if (\is_array($fn)) {
        if (($fn[0] ?? null) !== '__partial') {
            return null;
        }
        $arity = $fn[1];
        $applied = \count($fn) - 3;
        if ($applied + 1 !== $arity) {
            return null;
        }
        $name = $fn[2];
        if ($applied === 0) {
            return static fn (int $byte): mixed => $name($byte);
        }
        if ($applied === 1) {
            $a = $fn[3];

            return static fn (int $byte): mixed => $name($a, $byte);
        }
        $prefix = \array_slice($fn, 3);

        return static fn (int $byte): mixed => $name(...[...$prefix, $byte]);
    }

    return __callableArity($fn) <= 1 ? $fn : null;
}

/** A direct two-byte callback for a saturated function value, or null. */
function __zipCallback(callable|array $fn): ?callable
{
    if (\is_array($fn)) {
        if (($fn[0] ?? null) !== '__partial') {
            return null;
        }
        $arity = $fn[1];
        $applied = \count($fn) - 3;
        if ($applied + 2 !== $arity) {
            return null;
        }
        $name = $fn[2];
        if ($applied === 0) {
            return static fn (int $x, int $y): mixed => $name($x, $y);
        }
        if ($applied === 1) {
            $a = $fn[3];

            return static fn (int $x, int $y): mixed => $name($a, $x, $y);
        }
        $prefix = \array_slice($fn, 3);

        return static fn (int $x, int $y): mixed => $name(...[...$prefix, $x, $y]);
    }

    return __callableArity($fn) === 2 ? $fn : null;
}

/**
 * Find one byte string inside another, or -1 when it is absent.
 */
function __findSubstring(string $needle, string $hay): int
{
    $pos = \strpos($hay, $needle);

    return $pos === false ? -1 : $pos;
}

/** One host byte that equals the given byte, or -1 when it is absent. */
function __findByte(int $byte, string $hay): int
{
    $pos = \strpos($hay, \chr($byte));

    return $pos === false ? -1 : $pos;
}

/** Number of occurrences of one byte in a byte string. */
function __countBytes(int $byte, string $hay): int
{
    return \substr_count($hay, \chr($byte));
}

/** Split a byte string on one byte; an empty input gives the empty list. */
function __splitBytes(int $byte, string $bytes): mixed
{
    if ($bytes === '') {
        return null;
    }

    return listFromArray(\explode(\chr($byte), $bytes));
}

/** Split on every byte satisfying the predicate; an empty input gives []. */
function __splitWithBytes(callable|array $fn, string $bytes): mixed
{
    $length = \strlen($bytes);
    if ($length === 0) {
        return null;
    }

    $out = [];
    $start = 0;
    $call = __mapCallback($fn);
    if ($call === null) {
        for ($i = 0; $i < $length; ++$i) {
            if (__apply($fn, \ord($bytes[$i]))) {
                $out[] = \substr($bytes, $start, $i - $start);
                $start = $i + 1;
            }
        }
    } else {
        for ($i = 0; $i < $length; ++$i) {
            if ($call(\ord($bytes[$i]))) {
                $out[] = \substr($bytes, $start, $i - $start);
                $start = $i + 1;
            }
        }
    }
    $out[] = \substr($bytes, $start, $length - $start);

    return listFromArray($out);
}

/** Keep the bytes for which the predicate answers true. */
function __filterBytes(callable|array $fn, string $bytes): string
{
    $length = \strlen($bytes);
    if ($length === 0) {
        return '';
    }

    $out = '';
    $call = __mapCallback($fn);
    if ($call === null) {
        for ($i = 0; $i < $length; ++$i) {
            if (__apply($fn, \ord($bytes[$i]))) {
                $out .= $bytes[$i];
            }
        }

        return $out;
    }
    for ($i = 0; $i < $length; ++$i) {
        if ($call(\ord($bytes[$i]))) {
            $out .= $bytes[$i];
        }
    }

    return $out;
}

/** Whether any byte satisfies the predicate. */
function __anyBytes(callable|array $fn, string $bytes): bool
{
    $length = \strlen($bytes);
    $call = __mapCallback($fn);
    if ($call === null) {
        for ($i = 0; $i < $length; ++$i) {
            if (__apply($fn, \ord($bytes[$i]))) {
                return true;
            }
        }

        return false;
    }
    for ($i = 0; $i < $length; ++$i) {
        if ($call(\ord($bytes[$i]))) {
            return true;
        }
    }

    return false;
}

/** Whether every byte satisfies the predicate. */
function __allBytes(callable|array $fn, string $bytes): bool
{
    $length = \strlen($bytes);
    $call = __mapCallback($fn);
    if ($call === null) {
        for ($i = 0; $i < $length; ++$i) {
            if (! __apply($fn, \ord($bytes[$i]))) {
                return false;
            }
        }

        return true;
    }
    for ($i = 0; $i < $length; ++$i) {
        if (! $call(\ord($bytes[$i]))) {
            return false;
        }
    }

    return true;
}

/** First byte index satisfying the predicate, or -1 when none does. */
function __findIndexBytes(callable|array $fn, string $bytes): int
{
    $length = \strlen($bytes);
    $call = __mapCallback($fn);
    if ($call === null) {
        for ($i = 0; $i < $length; ++$i) {
            if (__apply($fn, \ord($bytes[$i]))) {
                return $i;
            }
        }

        return -1;
    }
    for ($i = 0; $i < $length; ++$i) {
        if ($call(\ord($bytes[$i]))) {
            return $i;
        }
    }

    return -1;
}

/**
 * `map` over a PHP byte string, one host byte at a time.
 *
 * The callback is resolved once, outside the loop, so a saturated function
 * calls directly and every other shape falls back to `__apply` per byte. The
 * result is the same as `__apply($fn, $byte)` and `chr` for each byte.
 */
function __mapBytes(callable|array $fn, string $bytes): string
{
    $length = \strlen($bytes);
    if ($length === 0) {
        return '';
    }

    $out = '';
    $call = __mapCallback($fn);
    if ($call === null) {
        for ($i = 0; $i < $length; ++$i) {
            $out .= \chr(__apply($fn, \ord($bytes[$i])));
        }

        return $out;
    }

    for ($i = 0; $i < $length; ++$i) {
        $out .= \chr($call(\ord($bytes[$i])));
    }

    return $out;
}

/**
 * `zipWith` over two PHP byte strings, one host byte pair at a time.
 *
 * Answers the same bytes as `Data.ByteString.packZipWith` on PHP. A saturated
 * callback calls directly; every other shape uses the same two-step `__apply`
 * a curried call would, so a callback that returns a function keeps its
 * meaning.
 */
function __zipWithBytes(callable|array $fn, string $left, string $right): string
{
    $length = \min(\strlen($left), \strlen($right));
    if ($length === 0) {
        return '';
    }

    $out = '';
    $call = __zipCallback($fn);
    if ($call === null) {
        for ($i = 0; $i < $length; ++$i) {
            $out .= \chr(__apply(__apply($fn, \ord($left[$i])), \ord($right[$i])));
        }

        return $out;
    }

    for ($i = 0; $i < $length; ++$i) {
        $out .= \chr($call(\ord($left[$i]), \ord($right[$i])));
    }

    return $out;
}

/**
 * Strict fixpoint — `Data.Function.fix` (`fix#`).
 *
 * `fix f` applies `f` to a self-reference that memoises `fix f` and forwards
 * every further argument to it, i.e. a value behaving like `\x -> fix f x`.
 * The reference is only forced when `f` actually uses it, so recursion is
 * expressible under strict evaluation:
 *
 *     fix (\rec -> \n -> if n <= 1 then 1 else n * rec (n - 1))
 *
 * The self-reference is declared with arity 0 so `__apply` never mistakes a
 * bare use of it for a partial application; real arguments arrive through
 * func_get_args().
 *
 * @param callable|array<int|string, mixed> $f
 */
function fix(callable|array $f): mixed
{
    $value = null;
    $done = false;
    $self = null;
    $self = static function () use ($f, &$value, &$done, &$self): mixed {
        if (! $done) {
            $done = true;
            $value = __apply($f, $self);
        }

        $args = \func_get_args();

        return $args === [] ? $value : __apply($value, ...$args);
    };

    return __apply($f, $self);
}

/**
 * The guarded cell behind `Control.Monad.Fix.mfix`: the self-reference handed
 * to the builder and the publisher that defines it.
 *
 * The reference forwards to the published value — `self`, `self 5`,
 * `self "x"` — so recursion expressed through it works once publication has
 * happened. A read before then is a fixed point demanded before it exists; that
 * is a black hole, not a value, so it raises the same `ErrorCall` `error#`
 * raises instead of answering a placeholder. The state distinguishes a value
 * that was never published from one whose definition is still running.
 *
 * @return array{0: \Closure, 1: \Closure}
 */
function mfixCell(): array
{
    $value = null;
    $state = 0;
    $self = static function () use (&$value, &$state): mixed {
        if ($state !== 2) {
            throwErrorCall($state === 1
                ? 'the recursive value is demanded while it is being defined'
                : 'the recursive value was demanded before it was initialized');
        }

        $args = \func_get_args();

        return $args === [] ? $value : __apply($value, ...$args);
    };
    $publish = static function ($x) use (&$value, &$state): mixed {
        $value = $x;
        $state = 2;

        return $x;
    };
    $state = 1;

    return [$self, $publish];
}

/**
 * Guarded fixed point for `IO` (`mfixIO#`): run the action the builder returns
 * with the self-reference still undefined, publish the result, and answer it.
 * An effect that demands the reference before that reads the black hole.
 *
 * @param callable|array<int|string, mixed> $f
 */
function mfixIO(callable|array $f): mixed
{
    [$self, $publish] = mfixCell();
    $action = __apply($f, $self);
    $result = ($action[1])();
    $publish($result);

    return $result;
}

/**
 * Guarded fixed point for the pure monads (`mfixPure#`): the builder returns
 * the monadic value, `$test` says whether it carries a value to publish, and
 * `$extract` projects that value. A value the builder answers without one —
 * `Nothing`, `Left` — has no fixed point to tie, so nothing is published and
 * the answer stays the one the builder gave.
 *
 * @param callable|array<int|string, mixed> $build
 * @param callable|array<int|string, mixed> $test
 * @param callable|array<int|string, mixed> $extract
 */
function mfixValue(callable|array $build, callable|array $test, callable|array $extract): mixed
{
    [$self, $publish] = mfixCell();
    $result = __apply($build, $self);
    if (__apply($test, $result) === true) {
        $publish(__apply($extract, $result));
    }

    return $result;
}

/**
 * A mutable cell living in one state thread: the `STRef` an ST action
 * allocates and touches. An object (not an array) because PHP arrays are
 * copy-on-write values while objects are references — a cell must be
 * shared by every description that names it.
 */
final class StRef
{
    public function __construct(public mixed $v)
    {
    }
}

/** An `IORef`: one value an `IO` action can replace. */
final class IORef
{
    public function __construct(public mixed $v)
    {
    }
}

/**
 * A nested MVar handle inside an MVar payload.
 *
 * `parallel\Sync` and `parallel\Channel` cannot be serialized, so an MVar
 * value that contains another MVar (a `Chan` is the common case) is written to
 * a named relay channel. The serializable envelope then carries only this
 * reference; the receiving thread opens the relay and recovers the original
 * pair. A fresh relay is made for every encode, so a later `readMVar` that
 * re-sends the value does not reuse an exhausted relay. The stable id is
 * carried in the reference too: PHP arrays are values, so comparing their
 * wrappers with `===` would make the same MVar appear different after a
 * relay round-trip.
 */
final class ConcurrentMVarRef
{
    public function __construct(public string $name, public string $id)
    {
    }
}

/**
 * Run an IO action. `null` is the erased unit action: the compiler emits the
 * tail of a boxed do-block as `ioRun(null)`, and running it is a no-op.
 */
function ioRun(mixed $action): mixed
{
    if ($action === null) {
        return null;
    }

    return ($action[1])();
}

/**
 * One cons cell of a PHP-backend list.
 *
 * A list is a chain of cells ending in `null`. An object makes consing and
 * taking the tail O(1): the old array encoding, `[$x, ...$tail]`, copied the
 * tail, and a tail-recursive builder then kept every intermediate copy alive,
 * so building a 5000-element list cost O(n^2) memory. Objects also keep a host
 * PHP array coming back from `foreign php` distinguishable from a cell; the
 * list helpers below accept such an array as a list too.
 */
final class ListCell
{
    public function __construct(public mixed $head, public mixed $tail)
    {
    }
}

/** Nil is `null`; a host array from `foreign php` may be an empty list too. */
function listIsNil(mixed $list): bool
{
    return $list === null || $list === [];
}

/**
 * Whether a `String` is empty, for a pattern `[]` over one.
 *
 * `String` is a host string of Unicode scalars (see "Data.String.PHP"), so the
 * empty string is the only empty `String`.
 */
function stringIsNil(mixed $string): bool
{
    return $string === '';
}

/** The first scalar of a `String` as a `Char`, for a pattern `c : cs`. */
function stringHead(mixed $string): int
{
    return \mb_ord(\mb_substr((string) $string, 0, 1, 'UTF-8'), 'UTF-8');
}

/** The rest of a `String` after its first scalar, for a pattern `c : cs`. */
function stringTail(mixed $string): string
{
    return \mb_substr((string) $string, 1, null, 'UTF-8');
}

/** The end cursor of a `String` in the PHP backend's byte-offset cursor model. */
function stringCursorEnd(mixed $string): int
{
    return \strlen((string) $string);
}

/** The Unicode scalar at a UTF-8 byte cursor. */
function stringCursorChar(mixed $string, int $offset): int
{
    $s = (string) $string;
    $b0 = \ord($s[$offset]);
    if ($b0 < 0x80) {
        return $b0;
    }
    if (($b0 & 0xE0) === 0xC0) {
        return (($b0 & 0x1F) << 6) | (\ord($s[$offset + 1]) & 0x3F);
    }
    if (($b0 & 0xF0) === 0xE0) {
        return (($b0 & 0x0F) << 12)
            | ((\ord($s[$offset + 1]) & 0x3F) << 6)
            | (\ord($s[$offset + 2]) & 0x3F);
    }

    return (($b0 & 0x07) << 18)
        | ((\ord($s[$offset + 1]) & 0x3F) << 12)
        | ((\ord($s[$offset + 2]) & 0x3F) << 6)
        | (\ord($s[$offset + 3]) & 0x3F);
}

/** The next UTF-8 byte cursor after the scalar at @offset. */
function stringCursorNext(mixed $string, int $offset): int
{
    $b = \ord(((string) $string)[$offset]);
    if ($b < 0x80) {
        return $offset + 1;
    }
    if (($b & 0xE0) === 0xC0) {
        return $offset + 2;
    }
    if (($b & 0xF0) === 0xE0) {
        return $offset + 3;
    }

    return $offset + 4;
}

/** The substring from one UTF-8 byte cursor to another. */
function stringSliceCursor(mixed $string, int $start, int $end): string
{
    return \substr((string) $string, $start, $end - $start);
}

function listCons(mixed $head, mixed $tail): ListCell
{
    return new ListCell($head, $tail);
}

function listHead(mixed $list): mixed
{
    return $list instanceof ListCell ? $list->head : $list[0];
}

function listTail(mixed $list): mixed
{
    if ($list instanceof ListCell) {
        return $list->tail;
    }

    return listFromArray(\array_slice($list, 1));
}

/**
 * Append two lists, `(++)`.
 *
 * The first list's spine is copied once, by consing from the last head
 * backwards so every cons is O(1); the second list is shared as the result's
 * tail, which is the same sharing `(++)` has on every other backend.
 */
function listAppend(mixed $xs, mixed $ys): mixed
{
    $heads = [];
    while (! listIsNil($xs)) {
        if ($xs instanceof ListCell) {
            $heads[] = $xs->head;
            $xs = $xs->tail;
        } else {
            foreach ($xs as $item) {
                $heads[] = $item;
            }
            $xs = null;
        }
    }

    $result = $ys;
    for ($i = \count($heads) - 1; $i >= 0; --$i) {
        $result = new ListCell($heads[$i], $result);
    }

    return $result;
}

/** Element equality, using the same `===` the array encoding compared with. */
function listEquals(mixed $left, mixed $right): bool
{
    while (! listIsNil($left) && ! listIsNil($right)) {
        if (listHead($left) !== listHead($right)) {
            return false;
        }
        $left = listTail($left);
        $right = listTail($right);
    }

    return listIsNil($left) && listIsNil($right);
}

/** Lexicographic comparison, answering the `Ordering` tag. */
function listCompare(mixed $left, mixed $right): array
{
    while (! listIsNil($left) && ! listIsNil($right)) {
        $ordering = listHead($left) <=> listHead($right);
        if ($ordering < 0) {
            return ['LT'];
        }
        if ($ordering > 0) {
            return ['GT'];
        }
        $left = listTail($left);
        $right = listTail($right);
    }
    if (listIsNil($left)) {
        return listIsNil($right) ? ['EQ'] : ['LT'];
    }

    return ['GT'];
}

/** A Moggi list (cells or a host array) as a host array, for `foreign php`. */
function listToArray(mixed $list): array
{
    $out = [];
    while (! listIsNil($list)) {
        if ($list instanceof ListCell) {
            $out[] = $list->head;
            $list = $list->tail;
        } else {
            foreach ($list as $item) {
                $out[] = $item;
            }
            $list = null;
        }
    }

    return $out;
}

/** Turn a host array into a list, in order; the reverse of {@see listToArray()}. */
function listFromArray(array $items): mixed
{
    $result = null;
    for ($i = \count($items) - 1; $i >= 0; --$i) {
        $result = new ListCell($items[$i], $result);
    }

    return $result;
}

/** The id of the current Moggi thread; forked threads carry the id they were given. */
function concurrentMyThreadId(): int
{
    return (int) ($GLOBALS['__moggiThreadId'] ?? 0);
}

/**
 * The prefix an MVar payload uses when the value has to cross the
 * `ext-parallel` boundary as a serialized string. A leading NUL keeps it out
 * of the range of ordinary user strings; a user string that does start with
 * it is escaped by serializing that string too.
 */
const CONCURRENT_MVAR_SERIALIZED = "\0moggi:mvar\0";

/**
 * Whether a value is an instance of one of the optional `parallel` classes.
 *
 * The extension is not part of this PHP build, so naming `parallel\Sync` or
 * `parallel\Channel` in an `instanceof` would leave an unresolved class name in
 * the compiler's class-reference scan. Matching the class string keeps the
 * runtime independent of the extension's presence in the source tree.
 */
function concurrentIsParallelClass(mixed $value, string $class): bool
{
    return \is_object($value) && $value::class === 'parallel\\' . $class;
}

/**
 * Turn an MVar value into something an `ext-parallel` channel accepts.
 *
 * Channels carry scalars and `parallel` objects only, so arrays (and ordinary
 * objects) are serialized into a string here and restored by
 * {@see concurrentMVarDecode()}. This keeps `MVar (Either e a)` and every
 * other algebraic value working across PHP threads without pushing the
 * restriction onto every user of `MVar`.
 */
function concurrentMVarEncode(mixed $value): mixed
{
    if (\is_object($value) && \str_starts_with($value::class, 'parallel\\')) {
        return $value;
    }
    if (\is_array($value)
        || \is_object($value)
        || (\is_string($value) && \str_starts_with($value, CONCURRENT_MVAR_SERIALIZED))) {
        try {
            return CONCURRENT_MVAR_SERIALIZED . \serialize(concurrentMVarTransferable($value));
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                'MVar cannot share a value of type ' . \get_debug_type($value) . ': ' . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    return $value;
}

/**
 * Drop state that belongs to the thread that raised an exception.
 *
 * A `SomeException#` carries its host `MoggiException` in slot 4 so a report
 * can show where it was raised, and its annotation-context in slot 5 whose
 * dictionary entries hold PHP closures. Neither is serializable; the rendered
 * context text in slot 8 keeps the user-facing context across the thread. The
 * tag, payload, display, show, type, rendered context and backtrace flag
 * already in slots 1-3 and 6-9 are the cross-thread value. Every other array
 * is copied unchanged.
 */
function concurrentMVarTransferable(mixed $value): mixed
{
    if ($value instanceof WeakRef) {
        if (! $value->immortal) {
            throw new \RuntimeException(
                'MVar cannot share a weak pointer whose key can be collected: '
                . 'weakness is per process, so the pointer would stop referring to the '
                . 'same lifetime',
            );
        }

        return concurrentMVarTransferable(['__mweak', $value->pair, $value->strongKey, $value->value]);
    }

    if ($value instanceof ListCell) {
        return new ListCell(
            concurrentMVarTransferable($value->head),
            concurrentMVarTransferable($value->tail),
        );
    }

    if (! \is_array($value)) {
        return $value;
    }

    if (($value[0] ?? null) === '__mvar'
        && concurrentIsParallelClass($value[1] ?? null, 'Sync')
        && concurrentIsParallelClass($value[2] ?? null, 'Channel')) {
        $name = 'moggi:mvar:' . \getmypid() . ':' . \bin2hex(\random_bytes(16));
        $relay = \parallel\Channel::make($name, 2);
        $relay->send($value[1]);
        $relay->send($value[2]);

        return new ConcurrentMVarRef($name, (string) ($value[3] ?? ''));
    }

    if (($value[0] ?? null) === '__se') {
        unset($value[4], $value[5]);
    }
    foreach ($value as $key => $item) {
        $value[$key] = concurrentMVarTransferable($item);
    }

    return $value;
}

/** Recover nested MVar handles wrapped by {@see concurrentMVarTransferable()}. */
function concurrentMVarRestore(mixed $value): mixed
{
    if ($value instanceof ConcurrentMVarRef) {
        $relay = \parallel\Channel::open($value->name);
        $state = $relay->recv();
        $cell = $relay->recv();
        $relay->close();
        if (! concurrentIsParallelClass($state, 'Sync')
            || ! concurrentIsParallelClass($cell, 'Channel')) {
            throw new \RuntimeException('MVar relay did not carry a valid MVar handle');
        }

        return ['__mvar', $state, $cell, $value->id];
    }
    if (\is_array($value) && ($value[0] ?? null) === '__mweak') {
        $pair = (bool) $value[1];
        $key = concurrentMVarRestore($value[2]);
        $stored = concurrentMVarRestore($value[3]);

        return platformMkWeak($key, $stored, null, $pair);
    }
    if ($value instanceof ListCell) {
        return new ListCell(
            concurrentMVarRestore($value->head),
            concurrentMVarRestore($value->tail),
        );
    }
    if (\is_array($value)) {
        foreach ($value as $key => $item) {
            $value[$key] = concurrentMVarRestore($item);
        }
    }

    return $value;
}

function concurrentMVarDecode(mixed $value): mixed
{
    if (! \is_string($value) || ! \str_starts_with($value, CONCURRENT_MVAR_SERIALIZED)) {
        return $value;
    }

    return concurrentMVarRestore(
        \unserialize(
            \substr($value, \strlen(CONCURRENT_MVAR_SERIALIZED)),
            ['max_depth' => 1_000_000],
        ),
    );
}

/**
 * Refuse to run the thread runtime on a PHP that cannot host it.
 *
 * `MVar`, `forkIO` and `STM` are built on `parallel\Sync`, `parallel\Channel`
 * and `parallel\Runtime`, which exist only in a ZTS PHP build with
 * ext-parallel loaded. Without the extension the first `new \parallel\Sync`
 * raises a bare "Class not found" fatal that names neither the extension nor
 * the build it needs; this guard turns that into one actionable error.
 */
function concurrentRequireParallel(): void
{
    if (\extension_loaded('parallel') && \class_exists(\parallel\Sync::class)) {
        return;
    }

    throw new \RuntimeException(
        'the PHP backend needs a ZTS PHP build with ext-parallel for MVar, forkIO and STM; '
        . 'this runtime is ' . (\PHP_ZTS ? 'ZTS' : 'NTS')
        . ' and has ' . (\extension_loaded('parallel')
            ? 'ext-parallel without parallel\\Sync'
            : 'no ext-parallel')
        . ' (the project dev shell provides PHP 8.6 ZTS with parallel 1.2.16)',
    );
}

/**
 * Build an MVar.
 *
 * The value lives in a one-slot {@see \parallel\Channel} and the full/empty
 * flag in a {@see \parallel\Sync}; the flag is the lock, and `wait()` releases it
 * while a thread sleeps, so a blocked writer never keeps a reader out. There is
 * no single-threaded fallback: if ext-parallel is absent,
 * {@see concurrentRequireParallel()} raises an actionable error.
 *
 * @return array{string, mixed, mixed, string}
 */
function concurrentMakeMVar(mixed $value, bool $full): array
{
    concurrentRequireParallel();
    $id = 'mvar:' . \getmypid() . ':' . \bin2hex(\random_bytes(16));
    $state = new \parallel\Sync($full);
    $cell = new \parallel\Channel(1);
    if ($full) {
        $cell->send(concurrentMVarEncode($value));
    }

    return ['__mvar', $state, $cell, $id];
}

/** @return array{string, mixed, mixed, string} */
function concurrentNewMVar(mixed $value): array
{
    return concurrentMakeMVar($value, true);
}

/** @return array{string, mixed, mixed, string} */
function concurrentNewEmptyMVar(): array
{
    return concurrentMakeMVar(null, false);
}

/** Whether two handles name the same MVar. */
function concurrentSameMVar(array $left, array $right): bool
{
    $id = $left[3] ?? null;

    return $id !== null && $id === ($right[3] ?? null);
}

function concurrentTakeMVar(array $mvar): mixed
{
    [, $state, $cell] = $mvar;
    $value = $state(static function () use ($state, $cell): mixed {
        while (! ((bool) $state->get())) {
            $state->wait();
        }
        $value = $cell->recv();
        $state->set(false);

        return $value;
    });
    $state->notify(true);

    return concurrentMVarDecode($value);
}

function concurrentPutMVar(array $mvar, mixed $value): void
{
    [, $state, $cell] = $mvar;
    $state(static function () use ($state, $cell, $value): void {
        while ((bool) $state->get()) {
            $state->wait();
        }
        $cell->send(concurrentMVarEncode($value));
        $state->set(true);
    });
    $state->notify(true);
}

function concurrentReadMVar(array $mvar): mixed
{
    [, $state, $cell] = $mvar;
    $value = $state(static function () use ($state, $cell): mixed {
        while (! ((bool) $state->get())) {
            $state->wait();
        }
        $value = concurrentMVarDecode($cell->recv());
        $cell->send(concurrentMVarEncode($value));

        return $value;
    });

    return $value;
}

/** @return array{'Nothing'}|array{0: 'Just', 1: mixed} */
function concurrentTryTakeMVar(array $mvar): array
{
    [, $state, $cell] = $mvar;
    $result = $state(static function () use ($state, $cell): array {
        if (! ((bool) $state->get())) {
            return ['Nothing'];
        }
        $value = $cell->recv();
        $state->set(false);

        return ['Just', $value];
    });
    if ($result[0] === 'Nothing') {
        return $result;
    }
    $state->notify(true);

    return ['Just', concurrentMVarDecode($result[1])];
}

function concurrentTryPutMVar(array $mvar, mixed $value): bool
{
    [, $state, $cell] = $mvar;
    $stored = $state(static function () use ($state, $cell, $value): bool {
        if ((bool) $state->get()) {
            return false;
        }
        $cell->send(concurrentMVarEncode($value));
        $state->set(true);

        return true;
    });
    if ($stored) {
        $state->notify(true);
    }

    return $stored;
}

/** @return array{'Nothing'}|array{0: 'Just', 1: mixed} */
function concurrentTryReadMVar(array $mvar): array
{
    [, $state, $cell] = $mvar;

    return $state(static function () use ($state, $cell): array {
        if (! ((bool) $state->get())) {
            return ['Nothing'];
        }
        $value = concurrentMVarDecode($cell->recv());
        $cell->send(concurrentMVarEncode($value));

        return ['Just', $value];
    });
}

function concurrentIsEmptyMVar(array $mvar): bool
{
    [, $state] = $mvar;

    return ! $state(
        static fn (): bool => (bool) $state->get(),
    );
}

/**
 * The runtime file of the program that is running, for a forked child's bootstrap.
 *
 * A forked thread receives the parent's closure through `parallel\Runtime::run`,
 * and ext-parallel transfers that argument before any of this program's code
 * runs in the child. A value of a class the child has not declared yet arrives
 * as `parallel\Runtime\Type\Unavailable`, and a list is a `ListCell` now, so a
 * captured list would reach the child as a placeholder. Declaring the runtime as
 * the child's bootstrap puts its classes there first; the child's own
 * `require` of the entry then finds the runtime already loaded.
 *
 * A phar or a native build answers the path inside the archive, which is not a
 * file the host can bootstrap; those fall back to a plain runtime.
 */
function concurrentRuntimeBootstrapFile(): ?string
{
    foreach (\get_included_files() as $file) {
        if (\basename($file) === '_runtime.php' && \is_file($file)) {
            return $file;
        }
    }

    return null;
}

/**
 * Start a host thread running the given IO action.
 *
 * The action value is a compiled `['__io', closure]`. ext-parallel copies a
 * closure into the new thread by value. The child loads the runtime as its
 * bootstrap and then `require`s the entry file, so the functions and classes the
 * closure calls, and the classes of whatever it captured, exist there. The guard
 * is a thread-local global, set before the include: `putenv` is process-wide and
 * would make the parent skip its own `main`.
 *
 * The runtime is kept in a global so it is not closed while its task runs; the
 * process ends without joining, which is the daemonic-thread rule `forkIO`
 * promises. A runtime whose task has finished is released by
 * `concurrentReapForks()`, because each one keeps a whole interpreter and the
 * loaded program alive.
 */
function concurrentFork(array $action): int
{
    concurrentRequireParallel();
    $entry = $GLOBALS['__moggiEntryFile'] ?? null;
    if (! \is_string($entry) || ! \is_file($entry)) {
        throw new \RuntimeException('forkIO cannot locate the compiled entry file to load in the child thread');
    }

    static $next = null;
    if ($next === null) {
        $next = (concurrentMyThreadId() + 1) * 1000000;
    }
    $id = $next++;

    static $shutdownRegistered = false;
    if (! $shutdownRegistered) {
        $shutdownRegistered = true;
        \register_shutdown_function(static function (): void {
            foreach ($GLOBALS['__moggiForkRuntimes'] ?? [] as $runtime) {
                try {
                    $runtime->kill();
                } catch (\Throwable) {
                }
            }
        });
    }

    concurrentReapForks();

    $bootstrap = concurrentRuntimeBootstrapFile();
    $runtime = $bootstrap === null ? new \parallel\Runtime() : new \parallel\Runtime($bootstrap);
    $GLOBALS['__moggiForkRuntimes'][$id] = $runtime;
    $runtime->run(static function (array $action, string $entry, int $id): void {
        $GLOBALS['__moggiForkChild'] = true;
        $GLOBALS['__moggiThreadId'] = $id;

        try {
            require $entry;
            ($action[1])();
        } catch (\Throwable $error) {
            \file_put_contents('php://stderr', formatExceptionReport($error));
        } finally {
            concurrentForkFinished($id);
        }
    }, [$action, $entry, $id]);

    return $id;
}

/**
 * Record that a forked thread's action has finished.
 *
 * Written last, after any uncaught report, so the runtime is only reaped once
 * its task has nothing left to run.
 */
function concurrentForkFinished(int $threadId): void
{
    $file = concurrentThreadRegistryDir() . '/' . $threadId . '.done';
    @\file_put_contents($file, '1', \LOCK_EX);
}

/**
 * Release the interpreters of forked threads that have finished.
 *
 * Each fork owns a `parallel\Runtime`, and a runtime keeps a PHP interpreter
 * with the whole loaded program -- tens of megabytes for a compiled program.
 * Holding a finished thread's runtime until the process exits makes a program
 * that forks many short-lived threads cost memory in proportion to the number
 * of forks rather than the number of threads alive at once, so the next fork
 * kills the runtimes whose marker says their task is done. The thread's gate
 * binding and marker go with it: a killThread that arrives later finds no gate
 * and is the best-effort no-op it already is for a thread that has exited.
 */
function concurrentReapForks(): void
{
    $dir = concurrentThreadRegistryDir();
    $markers = \glob($dir . '/*.done');
    if ($markers === false) {
        return;
    }

    foreach ($markers as $marker) {
        $id = (int) \substr(\basename($marker), 0, -5);
        $runtime = $GLOBALS['__moggiForkRuntimes'][$id] ?? null;
        if ($runtime === null) {
            continue;
        }
        try {
            $runtime->kill();
        } catch (\Throwable) {
        }
        unset($GLOBALS['__moggiForkRuntimes'][$id]);
        @\unlink($marker);
        @\unlink($dir . '/' . $id);
    }
}

function concurrentThreadDelay(int $microseconds): void
{
    $remaining = $microseconds;
    while ($remaining > 0) {
        $slice = \min($remaining, 1000);
        \usleep($slice);
        $remaining -= $slice;
    }
}

function concurrentYield(): void
{
    \usleep(0);
}

/**
 * Directory holding the per-thread retry gates. MVars cannot live in shared
 * memory across parallel runtimes, so each binding writes the (encoded) gate
 * to a pid- and thread-keyed file that any thread can read.
 */
function concurrentThreadRegistryDir(): string
{
    $dir = \sys_get_temp_dir() . '/moggi-thread-registry-' . \getmypid();
    if (! \is_dir($dir)) {
        @\mkdir($dir, 0700, true);
    }

    return $dir;
}

/** Bind the current thread to a retry gate so foreign threads can cancel it. */
function concurrentThreadBind(mixed $gate): void
{
    $file = concurrentThreadRegistryDir() . '/' . concurrentMyThreadId();
    $encoded = concurrentMVarEncode($gate);
    \file_put_contents($file, \is_string($encoded) ? $encoded : \serialize($encoded), \LOCK_EX);
}

/** Signal a foreign thread's retry gate, if it is bound. */
function concurrentThreadSignal(int $threadId, mixed $value): void
{
    $file = concurrentThreadRegistryDir() . '/' . $threadId;
    if (! \is_file($file)) {
        return;
    }
    $raw = \file_get_contents($file);
    if ($raw === false) {
        return;
    }
    if (! \str_starts_with($raw, CONCURRENT_MVAR_SERIALIZED)) {
        try {
            $raw = \unserialize($raw);
        } catch (\Throwable) {
            return;
        }
    }
    try {
        $gate = concurrentMVarDecode($raw);
    } catch (\Throwable) {
        return;
    }
    if (! \is_array($gate)) {
        return;
    }
    try {
        concurrentTryPutMVar($gate, $value);
    } catch (\Throwable) {
    }
}

/**
 * Enter a transaction, answering the nesting depth after this call.
 *
 * The depth is thread-local state, not a lock: a transaction runs with no lock
 * held at all, so entering one never blocks and a thread that dies between
 * entering and leaving cannot wedge any other thread. `atomically` reports
 * depth 2 as a nested transaction, which is reachable only from an unsafely
 * performed action.
 */
function stmEnter(): int
{
    $depth = (int) ($GLOBALS['__moggiStmDepth'] ?? 0);
    $GLOBALS['__moggiStmDepth'] = $depth + 1;

    return $depth + 1;
}

/** Leave a transaction, restoring the nesting depth of the caller outside it. */
function stmLeave(): void
{
    $depth = (int) ($GLOBALS['__moggiStmDepth'] ?? 0);
    if ($depth <= 0) {
        throw new \RuntimeException('stmLeave called outside an STM transaction');
    }
    $GLOBALS['__moggiStmDepth'] = $depth - 1;
}

/**
 * Take the process-wide STM commit lock.
 *
 * Only the commit phase — validating the read set and applying the write set —
 * runs under this lock. It is a channel opened by name: `ext-parallel` threads
 * share no ordinary PHP state (a forked thread re-`require`s the entry file and
 * gets its own globals), so a channel named for the process is the one thing
 * every thread can reach. The first caller makes it and puts the permit in;
 * anyone else opens it.
 */
function stmLock(): void
{
    stmChannel()->recv();
}

/** Release the STM commit lock. */
function stmUnlock(): void
{
    stmChannel()->send(true);
}

/** The process-wide STM commit mutex: a named channel holding one permit. */
function stmChannel(): \parallel\Channel
{
    concurrentRequireParallel();
    static $channel = null;
    if ($channel !== null) {
        return $channel;
    }

    $name = 'moggi:stm:' . \getmypid();
    try {
        $channel = \parallel\Channel::open($name);
    } catch (\Throwable) {
        try {
            $channel = \parallel\Channel::make($name, 1);
            $channel->send(true);
        } catch (\Throwable) {
            $channel = \parallel\Channel::open($name);
        }
    }

    return $channel;
}

/**
 * ST actions are re-executable descriptions: `['__st', thunk]`, the same
 * shape as IO's `['__io', thunk]` under a distinct tag so the two media
 * never mix. Building a description is pure; running it (`stRun`) performs
 * the allocation and cell effects in bind order. Sharing a description
 * shares no state — each run allocates anew — which is why the optimizer
 * may share and drop descriptions like any other pure value.
 *
 * @return array{string, \Closure}
 */
function stPure(mixed $x): array
{
    return ['__st', static function () use ($x): mixed {
        return $x;
    }];
}

/** @param array{string, \Closure}|mixed $m @param callable|array $k @return array{string, \Closure} */
function stBind(mixed $m, callable|array $k): array
{
    return ['__st', static function () use ($m, $k): mixed {
        return stRun(__apply($k, stRun($m)));
    }];
}

function stRun(mixed $m): mixed
{
    return \is_array($m) && ($m[0] ?? null) === '__st' ? ($m[1])() : $m;
}

/** An `ST RealWorld` description run as `IO`: the same thunk under IO's tag. */
function stToIO(mixed $m): array
{
    $thunk = \is_array($m) && ($m[0] ?? null) === '__st' ? $m[1] : static function () use ($m): mixed {
        return $m;
    };

    return ['__io', $thunk];
}

/** @return array{string, \Closure} */
function stNewRef(mixed $x): array
{
    return ['__st', static function () use ($x): mixed {
        return new StRef($x);
    }];
}

/** @return array{string, \Closure} */
function stReadRef(StRef $r): array
{
    return ['__st', static function () use ($r): mixed {
        return $r->v;
    }];
}

/** @return array{string, \Closure} */
function stWriteRef(StRef $r, mixed $x): array
{
    return ['__st', static function () use ($r, $x): mixed {
        $r->v = $x;

        return null;
    }];
}

/**
 * Marker for an array slot that has never been written. A single shared
 * instance initializes fresh arrays; reads detect it and raise an error
 * rather than exposing the marker as a value.
 */
final class ArrHole
{
    private static ?ArrHole $hole = null;

    public static function hole(): ArrHole
    {
        return self::$hole ??= new ArrHole();
    }
}

/** An immutable boxed array: bounds, element count, and the slots. */
final class ArrArray
{
    public function __construct(
        public readonly array $bounds,
        public readonly int $n,
        public \SplFixedArray $elems,
    ) {
    }
}

/** A mutable boxed array living in one state thread. */
final class ArrSTArray
{
    public function __construct(
        public readonly array $bounds,
        public readonly int $n,
        public \SplFixedArray $elems,
    ) {
    }
}

/** A mutable boxed array living in `IO`. */
final class ArrIOArray
{
    public function __construct(
        public readonly array $bounds,
        public readonly int $n,
        public \SplFixedArray $elems,
    ) {
    }
}

function arrayError(string $message): never
{
    throwErrorCall($message);
}

/** @param array{string, mixed, mixed} $bounds */
function arraySlots(array $bounds, int $n): \SplFixedArray
{
    if ($n < 0) {
        arrayError('array: negative size ' . $n);
    }

    $elems = new \SplFixedArray($n);
    $hole = ArrHole::hole();
    for ($i = 0; $i < $n; ++$i) {
        $elems[$i] = $hole;
    }

    return $elems;
}

/** @param array{string, mixed, mixed} $bounds */
function arrayNew(array $bounds, int $n): ArrArray
{
    return new ArrArray($bounds, $n, arraySlots($bounds, $n));
}

function arraySize(ArrArray $a): int
{
    return $a->n;
}

/** @return array{string, mixed, mixed} */
function arrayBounds(ArrArray $a): array
{
    return $a->bounds;
}

function arrayCheckOffset(int $n, int $off, string $op): void
{
    if ($off < 0 || $off >= $n) {
        arrayError('array ' . $op . ': offset ' . $off . ' out of range for size ' . $n);
    }
}

function arrayReadSlot(\SplFixedArray $elems, int $off, string $op): mixed
{
    $x = $elems[$off];
    if ($x instanceof ArrHole) {
        arrayError('array ' . $op . ': undefined element at offset ' . $off);
    }

    return $x;
}

function arrayRead(ArrArray $a, int $off): mixed
{
    arrayCheckOffset($a->n, $off, 'read');

    return arrayReadSlot($a->elems, $off, 'read');
}

/** @param array{string, mixed, mixed} $bounds @return array{string, \Closure} */
function stNewArray(array $bounds, int $n): array
{
    return ['__st', static function () use ($bounds, $n): mixed {
        return new ArrSTArray($bounds, $n, arraySlots($bounds, $n));
    }];
}

/** @return array{string, \Closure} */
function stReadArray(ArrSTArray $a, int $off): array
{
    return ['__st', static function () use ($a, $off): mixed {
        arrayCheckOffset($a->n, $off, 'read');

        return arrayReadSlot($a->elems, $off, 'read');
    }];
}

/** @return array{string, \Closure} */
function stWriteArray(ArrSTArray $a, int $off, mixed $x): array
{
    return ['__st', static function () use ($a, $off, $x): mixed {
        arrayCheckOffset($a->n, $off, 'write');
        $a->elems[$off] = $x;

        return null;
    }];
}

function stSizeArray(ArrSTArray $a): int
{
    return $a->n;
}

/** @return array{string, mixed, mixed} */
function stBoundsArray(ArrSTArray $a): array
{
    return $a->bounds;
}

/**
 * @return array{string, \Closure}
 *
 * With `$copy` the slots are duplicated and the immutable array is
 * independent; without it the slots are shared, so the caller must not touch
 * the mutable array afterwards (that sharing is what makes `runSTArray`
 * allocation-free).
 */
function stFreezeArray(ArrSTArray $a, bool $copy): array
{
    return ['__st', static function () use ($a, $copy): mixed {
        return new ArrArray($a->bounds, $a->n, $copy ? clone $a->elems : $a->elems);
    }];
}

/** @return array{string, \Closure} */
function stThawArray(ArrArray $a, bool $copy): array
{
    return ['__st', static function () use ($a, $copy): mixed {
        return new ArrSTArray($a->bounds, $a->n, $copy ? clone $a->elems : $a->elems);
    }];
}

/** The program's arguments after its name, as a list. */
function platformArgv(): mixed
{
    global $argv;
    $values = $argv ?? $GLOBALS['argv'] ?? [];

    return listFromArray(\array_values(\array_slice($values, 1)));
}

/**
 * The program's argv with the program name first.
 *
 * `$argv` holds the script path at index 0 and the arguments after it. The
 * host path is reduced to its bare name, because that is what the program is
 * called; a value this program installed with `platformSetProgArgv()` is
 * answered exactly as given, so `withProgName` can choose a name of its own.
 */
function platformProgArgv(): mixed
{
    if (\array_key_exists('__moggiProgArgv', $GLOBALS)) {
        return $GLOBALS['__moggiProgArgv'];
    }

    global $argv;
    $values = \array_values($argv ?? []);
    if ($values !== []) {
        $values[0] = \basename($values[0]);
    }

    return listFromArray($values);
}

/** Replace argv; the action answers Unit. */
function platformSetProgArgv(mixed $argv): mixed
{
    $GLOBALS['__moggiProgArgv'] = $argv;

    return null;
}

/** The host environment as `NAME=value` entries, one string per variable. */
function platformEnvEntries(): mixed
{
    $entries = \getenv();
    if (! \is_array($entries)) {
        return null;
    }

    $out = [];
    foreach ($entries as $name => $value) {
        $out[] = $name . '=' . $value;
    }

    return listFromArray($out);
}

/**
 * The changes this program made, newest first.
 *
 * An entry is `NAME=value` for a set variable, and a bare `NAME` for one that
 * was unset, so a set-to-empty is told apart from an absence.
 *
 * @return mixed the entries as a list, or nil when there are none
 */
function platformEnvOverrides(): mixed
{
    return $GLOBALS['__moggiEnvOverrides'] ?? null;
}

/** Set a variable, the empty value included; the action answers Unit. */
function platformSetenv(string $name, string $value): mixed
{
    platformPushEnvOverride($name . '=' . $value);

    return null;
}

/** Remove a variable from what this program reads; the action answers Unit. */
function platformUnsetenv(string $name): mixed
{
    platformPushEnvOverride($name);

    return null;
}

function platformPushEnvOverride(string $entry): void
{
    $GLOBALS['__moggiEnvOverrides'] = new ListCell($entry, $GLOBALS['__moggiEnvOverrides'] ?? null);
}

/** The path of the script the host started, resolved against the working directory. */
function platformExecutablePath(): string
{
    $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
    if ($script === '') {
        $script = $_SERVER['argv'][0] ?? '';
    }

    $real = $script === '' ? false : \realpath($script);

    return $real === false ? $script : $real;
}

/**
 * One weak pointer: the key is held weakly (when it is an object), the value and
 * finalizer strongly. `self` means the value is the key itself and is therefore
 * not stored twice; `pair` means dereferencing rebuilds the `(key, value)` pair.
 * `immortal` marks keys PHP cannot make weak (scalars and arrays), which behave
 * as if they are never collected.
 */
final class WeakRef
{
    public ?\WeakReference $key = null;

    public mixed $value = null;

    public mixed $finalizer = null;

    public bool $immortal = false;

    public bool $self = false;

    public bool $pair = false;

    public bool $finalized = false;

    public mixed $strongKey = null;

    public ?WeakRef $next = null;
}

/** Request a collection; the action answers Unit. */
function platformPerformGC(): mixed
{
    \gc_collect_cycles();

    return null;
}

/** Request a full collection; the action answers Unit. */
function platformPerformMajorGC(): mixed
{
    \gc_collect_cycles();

    return null;
}

/** A fresh stable name. Two names are equal exactly when they are the same name. */
function platformMakeStableName(mixed $x): object
{
    $counter = ($GLOBALS['__moggiStableCounter'] ?? 0) + 1;
    $GLOBALS['__moggiStableCounter'] = $counter;

    return new class ($counter) {
        public function __construct(public int $id)
        {
        }
    };
}

function platformHashStableName(object $name): int
{
    return $name->id;
}

function platformEqStableName(object $left, object $right): bool
{
    return $left === $right;
}

/** Build a weak pointer; `$pair` selects the key/value pair dereference. */
function platformMkWeak(mixed $key, mixed $value, mixed $finalizer, bool $pair): WeakRef
{
    $weak = new WeakRef();
    $weak->pair = $pair;
    $weak->finalizer = $finalizer;
    if (\is_object($key)) {
        $weak->key = \WeakReference::create($key);
        $weak->self = ! $pair && $value === $key;
        if (! $weak->self) {
            $weak->value = $value;
        }
    } else {
        $weak->immortal = true;
        $weak->strongKey = $key;
        $weak->value = $value;
    }
    $weak->next = $GLOBALS['__moggiWeakHead'] ?? null;
    $GLOBALS['__moggiWeakHead'] = $weak;

    return $weak;
}

/** Dereference a weak pointer, running any finalizers whose key has died. */
function platformDeRefWeak(WeakRef $weak): array
{
    platformRunWeakFinalizers();
    if ($weak->finalized) {
        return ['Nothing'];
    }
    if ($weak->immortal) {
        return $weak->pair
            ? ['Just', [$weak->strongKey, $weak->value]]
            : ['Just', $weak->value];
    }

    $key = $weak->key?->get();
    if ($key === null) {
        return ['Nothing'];
    }
    if ($weak->pair) {
        return ['Just', [$key, $weak->value]];
    }

    return ['Just', $weak->self ? $key : $weak->value];
}

/** Finalize now, whether or not the key is still alive; the action answers Unit. */
function platformFinalizeWeak(WeakRef $weak): mixed
{
    platformRunWeakFinalizers();
    platformRunWeakFinalizer($weak);

    return null;
}

/** Run the finalizers of dead keys once. */
function platformRunWeakFinalizers(): void
{
    if (($GLOBALS['__moggiWeakFinalizersRunning'] ?? false) === true) {
        return;
    }
    $GLOBALS['__moggiWeakFinalizersRunning'] = true;
    try {
        $weak = $GLOBALS['__moggiWeakHead'] ?? null;
        while ($weak !== null) {
            $next = $weak->next;
            if (! $weak->finalized && ! $weak->immortal && $weak->key?->get() === null) {
                platformRunWeakFinalizer($weak);
            }
            $weak = $next;
        }
    } finally {
        $GLOBALS['__moggiWeakFinalizersRunning'] = false;
    }
}

function platformRunWeakFinalizer(WeakRef $weak): void
{
    if ($weak->finalized) {
        return;
    }
    $weak->finalized = true;
    $action = $weak->finalizer;
    $weak->finalizer = null;
    $weak->value = null;
    if (\is_array($action) && ($action[0] ?? null) === '__io') {
        ($action[1])();
    }
}

/** A cell holding the value; allocated when the `IO` action runs. */
function ioNewRef(mixed $x): IORef
{
    return new IORef($x);
}

/** The cell's current value. */
function ioReadRef(IORef $r): mixed
{
    return $r->v;
}

/** Replace the cell's value; the action answers Unit. */
function ioWriteRef(IORef $r, mixed $x): mixed
{
    $r->v = $x;

    return null;
}

/** @param array{string, mixed, mixed} $bounds */
function ioNewArray(array $bounds, int $n): ArrIOArray
{
    return new ArrIOArray($bounds, $n, arraySlots($bounds, $n));
}

function ioReadArray(ArrIOArray $a, int $off): mixed
{
    arrayCheckOffset($a->n, $off, 'read');

    return arrayReadSlot($a->elems, $off, 'read');
}

function ioWriteArray(ArrIOArray $a, int $off, mixed $x): mixed
{
    arrayCheckOffset($a->n, $off, 'write');
    $a->elems[$off] = $x;

    return null;
}

function ioSizeArray(ArrIOArray $a): int
{
    return $a->n;
}

/** @return array{string, mixed, mixed} */
function ioBoundsArray(ArrIOArray $a): array
{
    return $a->bounds;
}

function ioFreezeArray(ArrIOArray $a, bool $copy): ArrArray
{
    return new ArrArray($a->bounds, $a->n, $copy ? clone $a->elems : $a->elems);
}

function ioThawArray(ArrArray $a, bool $copy): ArrIOArray
{
    return new ArrIOArray($a->bounds, $a->n, $copy ? clone $a->elems : $a->elems);
}

/**
 * Box a native PHP value as a Moggi Platform.PHP.PHPValue tagged ADT.
 * List arrays become PhpArray; string-keyed arrays / stdClass become PhpObject.
 *
 * Only structurally reifiable values are accepted. Opaque class instances
 * must use a concrete foreign php type — they are not silently PhpNull/PhpObject.
 *
 * @return array<int|string, mixed>
 */
function phpValueBox(mixed $value): array
{
    return match (true) {
        $value === null => ['PhpNull'],
        \is_bool($value) => ['PhpBool', $value],
        \is_int($value) => ['PhpInt', $value],
        \is_float($value) => ['PhpDouble', $value],
        \is_string($value) => ['PhpString', $value],
        \is_array($value) => \array_is_list($value)
            ? ['PhpArray', \array_map(phpValueBox(...), $value)]
            : ['PhpObject', phpMapEntries($value)],
        $value instanceof \stdClass => ['PhpObject', phpMapEntries((array) $value)],
        \is_resource($value) => ['PhpResource', ['MkResource', $value]],
        default => throw new \RuntimeException(
            'phpValueBox: cannot reify opaque host value of type `'
            . (\is_object($value) ? $value::class : \get_debug_type($value))
            . '` as PHPValue; declare a concrete foreign php type instead',
        ),
    };
}

/**
 * `MapEntry key value` for every member of a string-keyed array or object.
 *
 * @param array<int|string, mixed> $entries
 * @return list<array{0: 'MapEntry', 1: string, 2: array<int|string, mixed>}>
 */
function phpMapEntries(array $entries): array
{
    $out = [];
    foreach ($entries as $key => $item) {
        $out[] = ['MapEntry', (string) $key, phpValueBox($item)];
    }

    return $out;
}

/* ---------------------------------------------------------------------------
   Exception runtime
   (SomeException# = ['__se', stableTag, payload, display, origin, context, show, type, contextDisplay, backtraceDesired])
   --------------------------------------------------------------------------- */

/** Stable exception type tags (must match Control.Exception / Moggi.IO.Exception). */
const EX_TAG_ERROR_CALL = 'ErrorCall';
const EX_TAG_IO_EXCEPTION = 'IOException';
const EX_TAG_HOST = 'HostException';

/**
 * Compact throw-site stamp (no absolute paths; map resolves siteId when present).
 *
 * @return array{siteId: int, symbolId: string, displayPath: string, line: int, col: int}
 */
function throwSite(int $siteId, string $symbolId, string $displayPath, int $line, int $col): array
{
    return [
        'siteId' => $siteId,
        'symbolId' => $symbolId,
        'displayPath' => $displayPath,
        'line' => $line,
        'col' => $col,
    ];
}

/**
 * Carry the wrapper a caught payload came from, so a rethrow recovers the site
 * the exception was originally thrown at instead of the rethrow site.
 */
function exceptionAttachWrapper(array $se, MoggiException $e): array
{
    $se[4] = $e;

    return $se;
}

/**
 * The exception context in slot five. Slot four is the rethrow origin, so the
 * context gets its own slot and a plain 4-slot wrapper reports `Nothing`.
 *
 * @return array{'Nothing'}|array{0: 'Just', 1: mixed}
 */
function exceptionContext(mixed $se): array
{
    if (\is_array($se)
        && ($se[0] ?? null) === '__se'
        && \array_key_exists(5, $se)
        && $se[5] !== null) {
        return ['Just', $se[5]];
    }

    return ['Nothing'];
}

/**
 * Attach a context and its already-rendered display, preserving the payload,
 * display and origin. The display is produced only at annotation time.
 */
function exceptionAddContext(mixed $ctx, string $display, array $se): array
{
    $se[5] = $ctx;
    $se[8] = $display;

    return $se;
}

/** Drop the context, as `toException (SomeException e)` does in base. */
function exceptionClearContext(mixed $se): mixed
{
    if (\is_array($se) && ($se[0] ?? null) === '__se') {
        unset($se[5], $se[8]);
    }

    return $se;
}

/** True when context text already carries a rendered backtrace. */
function exceptionContextHasBacktrace(string $context): bool
{
    return \str_contains($context, 'HasCallStack backtrace:')
        || \str_contains($context, 'Native stack backtrace:');
}

/** The pre-rendered context text, or the empty string. */
function exceptionContextDisplay(mixed $se): string
{
    if (\is_array($se) && ($se[0] ?? null) === '__se') {
        $stored = $se[8] ?? null;
        if (\is_string($stored)) {
            return $stored;
        }
    }

    return '';
}

/**
 * The map of the module a generated function belongs to. Every compiled module
 * carries its own map as `__MOGGI_MAP`, so a report reads it out of the loaded
 * module — no sidecar file, no lookup of generated paths, and nothing at all
 * until a frame in that module is reported.
 */
function moduleMap(string $function): ?array
{
    static $maps = [];
    if ($function === '') {
        return null;
    }
    $slash = \strrpos($function, '\\');
    $namespace = $slash === false ? '' : \substr($function, 0, $slash);
    if (\array_key_exists($namespace, $maps)) {
        return $maps[$namespace];
    }
    $const = $namespace === '' ? '__MOGGI_MAP' : $namespace . '\\__MOGGI_MAP';
    $map = null;
    if (\defined($const)) {
        $value = \constant($const);
        if (\is_array($value) && \is_array($value[0] ?? null) && \is_array($value[1] ?? null)) {
            $map = [
                'rows' => $value[0],
                'functions' => $value[1],
                'entries' => \is_array($value[2] ?? null) ? \array_fill_keys($value[2], true) : [],
                'workers' => \is_array($value[3] ?? null) ? \array_fill_keys($value[3], true) : [],
                'sites' => \is_array($value[4] ?? null) ? $value[4] : null,
                'symbols' => \is_array($value[5] ?? null) ? $value[5] : null,
                'paths' => \is_array($value[6] ?? null) ? $value[6] : null,
            ];
        }
    }

    return $maps[$namespace] = $map;
}

/**
 * @param array{siteId?: int, symbolId?: string, displayPath?: string, line?: int, col?: int, module?: string, function?: string, file?: string} $site
 * @return array{symbolId: string, displayPath: string, line: int, col: int}
 */
function resolveThrowSite(array $site): array
{
    return [
        'symbolId' => (string) ($site['symbolId'] ?? ''),
        'displayPath' => displaySourcePath((string) ($site['displayPath'] ?? '')),
        'line' => (int) ($site['line'] ?? 0),
        'col' => (int) ($site['col'] ?? 0),
    ];
}

final class MoggiException extends \RuntimeException
{
    /**
     * @param array{0: '__se', 1: string, 2: mixed} $someException
     * @param ?array{siteId?: int, symbolId?: string, displayPath?: string, line?: int, col?: int} $throwSite
     */
    public function __construct(
        public array $someException,
        ?\Throwable $previous = null,
        public ?array $throwSite = null,
    ) {
        $tag = $someException[1] ?? 'SomeException';
        $payload = $someException[2] ?? null;
        $stored = $someException[3] ?? null;
        $msg = \is_string($stored) ? $stored : exceptionDisplayMessage($tag, $payload);
        $cause = ($previous instanceof MoggiException) ? null : $previous;
        parent::__construct($msg, 0, $cause);
    }
}

/**
 * Build a SomeException#: tag, payload, the display text, and the `show` and
 * type spellings rendered where the value still had its `Exception`
 * dictionary.
 *
 * The rendered strings travel with the exception because the runtime has no
 * dictionaries of its own: a rethrow or an uncaught report can print them
 * verbatim instead of reconstructing them from the payload's shape. Payloads
 * the runtime builds itself (host throwables, IO failures) pass their message
 * and their runtime type name instead.
 */
function exceptionWrap(
    string $tag,
    string $display,
    string $show,
    string $typeDisplay,
    mixed $payload,
    mixed $backtraceDesired = true,
): array {
    return ['__se', $tag, $payload, $display, null, null, $show, $typeDisplay, null, $backtraceDesired];
}

/** Whether the wrapped exception wants a backtrace. */
function exceptionBacktraceDesired(mixed $se): bool
{
    if (\is_array($se) && ($se[0] ?? null) === '__se') {
        $value = $se[9] ?? null;
        if (\is_bool($value)) {
            return $value;
        }
    }

    return true;
}

/** @return array{'Nothing'}|array{0: 'Just', 1: mixed} */
function exceptionUnwrap(string $tag, mixed $se): array
{
    if (\is_array($se) && ($se[0] ?? null) === '__se' && ($se[1] ?? null) === $tag) {
        return ['Just', $se[2]];
    }

    return ['Nothing'];
}

/**
 * @param ?array{siteId?: int, symbolId?: string, displayPath?: string, line?: int, col?: int} $throwSite
 */
/**
 * The host call chain, serialized for `Moggi.Stack.callStack`.
 *
 * One frame per line, six tab-separated fields: package, module, function,
 * file, line, column. A field the host cannot supply is written `-`, which the
 * call-stack reader maps back to the empty string, so every kept frame can be
 * turned into a `SrcLoc`. The runtime's own frames are skipped.
 */
function callStack(): string
{
    $frames = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 256);
    $out = "-\t-\t-\t-\t0\t0\n";
    $prevKey = null;
    $count = \count($frames);
    for ($i = 0; $i < $count; ++$i) {
        $frame = $frames[$i];
        $file = (string) ($frame['file'] ?? '');
        if ($file === '' || isMoggiRuntimeFile($file)) {
            continue;
        }
        $line = (int) ($frame['line'] ?? 0);
        if ($line <= 0) {
            continue;
        }
        $executing = (string) ($frames[$i + 1]['function'] ?? '');
        $mapFunction = callStackOwnerFunction($executing);
        if (isGeneratedEntryFrame($mapFunction)) {
            continue;
        }
        $resolved = lookupGeneratedFrame($line, $mapFunction)
            ?? lookupGeneratedFunction($mapFunction);
        if ($resolved === null || isCallStackLibraryPath($resolved['displayPath'])) {
            continue;
        }
        $key = frameKey($resolved);
        if ($key === $prevKey) {
            continue;
        }
        $prevKey = $key;
        $out .= "-\t-\t" . $resolved['symbolId'] . "\t" . $resolved['displayPath']
            . "\t" . $resolved['line'] . "\t" . $resolved['col'] . "\n";
    }

    return $out;
}

/** The named function a closure frame was lifted from, or the name itself. */
function callStackOwnerFunction(string $function): string
{
    if ($function !== '' && \preg_match('/:([A-Za-z_][A-Za-z0-9_\\\\]*)\(\)/', $function, $m) === 1) {
        return $m[1];
    }

    return $function;
}

/**
 * Whether a display path is compiler/library source rather than test or user code.
 *
 * `HasCallStack` lists call sites in the code that uses an API; frames inside the
 * standard libraries and vendors are scaffolding, matching what GHC's implicit
 * call stacks omit. Test trees and project `lib/` remain visible.
 */
function isCallStackLibraryPath(string $path): bool
{
    return \preg_match('#^libraries/[^/]+/(?:src|vendor)/#', $path) === 1;
}

function throwErrorCall(string $message, ?array $throwSite = null): never
{
    throw new MoggiException(
        exceptionWrap(
            EX_TAG_ERROR_CALL,
            $message,
            $message,
            'base:Moggi.Exception.Type.ErrorCall',
            ['ErrorCall', $message],
        ),
        null,
        $throwSite,
    );
}

/**
 * @param ?array{siteId?: int, symbolId?: string, displayPath?: string, line?: int, col?: int} $throwSite
 */
function throwSomeException(mixed $se, ?array $throwSite = null): never
{
    if ($se instanceof MoggiException) {
        throw $se;
    }

    if (\is_array($se) && ($se[0] ?? null) === '__se') {
        $origin = $se[4] ?? null;
        if ($origin instanceof MoggiException) {
            $origin->someException = $se;
            throw $origin;
        }

        throw new MoggiException($se, null, $throwSite);
    }

    throw new MoggiException(
        hostExceptionPayload('php', 'unknown', (string) $se),
        null,
        $throwSite,
    );
}

/** Rethrow preserving MoggiException; normalize other host throwables first. */
function rethrowNormalized(\Throwable $e): never
{
    if ($e instanceof MoggiException) {
        throw $e;
    }

    throw new MoggiException(normalizeHostException($e), $e, null);
}

/**
 * Format a user-facing Moggi exception report (stderr / REPL).
 *
 * Two sections, never blended:
 *   - the Mogg trace: locations translated through the artifact map, each
 *     naming the function executing and the statement in it that made the call;
 *   - the native cause: the host throwable's own stack, in host terms.
 *
 * Nothing is fabricated and nothing is hidden: a frame we cannot translate is
 * still printed, in host terms. Must never throw.
 */
function formatExceptionReport(\Throwable $e): string
{
    try {
        if (! ($e instanceof MoggiException)) {
            $wrapped = new MoggiException(normalizeHostException($e), $e, null);

            return formatExceptionReport($wrapped);
        }

        $tag = (string) ($e->someException[1] ?? 'SomeException');
        $out = 'moggi: ' . formatExceptionInfo($e->someException) . "\n";

        $cause = $e->getPrevious();
        $hasHostSection = $cause !== null && ! ($cause instanceof MoggiException);

        $shown = [];
        $frames = [];
        $throwKey = null;
        $suppressFrames = exceptionContextHasBacktrace(exceptionContextDisplay($e->someException));
        $noStack = $tag === EX_TAG_ERROR_CALL && $e->throwSite === null;
        if ($e->throwSite !== null && ! $suppressFrames) {
            $loc = resolveThrowSite($e->throwSite);
            $frames[] = $loc;
            $throwKey = frameKey($loc);
            $shown[$throwKey] = true;
        }

        if (! $noStack && ! $suppressFrames) {
            foreach (moggCallerFrames($e, ! $hasHostSection) as $frame) {
                $key = frameKey($frame);
                if ($throwKey !== null && $key === $throwKey) {
                    continue;
                }
                $frames[] = $frame;
                $shown[$key] = true;
            }
        }

        if ($tag === EX_TAG_ERROR_CALL && ! $noStack && ! $suppressFrames) {
            $out .= "\nCallStack (from HasCallStack):\n";
        }

        $out .= formatMoggFrames($frames);

        if ($hasHostSection) {
            $out .= 'caused by: ' . $cause::class . ': ' . $cause->getMessage() . "\n";
            $out .= hostCauseFrames($cause, $shown);
        }

        return $out;
    } catch (\Throwable) {
        return "moggi: error: failed to format exception report\n";
    }
}

/** Frames rendered per section before the tail is elided. */
const MOGGI_TRACE_FRAME_LIMIT = 50;

/**
 * Render a frame list, eliding the tail past the limit.
 *
 * @param list<array{symbolId: string, displayPath: string, line: int, col: int}> $frames
 */
function formatMoggFrames(array $frames): string
{
    $out = '';
    foreach (\array_slice($frames, 0, MOGGI_TRACE_FRAME_LIMIT) as $frame) {
        $out .= formatStackFrame($frame['symbolId'], $frame['displayPath'], $frame['line'], $frame['col']);
    }
    $elided = \count($frames) - MOGGI_TRACE_FRAME_LIMIT;
    if ($elided > 0) {
        $out .= "  ... {$elided} more\n";
    }

    return $out;
}

/** The body of an uncaught report: type, display text and optional context. */
function formatExceptionInfo(array $se): string
{
    $out = 'Uncaught exception ' . exceptionType($se) . ":\n\n" . exceptionDisplay($se);
    $context = exceptionContextDisplay($se);
    if ($context !== '') {
        $out .= "\n\n" . $context;
    }

    return $out;
}

/** @param array{symbolId: string, displayPath: string, line: int, col: int} $loc */
function frameKey(array $loc): string
{
    return $loc['symbolId'] . '@' . $loc['displayPath'] . ':' . $loc['line'] . ':' . $loc['col'];
}

function formatStackFrame(string $symbolId, string $displayPath, int $line, int $col): string
{
    $file = displaySourcePath($displayPath);
    if ($file !== '' && $line > 0) {
        $name = $symbolId !== '' ? $symbolId : '<unknown>';

        return "  at {$name} ({$file}:{$line}:{$col})\n";
    }
    if ($symbolId !== '') {
        return "  at {$symbolId}\n";
    }

    return '';
}

/**
 * The Mogg call trace: host frames translated through the artifact map.
 *
 * PHP's `getTrace()` entry N describes the call to `[N]['function']` made at
 * `[N]['file']:[N]['line']`. A trace frame names the function executing and the
 * statement in it that made the call, so the locations shift one entry up.
 *
 * Frames belonging to the Moggi runtime itself are suppressed here (they are
 * the same constant noise on every report); they still appear in the native
 * cause section, which is raw.
 *
 * @return list<array{symbolId: string, displayPath: string, line: int, col: int}>
 */
function moggCallerFrames(MoggiException $e, bool $includeUnmapped = true): array
{
    try {
        $cause = $e->getPrevious();
        $frames = ($e->throwSite === null && $cause !== null && ! ($cause instanceof MoggiException))
            ? javaStyleFrames($cause->getFile(), $cause->getLine(), $cause->getTrace())
            : javaStyleFrames($e->getFile(), $e->getLine(), $e->getTrace());

        $out = [];
        $prevName = null;
        $prevKey = null;
        foreach ($frames as $frame) {
            if (isMoggiRuntimeFile($frame['file'])) {
                continue;
            }
            if (isGeneratedEntryFrame($frame['name'])) {
                continue;
            }
            $resolved = lookupGeneratedFrame($frame['line'], $frame['name'])
                ?? lookupGeneratedFunction($frame['name']);
            if ($resolved !== null) {
                $key = frameKey($resolved);
                if ($key === $prevKey && $frame['name'] !== $prevName) {
                    continue;
                }
                $out[] = $resolved;
                $prevKey = $key;
                $prevName = $frame['name'];

                continue;
            }
            if (! $includeUnmapped || $frame['name'] === '' || $frame['line'] <= 0) {
                continue;
            }
            $out[] = [
                'symbolId' => $frame['name'],
                'displayPath' => displaySourcePath($frame['file']),
                'line' => $frame['line'],
                'col' => 0,
            ];
        }

        return $out;
    } catch (\Throwable) {
        return [];
    }
}

/**
 * Native cause stack, in host terms, skipping frames the Mogg trace already
 * showed.
 *
 * @param array<string, true> $shown
 */
function hostCauseFrames(\Throwable $cause, array $shown): string
{
    try {
        $out = '';
        $index = 0;
        foreach (javaStyleFrames($cause->getFile(), $cause->getLine(), $cause->getTrace()) as $frame) {
            if ($frame['name'] === '' || $frame['line'] <= 0 || isGeneratedWorkerFrame($frame['name'])) {
                continue;
            }
            $mapped = lookupGeneratedFrame($frame['line'], $frame['name']);
            if ($index > 0 && $mapped !== null && isset($shown[frameKey($mapped)])) {
                continue;
            }
            if ($index >= MOGGI_TRACE_FRAME_LIMIT) {
                $elided = \count($cause->getTrace()) - $index;
                $out .= '  ... ' . \max(1, $elided) . " more\n";

                break;
            }
            $out .= '  #' . $index . ' ' . $frame['name']
                . ' (' . displaySourcePath($frame['file']) . ':' . $frame['line'] . ")\n";
            ++$index;
        }

        return $out;
    } catch (\Throwable) {
        return '';
    }
}

/**
 * Re-shape a host backtrace so each frame names the executing function and the
 * statement in it that made the call.
 *
 * @param list<array<string, mixed>> $trace
 * @return list<array{name: string, file: string, line: int}>
 */
function javaStyleFrames(string $throwFile, int $throwLine, array $trace): array
{
    if ($trace === []) {
        return [];
    }

    $frames = [[
        'name' => (string) ($trace[0]['function'] ?? ''),
        'file' => $throwFile,
        'line' => $throwLine,
    ]];

    $count = \count($trace);
    for ($i = 0; $i + 1 < $count; ++$i) {
        $name = (string) ($trace[$i + 1]['function'] ?? '');
        if ($name === '' || \str_starts_with($name, '{')) {
            continue;
        }
        $frames[] = [
            'name' => $name,
            'file' => (string) ($trace[$i]['file'] ?? ''),
            'line' => (int) ($trace[$i]['line'] ?? 0),
        ];
    }

    return $frames;
}

function isMoggiRuntimeFile(string $file): bool
{
    $file = \str_replace('\\', '/', $file);

    return $file === \str_replace('\\', '/', __FILE__) || \str_ends_with($file, '/_runtime.php');
}

/**
 * Translate a generated artifact position to its Mogg source location.
 *
 * @return ?array{symbolId: string, displayPath: string, line: int, col: int}
 */
function lookupGeneratedFrame(int $line, string $function = ''): ?array
{
    if ($line <= 0) {
        return null;
    }
    $map = moduleMap($function);

    return $map === null ? null : mapEntry($map, $map['rows'][$line] ?? null);
}

/**
 * One map entry as a source location: a site index, or — in a map an older compiler emitted — the
 * four values written out per row. The second shape is what a compiled artifact in the wild carries;
 * it goes when the artifact format is versioned.
 *
 * @return ?array{symbolId: string, displayPath: string, line: int, col: int}
 */
function mapEntry(array $map, mixed $entry): ?array
{
    if (\is_int($entry)) {
        $entry = $map['sites'][$entry] ?? null;
    }
    if (! \is_array($entry)) {
        return null;
    }
    if (\is_string($entry[0] ?? null)) {
        return [
            'symbolId' => $entry[0],
            'displayPath' => (string) $entry[1],
            'line' => (int) $entry[2],
            'col' => (int) $entry[3],
        ];
    }

    return [
        'symbolId' => (string) ($map['symbols'][$entry[0]] ?? ''),
        'displayPath' => (string) ($map['paths'][$entry[1]] ?? ''),
        'line' => (int) $entry[2],
        'col' => (int) $entry[3],
    ];
}

/**
 * Translate a generated *function* to the site its declaration maps to, for
 * frames whose generated line has no mapping of its own.
 *
 * @return ?array{symbolId: string, displayPath: string, line: int, col: int}
 */
function lookupGeneratedFunction(string $name): ?array
{
    $map = $name === '' ? null : moduleMap($name);

    return $map === null ? null : mapEntry($map, $map['functions'][$name] ?? null);
}

/** Whether a host frame is a box-building entry, which reports through its worker. */
function isGeneratedEntryFrame(string $name): bool
{
    $map = $name === '' ? null : moduleMap($name);

    return $map !== null && isset($map['entries'][$name]);
}

/** Whether a host frame is a generated worker, scaffolding a raw host list may not name. */
function isGeneratedWorkerFrame(string $name): bool
{
    $map = $name === '' ? null : moduleMap($name);

    return $map !== null && isset($map['workers'][$name]);
}

/**
 * Project-relative display path — never an absolute developer filesystem path as identity.
 *
 * This runs in built artifacts, where no project root is known, so the checkout
 * source-tree segments stay a fixed vocabulary: the flat `lib/` layout and the
 * packaged `libraries/<package>/src` layout, plus the test/example trees. Keep in
 * sync with the debugger's normalizeDisplayPath and the JVM runtime normalizer.
 */
function displaySourcePath(string $file): string
{
    if ($file === '' || $file === '<interactive>') {
        return $file;
    }
    $file = \str_replace('\\', '/', $file);
    foreach (['/lib/', '/libraries/', '/tests/', '/examples/'] as $marker) {
        $pos = \strpos($file, $marker);
        if ($pos !== false) {
            return \substr($file, $pos + 1);
        }
    }
    foreach (['lib/', 'libraries/', 'tests/', 'examples/'] as $marker) {
        if (\str_starts_with($file, $marker)) {
            return $file;
        }
    }

    return \basename($file);
}

function reportUncaught(\Throwable $e): never
{
    if ($e instanceof MoggiException) {
        $se = $e->someException;
        if (\is_array($se) && ($se[1] ?? null) === 'ExitCode') {
            $payload = $se[2] ?? null;
            if (\is_array($payload) && ($payload[0] ?? null) === 'ExitSuccess') {
                exit(0);
            }
            if (\is_array($payload) && ($payload[0] ?? null) === 'ExitFailure') {
                exit((int) ($payload[1] ?? 1));
            }
        }
    }
    \fwrite(STDERR, formatExceptionReport($e));
    exit(1);
}

/**
 * Map a host Throwable to a Moggi SomeException#.
 *
 *   MoggiException -> unwrap payload
 *   other Throwable -> HostException (never IOException or ErrorCall)
 *
 * Classification into `IOException` belongs to `System.IO`, which knows the
 * path an operation used; the runtime only reports the raw host failure.
 * ErrorCall is produced only by error# / explicit ErrorCall, not by host catches.
 */
function normalizeHostException(\Throwable $e): array
{
    if ($e instanceof MoggiException) {
        return $e->someException;
    }

    return hostExceptionPayload('php', $e::class, $e->getMessage() ?: $e::class);
}

/** @return array{0: '__se', 1: 'HostException', 2: mixed} */
function hostExceptionPayload(string $backend, string $nativeType, string $message): array
{
    $payload = ['HostException', $backend, $nativeType, $message];

    return exceptionWrap(
        EX_TAG_HOST,
        $message,
        $message,
        'base:Moggi.IO.Exception.HostException',
        $payload,
    );
}

/**
 * Display text for a payload that carries none of its own.
 *
 * Everything the *library* wraps stores its display (see `exceptionWrap`); this
 * is the fallback for payloads the runtime builds from a host throwable or an
 * IO failure, whose shapes are known here.
 */
function exceptionDisplayMessage(string $tag, mixed $payload): string
{
    if ($tag === EX_TAG_ERROR_CALL && \is_array($payload) && ($payload[0] ?? null) === 'ErrorCall') {
        return (string) ($payload[1] ?? 'error');
    }
    if ($tag === EX_TAG_HOST && \is_array($payload)) {
        if (($payload[0] ?? null) === 'HostException') {
            return (string) ($payload[3] ?? $payload[2] ?? 'host exception');
        }

        return (string) ($payload[1] ?? 'host exception');
    }
    if (\is_string($payload)) {
        return $payload;
    }

    return $tag;
}

function exceptionDisplay(mixed $se): string
{
    if (\is_array($se) && ($se[0] ?? null) === '__se') {
        $stored = $se[3] ?? null;
        if (\is_string($stored)) {
            return $stored;
        }

        return exceptionDisplayMessage((string) ($se[1] ?? 'SomeException'), $se[2] ?? null);
    }

    return 'SomeException';
}

/** The `Show` spelling of the wrapped exception, when the wrapper carries one. */
function exceptionShow(mixed $se): string
{
    if (\is_array($se) && ($se[0] ?? null) === '__se') {
        $stored = $se[6] ?? null;
        if (\is_string($stored)) {
            return $stored;
        }
    }

    return exceptionDisplay($se);
}

/** The `package:module.Name` spelling used by `displayExceptionWithInfo`. */
function exceptionType(mixed $se): string
{
    if (\is_array($se) && ($se[0] ?? null) === '__se') {
        $stored = $se[7] ?? null;
        if (\is_string($stored) && $stored !== '') {
            return $stored;
        }

        return (string) ($se[1] ?? 'SomeException');
    }

    return 'SomeException';
}
