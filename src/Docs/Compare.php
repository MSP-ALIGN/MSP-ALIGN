<?php
declare(strict_types=1);

namespace Align\Docs;

/**
 * 2.59.0 What changed between two texts of a document, for people: paragraph by paragraph (headings, list items and paragraphs), and
 * word by word inside a paragraph that was reworded. Formatting isn't compared, only words and where links lead.
 *
 * Security assumptions: both texts are cleaned HTML (Html::clean); only their words are used, and every one is escaped again here. The
 * tags in the result are this class's own (h3 to h5, p, ins, del, span).
 */
final class Compare
{
    /** Most paragraphs compared one by one; past that, everything between the same start and end counts as replaced. */
    private const MOST = 3000;

    /** Unchanged paragraphs kept around a change. */
    private const AROUND = 1;

    /** Most word pairs compared for one page (a few seconds at the very most). */
    private const WORK = 12_000_000;

    /** How many are left. */
    private static int $left = 0;

    /** The two texts as one list with the changes marked: ['html', 'added' (paragraphs), 'removed', 'changed']. */
    public static function html(string $old, string $new): array
    {
        self::$left = self::WORK;
        $a = self::blocks($old);
        $b = self::blocks($new);
        $ops = self::diff(array_column($a, 1), array_column($b, 1), self::MOST);
        $out = [];
        $n = ['added' => 0, 'removed' => 0, 'changed' => 0];
        for ($i = 0; $i < count($ops); $i++) {
            [$op, $x, $y] = $ops[$i];
            if ($op === '=') {
                $out[] = [false, self::tag($b[$y][0], e($b[$y][1]))];
                continue;
            }
            // a run of removed and then added paragraphs: pair them up in order, and show a reworded one word by word
            $del = $add = [];
            for (; $i < count($ops) && $ops[$i][0] !== '='; $i++) {
                $ops[$i][0] === '-' ? $del[] = $a[$ops[$i][1]] : $add[] = $b[$ops[$i][2]];
            }
            $i--;
            foreach ($add as $k => $new1) {
                $was = $del[$k] ?? null;
                $words = $was !== null ? self::words($was[1], $new1[1]) : null;
                if ($words !== null) {
                    $n['changed']++;
                    $out[] = [true, self::tag($new1[0], $words, 'changed')];
                    unset($del[$k]);
                } else {
                    if ($was !== null) {
                        $n['removed']++;
                        $out[] = [true, self::tag($was[0], '<del>' . e($was[1]) . '</del>', 'removed')];
                        unset($del[$k]);
                    }
                    $n['added']++;
                    $out[] = [true, self::tag($new1[0], '<ins>' . e($new1[1]) . '</ins>', 'added')];
                }
            }
            foreach ($del as $was) {
                $n['removed']++;
                $out[] = [true, self::tag($was[0], '<del>' . e($was[1]) . '</del>', 'removed')];
            }
        }
        // Only the changes, with a paragraph around each
        $html = '';
        $skipped = 0;
        foreach ($out as $i => [$changed, $h]) {
            $near = false;
            for ($k = max(0, $i - self::AROUND); $k <= min(count($out) - 1, $i + self::AROUND); $k++) {
                $near = $near || $out[$k][0];
            }
            if (!$near) {
                $skipped++;
                continue;
            }
            $html .= self::gap($skipped) . $h;
            $skipped = 0;
        }
        return ['html' => $html !== '' ? $html . self::gap($skipped) : ''] + $n;
    }

    /** A line for $n paragraphs left out. */
    private static function gap(int $n): string
    {
        return $n ? '<p class="cmp-gap">' . $n . ' unchanged ' . ($n === 1 ? 'paragraph' : 'paragraphs') . '</p>' : '';
    }

    /** One paragraph as HTML ($inner: escaped). */
    private static function tag(string $kind, string $inner, string $class = ''): string
    {
        $t = ['h1' => 'h3', 'h2' => 'h4', 'h3' => 'h5', 'h4' => 'h5'][$kind] ?? 'p';
        return "<$t class=\"cmp" . ($class ? " cmp-$class" : '') . ($kind === 'li' ? ' cmp-li' : '') . "\">$inner</$t>";
    }

    /** The paragraphs of cleaned HTML as [[tag, text]], empty ones left out. */
    private static function blocks(string $html): array
    {
        // A link's address is part of what it says: one that changed must show
        $html = preg_replace_callback('#<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)</a>#is', fn($m) => $m[2] . (trim(strip_tags($m[2])) === html_entity_decode($m[1]) ? '' : ' (' . $m[1] . ')'), $html) ?? $html;
        $out = [];
        $tag = 'p';
        foreach (preg_split('#(</?(?:h[1-6]|p|li|ul|ol|blockquote|pre|div|table|tr|td|th|br|hr)\b[^>]*>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $part) {
            if ($i % 2) {
                preg_match('#^<(/?)([a-z0-9]+)#i', $part, $m);
                $t = strtolower($m[2]);
                $tag = $m[1] === '/' ? ($t === 'p' && $tag === 'li' ? 'li' : 'p') : (preg_match('/^(h[1-6]|li|blockquote|pre)$/', $t) ? $t : (in_array($t, ['p', 'br'], true) ? $tag : 'p'));
                continue;
            }
            $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($part), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($t !== '') {
                $out[] = [$tag, $t];
            }
        }
        return $out;
    }

    /** $old reworded into $new with <del> and <ins> around the words, escaped; null when hardly anything is left of it. */
    private static function words(string $old, string $new): ?string
    {
        $a = preg_split('/(\s+)/u', $old, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $b = preg_split('/(\s+)/u', $new, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        self::$left -= count($a) * count($b);
        if (count($a) > 1500 || count($b) > 1500 || self::$left < 0) { // very long, or very much of it: shown as replaced
            return null;
        }
        $ops = self::diff($a, $b, 1500);
        $same = array_sum(array_map(fn($o) => $o[0] === '=' ? mb_strlen(trim($b[$o[2]])) : 0, $ops));
        if ($same < 0.35 * max(1, min(mb_strlen($old), mb_strlen($new)))) {
            return null;
        }
        $out = '';
        for ($i = 0; $i < count($ops); $i++) {
            if ($ops[$i][0] === '=') {
                $out .= e($b[$ops[$i][2]]);
                continue;
            }
            $del = $ins = '';
            for (; $i < count($ops) && ($ops[$i][0] !== '=' || (trim($b[$ops[$i][2]]) === '' && ($ops[$i + 1][0] ?? '=') !== '=')); $i++) { // (a space between two changed words belongs to both)
                [$op, $x, $y] = $ops[$i];
                $del .= $op !== '+' ? $a[$x] : '';
                $ins .= $op !== '-' ? $b[$y] : '';
            }
            $i--;
            $out .= ($del !== '' ? '<del>' . e($del) . '</del>' : '') . ($ins !== '' ? '<ins>' . e($ins) . '</ins>' : '');
        }
        return $out;
    }

    /**
     * The shortest way from list $a to list $b (the longest common subsequence): [['=', i, j], ['-', i, null], ['+', null, j]], removals
     * before additions. The same start and end are taken off first; when what's left is over $most on a side it's all replaced.
     */
    private static function diff(array $a, array $b, int $most): array
    {
        $n = count($a);
        $m = count($b);
        $s = 0;
        while ($s < $n && $s < $m && $a[$s] === $b[$s]) {
            $s++;
        }
        $e = 0;
        while ($e < $n - $s && $e < $m - $s && $a[$n - 1 - $e] === $b[$m - 1 - $e]) {
            $e++;
        }
        $out = [];
        for ($i = 0; $i < $s; $i++) {
            $out[] = ['=', $i, $i];
        }
        $x = $n - $s - $e;
        $y = $m - $s - $e;
        if ($x > $most || $y > $most || $x * $y > 4_000_000) {
            for ($i = 0; $i < $x; $i++) {
                $out[] = ['-', $s + $i, null];
            }
            for ($j = 0; $j < $y; $j++) {
                $out[] = ['+', null, $s + $j];
            }
        } else {
            $l = [array_fill(0, $y + 1, 0)];
            $rows = array_fill(0, $x + 1, null);
            $rows[$x] = \SplFixedArray::fromArray($l[0]);
            for ($i = $x - 1; $i >= 0; $i--) {
                $row = new \SplFixedArray($y + 1);
                $row[$y] = 0;
                for ($j = $y - 1; $j >= 0; $j--) {
                    $row[$j] = $a[$s + $i] === $b[$s + $j] ? $rows[$i + 1][$j + 1] + 1 : max($rows[$i + 1][$j], $row[$j + 1]);
                }
                $rows[$i] = $row;
            }
            for ($i = $j = 0; $i < $x || $j < $y;) {
                if ($i < $x && $j < $y && $a[$s + $i] === $b[$s + $j]) {
                    $out[] = ['=', $s + $i++, $s + $j++];
                } elseif ($i < $x && ($j >= $y || $rows[$i + 1][$j] >= $rows[$i][$j + 1])) {
                    $out[] = ['-', $s + $i++, null];
                } else {
                    $out[] = ['+', null, $s + $j++];
                }
            }
        }
        for ($i = $e; $i > 0; $i--) {
            $out[] = ['=', $n - $i, $m - $i];
        }
        return $out;
    }
}
