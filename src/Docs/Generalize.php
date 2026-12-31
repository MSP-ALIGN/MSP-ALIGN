<?php
declare(strict_types=1);

namespace Align\Docs;

use Align\DB;

/**
 * 2.56.0 "Save as a new template" from a client's document: takes that client out of the text, so the next client's document
 * never names it. Marked answers become their {{field:…}} places again (Fields::toTokens), the client's name, address,
 * website, phone numbers and main contact become placeholders (so do its answers about people and outside contacts), its
 * other contacts become blanks, links to its website, email addresses and phones are taken off, and the effective date becomes {{today}}. The template opens for an admin to check: something else about
 * the client can still be in it (a site name, a server), and the page says so.
 *
 * Security: $html is a body saved through Html::clean; only text nodes change (Blanks::texts) and the caller cleans the
 * result again. The client's values are only searched for.
 */
final class Generalize
{
    /** Shortest value searched for: shorter ones ("IT", "5") would match ordinary words. */
    private const MIN = 4;

    /** [the generalized body, how many places changed] for a document of client $clientId. */
    public static function html(string $html, int $clientId): array
    {
        $html = Fields::toTokens($html);
        $n = preg_match_all('/\{\{field:/', $html);
        $map = self::values($clientId);
        // A link's address isn't seen when reading the page, so one that leads to the client goes; its text stays
        $html = preg_replace_callback('#<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)</a>#is', function ($m) use ($map, &$n) {
            $to = mb_strtolower(rawurldecode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            foreach (array_keys($map) as $v) {
                $v = preg_replace('#^https?://(www\.)?|/+$#', '', mb_strtolower((string) $v)) ?? '';
                $digits = preg_replace('/\D/', '', $v) ?? '';
                if ($v !== '' && str_contains($to, $v) || (strlen($digits) >= 7 && str_starts_with($to, 'tel:') && str_contains(preg_replace('/\D/', '', $to) ?? '', $digits))) {
                    $n++;
                    return $m[2];
                }
            }
            return $m[0];
        }, $html) ?? $html;
        $out = Blanks::texts($html, function (\DOMText $t) use ($map, &$n) {
            $v = $t->nodeValue;
            foreach ($map as $find => $put) {
                $v = preg_replace('/(?<![\p{L}\p{N}])' . preg_quote((string) $find, '/') . '(?![\p{L}\p{N}])/iu', str_replace('$', '\$', $put), $v, -1, $c) ?? $v;
                $n += $c;
            }
            $v = preg_replace('/\b(Effective(?: date)?:? )(?:\p{L}+ \d{1,2}, \d{4}|\d{1,2} \p{L}+ \d{4}|\d{4}-\d{2}-\d{2}|\d{1,2}\/\d{1,2}\/\d{4})/u', '$1{{effective_date}}', $v, -1, $c) ?? $v;
            $n += $c;
            if ($v !== $t->nodeValue) {
                $t->nodeValue = $v;
            }
        });
        return [$out, $n];
    }

    /** A title without the client's name in it ("Harbor Dental – Password policy" => "Password policy"), for the template's name. */
    public static function title(string $title, string $client): string
    {
        if (!self::finds($client)) {
            return $title;
        }
        $t = trim(preg_replace('/\s*[-–—:|·]?\s*' . preg_quote($client, '/') . "(?:'s)?\s*[-–—:|·]?\s*/iu", ' ', $title) ?? $title);
        return $t !== '' ? $t : 'New template';
    }

    /** Whether the client's name is long enough to be searched for (MIN). */
    public static function finds(string $client): bool
    {
        return mb_strlen(trim($client)) >= self::MIN;
    }

    /** What to look for => what to put there, the longest first (a full name before a part of it). */
    private static function values(int $clientId): array
    {
        $c = DB::one('SELECT * FROM clients WHERE id = ?', [$clientId]);
        if (!$c) {
            return [];
        }
        $map = [];
        $add = function (?string $v, string $put) use (&$map): void {
            $v = trim((string) $v);
            if (mb_strlen($v) >= self::MIN && !isset($map[$v])) {
                $map[$v] = $put;
            }
        };
        $add($c['name'], '{{client_name}}');
        $add($c['address'], '{{client_address}}');
        $add($c['website'], '{{client_website}}');
        $add($c['contact_name'], '{{client_contact}}');
        $add($c['contact_email'], '{{client_contact_email}}');
        $add($c['main_phone'] ?? null, '{{client_phone}}');
        $add($c['contact_phone'], '{{client_phone}}');
        foreach (Fields::stored($clientId) as $key => $f) {
            // Only people and outside contacts: a tool's name ("Microsoft 365") also stands in ordinary sentences
            if (in_array(Fields::field($key)[3] ?? '', ['people', 'contacts'], true)) {
                $add($f['value'], '{{field:' . $key . '}}');
            }
        }
        foreach (DB::all('SELECT name, email, phone, mobile FROM contacts WHERE client_id = ?', [$clientId]) as $p) {
            $add($p['name'], '[name]');
            $add($p['email'], '[email]');
            $add($p['phone'], '[phone]');
            $add($p['mobile'], '[phone]');
        }
        uksort($map, fn($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));
        return $map;
    }
}
