<?php
declare(strict_types=1);

namespace Align\Compliance;

use Align\Auth;
use Align\DB;

/**
 * 2.57.0 The one place that writes a client's answer to a control (client_control_status), whoever or whatever it comes
 * from: the checklist, guided setup, an automatic check, a client's answer, AI, the API. Each write locks the row, changes
 * only the fields given that differ, takes off the "Please re-check" label when the status is answered, keeps document_id
 * and the control's proofs in step (Proofs), and records what changed in client_control_history. The history is for staff:
 * it is never sent to the client portal.
 *
 * Security: callers have checked the role, that the control is in a framework of theirs to write, and that a document is the
 * client's own; statuses are checked here again. Texts are stored as given (cut to the columns' sizes) and escaped by views.
 */
final class Answers
{
    /** Where a change came from: source => how the history names it. */
    public const SOURCES = [
        'person' => 'Checklist', 'bulk' => 'Several at once', 'match' => 'Matching answer', 'check' => 'Automatic check', 'setup' => 'Guided setup',
        'scope' => 'Guided setup, scope', 'client' => 'Client\'s answer', 'ai' => 'AI review', 'api' => 'API', 'ack' => 'Staff acknowledgment', 'undo' => 'Undo', 'review' => 'Review',
    ];

    /** An answer's fields => the most characters kept (null: not text). */
    public const FIELDS = ['status' => null, 'notes' => 5000, 'evidence' => 2000, 'response' => 5000, 'owner' => 190, 'due_date' => null, 'document_id' => null];

    /** Sources where a person looked at the control, so a new status counts in an open review (2.60.0, Reviews::looked). */
    private const LOOKED = ['person', 'bulk', 'match', 'setup', 'client', 'ai'];

    /** A client's answer to a control as it is now; the defaults when never answered. $lock inside a transaction. */
    public static function get(int $clientId, int $controlId, bool $lock = false): array
    {
        return DB::one('SELECT * FROM client_control_status WHERE client_id = ? AND control_id = ?' . ($lock ? ' FOR UPDATE' : ''), [$clientId, $controlId])
            ?? ['client_id' => $clientId, 'control_id' => $controlId, 'status' => 'not_assessed', 'notes' => null, 'evidence' => null, 'response' => null, 'owner' => null, 'due_date' => null,
                'document_id' => null, 'recheck' => null, 'updated_by' => null, 'updated_at' => null];
    }

    /**
     * Makes writes to a client's answers wait for each other, inside a transaction, before anything else is read in it: the
     * client's row is locked until the end. Without it two people answering controls nobody answered yet could block each
     * other (both hold the gap where the other wants to add a row).
     */
    public static function lock(int $clientId): void
    {
        DB::value('SELECT id FROM clients WHERE id = ? FOR UPDATE', [$clientId]);
    }

    /**
     * Writes $fields (any of FIELDS; '' counts as empty) and returns the history entry's id, or null when nothing changed.
     * $o: confirm (true: the answer is still right, so only the re-check label goes), detail (a few words for the history: the
     * matching control, the check), base (field => what the person started from: when somebody changed one of these fields to
     * something else since, nothing is written and false is returned, see clashes()) or seen (the same for the whole answer,
     * Compliance::mark(), for the page without JavaScript), user (id, default the signed-in user; null for none).
     */
    public static function write(int $clientId, int $controlId, array $fields, string $source, array $o = []): int|false|null
    {
        $new = [];
        foreach (array_intersect_key($fields, self::FIELDS) as $k => $v) {
            $v = is_string($v) ? trim(str_replace(["\r\n", "\r"], "\n", $v)) : $v;
            $v = $k === 'owner' && is_string($v) ? preg_replace('/\s*\n\s*/', ' ', $v) : $v; // one line, as its box
            $new[$k] = $v === '' || $v === null ? null : (self::FIELDS[$k] !== null ? mb_substr((string) $v, 0, self::FIELDS[$k]) : $v);
        }
        if (array_key_exists('status', $new)) {
            $new['status'] = isset(Compliance::STATUSES[$new['status'] ?? '']) ? $new['status'] : 'not_assessed';
        }
        return DB::transaction(function () use ($clientId, $controlId, $new, $source, $o) {
            self::lock($clientId);
            $old = self::get($clientId, $controlId, true);
            // Compared as text, strictly: a loose == treats numeric strings as numbers ("10" == "1e1")
            $diff = array_filter($new, fn($v, $k) => ($old[$k] === null ? null : (string) $old[$k]) !== ($v === null ? null : (string) $v), ARRAY_FILTER_USE_BOTH);
            if (isset($o['base']) ? self::clashes($old, $diff, $o['base']) : ($diff && isset($o['seen']) && $o['seen'] !== Compliance::mark($old))) {
                return false;
            }
            $label = $old['recheck'] !== null && (isset($diff['status']) || !empty($o['confirm'])); // the re-check label goes
            if (isset($new['status']) && !isset($diff['status']) && $new['status'] !== 'not_assessed' && in_array($source, self::LOOKED, true)) {
                Reviews::looked($clientId, $controlId, 'confirmed'); // 2.60.0 the same status given again: somebody looked
            }
            if (!$diff && !$label) {
                return null;
            }
            $user = array_key_exists('user', $o) ? $o['user'] : Auth::id();
            DB::upsert('client_control_status', $diff + ($label ? ['recheck' => null] : []) + ['client_id' => $clientId, 'control_id' => $controlId, 'updated_by' => $user], ['client_id', 'control_id']);
            if (array_key_exists('document_id', $diff)) {
                Proofs::follow($clientId, $controlId, $old['document_id'] === null ? null : (int) $old['document_id'], $diff['document_id'] === null ? null : (int) $diff['document_id'], $user);
            }
            $changes = [];
            foreach ($diff as $k => $v) {
                $changes[$k] = [$old[$k], $v];
            }
            if (isset($changes['document_id'])) { // named for people; the ids are for undo()
                $changes['proof'] = array_map(fn($d) => $d === null ? null : (string) DB::value('SELECT title FROM documents WHERE id = ?', [$d]), $changes['document_id']);
            }
            if (isset($diff['status'])) { // 2.60.0
                Drift::forget($clientId, $controlId);
                Reviews::looked($clientId, $controlId, in_array($source, self::LOOKED, true) && $diff['status'] !== 'not_assessed' ? 'changed' : null);
            }
            if ($source === 'person' && !$label && ($h = self::continues($clientId, $controlId, $changes, $user))) {
                return $h;
            }
            return self::log($clientId, $controlId, $changes + ($label ? ['recheck' => [$old['recheck'], null]] : []), $source, $o['detail'] ?? null, $user);
        });
    }

    /**
     * Typing saves every few seconds: when the newest entry is the same person's change of the same texts in the last ten
     * minutes, it takes the new text (keeping what was there before they started) instead of adding an entry. Its id, or null.
     */
    private static function continues(int $clientId, int $controlId, array $changes, ?int $user): ?int
    {
        if ($user === null || array_diff_key($changes, ['notes' => 1, 'evidence' => 1, 'response' => 1, 'owner' => 1])) {
            return null;
        }
        $h = DB::one('SELECT * FROM client_control_history WHERE client_id = ? AND control_id = ? ORDER BY id DESC LIMIT 1', [$clientId, $controlId]);
        $was = $h ? (json_decode((string) $h['changes'], true) ?: []) : [];
        if (!$h || (int) $h['user_id'] !== $user || $h['source'] !== 'person' || array_keys($was) !== array_keys($changes) || strtotime((string) $h['at']) < time() - 600) {
            return null;
        }
        foreach ($changes as $k => [, $v]) {
            $was[$k][1] = $v;
        }
        DB::run('UPDATE client_control_history SET changes = ? WHERE id = ?', [json_encode($was, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), $h['id']]);
        return (int) $h['id'];
    }

    /**
     * The fields of $new somebody changed since: what $old holds now is neither what the person started from ($base) nor what
     * they want. A field without a base counts as changed. Compared as stored (trimmed, line breaks as \n, '' for nothing).
     */
    public static function clashes(array $old, array $new, array $base): array
    {
        // (a one-line box drops line breaks an older owner may hold)
        $n = fn(mixed $v, string $k): string => trim(str_replace($k === 'owner' ? ["\r", "\n"] : ["\r\n", "\r"], $k === 'owner' ? '' : "\n", is_scalar($v) ? (string) $v : ''));
        return array_keys(array_filter($new, fn($v, $k) => $n($old[$k], $k) !== $n($v, $k) && (!array_key_exists($k, $base) || $n($old[$k], $k) !== $n($base[$k], $k)), ARRAY_FILTER_USE_BOTH));
    }

    /** Adds a history entry ($changes: field => [before, after]) and returns its id. */
    public static function log(int $clientId, int $controlId, array $changes, string $source, ?string $detail, ?int $user): int
    {
        $c = DB::one('SELECT c.ref, f.name FROM compliance_controls c JOIN compliance_frameworks f ON f.id = c.framework_id WHERE c.id = ?', [$controlId]) ?? ['ref' => null, 'name' => ''];
        return DB::insert('client_control_history', ['client_id' => $clientId, 'control_id' => $controlId, 'framework' => mb_substr((string) $c['name'], 0, 190), 'ref' => $c['ref'],
            'source' => isset(self::SOURCES[$source]) ? $source : 'person', 'detail' => $detail !== null && trim($detail) !== '' ? mb_substr(trim($detail), 0, 190) : null, 'user_id' => $user,
            'user_name' => $user ? DB::value('SELECT name FROM users WHERE id = ?', [$user]) : null, 'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
    }

    /** A control's history for the client, newest first: rows with changes decoded. */
    public static function history(int $clientId, int $controlId, int $limit = 100): array
    {
        return array_map(fn($r) => ['changes' => json_decode((string) $r['changes'], true) ?: []] + $r,
            DB::all('SELECT * FROM client_control_history WHERE client_id = ? AND control_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit), [$clientId, $controlId]));
    }

    /**
     * Takes back one change (history entry $id), the re-check label included. False when it isn't this control's or one of its
     * fields was changed since. Only answers' fields come back, not proofs that were added or removed.
     */
    public static function undo(int $clientId, int $controlId, int $id): bool
    {
        return DB::transaction(function () use ($clientId, $controlId, $id) {
            self::lock($clientId);
            $old = self::get($clientId, $controlId, true);
            $h = DB::one('SELECT changes FROM client_control_history WHERE id = ? AND client_id = ? AND control_id = ?', [$id, $clientId, $controlId]);
            $h = $h ? ['changes' => json_decode((string) $h['changes'], true) ?: []] : null;
            if (!$h) {
                return false;
            }
            $back = [];
            foreach (array_intersect_key($h['changes'], self::FIELDS) as $k => [$was, $is]) {
                if ((string) $old[$k] !== (string) $is) {
                    return false;
                }
                $back[$k] = $was;
            }
            if (!$back || ($back['document_id'] ?? null) !== null && !DB::value('SELECT 1 FROM documents WHERE id = ? AND client_id = ?', [$back['document_id'], $clientId])) {
                return false;
            }
            self::write($clientId, $controlId, $back, 'undo');
            if (($h['changes']['recheck'][0] ?? null) !== null) {
                DB::run('UPDATE client_control_status SET recheck = ? WHERE client_id = ? AND control_id = ?', [$h['changes']['recheck'][0], $clientId, $controlId]);
            }
            return true;
        });
    }

    /**
     * 2.60.0 A person looked at a control and says its answer is still correct: takes off the re-check label and the "May have slipped"
     * mark, and counts it in an open review. Returns the history entry's id, or null when there was nothing to confirm.
     */
    public static function confirm(int $clientId, int $controlId): ?int
    {
        return DB::transaction(function () use ($clientId, $controlId) {
            self::lock($clientId);
            $now = self::get($clientId, $controlId, true);
            if ($now['status'] === 'not_assessed') {
                return null; // no answer yet
            }
            $h = self::write($clientId, $controlId, [], 'person', ['confirm' => true]) ?: null;
            $slip = Drift::ok($clientId, $controlId);
            $review = Reviews::looked($clientId, $controlId, 'confirmed');
            return $slip || $review !== null ? self::log($clientId, $controlId, ['confirmed' => [null, $now['status']]], $review !== null ? 'review' : 'person', $review, Auth::id()) : $h;
        });
    }

    /** Whether $new drops a problem somebody or a check recorded: Not met or Partial to better, or to Not assessed. Staff confirm those (2.56.0). */
    public static function raises(string $old, string $new): bool
    {
        return in_array($old, ['not_met', 'partial'], true) && $new !== $old && in_array($new, ['met', 'na', 'not_assessed', ...($old === 'not_met' ? ['partial'] : [])], true);
    }
}
