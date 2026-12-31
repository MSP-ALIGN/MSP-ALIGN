<?php
declare(strict_types=1);

namespace Align\Docs;

use Align\Compliance\Tasks;
use Align\DB;

/**
 * 2.58.0 Where each document stands and what to do next, worked out in one place for the client's required documents
 * (Overview), a document's own page, the Status tab for all clients, the lists' filters and To do. A document's text stays in
 * the database: what a list needs from it is asked in SQL, and only a text that may hold a blank is read.
 *
 * Security assumptions: read-only. $where and SHOW hold fixed SQL only; values go in parameters. Titles and names are plain
 * text: views escape them.
 */
final class Status
{
    /** What to do next, most pressing first for a document that needs several: key => [label, badge tone, whether it's work for us]. */
    public const STEPS = [
        'create' => ['Missing', 'secondary', true],
        'countersign' => ['Countersign', 'warning', true],
        'blanks' => ['Fill the blanks', 'warning', true],
        'activate' => ['Ready to publish', 'info', true],
        'update' => ['Update available', 'warning', true],
        'publish' => ['Unpublished changes', 'info', true],
        'resign' => ['An older version is signed', 'warning', true],
        'unsigned' => ['Not signed', 'warning', true],
        'overdue' => ['Review overdue', 'danger', true],
        'review' => ['Review due', 'warning', true],
        'waiting' => ['Waiting for signature', 'info', false],
        'ok' => ['Up to date', 'success', false],
    ];

    /** The Status tab's columns and the document list's filters: key => [label, what it counts]. */
    public const SHOW = [
        'draft' => ['Drafts', 'Never published'],
        'blanks' => ['Blanks left', 'Drafts and published documents with blanks to fill'],
        'review' => ['Review due', 'Published documents whose review is overdue or due within 30 days'],
        'waiting' => ['Waiting for signature', 'Sent, and not yet signed or countersigned'],
        'pending' => ['Unpublished changes', 'Edited since they were published'],
    ];

    /** The text people get, in SQL (Publishing::live()). */
    private const LIVE = "COALESCE(IF(d.kind = 'page', d.published_html, NULL), d.body_html, '')";

    /**
     * The documents matching $where (over documents d, clients c), each with id, client_id, client_name, title, category, kind, status, review_due,
     * owner_id, owner_name, portal_shared, no_sign and: 'blanks' (how many the live text has), 'pending' (unpublished
     * changes), 'sign' (sent, countersign, signed, resign, declined, expired or null, from the newest request that wasn't
     * cancelled) and 'request' (its id). Newest change first. $exact false: 'blanks' is only 0 or 1, which is much faster for many.
     */
    public static function documents(string $where, array $params = [], bool $exact = true): array
    {
        $live = self::LIVE;
        $rows = DB::all("SELECT d.id, d.client_id, c.name AS client_name, d.title, d.category, d.kind, d.status, d.review_due, d.owner_id, u.name AS owner_name, d.portal_shared, d.no_sign, d.published_version, d.version,
                (d.kind = 'page' AND d.status = 'active' AND d.published_html IS NOT NULL AND BINARY d.published_html <> BINARY COALESCE(d.body_html, '')) AS pending,
                IF(d.kind = 'page' AND LOCATE('[', $live) > 0, $live, NULL) AS blank_text,
                r.id AS request, r.status AS request_status, r.sent_at, r.declined_at, r.expires_at, r.resign_on_change,
                (r.status = 'completed' AND r.resign_on_change = 1 AND r.doc_content_hash <> SHA2(IF(d.kind = 'file', CONCAT('file|', d.file_hash), CONCAT('page|', $live)), 256)) AS older
            FROM documents d LEFT JOIN clients c ON c.id = d.client_id LEFT JOIN users u ON u.id = d.owner_id
            LEFT JOIN doc_sign_requests r ON r.id = (SELECT MAX(x.id) FROM doc_sign_requests x WHERE x.document_id = d.id AND x.kind = 'signature' AND x.status <> 'cancelled')
            WHERE $where ORDER BY d.updated_at DESC, d.id DESC", $params);
        foreach ($rows as &$d) {
            $d['blanks'] = $d['blank_text'] !== null ? ($exact ? Blanks::count($d['blank_text']) : (int) Blanks::any($d['blank_text'])) : 0;
            $d['pending'] = (bool) $d['pending'];
            $d['sign'] = $d['request'] === null ? null : ($d['older'] ? 'resign' : ($d['request_status'] === 'completed' ? 'signed' : $d['request_status']));
            unset($d['blank_text'], $d['older'], $d['request_status']);
        }
        return $rows;
    }

    /** What to do next with a document (a STEPS key; null: there is none yet). $d is a documents() row, with 'stale' (Fields::staleFor) where it was asked. */
    public static function step(?array $d): string
    {
        if (!$d) {
            return 'create';
        }
        $blanks = ($d['blanks'] ?? 0) > 0;
        if ($d['status'] === 'draft') {
            return $blanks ? 'blanks' : 'activate';
        }
        $due = (string) ($d['review_due'] ?? '');
        $need = empty($d['no_sign']); // "Doesn't need a signature": one it's waiting for still shows, not one it lacks
        return match (true) {
            $d['sign'] === 'countersign' => 'countersign',
            !empty($d['stale']) => 'update',
            !empty($d['pending']) => 'publish',
            $blanks => 'blanks',
            $need && $d['sign'] === 'resign' => 'resign',
            $need && in_array($d['sign'], ['declined', 'expired'], true) => 'unsigned',
            $due !== '' && $due < date('Y-m-d') => 'overdue',
            $due !== '' && $due <= self::soon() => 'review',
            $d['sign'] === 'sent' => 'waiting',
            default => 'ok',
        };
    }

    /** The last day that counts as "review due". */
    public static function soon(): string
    {
        return date('Y-m-d', strtotime('+' . Tasks::SOON_DAYS . ' days'));
    }

    /** Whether a documents() row is one of the SHOW filter $show. */
    public static function shows(array $d, string $show): bool
    {
        if ($d['status'] === 'archived') {
            return false;
        }
        return match ($show) {
            'draft' => $d['status'] === 'draft',
            'blanks' => $d['blanks'] > 0,
            'review' => $d['status'] === 'active' && $d['review_due'] && $d['review_due'] <= self::soon(),
            'waiting' => in_array($d['sign'], ['sent', 'countersign'], true),
            'pending' => $d['pending'],
            default => false,
        };
    }

    /**
     * Every client in planning (and our own documents, id 0) with how many of its documents are in each SHOW group,
     * 'missing' (required documents it doesn't have), 'overdue' (reviews past due, of those in 'review') and 'total'.
     * The clients with the most to do first.
     */
    public static function clients(): array
    {
        $zero = ['missing' => 0, 'overdue' => 0, 'total' => 0] + array_fill_keys(array_keys(self::SHOW), 0);
        $out = [];
        foreach (DB::all('SELECT id, name FROM clients WHERE is_archived = 0 AND planning_excluded = 0 ORDER BY name') as $c) {
            $out[(int) $c['id']] = ['id' => (int) $c['id'], 'name' => $c['name'], 'missing' => 0] + $zero;
        }
        $docs = self::documents("d.status <> 'archived' AND (d.client_id IS NULL OR (c.is_archived = 0 AND c.planning_excluded = 0))", [], false);
        foreach ($docs as $d) {
            $id = (int) $d['client_id'];
            $out[$id] ??= ['id' => 0, 'name' => 'Internal'] + $zero;
            $out[$id]['total']++;
            foreach (self::SHOW as $k => $_) {
                $out[$id][$k] += (int) self::shows($d, $k);
            }
            $out[$id]['overdue'] += (int) ($d['status'] === 'active' && $d['review_due'] && $d['review_due'] < date('Y-m-d'));
        }
        foreach (DB::all('SELECT DISTINCT client_id FROM client_frameworks') as $r) {
            $id = (int) $r['client_id'];
            if (isset($out[$id])) {
                $out[$id]['missing'] = count(array_filter(Overview::required($id), fn($t) => !$t['doc']));
            }
        }
        $todo = fn(array $c) => $c['missing'] + $c['draft'] + $c['blanks'] + $c['review'] + $c['waiting'] + $c['pending'];
        usort($out, fn($a, $b) => [$todo($b), $a['name']] <=> [$todo($a), $b['name']]);
        return $out;
    }

    /**
     * What To do lists (clients in planning, and our own documents): 'reviews', the published documents to review grouped by
     * client and owner, and 'signing', one per request to countersign, or that was declined or ran out within the last
     * SIGN_DAYS days with nothing sent since.
     */
    public static function work(): array
    {
        $docs = self::documents("d.status = 'active' AND (d.client_id IS NULL OR (c.is_archived = 0 AND c.planning_excluded = 0))
            AND (d.review_due <= ? OR EXISTS (SELECT 1 FROM doc_sign_requests q WHERE q.document_id = d.id AND q.kind = 'signature' AND q.status IN ('countersign', 'declined', 'expired')))", [self::soon()], false);
        $reviews = [];
        $signing = [];
        foreach ($docs as $d) {
            if (self::shows($d, 'review')) {
                $reviews[(int) $d['client_id'] . '-' . (int) $d['owner_id']][] = $d;
            }
            if ($d['sign'] === 'countersign' || (!$d['no_sign'] && in_array($d['sign'], ['declined', 'expired'], true)
                && strtotime((string) ($d['sign'] === 'expired' ? $d['expires_at'] : ($d['declined_at'] ?? $d['sent_at']))) > time() - self::SIGN_DAYS * 86400)) {
                $signing[] = $d;
            }
        }
        return ['reviews' => $reviews, 'signing' => $signing];
    }

    /** How long a declined or expired request stays on To do. */
    public const SIGN_DAYS = 60;
}
