<?php declare(strict_types=1);

namespace Moggi\Backend\Php\Naming;

use Moggi\IR\Module;

use function Moggi\Syntax\isSafeName;

/** @return array<string, true> */
function phpKeywords(): array
{
    static $keywords = null;
    if ($keywords === null) {
        $keywords = \array_fill_keys([
            '__halt_compiler', 'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch',
            'class', 'clone', 'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else',
            'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile',
            'eval', 'exit', 'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global',
            'goto', 'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'interface',
            'isset', 'list', 'match', 'namespace', 'new', 'or', 'parent', 'print', 'private', 'protected',
            'public', 'readonly', 'require', 'require_once', 'return', 'self', 'static', 'switch', 'throw',
            'trait', 'try', 'unset', 'use', 'var', 'while', 'xor', 'yield',
        ], true);
    }

    return $keywords;
}

function isPhpKeyword(string $name): bool
{
    return isset(phpKeywords()[\strtolower($name)]);
}

/**
 * Safe PHP namespace aliases for `use Foo as Alias;` lines.
 *
 * PHP rejects reserved keywords as namespace aliases and resolves aliases
 * case-insensitively, so a keyword alias or a case-insensitive duplicate is
 * renamed while the mapping stays consistent for call-site formatting.
 *
 * @param array<string, string> $aliases namespace => alias
 * @return array<string, string>
 */
function phpSafeNamespaceAliases(array $aliases): array
{
    $used = [];
    $safe = [];
    foreach ($aliases as $namespace => $alias) {
        if (!isSafeName($alias) || isPhpKeyword($alias)) {
            $base = '__ns_' . \bin2hex($alias);
        } else {
            $base = $alias;
        }

        $candidate = $base;
        $suffix = 2;
        while (isset($used[\strtolower($candidate)])) {
            $candidate = $base . '_' . $suffix;
            ++$suffix;
        }

        $used[\strtolower($candidate)] = true;
        $safe[$namespace] = $candidate;
    }

    return $safe;
}

function isPhpBuiltin(string $name): bool
{
    static $builtins = [
        'abs' => true,
        'assert' => true,
    ];

    return isset($builtins[\strtolower($name)]);
}

/**
 * PHP function name for every binding a module emits.
 *
 * PHP resolves function names case-insensitively, so a module declaring both
 * `UserError` and `userError` cannot emit both names verbatim and one of them is
 * renamed. Bindings and constructors are therefore allocated in two passes:
 * functions and instance evidence keep their base name unconditionally, and a
 * constructor only takes a suffix when its base name is taken.
 *
 * That ordering is what makes cross-module references safe. Referring modules
 * know a function's emitted name from its Moggi name alone (no shared table, no
 * artifact metadata, no dependence on whether the defining module was compiled
 * in this process); constructors are never addressed by name outside their own
 * module — they are emitted as the ADT tag form instead (see `emit_expr.php`).
 *
 * @return array<string, string>
 */
function buildPhpNameMap(Module $module): array
{
    $bindings = [];
    foreach ($module->functions as $function) {
        $bindings[$function->name] = true;
    }

    foreach ($module->instanceEvidence as $evidence) {
        $bindings[$evidence->evidenceName] = true;
        foreach ($evidence->methods as $irName) {
            $bindings[$irName] = true;
        }
    }

    $constructors = [];
    foreach ($module->data as $decl) {
        foreach ($decl->constructors as $ctor) {
            $constructors[$ctor->name] = true;
        }
    }

    $used = [];
    $map = [];
    foreach ([$bindings, $constructors] as $group) {
        $sorted = \array_keys($group);
        \sort($sorted, SORT_STRING);
        foreach ($sorted as $name) {
            if (isset($map[$name])) {
                continue;
            }
            $map[$name] = allocatePhpFunctionName($name, $used);
        }
    }

    return $map;
}

/** @param array<string, true> $used */
function allocatePhpFunctionName(string $name, array &$used): string
{
    $base = basePhpFunctionName($name);
    $candidate = $base;
    $suffix = 2;

    while (isset($used[\strtolower($candidate)])) {
        $candidate = \str_ends_with($base, '_') ? $base . $suffix : $base . '_' . $suffix;
        ++$suffix;
    }

    $used[\strtolower($candidate)] = true;

    return $candidate;
}

/**
 * A lifted lambda's IR name (`λ3`) spelled for PHP, and the only place the `λ` prefix is read.
 *
 * This is presentation, not classification: which callables take captures is
 * `FunctionKind::takesCaptures()`, and nothing semantic may be decided from a name. Keeping the
 * check here, next to the mangling it feeds, is what stops it from becoming one again.
 */
function isLiftedLambdaName(string $name): bool
{
    return \str_starts_with($name, 'λ');
}

function basePhpFunctionName(string $name): string
{
    if (isLiftedLambdaName($name)) {
        return '__lambda_' . \substr($name, \strlen('λ'));
    }

    if (isSafeName($name)) {
        return isPhpKeyword($name) || isPhpBuiltin($name) ? $name . '_' : $name;
    }

    return '__fn_' . \bin2hex($name);
}

/** @param array<string, string> $phpNames */
function phpFunctionName(string $name, array $phpNames): string
{
    if (! isset($phpNames[$name])) {
        throw new \RuntimeException("missing php name mapping for `{$name}`");
    }

    return $phpNames[$name];
}

function mangleVar(string $name): string
{
    if ($name === '') {
        return '_';
    }

    if (isSafeName($name) && ! isPhpReservedVariable($name)) {
        return $name;
    }

    return '_v_' . \bin2hex($name);
}

/**
 * The alias an imported namespace is carried under.
 *
 * `use Data\List as List;` does not parse: an import alias may not be a
 * reserved word, though the namespace it names may. The plan publishes this
 * same spelling as `moduleAsNames`, so the `use` line and every reference to
 * the imported module agree.
 */
function phpNamespaceAlias(string $name): string
{
    if (! isSafeName($name)) {
        return '_m_' . \bin2hex($name);
    }

    return isPhpKeyword($name) ? $name . '_' : $name;
}

/**
 * Names PHP itself owns. `$this` cannot be a parameter or a local, and the
 * superglobals are the runtime's, so a Moggi binder spelled like one takes the
 * escape spelling. Java reserves `this` too and the JVM backend escapes it; the
 * names here are the ones PHP would accept as text and then reject or capture.
 */
function isPhpReservedVariable(string $name): bool
{
    static $reserved = null;
    $reserved ??= \array_fill_keys([
        'this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE',
        '_SESSION', '_REQUEST', '_ENV', 'http_response_header',
    ], true);

    return isset($reserved[$name]);
}

/**
 * A PHP single-quoted string literal for `$value`.
 *
 * Only `\` and `'` are special between single quotes. A constructor tag is a
 * Moggi name and a prime is part of that alphabet (`data Foo' = Foo' Int`), so
 * an unescaped tag ends the literal early and the emitted file does not parse.
 */
function phpSingleQuoted(string $value): string
{
    return "'" . \addcslashes($value, "\\'") . "'";
}

/** PHP variable for an IR temp. Prefixed so it cannot clash with locals like `t3`. */
function phpTemp(int $id): string
{
    return '$__t' . $id;
}
