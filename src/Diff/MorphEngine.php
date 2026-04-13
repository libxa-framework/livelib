<?php

declare(strict_types=1);

namespace Libxa\LiveLib\Diff;

/**
 * Server-side HTML diff engine for LiveLib.
 *
 * Computes the minimum set of patches to transform one HTML snapshot into
 * another.  When the component's template contains elements with
 * data-ll-id="…" attributes, only those blocks are diff'd individually.
 * Otherwise the whole component HTML is replaced.
 *
 * This is a deliberate trade-off: granular diffs are faster and preserve
 * focus / scroll position, but the full-replace fallback is always safe.
 */
class MorphEngine
{
    /**
     * Compute patch operations to transform $old HTML into $new HTML.
     *
     * @param  string $old  Current HTML (as rendered last time).
     * @param  string $new  Newly rendered HTML.
     * @return array<int, array{op: string, ...}>  Empty = no change.
     */
    public static function diff(string $old, string $new): array
    {
        // Fast path — nothing changed
        if ($old === $new) {
            return [];
        }

        $oldBlocks = static::extractBlocks($old);
        $newBlocks = static::extractBlocks($new);

        // No keyed blocks at all — full replace
        if (empty($oldBlocks) && empty($newBlocks)) {
            return [['op' => 'replace_all', 'html' => $new]];
        }

        $patches = [];

        foreach ($newBlocks as $id => $html) {
            if (! isset($oldBlocks[$id])) {
                $patches[] = ['op' => 'append', 'target_id' => $id, 'html' => $html];
            } elseif ($oldBlocks[$id] !== $html) {
                $patches[] = ['op' => 'replace', 'target_id' => $id, 'html' => $html];
            }
        }

        foreach ($oldBlocks as $id => $_) {
            if (! isset($newBlocks[$id])) {
                $patches[] = ['op' => 'remove', 'target_id' => $id];
            }
        }

        // If we found keyed blocks but couldn't produce granular patches
        // (e.g. only the wrapper changed), fall back to full replace.
        if (empty($patches)) {
            return [['op' => 'replace_all', 'html' => $new]];
        }

        return $patches;
    }

    // ── Private helpers ───────────────────────────────────────────────────

    /**
     * Extract all elements that carry a data-ll-id attribute.
     *
     * @return array<string, string>  id → outer-HTML
     */
    protected static function extractBlocks(string $html): array
    {
        $blocks  = [];
        $pattern = '/<([a-z][a-z0-9-]*)\b[^>]*\bdata-ll-id=["\']([^"\']+)["\'][^>]*>/i';

        preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as $idx => $match) {
            $tag   = $matches[1][$idx][0];
            $id    = $matches[2][$idx][0];
            $start = (int) $match[1];

            $outer = static::extractOuterElement($html, $start, $tag);
            if ($outer !== null) {
                $blocks[$id] = $outer;
            }
        }

        return $blocks;
    }

    /**
     * Extract the full outer HTML of an element starting at $offset.
     *
     * Handles nested elements of the same tag by tracking depth.
     * Returns null on malformed input (unclosed tags etc.).
     */
    protected static function extractOuterElement(
        string $html,
        int    $offset,
        string $tag
    ): ?string {
        $len       = strlen($html);
        $depth     = 0;
        $pos       = $offset;
        $openPat   = '/<' . preg_quote($tag, '/') . '[\s>\/]/i';
        $closePat  = '/<\/' . preg_quote($tag, '/') . '\s*>/i';

        while ($pos < $len) {
            // Find next opening and closing tag from current position
            preg_match($openPat, $html, $openM, PREG_OFFSET_CAPTURE, $pos);
            preg_match($closePat, $html, $closeM, PREG_OFFSET_CAPTURE, $pos);

            $nextOpen  = isset($openM[0])  ? (int) $openM[0][1]  : PHP_INT_MAX;
            $nextClose = isset($closeM[0]) ? (int) $closeM[0][1] : PHP_INT_MAX;

            if ($nextClose === PHP_INT_MAX) {
                // No closing tag — malformed HTML, bail safely
                break;
            }

            if ($nextOpen < $nextClose && $nextOpen !== $offset) {
                // We stepped into a nested element of the same type
                $depth++;
                $pos = $nextOpen + 1;
            } else {
                if ($depth === 0) {
                    $closeEnd = $nextClose + strlen($closeM[0][0]);
                    return substr($html, $offset, $closeEnd - $offset);
                }
                $depth--;
                $pos = $nextClose + 1;
            }
        }

        return null;
    }
}