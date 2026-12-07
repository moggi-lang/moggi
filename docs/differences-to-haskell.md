---
title: "Differences to Haskell `base`"
---

# Differences to Haskell `base`

Moggi looks like Haskell and ports the API of Haskell's `base` library, but it is a
strict language that compiles to three hosts (PHP, the JVM, .NET) — not to
native code through the C ABI. This page tells you, as a Haskell programmer,
what will surprise you. Everything not mentioned here is meant to behave like
`base`; if you find a divergence that is not listed, that is a bug — please
report it.

Two of them show up in the first five minutes of any port, and both are
below: evaluation is strict, and `String` is the host's own string type
rather than `[Char]`. Most of what follows is a consequence of the first.

New to Moggi? Start with the [tour](tour.md) instead; this page assumes you
already know Haskell. The language itself is described in the
[language reference](language.md), and host calls in the [FFI guide](ffi.md).

## Evaluation is strict

This is the one big difference, and most of the rest follows from it.
Arguments are evaluated before a call; nothing is deferred to first use — not
function arguments, not record fields, not constructor fields.

- There are no thunks, no `seq`, no `$!`, and no bang patterns. They would have
  no work to do.
- There are no infinite or self-referential structures. `ones = 1 : ones` cannot
  be expressed, and for the same reason `iterate`, `repeat`, and `cycle` are not
  provided — on lists or on `NonEmpty`. In a strict language each of them would
  diverge while looking like the value `base` promises, so they are left out on
  purpose rather than shipped broken.
- Folds come in one strict flavour each. `foldl` and `foldr` evaluate as they
  go and there is no `foldl'`; `fold` is the monoidal fold (`t m -> m`, the
  `foldMap` role). There is no `Data.Map.Strict` beside a lazy `Data.Map` — the
  containers package's `Data.Map` is strict, full stop.
- Partial application is still a value you can pass around; it just holds
  already-evaluated arguments instead of a suspended computation.
- Fixed points have to be tied to a value that exists, not to a thunk. `fix`
  is the strict fixed point of `Data.Function`, and `mfix f` runs `f` once with
  a reference to its own result: recursion through that reference is ordinary
  recursion once the result is there, and reading it earlier raises an
  `ErrorCall` instead of looping or answering a placeholder. So the value you
  recurse into must be buildable without being forced — a function is the usual
  shape, `mfix (\rec -> pure (\n -> … rec (n - 1)))`, and an argument that is
  never demanded also works. `MonadFix` has instances for `IO`, `Identity`,
  `Maybe`, `Either e` and `Down`, and the `stm` package adds one for `STM`;
  `fixIO`, `unsafeFixIO` and `Control.Arrow`'s `loop` for `(->)` behave the
  same way.

## Strings and characters

`String` is a host-native string (UTF-8/UTF-16 depending on the backend), not
`[Char]`. `Char` is a Unicode scalar value. Consequences:

- There is `Data.String` but no `Data.Text`. To move between the two worlds,
  `Data.String` provides `pack`, `unpack`, and `singleton`.
- `Data.String` also provides `length`, `take`, `drop`, `isPrefixOf`, and
  `isSuffixOf` for strings, and path manipulation (`System.FilePath`,
  `System.Directory`) works directly on those strings: `FilePath` is
  `String`, not `[Char]`. There is no `OsPath`/`OsString` layer and no
  encoding step — pure path functions only ever inspect ASCII (separators,
  drive letters, extension markers) and pass everything else through
  untouched, and host calls take the string as-is.
- A module importing both `Data.String` and
  `Data.List` must disambiguate those names with a `hiding` list.

## Names that differ

A few names are deliberately different, because Moggi is not a Haskell
source-compatibility target and keeps one spelling per operation:

- The `Functor` method is `map`, and it is also the only mapping function —
  there is no `fmap`, and `Data.List` declares no `map` of its own. `(<$>)`,
  `(<$)`, `(<$)`'s companions, and `(<&>)` all exist with their usual meanings.
- `Monad` has no `return`. Use `pure`, which `base` itself says `return` should
  equal. `Monoid` likewise has no `mappend`: `(<>)` is the only spelling, as
  `base` recommends.
- List literals are context-directed. When the expected type has an `IsList`
  instance, `[1, 2]` is built with `fromList`; with no such expectation it is
  an ordinary `[a]`. There is no language extension to enable: the class lives
  in `Moggi.IsList` and the syntax is always available.
- `Alternative`'s `some` and `many` are class methods with defaults (as in
  `base`), so an instance with a faster repetition strategy can override them.

## Records

Field access uses projection: `person.name`, which binds tighter than function
application, as `.` does in the host languages. A record declaration generates
no selector function, so two records in one module can freely share field names
— the receiver's type selects the field, and there is no `name person` spelling.
This is what `DuplicateRecordFields` and `OverloadedRecordDot` give you there,
always on here.

Record update (`p { age = 31 }`, nested form included) works on record types
with a single constructor and is spelled as it is there, without
`OverloadedRecordUpdate` or `RebindableSyntax`. A multi-constructor type cannot be updated, because
which fields the value has is only known at run time; matching on the
constructor explicitly is the alternative (see
[language.md § Records](language.md#records)).

## Numbers

- `Int` is 64-bit signed on every backend (a 64-bit PHP build is required).
  `Integer` is arbitrary precision, as in `base`.
- The only floating-point type is `Double`; there is no `Float`. `Real`,
  `RealFrac`, and `RealFloat` are classes, as in `base`, and `Double` is their
  only instance.
- An ambiguous numeric variable defaults to `Int` first, then `Double` —
  `default (Int, Double)` where `base` has `(Integer, Double)`. An unannotated
  computation that overflows `Int` wraps instead of promoting, so annotate
  `Integer` where the range matters.

## The Prelude is smaller

The `Prelude` re-exports the pure core plus the `System.IO` essentials
(`IO`, `FilePath`, `putChar`, `putStr`, `putStrLn`, `print`, `getChar`,
`getLine`, `getContents`, `interact`, `readFile`, `writeFile`, `appendFile`,
`readIO`, `readLn`, `IOError`, `ioError`, `userError`). Beyond those, handles
come from `import System.IO`, paths from `import System.FilePath`, and
directories from `import System.Directory`.

## Exceptions

The synchronous `base-4.22` API is available, including typed handlers,
`ExceptionContext`, annotations, and the masking names. The differences that
matter are:

- Exception delivery reaches a thread that is waiting in a transaction:
  `throwTo` and `killThread` make a parked `atomically` raise the exception
  instead of committing. A thread that is not waiting keeps running, because
  compiled code has no other point at which it could be interrupted. Masking is
  a no-op (`getMaskingState` is always `Unmasked`).
- `Exception` requires `(Typeable, Show)`. `Typeable` is synthesized, so a
  normal exception only needs `Show`; `SomeException` is a pattern synonym but
  still constructs and matches as expected. `Control.Exception.Backtrace` is
  not available.
- `HasCallStack` works. `error`, `throw`, `throwIO`, and `ioError` report the
  host stack at the raise site; `errorWithoutStackTrace` omits it. The API is
  in `Moggi.Stack`/`Moggi.Stack.Types`, and the stack is a snapshot rather than
  a solver-grown allocation stack (`whoCreated` has no allocation stack).
- `mapException` is the identity because its argument is already evaluated.
- Host failures are `HostException` from `Moggi.IO.Exception`;
  `Control.Exception` does not re-export it. `System.IO` still translates file
  errors to `IOException`.
- `ExceptionAnnotation` instances must write `displayExceptionAnnotation`;
  there are no default signatures.

## Concurrency

`Control.Concurrent` and the `MVar`, `Chan`, `QSem`, and `QSemN` modules are
available. `forkIO` creates an OS thread, not a green thread; forked threads
are daemons and do not keep the process alive after `main`. A blocking foreign
call blocks only the thread that makes it.

- Async exceptions cross threads at one point: `throwTo`/`killThread` wake a
  thread waiting in `atomically`, which raises the exception instead of
  committing. A thread that is not waiting is unaffected, and masking is a
  no-op.
- Capabilities are fixed at one: `forkOn` ignores its argument,
  `getNumCapabilities` is `1`, `setNumCapabilities` has no effect, and `forkOS`
  is `forkIO`.
- `threadWaitRead`, `threadWaitWrite`, and their STM forms raise an unsupported
  operation error: the runtime has no descriptor readiness to wait for.
- Transactions are the `stm` package (`Control.Monad.STM`,
  `Control.Concurrent.STM.*`). An `atomically` block is serializable: `retry`,
  `orElse`, `check`, `throwSTM` and `catchSTM` behave as in GHC, and the writes
  of an attempt that retried, was caught or threw are discarded, while the
  reads it made are not. `readTVarIO` answers the committed value without
  joining a transaction, `modifyTVar` and `modifyTVar'` are the same strict
  function, and nesting `atomically` raises `NestedAtomically`. No `unsafeIOToSTM`
  is exported, as in `stm`.
- A transaction that retries without having read or written a variable raises
  `BlockedIndefinitelyOnSTM` at once; a deadlock elsewhere is not detected.
- `MonadFix STM` ties a recursive function, not a value: the reference answers
  only after the body has returned, so `rec + 1` is not something it can
  produce (the `IO` instance behaves the same way).
- On PHP a `TVar` is a one-slot cell like an `MVar`, so what it holds must
  cross the `ext-parallel` thread boundary and be serializable: no closures.
- Weak pointers never collect on PHP: a key is a Moggi value, which
  `WeakReference` cannot refer to, so `deRefWeak` always answers `Just` and a
  finalizer never runs.
- `getChanContents` is strict: it drains the values queued at the call and
  returns `[]` when empty; use `readChan` in a loop for a live stream.
- PHP needs ZTS and `ext-parallel`, with no single-threaded fallback. A forked
  action is copied by value, so captures must be serializable: ordinary data
  and `MVar`/`Chan` values work; host handles and nested closures do not.

## Calling the host

`base` reaches the host through the C FFI; Moggi declares host members
directly with `foreign` declarations (see the [FFI guide](ffi.md)):

- A declaration belongs to exactly one backend, chosen at compile time. Shared
  code keeps the portable surface in a facade module and puts each backend's
  declarations in an implementation module behind it
  (`System.IO` → `System.IO.PHP` / `System.IO.JVM` / `System.IO.DotNet`).
- A declaration is checked against the host wherever the host can be asked at
  compile time: a missing member, a wrong member kind or a wrong descriptor is
  a compile error. What the check cannot promise is the host's *behaviour*, so
  a failure at run time still arrives as `HostException`.
- There is no `Foreign.*` layer: no pointers, no `Storable`, no manual
  marshalling. In result position `Maybe`, `Either`, lists, and `Handle` are
  converted from the host value; in argument position Moggi's own
  representations are refused rather than passed to the host.
- One PHP-only special case: PHP's `mixed` is not a class, so a `foreign php`
  declaration may name it as a type, and `Platform.PHP`'s `PHPValue` reifies
  such a value into a matchable ADT. The JVM and .NET need no equivalent
  (`java.lang.Object`, `System.Object`).

## Where things live

Haskell's `base` splits its definitions across a `ghc-internal` package behind
re-export shims; Moggi does not mirror that tree. Implementations live in the
module you import: numbers in `Data.Int`/`Data.Word`/`Data.Integer`/
`Data.Double`/`Data.Num`/`Data.Real`, `Show` and `Read` directly in
`Text.Show`/`Text.Read`. `Data.Tuple` additionally carries the tuple types
`base` puts in its internal tuple module (`Solo`, `Tuple0`–`Tuple64`, `Unit`),
so there is no separate internal layer to learn.

Because there is one file per module and no build file, each library lives
where you import it — there is no separate `.cabal` package tree to learn.

## What is missing

No public module is a placeholder: a module either exists with `base`'s API or
is absent, and the [standard library](stdlib.md#what-is-not-there) page lists
what is absent, so a name you cannot bring into scope is simply not there. A few
operations whose host machinery does not exist are still present with their
`base` signatures and report the missing capability when called, as described
under [Concurrency](#concurrency) and [Exceptions](#exceptions). What shapes a
port is not a missing function but the language:
`Float` has no counterpart ([Numbers](#numbers)), `IO` does not nest, so
`MonadIO` has only its `IO` instance (see the
[purity boundary](effects/io.md#the-purity-boundary)), and the lazy shapes
listed above — `ZipList`, `unsafeInterleaveIO`, `iterate`, `mfix` on lists —
cannot be expressed at all. `Debug.Trace`'s eventlog and marker functions are
no-ops, and `traceStack` prints host frames where `base` would print profiling
annotations.

## Bundled packages

`transformers`, `mtl`, `stm`, `splitmix`, `random`, `crypto` and
`crypto-secp256k1` port their Haskell counterparts module for module. What to
know when porting code against them:

- There is one strict module per transformer (`Control.Monad.Writer`,
  `.State`, `.RWS`), so the `Lazy` and `Strict` module names are absent. The
  `CPS` transformers are there: their types are `WriterTCPS` and `RWSTCPS`
  rather than `WriterT` and `RWST`, and the `mtl` modules
  `Control.Monad.Writer.CPS` and `Control.Monad.RWS.CPS` export the reference's
  names for them.
- `System.Random.SplitMix32` calls its generator `SMGen32`, `AtomicGenM` and
  `IOGenM` wrap an `MVar`, and `random` has no `Float`, so the functions that
  take or answer one use a `Double`.
- `crypto` is strict throughout — one `ByteString`, no lazy variants — and
  `NFData` is the package's own class, whose `rnf` does nothing.

## No language extensions to enable

There are no `{-# LANGUAGE … #-}` opt-ins for features. Everything the compiler
implements — multi-parameter classes and their associated types, higher-kinded
types, type-level data, generic programming — is available in every module; no
feature is switched on per module or per file. The only `LANGUAGE` pragma is
`{-# LANGUAGE NoImplicitPrelude #-}`, which drops the implicit `Prelude`
import. A module can also carry a `{-# BACKEND … #-}` pragma above its header
([language.md § Pragmas](language.md#pragmas)).

So a program ported here does not need its pragmas translated, and there is no
way to disable a feature to get different behaviour: a feature either exists,
with one behaviour, or it does not exist at all.

### Extensions that are simply on

The list is what has a counterpart, not what exists; each row names the pragma
you would write there and the syntax that works here with no pragma at all.

| Extension | What is available in every module |
|---|---|
| `MultiParamTypeClasses` | `class Convert a b where convert :: a -> b` |
| `FlexibleInstances` | `instance C (Pair Int b)` — an instance head may be a partially applied type |
| `FlexibleContexts` | `f :: Eq [a] => [a] -> Bool` |
| `ConstrainedClassMethods` | `class C a where c :: Eq a => a -> a -> Bool` |
| `TypeFamilies` | associated types (`class Collection c where type Element c`) and closed families declared on their own (`type family Not (x :: Bool) where`) |
| `KindSignatures` | `data Tagged (c :: Color) = Tagged` |
| `RoleAnnotations` | `type role T phantom representational` |
| `DataKinds` | promoted constructors (`'Red`), `Nat` with `+`, `-`, `*`, `^`, `Div`, `Mod`, `Log2`, `Symbol`, `Char` |
| `DuplicateRecordFields` | two records may both declare `name` |
| `OverloadedRecordDot` | `person.name`, chained |
| `OverloadedRecordUpdate` | `p { age = 31 }`, nested included |
| `DeriveFunctor`, `DeriveFoldable`, `DeriveTraversable` | `deriving (Functor, Foldable, Traversable)` |
| `DeriveGeneric` | `deriving (Generic)` with `import Moggi.Generics` |
| `GeneralizedNewtypeDeriving` | `deriving newtype (Num)` |
| `DeriveAnyClass` | `deriving anyclass (C)` |
| `DerivingVia` | `deriving via (V) C` |
| `DerivingStrategies` | `deriving stock (C)`, `deriving newtype (C)`, `deriving anyclass (C)`, `deriving via (V) C` |
| `StandaloneDeriving` | `deriving instance (Eq a) => Eq (T a)` |
| `GADTs` | `data Expr a where Lit :: Int -> Expr Int`; with it, existential constructor variables (`MkBox :: a -> Box`) and refinement from a constructor's written result type |
| `BlockArguments` | `when True do …`, with no `$` |

The reverse has no analogue: an extension with nothing behind it has no pragma
either. `GADTs` is the one readers look for first, and it is part of the
language: `data Expr a where …` parses, refines and runs like it does in
Haskell ([data types](types/data-types.md#gadts)).

### Type-level literals

`Moggi.TypeNats` and `Moggi.TypeLits` port `GHC.TypeNats` and `GHC.TypeLits`: the
export lists are `base`'s, `CmpNat`, `CmpSymbol` and `CmpChar` are families of
their own as there, and the compiler answers `+`, `-`, `*`, `^`, `Div`, `Mod`,
`Log2`, `AppendSymbol`, `ConsSymbol`, `CharToNat`, `NatToChar`, `Compare` and the
three `Cmp` families for literal operands. The compiler also synthesizes the
`KnownNat`, `KnownSymbol` and `KnownChar` instance for every literal, as `base`
does, so a module never declares one and there is no unsafe builder to import.
The singletons behave as in `base` too: matching `SNat`, `SSymbol` or `SChar`
brings `KnownNat`, `KnownSymbol` or `KnownChar` into scope, `Eq`, `Ord` and `Show`
print `SNat @5`, `SSymbol @"host"` and `SChar @'a'`, `TestEquality` and
`TestCoercion` have instances for all three, and `TypeError` reports the message
a program writes wherever the reduced type is needed. Three things differ from
`base`:

- **`natVal'`, `symbolVal'` and `charVal'` take `Proxy`, not `Proxy#`.** Moggi has
  no unboxed proxy, so they are `natVal`, `symbolVal` and `charVal` under their
  other `base` names.
- **A message is built from four families, not four promoted constructors.**
  A data declaration here cannot have a `Symbol`, `Nat` or `Char` field, so
  `Text`, `ShowType`, `:<>:` and `:$$:` are families of kind `ErrorMessage`
  instead of `base`'s promoted constructors. The quoted spellings `'Text "…"`
  and `'ShowType a` still typecheck, but the names are separate exports, so an
  import list that says only `ErrorMessage(..)` has to name them too.
- **`UnconsSymbol` answers an ordinary type, not `Maybe (Char, Symbol)`.** A
  promoted pair is not a kind here, so the family's result kind is `Type` and it
  has no equations.

An instance may carry `TypeError` in its context — `instance TypeError … => C T`:
the instance matches as it would, and the message is reported where it is used,
after the instance's variables are filled in, as in GHC. A `TypeError` in a
signature is reported at that declaration, and one in a constructor's field type
is refused at the constructor.

## What is *not* different

These look like deviations when diffing against `base`, and are not:

- `ArithException`'s constructors and `Show` strings, `ErrorCall`'s `Show`, and
  `bitSize` failing on `Integer`.
- Operator fixities and precedence in `Data.Bits`, `Data.Function`, and
  `Data.List`.
- `Data.Bits`'s class split (`Bits`, `FiniteBits`) and the two's-complement
  behaviour for negative `Integer` values.
- `Int` being 64-bit, which is the width it has on a 64-bit platform.
