<?php
declare(strict_types=1);

namespace Align\Compliance;

use Align\DB;

/**
 * Compliance scoring, device-data indicators, crosswalk tags and matches between frameworks.
 *
 * Security assumptions: every per-client query joins answers on the given client id, so one client's answers never
 * show for another; callers have checked access to that client. allScores() covers every client (staff overview,
 * dashboard and portfolio filter it to clients in planning). Tags are normalized to [a-z0-9_] by cleanTags().
 */
final class Compliance
{
    public const STATUSES = [
        'not_assessed' => ['Not assessed', 'secondary', 'fa-circle-question'],
        'met' => ['Met', 'success', 'fa-circle-check'],
        'partial' => ['Partial', 'warning', 'fa-circle-half-stroke'],
        'not_met' => ['Not met', 'danger', 'fa-circle-xmark'],
        'na' => ['N/A', 'light', 'fa-circle-minus'],
    ];

    public const AUTO_CHECKS = [
        'os_supported' => 'Devices on a supported OS',
        'hw_lifecycle' => 'Hardware within lifecycle',
        'warranty' => 'Servers & network gear under warranty',
        'stale' => 'Devices checking in to RMM',
    ];

    /**
     * 2.6.1 Every automatic check a control can use: the device checks and the client's security checks (Microsoft
     * 365; 2.6.3 also Google Workspace and email authentication, Health\SecurityChecks). key => label
     */
    public static function checks(): array
    {
        return self::AUTO_CHECKS + \Align\Health\SecurityChecks::labels();
    }

    /**
     * 2.6.1 Indicators for one client's checklist: the device checks (indicators()) and its security checks from the
     * last sync (Microsoft 365; 2.6.3 also Google Workspace and email authentication; unknown when not connected).
     * $devices: Lifecycle::devices($clientId). The caller has checked access to the client.
     */
    public static function forClient(int $clientId, array $devices): array
    {
        return self::indicators($devices) + \Align\Health\SecurityChecks::indicators($clientId, $devices);
    }

    /** Score for one client + framework (counts by status; partial counts half, N/A is left out). */
    public static function score(int $clientId, int $frameworkId): array
    {
        // Grouped by "st", not "status": that name is also the column's, and the database groups by the column then, so controls
        // without a saved row and those saved as Not assessed came back as two rows and one count replaced the other
        $rows = DB::all('SELECT COALESCE(s.status, \'not_assessed\') AS st, COUNT(*) AS n
            FROM compliance_controls c
            LEFT JOIN client_control_status s ON s.control_id = c.id AND s.client_id = ?
            WHERE c.framework_id = ? GROUP BY st', [$clientId, $frameworkId]);
        return self::fromCounts(array_column($rows, 'n', 'st'));
    }

    /** Scores for every assigned client/framework pair: [client_id][framework_id] => score */
    public static function allScores(): array
    {
        $rows = DB::all('SELECT cf.client_id, cf.framework_id, COALESCE(s.status, \'not_assessed\') AS st, COUNT(*) AS n
            FROM client_frameworks cf
            JOIN compliance_controls c ON c.framework_id = cf.framework_id
            LEFT JOIN client_control_status s ON s.control_id = c.id AND s.client_id = cf.client_id
            GROUP BY cf.client_id, cf.framework_id, st');
        $counts = [];
        foreach ($rows as $r) {
            $counts[$r['client_id']][$r['framework_id']][$r['st']] = (int) $r['n'];
        }
        $out = [];
        foreach ($counts as $cid => $fws) {
            foreach ($fws as $fid => $c) {
                $out[$cid][$fid] = self::fromCounts($c);
            }
        }
        return $out;
    }

    /**
     * 2.56.0 A short fingerprint of a control's answer as it is now, so a save can tell whether somebody changed it since the
     * page opened (times are kept to the second, so they can't). $row: status, notes, evidence, owner, due_date, document_id.
     */
    public static function mark(array $row): string
    {
        return substr(hash('sha256', json_encode(array_map(fn($k) => (string) ($row[$k] ?? ($k === 'status' ? 'not_assessed' : '')), ['status', 'notes', 'evidence', 'owner', 'due_date', 'document_id', ...(($row['response'] ?? '') !== '' && $row['response'] !== null ? ['response'] : [])]))), 0, 16);
    }

    /**
     * 2.56.0 Automatic checks that only support a control: [check => refs]. The check passing doesn't show the control is
     * met (servers under warranty say nothing about firewall rules; a supported OS isn't a patched one), so it never
     * suggests Met there; failing, it still suggests Not met. By ref, so a copy of a built-in framework follows too.
     */
    public const SUPPORTS = [
        'warranty' => ['12.1', 'SC.L1-b.1.x', 'SC.L2-3.13.1', 'MSB-17', 'A1.2', 'A.7.13'],
        'os_supported' => ['2.2', 'CI-13', 'SI.L1-b.1.xii', 'SI.L2-3.14.1', 'A.8.8', 'CC7.1', 'PR.PS-02', '§7123(c)(5)'],
        'stale' => ['1.3', 'A.8.1', 'ID.AM-01', 'DE.CM-09', '12.5.1'],
        'hw_lifecycle' => ['ID.AM-08', '12.3.4'],
        'm365_mfa_admins' => ['MSB-27'],
        'huntress_incidents' => ['RS.MI-01'],
        'sat_phishing' => ['12.6.3.1', '14.2', 'MSB-24'],
        'sat_training' => ['AT.L2-3.2.1', '12.6.1', '12.6.3'],
        'email_dmarc' => ['M365-EXO-03'],
    ];

    /** 2.56.0 Controls a failing check says nothing about either: an expired warranty isn't an open network boundary. */
    private const NO_HINT = ['warranty' => ['SC.L1-b.1.x', 'SC.L2-3.13.1', 'A1.2']];

    /**
     * 2.56.0 A control's automatic check as it may be used for that control: its row in $indicators (forClient) with
     * 'supports' true, and no Met suggestion, when it only supports the control (SUPPORTS). Null when the control has no
     * check or the client has no such indicator. $control: a row with ref and auto_check.
     */
    public static function indicatorFor(array $indicators, array $control): ?array
    {
        $check = (string) ($control['auto_check'] ?? '');
        $i = $indicators[$check] ?? null;
        if ($i === null) {
            return null;
        }
        $ref = (string) ($control['ref'] ?? '');
        $i['supports'] = in_array($ref, self::SUPPORTS[$check] ?? [], true);
        if ($i['supports'] && ($i['suggest'] ?? null) === 'met' || in_array($ref, self::NO_HINT[$check] ?? [], true)) {
            $i['suggest'] = null;
        }
        return $i;
    }

    /**
     * 2.56.0 The average score of several frameworks (fromCounts() results), leaving out those not started and those
     * where nothing applies; null when none counts. The one average used everywhere (client list, dashboard, reports,
     * health score, API), so the pages agree.
     */
    public static function average(array $scores): ?int
    {
        $n = array_column(array_filter($scores, fn($s) => $s['counts']), 'score');
        return $n ? (int) round(array_sum($n) / count($n)) : null;
    }

    /**
     * Score, share assessed and tone from counts per status. 2.56.0: 100 only when everything that applies is Met (99 at
     * most otherwise, and so is "assessed" while something isn't); 'counts' is false for a framework nobody started or
     * where nothing applies, and 'label' is what to show ("58%", "Not started" or "Nothing applies"; plain text).
     */
    public static function fromCounts(array $c): array
    {
        $c = array_map('intval', $c) + ['met' => 0, 'partial' => 0, 'not_met' => 0, 'na' => 0, 'not_assessed' => 0];
        $total = array_sum($c);
        $applicable = $total - $c['na'];
        $score = $applicable > 0 ? (int) round(($c['met'] + 0.5 * $c['partial']) / $applicable * 100) : 0;
        $assessed = $total > 0 ? (int) round(($total - $c['not_assessed']) / $total * 100) : 0;
        $score = $c['met'] < $applicable ? min($score, 99) : $score;
        $assessed = $c['not_assessed'] > 0 ? min($assessed, 99) : $assessed;
        $started = $total > $c['not_assessed'];
        $counts = $started && $applicable > 0;
        return $c + [
            'total' => $total,
            'applicable' => $applicable,
            'score' => $score,
            'assessed' => $assessed,
            'counts' => $counts,
            'label' => $counts ? $score . '%' : ($started ? 'Nothing applies' : 'Not started'),
            'tone' => !$counts ? 'secondary' : ($score >= 80 ? 'success' : ($score >= 50 ? 'warning' : 'danger')),
        ];
    }

    /**
     * Device-data indicators used beside controls that have an auto_check.
     * @param array $devices evaluated devices from Lifecycle::devices($clientId)
     */
    public static function indicators(array $devices): array
    {
        $active = array_filter($devices, fn($d) => !\Align\Lifecycle\Lifecycle::notInUse($d));
        $count = fn(callable $f) => count(array_filter($active, $f));
        $withOs = $count(fn($d) => $d['os_rule'] !== null);
        $hw = $count(fn($d) => $d['is_hardware']);
        $infra = $count(fn($d) => $d['is_hardware'] && in_array($d['device_class'], ['server', 'network'], true));
        $agents = $count(fn($d) => $d['source'] === 'rmm');

        $bad = [
            'os_supported' => $count(fn($d) => in_array('os_eos', $d['flags'], true)),
            'hw_lifecycle' => $count(fn($d) => in_array('replace', $d['flags'], true)),
            'warranty' => $count(fn($d) => $d['is_hardware'] && in_array($d['device_class'], ['server', 'network'], true)
                && (in_array('warranty_expired', $d['flags'], true) || !$d['warranty_end'])),
            'stale' => $count(fn($d) => $d['stale']),
        ];
        $of = ['os_supported' => $withOs, 'hw_lifecycle' => $hw, 'warranty' => $infra, 'stale' => $agents];
        $detail = [
            'os_supported' => '%d of %d devices on an unsupported OS',
            'hw_lifecycle' => '%d of %d hardware devices past end of life',
            'warranty' => '%d of %d servers / network devices out of warranty or with no warranty date',
            'stale' => '%d of %d RMM devices have not checked in recently',
        ];
        $out = [];
        foreach (self::AUTO_CHECKS as $key => $label) {
            $out[$key] = [
                'label' => $label,
                'bad' => $bad[$key],
                'of' => $of[$key],
                'ok' => $of[$key] > 0 && $bad[$key] === 0,
                'unknown' => $of[$key] === 0,
                'text' => $of[$key] === 0 ? 'No data yet' : sprintf($detail[$key], $bad[$key], $of[$key]),
                'suggest' => $of[$key] === 0 ? null : ($bad[$key] === 0 ? 'met' : 'not_met'),
            ];
        }
        return $out;
    }

    /** Normalizes typed tags ("IAM MFA, cfg_baseline") to "iam_mfa,cfg_baseline"; at most 8. */
    public static function cleanTags(string $raw): ?string
    {
        $tags = [];
        foreach (preg_split('/[,;\s]+/', strtolower($raw)) ?: [] as $t) {
            $t = trim(preg_replace('/[^a-z0-9_]/', '', $t) ?? '', '_');
            if ($t !== '' && strlen($t) <= 40) {
                $tags[$t] = true;
            }
        }
        return $tags ? implode(',', array_slice(array_keys($tags), 0, 8)) : null;
    }

    /** Every tag in use, for the tag picker (plain text: the view escapes it). */
    public static function allTags(): array
    {
        $all = [];
        foreach (DB::all('SELECT DISTINCT tags FROM compliance_controls WHERE tags IS NOT NULL') as $r) {
            foreach (self::tagList($r['tags']) as $t) {
                $all[$t] = true;
            }
        }
        ksort($all);
        return array_keys($all);
    }

    /** Tags stored on a control ("a,b,c") as a list, primary tag first. */
    public static function tagList(?string $tags): array
    {
        return $tags ? array_values(array_filter(array_map('trim', explode(',', $tags)))) : [];
    }

    /**
     * Crosswalk: for each control in $controls (rows with id, tags), the matching controls in the
     * client's OTHER assigned frameworks, with the client's answers there.
     * A match needs a strong overlap: its primary tag is one of ours, ours is one of its, or they share
     * two or more tags. (2.56.0) 'suggest' needs more than one shared tag (score 4), is never Not applicable, and is never
     * given for a control that is asked on its own (Setup::ALONE). Returns [control_id => ['matches' => [...], 'suggest' => match|null]], where
     * 'suggest' is set when the best answered match is strong and every equally ranked answered match agrees on the status (used by
     * "Fill from matching answers").
     */
    public static function crosswalk(int $clientId, int $frameworkId, array $controls): array
    {
        $mine = [];
        foreach ($controls as $c) {
            if ($t = self::tagList($c['tags'] ?? null)) {
                $mine[(int) $c['id']] = $t;
            }
        }
        if (!$mine) {
            return [];
        }
        $others = DB::all("SELECT c.id, c.ref, c.title, c.tags, f.id AS fw_id, f.name AS fw_name,
                COALESCE(s.status, 'not_assessed') AS status, s.notes, s.evidence, s.document_id
            FROM client_frameworks cf
            JOIN compliance_frameworks f ON f.id = cf.framework_id
            JOIN compliance_controls c ON c.framework_id = f.id AND c.tags IS NOT NULL
            LEFT JOIN client_control_status s ON s.control_id = c.id AND s.client_id = cf.client_id
            WHERE cf.client_id = ? AND cf.framework_id <> ?
            ORDER BY f.name, c.sort, c.id", [$clientId, $frameworkId]);
        if (!$others) {
            return [];
        }
        $alone = [];
        foreach ($controls as $c) {
            if (Setup::alone((string) ($c['ref'] ?? ''))) {
                $alone[(int) $c['id']] = true;
            }
        }
        $byTag = [];
        foreach ($others as $k => $o) {
            $others[$k]['tag_list'] = self::tagList($o['tags']);
            foreach ($others[$k]['tag_list'] as $t) {
                $byTag[$t][] = $k;
            }
        }
        $out = [];
        foreach ($mine as $cid => $tags) {
            $cand = [];
            foreach ($tags as $t) {
                foreach ($byTag[$t] ?? [] as $k) {
                    $cand[$k] = true;
                }
            }
            $matches = [];
            foreach (array_keys($cand) as $k) {
                $o = $others[$k];
                $shared = count(array_intersect($tags, $o['tag_list']));
                $score = $shared + (in_array($tags[0], $o['tag_list'], true) ? 1 : 0) + (in_array($o['tag_list'][0], $tags, true) ? 1 : 0);
                if ($score < 2) {
                    continue;
                }
                unset($o['tags'], $o['tag_list']);
                $o['score'] = $score;
                $o['answered'] = $o['status'] !== 'not_assessed';
                $matches[] = $o;
            }
            if (!$matches) {
                continue;
            }
            usort($matches, fn($a, $b) => [$b['answered'], $b['score'], $a['fw_name']] <=> [$a['answered'], $a['score'], $b['fw_name']]);
            $answered = array_values(array_filter($matches, fn($m) => $m['answered']));
            $suggest = null;
            if ($answered && $answered[0]['score'] >= 4 && !isset($alone[$cid])) { // bulk fill only on a strong match (2.56.0: more than one tag)
                $top = array_filter($answered, fn($m) => $m['score'] === $answered[0]['score']);
                if ($answered[0]['status'] !== 'na' && count(array_unique(array_column($top, 'status'))) === 1) {
                    $suggest = $answered[0];
                }
            }
            $out[$cid] = ['matches' => $matches, 'answered' => count($answered), 'suggest' => $suggest];
        }
        return $out;
    }
}
