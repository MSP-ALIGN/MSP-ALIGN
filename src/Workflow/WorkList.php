<?php
declare(strict_types=1);

namespace Align\Workflow;

use Align\Audit;
use Align\Dashboard\Dashboard;
use Align\DB;

/**
 * 2.52.0 The one work list: what Align finds (problems at clients from Dashboard::attention(), upkeep and projects ready
 * to start from Todo::found()) and the action items people write down (ActionItems), each with an owner and a snooze.
 * The To do page shows it, the dashboard its first few, the menu badge counts yours, and the "Your work today" email
 * sends what's due.
 *
 * Owner: whoever took the item on or was given it. With nobody, it falls to the client's vCIO, so "mine" is useful from
 * the start; with neither, it's nobody's. An owner whose account is off or who is now a viewer counts as nobody.
 *
 * Snooze: hidden until a day. A found item comes back sooner when it gets worse: more urgent than when it was snoozed, or
 * more of it (one failed backup job, then three). Projects have their own "Not yet" (Roadmap\ProjectTickets) instead.
 *
 * A found item leaves the list by itself once it's fixed. Its owner and snooze are kept for a day, so one that comes and
 * goes keeps them, and then forgotten: a problem that returns later starts fresh. The hourly tick looks too (sweep()), so
 * a day without anyone opening the page isn't taken for a day without the problem. A project's owner stays through Not yet.
 *
 * An item: key, category, tone (bad, warn, info), title, detail, client, client_id, link, action (the button's text), icon,
 * n (how many it's about), role (the lowest that sees it), due, project (Todo::found()) or item (an action_items row);
 * then owner_id, owner, by_vcio (owner is only the client's vCIO), owner_at, snooze_until, snoozed_by, hidden, group.
 *
 * Security assumptions: the list is built whole, as an admin's, and forUser() takes out what the person's role may not
 * see; every reader goes through it. Changes (assign, snooze) act only on an item that person's own list has now, so a
 * made-up key stores nothing, and the caller checks the tech role and CSRF. Texts are plain text: escape them.
 */
final class WorkList
{
    /** The kinds, in the order of the filter row: key => [label, icon]. */
    public const CATEGORIES = [
        'action' => ['Action items', 'fa-square-check'],
        'backup' => ['Backups', 'fa-database'],
        'service' => ['Service levels', 'fa-stopwatch'],
        'integrations' => ['Sync & integrations', 'fa-plug'],
        'clients' => ['From clients', 'fa-inbox'],
        'projects' => ['Projects', 'fa-diagram-project'],
        'compliance' => ['Compliance', 'fa-clipboard-check'],
        'documents' => ['Documents', 'fa-file-lines'], // 2.58.0
        'meeting' => ['Meetings', 'fa-handshake'],
        'licensing' => ['Licensing & renewals', 'fa-key'],
        'hardware' => ['Hardware', 'fa-desktop'],
        'onboarding' => ['Onboarding', 'fa-mountain-sun'],
    ];

    /** Needs-attention category => ours, for those named differently. */
    private const FROM_ATTENTION = ['system' => 'integrations', 'decision' => 'clients', 'renewal' => 'licensing', 'lifecycle' => 'hardware'];

    /** Whose work: view key => label. */
    public const VIEWS = ['all' => 'Everyone\'s', 'mine' => 'Mine', 'none' => 'Unassigned'];

    /** The page's sections, most pressing first. */
    public const GROUPS = ['urgent' => 'Urgent', 'overdue' => 'Overdue', 'soon' => 'Needs attention', 'projects' => 'Ready to start', 'rest' => 'Everything else'];

    private const TONES = ['bad' => 0, 'warn' => 1, 'info' => 2];
    private const ROLES = ['viewer' => 1, 'tech' => 2, 'admin' => 3];

    /** Minutes the menu badge's number is kept for (working it out reads every device and client). */
    private const BADGE_MINUTES = 5;

    /** A state whose item hasn't been found for this long is forgotten. */
    private const FORGET_HOURS = 24;

    /** @var ?list<array> everything(), once per request unless something changed */
    private static ?array $all = null;

    // ---- Reading ---------------------------------------------------------------------------------

    /**
     * The whole list for one person: everything their role may see, most pressing first, snoozed ones included (hidden is
     * true). @param array $u a users row (role) @param ?array $ctx Dashboard::context(), when the page has it already
     */
    public static function forUser(array $u, ?array $ctx = null): array
    {
        $have = self::ROLES[$u['role'] ?? ''] ?? 0;
        return array_values(array_filter(self::everything($ctx), fn($i) => $have >= self::ROLES[$i['role']]));
    }

    /** Whether $i is $userId's: given to them, or with no owner and at a client they're vCIO for. */
    public static function isMine(array $i, int $userId): bool
    {
        return $i['owner_id'] === $userId;
    }

    /** $items in a view (VIEWS): all, mine or none (nobody's, and no vCIO for the client). */
    public static function view(array $items, string $view, int $userId): array
    {
        return match ($view) {
            'mine' => array_values(array_filter($items, fn($i) => self::isMine($i, $userId))),
            'none' => array_values(array_filter($items, fn($i) => $i['owner_id'] === null)),
            default => $items,
        };
    }

    /** The view a person last used (To do keeps it), all when none. */
    public static function savedView(array $u): string
    {
        $v = (string) ($u['work_view'] ?? '');
        return isset(self::VIEWS[$v]) ? $v : 'all';
    }

    /** One item of the person's list by its key (snoozed or not), or null. */
    public static function find(array $u, string $key): ?array
    {
        foreach (self::forUser($u) as $i) {
            if ($i['key'] === $key) {
                return $i;
            }
        }
        return null;
    }

    /** Active techs and admins, who can own work: id => name. $role 'admin': only those who see what's for admins. */
    public static function staff(string $role = 'tech'): array
    {
        return array_column(DB::all('SELECT id, name FROM users WHERE is_active = 1 AND role IN (' . ($role === 'admin' ? "'admin'" : "'admin','tech'") . ') ORDER BY name'), 'name', 'id');
    }

    /** How many of the person's own items are waiting, for the menu badge. Kept in the session for a few minutes. */
    public static function badge(array $u): int
    {
        $c = $_SESSION['work_badge'] ?? null;
        if (is_array($c) && ($c['uid'] ?? 0) === (int) $u['id'] && ($c['role'] ?? '') === $u['role'] && ($c['at'] ?? 0) > time() - self::BADGE_MINUTES * 60) {
            return (int) $c['n'];
        }
        try {
            $n = count(array_filter(self::forUser($u), fn($i) => !$i['hidden'] && self::isMine($i, (int) $u['id'])));
        } catch (\Throwable $e) {
            error_log('[msp-align] work list badge: ' . $e->getMessage());
            $n = 0; // (kept too: a list that can't be worked out isn't tried again on every page)
        }
        self::remember($u, $n);
        return $n;
    }

    /** Keeps the badge's number, when a page has just worked it out. */
    public static function remember(array $u, int $n): void
    {
        $_SESSION['work_badge'] = ['uid' => (int) $u['id'], 'role' => $u['role'], 'n' => $n, 'at' => time()];
    }

    /** Forgets the list and the badge's number: something on it changed. */
    public static function changed(): void
    {
        self::$all = null;
        unset($_SESSION['work_badge']);
    }

    /**
     * Works the list out for its housekeeping only (withStates()): run each hour, so when an item was last there is known
     * whether or not anyone looks. Returns how many items there are.
     */
    public static function sweep(): int
    {
        self::$all = null;
        return count(self::everything(null));
    }

    // ---- Building --------------------------------------------------------------------------------

    /** Every item with its owner and snooze, most pressing first, whoever asks. Not for showing as it is: see forUser(). */
    private static function everything(?array $ctx): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $items = [];
        $upkeep = Todo::found();
        foreach ($upkeep as $i) {
            $items[$i['key']] = ['key' => $i['key'], 'category' => $i['category'], 'icon' => $i['icon'], 'title' => $i['title'], 'detail' => $i['detail'],
                'tone' => ['danger' => 'bad', 'warning' => 'warn'][$i['tone']] ?? 'info', 'client' => $i['client'] ?? null, 'client_id' => $i['client_id'] ?? null,
                'link' => $i['link'], 'action' => $i['action'], 'n' => $i['count'], 'role' => 'tech', 'due' => null, 'project' => isset($i['project']) ? $i : null, 'default_owner' => $i['owner_id'] ?? null];
        }
        // Clients not linked to a tool are listed per tool by Todo::found(): only unlinked organizations' devices are left
        foreach (Dashboard::attention(['unmapped' => 0] + ($ctx ?? Dashboard::context()), 'admin') as $a) {
            if (isset($items[$a['key']])) {
                continue; // found by both (hosted backups to match)
            }
            $cat = self::FROM_ATTENTION[$a['cat']] ?? $a['cat'];
            $items[$a['key']] = ['key' => $a['key'], 'category' => $cat, 'icon' => Dashboard::CATEGORIES[$a['cat']][1], 'title' => $a['title'], 'detail' => $a['detail'],
                'tone' => $a['tone'], 'client' => $a['client'], 'client_id' => $a['client_id'], 'link' => $a['link'], 'action' => str_starts_with($a['key'], 'sub-') ? 'Review' : 'Open',
                'n' => (int) $a['n'], 'role' => $a['role'], 'due' => $a['due']];
        }
        foreach (ActionItems::open() as $r) {
            $items['action-' . (int) $r['id']] = self::fromAction($r);
        }
        $items = self::withStates($items);
        usort($items, fn($a, $b) => self::weight($a) <=> self::weight($b));
        return self::$all = $items;
    }

    /** An action item as a list item. */
    private static function fromAction(array $r): array
    {
        $today = date('Y-m-d');
        $due = $r['due_date'];
        return ['key' => 'action-' . (int) $r['id'], 'category' => 'action', 'icon' => self::CATEGORIES['action'][1], 'title' => $r['title'],
            'detail' => $due === null ? 'No due date' : ($due < $today ? 'Was due ' : 'Due ') . ($due === $today ? 'today' : fmt_date($due)),
            'tone' => $due !== null && $due <= $today ? 'warn' : 'info', 'client' => $r['client_name'] !== null ? $r['client_name'] . ($r['client_archived'] ? ' (archived)' : '') : null, 'client_id' => $r['client_id'] !== null ? (int) $r['client_id'] : null,
            'link' => '/todo?open=' . (int) $r['id'], 'action' => 'Done', 'n' => 1, 'role' => 'tech', 'due' => $due, 'item' => $r];
    }

    /**
     * Adds owners and snoozes, and which section each item is in. Also keeps the saved states tidy: a snooze that's over
     * is cleared, and a state whose item is gone is forgotten a day later.
     */
    private static function withStates(array $items): array
    {
        $staff = self::staff();
        $admins = self::staff('admin');
        $vcio = array_map('intval', array_column(DB::all('SELECT id, vcio_user_id FROM clients WHERE vcio_user_id IS NOT NULL'), 'vcio_user_id', 'id'));
        $states = [];
        $saved = DB::all('SELECT * FROM work_states');
        // Projects set to Not yet are off the list on purpose, not gone: they keep their owner for when they're back
        $waiting = array_flip(array_map(fn($id) => "project-$id", array_column(array_filter($saved, fn($s) => str_starts_with($s['item_key'], 'project-')) ? DB::all(
            "SELECT id FROM roadmap_items WHERE ticket_snooze_until > ? AND started_at IS NULL AND status IN ('approved','scheduled')", [date('Y-m-d')]) : [], 'id')));
        foreach ($saved as $s) {
            if (isset($waiting[$s['item_key']])) {
                continue;
            }
            $gone = $s['gone_at'] !== null && strtotime($s['gone_at']) < time() - self::FORGET_HOURS * 3600;
            if ($gone) {
                DB::run('DELETE FROM work_states WHERE item_key = ? AND gone_at = ?', [$s['item_key'], $s['gone_at']]);
            } elseif (!isset($items[$s['item_key']])) {
                if ($s['gone_at'] === null) {
                    DB::run('UPDATE work_states SET gone_at = NOW() WHERE item_key = ? AND gone_at IS NULL', [$s['item_key']]);
                }
            } else {
                if ($s['gone_at'] !== null) {
                    DB::run('UPDATE work_states SET gone_at = NULL WHERE item_key = ?', [$s['item_key']]);
                }
                $states[$s['item_key']] = $s;
            }
        }
        $names = array_column(DB::all('SELECT id, name FROM users'), 'name', 'id');
        $today = date('Y-m-d');
        foreach ($items as $k => &$i) {
            $s = $i['item'] ?? $states[$k] ?? [];
            $can = $i['role'] === 'admin' ? $admins : $staff; // someone who can't see an item can't have it
            $owner = isset($s['owner_id']) && isset($can[(int) $s['owner_id']]) ? (int) $s['owner_id'] : null;
            if ($owner === null && isset($i['default_owner'], $can[(int) $i['default_owner']])) {
                $owner = (int) $i['default_owner']; // 2.58.0 the document's own owner, until someone gives the item to somebody else
            }
            $by = $owner === null && $i['client_id'] !== null && isset($vcio[$i['client_id']], $can[$vcio[$i['client_id']]]);
            $i['owner_id'] = $by ? $vcio[$i['client_id']] : $owner;
            $i['owner'] = $i['owner_id'] !== null ? $staff[$i['owner_id']] : null;
            $i['by_vcio'] = $by;
            $i['owner_at'] = $owner !== null ? ($s['owner_at'] ?? null) : null;
            $i['owner_by'] = $owner !== null && isset($s['owner_by']) ? (int) $s['owner_by'] : null;
            $until = $s['snooze_until'] ?? null;
            $i['worse'] = $until !== null && empty($i['item']) && self::worse($i, $s);
            $i['hidden'] = $until !== null && $until > $today && !$i['worse'];
            if ($until !== null && !$i['hidden']) {
                self::clearSnooze($i, $until);
            }
            $i['snooze_until'] = $i['hidden'] ? $until : null;
            $i['snoozed_by'] = $i['hidden'] ? ($names[(int) ($s['snoozed_by'] ?? 0)] ?? null) : null;
            $i['group'] = $i['tone'] === 'bad' ? 'urgent' : (!empty($i['project']) ? 'projects' : ($i['due'] !== null && $i['due'] < $today ? 'overdue' : ($i['tone'] === 'warn' ? 'soon' : 'rest')));
        }
        unset($i);
        return array_values($items);
    }

    /** Whether a found item is worse than when it was snoozed: more urgent, or as urgent and more of it. */
    public static function worse(array $now, array $state): bool
    {
        $was = self::TONES[$state['snooze_tone'] ?? ''] ?? null;
        if ($was === null) {
            return false;
        }
        $is = self::TONES[$now['tone']];
        return $is < $was || ($is === $was && (int) $now['n'] > (int) $state['snooze_count']);
    }

    /** Sorts by section (GROUPS), then due date, kind and client. */
    private static function weight(array $i): array
    {
        return [array_search($i['group'], array_keys(self::GROUPS), true), $i['due'] ?? '9999-12-31', array_search($i['category'], array_keys(self::CATEGORIES), true), (string) $i['client'], $i['title']];
    }

    // ---- Changing --------------------------------------------------------------------------------

    /** Gives an item to $ownerId (null: nobody, so the client's vCIO again). False when it isn't on $by's list, or that person can't own work or couldn't see it. */
    public static function assign(array $by, string $key, ?int $ownerId): bool
    {
        $i = self::find($by, $key);
        $staff = self::staff($i['role'] ?? 'tech');
        if (!$i || ($ownerId !== null && !isset($staff[$ownerId]))) {
            return false;
        }
        $at = $ownerId !== null ? date('Y-m-d H:i:s') : null;
        $who = $ownerId !== null ? (int) $by['id'] : null;
        if (!empty($i['item'])) {
            DB::run('UPDATE action_items SET owner_id = ?, owner_at = ?, owner_by = ? WHERE id = ?', [$ownerId, $at, $who, (int) $i['item']['id']]);
        } else {
            DB::run('INSERT INTO work_states (item_key, role, owner_id, owner_at, owner_by) VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE role = VALUES(role), owner_id = VALUES(owner_id), owner_at = VALUES(owner_at), owner_by = VALUES(owner_by), gone_at = NULL', [$key, $i['role'], $ownerId, $at, $who]);
        }
        Audit::log('work.assign', self::describe($i) . ' → ' . ($ownerId !== null ? $staff[$ownerId] : 'nobody'));
        self::changed();
        return true;
    }

    /**
     * Hides an item until $until (Y-m-d, after today and within a year). Returns an error for the person, or null when done.
     * A project is refused: its "Not yet" also moves when its ticket is offered again.
     */
    public static function snooze(array $by, string $key, string $until): ?string
    {
        $i = self::find($by, $key);
        if (!$i) {
            return 'That item isn\'t on the list any more.';
        }
        if (!empty($i['project'])) {
            return 'Use Not yet for a project.';
        }
        $d = \DateTime::createFromFormat('!Y-m-d', $until);
        if (!$d || $d->format('Y-m-d') !== $until || $until <= date('Y-m-d') || $until > date('Y-m-d', strtotime('+1 year'))) {
            return 'Pick a day from tomorrow to a year from now.';
        }
        if (!empty($i['item'])) {
            DB::run('UPDATE action_items SET snooze_until = ?, snoozed_by = ? WHERE id = ?', [$until, (int) $by['id'], (int) $i['item']['id']]);
        } else {
            DB::run('INSERT INTO work_states (item_key, role, snooze_until, snooze_tone, snooze_count, snoozed_by) VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE role = VALUES(role), snooze_until = VALUES(snooze_until), snooze_tone = VALUES(snooze_tone), snooze_count = VALUES(snooze_count), snoozed_by = VALUES(snoozed_by), gone_at = NULL',
                [$key, $i['role'], $until, $i['tone'], max(0, (int) $i['n']), (int) $by['id']]);
        }
        Audit::log('work.snooze', self::describe($i) . ' until ' . $until);
        self::changed();
        return null;
    }

    /** Puts a snoozed item back on the list now. False when it isn't on $by's list. */
    public static function wake(array $by, string $key): bool
    {
        $i = self::find($by, $key);
        if (!$i) {
            return false;
        }
        if ($i['hidden']) {
            self::clearSnooze($i, $i['snooze_until']);
            Audit::log('work.unsnooze', self::describe($i));
            self::changed();
        }
        return true;
    }

    /** Takes an item's snooze off, keeping its owner: only the one that was read ($until), not one someone has set since. */
    private static function clearSnooze(array $i, string $until): void
    {
        if (!empty($i['item'])) {
            DB::run('UPDATE action_items SET snooze_until = NULL, snoozed_by = NULL WHERE id = ? AND snooze_until = ?', [(int) $i['item']['id'], $until]);
        } else {
            DB::run('UPDATE work_states SET snooze_until = NULL, snooze_tone = NULL, snooze_count = NULL, snoozed_by = NULL WHERE item_key = ? AND snooze_until = ?', [$i['key'], $until]);
        }
    }

    /** An item for the audit log: its client and title. */
    public static function describe(array $i): string
    {
        return ($i['client'] ? $i['client'] . ': ' : '') . $i['title'];
    }
}
