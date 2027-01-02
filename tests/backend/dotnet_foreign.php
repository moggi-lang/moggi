<?php declare(strict_types=1);

// warm-backends: dotnet

$root = __DIR__;
while (! \is_file($root . '/src/compiler.php') && \dirname($root) !== $root) {
    $root = \dirname($root);
}
require $root . '/src/compiler.php';
require $root . '/tests/suite/support/workspace.php';

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new \RuntimeException($message);
    }
};

if (\Moggi\Backend\DotNet\resolveDotnetExecutable() === null) {
    \fwrite(\STDERR, "dotnet foreign tests need the dotnet SDK\n");
    exit(2);
}

\Moggi\Modules\setStdlibLibPath($root . '/libraries/base/src');

$work = createTempDir('moggi-dotnet-foreign');

$sidecarRoot = $work . '/sidecar-root';
\mkdir($sidecarRoot . '/dotnet', 0777, true);
\file_put_contents(
    $sidecarRoot . '/dotnet/probe.json',
    '{"assemblies": {"System.Runtime": {"signatures": {"parse":'
    . ' {"params": ["string", "class [System.Runtime]System.IFormatProvider"], "optionalTail": 0}}}}}',
);
\Moggi\Modules\addLibraryRoot($sidecarRoot);

try {
    $probeA = $work . '/ProbeA.mog';
    \file_put_contents($probeA, <<<'MOGGI'
        module ProbeA

        foreign dotnet function noSuch "System.Math:NoSuchMethodAtAll" :: Int -> IO Int

        main :: IO ()
        main = do
          noSuch 1 >> putStrLn "done"
        MOGGI);

    $errorA = null;

    try {
        \Moggi\Compiler\compileFile($probeA, 'php', true, null, 'dotnet');
    } catch (\Moggi\Semantics\Types\TypeError $e) {
        $errorA = $e->getMessage();
    }
    $assert($errorA !== null, 'a member the CLR does not have must refuse the import');
    $assert(
        \str_contains($errorA, 'System.Math')
        && \str_contains($errorA, 'NoSuchMethodAtAll'),
        'the refusal names the host member: ' . $errorA,
    );
    $probeB = $work . '/ProbeB.mog';
    \file_put_contents($probeB, <<<'MOGGI'
        module ProbeB

        foreign dotnet function parse "System.Int32:Parse" :: String -> IO Int

        main :: IO ()
        main = do
          parse "123" >> putStrLn "done"
        MOGGI);

    $errorB = null;

    try {
        \Moggi\Compiler\compileFile($probeB, 'php', true, null, 'dotnet');
    } catch (\Moggi\Semantics\Types\TypeError $e) {
        $errorB = $e->getMessage();
    }
    $assert($errorB !== null, 'a sidecar entry with extras outside its optional tail must refuse the import');
    $assert(
        \str_contains($errorB, 'optionalTail 0')
        && \str_contains($errorB, 'cannot invent required arguments'),
        'the refusal names the optional tail and the invented argument: ' . $errorB,
    );
    \file_put_contents(
        $sidecarRoot . '/dotnet/probe-blessed.json',
        '{"format": 1, "assemblies": {"System.Runtime": {"signatures":'
        . ' {"parseBlessed": {"optionalTail": 1, "params": ["string",'
        . ' "class [System.Runtime]System.IFormatProvider"]}}}}}',
    );
    $probeC = $work . '/ProbeC.mog';
    \file_put_contents($probeC, <<<'MOGGI'
        module ProbeC

        import Data.Int (Int32)

        foreign dotnet function parseBlessed "System.Int32:Parse" :: String -> IO Int32

        main :: IO ()
        main = do
          parseBlessed "123" >> putStrLn "done"
        MOGGI);

    $probeScript = $work . '/probe-c.php';
    \file_put_contents($probeScript, <<<'PHP'
        <?php declare(strict_types=1);
        $root = $argv[1];
        require $root . '/src/compiler.php';
        require $root . '/tests/suite/support/workspace.php';
        \Moggi\Modules\setStdlibLibPath($root . '/libraries/base/src');
        \Moggi\Modules\addLibraryRoot($argv[3]);
        $il = '';
        foreach (\Moggi\Compiler\compileFile($argv[2], 'php', true, null, 'dotnet') as $relative => $bytes) {
            if (\is_string($relative) && \is_string($bytes) && \str_ends_with($relative, '.il')) {
                $il .= "\n" . $bytes;
            }
        }
        echo $il;
        PHP);
    $out = [];
    $code = 0;
    $null = \PHP_OS_FAMILY === 'Windows' ? 'nul' : '/dev/null';
    \exec(
        \escapeshellarg(PHP_BINARY) . ' ' . \escapeshellarg($probeScript)
        . ' ' . \escapeshellarg($root) . ' ' . \escapeshellarg($probeC)
        . ' ' . \escapeshellarg($sidecarRoot) . ' 2>' . $null,
        $out,
        $code,
    );
    $ilC = \implode("\n", $out);
    $assert($code === 0, 'an object-form entry inside its optional tail must compile: ' . $ilC);
    $assert(
        \str_contains($ilC, 'System.Int32::Parse(string, class [System.Runtime]System.IFormatProvider)'),
        'the blessed tail is emitted on the call: ' . $ilC,
    );
    $assert(
        \str_contains($ilC, 'ldnull'),
        'the blessed-but-unpassed argument is padded with `ldnull`: ' . $ilC,
    );
} finally {
    removeDirectory($work);
}

echo "dotnet foreign behaviour tests passed\n";
