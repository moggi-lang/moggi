---
title: "Differences to Haskell `base`"
description: The semantic principles that change when you port Haskell code to Moggi.
---

# Differences to Haskell `base`

Moggi ports much of Haskell's `base` API, but it is not a Haskell
implementation. Its evaluation order, string representation and effects model
are fixed by the language. It compiles to PHP, the JVM or .NET, not to native
code through the C ABI.

This page explains the principles behind the differences. Learn each principle
and you can derive the affected functions and modules. If a behavior differs
from `base` and is not explained here, that is a bug; please report it.
Host-specific limits are in [backend limitations](backend-limitations.md).

New to Moggi? Start with the [tour](tour.md) and the
[language reference](language.md). Host calls are in the
[FFI guide](ffi.md). This page assumes that you already know Haskell.

## Evaluation is strict

Moggi evaluates every expression before it needs the value: function arguments
before the call, constructor fields before the value is built. It has no thunks
and no lazy evaluation order to choose.

This one rule removes a whole class of API pairs:

- **No thunk is needed or possible.** `seq`, `$!` and bang patterns have no work
  to do. `error` and `undefined` fail where they are evaluated. Because nothing
  is deferred, `evaluate x` is `pure x`, and `mapException` is the identity.
- **Infinite or self-referential values cannot be built by recursion.**
  `ones = 1 : ones` diverges instead of producing a lazy list. `iterate`,
  `repeat` and `cycle` are absent from lists and `NonEmpty` because they would
  diverge while claiming to produce a value.
- **Partial application is still a value.** It holds evaluated arguments, not a
  suspended computation. Recursion must consume data that already exists.
- **Fixed points need a value that already exists.** `fix` is the strict fixed
  point. `mfix f` runs `f` once with a reference to its own result; reading that
  reference too early raises an `ErrorCall`. A function result is the usual
  shape that works.
- **There is one strict API, not a lazy and a strict copy.** `foldl` is already
  strict, so `foldl'` is only an alias with the same implementation. `Data.Map`
  evaluates keys and values when it builds a map; there is no lazy map to choose
  between. The `Data.Map.Strict` compatibility module has the same strict
  semantics, not a different evaluation order. `insertWith` and `unionWith`
  evaluate the combined value at the call. `modifyMVar` has no strict variant:
  the new value is evaluated before it enters the `MVar`, so a put cannot move
  work to the reading thread.

Examples:

```moggi
import Control.Concurrent.MVar (MVar, modifyMVar)
import Data.Map qualified as M

-- One strict fold. foldl' is only another name for foldl.
total :: [Int] -> Int
total = foldl (\acc x -> acc + x) 0

-- A map is strict in its values as they are inserted.
m :: M.Map String Int
m = M.insert "a" (1 + 2) M.empty

-- One modifyMVar; n + 1 is evaluated before it enters the MVar.
bump :: MVar Int -> IO Int
bump box = modifyMVar box (\n -> pure (n + 1, n))
```

## Strings are native text, not lists

`String` is a backend-native string, not `[Char]`. A `Char` is a Unicode scalar
value, and the `Data.String` operations count and index scalars, not bytes or
UTF-16 code units. `[Char]` still exists as an ordinary list.

- `String` and `[Char]` are different types. `head "abc"` is a type error, and
  `Data.List` functions do not take a `String`. Use `Data.String` for text;
  `pack` and `unpack` cross between `String` and `[Char]`.
- There is no `Data.Text`. `String` is the ordinary text type, and `Data.String`
  is its API. Use `Data.ByteString` when you need bytes.
- `FilePath` is `String`. `System.FilePath` and `System.Directory` work directly
  on native strings. There is no `OsPath`/`OsString` layer and no encoding step.
  Pure path functions inspect ASCII separators and extension markers and pass
  all other characters through; host calls receive the string as-is.
- `Data.String` and `Data.List` export overlapping names. Import one qualified
  or hide the other.

Examples:

```moggi
import Data.String qualified as S
import System.FilePath (takeExtension)

-- String and [Char] are different types. This does not compile:
--   bad = Data.List.head "abc"

-- String operations count Unicode scalars, not bytes.
size = S.length "café"                 -- 4 scalars, not 5 UTF-8 bytes

-- List traversal is explicit: unpack, process, pack.
letters :: String -> [Char]
letters = S.unpack

-- Paths are ordinary String values.
ext = takeExtension "notes/todo.txt"   -- ".txt"
```

## Records are projections, not selector functions

A record field is read with `value.field`. Projection binds tighter than
function application, and the declaration generates no selector function. Field
names belong to the record, not to the module.

- `alice.name` is the only spelling; `name alice` does not exist.
  `show alice.age` means `show (alice.age)`.
- Two records may declare the same field name. The receiver's type selects the
  field, as with `DuplicateRecordFields` and `OverloadedRecordDot` in Haskell.
- Construction names every field. A pattern may name a subset. Record update
  `p { age = 31 }` works only on a single-constructor record type, and nested
  updates work. For a multi-constructor type, match the constructor and rebuild
  it.
- The syntax is always available. There is no pragma to enable.

Examples:

```moggi
data Person = Person { name :: String, age :: Int }
data Pet = Pet { name :: String, kind :: String }

alice = Person { name = "Alice", age = 30 }

-- Two records share a field name; the type of the receiver chooses it.
petName :: Pet -> String
petName p = p.name

older = alice { age = alice.age + 1 }
label = show alice.age                 -- show (alice.age)

-- A multi-constructor type cannot use record update; rebuild it instead.
data Shape = Circle { radius :: Int } | Rect { width :: Int, height :: Int }
bigger s = case s of
  Circle r -> Circle (r + 1)
  Rect w h -> Rect (w + 1) (h + 1)
```

## IO and ST are separate effects

`IO a` is a description of effects. Building an action does nothing; only `IO`
code runs it, and `main` must be an `IO` action. `ST` is local mutation that
`runST` seals: a cell cannot escape its run. The two do not nest in the way
transformer stacks do.

- There is no general lifting of `IO` into another monad. `MonadIO` has only its
  `IO` instance in `base`, and the bundled standard library has no transformer
  stack.
- `ST` cannot run `IO`. `stToIO` is the one-way bridge from `ST RealWorld` to
  `IO`. `runST` refuses a result that mentions the thread variable, so a mutable
  cell cannot escape its run.
- `unsafePerformIO` exists, but demand decides when it runs. The action runs on
  each evaluation of the expression, not once by memoisation, and its exceptions
  surface where the value is evaluated. Use `ST` for local state and `IO` for
  effects that touch the world.

Examples:

```moggi
import Control.Monad.ST (runST)
import Data.STRef
import System.IO.Unsafe (unsafePerformIO)

-- A pure function that uses unsafePerformIO runs the action on every call.
answer n = unsafePerformIO (pure (n + n))

-- Local mutation stays inside runST.
total :: Int -> Int
total n = runST do
  cell <- newSTRef 0
  modifySTRef cell (+ n)
  readSTRef cell

-- runST rejects this: the cell would escape its run.
-- leak = runST do
--   cell <- newSTRef 0
--   pure cell
```

## Threads are OS threads, and exceptions are synchronous

`forkIO` starts an OS thread, not a green thread. The runtime has no capability
scheduler: `getNumCapabilities` is `1`, `forkOn` ignores its argument, and
`forkOS` is `forkIO`. Forked threads are daemons and do not keep the process
alive after `main`. A blocking host call blocks only the thread that made it.
`IORef` is not atomic; use an `MVar` for state shared between threads.

Exceptions are synchronous. The only cross-thread delivery is a wake-up for a
thread parked in an STM transaction:

- `throwTo` and `killThread` throw immediately when they target the calling
  thread. A target waiting inside an STM transaction wakes and receives the
  exception. Any other target keeps running, because compiled code has no safe
  point where a host thread can be interrupted.
- Masking is a no-op; `getMaskingState` is always `Unmasked`.
- `threadWaitRead`, `threadWaitWrite` and their STM forms report an unsupported
  operation. The runtime has no descriptor-readiness integration.
- Host failures arrive as `HostException` from `Moggi.IO.Exception`;
  `System.IO` translates file errors to `IOException`. Exception reports use a
  host stack snapshot, so `HasCallStack` works but `whoCreated` has no allocation
  stack. `Control.Exception.Backtrace` is absent.

Examples:

```moggi
import Control.Concurrent (forkIO, threadDelay, throwTo)
import Control.Exception (AsyncException(ThreadKilled), mask)
import System.IO (putStrLn)

main :: IO ()
main = do
  -- A forked thread is a daemon: main does not wait for it.
  _ <- forkIO (putStrLn "from the child")

  -- throwTo does not interrupt a host thread that is not parked in STM.
  tid <- forkIO (threadDelay 300000000)
  throwTo tid ThreadKilled

  -- mask returns the action unchanged: its unmask function is id.
  mask (\restore -> restore (putStrLn "still unmasked"))
```

## The host is reached through backend-specific declarations

Haskell reaches C through the `Foreign.*` FFI and pointers. Moggi reaches each
backend host through `foreign` declarations. There is no `Foreign` layer: no
pointers, no `Storable`, no manual marshalling.

- A `foreign` declaration names one backend (`php`, `jvm` or `dotnet`) and is
  fixed at compile time. Portable code keeps a facade module and one
  implementation module per backend behind a `{-# BACKEND ... #-}` pragma.
- The compiler checks a declaration against the host where it can: a missing
  member, wrong kind or wrong signature is a compile error. It cannot check
  behavior, so a host failure at run time still arrives as `HostException`.
- The legal signatures are narrow: primitives, strings, host types and a handle,
  with `IO` only outermost in the result. User-defined Moggi types and type
  variables are not legal. Result position converts `Maybe`, `Either`, lists and
  `Handle`; the [FFI guide](ffi.md) gives the exact per-backend rules.
- Host-specific rules are in [backend limitations](backend-limitations.md).

Examples:

```moggi
-- The declaration belongs to one backend: this is a compile error on php.
foreign jvm function absOf "java.lang.Math:abs" :: Int -> Int

-- A host failure convention becomes a Moggi result type.
foreign php function rawGetenv "getenv" :: String -> IO (Maybe String)
```

## Numbers default to `Int` and have fixed widths

`Int` is 64-bit signed on every backend, and arithmetic wraps on overflow.
`Integer` is arbitrary precision, as in `base`. The only floating-point type is
`Double`; there is no `Float`.

The default order is `Int`, then `Double` (Haskell uses `Integer`, then
`Double`). An unannotated integer literal therefore becomes `Int`, so a
computation that Haskell's defaulting would run at `Integer` runs at 64-bit
`Int` here and wraps on overflow. Add an annotation when the range matters.

Examples:

```moggi
-- Wraps on every backend; there is no overflow exception.
wrapped = (maxBound :: Int) + 1         -- minBound

-- Arbitrary precision needs the Integer type.
big = 9223372036854775808 :: Integer

-- There is no Float; fractional arithmetic uses Double.
half = (1 / 2) :: Double
```

## Features are part of the language, not opt-in extensions

Moggi does not use `{-# LANGUAGE ... #-}` to enable language features.
Multi-parameter classes, associated types, closed type families, `DataKinds`,
GADTs, existential constructors, shared record fields,
`OverloadedRecordDot`-style projection, record update, `BlockArguments` and the
deriving strategies are always available. The only `LANGUAGE` pragma is
`NoImplicitPrelude`. The other pragma is `BACKEND` for facade modules.

The reverse also holds: a feature without a pragma has no switch, and a feature
that does not exist cannot be enabled. For example, functional dependencies,
quantified constraints, overlap pragmas, as-patterns, type-level arithmetic on
`Nat`, `ZipList`, `unsafeInterleaveIO` and `MonadFix` for lists are absent.
Check the [language reference](language.md), [data types](types/data-types.md)
and [type classes](types/classes.md) before you look for a pragma.

List literals are context-directed with no extension to enable. When the
expected type has an `IsList` instance in scope, `[1, 2]` is built with
`fromList`; without such an expectation it is an ordinary `[a]`. The class and
its base instances live in `Moggi.IsList`; import it for context-directed
literals at other types.

Examples:

```moggi
import Data.Version (Version)
import Moggi.IsList (IsList(..))

-- No pragma: GADTs parse in every module.
data Expr a where
  Lit :: Int -> Expr Int

-- No pragma: shared field names and projection are always on.
data Person = Person { name :: String, age :: Int }
older p = p { age = p.age + 1 }

-- No pragma: the expected type directs a list literal through IsList.
version :: Version
version = [1, 2, 3]
```

## Where to look next

- [Standard library](stdlib.md): packages, modules and what is absent.
- [IO and effects](effects/io.md): `IO`, `ST` and the purity boundary.
- [FFI guide](ffi.md): `foreign` declarations and host libraries.
- [Diagnostics](diagnostics.md): exception reports and stack precision.
- [Backend limitations](backend-limitations.md): host-specific constraints.
