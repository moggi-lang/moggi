<?php declare(strict_types=1);

namespace Moggi\CLI;

use function Moggi\Backend\implementedBackendIds;

function printUsage(): void
{
    $backends = \implode(', ', implementedBackendIds());
    $help = <<<HELP
moggi — compile and run .mog source

usage:
    moggi compile <input-dir|source.mog> [-o <artifact>] [--unpacked] [options]
    moggi run [<target>] [options] [-- <app args>]
    moggi repl [options]
    moggi install [<dir|<name>.moggi>] [--registry URL|DIR] [--frozen] [--dry-run]
    moggi add     <name|backend:coordinate> [--root DIR] [--version V] [--print] [--json]
    moggi update  [<dir|<name>.moggi>] [--registry URL|DIR] [--dry-run]
    moggi outdated [<dir|<name>.moggi>] [--registry URL|DIR] [--json]
    moggi why     [<name>] [--registry URL|DIR] [--json]
    moggi show    <name> [--registry URL|DIR] [--json]
    moggi search  <term> [--registry URL|DIR] [--json]
    moggi bad     <name> (--reason TEXT | --lift) [--registry URL] [--as NPUB] [--nsec-file FILE]
    moggi unmaintained <name> [--note TEXT | --clear] [--registry URL] [--as NPUB]
    moggi takeover request <name> --reason TEXT [--repo URL] [--registry URL] [--as NPUB]
    moggi takeover approve|reject <name> [--note TEXT] [--registry URL] [--as NPUB]
    moggi bind    <backend>:<coordinate> --tree DIR [--out DIR] [--print] [--json]
    moggi build   [<dir|<name>.moggi>] [--exe NAME] [--backend B] [-o PATH]
    moggi check   [<dir|<name>.moggi>] [--json]
    moggi format  <source.mog|dir> [--dry-run | --check]
    moggi verify  [<dir|<name>.moggi>] [--registry URL|DIR] [--json]
    moggi pack    [<dir>] [-o FILE] [--list] [--json]
    moggi publish [<dir|<name>.moggi>] [--registry URL] [--as NPUB] [--nsec-file FILE]
    moggi cache <info|clear [<area>]>
    moggi runtime list [--json]
    moggi runtime <backend> [version [--json]]
    moggi runtime php <list-ext|install-ext|remove-ext|verify|build|native>
    moggi version [--json]
    moggi mogdoc <input-dir> -o <output-dir> [--lib PATH]… [--rebuild] [--no-cache]
    moggi mogdoc serve [--port N] [-o DIR] [--root PATH] [--lib PATH]… [--rebuild] [--no-cache]
    moggi moogle <query> [--root PATH] [--lib PATH]… [--json] [--rebuild] [--no-cache]
    moggi lsp      Language Server Protocol server (stdin/stdout)

commands:
    compile      compile a directory (or one file) to a single deployable
                 artifact (php: .phar, jvm: .jar, dotnet: .dll). Without -o,
                 the artifact is named after the entry source file
                 style). With --unpacked, -o names an output directory that
                 keeps the whole generated tree for inspection
    run          build and run a target of the package in the current
                 directory, like `cabal run`: `cd libraries/bytestring && moggi
                 run testsuite` builds [test-suite] out of `src` and `tests`
                 and starts it. It takes a target name, not a source path.
                 Compiling is `compile`, and starting what it wrote is the next
                 step — `moggi compile src/Main.mog -o out --unpacked`, then
                 `php out/main.php` (jvm: `java -jar out/moggi-app.jar`,
                 dotnet: `dotnet out/moggi-app.dll`)
    repl         interactive REPL
    install      make the lock true: verify it against the catalog, then fetch,
                 verify and unpack every package it names
    add          declare one dependency in the descriptor and make it real: a
                 bare `name` is a package of ours ([dependencies], resolved,
                 locked and fetched the way `install` does it), and a `backend:`
                 prefix is a third-party host package — php `[php] composer`,
                 jvm `[jvm.maven]`, dotnet `[dotnet.nuget]` — resolved through
                 the same cache tree `moggi build` uses, so a `vendor/package`,
                 `group:artifact:version` or id is fetched once, not per build
                 (--print shows the edit and stops)
    update       re-resolve to the newest versions the descriptor allows and
                 rewrite the lock, reporting what moved
    outdated     report what a lock could move to, without writing it: what each
                 package is now, what the descriptor would resolve it to, and
                 what is newest in the registry
    why          explain which demands pulled a package into the lock, and which
                 constraints hold one back; with no name, the whole lock
    show         what the signed catalog says about one package: owner, allowed
                 users, versions, description, and the bad / unmaintained markers
    search       list the packages whose name or description matches a term, and
                 flag any the registry has marked bad
    bad          mark a package bad — a package-level refusal whose reason is what
                 a user reads — or lift the marker; a signed write by the owner or
                 an admin (no login: the request is signed with your npub)
    unmaintained declare a package unmaintained — a warning, not a refusal — or
                 clear the marker; a signed write by the owner or an admin
    takeover     ask to take over an abandoned package (Hackage-style: a public
                 request, a waiting period, then an admin's recorded decision), or
                 — as an admin — approve or reject such a request
    bind         read a third-party host tree and write the typed Moggi
                 bindings for it (`php:acme/hello` becomes `Composer.Acme.Hello`,
                 `jvm:com.acme:hello` becomes `Maven.Com.Acme.Hello`,
                 `dotnet:Acme.Hello` becomes `Nuget.Acme.Hello` plus its
                 versioned sidecar); --print shows the module and stops,
                 --json the inspected descriptor. Bindings are backend-specific
    build        read the descriptor, add the installed dependencies as library
                 roots and delegate to `compile`
    check        look the package over for common mistakes, without touching the
                 network: the descriptor against the format it is written in, the
                 source-dirs and modules [lib] and [executable] promise, the
                 dependencies against the lock, the identity and version of the
                 package itself. Errors exit 1
    format       rewrite a source in the canonical layout, in place: A file that does
                 not parse, is reported and left untouched.
                 --dry-run reports what would change and writes nothing
                 --check reports every file that is not already canonical
    verify       check every package in the lock against the registry: the
                 release record against the catalog's digest, the signature
                 against the package's allowed authors (no download, no
                 unpack)
    pack         write the deterministic archive a release is stored as, and
                 print its digest (what becomes blobs/<sha256>)
    publish      pack, sign with an author's npub, and upload a release to a
                 registry — the archive, the docs, then the signed record
    cache        what the on-disk cache holds, and how to get the space back
                 (info | clear [compiler|catalog|packages|runtime|test|downloads|all])
    runtime      the runtime programs run on: which backends this installation
                 can run programs on, the extensions a project adds to one, and
                 `runtime php build` — a copy that runs anywhere, needing
                 nothing from the machine it is copied to
    version      print compiler and stdlib versions, the compiler source
                 fingerprint, and host toolchain versions
    mogdoc       generate HTML documentation
    moogle       search the API by name or type
    lsp          start the Language Server Protocol server

options:
    --backend B     compile target: {$backends} (default: php)
    --unpacked      compile: keep the generated files and directory structure
                    on disk instead of packaging (PHP: no PHAR; JVM/.NET:
                    no jar/dll) — useful for inspecting the output; not with
                    --native, which needs the packaged archive
    --native        compile/run: native executable (a standalone micro PHP
                    runtime for php — no PHP installation needed; GraalVM
                    native-image for jvm; `dotnet publish -p:PublishAot=true`
                    for dotnet)
    --static        compile/run with --native: require a fully static Linux
                    executable. jvm uses GraalVM's musl mode and dotnet uses
                    the musl runtime pack; both need a musl C toolchain and
                    static zlib. The result is rejected if it still has a
                    dynamic loader or shared-library dependencies. macOS cannot
                    build a fully static executable; Windows PE always imports
                    system DLLs. Use --package there
    --musl          compile/run with --native: link against musl libc on Linux.
                    jvm uses GraalVM's musl mode; dotnet publishes for
                    linux-musl-<arch> with invariant globalization; php's micro
                    runtime is already musl. The result is rejected if it names
                    a non-musl loader or carries glibc symbol versions
    --package       compile with --native: write <artifact>.bundle/ beside the
                    executable, containing the executable and its non-system
                    shared libraries. The executable is relinked to load them
                    from its own directory. This is the portable option on
                    macOS and Windows, where a fully static executable is not
                    possible
    -o PATH         compile: the artifact file to produce (e.g. app.phar,
                    app.jar); with --unpacked it names the output directory
                    instead. For the print modes below it names the output file.
    --tokens        print the token stream
    --ast           print the parsed AST
    --typed-ast     print the AST after type checking
    --ir            print IR before optimization
    --opt-ir        print optimized IR
    --no-opt        skip optimizations when generating code
    --no-strip      compile/run: keep bindings unreachable from `main` (stripping
                    unreachable Moggi bindings is on by default for executables)
    --json          version: machine-readable output; install/update: the lock
                    document and the requests the resolution cost
    --no-cache      bypass the on-disk compile cache for this run
    --lib PATH      a Moggi library root: modules are looked up here. Repeatable.
                    The compiler stdlib (`libraries/` next to moggi) is used
                    automatically; --lib is only needed for additional Moggi roots.
    --lib-composer PATH
                    host PHP libraries: a Composer project, or its `vendor/`
                    directory, whose autoloader the artifact carries. Repeatable.
    --lib-maven PATH
                    host JVM libraries: a directory of jars, as
                    `mvn dependency:copy-dependencies` resolves them. Repeatable.
    --lib-nuget PATH
                    host .NET libraries: a directory of DLLs, as NuGet resolves
                    them. A `.json` type sidecar beside them is what scopes a
                    third-party CLR type to its own assembly. Repeatable.
    --script PATH   repl: run commands from a file (non-interactive; for tests)
    -h, --help      show this help

examples:
    cd libraries/bytestring && moggi run testsuite   # a package's test-suite
    moggi run                        # the package's only target
    moggi run app -- --flag for-the-app
    moggi run examples/twice --backend jvm         # one-step: compile + run
    moggi compile examples/twice                 # -> Main.phar
    moggi compile examples/twice --opt-ir        # optimized IR to stdout
    moggi compile examples/twice -o /tmp/twice.phar
    moggi compile examples/twice -o /tmp/out --unpacked --backend php
    moggi compile app/src -o app.jar --backend jvm --lib-maven target/dependency
    moggi compile app/src -o app.phar --backend php --lib-composer vendor
    moggi compile libraries/array/src -o out/lib --unpacked --backend php
    moggi check
    moggi verify
    moggi mogdoc lib -o out/doc
    moggi mogdoc serve --port 8080
    moggi moogle "Maybe a"
    moggi moogle -- "a -> a"

HELP;

    \fwrite(STDERR, \preg_replace('/^    /m', '', \trim($help, "\n")) . "\n");
}

/** @return list<string> */
function knownSubcommands(): array
{
    return \array_keys(commands());
}

function rejectUnknownSubcommand(string $command): never
{
    $message = "error: unknown command `{$command}`";
    $best = null;
    $bestDistance = PHP_INT_MAX;
    foreach (knownSubcommands() as $known) {
        $distance = \levenshtein($command, $known);
        if ($distance < $bestDistance) {
            $bestDistance = $distance;
            $best = $known;
        }
    }
    if ($best !== null && $bestDistance > 0 && $bestDistance <= 2) {
        $message .= " (did you mean `{$best}`?)";
    }
    \fwrite(STDERR, $message . "\n\n");
    printUsage();
    exit(1);
}
