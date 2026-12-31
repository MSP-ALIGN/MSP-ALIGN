<?php
declare(strict_types=1);

namespace Align\Compliance;

use Align\Auth;
use Align\DB;

/**
 * 2.60.0 A client's yearly reviews of a framework. A review is started by a person; the answers stay as they are, and each control
 * is looked at: confirmed ("Still correct") or given a new status, both on the checklist (looked(), called by Answers). finish() keeps a copy of
 * every answer, its proofs' names and the score in the review itself (snapshot), with a fingerprint, so later changes to the
 * checklist, the documents or the framework don't touch it. Nothing changes a finished review but whether the client sees it.
 *
 * Security: callers have checked the role, the client and that the framework is assigned to it; reviews are always read with the
 * client's id. Names and notes are plain text for the views to escape. forPortal() leaves out everything internal.
 */
final class Reviews
{
    /** Days before a framework's review date that To do says to start one. */
    public const SOON_DAYS = 60;

    /** Order from worst to best, for comparing two reviews; N/A isn't on it. */
    private const RANK = ['not_assessed' => 0, 'not_met' => 0, 'partial' => 1, 'met' => 2];

    /** Fields of the copy no client sees. */
    private const INTERNAL = ['notes', 'evidence', 'response', 'proofs', 'checked_by', 'slip'];

    /** The client's open review of the framework, or null. */
    public static function open(int $clientId, int $frameworkId): ?array
    {
        return DB::one("SELECT * FROM compliance_reviews WHERE client_id = ? AND framework_id = ? AND status = 'open' ORDER BY id LIMIT 1", [$clientId, $frameworkId]);
    }

    /** What the framework's next review is called: the year it's due, or this year when that has passed or isn't set; a year later when one of that name is finished. */
    public static function suggest(int $clientId, int $frameworkId, ?string $nextReview): string
    {
        $have = array_flip(array_column(self::finished($clientId, $frameworkId), 'name'));
        for ($y = max((int) date('Y'), (int) substr((string) $nextReview, 0, 4)); isset($have["$y review"]); $y++);
        return "$y review";
    }

    /**
     * Starts a review and returns its id; the one already open when there is one (two people pressing at once make one).
     * $lead: an active tech's or admin's id, or 0.
     */
    public static function start(int $clientId, array $fw, string $name, ?string $due, int $lead): int
    {
        return DB::transaction(function () use ($clientId, $fw, $name, $due, $lead) {
            Answers::lock($clientId);
            if ($r = self::open($clientId, (int) $fw['id'])) {
                return (int) $r['id'];
            }
            $who = $lead ? DB::one("SELECT id, name FROM users WHERE id = ? AND is_active = 1 AND role IN ('admin','tech')", [$lead]) : null;
            return DB::insert('compliance_reviews', ['client_id' => $clientId, 'framework_id' => (int) $fw['id'], 'framework' => mb_substr((string) $fw['name'], 0, 190),
                'name' => mb_substr(trim($name), 0, 100) ?: self::suggest($clientId, (int) $fw['id'], null), 'due_date' => $due, 'lead_id' => $who['id'] ?? null, 'lead_name' => $who['name'] ?? null,
                'started_by' => Auth::id(), 'started_name' => Auth::user()['name'] ?? null]);
        });
    }

    /** Stops an open review. The answers stay; what was ticked off goes. False when it isn't open. */
    public static function stop(int $clientId, int $id): bool
    {
        return DB::run("DELETE FROM compliance_reviews WHERE id = ? AND client_id = ? AND status = 'open'", [$id, $clientId])->rowCount() > 0;
    }

    /**
     * Notes in the client's open review of the control's framework (if any) that it was looked at: $how 'confirmed' or 'changed';
     * null takes that back (undone, or changed by something nobody looked at). Returns the review's name when there is one.
     */
    public static function looked(int $clientId, int $controlId, ?string $how): ?string
    {
        $r = DB::one("SELECT r.id, r.name FROM compliance_reviews r JOIN compliance_controls c ON c.framework_id = r.framework_id WHERE r.client_id = ? AND c.id = ? AND r.status = 'open' ORDER BY r.id LIMIT 1", [$clientId, $controlId]);
        if (!$r) {
            return null;
        }
        if ($how === null) {
            DB::run('DELETE FROM compliance_review_items WHERE review_id = ? AND control_id = ?', [$r['id'], $controlId]);
        } else {
            DB::upsert('compliance_review_items', ['review_id' => $r['id'], 'control_id' => $controlId, 'how' => $how, 'user_id' => Auth::id(), 'user_name' => Auth::user()['name'] ?? null, 'at' => date('Y-m-d H:i:s')], ['review_id', 'control_id']);
        }
        return $r['name'];
    }

    /** What an open review has looked at: control id => [how, user_name, at]. */
    public static function items(int $id): array
    {
        return array_column(DB::all('SELECT control_id, how, user_name, at FROM compliance_review_items WHERE review_id = ?', [$id]), null, 'control_id');
    }

    /** How far each open review is: [client id][framework id] => row with done and total. For one client, or all. */
    public static function progress(?int $clientId = null): array
    {
        $out = [];
        foreach (DB::all("SELECT r.id, r.client_id, r.framework_id, r.framework, r.name, r.due_date, r.lead_id, r.lead_name, (SELECT COUNT(*) FROM compliance_controls c WHERE c.framework_id = r.framework_id) AS total,
                (SELECT COUNT(*) FROM compliance_review_items i JOIN compliance_controls c ON c.id = i.control_id AND c.framework_id = r.framework_id WHERE i.review_id = r.id) AS done
            FROM compliance_reviews r JOIN client_frameworks cf ON cf.client_id = r.client_id AND cf.framework_id = r.framework_id
            WHERE r.status = 'open'" . ($clientId ? ' AND r.client_id = ' . $clientId : '') . ' ORDER BY r.id DESC') as $r) {
            $out[(int) $r['client_id']][(int) $r['framework_id']] = $r;
        }
        return $out;
    }

    /**
     * Finishes an open review: keeps the copy, and sets the framework's last review to today and its next one to $next (null: a
     * year from today). Returns null, or why not. $anyway: also with controls nobody looked at (the copy says which).
     */
    public static function finish(int $clientId, int $id, string $note, ?string $next, bool $anyway): ?string
    {
        return DB::transaction(function () use ($clientId, $id, $note, $next, $anyway) {
            Answers::lock($clientId);
            $r = DB::one("SELECT * FROM compliance_reviews WHERE id = ? AND client_id = ? AND status = 'open' FOR UPDATE", [$id, $clientId]);
            $fw = $r ? DB::one('SELECT f.* FROM compliance_frameworks f JOIN client_frameworks cf ON cf.framework_id = f.id AND cf.client_id = ? WHERE f.id = ?', [$clientId, $r['framework_id']]) : null;
            if (!$fw) {
                return 'That review isn\'t open any more.';
            }
            $copy = self::copy($clientId, $fw, self::items($id));
            $left = count(array_filter($copy['controls'], fn($c) => $c['checked_at'] === null));
            if ($left && !$anyway) {
                return $left === 1 ? 'One control hasn\'t been looked at yet.' : "$left controls haven't been looked at yet.";
            }
            $json = json_encode($copy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            DB::run("UPDATE compliance_reviews SET status = 'finished', framework = ?, finished_by = ?, finished_name = ?, finished_at = NOW(), note = ?, score = ?, score_label = ?, unchecked = ?, snapshot = ?, snapshot_hash = ? WHERE id = ?",
                [mb_substr((string) $fw['name'], 0, 190), Auth::id(), Auth::user()['name'] ?? null, mb_substr(trim($note), 0, 5000) ?: null, $copy['score']['counts'] ? $copy['score']['score'] : null, $copy['score']['label'], $left, $json, hash('sha256', $json), $id]);
            DB::run('UPDATE client_frameworks SET last_reviewed = CURDATE(), next_review = ? WHERE client_id = ? AND framework_id = ?', [$next ?? date('Y-m-d', strtotime('+1 year')), $clientId, $fw['id']]);
            return null;
        });
    }

    /**
     * Every control of the framework with the client's answer as it is now, for a finished review or a package made without one:
     * ['controls' => [...], 'score' => Compliance::fromCounts()], and with $all what else an audit package needs, as it is now: the framework's
     * description, its required documents and its recurring tasks with their log. A document keeps its title, date and version or fingerprint.
     */
    public static function copy(int $clientId, array $fw, array $items = [], bool $all = true): array
    {
        $rows = DB::all("SELECT c.id, c.section, c.ref, c.title, COALESCE(s.status, 'not_assessed') AS status, s.owner, s.due_date, s.response, s.evidence, s.notes, x.what AS slip
            FROM compliance_controls c LEFT JOIN client_control_status s ON s.control_id = c.id AND s.client_id = ?
            LEFT JOIN control_slips x ON x.control_id = c.id AND x.client_id = ? AND x.nights >= " . Drift::NIGHTS . " AND x.ok_at IS NULL AND s.status = 'met'
            WHERE c.framework_id = ? ORDER BY c.sort, c.id", [$clientId, $clientId, $fw['id']]);
        $proofs = Proofs::forClient($clientId, (int) $fw['id']);
        $counts = [];
        foreach ($rows as &$c) {
            $c['id'] = (int) $c['id'];
            $c['status'] = isset(Compliance::STATUSES[$c['status']]) ? $c['status'] : 'not_assessed';
            $c['section'] = $c['section'] ?: 'General';
            $counts[$c['status']] = ($counts[$c['status']] ?? 0) + 1;
            $c['proofs'] = array_map(fn($p) => ['name' => Proofs::name($p), 'date' => Drift::date($p)] + ($p['document_id'] === null ? ['url' => $p['url']]
                : ['document_id' => (int) $p['document_id'], 'kind' => $p['doc_kind'], 'status' => $p['doc_status'], 'version' => (int) $p['published_version'], 'hash' => $p['file_hash']]), $proofs[$c['id']] ?? []);
            $i = $items[$c['id']] ?? null;
            $c += ['checked_by' => $i['user_name'] ?? null, 'checked_at' => $i['at'] ?? null, 'how' => $i['how'] ?? null];
        }
        unset($c);
        $out = ['controls' => $rows, 'score' => Compliance::fromCounts($counts)];
        if (!$all) {
            return $out;
        }
        $out += ['description' => (string) ($fw['description'] ?? ''), 'required' => [], 'tasks' => []];
        foreach (\Align\Docs\Related::status($clientId, \Align\Docs\Related::forFramework((string) $fw['slug'])) as $t) {
            if (!empty($t['required'])) {
                $d = $t['doc'] ? DB::one('SELECT id, title, kind, status, published_version, file_hash FROM documents WHERE id = ?', [$t['doc']['id']]) : null;
                $out['required'][] = ['name' => $t['name'], 'state' => $t['state'], 'doc' => $d ? ['name' => $d['title'], 'document_id' => (int) $d['id'], 'kind' => $d['kind'], 'status' => $d['status'], 'version' => (int) $d['published_version'], 'hash' => $d['file_hash']] : null];
            }
        }
        $kinds = Tasks::kindsFor((int) $fw['id']);
        foreach (Tasks::forClient($clientId) as $t) {
            if (isset($kinds[$t['kind']])) {
                $out['tasks'][] = ['label' => $t['label'], 'every' => (int) $t['every_months'], 'next_due' => $t['next_due'], 'late' => $t['state'] === 'overdue',
                    'log' => DB::all('SELECT l.done_on, l.note, u.name AS `by`, d.title AS document FROM compliance_task_log l LEFT JOIN users u ON u.id = l.done_by LEFT JOIN documents d ON d.id = l.document_id WHERE l.task_id = ? ORDER BY l.done_on DESC, l.id DESC', [$t['id']])];
            }
        }
        return $out;
    }

    /** A finished review of the client with its copy decoded ('copy', and 'intact': its fingerprint still fits), or null. */
    public static function load(int $clientId, int $id): ?array
    {
        $r = DB::one("SELECT * FROM compliance_reviews WHERE id = ? AND client_id = ? AND status = 'finished'", [$id, $clientId]);
        if (!$r) {
            return null;
        }
        $r['intact'] = hash_equals((string) $r['snapshot_hash'], hash('sha256', (string) $r['snapshot']));
        $r['copy'] = json_decode((string) $r['snapshot'], true) ?: ['controls' => [], 'score' => Compliance::fromCounts([])];
        unset($r['snapshot']);
        return $r;
    }

    /** The client's finished reviews without their copies, newest first; of one framework, or all; $shared: only those the client sees. */
    public static function finished(int $clientId, ?int $frameworkId = null, bool $shared = false): array
    {
        return DB::all("SELECT id, framework_id, framework, name, score, score_label, unchecked, finished_at, finished_name, portal_shared FROM compliance_reviews WHERE client_id = ? AND status = 'finished'"
            . ($frameworkId ? ' AND framework_id = ' . $frameworkId : '') . ($shared ? ' AND portal_shared = 1' : '') . ' ORDER BY finished_at DESC, id DESC', [$clientId]);
    }

    /** Whether the client sees a finished review in the portal. False when it isn't the client's. */
    public static function share(int $clientId, int $id, bool $on): bool
    {
        return DB::run("UPDATE compliance_reviews SET portal_shared = ? WHERE id = ? AND client_id = ? AND status = 'finished'", [$on ? 1 : 0, $id, $clientId])->rowCount() > 0;
    }

    /** What the client may see of a loaded review: no notes, evidence, responses, proofs or who looked at what. */
    public static function forPortal(array $r): array
    {
        $r['copy'] = array_intersect_key($r['copy'], ['controls' => 1, 'score' => 1]);
        $r['copy']['controls'] = array_map(fn($c) => array_diff_key($c, array_flip(self::INTERNAL)), $r['copy']['controls']);
        return array_diff_key($r, ['note' => 1, 'finished_name' => 1, 'started_name' => 1, 'lead_name' => 1, 'unchecked' => 1]);
    }

    /**
     * What changed from copy $a to the later copy $b, control by control (by id, or by its number when the framework was made again):
     * better, worse, other (N/A involved), new and gone, each a list of [control, status before, status after].
     */
    public static function compare(array $a, array $b): array
    {
        $out = ['better' => [], 'worse' => [], 'other' => [], 'new' => [], 'gone' => []];
        $byId = array_column($a['controls'], null, 'id');
        $byRef = array_column(array_filter($a['controls'], fn($c) => (string) $c['ref'] !== ''), null, 'ref');
        $seen = [];
        foreach ($b['controls'] as $c) {
            $was = $byId[$c['id']] ?? $byRef[(string) $c['ref']] ?? null;
            if (!$was) {
                $out['new'][] = [$c, null, $c['status']];
                continue;
            }
            $seen[$was['id']] = true;
            if ($was['status'] === $c['status']) {
                continue;
            }
            $x = self::RANK[$was['status']] ?? null;
            $y = self::RANK[$c['status']] ?? null;
            $out[$x === null || $y === null || $x === $y ? 'other' : ($y > $x ? 'better' : 'worse')][] = [$c, $was['status'], $c['status']];
        }
        foreach ($a['controls'] as $c) {
            if (!isset($seen[$c['id']])) {
                $out['gone'][] = [$c, $c['status'], null];
            }
        }
        return $out;
    }

    /**
     * How a framework stands now against its last finished review, for the business review: name, date, score then and now, and how
     * many got better or worse; null without one. $shared: only from a review the client may see.
     */
    public static function since(int $clientId, array $fw, bool $shared = false): ?array
    {
        $last = self::finished($clientId, (int) $fw['id'], $shared)[0] ?? null;
        $r = $last ? self::load($clientId, (int) $last['id']) : null;
        if (!$r) {
            return null;
        }
        $now = self::copy($clientId, $fw, [], false);
        $d = self::compare($r['copy'], $now);
        return ['name' => $r['name'], 'date' => $r['finished_at'], 'then' => $r['copy']['score'], 'now' => $now['score'], 'better' => count($d['better']), 'worse' => count($d['worse'])];
    }

    /**
     * For To do: open reviews due within 14 days or late (state open; without a date, 30 days after they were started), and frameworks whose review is due within SOON_DAYS with none
     * started (state start). Clients in planning only.
     */
    public static function due(): array
    {
        return DB::all("SELECT 'open' AS state, r.client_id, cl.name AS client_name, r.framework_id, r.framework, r.name, COALESCE(r.due_date, DATE(r.started_at) + INTERVAL 30 DAY) AS due_date, r.lead_id FROM compliance_reviews r JOIN clients cl ON cl.id = r.client_id
                JOIN client_frameworks cf ON cf.client_id = r.client_id AND cf.framework_id = r.framework_id
                WHERE r.status = 'open' AND COALESCE(r.due_date, DATE(r.started_at) + INTERVAL 30 DAY) <= ? AND cl.is_archived = 0 AND cl.planning_excluded = 0
            UNION ALL SELECT 'start', cf.client_id, cl.name, cf.framework_id, f.name, '', cf.next_review, NULL FROM client_frameworks cf JOIN clients cl ON cl.id = cf.client_id JOIN compliance_frameworks f ON f.id = cf.framework_id
                WHERE cf.next_review IS NOT NULL AND cf.next_review <= ? AND cl.is_archived = 0 AND cl.planning_excluded = 0
                AND NOT EXISTS (SELECT 1 FROM compliance_reviews r WHERE r.client_id = cf.client_id AND r.framework_id = cf.framework_id AND r.status = 'open')
            ORDER BY due_date", [date('Y-m-d', strtotime('+14 days')), date('Y-m-d', strtotime('+' . self::SOON_DAYS . ' days'))]);
    }
}
