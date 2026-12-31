<?php
declare(strict_types=1);

namespace Align\Docs;

/**
 * 2.39.0 The fill-in blanks of a written document: the bracketed prompts Align's templates leave for the MSP, such as
 * "[name, title]", "[date]" or "[technology, configuration, procedure and who performs it]". A blank is a bracketed
 * run of 1-120 characters with no bracket or line break inside (so for "[plan, e.g. kept at [location]]" the inner
 * "[location]" is found first), except a plain number like "[1]", which is a citation. The editor's panel
 * (public/assets/docs.js, BLANK) uses the same rule on the editor's text, so the counts agree.
 *
 * 2.56.0 The approval block's lines (approval()) aren't counted: signing fills them in.
 *
 * Only text is read: tags and attribute values are never blanks. Also walks a body's text with what comes before and
 * after each piece in its paragraph (texts()), which Docs\Facts uses to fill blanks by their label.
 *
 * Security assumptions: $html is a body saved through Docs\Html::clean (or a template about to be cleaned); libxml
 * reads it only for its structure (LIBXML_NONET, errors suppressed and the previous mode put back), nothing is
 * fetched, and only text node values are changed, so libxml escapes whatever is written back.
 */
final class Blanks
{
    /** One blank (same rule as BLANK in docs.js). */
    public const PATTERN = '/\[[^\[\]\r\n]{1,120}\]/u';

    /** 2.56.0 The word in the templates' own instruction ("Replace every [bracketed] item"): not a blank. */
    private const PROMPT = '/^\[(bracketed|brackets?)\]$/i';

    /** The elements a label and its blank must share: the blank's nearest one of these. */
    private const BLOCKS = ['p', 'li', 'h1', 'h2', 'h3', 'h4', 'blockquote', 'pre', 'td', 'th', 'div'];

    /** How many blanks $html still has (0 for an empty body or an uploaded file's empty body). */
    public static function count(?string $html): int
    {
        if ($html === null || trim($html) === '' || !str_contains($html, '[')) {
            return 0;
        }
        $text = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/li|\/h\d|\/td|\/th|\/blockquote|\/pre|\/div)\b[^>]*>/i', "\n", $html) ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return self::countText($text, fn() => SignBlock::find($html) !== null);
    }

    /** 2.58.0 Whether $html has a blank left: count() > 0, without reading the document's structure unless the only ones are in an approval block. */
    public static function any(string $html): bool
    {
        $text = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/li|\/h\d|\/td|\/th|\/blockquote|\/pre|\/div)\b[^>]*>/i', "\n", $html) ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return self::countText($text) > 0 || self::count($html) > 0;
    }

    /** How many blanks plain $text has; $block (2.56.0) says whether signing will find its approval block. */
    public static function countText(string $text, ?callable $block = null): int
    {
        if (!preg_match_all(self::PATTERN, $text, $m, PREG_OFFSET_CAPTURE)) {
            return 0;
        }
        $signed = self::approval($text);
        if ($signed && $block && !$block()) {
            $signed = [];
        }
        return count(array_filter($m[0], fn($b) => !preg_match('/^\[\d+\]$/', $b[0]) && !preg_match(self::PROMPT, $b[0])
            && !array_any($signed, fn($r) => $b[1] >= $r[0] && $b[1] < $r[1])));
    }

    /**
     * 2.56.0 The lines of plain $text that signing fills in, as [start, end] offsets: the last approval block's name line
     * ("Approved by: [name, title]", still blank), its date and its next review date, when the block's lines after the name
     * hold a blank "Signature:". They aren't blanks for anyone to fill. The same rule as approval() in docs.js; count()
     * also asks SignBlock::find, so nothing is left out that signing wouldn't fill.
     */
    public static function approval(string $text): array
    {
        $lines = [];
        $at = 0;
        foreach (preg_split('/(\n|\s+[·—]\s+(?=[^:\n\[\]]{1,60}:))/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $part) {
            $t = preg_replace('/^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/u', '', $part) ?? '';
            if ($i % 2 === 0 && $t !== '') {
                $lines[] = [$at, $at + strlen($part), $t];
            }
            $at += strlen($part);
        }
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if (!preg_match('/^([^:]{1,60}):\s*(\[[^\]]{0,120}\]|_{3,}|)$/u', $lines[$i][2], $m)
                || in_array(mb_strtolower(trim($m[1])), SignBlock::NOT_APPROVER, true)
                || !preg_match('/\b(' . SignBlock::APPROVER . ')\b/iu', $m[1])) {
                continue;
            }
            $out = ['name' => [$lines[$i][0], $lines[$i][1]]];
            $signed = false;
            for ($j = $i + 1; $j < min(count($lines), $i + 12) && preg_match(SignBlock::LINE, $lines[$j][2]); $j++) {
                if (preg_match('/^signature\s*:\s*(.*)$/iu', $lines[$j][2], $k)) {
                    if ($signed || !preg_match('/^(\[[^\]]*\]|_{3,}|)$/u', $k[1])) {
                        break;
                    }
                    $signed = true;
                } elseif (preg_match('/^(date|next review|re-review)\b/i', $lines[$j][2], $k)) {
                    // one date and one review date: the block has no more, a later "Date:" is someone else's
                    $out[strtolower($k[1]) === 'date' ? 'date' : 'review'] ??= [$lines[$j][0], $lines[$j][1]];
                }
            }
            if ($signed) {
                return array_values($out);
            }
        }
        return [];
    }

    /**
     * Calls $fn(DOMText $node, string $before, string $after) for each text node of $html in document order, where
     * $before / $after are the text of the same paragraph (nearest BLOCKS element) before / after the node. $fn may
     * change $node->nodeValue (plain text; libxml escapes it). Returns the body re-serialized, which the caller cleans
     * again before storing (Html::clean), or $html unchanged when nothing was changed or it couldn't be read.
     */
    public static function texts(string $html, callable $fn): string
    {
        if (trim($html) === '') {
            return $html;
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body><div id="__blanks">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('__blanks');
        if (!$root) {
            return $html;
        }
        // Group the text nodes by their paragraph, so each one knows the text around it there
        $groups = [];
        $order = [];
        foreach ((new \DOMXPath($doc))->query('.//text()', $root) as $t) {
            $block = $root;
            for ($p = $t->parentNode; $p && $p !== $root; $p = $p->parentNode) {
                if ($p instanceof \DOMElement && in_array(strtolower($p->tagName), self::BLOCKS, true)) {
                    $block = $p;
                    break;
                }
            }
            $key = $block->getNodePath(); // (not spl_object_id: libxml's node wrappers are freed and their ids reused)
            $groups[$key][] = $t;
            $order[] = [$key, count($groups[$key]) - 1];
        }
        $changed = false;
        foreach ($order as [$key, $i]) {
            $nodes = $groups[$key];
            $before = implode('', array_map(fn($n) => $n->nodeValue, array_slice($nodes, 0, $i)));
            $after = implode('', array_map(fn($n) => $n->nodeValue, array_slice($nodes, $i + 1)));
            $was = $nodes[$i]->nodeValue;
            $fn($nodes[$i], $before, $after);
            $changed = $changed || $nodes[$i]->nodeValue !== $was;
        }
        if (!$changed) {
            return $html;
        }
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }
        return trim($out);
    }
}
