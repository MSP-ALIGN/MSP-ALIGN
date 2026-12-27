<?php
declare(strict_types=1);

namespace Align\Meetings;

use Align\Audit;
use Align\Auth;
use Align\DB;
use Align\Roadmap\DeviceProjects;
use Align\Roadmap\Plan;
use Align\Roadmap\Roadmap;

/**
 * 2.53.0 What the client decided about its proposed projects in a meeting: approved (with a quarter, when one is picked),
 * declined, or later (it stays proposed, with a neutral dated line in its description). Used by the meeting's page and by
 * "Turn notes into actions" (Ai\Meetings\ApplyActions), so a decision is recorded one way: who recorded it, when, and the
 * meeting. No email is sent.
 *
 * Security assumptions: callers check the tech role, CSRF and that the meeting is the client's. A project is always named
 * with its client's id and changed only while it has the status the decision applies to, so a double click or two people
 * land one decision, and the project and the meeting's record (meeting_decisions) change together. A project's description is shown in the client portal: nothing typed in the meeting goes there.
 */
final class Decisions
{
    /** The client's projects waiting for a decision, most pressing first (at most 50), without those left for later in this meeting. */
    public static function waiting(int $clientId, int $meetingId): array
    {
        return DB::all("SELECT id, title, category, cost, recurring_monthly, target_quarter, priority FROM roadmap_items r WHERE client_id = ? AND status = 'proposed'
            AND NOT EXISTS (SELECT 1 FROM meeting_decisions d WHERE d.meeting_id = ? AND d.roadmap_item_id = r.id AND d.decision = 'later')
            ORDER BY FIELD(priority, 'critical', 'high', 'medium', 'low'), target_quarter IS NULL, target_quarter, id LIMIT 50", [$clientId, $meetingId]);
    }

    /**
     * What was decided in the meeting about the client's projects, in order: 'decision' is the meeting's, 'status' the
     * project's now, and 'undo' says whether it can still be taken back.
     */
    public static function made(int $meetingId, int $clientId): array
    {
        $rows = DB::all('SELECT r.*, d.decision, d.decided_at AS decision_at, d.set_quarter FROM meeting_decisions d JOIN roadmap_items r ON r.id = d.roadmap_item_id
            WHERE d.meeting_id = ? AND d.client_id = ? AND r.client_id = d.client_id ORDER BY d.decided_at, r.id', [$meetingId, $clientId]);
        return array_map(fn($r) => $r + ['undo' => self::canUndo($r)], $rows);
    }

    /** Whether a made() row still stands as this meeting left it. */
    private static function canUndo(array $r): bool
    {
        return $r['decision'] === 'later' ? $r['status'] === 'proposed'
            : $r['status'] === $r['decision'] && $r['decided_at'] === $r['decision_at'] && $r['decided_by_portal_user_id'] === null && $r['started_at'] === null && $r['psa_ticket_id'] === null;
    }

    /**
     * Records approved or declined for project $id. $quarter: a day in the quarter it's approved for, or null to leave it.
     * $source: how it was recorded, for the audit log. Returns the project's title, or null when it wasn't waiting any more.
     */
    public static function decide(array $client, array $m, int $id, string $status, ?string $comment = null, ?string $quarter = null, string $source = 'in meeting'): ?string
    {
        if (!in_array($status, ['approved', 'declined'], true)) {
            return null;
        }
        return DB::transaction(function () use ($client, $m, $id, $status, $comment, $quarter, $source): ?string {
            $p = self::lock($client, $id);
            if (!$p) {
                return null;
            }
            $by = mb_substr((string) (Auth::user()['name'] ?? 'Staff') . ' (decided in meeting)', 0, 190);
            $q = $status === 'approved' && $quarter !== null ? Plan::quarterStart($quarter) : null;
            $to = $q ?? $p['target_quarter'];
            $at = date('Y-m-d H:i:s');
            // A new quarter clears "Not yet", which was for the old one (as on the roadmap)
            DB::run('UPDATE roadmap_items SET status = ?, decided_by_portal_user_id = NULL, decided_by_name = ?, decided_at = ?, decision_comment = ?, target_quarter = ?, ticket_snooze_until = ? WHERE id = ?',
                [$status, $by, $at, $comment !== null && $comment !== '' ? mb_substr($comment, 0, 2000) : null, $to, $to === $p['target_quarter'] ? $p['ticket_snooze_until'] : null, $id]);
            self::record($client, $m, $id, $status, $at, $p['target_quarter'], $to, null);
            Roadmap::stampStatus($id);
            Audit::log('roadmap.update', "{$client['name']}: {$p['title']} ($status $source" . ($q !== null ? ', ' . (Plan::quarterFor($q)['label'] ?? $q) : '') . ')');
            return (string) $p['title'];
        });
    }

    /**
     * Records "later": the project stays proposed, with a dated line in its description, which the client can read in the
     * portal (left out when it wouldn't fit). Once per meeting. Its title, or null when it wasn't waiting.
     */
    public static function later(array $client, array $m, int $id, ?string $comment = null, string $source = 'in meeting'): ?string
    {
        return DB::transaction(function () use ($client, $m, $id, $comment, $source): ?string {
            $p = self::lock($client, $id);
            if (!$p) {
                return null;
            }
            if (DB::value("SELECT 1 FROM meeting_decisions WHERE meeting_id = ? AND roadmap_item_id = ? AND decision = 'later'", [(int) $m['id'], $id])) {
                return (string) $p['title'];
            }
            $line = 'Deferred in a meeting on ' . \Align\Fmt::date((string) $m['starts_at']) . '.';
            $text = trim((string) $p['description'] . "\n\n" . $line);
            $fits = mb_strlen($text) <= 10000;
            if ($fits) {
                DB::run('UPDATE roadmap_items SET description = ? WHERE id = ?', [$text, $id]);
            }
            self::record($client, $m, $id, 'later', date('Y-m-d H:i:s'), $p['target_quarter'], $p['target_quarter'], $fits ? $line : null);
            Audit::log('roadmap.update', "{$client['name']}: {$p['title']} (deferred $source" . ($comment !== null && $comment !== '' ? ": $comment" : '') . ')'); // the comment is only here
            return (string) $p['title'];
        });
    }

    /**
     * Takes a decision of this meeting back: the project waits again, in the quarter it had before (unless that was changed
     * since), and the line "later" added goes. Not once work has started, the project was changed elsewhere, or its
     * devices are in another project. Returns an error for the person, or null when done.
     */
    public static function undo(array $client, array $m, int $id): ?string
    {
        return DB::transaction(function () use ($client, $m, $id): ?string {
            $p = DB::one('SELECT * FROM roadmap_items WHERE id = ? AND client_id = ? FOR UPDATE', [$id, (int) $client['id']]);
            $d = $p ? DB::one('SELECT * FROM meeting_decisions WHERE meeting_id = ? AND roadmap_item_id = ?', [(int) $m['id'], $id]) : null;
            if (!$d || !self::canUndo(['decision' => $d['decision'], 'decision_at' => $d['decided_at']] + $p)) {
                return 'That can\'t be taken back here: the project has moved on since. Change it on the roadmap.';
            }
            if ($d['decision'] === 'later') {
                $text = $d['line'] !== null ? trim(str_replace(["\n\n" . $d['line'], $d['line']], '', (string) $p['description'])) : $p['description'];
                DB::run('UPDATE roadmap_items SET description = ? WHERE id = ?', [$text !== '' ? $text : null, $id]);
            } else {
                if ($d['decision'] === 'declined' && ($taken = DeviceProjects::conflicts($id))) {
                    return implode(', ', $taken) . (count($taken) === 1 ? ' is' : ' are') . ' in another project now. Decline or delete that one first.';
                }
                DB::run("UPDATE roadmap_items SET status = 'proposed', decided_by_portal_user_id = NULL, decided_by_name = NULL, decided_at = NULL, decision_comment = NULL, target_quarter = ? WHERE id = ?",
                    [$p['target_quarter'] === $d['set_quarter'] ? $d['was_quarter'] : $p['target_quarter'], $id]);
                Roadmap::stampStatus($id);
            }
            DB::run('DELETE FROM meeting_decisions WHERE meeting_id = ? AND roadmap_item_id = ?', [(int) $m['id'], $id]);
            Audit::log('roadmap.update', "{$client['name']}: {$p['title']} ({$d['decision']} in meeting, taken back)");
            return null;
        });
    }

    /** The client's project while it waits for a decision, locked for this transaction, or null. */
    private static function lock(array $client, int $id): ?array
    {
        return DB::one("SELECT * FROM roadmap_items WHERE id = ? AND client_id = ? AND status = 'proposed' FOR UPDATE", [$id, (int) $client['id']]);
    }

    /** The meeting's own record of a decision, over an earlier one about the same project. */
    private static function record(array $client, array $m, int $id, string $decision, string $at, ?string $was, ?string $set, ?string $line): void
    {
        DB::run('REPLACE INTO meeting_decisions (meeting_id, roadmap_item_id, client_id, decision, decided_at, decided_by, was_quarter, set_quarter, line) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(int) $m['id'], $id, (int) $client['id'], $decision, $at, Auth::id(), $was, $set, $line]);
    }
}
