<?php declare(strict_types=1);

namespace Moggi\Backend\Php\Codegen;


use function Moggi\Backend\Php\Naming\phpFunctionName;
use function Moggi\Debug\normalizeDisplayPath;
use Moggi\Debug\SourceMapBuilder;
use function Moggi\Debug\symbolId;
use Moggi\IR;
use Moggi\IR\SrcLoc;

/**
 * A constructor used as a value.
 *
 * A nullary constructor *is* its tag value; a constructor of arity ≥ 1 is a
 * function, emitted as a closure building the tag form.
 */
function emitConstructorValue(string $tag, ?int $arity): string
{
    $name = \json_encode($tag, JSON_UNESCAPED_UNICODE);
    if ($arity === 0) {
        return "[{$name}]";
    }

    if ($arity === null) {
        return "fn(...\$__a) => [{$name}, ...\$__a]";
    }

    $params = [];
    for ($i = 0; $i < $arity; ++$i) {
        $params[] = '$__a' . $i;
    }

    return 'fn(' . \implode(', ', $params) . ") => [{$name}, " . \implode(', ', $params) . ']';
}

function emitSrcLocValue(EmitEnv $env, ?SrcLoc $loc): string
{
    if ($loc === null) {
        return 'null';
    }

    $map = $env->sourceMap;
    if ($map instanceof SourceMapBuilder) {
        $generated = $loc->function;
        $phpNames = $env->phpNames;
        if ($generated !== '' && \is_array($phpNames) && isset($phpNames[$generated])) {
            $generated = phpFunctionName($loc->function, $phpNames);
            $ns = $env->moduleNamespace ?? null;
            if (\is_string($ns) && $ns !== '') {
                $generated = $ns . '\\' . $generated;
            }
        }
        $site = $map->allocSite($loc, $generated !== '' ? $generated : ($loc->module . '.expr'));

        return '\\Moggi\\throwSite('
            . (int) $site['siteId'] . ', '
            . \var_export($site['symbolId'], true) . ', '
            . \var_export($site['displayPath'], true) . ', '
            . (int) $site['line'] . ', '
            . (int) $site['col'] . ')';
    }

    $display = normalizeDisplayPath($loc->file);
    $symbolId = symbolId($loc->module, $loc->function);

    return '\\Moggi\\throwSite(0, '
        . \var_export($symbolId, true) . ', '
        . \var_export($display, true) . ', '
        . (int) $loc->line . ', '
        . (int) $loc->col . ')';
}

/** @param list<string> $argExprs */
function emitIntrinsicValue(EmitEnv $env, IR\Intrinsic $op, array $argExprs): ?string
{
    return match ($op->name) {
        'stringEq#' => "({$argExprs[0]} === {$argExprs[1]})",
        'stringNe#' => "({$argExprs[0]} !== {$argExprs[1]})",
        'stringAppend#' => "({$argExprs[0]} . {$argExprs[1]})",
        'stringHead#' => '\\Moggi\\stringHead(' . $argExprs[0] . ')',
        'stringTail#' => '\\Moggi\\stringTail(' . $argExprs[0] . ')',
        'stringCons#' => "(\\IntlChar::chr({$argExprs[0]}) . {$argExprs[1]})",
        'stringCursorEnd#' => '\\Moggi\\stringCursorEnd(' . $argExprs[0] . ')',
        'stringCursorChar#' => '\\Moggi\\stringCursorChar(' . $argExprs[0] . ', ' . $argExprs[1] . ')',
        'stringCursorNext#' => '\\Moggi\\stringCursorNext(' . $argExprs[0] . ', ' . $argExprs[1] . ')',
        'stringSliceCursor#' => '\\Moggi\\stringSliceCursor(' . $argExprs[0] . ', ' . $argExprs[1] . ', ' . $argExprs[2] . ')',
        'stringCompare#' => stringCompareExpr($argExprs[0], $argExprs[1]),
        'bytesEq#' => "({$argExprs[0]} === {$argExprs[1]})",
        'bytesNe#' => "({$argExprs[0]} !== {$argExprs[1]})",
        'bytesAppend#' => "({$argExprs[0]} . {$argExprs[1]})",
        'bytesCompare#' => stringCompareExpr($argExprs[0], $argExprs[1]),
        'bytesFromString#' => $argExprs[0],
        'bytesToString#' => $argExprs[0],
        'typeableDict#' => '["typeRepOf" => static fn() => ' . $argExprs[0] . ']',
        'knownNatDict#' => '["natSing" => static fn() => ' . $argExprs[0] . ']',
        'knownSymbolDict#' => '["symbolSing" => static fn() => ' . $argExprs[0] . ']',
        'knownCharDict#' => '["charSing" => static fn() => ' . $argExprs[0] . ']',
        'natSing#' => $argExprs[0],
        'symbolSing#' => $argExprs[0],
        'charSing#' => $argExprs[0],
        // A list is a chain of ListCell objects ending in `null`, so consing and
        // taking the tail are O(1). See the class's comment in runtime.php.
        'listCons#' => '\\Moggi\\listCons(' . $argExprs[0] . ', ' . $argExprs[1] . ')',
        'listHead#' => '\\Moggi\\listHead(' . $argExprs[0] . ')',
        'listTail#' => '\\Moggi\\listTail(' . $argExprs[0] . ')',
        'listAppend#' => '\\Moggi\\listAppend(' . $argExprs[0] . ', ' . $argExprs[1] . ')',
        'listEq#' => '\\Moggi\\listEquals(' . $argExprs[0] . ', ' . $argExprs[1] . ')',
        'listNe#' => '(!\\Moggi\\listEquals(' . $argExprs[0] . ', ' . $argExprs[1] . '))',
        'listCompare#' => listCompareExpr($argExprs[0], $argExprs[1]),
        'maybeEq#' => '(' . $argExprs[0] . ' === ' . $argExprs[1] . ')',
        'maybeNe#' => '(' . $argExprs[0] . ' !== ' . $argExprs[1] . ')',
        'maybeCompare#' => maybeCompareExpr($argExprs[0], $argExprs[1]),
        'platformArgv#' => '\\Moggi\\platformArgv()',
        default => null,
    };
}
