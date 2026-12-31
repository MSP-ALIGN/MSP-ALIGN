<?php
declare(strict_types=1);

namespace Align\Compliance;

use Align\Auth;
use Align\DB;
use Align\Roadmap\Roadmap;

/**
 * 2.57.0 Roadmap projects that fix controls (roadmap_item_controls): made from the checklist (one control or several ticked)
 * or from guided setup's gaps. The link stays when the project is renamed. When the project is done and some of its controls
 * are still Not met or Partial, To do asks staff to update them (done()); nothing changes by itself, and "They stay as they
 * are" settles it (settle()).
 *
 * Security: callers have checked the role and that the controls are in a framework assigned to the client. The project's
 * description names controls by reference and title only, never their notes: it shows in the client portal.
 */
final class Fixes
{
    /** Links $controlIds to the project. */
    public static function link(int $projectId, array $controlIds): void
    {
        foreach (array_unique(array_map(intval(...), $controlIds)) as $c) {
            DB::run('INSERT IGNORE INTO roadmap_item_controls (roadmap_item_id, control_id) VALUES (?, ?)', [$projectId, $c]);
        }
    }

    /** Adds a proposed project for $controls (rows with id, ref, title) and links them. Returns its id. */
    public static function propose(int $clientId, string $framework, array $controls, string $title, ?string $quarter): int
    {
        $title = mb_substr(trim($title), 0, 255) ?: mb_substr((count($controls) === 1 ? $controls[0]['title'] : count($controls) . ' controls') . " ($framework)", 0, 255);
        $list = implode("\n", array_map(fn($c) => '- ' . trim($c['ref'] . ' ' . $c['title']), $controls));
        return DB::transaction(function () use ($clientId, $framework, $controls, $title, $quarter, $list) {
            $id = (int) DB::insert('roadmap_items', ['client_id' => $clientId, 'title' => $title, 'category' => 'compliance', 'description' => mb_substr("Closes these $framework items:\n$list", 0, 5000),
                'target_quarter' => $quarter, 'priority' => 'medium', 'status' => 'proposed', 'created_by' => Auth::id()]);
            Roadmap::stampStatus($id);
            self::link($id, array_column($controls, 'id'));
            return $id;
        });
    }

    /** A client's open and finished projects by control id (declined ones left out): control id => [[id, title, status, quarter], …]. */
    public static function forClient(int $clientId, int $frameworkId): array
    {
        $out = [];
        foreach (DB::all("SELECT k.control_id, r.id, r.title, r.status, r.target_quarter FROM roadmap_item_controls k JOIN roadmap_items r ON r.id = k.roadmap_item_id
            JOIN compliance_controls c ON c.id = k.control_id WHERE r.client_id = ? AND c.framework_id = ? AND r.status <> 'declined' ORDER BY r.id DESC", [$clientId, $frameworkId]) as $r) {
            $out[(int) $r['control_id']][] = $r;
        }
        return $out;
    }

    /** Finished projects whose controls still say Not met or Partial, one row per project and framework, for To do. */
    public static function done(?int $projectId = null): array
    {
        return DB::all("SELECT r.id, r.title, r.client_id, cl.name AS client_name, c.framework_id, COUNT(*) AS n FROM roadmap_item_controls k
            JOIN roadmap_items r ON r.id = k.roadmap_item_id AND r.status = 'done' JOIN clients cl ON cl.id = r.client_id
            JOIN compliance_controls c ON c.id = k.control_id JOIN client_frameworks cf ON cf.client_id = r.client_id AND cf.framework_id = c.framework_id
            JOIN client_control_status s ON s.client_id = r.client_id AND s.control_id = c.id AND s.status IN ('not_met', 'partial')
            WHERE k.settled_at IS NULL AND cl.is_archived = 0 AND cl.planning_excluded = 0" . ($projectId ? ' AND r.id = ' . $projectId : '') . '
            GROUP BY r.id, r.title, r.client_id, cl.name, c.framework_id ORDER BY r.done_at', []);
    }

    /** "They stay as they are": To do stops asking about the client's project. */
    public static function settle(int $clientId, int $projectId): bool
    {
        return DB::run('UPDATE roadmap_item_controls k JOIN roadmap_items r ON r.id = k.roadmap_item_id SET k.settled_at = NOW() WHERE r.id = ? AND r.client_id = ? AND k.settled_at IS NULL', [$projectId, $clientId])->rowCount() > 0;
    }
}
