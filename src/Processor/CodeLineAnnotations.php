<?php

declare(strict_types=1);

namespace YiiPress\Processor;

use YiiPress\Highlighter;

/**
 * @internal
 */
final class CodeLineAnnotations
{
    private const array MARKERS = [
        'highlight' => 'highlighted',
        'focus' => 'focused',
        '++' => 'added',
        '--' => 'removed',
    ];

    public static function render(
        Highlighter $highlighter,
        ?string $theme,
        string $language,
        string $ranges,
        string $escaped,
    ): ?string {
        if ($ranges === '' && !str_contains($escaped, '[!code ')) {
            return null;
        }

        $source = html_entity_decode($escaped, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $newline = str_ends_with($source, "\n");
        $lines = explode("\n", $newline ? substr($source, 0, -1) : $source);
        $states = [];
        $focused = false;
        $unescaped = false;
        foreach ($lines as $index => $line) {
            if (!preg_match(
                '~(?:^|\h+)(?://|#)\h*(\\\\?)\[!code (highlight|focus|\+\+|--)\]\h*$~Du',
                $line,
                $match,
                PREG_OFFSET_CAPTURE,
            )) {
                continue;
            }
            if ($match[1][0] !== '') {
                // A backslash before the opening bracket quotes the marker, even inside multiline strings.
                $lines[$index] = substr_replace($line, '', $match[1][1], 1);
                $unescaped = true;
                continue;
            }

            $marker = $match[2][0];
            $lines[$index] = substr($line, 0, $match[0][1]);
            $states[$index][] = self::MARKERS[$marker];
            $focused = $focused || $marker === 'focus';
        }

        if ($states === [] && $ranges === '' && !$unescaped) {
            return null;
        }

        // Highlight the whole block so multiline comments and strings keep their syntax context.
        $clean = implode("\n", $lines) . ($newline ? "\n" : '');
        $html = $highlighter->highlight($clean, $language, $theme);
        [$pre, $tokens] = self::splitHighlightedLines($html);
        $count = count($lines);
        $changes = self::rangeChanges($ranges, $count);
        $active = 0;
        $output = $pre . ($focused ? ' class="has-focused-lines" tabindex="0"' : '') . '><code>';
        foreach ($lines as $index => $line) {
            $token = $tokens[$index] ?? '';
            // Preserve exact copy text even if a different native formatter changes line boundaries.
            if (
                substr_count($token, '<span ') !== substr_count($token, '</span>')
                || html_entity_decode(strip_tags($token), ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $line
            ) {
                $token = htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            $active += $changes[$index] ?? 0;
            $classes = $states[$index] ?? [];
            if ($active > 0 && !in_array('highlighted', $classes, true)) {
                $classes[] = 'highlighted';
            }
            $attributes = $classes === [] ? '' : ' role="group" aria-label="Line ' . ($index + 1)
                . ', ' . implode(', ', $classes) . '"';
            $output .= '<span class="code-line' . ($classes === [] ? '' : ' ' . implode(' ', $classes))
                . '"' . $attributes . '>' . $token . '</span>';
            if ($index + 1 < $count || $newline) {
                $output .= "\n";
            }
        }

        return $output . '</code></pre>';
    }

    /**
     * Count overlapping ranges in one pass without expanding them into line lists.
     *
     * @return array<int, int>
     */
    private static function rangeChanges(string $ranges, int $count): array
    {
        $changes = [];
        foreach (explode(',', $ranges) as $range) {
            $bounds = explode('-', $range);
            $first = (int) $bounds[0];
            $last = min($count, (int) ($bounds[1] ?? $first));
            if ($first > 0 && $first <= $last) {
                $changes[$first - 1] = ($changes[$first - 1] ?? 0) + 1;
                $changes[$last] = ($changes[$last] ?? 0) - 1;
            }
        }

        return $changes;
    }

    /**
     * @return array{string, list<string>}
     */
    private static function splitHighlightedLines(string $html): array
    {
        $start = strpos($html, ">\n");
        $end = strrpos($html, '</pre>');
        $pre = '<pre';
        $tokens = [];
        if (str_starts_with($html, '<pre ') && $start !== false && $end !== false) {
            $pre = substr($html, 0, $start);
            // Syntect emits independent spans per line, with the newline inside the last span.
            $body = substr($html, $start + 2, $end - $start - 2);
            $tokens = explode("\n", str_replace("\n</span>", "</span>\n", $body));
        }

        return [$pre, $tokens];
    }
}
