<?php declare(strict_types=1);

namespace Moggi\Backend\Php\Codegen;


/**
 * A host int literal. PHP reads `-9223372036854775808` as a float (the minus
 * applies to a positive literal that does not fit), so `minBound` is spelled
 * out.
 */
function emitIntLiteral(int $value): string
{
    return $value === \PHP_INT_MIN ? '\\PHP_INT_MIN' : (string) $value;
}

function formatDoubleLiteral(float $value): string
{
    if (\is_nan($value)) {
        return 'NAN';
    }

    if (\is_infinite($value)) {
        return $value < 0 ? '-INF' : 'INF';
    }

    $text = \sprintf('%.17G', $value);

    return \str_contains($text, '.') || \str_contains($text, 'E') || \str_contains($text, 'e')
        ? $text
        : $text . '.0';
}

/**
 * A PHP double-quoted string whose bytes are the literal's bytes.
 *
 * JSON escapes are not PHP escapes: `\u001b` stays six characters inside
 * double quotes, and a bare `$` interpolates. Control characters take PHP's
 * `\u{…}` form (which is one character), everything else is written as itself,
 * so UTF-8 text passes through unchanged.
 */
function exportStringLiteral(string $value): string
{
    $out = '"';
    $length = \strlen($value);
    for ($i = 0; $i < $length; ++$i) {
        $byte = $value[$i];
        $out .= match (true) {
            $byte === '"' => '\\"',
            $byte === '\\' => '\\\\',
            $byte === '$' => '\\$',
            $byte === "\n" => '\\n',
            $byte === "\r" => '\\r',
            $byte === "\t" => '\\t',
            \ord($byte) < 0x20 || \ord($byte) === 0x7f => '\\u{' . \dechex(\ord($byte)) . '}',
            default => $byte,
        };
    }

    return $out . '"';
}

