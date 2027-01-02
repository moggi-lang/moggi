<p align="center"><img src="logo.svg" alt="Moggi" width="120" height="120"></p>

# Moggi

[![.github/workflows/test.yml](https://github.com/moggi-lang/moggi/actions/workflows/test.yml/badge.svg)](https://github.com/moggi-lang/moggi/actions/workflows/test.yml)

A **statically typed, purely functional, strictly evaluated** programming language
that compiles to **PHP**, **JVM** and **.NET**. One `.mog` source — algebraic
data types, GADT's, pattern matching, type classes, explicit-effect IO — becomes a
`.phar`, a `.jar` or a `.dll` or native executable.

[Website](https://moggi-lang.org/)

[YouTube Introduction](https://www.youtube.com/watch?v=hCKdsw2_0FI)

```moggi
data Shape = Circle Double | Rect Double Double
  deriving (Show, Eq)

area :: Shape -> Double
area s = case s of
  Circle r -> 3.141592653589793 * r * r
  Rect w h -> w * h

main :: IO ()
main = do
  putStrLn (show (area (Circle 1.0)))
  putStrLn (show (map area [Rect 2.0 3.0, Circle 1.0]))
```

```text
3.141592653589793
[6.0,3.141592653589793]
```

## Quick start

Download the distribution for your platform from the releases page and unpack
it — it is a complete installation, and running it needs nothing else:

```bash
tar -xzf moggi-0.1.0-linux-x86_64.tar.gz   # or the .zip on Windows
cd moggi
./bin/moggi version
```

Write a program:

```moggi
-- hello.mog
main = putStrLn "Hello, world!"
```

```bash
./bin/moggi compile hello.mog && php hello.phar               # compile and run it
./bin/moggi compile examples/factorial -o /tmp/f.phar && php /tmp/f.phar
./bin/moggi repl                                              # try expressions interactively
```

Build an artifact you can deploy on its own:

```bash
./bin/moggi compile hello.mog                # -> hello.phar
php hello.phar

./bin/moggi compile hello.mog --backend jvm  # -> hello.jar
java -jar hello.jar

./bin/moggi compile hello.mog --backend dotnet   # -> hello.dll
dotnet hello.dll

./bin/moggi compile hello.mog --native      # -> hello (+ hello.phar), no runtime needed
./hello
```

| Backend | Artifact | Toolchain |
|---|---|---|
| `php` (default) | `hello.phar` | PHP 8.6.0+ |
| `jvm` | `hello.jar` | JDK 21+ |
| `dotnet` | `hello.dll` (+ `hello.deps.json`, `hello.runtimeconfig.json`) | .NET 8 SDK |
| any of the three, with `--native` | `hello` (and the archive beside it) | the backend's native toolchain |

Which distributions bundle which runtime, and how to use a checkout instead:

| Distribution | Bundles |
|---|---|
| `moggi` | PHP, the micro PHP runtime, .NET SDK, JDK, GraalVM — everything, including `--native` — plus Composer and Maven |
| `moggi-php` | PHP, the micro PHP runtime and Composer |
| `moggi-dotnet` | the .NET SDK (whose `dotnet nuget` resolves `[dotnet.nuget]`) |
| `moggi-jvm` | JDK, GraalVM and Maven |
| `moggi-minimal` | nothing — uses the runtimes on your `PATH` |

Without `-o` the artifact is named after the entry source file; pass a full file
name to choose your own (`-o app.phar`, `-o app.jar`, `-o app.dll`).

Useful flags: `--unpacked` keeps the generated tree instead of packaging it,
`--native` builds a standalone executable (the PHAR appended to the micro PHP
runtime, GraalVM `native-image`, or .NET `PublishAot`), `--static` requires a
fully static Linux executable, `--musl` selects musl on Linux, `--package`
writes `<artifact>.bundle/` with the native executable and its non-system shared
libraries, and `--tokens`/`--ast`/`--typed-ast`/`--ir`/`--opt-ir` dump the
compiler's intermediate stages. The native options can also be set as booleans
on `[executable]` in the project descriptor, so `moggi build` uses them without
repeating flags. `--package` works on Linux too: it is the fallback when
shipping dependencies is easier than static linking them (for example Qt5).
macOS and Windows cannot produce a fully static executable; they use
`--package`. The OS/backend matrix and its verification commands are in
[docs/quickstart.md](docs/quickstart.md#build-option-matrix). `--help` lists
everything.

## Documentation

Read them in order, or pick the question you have.

| Topic | Guide |
|-------|-------|
| **Getting running (start here)** | [docs/quickstart.md](docs/quickstart.md) |
| **The language, by example** | [docs/tour.md](docs/tour.md) |
| Try expressions, inspect types | [docs/repl.md](docs/repl.md) |
| The type system, concept by concept | [docs/types/index.md](docs/types/index.md) |
| Find your way around `libraries/` | [docs/stdlib.md](docs/stdlib.md) |
| Doc comments, search and generated API docs | [docs/api-docs.md](docs/api-docs.md) |
| Complete syntax | [docs/language.md](docs/language.md) |
| Calling PHP, the JVM or .NET | [docs/ffi.md](docs/ffi.md) |
| Deriving | [docs/deriving.md](docs/deriving.md) |
| Errors, exceptions, stack traces | [docs/diagnostics.md](docs/diagnostics.md) |
| How the compiler works, stage by stage | [docs/pipeline.md](docs/pipeline.md) |
| Differences from Haskell, whose names the library follows (not needed to use Moggi) | [docs/differences-to-haskell.md](docs/differences-to-haskell.md) |
| Language server (LSP) | [docs/lsp.md](docs/lsp.md) |
| VS Code extension | [moggi-lang/moggi-vscode-plugin](https://github.com/moggi-lang/moggi-vscode-plugin) |
| Environment variables | [docs/env-vars.md](docs/env-vars.md) |

Full index: [docs/README.md](docs/README.md), which also lists the compiler's own
documentation.

Moggi is alpha: the language and standard library are still being completed, and
the three backends are kept byte-for-byte identical by a differential test.

## AI disclaimer

Parts of this project — including code, tests and documentation — were developed with assistance from large language models. The language design, semantics, architecture and implementation decisions were developed independently. LLMs were used as a development aid, primarily for well-defined implementation tasks, boilerplate and iteration. Generated code was reviewed, modified, or discarded as appropriate.

## License

Moggi is released under the BSD 3-Clause License — see [LICENSE](LICENSE).

Copyright © 2026 Sascha-Oliver Prolic.
