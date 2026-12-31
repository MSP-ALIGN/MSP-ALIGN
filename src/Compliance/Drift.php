<?php
declare(strict_types=1);

namespace Align\Compliance;

use Align\Auth;
use Align\DB;
use Align\Lifecycle\Lifecycle;

/**
 * 2.60.0 When a Met answer may no longer be true, and when its proof is old. Neither changes an answer.
 *
 * Slipping: every night (`align compliance:nightly`) each Met answer with an automatic check is held against it. A check that says Not met NIGHTS
 * nights in a row marks the control ("May have slipped"). Each night needs a reading of its own (measured_at): the same old result, or a tool
 * that can't be read, counts as neither, and a night missed before it's marked starts the count again. The mark goes when the check passes, the answer changes, or a person says it's still correct (ok_at; it comes back only after
 * the check has passed and failed again).
 *
 * Old proof: a Met or Partial answer whose newest proof is older than a year, or sooner where the framework asks for that work more
 * often (Tasks::OFTEN). A written document is judged by its own review date. Worked out when a page is opened.
 *
 * Security: no untrusted input but ids, checked by the callers; the checks' texts are plain text for the views to escape.
 */
final class Drift
{
    /** Nights in a row a check must fail before the control is marked. */
    public const NIGHTS = 2;

    /** Months a proof counts as current, unless the framework asks more often. */
    public const MONTHS = 12;

    /** Hours after which a reading says nothing about today. */
    private const FRESH_HOURS = 36;

    /** The nightly check for every client in planning. Returns [marked now, answers held against a check]. */
    public static function nightly(): array
    {
        $today = date('Y-m-d');
        $before = date('Y-m-d', strtotime('-1 day'));
        // An answer that isn't Met any more has nothing to slip from
        DB::run("DELETE x FROM control_slips x LEFT JOIN client_control_status s ON s.client_id = x.client_id AND s.control_id = x.control_id WHERE s.status IS NULL OR s.status <> 'met'");
        $n = 0;
        $by = [];
        foreach (DB::all("SELECT s.client_id, c.id, c.ref, c.auto_check, x.nights, x.first_on, x.last_on, x.measured_at FROM client_control_status s JOIN compliance_controls c ON c.id = s.control_id AND c.auto_check IS NOT NULL AND c.auto_check <> ''
            JOIN client_frameworks cf ON cf.client_id = s.client_id AND cf.framework_id = c.framework_id JOIN clients cl ON cl.id = s.client_id AND cl.is_archived = 0 AND cl.planning_excluded = 0
            LEFT JOIN control_slips x ON x.client_id = s.client_id AND x.control_id = c.id WHERE s.status = 'met'") as $r) {
            $by[(int) $r['client_id']][] = $r;
        }
        foreach ($by as $cid => $rows) {
            try {
                $devices = (new Lifecycle())->devices($cid);
                $ind = Compliance::forClient($cid, $devices);
                $at = self::measured($cid, $devices);
            } catch (\Throwable $e) {
                error_log('MSP Align: compliance check of client ' . $cid . ': ' . $e->getMessage()); // one client's fault doesn't stop the others
                continue;
            }
            foreach ($rows as $r) {
                $i = Compliance::indicatorFor($ind, $r);
                $read = $at(isset(Compliance::AUTO_CHECKS[$r['auto_check']]) ? 'devices' : strtok((string) $r['auto_check'], '_'));
                if (!$i || !empty($i['unknown']) || $read === null) {
                    continue;
                }
                $n++;
                if (!empty($i['ok'])) {
                    DB::run('DELETE FROM control_slips WHERE client_id = ? AND control_id = ?', [$cid, $r['id']]);
                } elseif (($i['suggest'] ?? null) === 'not_met' && $r['last_on'] !== $today && ($r['measured_at'] === null || $read > $r['measured_at'])) { // (once a night, however often it runs)
                    $on = $r['nights'] !== null && ((int) $r['nights'] >= self::NIGHTS || $r['last_on'] >= $before); // marked already, or the night right after
                    DB::upsert('control_slips', ['client_id' => $cid, 'control_id' => (int) $r['id'], 'nights' => $on ? min(60000, (int) $r['nights'] + 1) : 1, 'last_on' => $today, 'measured_at' => $read,
                        'what' => mb_substr($i['label'] . ': ' . $i['text'], 0, 500)] + ($on ? ['first_on' => (string) $r['first_on']] : ['first_on' => $today]), ['client_id', 'control_id']);
                }
            }
        }
        return [(int) DB::value('SELECT COUNT(*) FROM control_slips WHERE nights >= ? AND ok_at IS NULL', [self::NIGHTS]), $n];
    }

    /**
     * When what the client's checks go by was read, as a function of the check's kind (its key's first word, or devices): a time, or
     * null when that's too long ago to say anything about today. What people enter by hand, training files and connectors that don't say
     * count as read now (a connector leaves out what it couldn't read).
     */
    private static function measured(int $clientId, array $devices): callable
    {
        $rmm = array_filter(array_map(fn($d) => ($d['source'] ?? '') === 'rmm' ? (string) ($d['synced_at'] ?? '') : '', $devices));
        $at = ['devices' => $rmm ? max($rmm) : date('Y-m-d H:i:s'), 'm365' => DB::value('SELECT security_at FROM client_m365 WHERE client_id = ?', [$clientId]), 'gws' => DB::value('SELECT security_at FROM client_gws WHERE client_id = ?', [$clientId]),
            'email' => DB::value('SELECT MAX(checked_at) FROM client_email_auth WHERE client_id = ?', [$clientId]), 'huntress' => \Align\Huntress\Clients::org($clientId)['synced_at'] ?? null];
        $limit = date('Y-m-d H:i:s', time() - self::FRESH_HOURS * 3600);
        return function (string $kind) use ($at, $limit): ?string {
            $t = array_key_exists($kind, $at) ? $at[$kind] : date('Y-m-d H:i:s');
            return $t && (string) $t >= $limit ? (string) $t : null;
        };
    }

    /** The client's marked controls: control id => [what, first_on]. */
    public static function slipped(int $clientId): array
    {
        return array_column(DB::all('SELECT control_id, what, first_on FROM control_slips WHERE client_id = ? AND nights >= ? AND ok_at IS NULL', [$clientId, self::NIGHTS]), null, 'control_id');
    }

    /** A person says the answer is still correct whatever the check says. True when it was marked. */
    public static function ok(int $clientId, int $controlId): bool
    {
        return DB::run('UPDATE control_slips SET ok_by = ?, ok_at = NOW() WHERE client_id = ? AND control_id = ? AND nights >= ? AND ok_at IS NULL', [Auth::id(), $clientId, $controlId, self::NIGHTS])->rowCount() > 0;
    }

    /** The answer changed, so what was seen before says nothing about it. */
    public static function forget(int $clientId, int $controlId): void
    {
        DB::run('DELETE FROM control_slips WHERE client_id = ? AND control_id = ?', [$clientId, $controlId]);
    }

    /** How many months the framework gives a control's proof: MONTHS, or fewer for work it asks for more often. */
    public static function months(string $slug, ?string $tags): int
    {
        $m = self::MONTHS;
        $have = Compliance::tagList($tags);
        foreach (Tasks::OFTEN as $kind => $by) {
            if (isset($by[$slug]) && array_intersect($have, Tasks::KINDS[$kind][3])) {
                $m = min($m, $by[$slug]);
            }
        }
        return $m;
    }

    /** The day a proof (Proofs::forClient) is from: when somebody last said it's current, its file came, or its text was published; Y-m-d. */
    public static function date(array $p): string
    {
        $own = $p['document_id'] === null ? $p['created_at'] : ($p['doc_kind'] === 'file' ? ($p['file_at'] ?? $p['doc_created']) : ($p['published_at'] ?? $p['doc_created']));
        return substr(max((string) $own, (string) $p['checked_at']), 0, 10);
    }

    /** Whether a proof shows anything: a written document only while it's published (a draft or an archived one doesn't). $p: Proofs::forClient, or one in a review's copy. */
    public static function counts(array $p): bool
    {
        return ($p['document_id'] ?? null) === null || ($p['doc_kind'] ?? $p['kind'] ?? '') !== 'page' || ($p['doc_status'] ?? $p['status'] ?? '') === 'active';
    }

    /** Whether all of a control's $proofs are old: the newest one's date, or null (one is current, or there are none). */
    public static function old(array $proofs, int $months): ?string
    {
        $limit = date('Y-m-d', strtotime("-$months months"));
        $newest = '';
        foreach ($proofs as $p) {
            if (!self::counts($p)) {
                continue;
            }
            $d = self::date($p);
            $newest = max($newest, $d);
            // A policy is current until its own review date (or when somebody said so lately)
            $own = $p['document_id'] !== null && in_array($p['doc_category'], ['wisp', 'policy', 'procedure', 'plan'], true) && $p['review_due'] ? $p['review_due'] >= date('Y-m-d') : null;
            if ($own ?? $d >= $limit or (string) $p['checked_at'] >= $limit) {
                return null;
            }
        }
        return $newest === '' ? null : $newest;
    }

    /** A person says a control's proofs are still current. How many there were. */
    public static function current(int $clientId, int $controlId): int
    {
        return DB::run('UPDATE control_proofs SET checked_at = NOW() WHERE client_id = ? AND control_id = ?', [$clientId, $controlId])->rowCount();
    }

    /**
     * For To do and the overview: per client in planning, the controls that may have slipped and those with old proof:
     * client id => [name, slipped, old, fws (framework id => [slipped, old])]. $clientId for one.
     */
    public static function clients(?int $clientId = null): array
    {
        $in = $clientId ? ' AND cl.id = ' . $clientId : '';
        $out = [];
        $add = function (array $r, string $k) use (&$out): void {
            $out[(int) $r['client_id']] ??= ['name' => $r['client_name'], 'slipped' => 0, 'old' => 0, 'fws' => []];
            $o = &$out[(int) $r['client_id']];
            $o[$k]++;
            $o['fws'][(int) $r['framework_id']] ??= ['slipped' => 0, 'old' => 0];
            $o['fws'][(int) $r['framework_id']][$k]++;
        };
        $from = "JOIN compliance_controls c ON c.id = x.control_id JOIN client_frameworks cf ON cf.client_id = x.client_id AND cf.framework_id = c.framework_id
            JOIN clients cl ON cl.id = x.client_id AND cl.is_archived = 0 AND cl.planning_excluded = 0$in";
        foreach (DB::all("SELECT x.client_id, cl.name AS client_name, c.framework_id FROM control_slips x $from JOIN client_control_status s ON s.client_id = x.client_id AND s.control_id = x.control_id AND s.status = 'met' WHERE x.nights >= ? AND x.ok_at IS NULL", [self::NIGHTS]) as $r) {
            $add($r, 'slipped');
        }
        $by = [];
        foreach (DB::all('SELECT ' . Proofs::FIELDS . ", cl.name AS client_name, c.framework_id, c.tags, f.slug FROM control_proofs p LEFT JOIN documents d ON d.id = p.document_id
            JOIN client_control_status s ON s.client_id = p.client_id AND s.control_id = p.control_id AND s.status IN ('met','partial') " . str_replace('x.', 'p.', $from) . ' JOIN compliance_frameworks f ON f.id = c.framework_id') as $p) {
            $by[$p['client_id'] . '-' . $p['control_id']][] = $p;
        }
        foreach ($by as $ps) {
            if (self::old($ps, self::months((string) $ps[0]['slug'], $ps[0]['tags'])) !== null) {
                $add($ps[0], 'old');
            }
        }
        return $out;
    }
}
