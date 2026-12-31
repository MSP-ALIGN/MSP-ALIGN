<?php
declare(strict_types=1);

namespace Align\Docs;

/**
 * 2.58.0 The effective date and version a template asks for ({{effective_date}}, {{version}}), filled in each time the
 * document is published rather than when its draft was made. A document carries each as a marked value, like an answer
 * (Fields: a span.doc-field with its own key), so an editor keeps the mark. The draft says "the day it's published" until
 * then; publish() puts the date and number in. One that someone changed by hand is theirs: it's left as it is.
 *
 * Security assumptions: values are Align's own (a date, a number) and escaped by Fields::span or libxml; the caller cleans the
 * result (Html::clean) before storing it.
 */
final class Stamp
{
    /** key => what a draft never published shows. No brackets: it isn't a blank for anyone to fill. */
    public const KEYS = ['effective_date' => 'the day it\'s published', 'version' => '1'];

    /** Puts marked values in place of the tokens in $html's text (never inside a tag). */
    public static function render(string $html): string
    {
        if (!str_contains($html, '{{')) {
            return $html;
        }
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($parts as $i => $p) {
            if ($p !== '' && $p[0] !== '<') {
                $parts[$i] = preg_replace_callback('/\{\{\s*(' . implode('|', array_keys(self::KEYS)) . ')\s*\}\}/', fn($m) => Fields::span($m[1], self::KEYS[$m[1]]), $p) ?? $p;
            }
        }
        return implode('', $parts);
    }

    /** $html with its untouched marked dates and versions set for version $n, published today. Unchanged when it has none. */
    public static function publish(string $html, int $n): string
    {
        $now = ['effective_date' => \Align\Fmt::date(time(), 'long'), 'version' => (string) $n];
        $run = []; // the pieces of one mark that formatting split up ("**December** 31, 2026"), until together they are its value
        [$out, $changed] = Fields::eachSpan($html, function (\DOMElement $span, string $key, string $text, string $with) use ($now, &$run): bool {
            if ($run && ($run[0]->getAttribute('data-field') !== $key || $run[0]->getAttribute('data-value') !== $with || !self::touching($run[count($run) - 1], $span))) {
                $run = [];
            }
            $had = implode('', array_map(fn($s) => $s->textContent, $run)) . $text;
            if ($run && $had !== $with && $had !== '' && str_starts_with($with, $had)) {
                $run[] = $span; // not all of it yet
                return false;
            }
            if ($had !== $with && $run) { // they don't add up: this one on its own
                $run = [];
                $had = $text;
            }
            if ($had !== $with) {
                $run = $had !== '' && str_starts_with($with, $had) ? [$span] : []; // perhaps the first piece, else changed by hand
                return false;
            }
            $first = $run[0] ?? $span;
            foreach ($run ? [...array_slice($run, 1), $span] : [] as $s) {
                $s->parentNode->removeChild($s);
            }
            $run = [];
            if ($first === $span && $text === $now[$key]) {
                return false;
            }
            $first->textContent = $now[$key];
            $first->setAttribute('data-value', $now[$key]);
            return true;
        }, self::KEYS);
        return $changed ? Html::clean($out) : $html;
    }

    /** Whether nothing is written between two marked pieces, $b right after $a. */
    private static function touching(\DOMElement $a, \DOMElement $b): bool
    {
        $n = (new \DOMXPath($a->ownerDocument))->query('following::text()[1]', $a)->item(0);
        for (; $n; $n = $n->parentNode) {
            if ($n === $b || $n->isSameNode($b)) {
                return true;
            }
        }
        return false;
    }

    /** $html with its untouched marked dates and versions turned back into their tokens (for AI, or a template). */
    public static function toTokens(string $html): string
    {
        return Fields::eachSpan($html, function (\DOMElement $span, string $key, string $text, string $with): bool {
            if ($text !== $with) {
                return false;
            }
            $span->parentNode->replaceChild($span->ownerDocument->createTextNode('{{' . $key . '}}'), $span);
            return true;
        }, self::KEYS)[0];
    }
}
