<?php
declare(strict_types=1);

namespace Align\Workflow;

use Align\DB;
use Align\Lifecycle\Lifecycle;
use Align\Settings;

/**
 * The vCIO workflow as a checklist: what's in place for a client (and for the whole system),
 * what's missing, and the page to fix it. Steps that don't apply return ok = null.
 *
 * Security assumptions: staff pages only (dashboard, client overview, meeting prep). Counts are by client id;
 * ids put into SQL are cast to int first. Step texts are plain text with same-site links.
 */
final class Readiness
{
    private static array $pre = [];

    /** Loads the counts for many clients in a few grouped queries (the dashboard lists every client). */
    public static function prefetch(array $ids): void
    {
        self::$pre = self::counts($ids) + self::$pre;
    }

    /** The counts behind each step for these clients, in eight grouped queries (ids cast to int). */
    private static function counts(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['lic' => ['n' => 0, 'unpriced' => 0], 'contacts' => ['n' => 0, 'key_people' => 0], 'frameworks' => 0, 'projects' => 0, 'managed' => 0, 'next' => null, 'rmm' => false];
        }
        if (!$ids) {
            return $out;
        }
        $in = implode(',', $ids);
        foreach (DB::all("SELECT client_id, COUNT(*) AS n, SUM(unit_price IS NULL) AS unpriced FROM licenses WHERE client_id IN ($in) AND retired_at IS NULL GROUP BY client_id") as $r) {
            $out[(int) $r['client_id']]['lic'] = $r;
        }
        foreach (DB::all("SELECT client_id, COUNT(*) AS n, SUM(decision_maker = 1 OR qbr = 1) AS key_people FROM contacts WHERE client_id IN ($in) AND archived_at IS NULL GROUP BY client_id") as $r) {
            $out[(int) $r['client_id']]['contacts'] = $r;
        }
        foreach (DB::all("SELECT client_id, COUNT(*) AS n FROM client_frameworks WHERE client_id IN ($in) GROUP BY client_id") as $r) {
            $out[(int) $r['client_id']]['frameworks'] = (int) $r['n'];
        }
        foreach (DB::all("SELECT client_id, COUNT(*) AS n FROM roadmap_items WHERE client_id IN ($in) AND status <> 'declined' AND target_quarter IS NOT NULL GROUP BY client_id") as $r) {
            $out[(int) $r['client_id']]['projects'] = (int) $r['n'];
        }
        foreach (DB::all("SELECT client_id, COUNT(*) AS n FROM budget_lines WHERE client_id IN ($in) AND category = 'managed' GROUP BY client_id
            UNION ALL SELECT client_id, COUNT(*) FROM psa_billing WHERE client_id IN ($in) AND monthly > 0 GROUP BY client_id") as $r) {
            $out[(int) $r['client_id']]['managed'] += (int) $r['n'];
        }
        foreach (DB::all("SELECT DISTINCT client_id FROM client_links WHERE client_id IN ($in) AND external_id IS NOT NULL AND provider IN ('" . implode("','", array_map(fn($k) => preg_replace('/[^a-z0-9_-]/', '', $k), array_keys(\Align\Providers\Providers::rmmConnectors()))) . "')") as $r) {
            $out[(int) $r['client_id']]['rmm'] = true;
        }
        foreach (DB::all("SELECT client_id, MIN(starts_at) AS s FROM meetings WHERE client_id IN ($in) AND status = 'scheduled' AND starts_at >= NOW() GROUP BY client_id") as $r) {
            $out[(int) $r['client_id']]['next'] = $r['s'];
        }
        return $out;
    }

    /**
     * A client's planning checklist. $client is a clients row; $devices its evaluated devices when the caller has
     * them (else loaded). Uses prefetch() counts when there are any.
     * @return array{steps: array<int, array{key:string,label:string,ok:?bool,detail:string,link:string,action:string}>, done:int, total:int}
     */
    public static function client(array $client, ?array $devices = null): array
    {
        $id = (int) $client['id'];
        $devices ??= (new Lifecycle())->devices($id);
        $unassigned = count(array_filter($devices, fn($d) => $d['type'] === Lifecycle::UNASSIGNED && !\Align\Lifecycle\Lifecycle::inactive($d)));
        $noDate = count(Lifecycle::unplanned($devices));
        ['lic' => $lic, 'contacts' => $contacts, 'frameworks' => $frameworks, 'projects' => $projects, 'managed' => $managed, 'next' => $next, 'rmm' => $rmmLinked] = self::$pre[$id] ?? self::counts([$id])[$id];
        $nextMeeting = $next ? ['starts_at' => $next] : null;
        $base = '/clients/' . $id;
        $plural = fn(int $n, string $w) => $n . ' ' . $w . ($n === 1 ? '' : 's');

        $steps = [
            ...(psa_on() || $client['psa_id'] ? [['key' => 'psa', 'label' => 'Linked to ' . psa_name(), 'ok' => $client['source'] === 'manual' && !$client['psa_id'] ? null : (bool) $client['psa_id'],
                'detail' => $client['psa_id'] ? 'Contacts, assets and licenses sync' : 'Added in Align; links automatically when the same name appears in ' . psa_name(),
                'link' => "$base/connectors", 'action' => 'Connectors']] : []),
            ['key' => 'rmm', 'label' => 'Linked to ' . \Align\Providers\Providers::rmmNames(), 'ok' => !\Align\Providers\Providers::anyRmm() && !$rmmLinked ? null : $rmmLinked,
                'detail' => $rmmLinked ? count($devices) . ' devices tracked' : (\Align\Providers\Providers::anyRmm() ? 'Link the ' . \Align\Providers\Providers::rmmNames() . ' organization so computers and servers come in' : 'Connect your RMM, then link this client so computers and servers come in'),
                'link' => "$base/connectors", 'action' => 'Link organization'],
            ['key' => 'contacts', 'label' => 'Key contacts identified', 'ok' => (int) $contacts['key_people'] > 0,
                'detail' => (int) $contacts['key_people'] > 0 ? $plural((int) $contacts['key_people'], 'decision maker/invitee') . ' marked' : ((int) $contacts['n'] ? 'Mark who signs off and who attends reviews' : 'No contacts yet'),
                'link' => "$base/contacts", 'action' => 'Contacts'],
            ['key' => 'unassigned', 'label' => 'Hardware categorized', 'ok' => $unassigned === 0,
                'detail' => $unassigned ? $plural($unassigned, 'device') . ' need a type' : 'Every device has a type',
                'link' => "$base/devices?filter=unassigned", 'action' => 'Categorize'],
            ['key' => 'dates', 'label' => 'In-service dates known', 'ok' => $noDate === 0,
                'detail' => $noDate ? $plural($noDate, 'device') . ' left out of the plan' : 'All hardware is in the lifecycle plan',
                'link' => "$base/devices?filter=noplan", 'action' => 'Add dates'],
            ['key' => 'licenses', 'label' => 'Licenses priced', 'ok' => (int) $lic['n'] === 0 ? null : (int) $lic['unpriced'] === 0,
                'detail' => (int) $lic['n'] === 0 ? (psa_on() ? 'No licenses yet (sync from ' . psa_name() . ' or add them)' : 'No licenses yet (add them on Licensing)') : ((int) $lic['unpriced'] ? $plural((int) $lic['unpriced'], 'license') . ' without a price' : $plural((int) $lic['n'], 'license') . ' priced'),
                'link' => "$base/licenses", 'action' => 'Licensing'],
            ['key' => 'managed', 'label' => 'Managed services in budget', 'ok' => $managed > 0,
                'detail' => $managed ? 'Included in the budget' : 'Add your agreement as a Managed services budget line',
                'link' => "$base/budget", 'action' => 'Budget'],
            ['key' => 'compliance', 'label' => 'Compliance framework assigned', 'ok' => $frameworks > 0,
                'detail' => $frameworks ? $plural($frameworks, 'framework') : 'Pick the frameworks this client must meet',
                'link' => "$base/compliance", 'action' => 'Compliance'],
            ['key' => 'roadmap', 'label' => 'Projects on the roadmap', 'ok' => $projects > 0,
                'detail' => $projects ? $plural($projects, 'project') . ' scheduled' : 'Plan upcoming projects by quarter',
                'link' => "$base/roadmap", 'action' => 'Roadmap'],
            ['key' => 'meeting', 'label' => 'Next review scheduled', 'ok' => (bool) $nextMeeting,
                'detail' => $nextMeeting ? fmt_date($nextMeeting['starts_at']) : 'Schedule the next business review',
                'link' => "$base/meetings", 'action' => 'Meetings'],
        ];
        $applicable = array_filter($steps, fn($s) => $s['ok'] !== null);
        return ['steps' => self::forRole($steps), 'done' => count(array_filter($applicable, fn($s) => $s['ok'])), 'total' => count($applicable)];
    }

    /**
     * (2.36.0) The steps with their link left out ('') where the signed-in role can't open that page (Integrations are
     * admin-only; client mapping and connectors need a tech), so the checklist never leads to an
     * access-denied page. The step itself still shows what's missing.
     */
    private static function forRole(array $steps): array
    {
        $need = fn(string $link): string => match (true) {
            str_starts_with($link, '/integrations') => 'admin',
            str_starts_with($link, '/mapping'), (bool) preg_match('#^/clients/\d+/connectors#', $link) => 'tech',
            default => 'viewer',
        };
        return array_map(fn($s) => \Align\Auth::can($need((string) $s['link'])) ? $s : ['link' => ''] + $s, $steps);
    }

    /** System-wide setup checklist for the dashboard. */
    public static function setup(): array
    {
        $psaConn = \Align\Providers\Providers::psaConnector() ?? (array_values(\Align\Providers\Providers::psaConnectors())[0] ?? null);
        $psa = (bool) $psaConn?->configured();
        $psaName = $psaConn?->name() ?? 'your PSA';
        $rmmConn = array_values(\Align\Providers\Providers::rmmConfigured())[0] ?? (array_values(\Align\Providers\Providers::rmmConnectors())[0] ?? null);
        $rmm = \Align\Providers\Providers::anyRmm();
        $rmmName = \Align\Providers\Providers::anyRmm() ? \Align\Providers\Providers::rmmNames(' / ') : ($rmmConn?->name() ?? 'your RMM');
        $synced = (bool) DB::value("SELECT COUNT(*) FROM sync_runs WHERE status IN ('success','partial')");
        $clients = (int) DB::value('SELECT COUNT(*) FROM clients WHERE is_archived = 0 AND planning_excluded = 0');
        $unmapped = (int) DB::value('SELECT COUNT(*) FROM clients c WHERE c.is_archived = 0 AND c.planning_excluded = 0 AND NOT ' . \Align\Providers\ClientLinks::rmmLinkedSql());
        $unassigned = \Align\Lifecycle\Lifecycle::unassignedCount();
        $unpriced = (int) DB::value('SELECT COUNT(*) FROM licenses l JOIN clients c ON c.id = l.client_id WHERE l.retired_at IS NULL AND l.unit_price IS NULL AND c.planning_excluded = 0 AND c.is_archived = 0');
        $plural = fn(int $n, string $one): string => "$n $one" . ($n === 1 ? '' : 's');
        $steps = [
            // A PSA is optional once an RMM is connected: clients can come from the RMM, a CSV file or by hand
            ['key' => 'psa', 'label' => "Connect $psaName", 'ok' => $psa ?: ($rmm ? null : false), 'detail' => $psa || !$rmm ? 'Clients, contacts, assets, licenses and invoices' : "Optional: without one, clients come from $rmmName, a CSV import or by hand", 'link' => $psaConn ? $psaConn->url() : '/integrations', 'action' => 'Integrations'],
            ['key' => 'rmm', 'label' => "Connect $rmmName", 'ok' => $rmm, 'detail' => 'Computers, servers, OS and warranty data', 'link' => $rmmConn ? $rmmConn->url() : '/integrations', 'action' => 'Integrations'],
            ['key' => 'sync', 'label' => 'Run the first sync', 'ok' => $synced, 'detail' => $synced ? 'Runs hourly' . ($psa ? "; $psaName changes every 2 minutes" : '') : 'Pulls everything in', 'link' => '/sync', 'action' => 'Sync'],
            ['key' => 'clients', 'label' => 'Clients in Align', 'ok' => $clients > 0, 'detail' => $clients ? $plural($clients, 'client') . ' in planning' : ($psa ? "Sync from $psaName or add clients by hand" : ($rmm ? "Add them from $rmmName organizations, import a CSV or add them by hand" : 'Import a CSV or add clients by hand')),
                'link' => !$clients && !$psa && $rmm ? '/mapping' : '/clients', 'action' => !$clients && !$psa && $rmm ? 'Client mapping' : 'Clients'],
            ['key' => 'mapping', 'label' => "Clients linked to $rmmName", 'ok' => !$rmm ? null : $unmapped === 0, 'detail' => $unmapped ? $plural($unmapped, 'client') . ' not linked yet' : 'All linked', 'link' => '/mapping', 'action' => 'Client mapping'],
            ['key' => 'unassigned', 'label' => 'Hardware categorized', 'ok' => $unassigned === 0, 'detail' => $unassigned ? $plural($unassigned, $psa ? "$psaName asset" : 'device') . ($unassigned === 1 ? ' needs' : ' need') . ' a type' : 'Nothing waiting', 'link' => '/devices/unassigned', 'action' => 'Categorize'],
            ['key' => 'licenses', 'label' => 'Licenses priced', 'ok' => $unpriced === 0, 'detail' => $unpriced ? $plural($unpriced, 'license') . ' without a price' : 'All priced', 'link' => '/licenses?filter=unpriced', 'action' => 'Licensing'],
        ];
        // (2.36.0) once the setup wizard is finished or skipped, only the setup itself: categorizing hardware and pricing
        // licenses are day-to-day upkeep, which To do lists
        if (!\Align\Controllers\SetupController::pending()) {
            $steps = array_values(array_filter($steps, fn($s) => !in_array($s['key'], ['unassigned', 'licenses'], true)));
        }
        $applicable = array_filter($steps, fn($s) => $s['ok'] !== null);
        return ['steps' => self::forRole($steps), 'done' => count(array_filter($applicable, fn($s) => $s['ok'])), 'total' => count($applicable)];
    }
}
