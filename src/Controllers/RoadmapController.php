<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\DB;
use Align\Lifecycle\Lifecycle;
use Align\Roadmap\Plan;
use Align\Roadmap\Roadmap;
use Align\View;

/**
 * A client's roadmap (planned projects plus what the data says will happen) and adding, editing, moving and deleting
 * its projects, from the roadmap or the global Projects page.
 *
 * Security assumptions: any staff role reads; techs and admins change (the router checks CSRF). A project is always
 * looked up together with the client in the URL (id AND client_id), so one client's URL can't change another's
 * project. Form values are checked (real quarter days, amounts that fit their columns, fixed lists) and column names
 * are fixed in code. Every change is audited.
 */
final class RoadmapController
{
    /** Largest amounts roadmap_items.cost (DECIMAL(12,2)) and recurring_monthly (DECIMAL(10,2)) hold. */
    private const MAX_COST = 9999999999.99;
    private const MAX_RECURRING = 99999999.99;

    /** Local path to return to after saving (projects page or the client roadmap), checked by Security::safePath. */
    private static function back(int $clientId): string
    {
        $b = post('back');
        return \Align\Security::safePath($b, "/clients/$clientId/roadmap");
    }

    /** The roadmap page. Any staff role. ?lanes[] is intersected with the fixed lane list. */
    public static function show(int $id): void
    {
        Auth::require();
        $client = ClientController::load($id);
        $devices = (new Lifecycle())->devices($id);
        $lanes = array_keys(Roadmap::LANES);
        if (isset($_GET['lanes']) && is_array($_GET['lanes'])) {
            $lanes = array_values(array_intersect($lanes, $_GET['lanes']));
        }
        View::render('roadmap/show', [
            'title' => $client['name'] . ' · Roadmap',
            'nav' => 'clients',
            'client' => $client,
            'clientNav' => 'roadmap',
            'plan' => Roadmap::build($id, $devices),
            'lanes' => $lanes,
        ]);
    }

    /** Add a project from the global Projects page (client picked in the form, and checked to exist). Techs and admins. */
    public static function createGlobal(): void
    {
        Auth::requireRole('tech');
        $cid = (int) post('client_id');
        if (!$cid || !DB::one('SELECT id FROM clients WHERE id = ?', [$cid])) {
            flash('error', 'Choose a client for the project.');
            redirect('/projects');
        }
        $_POST['back'] = post('back') ?: '/projects';
        self::create($cid);
    }

    /** The project form's amounts and the most each column holds, for refuse_large_amounts (2.2.6). */
    private static function limits(): array
    {
        return ['cost' => ['The one-time cost', self::MAX_COST], 'recurring_monthly' => ['The monthly cost', self::MAX_RECURRING]];
    }

    /** A posted amount from 0 to $max (its column's limit), to the cent, or null (2.2.1: a larger one failed the save). */
    private static function amount(string $v, float $max): ?float
    {
        $f = is_numeric($v) ? round((float) $v, 2) : -1.0;
        return $f >= 0 && $f <= $max ? $f : null;
    }

    /**
     * The project form's values, each checked; the keys are fixed column names. The target quarter is stored as
     * its quarter's first day (Plan::quarterStart refuses a day that doesn't exist).
     */
    private static function fields(): array
    {
        $cat = post('category');
        $status = post('status');
        $prio = post('priority');
        $q = post('target_quarter');
        return [
            'title' => mb_substr(post('title'), 0, 255),
            'category' => isset(Roadmap::CATEGORIES[$cat]) ? $cat : 'project',
            'description' => mb_substr(post('description'), 0, 10000) ?: null,
            'target_quarter' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $q) ? Plan::quarterStart($q) : null,
            'cost' => self::amount(post('cost'), self::MAX_COST),
            'recurring_monthly' => self::amount(post('recurring_monthly'), self::MAX_RECURRING),
            'priority' => isset(Roadmap::PRIORITIES[$prio]) ? $prio : 'medium',
            'status' => isset(Roadmap::STATUSES[$status]) ? $status : 'proposed',
        ];
    }

    /** Adds a project to the client in the URL, with its QUOTE- ticket when "Make the QUOTE- ticket now" was ticked. Techs and admins. */
    public static function create(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        refuse_large_amounts(self::limits(), self::back($id));
        $f = self::fields();
        if ($f['title'] === '') {
            flash('error', 'Give the project a name.');
            redirect(self::back($id));
        }
        // 2.3.0: a project made from an alignment gap remembers the standard it fixes (the gap then shows it)
        $std = (int) post('alignment_standard_id');
        if ($std && DB::value('SELECT 1 FROM alignment_standards WHERE id = ?', [$std])) {
            $f['alignment_standard_id'] = $std;
        }
        $pid = DB::insert('roadmap_items', $f + ['client_id' => $id, 'created_by' => Auth::id()]);
        \Align\Roadmap\Roadmap::stampStatus($pid); // 2.4.0: a project added as done counts as finished today
        Audit::log('roadmap.create', "{$client['name']}: {$f['title']}" . (isset($f['alignment_standard_id']) ? ' (from an alignment gap)' : ''));
        $msg = "Added \"{$f['title']}\" to {$client['name']}'s plan.";
        if (post('ticket') === '1' && !\Align\Roadmap\ProjectTickets::makesTicket((string) $client['psa_id'])) {
            // Ticked for a client with no ticket possible (picked from the all-clients form): don't mark it started
            flash('warning', $msg . ' No ticket: ' . (\Align\Roadmap\ProjectTickets::noTicketReason((string) $client['psa_id']) ?: 'tickets can\'t be made here.'));
        } elseif (post('ticket') === '1') {
            // "Make the QUOTE- ticket now" (2.2.2; off by default, otherwise Ready to start makes it when it's time)
            $t = \Align\Roadmap\ProjectTickets::start($pid, Auth::id(), null, true); // a ticket only, never "marked started"
            flash($t['ok'] ? 'success' : 'warning', $msg . ($t['ok'] ? ' ' . ucfirst(\Align\Roadmap\ProjectTickets::ticketLabel((string) $t['ticket'])) . ' made.' : ' No ticket: ' . $t['error']));
        } else {
            flash('success', $msg);
        }
        redirect(self::back($id));
    }

    /**
     * Saves (ProjectEdit) or deletes a project of the client in the URL. Techs and admins.
     */
    public static function update(int $id, int $item): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $row = DB::one('SELECT * FROM roadmap_items WHERE id = ? AND client_id = ?', [$item, $id]);
        if (!$row) {
            redirect("/clients/$id/roadmap");
        }
        if (post('action') === 'delete') {
            DB::run('DELETE FROM roadmap_items WHERE id = ?', [$item]);
            Audit::log('roadmap.delete', "{$client['name']}: {$row['title']}");
            flash('success', 'Project deleted.');
            redirect(self::back($id));
        }
        refuse_large_amounts(self::limits(), self::back($id));
        flash(...\Align\Roadmap\ProjectEdit::save($client, $row, self::fields()));
        redirect(self::back($id));
    }

    /** Project $id with its client's name, or null. */
    private static function row(int $id): ?array
    {
        return DB::one('SELECT r.*, c.name AS client_name, c.psa_id AS client_psa_id FROM roadmap_items r JOIN clients c ON c.id = r.client_id WHERE r.id = ?', [$id]);
    }

    /** The values the side panel changes, as they are now. */
    private static function panelValues(array $it): array
    {
        return array_intersect_key($it, ['title' => 1, 'status' => 1, 'priority' => 1, 'target_quarter' => 1, 'cost' => 1, 'recurring_monthly' => 1]);
    }

    /** The side panel for project $it: what it is, and a small form for techs and admins (2.54.0). $back: the list as it's looked at. */
    private static function panelHtml(array $it, string $back): string
    {
        return View::fetch('projects/_panel', ['it' => $it, 'canEdit' => Auth::can('tech'), 'base' => \Align\Lists\Panel::base(self::panelValues($it)), 'back' => $back,
            'devices' => \Align\Roadmap\DeviceProjects::devicesFor((int) $it['id'])]);
    }

    /** The project's row on Projects. $flat: the list is sorted, so it has a Quarter column. */
    private static function rowHtml(array $it, string $back): string
    {
        $it['ticket_state'] = \Align\Roadmap\ProjectTickets::state($it, (string) $it['client_psa_id']);
        $it['overdue'] = \Align\Controllers\ProjectController::overdue($it);
        return View::fetch('projects/_row', ['it' => $it, 'canEdit' => Auth::can('tech'), 'back' => $back, 'flat' => post('flat') === '1']);
    }

    /** 2.54.0 A project's side panel on Projects. Any staff role. */
    public static function panel(int $id): void
    {
        Auth::require();
        $it = self::row($id);
        \Align\Lists\Panel::html($it ? self::panelHtml($it, \Align\Security::safePath(query('back'), '/projects')) : null);
    }

    /**
     * 2.54.0 Saves the side panel: title, status, priority, quarter and costs (the category and description stay). Techs
     * and admins; saved and audited as the project's window does (ProjectEdit). Answers JSON with the row as it is now and
     * the panel; 409 when someone changed one of these since it was opened.
     */
    public static function panelSave(int $id): void
    {
        Auth::requireRole('tech');
        $back = \Align\Security::safePath(post('back'), '/projects');
        // Checked and written under one lock, so two people saving at once can't both pass the check
        [$code, $body] = DB::transaction(fn() => self::panelWrite($id));
        if ($code === 409 || $code === 200) {
            $now = self::row($id);
            $body += ['panel' => self::panelHtml($now, $back), 'row' => self::rowHtml($now, $back)];
        }
        \Align\Lists\Panel::json($code, $body);
    }

    /** panelSave()'s check and write, inside its transaction. Returns [HTTP code, answer]. */
    private static function panelWrite(int $id): array
    {
        DB::one('SELECT id FROM roadmap_items WHERE id = ? FOR UPDATE', [$id]);
        $it = self::row($id);
        if (!$it) {
            return [404, ['error' => 'This project was deleted.']];
        }
        if (!hash_equals(\Align\Lists\Panel::base(self::panelValues($it)), post('base'))) {
            return [409, ['error' => 'Someone else changed this project while you had it open, so nothing was saved.']];
        }
        $f = array_intersect_key(self::fields(), self::panelValues($it));
        foreach (self::limits() as $k => [$label, $max]) {
            if (post($k) !== '' && $f[$k] === null) {
                return [422, ['error' => "$label must be a number from 0 to " . money_exact($max) . '.']];
            }
        }
        if ($f['title'] === '' || !isset(Roadmap::STATUSES[post('status')], Roadmap::PRIORITIES[post('priority')]) || (post('target_quarter') !== '' && $f['target_quarter'] === null)) {
            return [422, ['error' => $f['title'] === '' ? 'Give the project a name.' : 'Choose a status, a priority and a quarter from the lists.']];
        }
        [$tone, $said] = \Align\Roadmap\ProjectEdit::save(['name' => $it['client_name']], $it, $f);
        return [200, ['message' => $said, 'tone' => $tone, 'changed' => true]];
    }

    /** Moves a project of the client in the URL to another quarter (roadmap drag and drop; JSON when asked). Techs and admins. */
    public static function move(int $id, int $item): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $row = DB::one('SELECT * FROM roadmap_items WHERE id = ? AND client_id = ?', [$item, $id]);
        $q = post('target_quarter');
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $q) ? Plan::quarterStart($q) : null;
        $json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
        if (!$row || !$start) {
            if ($json) {
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'error' => $row ? 'Choose a quarter.' : 'That project no longer exists.']);
                exit;
            }
            redirect("/clients/$id/roadmap");
        }
        $label = Plan::quarterFor($start)['label'] ?? $start;
        // A new quarter clears "Not yet", which was for the old one (2.2.2). The snooze is set first: assignments
        // run left to right and would otherwise compare with the new quarter
        DB::run('UPDATE roadmap_items SET ticket_snooze_until = IF(target_quarter <=> ?, ticket_snooze_until, NULL), target_quarter = ? WHERE id = ?', [$start, $start, $item]);
        Audit::log('roadmap.move', "{$client['name']}: {$row['title']} to $label");
        $msg = "{$row['title']} moved to $label.";
        flash('success', $msg);
        if ($json) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'label' => $label, 'message' => $msg]);
            exit;
        }
        redirect("/clients/$id/roadmap");
    }
}
