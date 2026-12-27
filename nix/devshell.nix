# Shared dev-shell definition: the single source of truth for the tooling nix
# provides (PHP, GraalVM, .NET SDK, Composer, Maven, gcc) plus the
# `moggi`/`runtest`/`runalltest` wrappers.
#
# A pure function of `pkgs` (and the pinned nixpkgs rev, for the shellHook
# banner). Imported both by `flake.nix` (for `nix develop` and CI) and by
# `shell.nix` (for direnv, evaluated in place). Because direnv never evaluates
# the repo flake, editing compiler sources copies nothing into the store and
# never re-resolves this environment — only this directory and `flake.lock`
# affect it.
{ pkgs, nixpkgsRev }:

let
  pinnedVersions = {
    # 8.6.0 is the development PHP and the compiler's own floor (see
    # `MINIMUM_PHP` and the note in docs/development/index.md);
    php = "8.6.0";
    dotnet = "8";
    composer = "2.10.1";
    maven = "3.9.12";
  };
  # The checkout is found by walking up to the directory holding moggi.php, not
  # by `git rev-parse --show-toplevel`: a library under `libraries/` is its own
  # git checkout (a vendored repository), so git would answer with the library
  # directory and the wrapper would look for a moggi.php that is not there. The
  # walk also covers running from any subdirectory of the checkout, which the
  # package-target form of `moggi run` depends on (`cd libraries/bytestring`).
  moggiRootScript = ''
    dir="''${PWD}"
    while [ "$dir" != "/" ] && [ ! -f "$dir/moggi.php" ]; do
      dir="$(dirname "$dir")"
    done
    if [ -f "$dir/moggi.php" ]; then
      printf '%s' "$dir"
    else
      git -C "''${PWD}" rev-parse --show-toplevel 2>/dev/null || pwd
    fi
  '';
  # The compiler shells out to PHP; the concurrency runtime needs a ZTS build
  # with ext-parallel, which is exactly what `parallel` requires.
  phpBase = pkgs.php86.override { ztsSupport = true; };
  # nixpkgs' ext-parallel is 1.2.15, released before PHP 8.6 changed the closure
  # and packed-array layouts: copying a closure into a thread segfaults there, so
  # every MVar program and `Exec-Concurrent*` dies. 1.2.16 carries the fixes, so
  # pin that release until nixpkgs catches up.
  parallel = phpBase.buildPecl {
    pname = "parallel";
    version = "1.2.16";
    src = pkgs.fetchFromGitHub {
      owner = "krakjoe";
      repo = "parallel";
      rev = "v1.2.16";
      hash = "sha256-Dw8rmca0D4jwYAi4Rc3g4qB4stZd3cZFskLvxk29kn4=";
    };
  };
  php = phpBase.withExtensions ({ enabled, ... }: enabled ++ [ parallel ]);
  # The name packaging/assemble.php uses for this host, so the shell can find
  # the runtime a previous packaging run left in .dist-cache/.
  target =
    if pkgs.stdenv.hostPlatform.isLinux then
      if pkgs.stdenv.hostPlatform.isx86_64 then "linux-x86_64" else "linux-aarch64"
    else if pkgs.stdenv.hostPlatform.isx86_64 then "macos-x86_64"
    else "macos-aarch64";
in
{
  packages = with pkgs; [
    git
    # --package rewrites ELF rpaths to $ORIGIN after a native build.
    patchelf
    php
    # The bundled PHP is configured with --with-sodium, which enables php-src's
    # own ext/sodium against the system libsodium: its headers and .pc are build
    # input, not a PECL/PIE install.
    libsodium
    pkg-config
    # GraalVM CE provides the Java 21 toolchain plus native-image.
    graalvmPackages.graalvm-ce
    # .NET 8 SDK for the DotNet IL backend (run + Native AOT).
    dotnet-sdk_8
    # Composer drives `[php] composer` dependencies.
    php86.packages.composer
    # Maven resolves `[jvm] maven` coordinates onto this JDK.
    maven
    # The documentation site: jekyll 3.10 is the version GitHub Pages builds
    (ruby.withPackages (ps: [ ps.jekyll ps.jekyll-relative-links ps.kramdown-parser-gfm ]))
    (writeShellScriptBin "gcc" ''
      exec ${pkgs.gcc}/bin/gcc -L${pkgs.zlib}/lib "$@"
    '')
    (writeShellScriptBin "cc" ''
      exec ${pkgs.gcc}/bin/gcc -L${pkgs.zlib}/lib "$@"
    '')
    (writeShellScriptBin "moggi" ''
      ROOT="$(${moggiRootScript})"
      exec ${php}/bin/php "$ROOT/moggi.php" "$@"
    '')
    (writeShellScriptBin "runtest" ''
      ROOT="$(${moggiRootScript})"
      exec ${php}/bin/php "$ROOT/test.php" "$@"
    '')
    (writeShellScriptBin "runalltest" ''
      ROOT="$(${moggiRootScript})"
      exec ${php}/bin/php "$ROOT/test-all.php" "$@"
    '')
  ];

  shellHook = ''
    # A checkout bundles no runtime. Point --native at the one packaging built,
    # unless the caller already chose one.
    if [ -z "''${MOGGI_MICRO_SFX-}" ]; then
      cached="$(${moggiRootScript})/.dist-cache/runtimes/${target}/php-native/micro.sfx"
      if [ -f "$cached" ]; then
        export MOGGI_MICRO_SFX="$cached"
      fi
    fi

    echo "PHP $(php --version | head -n1) (ZTS: $(php -r 'echo PHP_ZTS ? "yes" : "no";') / parallel: $(php -r 'echo extension_loaded("parallel") ? "yes" : "no";'); pinned ${pinnedVersions.php})"
    if [ -n "''${MOGGI_MICRO_SFX-}" ]; then
      echo "micro PHP runtime ''${MOGGI_MICRO_SFX} (MOGGI_MICRO_SFX)"
    else
      echo "micro PHP runtime not built: --native on php needs one; run php packaging/assemble.php --target ${target} --variants moggi-minimal"
    fi
    echo "nixpkgs ${nixpkgsRev}"
    echo "Java $(java -version 2>&1 | head -n1) (nixpkgs graalvmPackages.graalvm-ce; JVM backend target)"
    echo "native-image $(native-image --version 2>&1 | head -n1)"
    echo "dotnet $(dotnet --version 2>&1 | head -n1) (nixpkgs dotnet-sdk_8; DotNet IL backend target)"
    echo "nuget $(dotnet nuget --version 2>&1 | tail -n1) (from dotnet-sdk_8)"
    echo "composer $(composer --version 2>&1 | head -n1 | cut -d' ' -f1-3) (pinned ${pinnedVersions.composer})"
    echo "maven $(mvn --version 2>&1 | head -n1 | cut -d' ' -f1-3) (pinned ${pinnedVersions.maven})"
    echo "jekyll $(jekyll --version | cut -d' ' -f2) (docs build: docs/build.sh; the GitHub Pages version)"
  '';
}
