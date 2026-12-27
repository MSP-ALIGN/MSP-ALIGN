<?php
declare(strict_types=1);

namespace Align\Meetings;

use Align\Changes\Changes;
use Align\DB;

/**
 * 2.53.0 How a meeting's page guides you: which stage it's at (prepare, run, wrap up, then its summary), an agenda made
 * from what Align knows, and when the next one is due.
 *
 * Security assumptions: no access checks here; callers have done them. The suggested agenda is written for the client,
 * who gets it in the invitation and sees it in the portal: it names topics and proposed projects, never prices, contracts, counts
 * of problems, action items or anything else that is for staff. It's only a suggestion: a person edits and saves it.
 */
final class Guide
{
    /** The stages in order: key => [label, icon]. */
    public const STAGES = ['prepare' => ['Prepare', 'fa-clipboard-list'], 'run' => ['Run', 'fa-comments'], 'wrap' => ['Wrap up', 'fa-flag-checkered']];

    /** Minutes before the start that Run opens by itself. */
    private const EARLY = 15;

    /** Months to the next meeting of a kind, when the client has no cadence of its own. */
    private const MONTHS = ['qbr' => 3, 'tbr' => 6, 'abr' => 12];

    /** The stage a meeting is at now: by the clock while it's scheduled, else its summary. */
    public static function stage(array $m, ?int $now = null): string
    {
        $now ??= time();
        if ($m['status'] !== 'scheduled') {
            return 'summary';
        }
        return $now < strtotime($m['starts_at']) - self::EARLY * 60 ? 'prepare' : ($now <= strtotime($m['ends_at']) ? 'run' : 'wrap');
    }

    /** Whether the meeting is with the client: it has one, and isn't an internal one about it. */
    public static function withClient(array $m): bool
    {
        return (bool) $m['client_id'] && $m['type'] !== 'internal';
    }

    /**
     * An agenda for a meeting with a client, one topic a line. $prep: MeetingController::prep() (proposed, dates, sla).
     * Reviews get the whole round; other kinds the topics that need the client.
     */
    public static function agenda(array $m, array $prep): string
    {
        $cid = (int) $m['client_id'];
        $review = in_array($m['type'], Changes::REVIEW_TYPES, true);
        $out = [];
        $add = function (string $topic, array $points = []) use (&$out): void {
            $out[] = (count($out) + 1) . '. ' . $topic . ($points ? "\n" . implode("\n", array_map(fn($p) => "   - $p", $points)) : '');
        };
        $before = DB::value("SELECT 1 FROM meetings WHERE client_id = ? AND type <> 'internal' AND status = 'completed' AND starts_at < ? LIMIT 1", [$cid, $m['starts_at']]);
        if ($before) {
            $add($review ? 'What we\'ve done since we last met' : 'Follow-ups from last time');
        }
        if ($review && !empty($prep['sla'])) {
            $add('Support and response times');
        }
        if ($review && DB::value('SELECT 1 FROM devices d ' . \Align\Lifecycle\Lifecycle::CLIENT_JOIN . ' WHERE COALESCE(cm.id, cn.id) = ? AND d.removed_at IS NULL AND d.retired_at IS NULL LIMIT 1', [$cid])) {
            $add('Your equipment and what\'s due for replacement');
        }
        if ($review && DB::value('SELECT 1 FROM client_frameworks WHERE client_id = ? LIMIT 1', [$cid])) {
            $add('Security and compliance');
        }
        if ($prep['proposed']) {
            $add('Projects to decide on', array_map(fn($p) => (string) $p['title'], array_slice($prep['proposed'], 0, 8)));
        }
        if ($prep['dates']) {
            $add('Contracts and renewals coming up'); // not which ones: a contact may not be allowed to see the budget
        }
        if ($review) {
            $add('Plan and budget for the coming year');
        }
        $add('Next steps' . ($review ? ' and our next meeting' : ''));
        return implode("\n", $out);
    }

    /** The client's next meeting already booked (not internal, not this one), or null. */
    public static function next(array $m): ?array
    {
        return DB::one("SELECT id, title, starts_at FROM meetings WHERE client_id = ? AND id <> ? AND type <> 'internal' AND status = 'scheduled' AND starts_at > ? ORDER BY starts_at LIMIT 1",
            [(int) $m['client_id'], (int) $m['id'], max($m['ends_at'], date('Y-m-d H:i:s'))]);
    }

    /**
     * The day to suggest for the next one (Y-m-d): the client's cadence, or the kind of meeting's usual gap, after this
     * one, on a weekday and not in the past. Null when neither says.
     */
    public static function nextDate(array $m, array $client): ?string
    {
        $months = Meetings::CADENCES[$client['meeting_cadence'] ?? 'none'][1] ?? 0;
        $months = $months ?: (self::MONTHS[$m['type']] ?? 0);
        if (!$months) {
            return null;
        }
        $t = Meetings::addMonths((int) strtotime($m['starts_at']), $months);
        while ($t < time()) {
            $t = Meetings::addMonths($t, $months);
        }
        return date('Y-m-d', (int) date('N', $t) >= 6 ? strtotime('next monday', $t) : $t);
    }
}
