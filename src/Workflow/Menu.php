<?php
declare(strict_types=1);

namespace Align\Workflow;

use Align\Auth;
use Align\DB;

/**
 * 2.51.0 The staff menus in one place: the main menu, a client's menu and the Settings pages. The layout draws them, and
 * Find anything (QuickFind) lists the same pages, so the two never disagree about what there is or who may open it.
 * An entry is [key, address, label, icon, role, badge]; the last two are optional.
 *
 * Security assumptions: roles here only decide what is shown; every route checks its own. Addresses are fixed paths or
 * built from whole-number ids. Labels are plain text: escape them in HTML.
 */
final class Menu
{
    /** The Settings pages (admins only): key => [address, label, icon]. */
    public const SETTINGS = [
        'general' => ['/settings', 'General', 'fa-gear'],
        'planning' => ['/settings/planning', 'Planning & lifecycle', 'fa-recycle'],
        'checks' => ['/settings/checks', 'Health & checks', 'fa-heart-pulse'], // 2.16.0: the health score and the pass marks of the checks
        'os' => ['/settings/os', 'OS support dates', 'fa-windows fab'],
        'notifications' => ['/settings/notifications', 'Notifications', 'fa-bell'],
        'branding' => ['/settings/branding', 'Branding', 'fa-palette'],
        'signin' => ['/settings/sign-in', 'Sign-in', 'fa-right-to-bracket'], // 2.43.0: Microsoft 365 sign-in
        'api' => ['/settings/api', 'API', 'fa-code'],
        'system' => ['/settings/system', 'Updates & backups', 'fa-arrows-rotate'],
        'diagnostics' => ['/settings/diagnostics', 'Diagnostics', 'fa-stethoscope'], // 2.2.3: server, database and job health
    ];

    /** The Settings pages by group, for the side list (2.55.0): heading => keys of SETTINGS. */
    public const SETTINGS_GROUPS = [
        'Company' => ['general', 'branding'],
        'Planning' => ['planning', 'checks', 'os'],
        'People & access' => ['signin', 'notifications', 'api'],
        'System' => ['system', 'diagnostics'],
    ];

    /**
     * The main menu, by section heading ('' for the first), in the order of the vCIO's work (1.42). Entries carry the
     * lowest role that may open them; the caller filters. $ready: sign-in is complete, so badges may be counted.
     * @return array<string, list<array>>
     */
    public static function main(bool $ready, int $todoCount = 0): array
    {
        $adminTabs = Todo::adminTabs();
        $firstTab = fn(string $group) => ($t = array_values(array_filter($adminTabs[$group], fn($t) => Auth::can($t['role'])))) ? $t[0]['href'] : null;
        return [
            '' => [
                ['dashboard', '/', 'Dashboard', 'fa-gauge-high', 'viewer'],
                ['todo', '/todo', 'To do', 'fa-list-check', 'tech', $todoCount],
            ],
            'CLIENTS' => [
                ['clients', '/clients', 'Clients', 'fa-users', 'viewer'],
                ['contacts', '/contacts', 'Contacts', 'fa-address-book', 'viewer'],
                ['devices', '/devices', 'Devices & assets', 'fa-desktop', 'viewer'],
                ['closet', '/closet', 'Tech closet', 'fa-boxes-stacked', 'viewer'], // 2.15.0: spare parts and loaners
            ],
            'ONBOARDING' => [
                ...(($h = $firstTab('contracts')) ? [['contracts', $h, 'Contracts', 'fa-file-signature', 'tech', $ready && Auth::can('tech') ? Todo::contractsWaiting() : 0]] : []),
                ...(($h = $firstTab('newclients')) ? [['newclients', $h, 'New clients', 'fa-mountain-sun', 'tech']] : []),
            ],
            'PLANNING' => [
                ['projects', '/projects', 'Projects', 'fa-diagram-project', 'viewer'],
                ['budget', '/budget', 'Budgets', 'fa-coins', 'viewer'],
                ['licenses', '/licenses', 'Licensing & renewals', 'fa-key', 'viewer'], // 2.16.0: Renewals is a tab of Licensing
            ],
            'MEETINGS & REPORTS' => [
                ['meetings', '/meetings', 'Meetings', 'fa-handshake', 'viewer'],
                ['reports', '/reports', 'Reports', 'fa-print', 'viewer'],
            ],
            'COMPLIANCE' => [
                ['compliance', '/compliance', 'Compliance', 'fa-clipboard-check', 'viewer'],
                ['documents', '/documents', 'Documents', 'fa-file-lines', 'viewer'],
            ],
        ];
    }

    /**
     * A client's menu in the order of the work, in six areas (2.55.0; headings with 17 links before): what they have, the
     * plan, compliance, meetings, setup. An area of one page (Overview) is a plain link; the others open to theirs. Each is
     * [label, icon, entries]; Setup is for techs and admins.
     * @param array $client the client's row (id, psa_id)
     * @return array<string, array{0:string,1:string,2:list<array>}>
     */
    public static function clientAreas(array $client): array
    {
        $id = (int) $client['id'];
        $base = "/clients/$id";
        $onb = DB::one('SELECT completed_at FROM client_onboardings WHERE client_id = ?', [$id]);
        $onboarding = ['onboarding', "$base/onboarding", 'Onboarding', 'fa-mountain-sun', 'viewer', $onb && !$onb['completed_at'] ? 'open' : null];
        $areas = [
            'overview' => ['Overview', 'fa-tachometer-alt', [['overview', $base, 'Overview', 'fa-tachometer-alt']]],
            // Viewers (no Setup area) still see an onboarding that's under way, as before 2.16.0
            'onboarding' => ['Onboarding', 'fa-mountain-sun', !Auth::can('tech') && $onboarding[5] !== null ? [$onboarding] : []],
            'it' => ['Their IT', 'fa-desktop', [
                ['contacts', "$base/contacts", 'Contacts', 'fa-address-book'],
                ['devices', "$base/devices", 'Devices & assets', 'fa-desktop'],
                ['licenses', "$base/licenses", 'Licensing', 'fa-key'],
                ['vendors', "$base/vendors", 'Vendors', 'fa-store'], // 2.8.0
                ['closet', "$base/closet", 'Tech closet', 'fa-boxes-stacked'], // 2.15.0
                ...(\Align\Backup\Backup::has($client) || \Align\Providers\Providers::anyBackup() ? [['backups', "$base/backups", 'Backups', 'fa-database']] : []),
                ...(\Align\Service\Sla::enabled() && !empty($client['psa_id']) ? [['service', "$base/service-levels", 'Service levels', 'fa-stopwatch']] : []),
            ]],
            'plan' => ['The plan', 'fa-road', [
                ['roadmap', "$base/roadmap", 'Roadmap & projects', 'fa-road'],
                ['budget', "$base/budget", 'Budget', 'fa-coins'],
                ['alignment', "$base/alignment", 'Alignment', 'fa-bullseye'], // 2.3.0: measured against the MSP's own standards
            ]],
            'compliance' => ['Compliance & docs', 'fa-clipboard-check', [
                ['compliance', "$base/compliance", 'Compliance', 'fa-clipboard-check'],
                ['documents', "$base/documents", 'Documents', 'fa-file-lines'],
            ]],
            'meetings' => ['Meetings & reports', 'fa-handshake', [
                ['meetings', "$base/meetings", 'Meetings', 'fa-handshake'],
                ['changes', "$base/changes", 'Since last QBR', 'fa-timeline'], // 2.4.0: progress since the last review
                ['reports', "$base/reports", 'Reports', 'fa-print'],
            ]],
            // 2.16.0: setting the client up: its connections, its portal and its onboarding, always here
            'setup' => ['Setup', 'fa-sliders', Auth::can('tech') ? [
                ['connectors', "$base/connectors", 'Connectors', 'fa-plug'],
                ['portal', "$base/portal", 'Client portal', 'fa-door-open'],
                $onboarding,
            ] : []],
        ];
        return array_filter($areas, fn($a) => (bool) $a[2]);
    }

    /** Every page of a client's menu, in order. @return list<array> */
    public static function client(array $client): array
    {
        return array_merge(...array_values(array_column(self::clientAreas($client), 2)));
    }

    /**
     * Where "the same page" is for another client: the address of menu entry $key for $client, or its overview when it
     * has no such page (no backups, no service levels). Works from the client's row alone, so a list of clients
     * doesn't run a menu's queries for each.
     */
    public static function clientPage(array $client, string $key): string
    {
        $base = '/clients/' . (int) $client['id'];
        // Menu keys that are also the last part of the address; service levels is the one that isn't
        $same = ['contacts', 'devices', 'licenses', 'vendors', 'closet', 'backups', 'roadmap', 'budget', 'alignment', 'compliance', 'documents', 'meetings', 'changes', 'reports',
            ...(Auth::can('tech') ? ['connectors', 'portal', 'onboarding'] : [])];
        if ($key === 'service' && !empty($client['psa_id'])) {
            return $base . '/service-levels';
        }
        return in_array($key, $same, true) ? "$base/$key" : $base;
    }
}
