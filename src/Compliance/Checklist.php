<?php
declare(strict_types=1);

namespace Align\Compliance;

use Align\Auth;
use Align\DB;
use Align\Lifecycle\Lifecycle;

/**
 * 2.57.0 What the checklist shows for one client and framework: each control with the client's answer, its proofs, its
 * roadmap projects, its automatic check and the matching answers in the client's other frameworks. rows() for the page, or
 * for the few controls a save changed; the views (compliance/_row, _detail) are the same for both.
 *
 * Security: read only; callers have checked the role, the client and that the framework is assigned to it. Everything is
 * plain text or numbers for the views to escape.
 */
final class Checklist
{
    /** The filters: key => label. recheck and project show only when they apply. */
    public const FILTERS = ['' => 'All', 'open' => 'Needs work', 'not_assessed' => 'Not assessed', 'met' => 'Met', 'overdue' => 'Overdue', 'noproof' => 'No proof', 'mine' => 'Mine', 'recheck' => 'Re-check',
        'slipped' => 'May have slipped', 'oldproof' => 'Old proof', 'look' => 'Look at first', 'review' => 'To confirm']; // 2.60.0 (the last two during a review)

    /** Filters shown only when something matches. */
    public const RARE = ['recheck', 'slipped', 'oldproof', 'look', 'review'];

    /**
     * The controls of $fw (a framework row), or only $ids of them, in checklist order. Each: the control's fields and answer,
     * 'seen' (Compliance::mark), 'by' (who changed it last), 'at', 'proofs', 'projects', 'check' (Compliance::indicatorFor), 'xw' (matches,
     * answered, suggest) and 'tags' for the filters ('is' => list of FILTERS keys that match). $full false leaves out the
     * automatic check and the matching answers (they cost a few queries more).
     */
    public static function rows(int $clientId, array $fw, ?array $ids = null, bool $full = true): array
    {
        $fid = (int) $fw['id'];
        $in = $ids === null ? '' : ' AND c.id IN (' . (implode(',', array_map(intval(...), $ids)) ?: '0') . ')';
        $rows = DB::all("SELECT c.*, COALESCE(s.status, 'not_assessed') AS status, s.notes, s.evidence, s.response, s.document_id, s.owner, s.due_date, s.recheck, s.updated_at AS at, u.name AS `by`
            FROM compliance_controls c LEFT JOIN client_control_status s ON s.control_id = c.id AND s.client_id = ? LEFT JOIN users u ON u.id = s.updated_by
            WHERE c.framework_id = ?$in ORDER BY c.sort, c.id", [$clientId, $fid]);
        $one = $ids !== null && count($ids) === 1 ? (int) reset($ids) : null;
        $proofs = Proofs::forClient($clientId, $fid, $one);
        $projects = Fixes::forClient($clientId, $fid);
        $checks = $full && array_filter(array_column($rows, 'auto_check')) ? Compliance::forClient($clientId, (new Lifecycle())->devices($clientId)) : [];
        $xw = $full ? self::matches($clientId, $fid, $rows) : [];
        $slips = Drift::slipped($clientId); // 2.60.0
        $review = Reviews::open($clientId, $fid);
        $seen = $review ? Reviews::items((int) $review['id']) : [];
        $me = mb_strtolower((string) (Auth::user()['name'] ?? ''));
        foreach ($rows as &$c) {
            $k = (int) $c['id'];
            $c['seen'] = Compliance::mark($c);
            $c['proofs'] = $proofs[$k] ?? [];
            $c['projects'] = $projects[$k] ?? [];
            $c['check'] = $full ? Compliance::indicatorFor($checks, $c) : null;
            $c['xw'] = $xw[$k] ?? null;
            $c['slip'] = $c['status'] === 'met' ? $slips[$k] ?? null : null;
            $c['old_proof'] = in_array($c['status'], ['met', 'partial'], true) ? Drift::old($c['proofs'], Drift::months((string) $fw['slug'], $c['tags'])) : null;
            $c['review'] = $review ? ['name' => $review['name'], 'done' => $seen[$k] ?? null] : null;
            $c['is'] = array_keys(array_filter([
                'open' => in_array($c['status'], ['not_met', 'partial'], true), 'not_assessed' => $c['status'] === 'not_assessed', 'met' => $c['status'] === 'met',
                'overdue' => $c['due_date'] && $c['due_date'] < date('Y-m-d') && !in_array($c['status'], ['met', 'na'], true),
                'noproof' => in_array($c['status'], ['met', 'partial'], true) && !array_filter($c['proofs'], Drift::counts(...)) && trim((string) $c['evidence']) === '',
                'mine' => $me !== '' && mb_strtolower(trim((string) $c['owner'])) === $me, 'recheck' => $c['recheck'] !== null && $c['status'] === 'met',
                'slipped' => $c['slip'] !== null, 'oldproof' => $c['old_proof'] !== null, 'review' => $review && !isset($seen[$k])]));
            if (in_array('review', $c['is'], true) && array_intersect($c['is'], ['open', 'not_assessed', 'recheck', 'slipped', 'oldproof', 'noproof', 'overdue'])) {
                $c['is'][] = 'look';
            }
        }
        unset($c);
        return $rows;
    }

    /**
     * The matching answers for $controls (Compliance::crosswalk) with the client's latest alignment answers added (2.3.0), as
     * matches from "Alignment review (date)". A control with no suggestion yet gets one when its strongest alignment
     * matches agree, by the crosswalk's own rules (2.56.0): more than one shared tag, never Not applicable, never a control
     * asked on its own, and never where the frameworks' answers disagree.
     */
    public static function matches(int $clientId, int $frameworkId, array $controls): array
    {
        $xw = Compliance::crosswalk($clientId, $frameworkId, $controls);
        $refs = array_column($controls, 'ref', 'id');
        foreach (\Align\Alignment\Alignment::forCrosswalk($clientId, $controls) as $cid => $ms) {
            usort($ms, fn($a, $b) => $b['score'] <=> $a['score']);
            $x = $xw[$cid] ?? ['matches' => [], 'answered' => 0, 'suggest' => null];
            $own = array_any($x['matches'], fn($m) => $m['answered']);
            $x['matches'] = array_merge($ms, $x['matches']);
            $x['answered'] += count($ms);
            if ($x['suggest'] === null && !$own && $ms[0]['score'] >= 4 && $ms[0]['status'] !== 'na' && !Setup::alone($refs[$cid] ?? '')) {
                $top = array_filter($ms, fn($m) => $m['score'] === $ms[0]['score']);
                if (count(array_unique(array_column($top, 'status'))) === 1) {
                    $x['suggest'] = $ms[0];
                }
            }
            $xw[$cid] = $x;
        }
        return $xw;
    }

    /** The score and how many controls each section has met, for the page's header after a save. */
    public static function summary(int $clientId, int $frameworkId): array
    {
        $s = Compliance::score($clientId, $frameworkId);
        $sections = [];
        foreach (DB::all("SELECT COALESCE(NULLIF(c.section, ''), 'General') AS name, SUM(COALESCE(s.status, 'not_assessed') <> 'na') AS n, SUM(s.status = 'met') AS met FROM compliance_controls c
            LEFT JOIN client_control_status s ON s.control_id = c.id AND s.client_id = ? WHERE c.framework_id = ? GROUP BY name", [$clientId, $frameworkId]) as $r) {
            $sections[$r['name']] = (int) $r['met'] . ' of ' . (int) $r['n'] . ' met';
        }
        return ['label' => $s['label'], 'tone' => $s['tone'], 'sections' => $sections];
    }
}
