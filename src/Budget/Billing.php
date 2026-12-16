<?php
declare(strict_types=1);

namespace Align\Budget;

use Align\DB;
use Align\Providers\Psa\PsaProvider;
use Align\Providers\Psa\PsaRecurringInvoices;

/**
 * Estimates what each client pays you per month for managed services, from PSA invoices.
 *
 * Recurring invoices (2.45.0): a PSA that lists its recurring invoices (PsaRecurringInvoices: ITFlow 26.11+) is read
 * directly: each active, unarchived recurring invoice counts as its amount divided by its months (1, 3 or 12), so a
 * quarterly one is a third of its amount, a new one counts in full from the day it's set up, and a paused or
 * archived one drops out at once. A paused one whose pause ends within 31 days still counts (it bills again soon),
 * and so does one whose pause end has passed (ITFlow resumes it on its next run). An active recurring invoice counts
 * even when ITFlow is behind on making its invoices: it is still what the client is set up to pay.
 * The invoices those recurring invoices made are then left out of the averages below.
 *
 * Worked out from invoice history (1.45.1; PSAs that don't list recurring invoices, such as HaloPSA, or an ITFlow
 * that refuses the read): each schedule's frequency comes from the latest gap between its
 * invoices (a month, a quarter or a year; 2.45.0 added the quarter). A schedule that has billed only once counts as
 * yearly: a monthly one bills again within a month and is then counted monthly, while guessing monthly for a new
 * yearly invoice would make it twelve times too big. Each schedule counts as its latest amount divided by its months,
 * and schedules that stopped billing drop out. A draft made by a recurring invoice counts (2.45.0: ITFlow can leave
 * one for staff to check before it's sent; it is still that period's charge).
 *
 * Clients with no recurring invoices (or whose recurring invoices all stopped): their other invoices dated in the
 * last three full months (not draft or cancelled) are averaged per month, as before.
 *
 * Switch (2.49.0): Integrations → the PSA → "Managed-services estimate" (budget_msp_estimate, on by default) turns the
 * whole estimate off for an MSP that doesn't bill from its PSA (ITFlow with Invoicing and accounting switched off):
 * no invoices are read and the stored estimates are cleared. Left on, a PSA that refuses the invoice read (HTTP 403:
 * the module is off, or the key's user may not see invoices) is a skipped step with the PSA's reason, not a failed
 * one, and the last estimates are kept, so a permission slip doesn't empty every budget.
 *
 * Security assumptions: invoice rows come from the PSA and are untrusted: a client id is only used when it maps
 * to one of our clients (ext_id), dates must look like Y-m-d and not be in the future, amounts are cast to float,
 * and the estimate is never negative. The sync job calls syncFromPsa(); forClient() is a read for pages that
 * already checked access to the client.
 */
final class Billing
{
    /** 2.45.0 The order frequencies are listed in an estimate's detail ("2 monthly, 1 quarterly"). */
    private const ORDER = ['monthly' => 0, 'quarterly' => 1, 'yearly' => 2, 'yearly (billed once so far)' => 3];

    /**
     * Recomputes every client's managed-services estimate from the PSA's invoices and replaces psa_billing in one
     * transaction. Returns a summary line for the sync log.
     */
    public static function syncFromPsa(PsaProvider $p): string
    {
        try {
            $rows = $p->invoices();
        } catch (\RuntimeException $e) {
            if (!self::refused($e)) {
                throw $e;
            }
            // 2.49.0 not an error: the PSA said no (ITFlow: Invoicing and accounting switched off, or no Sales access)
            $n = $p->name();
            // The hint first, so a cut-short status line still has it; the PSA's own reason last
            $why = rtrim((string) preg_replace('/^.{0,40}? read failed: /', '', safe_error($e)), '. ');
            return "skipped: $n refused the invoices. Not billing from $n? Turn off \"Managed-services estimate\" on Integrations → $n. "
                . "The last estimates are kept. $n said: $why.";
        }
        // 2.45.0 only a PSA that can list them (StagingPsa implements the interface for every PSA, so ask the capability too)
        $lists = $p instanceof PsaRecurringInvoices && $p->supports('recurring_invoices');
        $listed = $lists ? $p->recurringInvoices() : null;
        $clients = array_column(DB::all('SELECT id, psa_id FROM clients WHERE psa_id IS NOT NULL'), 'id', 'psa_id');
        $from = date('Y-m-01', strtotime('first day of -3 months'));
        $to = date('Y-m-t', strtotime('last day of last month'));
        $today = date('Y-m-d');
        $schedules = [];   // client => schedule => [[date, amount], ...]
        $recent = [];      // client => ['plain' | 'unkeyed'] => invoices in the last 3 full months
        foreach ($rows as $r) {
            $cid = $clients[ext_id($r['client_id'] ?? null)] ?? null;
            $date = substr((string) ($r['date'] ?? ''), 0, 10);
            $status = strtolower((string) ($r['status'] ?? ''));
            $schedule = (string) ($r['schedule'] ?? '');
            $fromSchedule = !empty($r['recurring']) && $schedule !== '';
            // A draft made by a recurring invoice is that period's charge (2.45.0); other drafts aren't charges yet
            $skip = in_array($status, ['cancelled', 'canceled', 'non-billable', 'void'], true) || ($status === 'draft' && !$fromSchedule);
            if (!$cid || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > $today || $skip) {
                continue;
            }
            if ($fromSchedule && $listed !== null) {
                continue; // 2.45.0 counted from the recurring invoice itself, below
            }
            if ($fromSchedule) {
                $schedules[$cid][$schedule][] = [$date, (float) ($r['amount'] ?? 0)];
            } elseif ($date >= $from && $date <= $to) {
                // recurring without a schedule id (a PSA that doesn't say which): averaged, as before 1.45.1
                $recent[$cid][!empty($r['recurring']) ? 'unkeyed' : 'plain'][] = ['amount' => (float) ($r['amount'] ?? 0), 'month' => substr($date, 0, 7)];
            }
        }
        $avg = function (array $invs): array {
            // Divide by the months the client was actually billed in (new clients) - at most 3.
            $months = max(1, min(3, count(array_unique(array_column($invs, 'month')))));
            return [array_sum(array_column($invs, 'amount')) / $months, $months];
        };
        // 2.45.0 the PSA's own recurring invoices: client => [[amount / months, frequency], ...]
        $direct = [];
        $soon = date('Y-m-d', strtotime('+31 days'));
        foreach ($listed ?? [] as $ri) {
            $cid = $clients[ext_id($ri['client_id'] ?? null)] ?? null;
            $months = in_array($ri['months'] ?? null, [1, 3, 12], true) ? $ri['months'] : null;
            $amount = (float) ($ri['amount'] ?? 0);
            $pausedUntil = (string) ($ri['paused_until'] ?? '');
            $running = !empty($ri['active']) || ($pausedUntil !== '' && $pausedUntil <= $soon);
            if (!$cid || $months === null || !empty($ri['archived']) || !$running || $amount <= 0) {
                continue;
            }
            $direct[$cid][] = [$amount / $months, (string) ($ri['frequency'] ?? '')];
        }
        $now = date('Y-m-d H:i:s');
        $out = [];
        foreach (array_unique(array_merge(array_keys($direct), array_keys($schedules), array_keys($recent))) as $cid) {
            $monthly = 0.0;
            $kinds = [];
            $count = 0;
            foreach ($direct[$cid] ?? [] as [$m, $label]) {
                $monthly += $m;
                $kinds[$label] = ($kinds[$label] ?? 0) + 1;
                $count++;
            }
            foreach ($schedules[$cid] ?? [] as $invs) {
                $s = self::schedule($invs, $today);
                if ($s === null) {
                    continue; // stopped billing
                }
                $monthly += $s['amount'] / $s['months'];
                $kinds[$s['label']] = ($kinds[$s['label']] ?? 0) + 1;
                $count++;
            }
            if (!empty($recent[$cid]['unkeyed'])) {
                [$m] = $avg($recent[$cid]['unkeyed']);
                $monthly += $m;
                $kinds['averaged over 3 months'] = count($recent[$cid]['unkeyed']);
                $count++;
            }
            if ($count > 0) {
                uksort($kinds, fn($a, $b) => (self::ORDER[$a] ?? 9) <=> (self::ORDER[$b] ?? 9) ?: strcmp($a, $b));
                $out[$cid] = ['monthly' => $monthly, 'method' => 'recurring invoices', 'months' => 12, 'invoices' => $count,
                    'detail' => implode(', ', array_map(fn($k, $n) => $k === 'averaged over 3 months' ? "$n invoices $k" : "$n $k", array_keys($kinds), $kinds))];
            } elseif (!empty($recent[$cid]['plain'])) {
                // No recurring invoices (or all of them stopped): its other invoices of the last 3 months, averaged
                [$m, $months] = $avg($recent[$cid]['plain']);
                $out[$cid] = ['monthly' => $m, 'method' => 'all invoices', 'months' => $months, 'invoices' => count($recent[$cid]['plain']), 'detail' => null];
            }
        }
        DB::transaction(function () use ($out, $now) {
            DB::run('DELETE FROM psa_billing');
            foreach ($out as $cid => $b) {
                DB::insert('psa_billing', ['client_id' => $cid, 'monthly' => round(max(0.0, $b['monthly']), 2), 'method' => $b['method'], 'months' => $b['months'],
                    'invoices' => $b['invoices'], 'detail' => $b['detail'], 'computed_at' => $now]);
            }
        });
        $summary = count($out) . ' clients with a managed-services estimate';
        if ($listed !== null) {
            return $summary . ' (' . count($listed) . ' recurring invoices read from ' . $p->name() . ')';
        }
        if ($lists) {
            $why = $p->recurringInvoicesRefusal();
            return $summary . '; ' . ($why !== '' ? $why : $p->name() . " didn't list its recurring invoices")
                . ', so how often each one bills was worked out from its invoices';
        }
        return $summary;
    }

    /**
     * One recurring schedule: its latest amount and how many months that covers, or null when it has stopped.
     * Recurring invoices repeat monthly, quarterly (ITFlow 26.11+; 2.45.0) or yearly, so the gap between invoices is
     * snapped to one of them: up to 75 days is monthly (a skipped or cancelled month is still monthly), up to 200 days
     * quarterly, longer yearly. A gap that looks quarterly after an earlier monthly gap is read as monthly: two
     * cancelled months, not a schedule that changed (ITFlow keeps one frequency per recurring invoice). Invoices less than 20 days apart (a duplicate, or one sent early by hand) don't count
     * as a gap.
     * @param array<int, array{0:string, 1:float}> $invs [date, amount]
     * @return ?array{amount:float, months:int, label:string}
     */
    public static function schedule(array $invs, string $today): ?array
    {
        usort($invs, fn($a, $b) => strcmp($a[0], $b[0]));
        $last = end($invs);
        $age = (int) round((strtotime($today) - strtotime($last[0])) / 86400);
        $gaps = []; // real gaps, latest first
        for ($i = count($invs) - 1; $i > 0; $i--) {
            $d = (strtotime($invs[$i][0]) - strtotime($invs[$i - 1][0])) / 86400;
            if ($d >= 20) {
                $gaps[] = $d;
            }
        }
        $gap = $gaps[0] ?? null;
        $months = $gap === null || $gap > 200 ? 12 : ($gap > 75 ? 3 : 1);
        if ($months === 3 && min($gaps) <= 75) {
            $months = 1; // 2.45.0 monthly with skipped months
        }
        // Stopped when the next invoice is well overdue: 30 days late for monthly or quarterly, 45 for yearly
        if ($age > match ($months) { 1 => 30.44 + 30, 3 => 91.31 + 30, default => 365.25 + 45 }) {
            return null;
        }
        if ($last[1] <= 0) {
            return null; // a credit or zero invoice isn't a charge
        }
        $label = $gap === null ? 'yearly (billed once so far)' : match ($months) { 1 => 'monthly', 3 => 'quarterly', default => 'yearly' };
        return ['amount' => $last[1], 'months' => $months, 'label' => $label];
    }

    /**
     * 2.49.0 Whether the estimate is in use: the setting is on (the default) and the PSA can read invoices. The sync
     * reads invoices only then, and the budget page's hint mentions PSA invoices only then.
     */
    public static function enabled(): bool
    {
        return \Align\Settings::get('budget_msp_estimate', '1') === '1' && \Align\Providers\Providers::psaSupports('invoices');
    }

    /** 2.49.0 Removes every stored estimate (the switch was turned off). Returns how many there were. */
    public static function clear(): int
    {
        $n = (int) DB::value('SELECT COUNT(*) FROM psa_billing');
        DB::run('DELETE FROM psa_billing');
        return $n;
    }

    /**
     * 2.49.0 Whether $e is the PSA refusing the invoice read (HTTP 403 under the provider's own error), as opposed
     * to the PSA being down, a bad key or bad data, which stay errors.
     */
    private static function refused(\Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof \Align\Http\HttpException && $x->getCode() === 403) {
                return true;
            }
        }
        return false;
    }

    /** The client's stored estimate (monthly, method, months, invoices, detail), or null. */
    public static function forClient(int $clientId): ?array
    {
        return DB::one('SELECT * FROM psa_billing WHERE client_id = ?', [$clientId]);
    }
}
