---
title: "Type-level data (DataKinds)"
description: Promoting constructors, numbers and strings to types so a phantom parameter can carry a tag.
---
# Type-level data (DataKinds)

**Advanced page.** Read [kinds](kinds.md) first; this page uses kind signatures
throughout.

Moggi lets a data constructor appear in a type, written with a leading quote:
`'Red`. The constructor is **promoted** — the same name now exists at the type
level, where it can be used as a parameter's kind. Together with the built-in
kinds `Nat` and `Symbol`, this lets a type carry a compile-time tag without
storing anything at run time.

```moggi
data Color = Red | Green | Blue

data Tagged (c :: Color) = Tagged

red :: Tagged 'Red
red = Tagged

blue :: Tagged 'Blue
blue = Tagged

name :: Tagged c -> String
name Tagged = "tagged"

main :: IO ()
main = do
  putStrLn (name red)
  putStrLn (name blue)
```

```text
tagged
tagged
```

`Tagged` has no field; the parameter exists only in the type. `'Red` and `'Blue`
are distinct types, so `red` and `blue` have different types even though both
values are the same constructor.

The kind annotation is what makes the parameter a tag: `data Tagged (c :: Color)`
declares `c` to be of kind `Color`. Without it, `c` would be an ordinary type
parameter, and `'Red` would not fit.

Once the parameter has a kind, the compiler holds callers to it. An ordinary
type in that position is a kind error, not a type mismatch:

```moggi
data Color = Red | Blue
data OnlyColor (c :: Color) = OnlyColor

bad :: OnlyColor Int
bad = OnlyColor
```

```text
type error: kind mismatch applying `OnlyColor`: expected `Color`, got `Type`
```

The message names the constructor and both kinds, so the fix — pass `'Red`, not
`Int` — is usually obvious from it.

## Numbers: `Nat`

`Nat` is the kind of type-level natural numbers, written as literals:

```moggi
data Port (p :: Nat) = Port

http :: Port 80
http = Port

api :: Port 8080
api = Port

describe :: Port p -> String
describe Port = "a port"

main :: IO ()
main = do
  putStrLn (describe http)
  putStrLn (describe api)
```

```text
a port
a port
```

Two numbers that differ are different types, so a function that expects one port
cannot be given another:

```text
Main.mog:4:12: type error: could not unify `2` with `3`
```

Leading zeros do not make a new type: `Port 080` and `Port 80` are the same type.
The literal is not limited to machine width either — `Port 18446744073709551616`
is accepted, and it is a different type from `Port 18446744073709551617` —
because the number exists only in the type. The REPL's `:kind` does not render
`Nat` or promoted kinds reliably (it prints placeholders such as `k0`), so a
type annotation in a program is the dependable check.

### Arithmetic on `Nat`

`+`, `-`, `*` and `^` are the compiler's type-level arithmetic, the way
`Compare` is its type-level ordering: declare the family and the compiler
answers for literal operands. There are no equations to write — the value is
computed on the literal's digits, so it is not limited to machine width.

A buffer whose size is computed rather than spelled out twice:

```moggi
type family (a :: Nat) + (b :: Nat) :: Nat
type family (a :: Nat) * (b :: Nat) :: Nat

data Buffer (bytes :: Nat) = Buffer

half :: Buffer 1024
half = Buffer

-- 1024 + 1024 is 2048, so this is the same type as `Buffer 2048`.
page :: Buffer (1024 + 1024)
page = Buffer

whole :: Buffer 2048
whole = page

-- Two pages: a different type from one.
block :: Buffer (2 * 2048)
block = Buffer

describe :: Buffer 2048 -> String
describe _ = "2 KiB"

main :: IO ()
main = putStrLn (describe whole)
```

```text
2 KiB
```

`whole` accepts `page` because `1024 + 1024` reduces to `2048`, the literal its
signature names. A call with the other size, `describe block`, is rejected
instead, because `2 * 2048` is `4096`:

```text
type error: could not unify `2048` with `4096`
```

A chain of operators groups as it does in Haskell — `^` binds tightest and
associates to the right, then `*`, then `+` and `-` — so `2 + 3 * 4` is `14` and
`2 ^ 3 ^ 2` is `512`. Subtraction stops at zero, as GHC's `(-)` on `Nat` does:
`3 - 8` is `0` rather than a negative number.

An operand that is not a literal leaves the application stuck, which is what
makes an index work: `Port (n + 1)` is a perfectly good type, and it reduces once
`n` is known. The four names have no meaning until a family is declared for
them, exactly like `Compare`, so a program that does not declare them cannot use
them as types by accident.

## Strings: `Symbol`

`Symbol` is the kind of type-level strings, written as string literals:

```moggi
data Label (s :: Symbol) = Label

greeting :: Label "hello"
greeting = Label

other :: Label "goodbye"
other = Label

nameOf :: Label s -> String
nameOf Label = "a label"

main :: IO ()
main = do
  putStrLn (nameOf greeting)
  putStrLn (nameOf other)
```

```text
a label
a label
```

Again the two labels are distinct types. The library's generic metadata uses
`Symbol` for constructor and field names, which is how `conName` and `selName`
can answer with a compile-time string
([Generic programming](generics.md#metadata)).

## What it is for

Type-level tags are useful when two values have the same representation but must
not be mixed:

* **Units and sizes.** `data Length (u :: Unit) = Length Double` keeps metres and
  seconds apart without a wrapper field.
* **Protocol states.** `data Connection (s :: State) = Connection` makes "open"
  and "closed" different types, so a function that needs an open connection
  cannot be called with a closed one.
* **Named positions.** `Label "name"` and `Label "email"` distinguish fields of
  the same type in a schema.

In every case the tag exists only in the type: no field, no tag at run time, no
cost.

## Constraint synonyms

A synonym whose right-hand side is an equality constraint names a *constraint*,
not a type. Nothing is checked at the declaration; the equality is proved where
the synonym is used, and a failed one reports the same error it would have
reported in place:

```moggi
type SameSize a b = Size a ~ Size b

stack :: SameSize (Stack a) (Stack a) => Stack a -> Stack a
stack s = s
```

Type families may appear on either side, and are reduced first:

```moggi
type IsDivisibleBy8 bitLen = IsDiv8 bitLen bitLen ~ 'True

withSize :: IsDivisibleBy8 256 => Int
withSize = byteLen (Proxy :: Proxy 256)
```

A synonym's parameters take their kinds from the right-hand side, so
`type a <=? b = OrdCond (Compare a b) …` is usable at any kind, and the
constraint form may be used wherever a class constraint may.

## Limits

* **Computation is over literals.** `+`, `-`, `*` and `^` answer for `Nat`
  literals, and a closed family may also match on a promoted constructor
  (`type family Not (x :: Bool) where Not 'True = 'False`). An application over
  a variable stays stuck until the variable is known — that is what makes
  `Port (n + 1)` a usable index — and a family cannot produce an ordinary type
  (`Type`) as its result.
* **An index is refined, not evaluated.** A GADT constructor may *refine* an
  index — `Lit :: Int -> Expr Int` proves the index is `Int` inside the arm that
  matched it ([Data types § GADTs](data-types.md#gadts)) — and nothing computes
  with the index at run time.
* **No reflection, except by a class.** A type-level `Symbol` can be turned into
  a `String` with `KnownSymbol`/`symbolVal`, and a `Nat` or a character with
  `KnownNat`/`natVal` and `KnownChar`/`charVal` (`Moggi.TypeLits`,
  `Moggi.TypeNats`). The compiler synthesizes the class instance for every
  literal, so no module writes one, and matching an `SNat`, `SSymbol` or `SChar`
  brings the corresponding class into scope; no class reads a promoted
  constructor.
* **Only data constructors and literals are promoted.** Functions and type
  constructors cannot appear at the type level.
* **A promoted constructor is not a value.** `'Red` is a type; the value is
  `Red`.
* **No pattern matching on indices.** A function over `Tagged c` is polymorphic
  in `c` unless its signature names one tag.

## Where next

* [Kinds](kinds.md) — the system these annotations live in.
* [Generic programming](generics.md) — `Symbol` metadata in practice.
* [Deriving](../deriving.md) — instances for tagged types.
