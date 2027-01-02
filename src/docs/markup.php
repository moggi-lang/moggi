<?php declare(strict_types=1);

namespace Moggi\Docs;

function escapeHtml(string $text): string
{
    return \htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Render a module's Haddock description: leading header fields as a table, the
 * rest as ordinary doc markup.
 *
 * @param array<string, string> $linkTargets module-qualified name => href
 * @param ?array<string, ?string> $suffixIndex precomputed qualified link suffix map
 */
function renderModuleDocMarkup(string $text, array $linkTargets = [], ?array $suffixIndex = null): string
{
    $suffixIndex ??= qualifiedLinkSuffixIndex($linkTargets);
    [$fields, $description] = splitModuleHeaderFields($text);
    $html = [];

    if ($fields !== []) {
        $rows = '';
        foreach ($fields as $label => $value) {
            if ($label === 'Module') {
                continue;
            }
            $rows .= '<tr><th>' . escapeHtml($label) . '</th><td>'
                . \nl2br(escapeHtml($value)) . '</td></tr>';
        }
        if ($rows !== '') {
            $html[] = '<table class="module-info"><tbody>' . $rows . '</tbody></table>';
        }
    }

    if (\trim($description) !== '') {
        $html[] = renderDocMarkup($description, $linkTargets, $suffixIndex);
    }

    return \implode("\n", $html);
}

/**
 * Split the Haddock module header fields (`Module :`, `License :`, …) from the
 * module description that follows them.
 *
 * @return array{0: array<string, string>, 1: string}
 */
function splitModuleHeaderFields(string $text): array
{
    $lines = \explode("\n", \str_replace(["\r\n", "\r"], "\n", $text));
    $count = \count($lines);
    $known = [
        'Module',
        'Description',
        'Copyright',
        'License',
        'Licence',
        'SPDX-License-Identifier',
        'Maintainer',
        'Stability',
        'Portability',
    ];
    $fields = [];
    $i = 0;

    while ($i < $count && \trim($lines[$i]) === '') {
        ++$i;
    }

    while ($i < $count) {
        $saved = $i;
        while ($i < $count && \trim($lines[$i]) === '') {
            ++$i;
        }
        if ($i >= $count) {
            $i = $saved;

            break;
        }
        if (\preg_match('/^\s*([A-Za-z][A-Za-z-]*)\s*:\s*(.*)$/', $lines[$i], $match) !== 1
            || ! \in_array($match[1], $known, true)
        ) {
            $i = $saved;

            break;
        }

        $label = $match[1];
        $value = \trim($match[2]);
        ++$i;
        while ($i < $count
            && \trim($lines[$i]) !== ''
            && \preg_match('/^\s+/', $lines[$i]) === 1
            && \preg_match('/^\s*[A-Za-z][A-Za-z-]*\s*:\s*/', $lines[$i]) !== 1
        ) {
            $value .= ($value === '' ? '' : "\n") . \trim($lines[$i]);
            ++$i;
        }
        $fields[$label] = $value;
    }

    return [$fields, \implode("\n", \array_slice($lines, $i))];
}

/**
 * Render the doc-comment markup subset: paragraphs, lists, code, emphasis, links.
 *
 * @param array<string, string> $linkTargets module-qualified name => href
 * @param ?array<string, ?string> $suffixIndex precomputed qualified link suffix map
 */
function renderDocMarkup(string $text, array $linkTargets = [], ?array $suffixIndex = null): string
{
    $suffixIndex ??= qualifiedLinkSuffixIndex($linkTargets);
    $text = \trim(\str_replace(["\r\n", "\r"], "\n", $text));
    if ($text === '') {
        return '';
    }

    $lines = \explode("\n", $text);
    $count = \count($lines);
    $html = [];
    $i = 0;

    while ($i < $count) {
        while ($i < $count && \trim($lines[$i]) === '') {
            ++$i;
        }
        if ($i >= $count) {
            break;
        }

        if (\preg_match('/^\s*>(?: ?)(.*)$/', $lines[$i], $match) === 1) {
            $code = [];
            while ($i < $count && \preg_match('/^\s*>(?: ?)(.*)$/', $lines[$i], $match) === 1) {
                $code[] = $match[1];
                ++$i;
            }
            $html[] = '<pre class="code-block">' . escapeHtml(\implode("\n", $code)) . '</pre>';

            continue;
        }

        if (\preg_match('/^@since\s+(\S+)\s*$/', \trim($lines[$i]), $match) === 1) {
            $html[] = '<p class="since"><em>Since:</em> ' . escapeHtml($match[1]) . '</p>';
            ++$i;

            continue;
        }

        if (\preg_match('/^\s*([*-])\s+(.*)$/', $lines[$i], $match) === 1) {
            $marker = $match[1];
            $items = [];
            while ($i < $count) {
                $beforeBlank = $i;
                while ($i < $count && \trim($lines[$i]) === '') {
                    ++$i;
                }
                if ($i >= $count) {
                    --$i;

                    break;
                }
                if (\preg_match('/^\s*' . \preg_quote($marker, '/') . '\s+(.*)$/', $lines[$i], $itemMatch) !== 1) {
                    $i = $beforeBlank;

                    break;
                }
                $itemLines = [$itemMatch[1]];
                ++$i;
                while ($i < $count
                    && \trim($lines[$i]) !== ''
                    && \preg_match('/^\s*([*-])\s+/', $lines[$i]) !== 1
                ) {
                    $itemLines[] = $lines[$i];
                    ++$i;
                }
                $items[] = '<li>' . renderInlineMarkup(\implode("\n", $itemLines), $linkTargets, false, $suffixIndex) . '</li>';

                $afterItem = $i;
                while ($i < $count && \trim($lines[$i]) === '') {
                    ++$i;
                }
                if ($i >= $count) {
                    break;
                }
                if (\preg_match('/^\s*' . \preg_quote($marker, '/') . '\s+/', $lines[$i]) !== 1) {
                    $i = $afterItem;

                    break;
                }
            }
            $html[] = '<ul>' . \implode('', $items) . '</ul>';

            continue;
        }

        $paragraphLines = [];
        while ($i < $count && \trim($lines[$i]) !== '') {
            $paragraphLines[] = $lines[$i];
            ++$i;
        }
        $paragraph = \trim(\implode("\n", $paragraphLines));
        $html[] = '<p>' . renderInlineMarkup($paragraph, $linkTargets, false, $suffixIndex) . '</p>';
    }

    return \implode("\n", $html);
}

/**
 * @param array<string, string> $linkTargets
 * @param ?array<string, ?string> $suffixIndex precomputed qualified link suffix map
 */
function renderInlineMarkup(string $text, array $linkTargets, bool $inCode = false, ?array $suffixIndex = null): string
{
    $suffixIndex ??= qualifiedLinkSuffixIndex($linkTargets);
    $out = '';
    $len = \strlen($text);
    $i = 0;
    $noClose = [];

    while ($i < $len) {
        $ch = $text[$i];

        if ($ch === "\n") {
            $noClose = [];
            $out .= "\n";
            ++$i;

            continue;
        }

        if ($ch === '\\' && $i + 1 < $len) {
            $out .= escapeHtml($text[$i + 1]);
            $i += 2;

            continue;
        }

        if (! $inCode && $ch === '{' && $i + 1 < $len && $text[$i + 1] === '@') {
            $end = \strpos($text, '}', $i + 2);
            if ($end !== false) {
                $inner = \substr($text, $i + 2, $end - $i - 2);
                if (\str_starts_with($inner, 'code ')) {
                    $inner = \substr($inner, 5);
                } else {
                    $inner = \ltrim($inner, '@');
                }
                $out .= '<code>' . escapeHtml($inner) . '</code>';
                $i = $end + 1;

                continue;
            }
        }

        if (! $inCode && $ch === '@') {
            $end = findInlineDelimiterOnLine($text, '@', $i + 1, $noClose);
            if ($end !== false && $end > $i + 1) {
                $mono = \substr($text, $i + 1, $end - $i - 1);
                $out .= '<code>' . renderInlineMarkup($mono, $linkTargets, true, $suffixIndex) . '</code>';
                $i = $end + 1;

                continue;
            }
        }

        if (! $inCode && $ch === '"') {
            $end = findInlineDelimiterOnLine($text, '"', $i + 1, $noClose);
            if ($end !== false) {
                $link = \substr($text, $i + 1, $end - $i - 1);
                $href = resolveDocLink($link, $linkTargets);
                if ($href !== null) {
                    $label = \str_contains($link, '#') ? \explode('#', $link, 2)[1] : $link;
                    $out .= '<a href="' . escapeHtml($href) . '">' . escapeHtml($label) . '</a>';
                } else {
                    $out .= '"' . escapeHtml($link) . '"';
                }
                $i = $end + 1;

                continue;
            }
        }

        if (! $inCode && $ch === '[') {
            $closeLabel = \strpos($text, '](', $i + 1);
            if ($closeLabel !== false
                && ! \str_contains(\substr($text, $i + 1, $closeLabel - $i - 1), "\n")
            ) {
                $urlStart = $closeLabel + 2;
                $urlEnd = \strpos($text, ')', $urlStart);
                if ($urlEnd !== false) {
                    $url = \trim(\substr($text, $urlStart, $urlEnd - $urlStart));
                    if ($url !== '' && \preg_match('/\s/', $url) !== 1 && \preg_match('~^(?:https?|ftp)://~i', $url) === 1) {
                        $label = \substr($text, $i + 1, $closeLabel - $i - 1);
                        $out .= '<a href="' . escapeHtml($url) . '">'
                            . renderInlineMarkup($label, $linkTargets, $inCode, $suffixIndex) . '</a>';
                        $i = $urlEnd + 1;

                        continue;
                    }
                }
            }
        }

        if (! $inCode && $ch === '<') {
            $end = \strpos($text, '>', $i + 1);
            if ($end !== false) {
                $inner = \substr($text, $i + 1, $end - $i - 1);
                if (\preg_match('~^(?:https?|ftp)://\S+$~i', $inner) === 1) {
                    $out .= '<a href="' . escapeHtml($inner) . '">' . escapeHtml($inner) . '</a>';
                    $i = $end + 1;

                    continue;
                }
            }
        }

        if (! $inCode && $ch === '/' && $i + 1 < $len && $text[$i + 1] !== '/') {
            $end = findInlineDelimiterOnLine($text, '/', $i + 1, $noClose);
            if ($end !== false && $end > $i + 1) {
                $inner = \substr($text, $i + 1, $end - $i - 1);
                $out .= '<em>' . renderInlineMarkup($inner, $linkTargets, $inCode, $suffixIndex) . '</em>';
                $i = $end + 1;

                continue;
            }
        }

        if (! $inCode && $ch === '_' && $i + 1 < $len && $text[$i + 1] === '_') {
            $end = \strpos($text, '__', $i + 2);
            if ($end !== false && ! \str_contains(\substr($text, $i + 2, $end - $i - 2), "\n")) {
                $inner = \substr($text, $i + 2, $end - $i - 2);
                $out .= '<strong>' . renderInlineMarkup($inner, $linkTargets, $inCode, $suffixIndex) . '</strong>';
                $i = $end + 2;

                continue;
            }
        }

        if (! $inCode && $ch === '^') {
            $end = findInlineDelimiterOnLine($text, '^', $i + 1, $noClose);
            if ($end !== false) {
                $inner = \substr($text, $i + 1, $end - $i - 1);
                $out .= '<sup>' . renderInlineMarkup($inner, $linkTargets, $inCode, $suffixIndex) . '</sup>';
                $i = $end + 1;

                continue;
            }
        }

        if ($ch === "'" || $ch === '`') {
            $end = findInlineDelimiterOnLine($text, $ch, $i + 1, $noClose);
            if ($end !== false) {
                $ident = \substr($text, $i + 1, $end - $i - 1);
                if (isMarkupIdentifier($ident)) {
                    $out .= renderIdentifierMarkup($ident, $linkTargets, $inCode, $suffixIndex);
                    $i = $end + 1;

                    continue;
                }
            }
        }

        if (! $inCode && $ch === '#' && \preg_match('/\G#([A-Za-z0-9_.-]+)#/', $text, $match, 0, $i) === 1) {
            $out .= '<span id="' . escapeHtml($match[1]) . '"></span>';
            $i += \strlen($match[0]);

            continue;
        }

        $out .= escapeHtml($ch);
        ++$i;
    }

    return $out;
}

function isMarkupIdentifier(string $ident): bool
{
    if ($ident === '') {
        return false;
    }
    if (\preg_match("/^[A-Za-z_][A-Za-z0-9_.#()']*$/", $ident) === 1) {
        return true;
    }

    return \preg_match('~^[!#$%&*+./<=>?@\x5c^|\~:-]+$~', $ident) === 1;
}

/**
 * @param array<string, string> $linkTargets
 * @param ?array<string, ?string> $suffixIndex precomputed qualified link suffix map
 */
function renderIdentifierMarkup(string $ident, array $linkTargets, bool $inCode, ?array $suffixIndex = null): string
{
    $href = $linkTargets[$ident] ?? $linkTargets[qualifiedNameFromIdent($ident, $linkTargets, $suffixIndex)] ?? null;
    $code = $inCode ? escapeHtml($ident) : '<code>' . escapeHtml($ident) . '</code>';

    if ($href !== null) {
        return '<a href="' . escapeHtml($href) . '">' . $code . '</a>';
    }

    return $code;
}

/**
 * Find a closing delimiter on the current line, reusing a failed search.
 *
 * @param array<string, bool> $noClose
 */
function findInlineDelimiterOnLine(string $text, string $delimiter, int $start, array &$noClose): int|false
{
    if (isset($noClose[$delimiter])) {
        return false;
    }
    $end = findInlineDelimiter($text, $delimiter, $start);
    if ($end === false) {
        $noClose[$delimiter] = true;
    }

    return $end;
}

/** Find a single-character delimiter before the end of the current line, ignoring escaped ones. */
function findInlineDelimiter(string $text, string $delimiter, int $start): int|false
{
    $newline = \strpos($text, "\n", $start);
    $limit = $newline === false ? \strlen($text) : $newline;
    if ($delimiter === '' || $start >= $limit) {
        return false;
    }
    $backslashes = 0;
    for ($k = $start - 1; $k >= 0 && $text[$k] === '\\'; --$k) {
        ++$backslashes;
    }
    for ($pos = $start; $pos < $limit; ++$pos) {
        $ch = $text[$pos];
        if ($ch === $delimiter && $backslashes % 2 === 0) {
            return $pos;
        }
        if ($ch === '\\') {
            ++$backslashes;
        } else {
            $backslashes = 0;
        }
    }

    return false;
}

/** @param array<string, string> $linkTargets */
function resolveDocLink(string $link, array $linkTargets): ?string
{
    if (isset($linkTargets[$link])) {
        return $linkTargets[$link];
    }

    if (\str_contains($link, '#')) {
        [$module, $anchor] = \explode('#', $link, 2);
        $moduleHref = modulePageName($module);
        if (\str_contains($anchor, '.')) {
            [$parent, $name] = \explode('.', $anchor, 2);
            $id = entityAnchorId($module, $name, 'ctor', $parent);
        } else {
            $id = entityAnchorId($module, $anchor, null, null);
        }

        return $moduleHref . '#' . $id;
    }

    if (\str_contains($link, '.')) {
        return modulePageName($link);
    }

    return null;
}

/**
 * Precompute the suffix matches `qualifiedNameFromIdent()` used to scan for.
 *
 * A key matches the full key and every dot-separated suffix of it. A null
 * value records a suffix that matches more than one key; a missing key
 * records no match.
 *
 * @param array<string, string> $linkTargets
 * @return array<string, ?string>
 */
function qualifiedLinkSuffixIndex(array $linkTargets): array
{
    $index = [];
    $record = static function (string $ident, string $key) use (&$index): void {
        if (! \array_key_exists($ident, $index)) {
            $index[$ident] = $key;
        } elseif ($index[$ident] !== $key) {
            $index[$ident] = null;
        }
    };
    foreach (\array_keys($linkTargets) as $key) {
        $record($key, $key);
        $offset = 0;
        while (($dot = \strpos($key, '.', $offset)) !== false) {
            $suffix = \substr($key, $dot + 1);
            if ($suffix !== '') {
                $record($suffix, $key);
            }
            $offset = $dot + 1;
        }
    }

    return $index;
}

/**
 * @param array<string, string> $linkTargets
 * @param ?array<string, ?string> $suffixIndex precomputed qualified link suffix map
 */
function qualifiedNameFromIdent(string $ident, array $linkTargets, ?array $suffixIndex = null): string
{
    $suffixIndex ??= qualifiedLinkSuffixIndex($linkTargets);
    $match = $suffixIndex[$ident] ?? null;

    return $match ?? $ident;
}

function anchorId(string $module, string $name): string
{
    $raw = $module . '.' . $name;

    return 'v-' . (\preg_replace('/[^A-Za-z0-9._-]+/', '_', $raw) ?? $raw);
}

function entityAnchorId(
    string $module,
    string $name,
    ?string $declKind = null,
    ?string $parentName = null,
): string {
    if ($declKind === 'ctor' && $parentName !== null && $parentName !== '') {
        return anchorId($module, $parentName . '.' . $name);
    }

    return anchorId($module, $name);
}
