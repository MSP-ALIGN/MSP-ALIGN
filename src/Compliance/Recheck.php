<?php
declare(strict_types=1);

namespace Align\Compliance;

use Align\DB;

/**
 * 2.56.0 Met answers staff should look at again: set before 2.56.0 from an automatic check that doesn't show the control is
 * met, or from an AI review that took a written policy as proof. Only a label (client_control_status.recheck, set once by
 * migration 114): the answer and the score stay until a person confirms or changes it on the checklist ("Still correct", or
 * a new status), and any new answer to the control clears it. Found by the note only: one a person set to Met later under the
 * same note is asked about once too, and one set with the checklist's Use "Met" button left no note and isn't found. Counted on To do, one item per client.
 *
 * Security: no untrusted input; the texts are fixed, and callers have checked the role and the client.
 */
final class Recheck
{
    /** Why an answer is asked about: recheck => the sentence on the checklist. */
    public const WHY = [
        'check' => 'Its note is from an automatic check that supports this control but doesn\'t show it\'s in place.',
        'ai' => 'Its note is from an AI review, which could take a written policy as proof or copy a similar control\'s answer.',
    ];

    /** Marks the answers from before 2.56.0, by the note Align added when it set them (migration 114; once). */
    public static function mark(): void
    {
        foreach (Compliance::SUPPORTS as $check => $refs) {
            $in = implode(',', array_fill(0, count($refs), '?'));
            DB::run("UPDATE client_control_status s JOIN compliance_controls c ON c.id = s.control_id SET s.recheck = 'check', s.updated_at = s.updated_at
                WHERE s.status = 'met' AND s.notes LIKE '%From the automatic check:%' AND c.auto_check = ? AND c.ref IN ($in)", [$check, ...$refs]);
        }
        DB::run("UPDATE client_control_status SET recheck = 'ai', updated_at = updated_at WHERE status = 'met' AND notes LIKE '%AI review (%): %' AND recheck IS NULL");
    }

    /** Clients in planning with answers to look at again: [client_id, client_name, n, framework_id (the first one), frameworks (their names)]. */
    public static function clients(): array
    {
        return DB::all("SELECT s.client_id, cl.name AS client_name, COUNT(*) AS n, MIN(c.framework_id) AS framework_id, GROUP_CONCAT(DISTINCT f.name ORDER BY f.name SEPARATOR ', ') AS frameworks
            FROM client_control_status s JOIN compliance_controls c ON c.id = s.control_id JOIN compliance_frameworks f ON f.id = c.framework_id
            JOIN client_frameworks cf ON cf.client_id = s.client_id AND cf.framework_id = c.framework_id
            JOIN clients cl ON cl.id = s.client_id
            WHERE s.recheck IS NOT NULL AND s.status = 'met' AND cl.is_archived = 0 AND cl.planning_excluded = 0 GROUP BY s.client_id, cl.name ORDER BY cl.name");
    }

    /** One client's count per framework: framework id => n. */
    public static function forClient(int $clientId): array
    {
        return array_map(intval(...), array_column(DB::all("SELECT c.framework_id, COUNT(*) AS n FROM client_control_status s JOIN compliance_controls c ON c.id = s.control_id
            WHERE s.client_id = ? AND s.recheck IS NOT NULL AND s.status = 'met' GROUP BY c.framework_id", [$clientId]), 'n', 'framework_id'));
    }
}
