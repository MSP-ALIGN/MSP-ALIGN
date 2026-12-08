<?php
declare(strict_types=1);

namespace Align\Workflow;

use Align\Auth;
use Align\DB;
use Align\Lifecycle\Lifecycle;

/**
 * The To do list (1.42): one place for everything waiting on the team, from every client. Each item is a
 * count worked out from live data, so it leaves the list by itself once the work is done. Projects whose quarter has
 * come and that have no ticket yet are listed one by one (2.2.2, Roadmap\ProjectTickets).
 *
 * Security assumptions: everything here is work for techs and admins; viewers get an empty list (the To do page
 * also requires tech). Provider keys put into SQL are reduced to [a-z0-9_-]. Texts are plain text with same-site links.
 */
final class Todo
{
    public const CATEGORIES = ['projects' => 'Projects', 'hardware' => 'Hardware', 'licensing' => 'Licensing', 'integrations' => 'Integrations', 'clients' => 'From clients'];

    private static ?array $items = null;

    /**
     * 2.2.2: projects ready to start come first, one line each, with 'project' set (the view shows Not yet and
     * Ready to start for them instead of the usual button).
     * @return list<array{key:string,category:string,icon:string,tone:string,title:string,detail:string,link:string,action:string,count:int,project?:array}>
     */
    public static function items(): array
    {
        if (self::$items !== null) {
            return self::$items;
        }
        if (!Auth::can('tech')) {
            return self::$items = []; // viewers have nothing to act on
        }
        $out = [];
        $plural = fn(int $n, string $one, string $many) => $n . ' ' . ($n === 1 ? $one : $many);
        $psa = psa_on() ? psa_name() : null;
        $cur = \Align\Roadmap\Plan::quarters()[\Align\Roadmap\Plan::currentIndex()]['start'];
        foreach (\Align\Roadmap\ProjectTickets::due() as $r) {
            [$catLabel, $catIcon] = \Align\Roadmap\Roadmap::category($r['category']);
            $q = \Align\Roadmap\Plan::quarterFor((string) $r['target_quarter'])['label'] ?? '';
            $n = (int) $r['device_count'];
            $out[] = ['key' => 'project-' . (int) $r['id'], 'category' => 'projects', 'icon' => $catIcon, 'tone' => $r['target_quarter'] < $cur ? 'warning' : 'primary',
                'title' => $r['title'], 'client' => $r['client_name'],
                'detail' => ($r['target_quarter'] < $cur ? "$q, overdue" : $q) . ' · ' . $catLabel . ' · ' . (\Align\Roadmap\Roadmap::STATUSES[$r['status']][0] ?? $r['status'])
                    . ' · ' . money((float) $r['cost']) . ($n ? ' · ' . $plural($n, 'device', 'devices') : ''),
                'overdue' => $r['target_quarter'] < $cur,
                'error' => $r['ticket_error'] !== null ? 'Last try ' . fmt_date((string) $r['ticket_error_at'], 'short') . ': ' . $r['ticket_error'] : null,
                'link' => '/clients/' . (int) $r['client_id'] . '/roadmap#modal-roadmap-' . (int) $r['id'], 'action' => 'Ready to start', 'count' => 1,
                // ticket: Ready to start makes its ticket; false: it marks the project started (no PSA, or an unlinked client)
                'project' => ['id' => (int) $r['id'], 'client_id' => (int) $r['client_id'], 'title' => $r['title'], 'client' => $r['client_name'],
                    'ticket' => \Align\Roadmap\ProjectTickets::makesTicket((string) $r['client_psa_id'])]];
        }
        if ($n = Lifecycle::unassignedCount()) {
            $out[] = ['key' => 'unassigned', 'category' => 'hardware', 'icon' => 'fa-circle-question', 'tone' => 'warning',
                'title' => $plural($n, 'device needs a type', 'devices need a type'),
                'detail' => ($psa ? "$psa assets" : 'Devices') . " the sync couldn't categorize. Until they have a type they aren't in lifecycle plans or budgets.",
                'link' => '/devices/unassigned', 'action' => 'Categorize', 'count' => $n];
        }
        $n = (int) DB::value('SELECT COUNT(*) FROM licenses l JOIN clients c ON c.id = l.client_id
            WHERE l.retired_at IS NULL AND l.unit_price IS NULL AND c.planning_excluded = 0 AND c.is_archived = 0');
        if ($n) {
            $out[] = ['key' => 'unpriced', 'category' => 'licensing', 'icon' => 'fa-key', 'tone' => 'warning',
                'title' => $plural($n, 'license needs a price', 'licenses need a price'), 'detail' => 'Needed for budgets and the licensing report.',
                'link' => '/licenses?filter=unpriced', 'action' => 'Price them', 'count' => $n];
        }
        if (Auth::can('tech')) {
            foreach (array_merge(array_values(\Align\Providers\Providers::rmmConfigured()), array_values(\Align\Providers\Providers::backupConfigured())) as $c) {
                $k = preg_replace('/[^a-z0-9_-]/', '', $c->key());
                // Clients with no link at all (a client kept unlinked on purpose has a row with no id and isn't counted)
                $n = (int) DB::value("SELECT COUNT(*) FROM clients c WHERE c.is_archived = 0 AND c.planning_excluded = 0 AND c.is_demo = 0
                    AND NOT EXISTS (SELECT 1 FROM client_links l WHERE l.client_id = c.id AND l.provider = '$k')"
                    // 2.26.0 a client set to not need backups (in any backup product) isn't missing a backup link
                    . ($c instanceof \Align\Integrations\BackupConnector ? " AND NOT EXISTS (SELECT 1 FROM client_links n WHERE n.client_id = c.id AND n.match_method = 'not_needed' AND n.external_id IS NULL)" : ''));
                if ($n) {
                    $out[] = ['key' => "mapping-$k", 'category' => 'integrations', 'icon' => 'fa-link', 'tone' => 'warning',
                        'title' => $plural($n, 'client', 'clients') . ' not linked to ' . $c->name(),
                        'detail' => 'Link each one on Client mapping, or set it to Not linked if it has nothing there.',
                        'link' => '/mapping?tool=' . rawurlencode($k) . '&show=missing', 'action' => 'Client mapping', 'count' => $n]; // 2.38.0 that tool's tab
                }
            }
            if (\Align\Backup\Backup::enabled() && ($n = \Align\Backup\Backup::hostedUnmatched())) {
                $out[] = ['key' => 'hosted', 'category' => 'integrations', 'icon' => 'fa-building', 'tone' => 'info',
                    'title' => $plural($n, 'hosted backup machine', 'hosted backup machines') . ' to match',
                    'detail' => 'Backups on your own backup server that aren\'t assigned to a client yet.',
                    'link' => '/mapping/backups', 'action' => 'Match', 'count' => $n];
            }
            // 2.15.0 Tech closet: overdue checkouts and low stock, one line per closet
            try {
                foreach (\Align\Closet\Closet::overdueByOwner() as $o) {
                    $n = (int) $o['n'];
                    $out[] = ['key' => 'closet-overdue-' . ($o['owner'] ?? 'msp'), 'category' => 'hardware', 'icon' => 'fa-boxes-stacked', 'tone' => 'warning',
                        'title' => $plural($n, 'checkout', 'checkouts') . ' overdue' . ($o['owner'] ? " at {$o['name']}" : ' from your stock'),
                        'detail' => 'Tech closet items past their due date. Check them in, or chase them up.',
                        'link' => $o['owner'] ? '/clients/' . (int) $o['owner'] . '/closet#checked-out' : '/closet', 'action' => 'Tech closet', 'count' => $n];
                }
                foreach (\Align\Closet\Closet::lowByOwner() as $o) {
                    $n = (int) $o['n'];
                    $out[] = ['key' => 'closet-low-' . ($o['owner'] ?? 'msp'), 'category' => 'hardware', 'icon' => 'fa-arrow-trend-down', 'tone' => 'info',
                        'title' => $plural($n, 'closet item', 'closet items') . ' running low' . ($o['owner'] ? " at {$o['name']}" : ' in your stock'),
                        'detail' => 'Fewer on the shelf than the minimum you set.',
                        'link' => $o['owner'] ? '/clients/' . (int) $o['owner'] . '/closet' : '/closet', 'action' => 'Restock', 'count' => $n];
                }
            } catch (\Throwable) {
                // before the 2.15.0 migration has run
            }
            try {
                $subs = DB::all("SELECT s.client_id, c.name, s.kind, COUNT(*) AS n FROM portal_submissions s JOIN clients c ON c.id = s.client_id
                    WHERE s.status = 'pending' GROUP BY s.client_id, c.name, s.kind ORDER BY c.name, s.kind");
            } catch (\Throwable) {
                $subs = [];
            }
            // 2.40.0 recurring compliance tasks due within 30 days or overdue, and client answers waiting for review
            try {
                $byClient = [];
                foreach (\Align\Compliance\Tasks::dueAll() as $t) {
                    $byClient[$t['client_id']]['name'] = $t['client_name'];
                    $byClient[$t['client_id']]['tasks'][] = $t;
                }
                foreach ($byClient as $cid => $b) {
                    $n = count($b['tasks']);
                    $over = count(array_filter($b['tasks'], fn($t) => $t['state'] === 'overdue'));
                    $out[] = ['key' => "ctask-$cid", 'category' => 'clients', 'icon' => 'fa-rotate', 'tone' => $over ? 'danger' : 'warning',
                        'title' => $plural($n, 'compliance task', 'compliance tasks') . ($over ? ' overdue' : ' due soon') . " for {$b['name']}",
                        'detail' => implode(', ', array_map(fn($t) => $t['label'], array_slice($b['tasks'], 0, 4))) . ($n > 4 ? ', …' : '') . '. Mark each done with a note or document.',
                        'link' => '/clients/' . (int) $cid . '/compliance#compliance-tasks', 'action' => 'Open', 'count' => $n];
                }
                foreach (\Align\Compliance\ClientQuestions::waitingAll() as $w) {
                    $n = (int) $w['n'];
                    $out[] = ['key' => "canswer-{$w['client_id']}", 'category' => 'clients', 'icon' => 'fa-inbox', 'tone' => 'info',
                        'title' => $plural($n, 'compliance answer', 'compliance answers') . " from {$w['client_name']}",
                        'detail' => 'The client answered questions from a guided setup. Accept or decline each before it counts.',
                        'link' => '/clients/' . (int) $w['client_id'] . '/compliance', 'action' => 'Review', 'count' => $n];
                }
            } catch (\Throwable) {
                // before the 2.40.0 migration has run
            }
            try {
                foreach (\Align\Docs\ClientFields::waitingAll() as $w) { // 2.44.0 answers for documents from the client
                    $n = (int) $w['n'];
                    $out[] = ['key' => "cfield-{$w['client_id']}", 'category' => 'clients', 'icon' => 'fa-inbox', 'tone' => 'info',
                        'title' => $plural($n, 'document answer', 'document answers') . " from {$w['client_name']}",
                        'detail' => 'The client answered questions for its documents. Accept or decline each before it counts.',
                        'link' => '/clients/' . (int) $w['client_id'] . '/document-answers#client-answers', 'action' => 'Review', 'count' => $n];
                }
            } catch (\Throwable) {
                // before the 2.44.0 migration has run
            }
            foreach ($subs as $s) {
                $n = (int) $s['n'];
                $what = $s['kind'] === 'license' ? $plural($n, 'suggested license', 'suggested licenses') : $plural($n, 'suggested budget item', 'suggested budget items');
                $out[] = ['key' => "sub-{$s['client_id']}-{$s['kind']}", 'category' => 'clients', 'icon' => 'fa-inbox', 'tone' => 'info',
                    'title' => "$what from {$s['name']}", 'detail' => 'Sent from the client portal. Add it (edited if needed) or decline it with a note.',
                    'link' => '/clients/' . (int) $s['client_id'] . '/' . ($s['kind'] === 'license' ? 'licenses' : 'budget'), 'action' => 'Review', 'count' => $n];
            }
        }
        return self::$items = $out;
    }

    /** Number of open items, for the menu badge. */
    public static function count(): int
    {
        try {
            return count(self::items());
        } catch (\Throwable $e) {
            error_log('[msp-align] to do count: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * The tabs of the menu items that group several pages (Administration → Integrations and People, 2.35.0; Onboarding → Contracts and
     * New clients), by page nav key. 'role' only hides a tab; each page checks the role again.
     */
    public static function adminTabs(): array
    {
        $backup = \Align\Backup\Backup::enabled();
        return [
            'integrations' => [
                'integrations' => ['label' => 'Integrations', 'href' => '/integrations', 'icon' => 'fa-plug', 'role' => 'admin'], // 2.16.0: one name
                'mapping' => ['label' => 'Client mapping', 'href' => '/mapping', 'icon' => 'fa-link', 'role' => 'tech'],
                ...($backup ? ['hosted-backups' => ['label' => 'Hosted backups', 'href' => '/mapping/backups', 'icon' => 'fa-building', 'role' => 'tech',
                    'badge' => Auth::can('tech') ? \Align\Backup\Backup::hostedUnmatched() : 0]] : []),
                'sync' => ['label' => 'Sync history', 'href' => '/sync', 'icon' => 'fa-clock', 'role' => 'viewer'],
            ],
            'people' => [
                'users' => ['label' => 'Staff', 'href' => '/users', 'icon' => 'fa-user-shield', 'role' => 'admin'],
                'portal-users' => ['label' => 'Client portal users', 'href' => '/portal-users', 'icon' => 'fa-door-open', 'role' => 'tech'],
            ],
            // 2.2: the Onboarding section of the menu
            'contracts' => [
                'contracts' => ['label' => 'Contracts', 'href' => '/contracts', 'icon' => 'fa-file-signature', 'role' => 'tech'],
                'contract-templates' => ['label' => 'Contract templates', 'href' => '/contracts/templates', 'icon' => 'fa-shapes', 'role' => 'admin'],
            ],
            'newclients' => [
                'newclients' => ['label' => 'New clients', 'href' => '/onboarding', 'icon' => 'fa-mountain-sun', 'role' => 'tech'],
                'welcome' => ['label' => 'Welcome email & guide', 'href' => '/settings/onboarding', 'icon' => 'fa-envelope-open-text', 'role' => 'admin'],
            ],
        ];
    }

    /**
     * 2.35.0 The Administration area (the user menu's Administration, its overview page /admin and the sidebar shown on
     * its pages): [key, href, label, icon, role, badge, description], only those the signed-in user's role may open.
     * Integrations and Staff & portal users open their first tab the user can see (adminTabs). Badges: integrations in
     * an error state and an update waiting (admins only). Labels and descriptions are fixed strings.
     */
    public static function adminSections(): array
    {
        static $memo = []; // once per request and role: the layout and the overview page both ask
        $role = (string) (Auth::user()['role'] ?? '');
        if (isset($memo[$role])) {
            return $memo[$role];
        }
        return $memo[$role] = self::buildAdminSections();
    }

    /** adminSections() worked out (see there). */
    private static function buildAdminSections(): array
    {
        $isAdmin = Auth::can('admin');
        $tabs = self::adminTabs();
        $first = fn(string $group) => ($t = array_values(array_filter($tabs[$group], fn($t) => Auth::can($t['role'])))) ? $t[0]['href'] : null;
        $all = [
            ...(($h = $first('integrations')) ? [['integrations', $h, 'Integrations', 'fa-plug', 'viewer', $isAdmin ? \Align\Integrations\Registry::problems() : 0,
                'Connect your PSA, RMM, backups, email and AI; match clients to them; the sync history.']] : []),
            ['libraries', '/libraries', 'Libraries', 'fa-book', 'viewer', 0, 'Templates, vendors, alignment standards and the other lists every client uses.'],
            ...(($h = $first('people')) ? [['people', $h, 'Staff & portal users', 'fa-user-shield', 'viewer', 0, 'Staff sign-ins and roles, and every client\'s portal users.']] : []),
            ['settings', '/settings', 'Settings', 'fa-gear', 'admin', $isAdmin && \Align\System\Agent::updateAvailable() ? 'new' : 0,
                'Company, branding, planning, notifications, updates and backups, diagnostics.'],
            ['audit', '/audit', 'Audit log', 'fa-clock-rotate-left', 'admin', 0, 'Who did what, checked for tampering every night.'],
        ];
        return array_values(array_filter($all, fn($i) => Auth::can($i[4])));
    }

    /** Contracts the client signed that wait for your countersignature (menu badge). */
    public static function contractsWaiting(): int
    {
        try {
            return (int) DB::value("SELECT COUNT(*) FROM contracts WHERE status = 'client_signed'");
        } catch (\Throwable) {
            return 0; // before the 2.2 migration
        }
    }
}
