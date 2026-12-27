<?php
declare(strict_types=1);

namespace Align\Roadmap;

use Align\Audit;
use Align\DB;

/**
 * 2.54.0 Saving a project's own fields, one way for its window (RoadmapController::update) and the side panel on Projects.
 *
 * Security assumptions: callers check the tech role, CSRF and that the project is the client's. $f's keys are fixed column
 * names and its values are checked (RoadmapController::fields).
 */
final class ProjectEdit
{
    /**
     * Saves $f over project $row. A project whose devices went into another live project meanwhile keeps its status (see
     * DeviceProjects::conflicts), so no device is budgeted twice; a new quarter clears "Not yet", which was for the old
     * one. Returns [success|warning, a sentence for the person].
     */
    public static function save(array $client, array $row, array $f): array
    {
        $id = (int) $row['id'];
        if ($f['title'] === '') {
            $f['title'] = $row['title'];
        }
        $taken = !DeviceProjects::isLive($id) && $f['status'] !== 'declined' ? DeviceProjects::conflicts($id) : [];
        if ($taken) {
            $f['status'] = $row['status']; // counting its devices twice would double the budget
        }
        if ($f['target_quarter'] !== $row['target_quarter']) {
            $f['ticket_snooze_until'] = null;
        }
        DB::run('UPDATE roadmap_items SET ' . implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($f))) . ' WHERE id = ?', [...array_values($f), $id]);
        Roadmap::stampStatus($id); // 2.4.0: when it was finished, for "What changed"
        Audit::log('roadmap.update', "{$client['name']}: {$f['title']}" . ($taken ? " (kept {$row['status']}: " . implode(', ', $taken) . ' in another project)' : ''));
        return $taken
            ? ['warning', 'Saved, but kept as ' . $row['status'] . ': ' . implode(', ', $taken) . (count($taken) === 1 ? ' is' : ' are') . ' in another project now. Decline or delete that one first.']
            : ['success', 'Project saved.'];
    }
}
