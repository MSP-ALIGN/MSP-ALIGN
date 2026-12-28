<?php
declare(strict_types=1);

namespace Align\Workflow;

use Align\Audit;
use Align\DB;

/**
 * 2.52.0 Action items: work someone writes down (send the quote, call about the renewal), with an optional client, owner,
 * due date and notes. They're on the work list (WorkList) until someone marks them done, stay under Done for DONE_DAYS
 * days there, and are kept after that. Staff only: the client portal never reads them.
 *
 * Security assumptions: callers check the tech role and CSRF. Everything from the form is checked in clean(); the client
 * must exist and not be archived (or be the one it already has), the owner must be an active tech or admin. Titles and
 * notes are plain text: escape them.
 */
final class ActionItems
{
    /** How long finished ones are listed under Done. */
    public const DONE_DAYS = 90;
    private const SELECT = 'SELECT a.*, c.name AS client_name, c.is_archived AS client_archived, o.name AS owner_name, m.title AS meeting_title, d.name AS done_name, n.name AS created_name
        FROM action_items a LEFT JOIN clients c ON c.id = a.client_id LEFT JOIN meetings m ON m.id = a.meeting_id
        LEFT JOIN users o ON o.id = a.owner_id LEFT JOIN users d ON d.id = a.done_by LEFT JOIN users n ON n.id = a.created_by';

    /** Everything not done yet. */
    public static function open(): array
    {
        return DB::all(self::SELECT . ' WHERE a.done_at IS NULL ORDER BY a.due_date IS NULL, a.due_date, a.id');
    }

    /** Finished in the last DONE_DAYS days, newest first. */
    public static function done(): array
    {
        return DB::all(self::SELECT . ' WHERE a.done_at >= ? ORDER BY a.done_at DESC, a.id DESC', [date('Y-m-d 00:00:00', strtotime('-' . self::DONE_DAYS . ' days'))]);
    }

    /** 2.53.0 Those written down in a meeting, open ones first. */
    public static function ofMeeting(int $meetingId): array
    {
        return DB::all(self::SELECT . ' WHERE a.meeting_id = ? ORDER BY a.done_at IS NOT NULL, a.due_date IS NULL, a.due_date, a.id', [$meetingId]);
    }

    /** 2.53.0 A client's open ones from before a meeting (not written down in it), soonest first. */
    public static function openForClient(int $clientId, int $exceptMeeting): array
    {
        return DB::all(self::SELECT . ' WHERE a.client_id = ? AND a.done_at IS NULL AND (a.meeting_id IS NULL OR a.meeting_id <> ?) ORDER BY a.due_date IS NULL, a.due_date, a.id', [$clientId, $exceptMeeting]);
    }

    /** One action item with its names, or null. */
    public static function get(int $id): ?array
    {
        return DB::one(self::SELECT . ' WHERE a.id = ?', [$id]);
    }

    /**
     * The form's values, checked: [fields, error or null]. $was: the row being edited, whose client is allowed as it is.
     * @param array $in title, client_id, owner_id, due_date, notes
     */
    private static function clean(array $in, ?array $was = null): array
    {
        $text = fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
        $title = preg_replace('/\s+/u', ' ', $text('title')) ?? '';
        if ($title === '') {
            return [[], 'Say what needs doing.'];
        }
        if (mb_strlen($title) > 255) {
            return [[], 'Keep the title under 255 characters, and put the rest in the notes.'];
        }
        $notes = $text('notes');
        if (mb_strlen($notes) > 5000) {
            return [[], 'Keep the notes under 5,000 characters.'];
        }
        $client = (int) $text('client_id') ?: null;
        if ($client !== null && $client !== (int) ($was['client_id'] ?? 0) && !DB::value('SELECT 1 FROM clients WHERE id = ? AND is_archived = 0', [$client])) {
            return [[], 'Choose a client from the list.'];
        }
        $owner = (int) $text('owner_id') ?: null;
        if ($owner !== null && !isset(WorkList::staff()[$owner])) {
            return [[], 'Choose an owner from the list.'];
        }
        $due = $text('due_date') ?: null;
        if ($due !== null) {
            $d = \DateTime::createFromFormat('!Y-m-d', $due);
            if (!$d || $d->format('Y-m-d') !== $due || $due < '2000-01-01' || $due > date('Y-m-d', strtotime('+10 years'))) {
                return [[], 'That due date isn\'t a real date.'];
            }
        }
        return [['title' => $title, 'client_id' => $client, 'owner_id' => $owner, 'due_date' => $due, 'notes' => $notes !== '' ? $notes : null], null];
    }

    /** Adds one. Returns [id or null, error or null]. 2.53.0 meeting_id: the meeting it's from, whose client it then has. */
    public static function create(array $in, int $userId): array
    {
        $meeting = is_string($in['meeting_id'] ?? null) && ctype_digit($in['meeting_id']) ? DB::one('SELECT id, client_id FROM meetings WHERE id = ?', [(int) $in['meeting_id']]) : null;
        if ($meeting) {
            $in['client_id'] = (string) $meeting['client_id'];
        }
        [$f, $error] = self::clean($in, $meeting); // (the meeting's client is right even when it's archived)
        if ($error !== null) {
            return [null, $error];
        }
        $f += $meeting ? ['meeting_id' => (int) $meeting['id']] : [];
        $id = DB::insert('action_items', $f + ['created_by' => $userId] + ($f['owner_id'] !== null ? ['owner_at' => date('Y-m-d H:i:s'), 'owner_by' => $userId] : []));
        self::log('add', $id);
        return [$id, null];
    }

    /** Saves the form over an item (done or not). Returns an error for the person, or null. A new owner is newly assigned. */
    public static function update(int $id, array $in, int $userId): ?string
    {
        $was = self::get($id);
        if (!$was) {
            return 'That action item was deleted.';
        }
        [$f, $error] = self::clean($in, $was);
        if ($error !== null) {
            return $error;
        }
        if ($f['owner_id'] !== ($was['owner_id'] !== null ? (int) $was['owner_id'] : null)) {
            $f += ['owner_at' => $f['owner_id'] !== null ? date('Y-m-d H:i:s') : null, 'owner_by' => $f['owner_id'] !== null ? $userId : null];
        }
        DB::run('UPDATE action_items SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($f))) . ' WHERE id = ?', [...array_values($f), $id]); // (fixed column names)
        self::log('edit', $id);
        return null;
    }

    /** Marks one done, or (false) open again. A second click, or someone else's, changes nothing. False when it's gone. */
    public static function finish(int $id, bool $done, int $userId): bool
    {
        if (!self::get($id)) {
            return false;
        }
        $n = $done
            ? DB::run('UPDATE action_items SET done_at = NOW(), done_by = ?, snooze_until = NULL, snoozed_by = NULL WHERE id = ? AND done_at IS NULL', [$userId, $id])->rowCount()
            : DB::run('UPDATE action_items SET done_at = NULL, done_by = NULL WHERE id = ? AND done_at IS NOT NULL', [$id])->rowCount();
        if ($n) {
            self::log($done ? 'done' : 'reopen', $id);
        }
        return true;
    }

    /** Deletes one for good. Returns its title, or null when it was gone already. */
    public static function delete(int $id): ?string
    {
        $r = self::get($id);
        if (!$r) {
            return null;
        }
        if (!DB::run('DELETE FROM action_items WHERE id = ?', [$id])->rowCount()) {
            return null; // someone else's click got there first
        }
        self::log('delete', $r);
        return $r['title'];
    }

    /** One line in the audit log about an item (its id, or its row when it's gone), and the list is worked out again. */
    private static function log(string $what, int|array $item): void
    {
        $r = is_array($item) ? $item : self::get($item);
        WorkList::changed();
        if (!$r) {
            return; // deleted a moment ago, and that's in the log
        }
        Audit::log("action.$what", ($r['client_name'] ? $r['client_name'] . ': ' : '') . $r['title'] . ($r['owner_name'] ? ' (' . $r['owner_name'] . ')' : '') . ($r['due_date'] ? ', due ' . $r['due_date'] : ''));
    }
}
