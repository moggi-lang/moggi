---
title: "Backend limitations"
description: Host-specific constraints for PHP, the JVM and .NET.
---

# Backend limitations

Moggi's language semantics are the same on every backend. The principles that
differ from Haskell are in [Differences to Haskell base](differences-to-haskell.md).
This page lists constraints that come from the host, not from the language.

## PHP

### Concurrency needs ZTS and `ext-parallel`

`MVar`, `forkIO`, `Chan`, `QSem`, `QSemN` and STM need a thread-safe (ZTS) PHP
build with `ext-parallel` loaded. There is no single-threaded fallback: the
first use fails and names the missing requirement. The bundled PHP runtime
includes it; a PHP runtime you provide must have it.

A forked action is copied by value into a new `ext-parallel` runtime. Captures
must be transferable: ordinary Moggi data and `MVar`/`Chan` handles work (nested
`MVar` handles are relayed). Host handles/resources and nested closures do not
cross the thread boundary.

### PHP-only FFI

`Platform.PHP`, `PHPValue`, `PhpError` and PHP value reification are available
only on the PHP backend. A `foreign jvm` or `foreign dotnet` declaration that
names `PHPValue` is a compile error.

A Moggi list is a PHP array. PHP is therefore the only backend where a foreign
declaration may take a list argument. JVM and .NET declarations reject `[a]` in
argument position; pass the elements or declare the host's own type.

### Runtime and native builds

The PHP runtime must be 64-bit, because `Int` is 64-bit on every backend. PHP
8.6.0 or newer is required to run PHP-backend output. Declare host extensions in
the package descriptor so the build can check them, and install them in the
bundled runtime with `moggi runtime php install-ext`. A PHP `--native`
executable uses the static micro runtime and cannot load extensions at run time;
`moggi runtime php native` reports which extensions that runtime carries.

## JVM

- A `foreign jvm` declaration is checked with `javap` from the build JDK. A
  missing `javap` refuses the declaration. Host widths are Java's:
  `java.lang.Integer:parseInt` returns `Int32`, not 64-bit `Int`; convert with
  `fromIntegral` when needed.
- Exception traces are line-exact, not column-exact. PHP and .NET report
  columns ([Diagnostics](diagnostics.md#precision-and-limits)).
- Native executables use GraalVM `native-image`. A static Linux build needs
  GraalVM musl mode and a musl C toolchain.

## .NET

- A `foreign dotnet` declaration is checked against the compile reference set.
  A missing inspector refuses the declaration; a broken inspector warns and
  leaves it unverified ([FFI](ffi.md#11-the-declaration-is-checked-against-the-host)).
- Exception traces report columns from compile-time IL offsets
  ([Diagnostics](diagnostics.md#precision-and-limits)).
- Native executables use .NET Native AOT and need the .NET SDK and AOT toolchain.
