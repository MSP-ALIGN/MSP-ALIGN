<?php
declare(strict_types=1);

namespace Align\Lists;

use Align\DB;
use Align\Lifecycle\DeviceFilters;

/**
 * 2.54.0 Saved views of a list: its filters, search, sort and extra columns under a name, private to the person who saved
 * them. One per list can be their default, used when the list is opened with nothing chosen. ?view=ID names the one being
 * looked at (it stays in the address while filters change, so it can be updated); ?view=0 means none.
 *
 * Security assumptions: callers pass the signed-in person's id, and every query names it, so nobody reaches another's
 * views. A view's query is kept as name=value pairs of the list's own filters only (KEYS), each cut to size; the list
 * checks them again as it does any address. Names are plain text: escape them.
 */
final class Views
{
    /** The lists: key => the query fields a view keeps. "client-devices" is one client's list: the view works for any client. */
    private const KEYS = [
        'devices' => ['client', 'filter', 'class', 'q', 'sort'],
        'client-devices' => ['filter', 'class', 'q', 'sort'],
        'projects' => ['status', 'client', 'category', 'year', 'ticket', 'q', 'sort'],
    ];

    /** Most views a person keeps of one list. */
    public const MAX = 30;

    /** Whether $list is a list that has views. */
    public static function has(string $list): bool
    {
        return isset(self::KEYS[$list]);
    }

    /** The person's views of a list, by name. */
    public static function all(int $userId, string $list): array
    {
        return DB::all('SELECT id, name, query, cols, is_default FROM list_views WHERE user_id = ? AND list = ? ORDER BY name', [$userId, $list]);
    }

    /** $in's fields that a view of $list keeps, as a query string in a fixed order (so two can be compared). */
    public static function query(string $list, array $in): string
    {
        $keys = [...(self::KEYS[$list] ?? []), ...($list === 'projects' ? [] : array_keys(DeviceFilters::KEYS))];
        $out = [];
        foreach ($keys as $k) {
            $v = is_scalar($in[$k] ?? null) ? mb_substr(trim((string) $in[$k]), 0, 190) : '';
            if ($v !== '') {
                $out[$k] = $v;
            }
        }
        return http_build_query($out);
    }

    /**
     * What a list page needs: the person's views, the one being looked at (or null), and 'keep', the ?view= its links carry.
     * A list opened with no query at all goes to the default view first (a redirect; doesn't return).
     */
    public static function page(int $userId, string $list, string $path): array
    {
        $all = self::all($userId, $list);
        $default = array_values(array_filter($all, fn($v) => (int) $v['is_default'] === 1))[0] ?? null;
        if (!$_GET && $default) {
            redirect($path . '?' . ($default['query'] !== '' ? $default['query'] . '&' : '') . 'view=' . (int) $default['id']);
        }
        $current = array_values(array_filter($all, fn($v) => (string) $v['id'] === query('view')))[0] ?? null;
        return ['list' => $list, 'path' => $path, 'all' => $all, 'current' => $current, 'query' => self::query($list, $_GET), 'keep' => $current ? (string) $current['id'] : ($default ? '0' : '')];
    }

    /** The link that opens a view. */
    public static function link(array $v, string $path): string
    {
        return $path . '?' . ($v['query'] !== '' ? $v['query'] . '&' : '') . 'view=' . (int) $v['id'];
    }

    /** The extra columns ticked, as stored: "serial,cost" ('' for none, null when the page didn't say). */
    private static function cols(?string $cols): ?string
    {
        return $cols === null ? null : implode(',', array_slice(array_unique(array_filter(explode(',', $cols), fn($c) => preg_match('/^[a-z]{1,20}$/D', $c))), 0, 8));
    }

    /** Saves a new view. Returns [id or null, error or null]. */
    public static function create(int $userId, string $list, string $name, string $query, ?string $cols, bool $default): array
    {
        [$name, $error] = self::name($userId, $list, $name);
        if ($error !== null) {
            return [null, $error];
        }
        if ((int) DB::value('SELECT COUNT(*) FROM list_views WHERE user_id = ? AND list = ?', [$userId, $list]) >= self::MAX) {
            return [null, 'You have ' . self::MAX . ' views of this list. Delete one first.'];
        }
        $id = DB::insert('list_views', ['user_id' => $userId, 'list' => $list, 'name' => $name, 'query' => self::parsed($list, $query), 'cols' => self::cols($cols)]);
        if ($default) {
            self::setDefault($userId, $list, $id);
        }
        return [$id, null];
    }

    /** Renames a view and sets or clears it as the default. Returns an error, or null. */
    public static function rename(int $userId, array $v, string $name, bool $default): ?string
    {
        [$name, $error] = self::name($userId, $v['list'], $name, (int) $v['id']);
        if ($error !== null) {
            return $error;
        }
        DB::run('UPDATE list_views SET name = ? WHERE id = ? AND user_id = ?', [$name, (int) $v['id'], $userId]);
        if ($default !== ((int) $v['is_default'] === 1)) {
            self::setDefault($userId, $v['list'], $default ? (int) $v['id'] : null);
        }
        return null;
    }

    /** Puts the filters, sort and columns looked at now into a view. */
    public static function update(int $userId, array $v, string $query, ?string $cols): void
    {
        DB::run('UPDATE list_views SET query = ?, cols = COALESCE(?, cols) WHERE id = ? AND user_id = ?', [self::parsed($v['list'], $query), self::cols($cols), (int) $v['id'], $userId]);
    }

    /** One of the person's own views, or null. */
    public static function get(int $userId, int $id): ?array
    {
        return DB::one('SELECT * FROM list_views WHERE id = ? AND user_id = ?', [$id, $userId]);
    }

    /** Deletes one of the person's own views. */
    public static function delete(int $userId, int $id): void
    {
        DB::run('DELETE FROM list_views WHERE id = ? AND user_id = ?', [$id, $userId]);
    }

    /** A posted query string, with only what a view of $list keeps. */
    private static function parsed(string $list, string $query): string
    {
        parse_str(mb_substr($query, 0, 4000), $in);
        return self::query($list, $in);
    }

    /** A view's name, checked: [name, error or null]. Each of a person's views of a list has its own. */
    private static function name(int $userId, string $list, string $name, int $exceptId = 0): array
    {
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, 80);
        if ($name === '') {
            return ['', 'Give the view a name.'];
        }
        return [$name, DB::value('SELECT 1 FROM list_views WHERE user_id = ? AND list = ? AND name = ? AND id <> ?', [$userId, $list, $name, $exceptId]) ? "You already have a view called \"$name\"." : null];
    }

    /** Makes one view the list's default, or (null) none. */
    private static function setDefault(int $userId, string $list, ?int $id): void
    {
        DB::run('UPDATE list_views SET is_default = (id <=> ?) WHERE user_id = ? AND list = ?', [$id, $userId, $list]);
    }
}
