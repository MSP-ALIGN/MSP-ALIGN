<?php
declare(strict_types=1);

namespace Align\Lists;

use Align\Lifecycle\DeviceFilters;
use Align\Roadmap\Roadmap;

/**
 * 2.54.0 Sorting a list by a column: ?sort=eol, or ?sort=-eol for the other way. Every matching row is sorted, before the
 * page is cut to what's drawn. Rows without a value go last either way, and rows that are equal keep the list's own order.
 *
 * Security assumptions: ?sort= is untrusted: only a column named in DEVICES or PROJECTS counts, and it's compared in PHP,
 * never put into SQL. The links th() and choices() make are the page's own path and query, escaped.
 */
final class Sort
{
    /** Devices & assets: column => label. */
    public const DEVICES = ['name' => 'Name', 'client' => 'Client', 'type' => 'Type', 'user' => 'Last user', 'backup' => 'Backup', 'model' => 'Model', 'serial' => 'Serial', 'os' => 'OS',
        'start' => 'In service', 'warranty' => 'Warranty', 'eol' => 'End of life', 'status' => 'Status', 'cost' => 'Est. cost'];

    /** Projects: column => label. */
    public const PROJECTS = ['title' => 'Project', 'quarter' => 'Quarter', 'client' => 'Client', 'category' => 'Category', 'status' => 'Status', 'priority' => 'Priority', 'cost' => 'Budget', 'recurring' => 'Recurring', 'ticket' => 'Ticket'];

    /** ?sort= when it's one of $columns (with "-" for descending), else ''. */
    public static function from(array $columns): string
    {
        $s = query('sort');
        return isset($columns[ltrim($s, '-')]) && preg_match('/^-?[a-z]+$/D', $s) ? $s : '';
    }

    /** Devices (Lifecycle::devices rows) in order of $sort. $backupMap: Backup::deviceMap(), needed for 'backup'. */
    public static function devices(array $rows, string $sort, array $backupMap = []): array
    {
        $tones = ['bad' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];
        $value = match (ltrim($sort, '-')) {
            'name' => fn($d) => $d['name'],
            'client' => fn($d) => $d['client_name'],
            'type' => fn($d) => $d['type'],
            'user' => fn($d) => $d['last_user'] ? short_user($d['last_user']) : null,
            'backup' => fn($d) => isset($backupMap[(int) $d['id']]) && empty($backupMap[(int) $d['id']]['exempt']) ? ($backupMap[(int) $d['id']]['last_point'] ?? '0000') : null, // never backed up is the oldest
            'model' => fn($d) => trim(short_make($d['manufacturer']) . ' ' . ($d['model'] ?? '')),
            'serial' => fn($d) => $d['serial'],
            'os' => fn($d) => $d['os_name'] ? os_label($d['os_name'], $d['os_build'], $d['os_rule']) : $d['firmware'],
            'start' => fn($d) => $d['start_date'],
            'warranty' => fn($d) => $d['warranty_end'],
            'eol' => fn($d) => $d['eol_date'],
            'status' => fn($d) => ($tones[$d['status_tone']] ?? 4) . $d['status_label'], // most pressing first
            'cost' => fn($d) => $d['is_hardware'] && !\Align\Lifecycle\Lifecycle::inactive($d) ? (float) $d['replacement_cost'] : null,
            default => null,
        };
        return self::by($rows, $value, $sort);
    }

    /** Projects (ProjectController rows, with ticket_state) in order of $sort. */
    public static function projects(array $rows, string $sort): array
    {
        $status = array_flip(array_keys(Roadmap::STATUSES));
        $value = match (ltrim($sort, '-')) {
            'title' => fn($p) => $p['title'],
            'quarter' => fn($p) => $p['target_quarter'],
            'client' => fn($p) => $p['client_name'],
            'category' => fn($p) => Roadmap::category($p['category'])[0],
            'status' => fn($p) => (float) ($status[$p['status']] ?? 99),
            'priority' => fn($p) => (float) (['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3][$p['priority']] ?? 9), // most pressing first
            'cost' => fn($p) => $p['cost'] !== null ? (float) $p['cost'] : null,
            'recurring' => fn($p) => $p['recurring_monthly'] ? (float) $p['recurring_monthly'] : null,
            'ticket' => fn($p) => $p['ticket_state']['key'] === 'closed' ? null : $p['ticket_state']['text'],
            default => null,
        };
        return self::by($rows, $value, $sort);
    }

    /** $rows by $value (text or a number; null and '' are blank), each value worked out once. */
    private static function by(array $rows, ?\Closure $value, string $sort): array
    {
        if ($value === null) {
            return $rows;
        }
        // With PHP's intl extension é sorts with e; without it, after z. Either way PC-2 comes before PC-10, whatever the case
        $words = class_exists(\Collator::class) ? new \Collator('root') : null;
        $words?->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
        $keys = [];
        $blank = [];
        foreach ($rows as $i => $r) {
            $v = $value($r);
            if ($v === null || $v === '') {
                $blank[] = $r;
            } else {
                $keys[$i] = is_float($v) ? $v : ($words ? $words->getSortKey((string) $v) : mb_strtolower((string) $v));
            }
        }
        $down = $sort[0] === '-' ? -1 : 1;
        uasort($keys, fn($a, $b) => $down * (is_float($a) ? $a <=> $b : ($words ? strcmp($a, $b) : strnatcmp($a, $b)))); // (stable: equal rows keep their order)
        return [...array_map(fn($i) => $rows[$i], array_keys($keys)), ...$blank];
    }

    /** This page sorted by $key instead: again for the column it's sorted by turns it round. $key '' = the list's own order. */
    public static function url(string $key, string $sort): string
    {
        $qs = $_GET;
        unset($qs['sort'], $qs['add']); // ?add=1 opens the Add window: once
        if ($key !== '') {
            $qs['sort'] = $sort === $key ? "-$key" : $key;
        }
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        return $path . ($qs ? '?' . http_build_query($qs) : '');
    }

    /** A column heading that sorts, as escaped HTML. $sort null: a plain heading (a list that doesn't sort). */
    public static function th(string $key, string $label, ?string $sort, string $class = ''): string
    {
        $c = $class !== '' ? ' class="' . e($class) . '"' : '';
        if ($sort === null) {
            return "<th$c>" . e($label) . '</th>';
        }
        $on = ltrim($sort, '-') === $key;
        $down = $on && $sort[0] === '-';
        return "<th$c" . ($on ? ' aria-sort="' . ($down ? 'descending' : 'ascending') . '"' : '') . '><a class="sort-link' . ($on ? ' active' : '') . '" href="' . e(self::url($key, $sort)) . '" rel="nofollow" data-sort="' . e($key) . '">'
            . e($label) . '<i class="fas ' . ($on ? ($down ? 'fa-arrow-down' : 'fa-arrow-up') : 'fa-sort') . ' ms-1" aria-hidden="true"></i></a></th>';
    }

    /** The Sort menu a phone gets (cards have no headings), as escaped HTML. $columns: key => label. */
    public static function menu(array $columns, string $sort): string
    {
        $cur = ltrim($sort, '-');
        $h = '<div class="btn-group d-md-none"><button type="button" class="btn btn-sm ' . ($sort !== '' ? 'btn-secondary' : 'btn-default') . ' dropdown-toggle" data-bs-toggle="dropdown"><i class="fas fa-sort me-1"></i>'
            . e($sort !== '' ? $columns[$cur] : 'Sort') . '</button><div class="dropdown-menu dropdown-menu-end">';
        foreach ($columns as $k => $l) {
            $h .= '<a class="dropdown-item' . ($k === $cur ? ' active' : '') . '" rel="nofollow" href="' . e(self::url($k, $sort)) . '">' . e($l) . ($k === $cur ? ($sort[0] === '-' ? ' ↓' : ' ↑') : '') . '</a>';
        }
        return $h . ($sort !== '' ? '<div class="dropdown-divider"></div><a class="dropdown-item" href="' . e(self::url('', $sort)) . '">Usual order</a>' : '') . '</div></div>';
    }
}
