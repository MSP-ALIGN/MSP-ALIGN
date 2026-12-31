<?php
declare(strict_types=1);

namespace Align\Workflow;

use Align\Auth;
use Align\DB;
use Align\Lifecycle\Lifecycle;

/**
 * The upkeep Align finds for the team (1.42), part of the work list since 2.52.0 (WorkList), and the tabs and sections of
 * the menus. Each item is a count worked out from live data, so it leaves the list by itself once the work is done.
 * Projects whose quarter has come and that have no ticket yet are listed one by one (2.2.2, Roadmap\ProjectTickets).
 *
 * Security assumptions: found() is work for techs and admins, and its callers check that. Provider keys put into SQL are reduced to [a-z0-9_-]. Texts are plain text with same-site links.
 */
final class Todo
{
    /**
     * The upkeep Align finds itself, whoever asks (the caller checks the role: techs and admins). Projects ready to start
     * come first, one line each, with 'project' set (2.2.2: the view shows Not yet and Ready to start for them instead of
     * the usual button). 'category' is one of WorkList::CATEGORIES; client and client_id are null for work that isn't one
     * client's.
     * @return list<array{key:string,category:string,icon:string,tone:string,title:string,detail:string,link:string,action:string,count:int,client?:?string,client_id?:?int,project?:array,owner_id?:?int}>
     */
    public static function found(): array
    {
        $out = [];
        $plural = fn(int $n, string $one, string $many) => $n . ' ' . ($n === 1 ? $one : $many);
        $psa = psa_on() ? psa_name() : null;
        $cur = \Align\Roadmap\Plan::quarters()[\Align\Roadmap\Plan::currentIndex()]['start'];
        foreach (\Align\Roadmap\ProjectTickets::due() as $r) {
            [$catLabel, $catIcon] = \Align\Roadmap\Roadmap::category($r['category']);
            $q = \Align\Roadmap\Plan::quarterFor((string) $r['target_quarter'])['label'] ?? '';
            $n = (int) $r['device_count'];
            $out[] = ['key' => 'project-' . (int) $r['id'], 'category' => 'projects', 'icon' => $catIcon, 'tone' => $r['target_quarter'] < $cur ? 'warning' : 'primary',
                'title' => $r['title'], 'client' => $r['client_name'], 'client_id' => (int) $r['client_id'],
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
                    'title' => $plural($n, 'checkout', 'checkouts') . ' overdue' . ($o['owner'] ? '' : ' from your stock'),
                    'client' => $o['owner'] ? $o['name'] : null, 'client_id' => $o['owner'] ? (int) $o['owner'] : null,
                    'detail' => 'Tech closet items past their due date. Check them in, or chase them up.',
                    'link' => $o['owner'] ? '/clients/' . (int) $o['owner'] . '/closet#checked-out' : '/closet', 'action' => 'Tech closet', 'count' => $n];
            }
            foreach (\Align\Closet\Closet::lowByOwner() as $o) {
                $n = (int) $o['n'];
                $out[] = ['key' => 'closet-low-' . ($o['owner'] ?? 'msp'), 'category' => 'hardware', 'icon' => 'fa-arrow-trend-down', 'tone' => 'info',
                    'title' => $plural($n, 'closet item', 'closet items') . ' running low' . ($o['owner'] ? '' : ' in your stock'),
                    'client' => $o['owner'] ? $o['name'] : null, 'client_id' => $o['owner'] ? (int) $o['owner'] : null,
                    'detail' => 'Fewer on the shelf than the minimum you set.',
                    'link' => $o['owner'] ? '/clients/' . (int) $o['owner'] . '/closet' : '/closet', 'action' => 'Restock', 'count' => $n];
            }
        } catch (\Throwable) {
            // before the 2.15.0 migration has run
        }
        // 2.40.0 recurring compliance tasks due within 30 days or overdue, and client answers waiting for review
        try {
            $byClient = [];
            try { // 2.58.0 a client whose documents to review are listed below isn't also asked to review its policies
                $docWork = \Align\Docs\Status::work();
            } catch (\Throwable) {
                $docWork = ['reviews' => [], 'signing' => []]; // before the 2.58.0 migration has run
            }
            $listed = [];
            foreach ($docWork['reviews'] as $docs) {
                $listed[(int) $docs[0]['client_id']] = ($listed[(int) $docs[0]['client_id']] ?? []) + array_fill_keys(array_column($docs, 'id'), true);
            }
            // Only when each required document is there, and every one the task still waits for is among those listed
            $covered = function (array $t) use ($listed): bool {
                $mine = $listed[(int) $t['client_id']] ?? [];
                $need = $mine ? array_column(\Align\Docs\Overview::required((int) $t['client_id']), 'doc') : [];
                $due = array_filter($need, fn($d) => $d && (string) $d['review_due'] <= (string) $t['next_due']);
                return $due && !array_filter($need, fn($d) => !$d || $d['status'] !== 'active') && !array_filter($due, fn($d) => !isset($mine[$d['id']]));
            };
            foreach (\Align\Compliance\Tasks::dueAll() as $t) {
                if ($t['kind'] === 'policy_review' && $covered($t)) {
                    continue;
                }
                $byClient[$t['client_id']]['name'] = $t['client_name'];
                $byClient[$t['client_id']]['tasks'][] = $t;
            }
            foreach ($byClient as $cid => $b) {
                $n = count($b['tasks']);
                $over = count(array_filter($b['tasks'], fn($t) => $t['state'] === 'overdue'));
                $out[] = ['key' => "ctask-$cid", 'category' => 'compliance', 'icon' => 'fa-rotate', 'tone' => $over ? 'danger' : 'warning',
                    'title' => $plural($over ?: $n, 'compliance task', 'compliance tasks') . ($over ? ' overdue' . ($n > $over ? ', ' . ($n - $over) . ' due soon' : '') : ' due soon'), 'client' => $b['name'], 'client_id' => (int) $cid,
                    'detail' => implode(', ', array_map(fn($t) => $t['label'], array_slice($b['tasks'], 0, 4))) . ($n > 4 ? ', …' : '') . '. Mark each done with a note or document.',
                    'link' => '/clients/' . (int) $cid . '/compliance#compliance-tasks', 'action' => 'Open', 'count' => $over ?: $n]; // (what makes it this urgent)
            }
            foreach (\Align\Compliance\Reviews::due() as $w) { // 2.60.0 a review to start, or to finish
                $late = $w['due_date'] < date('Y-m-d');
                $start = $w['state'] === 'start';
                $out[] = ['key' => "creview-{$w['state']}-{$w['client_id']}-{$w['framework_id']}", 'category' => 'compliance', 'icon' => 'fa-calendar-check', 'tone' => $late ? 'warning' : 'info',
                    'title' => $start ? 'Start the ' . \Align\Compliance\Reviews::suggest((int) $w['client_id'], (int) $w['framework_id'], $w['due_date']) . ': ' . $w['framework'] : 'Finish ' . $w['name'] . ': ' . $w['framework'], 'client' => $w['client_name'], 'client_id' => (int) $w['client_id'],
                    'detail' => ($late ? 'Was due ' : 'Due ') . fmt_date($w['due_date']) . '. ' . ($start ? 'Confirm or change each answer; a copy is kept for next year and for audits.' : 'Look at the controls that are left, then finish it.'),
                    'link' => '/clients/' . (int) $w['client_id'] . '/compliance/' . (int) $w['framework_id'] . '/reviews', 'action' => $start ? 'Start' : 'Open', 'count' => 1];
            }
            foreach (\Align\Compliance\Drift::clients() as $cid => $w) { // 2.60.0
                foreach (['slipped' => ['fa-arrow-trend-down', 'danger', 'compliance answer may have slipped', 'compliance answers may have slipped', 'Marked Met, but an automatic check says otherwise two nights in a row.'],
                    'old' => ['fa-hourglass-end', 'info', 'control with old proof', 'controls with old proof', 'Add newer proof, or say it\'s still current.']] as $k => [$icon, $tone, $one, $many, $why]) {
                    if ($w[$k]) {
                        $first = array_key_first(array_filter($w['fws'], fn($x) => $x[$k]));
                        $out[] = ['key' => "cdrift-$k-$cid", 'category' => 'compliance', 'icon' => $icon, 'tone' => $tone, 'title' => $plural($w[$k], $one, $many), 'client' => $w['name'], 'client_id' => $cid, 'detail' => $why,
                            'link' => "/clients/$cid/compliance/$first?filter=" . ($k === 'old' ? 'oldproof' : 'slipped'), 'action' => 'Review', 'count' => $w[$k]];
                    }
                }
            }
            foreach (\Align\Compliance\Fixes::done() as $w) { // 2.57.0 a finished project whose controls still say Not met or Partial
                $n = (int) $w['n'];
                $out[] = ['key' => "cfixed-{$w['id']}-{$w['framework_id']}", 'category' => 'compliance', 'icon' => 'fa-clipboard-check', 'tone' => 'info',
                    'title' => 'Update ' . $plural($n, 'control', 'controls') . ': "' . $w['title'] . '" is done', 'client' => $w['client_name'], 'client_id' => (int) $w['client_id'],
                    'detail' => 'The project was made to fix ' . ($n === 1 ? 'it' : 'them') . '. Check ' . ($n === 1 ? 'it' : 'each one') . ' and set the new answer.',
                    'link' => '/clients/' . (int) $w['client_id'] . '/compliance/' . (int) $w['framework_id'] . '?project=' . (int) $w['id'], 'action' => 'Update', 'count' => $n];
            }
            foreach (\Align\Compliance\Recheck::clients() as $w) { // 2.56.0 Met answers from before it to confirm
                $n = (int) $w['n'];
                $out[] = ['key' => "crecheck-{$w['client_id']}", 'category' => 'compliance', 'icon' => 'fa-clipboard-question', 'tone' => 'warning',
                    'title' => $plural($n, 'compliance answer', 'compliance answers') . ' to re-check', 'client' => $w['client_name'], 'client_id' => (int) $w['client_id'],
                    'detail' => 'Marked Met by an automatic check or an AI review that may not show it (' . $w['frameworks'] . '). Confirm or change each one.',
                    'link' => '/clients/' . (int) $w['client_id'] . '/compliance/' . (int) $w['framework_id'] . '?filter=recheck', 'action' => 'Review', 'count' => $n];
            }
            foreach (\Align\Compliance\ClientQuestions::waitingAll() as $w) {
                $n = (int) $w['n'];
                $out[] = ['key' => "canswer-{$w['client_id']}", 'category' => 'clients', 'icon' => 'fa-inbox', 'tone' => 'info',
                    'title' => $plural($n, 'compliance answer', 'compliance answers') . ' to review', 'client' => $w['client_name'], 'client_id' => (int) $w['client_id'],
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
                    'title' => $plural($n, 'document answer', 'document answers') . ' to review', 'client' => $w['client_name'], 'client_id' => (int) $w['client_id'],
                    'detail' => 'The client answered questions for its documents. Accept or decline each before it counts.',
                    'link' => '/clients/' . (int) $w['client_id'] . '/document-answers#client-answers', 'action' => 'Review', 'count' => $n];
            }
        } catch (\Throwable) {
            // before the 2.44.0 migration has run
        }
        try { // 2.59.0 what AI finished and nobody looked at yet, for whoever started it
            foreach (\Align\Ai\Jobs::waiting() as $w) {
                [$title, $detail, $icon] = ['draft' => ['AI wrote "' . $w['title'] . '"', 'Check every part, then publish it.', 'fa-file-pen'], 'review' => ['AI compliance review to look over', 'Choose which suggested answers to save. It is discarded after 14 days.', 'fa-clipboard-check'],
                    'document' => ['A document AI read, to look over', 'Choose which vendors and licenses to save. It is discarded after 14 days.', 'fa-file-invoice']][$w['what']];
                $out[] = ['key' => "ai-{$w['what']}-" . (int) $w['id'], 'category' => ['draft' => 'documents', 'review' => 'compliance', 'document' => 'licensing'][$w['what']], 'icon' => $icon, 'tone' => 'info', 'title' => $title, 'client' => $w['client_name'], 'client_id' => (int) $w['client_id'],
                    'owner_id' => $w['user_id'] !== null ? (int) $w['user_id'] : null, 'detail' => $detail, 'link' => (string) $w['url'], 'action' => 'Open', 'count' => 1];
            }
        } catch (\Throwable) {
            // before the 2.59.0 migration has run
        }
        try { // 2.58.0 documents to review, and signatures that need us; each goes to the document's owner
            $w = $docWork ?? \Align\Docs\Status::work();
            foreach ($w['reviews'] as $key => $docs) {
                $d = $docs[0];
                $n = count($docs);
                $over = count(array_filter($docs, fn($x) => $x['review_due'] < date('Y-m-d')));
                $out[] = ['key' => "docreview-$key", 'category' => 'documents', 'icon' => 'fa-file-lines', 'tone' => $over ? 'warning' : 'info',
                    'title' => $over ? $plural($over, 'document review', 'document reviews') . ' overdue' . ($n > $over ? ', ' . ($n - $over) . ' due soon' : '') : $plural($n, 'document', 'documents') . ' to review soon',
                    'client' => $d['client_name'], 'client_id' => $d['client_id'] !== null ? (int) $d['client_id'] : null, 'owner_id' => $d['owner_id'] !== null ? (int) $d['owner_id'] : null,
                    'detail' => implode(', ', array_map(fn($x) => $x['title'], array_slice($docs, 0, 4))) . ($n > 4 ? ', …' : '') . '. Read each one, then mark it reviewed or publish changes.',
                    'link' => $n === 1 ? '/documents/' . (int) $d['id'] : '/documents?show=review&scope=' . ($d['client_id'] !== null ? (int) $d['client_id'] : 'internal'), 'action' => 'Review', 'count' => $over ?: $n];
            }
            foreach ($w['signing'] as $d) {
                $out[] = ['key' => 'docsign-' . (int) $d['request'], 'category' => 'documents', 'icon' => 'fa-file-signature', 'tone' => 'warning',
                    'title' => ['countersign' => 'Countersign: ', 'declined' => 'Signature declined: ', 'expired' => 'Signing links ran out: '][$d['sign']] . $d['title'],
                    'client' => $d['client_name'], 'client_id' => (int) $d['client_id'], 'owner_id' => $d['owner_id'] !== null ? (int) $d['owner_id'] : null,
                    'detail' => ['countersign' => 'Everyone at the client has signed. It\'s complete once you sign.', 'declined' => 'See why, then change it or send it again.', 'expired' => 'Send new links to whoever hasn\'t signed, or cancel the request.'][$d['sign']],
                    'link' => '/documents/' . (int) $d['id'] . '#signatures', 'action' => 'Open', 'count' => 1];
            }
        } catch (\Throwable) {
            // before the 2.58.0 migration has run
        }
        return $out;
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
