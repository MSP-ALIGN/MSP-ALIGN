<?php
declare(strict_types=1);

namespace Align\Docs;

/**
 * 2.38.1 The approval block of a written document sent for signature: the paragraph Align's templates end with,
 * like "Approved by: [name, title] / Signature: ____ / Date approved: [date] / Next review date: [date]" (lines split
 * by line breaks or " · "). find() takes it out of the body so Contracts\PdfRender::document can print it with a
 * blank name, signature and date for each signer and note where they are on the page; Docs\Signing stamps the
 * signatures there once everyone has signed. A document without one gets a block added at its end instead.
 * The document itself is never changed.
 *
 * Which paragraph (2.38.1 review): the last top-level paragraph with a name line ("<Label>: [name, title]", or
 * blank/underscores) and a "Signature:" line, since an approval block comes at the end (a form earlier in the
 * document isn't it); else the last with a name line and a date line. "Name:" and "Prepared by:" lines are
 * someone filling in a form or who wrote it, not an approval, and are never used. A name line already filled in by
 * hand isn't a blank, so it isn't taken over, unless (2.46.0) the name written there is one of the people signing
 * ("Approved by: Pat Lee, Director" sent to Pat Lee): then it's their block, the name stays as written, and their
 * signature and date go on its own lines (matched on the part before the first comma, ignoring case, spaces and
 * dots).
 *
 * 2.46.0 signedHtml() is the same block filled in, for Align's own pages (the document page and its printout) once
 * the current text is signed: the document itself is still never changed.
 *
 * Security assumptions: $html is a document body saved through Docs\Html::clean; libxml reads it only for its
 * structure (LIBXML_NONET, errors suppressed and the previous mode put back) and nothing is fetched. The parts given
 * back are serialized from that parse; the labels and extra lines are plain text, printed through the PDF writer.
 */
final class SignBlock
{
    /** A blank to fill in: a bracketed placeholder, underscores, or nothing. */
    private const BLANK = '(?:\[[^\]]{0,120}\]|_{3,}|)';

    /**
     * The approval block of $html, or null when there is none: ['before' => HTML before it, 'after' => HTML after
     * it, 'label' => the name line's label ("Approved by"), 'date' => the date line's label ("Date approved"), 'extra'
     * => the block's other lines as plain text, a "Next review date" one filled with $reviewDue (a date, or null to
     * keep it as it is), 'filled' => (2.46.0) the name as written when it was filled in by hand, else null, 'signer'
     * => the index in $names of the signer it names, else null]. $names: the signers' names, in the order sent.
     */
    public static function find(string $html, ?string $reviewDue = null, array $names = []): ?array
    {
        if (trim($html) === '' || stripos($html, '<p') === false) {
            return null;
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body><div id="r">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('r');
        if (!$root) {
            return null;
        }
        $nodes = iterator_to_array($root->childNodes);
        $pick = null;
        $fallback = null;
        foreach ($nodes as $i => $n) {
            if (!$n instanceof \DOMElement || strtolower($n->tagName) !== 'p') {
                continue;
            }
            $b = self::parse(self::lines($n), $reviewDue, $names);
            if ($b && $b['sig']) {
                $pick = [$i, $b]; // the last one wins: an approval block comes at the end (a form earlier isn't it)
            } elseif ($b && $b['has_date']) {
                $fallback = [$i, $b];
            }
        }
        $pick ??= $fallback; // a block without a "Signature:" line (the last one) only when none has one
        if ($pick === null) {
            return null;
        }
        [$at, $b] = $pick;
        $before = $after = '';
        foreach ($nodes as $i => $n) {
            if ($i < $at) {
                $before .= $doc->saveHTML($n);
            } elseif ($i > $at) {
                $after .= $doc->saveHTML($n);
            }
        }
        return ['before' => $before, 'after' => $after, 'label' => $b['label'], 'date' => $b['date'], 'extra' => $b['extra'],
            'filled' => $b['filled'], 'signer' => $b['signer']];
    }

    /**
     * A paragraph's text as lines: split at line breaks (also inside bold or other inline elements), then at " · "
     * or " — " between "Label: value" parts (never inside [brackets]).
     */
    private static function lines(\DOMElement $p): array
    {
        $text = self::text($p);
        $out = [];
        foreach (explode("\n", str_replace("\u{a0}", ' ', $text)) as $line) {
            foreach (preg_split('/\s+[·—]\s+(?![^\[]*\])(?=[^:]{1,60}:)/u', trim($line)) ?: [] as $part) {
                if (trim($part) !== '') {
                    $out[] = trim($part);
                }
            }
        }
        return $out;
    }

    /** An element's text with each <br> (at any depth) as a line break. */
    private static function text(\DOMNode $n): string
    {
        if ($n instanceof \DOMElement && strtolower($n->tagName) === 'br') {
            return "\n";
        }
        if (!$n->hasChildNodes()) {
            return $n instanceof \DOMText ? $n->textContent : '';
        }
        $t = '';
        foreach ($n->childNodes as $c) {
            $t .= self::text($c);
        }
        return $t;
    }

    /**
     * The block in $lines, or null when they aren't one: label (the name line's), sig (a "Signature:" line was
     * there), date (the date line's label, "Date" when there was none), has_date, extra (the other lines; "Next
     * review date" filled with $reviewDue), filled and signer (2.46.0: a name line naming one of $names).
     */
    private static function parse(array $lines, ?string $reviewDue, array $names = []): ?array
    {
        $label = null;
        $filled = null;
        $signer = null;
        $datedByHand = false;
        $sig = false;
        $date = null;
        $extra = [];
        foreach ($lines as $l) {
            if (!preg_match('/^([^:]{1,60}):\s*(.*)$/u', $l, $m)) {
                $extra[] = $l;
                continue;
            }
            $k = trim($m[1]);
            $blank = (bool) preg_match('/^' . self::BLANK . '$/u', trim($m[2]));
            $lk = mb_strtolower($k);
            if ($lk === 'signature' && $blank) {
                $sig = true;
            } elseif ($blank && $date === null && preg_match('/^date\b/', $lk)) {
                $date = $k;
            } elseif (!$blank && preg_match('/^date\b/', $lk)) {
                $datedByHand = true;
                $extra[] = $l;
            } elseif (preg_match('/^(next review|re-review)/', $lk) && $reviewDue !== null && preg_match('/^\[[^\]]*\]$|^_{3,}$|^$/u', trim($m[2]))) {
                $extra[] = $k . ': ' . \Align\Fmt::date($reviewDue);
            } elseif ($label === null && !in_array($lk, ['name', 'prepared by', 'printed name', 'employee name'], true)
                && preg_match('/\b(approv\w*|official|owner|administrator|affirm\w*|accepted|signed|authori[sz]ed|responsible|manager|officer)\b/u', $lk)
                && ($blank || ($who = self::signer(trim($m[2]), $names)) !== null)) {
                $label = $k;
                if (!$blank) { // 2.46.0 filled in with the name of someone signing
                    $filled = trim($m[2]);
                    $signer = $who;
                }
            } else {
                $extra[] = $l;
            }
        }
        if ($label === null || (!$sig && $date === null)) {
            return null;
        }
        if ($filled !== null && (!$sig || $datedByHand)) {
            return null; // 2.46.0 review: a filled-in name is only taken over in a block left to sign (blank signature, no date yet)
        }
        return ['label' => $label, 'sig' => $sig, 'date' => $date ?? 'Date', 'has_date' => $date !== null, 'extra' => $extra, 'filled' => $filled, 'signer' => $signer];
    }

    /**
     * 2.46.0 The key in $names (the signer's position, as sent) of the person a filled-in name line names ("Pat Lee,
     * Director"), or null. The whole name must match the line's text before its first comma, or all of it (so a
     * contact named "Lee, Pat" matches "Lee, Pat"), ignoring case, spaces and dots; the first match wins.
     */
    private static function signer(string $value, array $names): ?int
    {
        $norm = fn(string $t) => trim((string) preg_replace('/\s+/u', ' ', str_replace('.', '', mb_strtolower($t))));
        $line = array_filter([$norm(explode(',', $value, 2)[0]), $norm($value)]);
        if (!$line) {
            return null;
        }
        foreach ($names as $i => $n) {
            if (is_int($i) && is_string($n) && $n !== '' && in_array($norm($n), $line, true)) {
                return $i;
            }
        }
        return null;
    }

    /**
     * 2.46.0 The order the signers' blocks print in (PDF and page alike): the signer a filled-in name line names comes
     * first, in that block; everyone else follows in the order sent. $people as Contracts\PdfRender::document's.
     */
    public static function order(array $people, ?array $b): array
    {
        $people = array_values($people);
        $at = $b['signer'] ?? null;
        if ($at === null) {
            return $people;
        }
        foreach ($people as $i => $p) {
            if ($p['who'] === $at) {
                return [$p, ...array_slice($people, 0, $i), ...array_slice($people, $i + 1)];
            }
        }
        return $people;
    }

    /**
     * 2.46.0 The document's body with its approval block filled in with the signatures, for Align's pages: $signed is
     * [['who' => 0, 1, … or 'counter', 'label' => ?string, 'name' => the name it was sent to, 'sig' => a stored
     * signature (name, title, kind, png or text, at)], …] in the order sent. The block prints as Contracts\PdfRender::signBlocks does: the first signer
     * takes the block's label (and its name as written, when filled in by hand), the others "Approved by", the
     * countersigner "Countersigned by"; without a block one is added at the end under "Approval". $match false: a
     * filled-in name isn't matched to a signer (a request sent before 2.46.0, whose PDF didn't either).
     * Security: the signatures' names and titles are untrusted (typed by signers) and are escaped; a drawn signature
     * is only used as a data: image when it is plain base64 PNG (Contracts::signature re-encoded it when signing).
     */
    public static function signedHtml(string $html, array $signed, ?string $reviewDue = null, bool $match = true): string
    {
        $names = [];
        foreach ($match ? $signed : [] as $p) {
            if (is_int($p['who'])) {
                $names[$p['who']] = (string) ($p['name'] ?? $p['sig']['name'] ?? '');
            }
        }
        ksort($names);
        $b = self::find($html, $reviewDue, $names);
        $out = '';
        foreach (self::order($signed, $b) as $i => $p) {
            $sig = is_array($p['sig'] ?? null) ? $p['sig'] : [];
            $label = (string) ($p['label'] ?? ($i === 0 ? ($b['label'] ?? 'Signed by') : ($b ? 'Approved by' : 'Signed by')));
            $who = $i === 0 && ($b['filled'] ?? null) !== null ? (string) $b['filled']
                : trim((string) ($sig['name'] ?? '') . (($sig['title'] ?? '') !== '' ? ', ' . $sig['title'] : ''));
            $png = (string) ($sig['png'] ?? '');
            $mark = ($sig['kind'] ?? '') === 'drawn' && $png !== '' && strlen($png) < 1_000_000 && preg_match('~^[A-Za-z0-9+/]+={0,2}$~', $png) && str_starts_with((string) base64_decode(substr($png, 0, 12)), "\x89PNG")
                ? '<img class="doc-sig-img" src="data:image/png;base64,' . $png . '" alt="Signature of ' . e((string) ($sig['name'] ?? '')) . '">'
                : '<span class="doc-sig-typed">' . e((string) ($sig['text'] ?? $sig['name'] ?? '')) . '</span>';
            $lines = ['<b>' . e($label) . ':</b> ' . e($who), '<b>Signature:</b> ' . $mark,
                '<b>' . e($b['date'] ?? 'Date') . ':</b> ' . e(!empty($sig['at']) ? \Align\Fmt::date((string) $sig['at']) : '')];
            foreach ($i === 0 && $b ? $b['extra'] : [] as $l) {
                $lines[] = e((string) $l);
            }
            $out .= '<p class="doc-signed-block">' . implode('<br>', $lines) . '</p>';
        }
        return $b ? $b['before'] . $out . $b['after'] : $html . '<h2>Approval</h2>' . $out;
    }
}
