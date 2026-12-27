<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Auth;
use Align\DB;
use Align\View;
use Align\Workflow\ActionItems;
use Align\Workflow\QuickFind;
use Align\Workflow\WorkList;

/**
 * 1.42: the To do list, the top-bar search and a client's Reports page.
 *
 * Security assumptions: the To do list is for techs and admins; search and the Reports page for any staff role.
 * Search text is untrusted: cut to 100 characters, used only as a bound LIKE value with % _ \ escaped, at least two
 * characters before anything is searched, and every list is capped. Contacts found are audited as a contacts view.
 */
final class TodoController
{
    /**
     * To do (2.52.0: the one work list). ?who= everyone's, mine or unassigned (remembered per person), ?show= one kind,
     * ?client= one client, ?state= snoozed or done instead of what's waiting; ?open= an action item's window. Unknown
     * values are ignored. Techs and admins.
     */
    public static function index(): void
    {
        $u = Auth::requireRole('tech'); // everything on it is work for techs and admins
        $uid = (int) $u['id'];
        $who = isset(WorkList::VIEWS[query('who')]) ? query('who') : null;
        if ($who !== null && $who !== WorkList::savedView($u)) {
            DB::run('UPDATE users SET work_view = ? WHERE id = ?', [$who, $uid]); // their own preference, so not audited
        }
        $who ??= WorkList::savedView($u);
        $state = in_array(query('state'), ['snoozed', 'done'], true) ? query('state') : '';
        $client = ctype_digit(query('client')) ? (int) query('client') : 0;
        $all = WorkList::forUser($u);
        $waiting = array_values(array_filter($all, fn($i) => !$i['hidden']));
        $snoozed = array_values(array_filter($all, fn($i) => $i['hidden']));
        WorkList::remember($u, count(WorkList::view($waiting, 'mine', $uid)));
        $list = $state === 'snoozed' ? $snoozed : $waiting;
        // Every client with something on the list, for the filter (and the one chosen, when its last item is done)
        $clients = [];
        foreach ($all as $i) {
            if ($i['client_id'] !== null && $i['client'] !== null) {
                $clients[$i['client_id']] = (string) $i['client'];
            }
        }
        if ($client && !isset($clients[$client])) {
            $clients[$client] = (string) DB::value('SELECT name FROM clients WHERE id = ?', [$client]);
        }
        asort($clients, SORT_NATURAL | SORT_FLAG_CASE);
        if ($client) {
            $list = array_values(array_filter($list, fn($i) => $i['client_id'] === $client));
        }
        $views = array_map(fn($v) => count(WorkList::view($list, $v, $uid)), array_combine(array_keys(WorkList::VIEWS), array_keys(WorkList::VIEWS)));
        $list = WorkList::view($list, $who, $uid);
        $by = array_count_values(array_column($list, 'category'));
        $show = isset(WorkList::CATEGORIES[query('show')]) || query('show') === 'urgent' ? query('show') : '';
        $urgent = count(array_filter($list, fn($i) => $i['group'] === 'urgent'));
        $total = count($list);
        if ($show !== '') {
            $list = array_values(array_filter($list, fn($i) => $show === 'urgent' ? $i['group'] === 'urgent' : $i['category'] === $show));
        }
        $done = [];
        if ($state === 'done') {
            $done = array_values(array_filter(ActionItems::done(), fn($r) => (!$client || (int) $r['client_id'] === $client)
                && ($who === 'all' || ($who === 'mine' ? (int) $r['owner_id'] === $uid || (int) $r['done_by'] === $uid : $r['owner_id'] === null))));
        }
        $limit = \Align\Paging::limit();
        View::render('todo/index', [
            'title' => 'To do',
            'nav' => 'todo',
            'items' => array_slice($list, 0, $limit),
            'found' => count($list),
            'projects' => array_values(array_filter($list, fn($i) => !empty($i['project']))),
            'total' => $total,
            'urgent' => $urgent,
            'by' => $by,
            'views' => $views,
            'who' => $who,
            'show' => $show,
            'state' => $state,
            'snoozedCount' => count(WorkList::view(array_filter($snoozed, fn($i) => !$client || $i['client_id'] === $client), $who, $uid)), // as its list will be
            'done' => array_slice($done, 0, $limit),
            'doneFound' => count($done),
            'clientId' => $client,
            'clients' => $clients,
            'staff' => WorkList::staff(),
            'admins' => WorkList::staff('admin'),
            'me' => $uid,
            'formClients' => WorkController::clients(),
            'openItem' => ctype_digit(query('open')) ? ActionItems::get((int) query('open')) : null,
            'moreUrl' => \Align\Paging::moreUrl($limit),
        ]);
    }

    /**
     * One search box for clients, devices, contacts and licenses (name, serial, asset tag, last user, email, vendor). Any staff
     * role. Clients include archived and removed ones (marked); devices (also those with no client yet), contacts
     * and licenses only those of clients in planning, as on their own pages.
     */
    public static function search(): void
    {
        Auth::require();
        $q = \Align\Paging::q();
        $res = ['clients' => [], 'devices' => [], 'contacts' => [], 'licenses' => []];
        if (mb_strlen($q) >= 2) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $res['clients'] = DB::all('SELECT id, name, industry, is_archived, planning_excluded FROM clients WHERE name LIKE ? ORDER BY is_archived, planning_excluded, name LIMIT 25', [$like]);
            // Devices: indexed-free LIKE over the columns people search by; the rest of the row comes from Lifecycle for the table
            $ids = array_map('intval', array_column(DB::all("SELECT d.id FROM devices d LEFT JOIN device_overrides o ON o.device_id = d.id WHERE d.removed_at IS NULL
                AND (d.display_name LIKE ? OR d.system_name LIKE ? OR d.serial LIKE ? OR d.last_user LIKE ? OR d.model LIKE ? OR d.ip_address LIKE ? OR o.asset_tag LIKE ?)
                ORDER BY d.display_name LIMIT 26", array_fill(0, 7, $like)), 'id')); // 2.21.0: and the asset tag
            $lc = new \Align\Lifecycle\Lifecycle();
            foreach ($ids as $id) {
                $d = $lc->devices(null, false, $id)[0] ?? null;
                if ($d && !$d['client_inactive'] && count($res['devices']) < 25) { // same clients as Devices & assets
                    $res['devices'][] = $d;
                }
            }
            $res['moreDevices'] = count($ids) > 25;
            $res['contacts'] = DB::all('SELECT k.id, k.name, k.title, k.email, k.phone, k.client_id, c.name AS client_name FROM contacts k JOIN clients c ON c.id = k.client_id
                WHERE k.archived_at IS NULL AND c.is_archived = 0 AND c.planning_excluded = 0 AND (k.name LIKE ? OR k.email LIKE ? OR k.phone LIKE ? OR k.mobile LIKE ?) ORDER BY k.name LIMIT 25', array_fill(0, 4, $like));
            if ($res['contacts']) {
                $cids = array_values(array_unique(array_map(fn($k) => '#' . $k['client_id'], $res['contacts'])));
                \Align\Audit::access('contacts', 'search "' . $q . '": ' . implode(', ', $cids));
            }
            $res['licenses'] = DB::all('SELECT l.id, l.name, l.vendor, l.seats, l.expire_date, l.client_id, c.name AS client_name FROM licenses l JOIN clients c ON c.id = l.client_id
                WHERE l.retired_at IS NULL AND c.is_archived = 0 AND c.planning_excluded = 0 AND (l.name LIKE ? OR l.vendor LIKE ?) ORDER BY l.name, c.name LIMIT 25', [$like, $like]);
        }
        View::render('todo/search', ['title' => $q !== '' ? "Search: $q" : 'Search', 'nav' => 'search', 'q' => $q, 'res' => $res]);
    }

    /**
     * 2.51.0 Find anything (Ctrl K) as JSON: QuickFind::find(), or with ?mode=clients the client switcher. Any staff role.
     * ?q= is cut to 100 characters, ?client= to a whole number and ?nav= to a menu key. Not cached: it holds client names.
     */
    public static function quick(): void
    {
        Auth::require();
        $q = \Align\Paging::q();
        $client = ctype_digit(query('client')) ? (int) query('client') : 0;
        $nav = preg_match('/^[a-z]{1,20}$/', query('nav')) ? query('nav') : '';
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        // (QuickFind closes the session once the contacts it found are noted in the audit log)
        echo json_encode(['groups' => query('mode') === 'clients' ? QuickFind::clients($q, $client, $nav) : QuickFind::find($q, $client)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** A client's reports in one place (the same list as the client header's Reports menu, with what each holds). Any staff role. */
    public static function clientReports(int $id): void
    {
        Auth::require();
        $client = ClientController::load($id);
        View::render('todo/client_reports', [
            'title' => $client['name'] . ' · Reports',
            'nav' => 'clients',
            'client' => $client,
            'clientNav' => 'reports',
            // 2.33.0 one compliance report per assigned framework
            'frameworks' => DB::all('SELECT f.id, f.name FROM client_frameworks cf JOIN compliance_frameworks f ON f.id = cf.framework_id WHERE cf.client_id = ? ORDER BY f.name', [$id]),
        ]);
    }
}
