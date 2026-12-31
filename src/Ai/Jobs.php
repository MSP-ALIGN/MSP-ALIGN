<?php
declare(strict_types=1);

namespace Align\Ai;

use Align\Audit;
use Align\Auth;
use Align\DB;
use Align\Settings;

/**
 * 2.59.0 AI work in the background: somebody starts it (start()), `align ai:run` (every minute from msp-align-ai.timer, and it
 * stays for a minute, so work begins within seconds) runs it in a process of its own, and the person sees how far it is from any
 * page and opens the result when it's there. Reading, checking, drafting and updating work this way; the short ones (a summary, an
 * agenda) still answer in the page.
 *
 * A job is what to do, not the material: ids and choices, checked when it was started and looked up again when it runs. One that
 * stopped half-way (a restart, an update) starts again by itself, and a review goes on at the document or step it was at. A
 * busy or unreachable provider is tried again later, TRIES times in all. Stop ends it at the next word that arrives.
 *
 * Where the timer isn't running (a server set up by hand, before its next update), start() does the work in the page, as before 2.59.0.
 *
 * Security assumptions: only controllers call start(), after checking the role, the client and every id in $params. A job runs as the
 * person who started it: their account must still be active, a tech or admin, or it's refused (Auth::actAs). Titles, progress and
 * messages are plain text: views escape them. url and back_url are same-site paths made by code. A job shows to techs and admins.
 */
final class Jobs
{
    /** What there is: kind => [label, the class whose job() does it]. */
    public const KINDS = [
        'review' => ['Compliance review', Compliance\Review::class],
        'draft' => ['Draft', Drafts\Write::class],
        'update' => ['Document update', Drafts\Write::class],
        'document' => ['Read a document', Documents\Documents::class],
        'package' => ['Audit package', \Align\Compliance\Package::class], // 2.60.0 no AI: the same worker makes it, also where AI is off
    ];

    /** Jobs worked on at the same time. */
    private const AT_ONCE = 3;

    /** Tries in all for one job (a restart, or a provider that's busy or can't be reached). */
    private const TRIES = 4;

    /** Minutes before the next try, by how many there were. */
    private const AGAIN = [1 => 1, 2 => 5, 3 => 20];

    /** Days a finished job is kept in the list. */
    private const KEEP = 30;

    // ---- Starting --------------------------------------------------------------------------------

    /**
     * Starts a job for client $client and returns the path to go to: its page, or (when nothing runs jobs here) its result, the
     * work done meanwhile. $title: what it's about ("Incident Response Plan"). $back: where to go when it fails.
     */
    public static function start(string $kind, array $client, string $title, array $params, string $back): string
    {
        self::lost();
        $u = Auth::user();
        $json = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($same = DB::value("SELECT id FROM ai_jobs WHERE client_id = ? AND kind = ? AND params = ? AND status IN ('queued','running') LIMIT 1", [(int) $client['id'], $kind, $json])) {
            return "/ai/jobs/$same"; // pressed twice
        }
        $page = !self::alive();
        $id = DB::insert('ai_jobs', ['client_id' => (int) $client['id'], 'kind' => $kind, 'title' => mb_substr($title, 0, 255), 'params' => $json,
            'back_url' => $back, 'user_id' => $u['id'] ?? null, 'user_name' => (string) ($u['name'] ?? ''), 'in_page' => (int) $page]);
        if (!$page) {
            return "/ai/jobs/$id";
        }
        return self::here($id, true);
    }

    /** Does a waiting job in this page, for a server where nothing runs them, and returns where to go. Only the first to ask gets it. $new:
     * just started here, so when it fails before anything was read, nothing of it stays (its uploads go). */
    public static function here(int $id, bool $new = false): string
    {
        DB::run("UPDATE ai_jobs SET in_page = 1 WHERE id = ? AND status = 'queued'", [$id]);
        @set_time_limit(0);
        self::run($id);
        $j = self::get($id);
        if (!in_array($j['status'], ['done', 'failed'], true)) {
            return "/ai/jobs/$id";
        }
        if ($new && $j['status'] === 'failed' && method_exists(self::KINDS[$j['kind']][1], 'dropJob')) {
            self::KINDS[$j['kind']][1]::dropJob((int) $j['client_id'], $j['params']);
        }
        DB::run('UPDATE ai_jobs SET seen_at = NOW() WHERE id = ?', [$id]);
        flash($j['status'] === 'done' ? 'success' : 'error', (string) $j['message']);
        return $j['status'] === 'done' ? (string) $j['url'] : (string) ($j['back_url'] ?? "/ai/jobs/$id");
    }

    /** Whether something runs jobs here: ai:run looked for work within the last 3 minutes. */
    public static function alive(): bool
    {
        return strtotime((string) Settings::get('ai_worker_at', '')) > time() - 180;
    }

    /**
     * Marks jobs whose process is gone (nobody holds their lock) as failed, so they can be tried again and don't keep their review
     * locked. A worker that's there puts its own back in the queue, so those are left to it. A minute's grace for one just starting.
     */
    public static function lost(): void
    {
        DB::run("UPDATE ai_jobs SET status = 'failed', message = 'It was stopped before it finished.', progress = NULL, finished_at = NOW() WHERE status = 'running' AND beat_at < NOW() - INTERVAL 1 MINUTE"
            . (self::alive() ? ' AND in_page = 1' : '') . " AND IS_FREE_LOCK(CONCAT(DATABASE(), '.align_ai_job_', id)) = 1");
    }

    // ---- Working ---------------------------------------------------------------------------------

    /**
     * `align ai:run`: looks for work for about $seconds, each job in a process of its own, and ends when none is running. Only one at a
     * time does this. $spawn(int $id): starts one and returns a proc_open handle.
     */
    public static function work(callable $spawn, int $seconds = 55): void
    {
        if ((int) DB::value('SELECT GET_LOCK(CONCAT(DATABASE(), ?), 0)', ['.align_ai_worker']) !== 1) {
            return;
        }
        // Nobody else runs jobs, so one that says it's running lost its process (a restart, an update)
        // (its own lock says so for sure: a process may outlive the one that started it)
        DB::run("UPDATE ai_jobs SET status = 'queued', run_after = NULL WHERE status = 'running' AND in_page = 0 AND IS_FREE_LOCK(CONCAT(DATABASE(), '.align_ai_job_', id)) = 1");
        DB::run("UPDATE ai_jobs SET status = 'failed', message = 'It was stopped before it finished.', finished_at = NOW() WHERE status = 'running' AND in_page = 1 AND beat_at < NOW() - INTERVAL 1 MINUTE AND IS_FREE_LOCK(CONCAT(DATABASE(), '.align_ai_job_', id)) = 1");
        DB::run("DELETE FROM ai_jobs WHERE status IN ('done','failed','cancelled') AND finished_at < NOW() - INTERVAL " . self::KEEP . ' DAY');
        $end = time() + $seconds;
        $running = [];
        $beat = 0;
        while (true) {
            foreach ($running as $id => $p) {
                if (!proc_get_status($p)['running']) {
                    proc_close($p);
                    unset($running[$id]);
                    // Its process is gone: a job still marked as running didn't get to say how it ended
                    if (DB::value("SELECT 1 FROM ai_jobs WHERE id = ? AND status = 'running'", [$id])) {
                        self::again($id, 'It stopped unexpectedly.');
                    }
                }
            }
            if ($running && \Align\System\Agent::maintenance()) { // a restore or an update: they stop now, and start again after it
                foreach ($running as $id => $p) {
                    proc_terminate($p);
                    proc_close($p);
                    DB::run("UPDATE ai_jobs SET status = 'queued', run_after = NULL, tries = GREATEST(tries, 1) - 1, progress = NULL WHERE id = ? AND status = 'running'", [$id]);
                }
                $running = [];
            }
            $stop = time() >= $end || \Align\System\Agent::maintenance();
            if ($stop && !$running) {
                break;
            }
            if ($beat < time() - 30) {
                $beat = time();
                Settings::set('ai_worker_at', date('Y-m-d H:i:s'));
            }
            // While one is running this stays, so more work is taken in all the same
            while (count($running) < self::AT_ONCE && !\Align\System\Agent::maintenance() && ($id = (int) DB::value("SELECT id FROM ai_jobs WHERE status = 'queued' AND in_page = 0 AND (run_after IS NULL OR run_after <= NOW()) ORDER BY id LIMIT 1"))) {
                DB::run("UPDATE ai_jobs SET status = 'running', beat_at = NOW() WHERE id = ?", [$id]);
                $p = $spawn($id);
                if (!is_resource($p)) {
                    self::again($id, 'It couldn\'t be started.');
                    break;
                }
                $running[$id] = $p;
            }
            sleep($running ? 1 : 2);
        }
        DB::value('SELECT RELEASE_LOCK(CONCAT(DATABASE(), ?))', ['.align_ai_worker']);
    }

    /** Does job $id now, as the person who started it, and records how it ended. One process at a time: a second one leaves it alone. */
    public static function run(int $id): void
    {
        $lock = '.align_ai_job_' . $id;
        if ((int) DB::value('SELECT GET_LOCK(CONCAT(DATABASE(), ?), 0)', [$lock]) !== 1) {
            return;
        }
        try {
            self::doIt($id);
        } finally {
            DB::value('SELECT RELEASE_LOCK(CONCAT(DATABASE(), ?))', [$lock]);
        }
    }

    /** See run(), which holds the job's lock. */
    private static function doIt(int $id): void
    {
        $j = self::get($id);
        if (!$j || !in_array($j['status'], ['queued', 'running'], true)) {
            return;
        }
        DB::run("UPDATE ai_jobs SET status = 'running', started_at = COALESCE(started_at, NOW()), beat_at = NOW(), tries = tries + 1 WHERE id = ?", [$id]);
        $last = 0;
        $stage = '';
        $say = function (string $text) use ($id, &$stage): void {
            $stage = $text;
            DB::run('UPDATE ai_jobs SET progress = ?, beat_at = NOW() WHERE id = ?', [mb_substr($text, 0, 190), $id]);
        };
        Ai::watch(function (int $chars) use ($id, &$last, &$stage): bool {
            if ($last === time()) {
                return true;
            }
            $last = time();
            DB::run('UPDATE ai_jobs SET beat_at = NOW(), progress = ? WHERE id = ?', [mb_substr($stage . ($chars > 600 ? ' (' . number_format(intdiv($chars, 6)) . ' words so far)' : ''), 0, 190), $id]);
            return !DB::value('SELECT cancel FROM ai_jobs WHERE id = ?', [$id]);
        });
        [$label, $class] = self::KINDS[$j['kind']] ?? ['', null];
        try {
            if (PHP_SAPI === 'cli' && !Auth::actAs((int) $j['user_id'])) {
                throw new AiException('The account of the person who started it can no longer do this.');
            }
            $client = DB::one('SELECT * FROM clients WHERE id = ?', [(int) $j['client_id']]);
            if (!$class || !$client) {
                throw new AiException('The client was deleted.');
            }
            if ($j['cancel']) {
                throw new AiException('Stopped.', stopped: true);
            }
            $r = $class::job($client, $j['params'] + ['kind' => $j['kind'], 'in_page' => (bool) $j['in_page'], 'job_id' => $id], $say);
            DB::run("UPDATE ai_jobs SET status = 'done', message = ?, url = ?, progress = NULL, finished_at = NOW() WHERE id = ?", [$r['message'], $r['url'], $id]);
        } catch (\Throwable $e) {
            $known = $e instanceof AiException || $e instanceof \InvalidArgumentException;
            if (!$known) {
                error_log('[msp-align] AI job ' . $id . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
            }
            $msg = $known ? $e->getMessage() : $label . ' failed: ' . safe_error($e);
            if ($e instanceof AiException && $e->stopped) {
                DB::run("UPDATE ai_jobs SET status = 'cancelled', message = 'Stopped. Nothing was changed.', progress = NULL, finished_at = NOW(), seen_at = NOW() WHERE id = ?", [$id]);
            } elseif ($e instanceof AiException && $e->retry && !$j['in_page']) {
                self::again($id, $msg);
            } else {
                self::failed($id, $msg);
            }
        } finally {
            Ai::watch(null);
        }
    }

    /** Puts a job back for another try later, or marks it failed when it had TRIES. */
    private static function again(int $id, string $why): void
    {
        $n = (int) DB::value('SELECT tries FROM ai_jobs WHERE id = ?', [$id]);
        if ($n >= self::TRIES || DB::value('SELECT cancel FROM ai_jobs WHERE id = ?', [$id])) {
            self::failed($id, $why);
            return;
        }
        $min = self::AGAIN[max(1, $n)] ?? 20;
        DB::run("UPDATE ai_jobs SET status = 'queued', run_after = ?, progress = ?, message = ? WHERE id = ?", [date('Y-m-d H:i:s', time() + $min * 60), "Trying again in $min " . ($min === 1 ? 'minute' : 'minutes'), $why, $id]);
    }

    /** Marks a job failed, with the reason. What was chosen, uploaded and read stays, for Try again. */
    private static function failed(int $id, string $why): void
    {
        DB::run("UPDATE ai_jobs SET status = 'failed', message = ?, progress = NULL, finished_at = NOW() WHERE id = ?", [mb_substr($why, 0, 2000), $id]);
        $j = self::get($id);
        Audit::log('ai.job_failed', self::KINDS[$j['kind']][0] . ': ' . $j['title'] . ' (' . mb_substr($why, 0, 200) . ')', $j['user_id'] !== null ? (int) $j['user_id'] : null);
    }

    // ---- Looking and changing ----------------------------------------------------------------------

    /** A job with its params decoded and its client's name, or null. */
    public static function get(int $id): ?array
    {
        $j = DB::one('SELECT j.*, c.name AS client_name FROM ai_jobs j LEFT JOIN clients c ON c.id = j.client_id WHERE j.id = ?', [$id]);
        if ($j) {
            $j['params'] = json_decode((string) $j['params'], true) ?: [];
        }
        return $j;
    }

    /** The jobs of user $userId (null: everyone's), newest first. */
    public static function list(?int $userId, int $limit = 100): array
    {
        return DB::all('SELECT j.*, c.name AS client_name FROM ai_jobs j LEFT JOIN clients c ON c.id = j.client_id' . ($userId !== null ? ' WHERE j.user_id = ?' : '') . ' ORDER BY j.id DESC LIMIT ' . max(1, min(500, $limit)), $userId !== null ? [$userId] : []);
    }

    /** What the top bar needs about user $userId: how many run, how many finished that they haven't opened, and the newest few. */
    public static function summary(int $userId): array
    {
        $rows = self::list($userId, 6);
        $n = DB::one("SELECT SUM(status IN ('queued','running')) AS busy, SUM(status IN ('done','failed') AND seen_at IS NULL) AS fresh FROM ai_jobs WHERE user_id = ?", [$userId]);
        return ['busy' => (int) ($n['busy'] ?? 0), 'fresh' => (int) ($n['fresh'] ?? 0), 'jobs' => array_map(fn($j) => ['id' => (int) $j['id'], 'title' => $j['title'], 'client' => $j['client_name'], 'kind' => self::KINDS[$j['kind']][0] ?? '',
            'status' => $j['status'], 'text' => self::text($j), 'new' => in_array($j['status'], ['done', 'failed'], true) && $j['seen_at'] === null], $rows)];
    }

    /** Where a job stands, in a few words. */
    public static function text(array $j): string
    {
        return match ($j['status']) {
            'queued' => $j['progress'] ?? (self::alive() || strtotime((string) $j['created_at']) > time() - 60 ? 'Starting…' : 'Waiting: nothing runs AI work here now'), 'running' => $j['progress'] ?? 'Working…', 'done' => 'Done', 'cancelled' => 'Stopped', default => 'Failed',
        };
    }

    /** Asks a job to stop. False when it had already ended. */
    public static function cancel(int $id): bool
    {
        if (DB::run("UPDATE ai_jobs SET status = 'cancelled', cancel = 1, message = 'Stopped. Nothing was changed.', progress = NULL, finished_at = NOW(), seen_at = NOW() WHERE id = ? AND status = 'queued'", [$id])->rowCount()) {
            return true;
        }
        return DB::run("UPDATE ai_jobs SET cancel = 1, progress = 'Stopping…' WHERE id = ? AND status = 'running'", [$id])->rowCount() > 0;
    }

    /** Starts a failed or stopped job again, now as the person who asks. False when it isn't one, or the same work is under way already. */
    public static function retry(int $id): bool
    {
        $u = Auth::user();
        if (DB::value("SELECT 1 FROM ai_jobs a JOIN ai_jobs b ON b.client_id = a.client_id AND b.kind = a.kind AND b.params = a.params AND b.id <> a.id AND b.status IN ('queued','running') WHERE a.id = ?", [$id])) {
            return false;
        }
        return DB::run("UPDATE ai_jobs SET user_id = ?, user_name = ?, status = 'queued', tries = 0, cancel = 0, in_page = 0, run_after = NULL, progress = NULL, message = NULL, finished_at = NULL, seen_at = NULL, created_at = NOW() WHERE id = ? AND status IN ('failed','cancelled')", [$u['id'] ?? null, (string) ($u['name'] ?? ''), $id])->rowCount() > 0;
    }

    /** Marks finished jobs whose result is at $url as seen: somebody who can work with it opened it (a viewer doesn't count). */
    public static function seen(string $url): void
    {
        if (!Auth::can('tech')) {
            return;
        }
        DB::run("UPDATE ai_jobs SET seen_at = NOW() WHERE (url = ? OR url LIKE ?) AND status = 'done' AND seen_at IS NULL", [$url, $url . '/compare?%']);
    }

    /** The job working on this for the client now ($params: what its params hold), or null. */
    public static function busy(int $clientId, string $kind, string $param, int $value): ?array
    {
        self::lost();
        foreach (DB::all("SELECT * FROM ai_jobs WHERE client_id = ? AND kind = ? AND status IN ('queued','running') ORDER BY id DESC", [$clientId, $kind]) as $j) {
            if ((int) ((json_decode((string) $j['params'], true) ?: [])[$param] ?? 0) === $value) {
                return $j;
            }
        }
        return null;
    }

    /** What waits for somebody to look at it, for To do: finished drafts and updates nobody opened, and what AI read that nobody applied. */
    public static function waiting(): array
    {
        $ok = 'c.is_archived = 0';
        return [
            ...DB::all("SELECT 'draft' AS what, j.id, j.title, j.url, j.client_id, c.name AS client_name, j.user_id FROM ai_jobs j JOIN clients c ON c.id = j.client_id WHERE j.status = 'done' AND j.seen_at IS NULL AND j.kind IN ('draft','update') AND $ok"),
            ...DB::all("SELECT 'review' AS what, r.id, '' AS title, CONCAT('/clients/', r.client_id, '/ai-reviews/', r.id) AS url, r.client_id, c.name AS client_name, r.created_by AS user_id FROM ai_reviews r JOIN clients c ON c.id = r.client_id
                WHERE r.status = 'review' AND r.step >= CEIL(JSON_LENGTH(r.`groups`) / " . Compliance\Review::BATCH . ") AND $ok"),
            ...DB::all("SELECT 'document' AS what, d.id, '' AS title, CONCAT('/clients/', d.client_id, '/ai-documents/', d.id) AS url, d.client_id, c.name AS client_name, d.created_by AS user_id FROM ai_documents d JOIN clients c ON c.id = d.client_id WHERE d.status = 'review' AND $ok"),
        ];
    }
}
