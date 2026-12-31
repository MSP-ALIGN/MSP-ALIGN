<?php
declare(strict_types=1);

namespace Align\Workflow;

use Align\Audit;
use Align\Auth;
use Align\DB;

/**
 * 2.51.0 Find anything (Ctrl K) and the client switcher: what the window in partials/quick_find.php lists as you type.
 * Results are groups of [label, items]; an item has label, sub (a second line or null), icon, and either href or
 * modal (a window already on the page), and blank (opens in a new tab).
 *
 * Pages and actions come from Menu, so they're the ones in the menus. Records are the same as the Search page's, a few
 * of each, and that page is always the last line for the rest.
 *
 * Security assumptions: the caller checked for a signed-in staff user; pages and actions are filtered by role here only
 * for display. The text is untrusted: a bound LIKE value with % _ \ escaped, and at least two characters before records
 * are searched. Labels are plain text (the page sets them as text) and addresses are fixed paths with whole-number ids.
 * Contacts show a name, title and client, no email or phone, and are audited as a contacts view, as the Search page does.
 */
final class QuickFind
{
    /** Most rows of each kind of record. */
    private const EACH = 6;
    /** Most clients the switcher lists (typing narrows them). */
    private const CLIENTS = 100;

    /**
     * Matches for $q: clients, actions, pages, settings, devices, contacts and licenses. With no text, the actions and the pages
     * nearest to hand. $clientId: the client whose page this was opened on, or 0.
     * @return list<array{label:string,items:list<array>}>
     */
    public static function find(string $q, int $clientId): array
    {
        $client = $clientId ? DB::one('SELECT id, name, psa_id FROM clients WHERE id = ?', [$clientId]) : null;
        $actions = self::matching(self::actions($client), $q);
        $pages = self::matching(self::pages(), $q);
        $clientPages = $client ? self::matching(self::clientPages($client), $q) : [];
        $groups = [];
        if (mb_strlen($q) >= 2) {
            $groups[] = ['label' => 'Clients', 'items' => array_map(fn($c) => self::item($c['name'], $c['industry'], 'fa-building', '/clients/' . (int) $c['id']), self::clientRows($q, self::EACH))];
        }
        $groups[] = ['label' => 'Actions', 'items' => $actions];
        if ($client) {
            $groups[] = ['label' => $client['name'], 'items' => $clientPages];
        }
        $groups[] = ['label' => 'Pages', 'items' => $q === '' && $client ? [] : $pages];
        if (mb_strlen($q) >= 2) {
            $groups[] = ['label' => 'Settings', 'items' => array_slice(self::matching(self::settings(), $q), 0, self::EACH)]; // 2.55.0
            array_push($groups, ...self::records($q));
            $groups[] = ['label' => 'Search', 'items' => [self::item('All results for "' . $q . '"', null, 'fa-magnifying-glass', '/search?q=' . rawurlencode($q))]];
        }
        return array_values(array_filter($groups, fn($g) => (bool) $g['items']));
    }

    /**
     * The client switcher: clients in planning whose name matches $q, each linking to the page $nav (a client menu key)
     * of its own; not the one being looked at.
     * @return list<array{label:string,items:list<array>}>
     */
    public static function clients(string $q, int $clientId, string $nav): array
    {
        $page = null;
        if ($nav !== 'overview' && ($now = DB::one('SELECT id, psa_id FROM clients WHERE id = ?', [$clientId]))) {
            foreach (Menu::client($now) as $i) {
                $page = $i[0] === $nav ? $i[2] : $page;
            }
        }
        $rows = self::clientRows($q, self::CLIENTS + 1, $clientId);
        $more = count($rows) > self::CLIENTS;
        $items = array_map(fn($c) => self::item($c['name'], $c['industry'], 'fa-building', Menu::clientPage($c, $nav)), array_slice($rows, 0, self::CLIENTS));
        return $items ? [['label' => ($page !== null ? "Open $page for" : 'Open client') . ($more ? ' (first ' . self::CLIENTS . '; type to narrow)' : ''), 'items' => $items]] : [];
    }

    /** One result line; $extra adds modal, blank or words (more text it's found by, not sent to the page). */
    private static function item(string $label, ?string $sub, string $icon, ?string $href, array $extra = []): array
    {
        return ['label' => $label, 'sub' => $sub !== null && $sub !== '' ? $sub : null, 'icon' => $icon, 'href' => $href] + $extra;
    }

    /** Items whose label, second line or extra words contain every word of $q; the extra words are taken off. */
    private static function matching(array $items, string $q): array
    {
        $words = array_filter(preg_split('/\s+/', mb_strtolower($q)) ?: [], fn($w) => $w !== '');
        $out = array_filter($items, function (array $i) use ($words): bool {
            $hay = mb_strtolower($i['label'] . ' ' . ($i['words'] ?? ''));
            foreach ($words as $w) {
                if (!str_contains($hay, $w)) {
                    return false;
                }
            }
            return true;
        });
        return array_values(array_map(fn($i) => array_diff_key($i, ['words' => 1]), $out));
    }

    /** What this person can start from here. The windows (modal) are on the page already; one that isn't is left out there. */
    private static function actions(?array $client): array
    {
        $out = [];
        $tech = Auth::can('tech');
        if ($client) {
            $c = '/clients/' . (int) $client['id'];
            if ($tech) {
                $out[] = self::item('Add project', $client['name'], 'fa-plus', "$c/roadmap?add=1", ['words' => 'new roadmap']);
                $out[] = self::item('Add action item', $client['name'], 'fa-plus', '/todo?add=1&client=' . (int) $client['id'], ['words' => 'new task todo to do']);
                $out[] = self::item('Add document', $client['name'], 'fa-plus', '/documents/add?client=' . (int) $client['id'], ['words' => 'new policy upload file template']);
                $out[] = self::item('Add device', $client['name'], 'fa-plus', "$c/devices?add=1", ['words' => 'new asset']);
            }
            $out[] = self::item('Business review pack (QBR)', $client['name'], 'fa-book-open', "$c/report/qbr", ['blank' => true, 'words' => 'report print']);
        }
        if ($tech) {
            $out[] = self::item('Schedule meeting', null, 'fa-handshake', null, ['modal' => '#modal-meeting', 'words' => 'new book review qbr']);
            if (!$client) {
                $out[] = self::item('Add action item', null, 'fa-plus', '/todo?add=1', ['words' => 'new task todo to do']);
            }
            if (!$client) {
                $out[] = self::item('Add document', null, 'fa-plus', '/documents/add', ['words' => 'new policy upload file template']);
            }
            $out[] = self::item('New client', null, 'fa-user-plus', '/clients?add=1', ['words' => 'add']);
        }
        return $out;
    }

    /** The client's own menu. */
    private static function clientPages(array $client): array
    {
        return array_map(fn($i) => self::item($i[2], null, $i[3], $i[1]), Menu::client($client));
    }

    /** The main menu, Administration, its tabs and the Settings pages, as far as this person's role goes. */
    private static function pages(): array
    {
        $out = [];
        $add = function (string $label, ?string $sub, string $icon, string $href, string $words = '') use (&$out): void {
            $out[$href] ??= self::item($label, $sub, $icon, $href, ['words' => $words]);
        };
        foreach (Menu::main(false) as $items) {
            foreach ($items as $i) {
                if (Auth::can($i[4])) {
                    $add($i[2], null, $i[3], $i[1]);
                }
            }
        }
        $add('Calendar', 'Meetings', 'fa-calendar-days', '/calendar');
        $add('Renewals', 'Licensing', 'fa-calendar-check', '/renewals', 'contracts expire');
        foreach (Todo::adminTabs() as $tabs) {
            foreach ($tabs as $t) {
                if (Auth::can($t['role'])) {
                    $add($t['label'], null, $t['icon'], $t['href']);
                }
            }
        }
        foreach (Todo::adminSections() as $i) {
            $add($i[2], 'Administration', $i[3], $i[1]);
        }
        if (Auth::can('admin')) {
            foreach (Menu::SETTINGS as [$href, $label, $icon]) {
                $add($label, 'Settings', str_replace(' fab', '', $icon) === 'fa-windows' ? 'fa-desktop' : $icon, $href, 'settings');
            }
        }
        $add('Your account', null, 'fa-user-gear', '/account', 'password 2fa two-factor light dark theme');
        $add('Help & how-to', null, 'fa-circle-question', '/help', 'guides what\'s new');
        return array_values($out);
    }

    /** Single settings by name (2.55.0; admins), each leading to its field. */
    private static function settings(): array
    {
        return Auth::can('admin') ? array_map(fn($s) => self::item($s[2], Menu::SETTINGS[$s[0]][1], 'fa-gear', $s[4], ['words' => 'settings ' . $s[3] . ' ' . Menu::SETTINGS[$s[0]][1]]), SettingsFind::all()) : [];
    }

    /** Clients in planning whose name contains $q (all of them for ''), those starting with it first. */
    private static function clientRows(string $q, int $limit, int $except = 0): array
    {
        $esc = self::like($q);
        return DB::all('SELECT id, name, industry, psa_id FROM clients WHERE is_archived = 0 AND planning_excluded = 0 AND id <> ? AND name LIKE ? ORDER BY name LIKE ? DESC, name LIMIT ' . max(1, $limit),
            [$except, "%$esc%", "$esc%"]);
    }

    /** $q for a LIKE, its own wildcards taken literally. */
    private static function like(string $q): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    }

    /**
     * Documents (2.58.0, by title), devices, contacts and licenses of clients in planning, a few of each, by the fields the Search page uses. Contacts
     * first: noting that they were seen writes to the session, which is closed after.
     */
    private static function records(string $q): array
    {
        $like = '%' . self::like($q) . '%';
        $contacts = DB::all('SELECT k.name, k.title, k.client_id, c.name AS client_name FROM contacts k JOIN clients c ON c.id = k.client_id
            WHERE k.archived_at IS NULL AND c.is_archived = 0 AND c.planning_excluded = 0 AND (k.name LIKE ? OR k.email LIKE ? OR k.phone LIKE ? OR k.mobile LIKE ?) ORDER BY k.name LIMIT ' . self::EACH, array_fill(0, 4, $like));
        if ($contacts) {
            // Not the text typed: it changes with every key, and each would be a line of its own in the log
            Audit::access('contacts', 'find anything: ' . implode(', ', array_values(array_unique(array_map(fn($k) => '#' . $k['client_id'], $contacts)))));
        }
        // Nothing after this needs the session: let it go, so the next letter's search (or the page being opened) isn't
        // kept waiting for this one
        session_write_close();
        $devices = array_map(fn($d) => self::item((string) $d['name'] !== '' ? $d['name'] : 'Device ' . $d['id'], implode(' · ', array_filter([$d['client_name'], $d['model']])), 'fa-desktop', '/devices/' . (int) $d['id']),
            DB::all("SELECT DISTINCT d.id, COALESCE(NULLIF(d.display_name, ''), d.system_name) AS name, d.model, COALESCE(cm.name, cn.name) AS client_name
                FROM devices d " . \Align\Lifecycle\Lifecycle::CLIENT_JOIN . ' LEFT JOIN device_overrides o ON o.device_id = d.id
                WHERE d.removed_at IS NULL AND COALESCE(cm.planning_excluded, cn.planning_excluded, 0) + COALESCE(cm.is_archived, cn.is_archived, 0) = 0
                AND (d.display_name LIKE ? OR d.system_name LIKE ? OR d.serial LIKE ? OR d.last_user LIKE ? OR d.model LIKE ? OR d.ip_address LIKE ? OR o.asset_tag LIKE ?)
                ORDER BY name LIMIT ' . self::EACH, array_fill(0, 7, $like)));
        $licenses = DB::all('SELECT l.name, l.client_id, c.name AS client_name FROM licenses l JOIN clients c ON c.id = l.client_id
            WHERE l.retired_at IS NULL AND c.is_archived = 0 AND c.planning_excluded = 0 AND (l.name LIKE ? OR l.vendor LIKE ?) ORDER BY l.name, c.name LIMIT ' . self::EACH, [$like, $like]);
        $docs = DB::all("SELECT d.id, d.title, d.status, c.name AS client_name FROM documents d LEFT JOIN clients c ON c.id = d.client_id
            WHERE d.status <> 'archived' AND (d.client_id IS NULL OR (c.is_archived = 0 AND c.planning_excluded = 0)) AND d.title LIKE ? ORDER BY d.updated_at DESC LIMIT " . self::EACH, [$like]); // 2.58.0
        return [
            ['label' => 'Documents', 'items' => array_map(fn($d) => self::item($d['title'], implode(' · ', array_filter([$d['client_name'] ?? 'Internal', $d['status'] === 'draft' ? 'Draft' : null])), 'fa-file-lines', '/documents/' . (int) $d['id']), $docs)],
            ['label' => 'Devices', 'items' => $devices],
            ['label' => 'Contacts', 'items' => array_map(fn($k) => self::item($k['name'], implode(' · ', array_filter([$k['client_name'], $k['title']])), 'fa-address-book', '/clients/' . (int) $k['client_id'] . '/contacts'), $contacts)],
            ['label' => 'Licenses', 'items' => array_map(fn($l) => self::item($l['name'], $l['client_name'], 'fa-key', '/clients/' . (int) $l['client_id'] . '/licenses'), $licenses)],
        ];
    }
}
