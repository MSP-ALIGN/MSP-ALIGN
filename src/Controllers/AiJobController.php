<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Ai\Jobs;
use Align\Audit;
use Align\Auth;
use Align\View;

/**
 * 2.59.0 AI work in the background (Ai\Jobs): the list, one job's progress, and the top bar's button.
 *
 *  GET  /ai/jobs                 my AI work (all=1: everyone's)
 *  GET  /ai/jobs/summary         the same few as JSON, for the top bar (polled while something runs)
 *  GET  /ai/jobs/{id}            one job's progress; ?open=1 marks it seen and goes to its result
 *  GET  /ai/jobs/{id}/status     its progress as JSON
 *  POST /ai/jobs/{id}            action=stop, retry, or now (in this page, when no worker runs)
 *
 * Security assumptions: techs and admins, checked first in each. Titles, progress and messages are plain text, escaped in the views and
 * set as text by the script. The result's address was made by code and is a path on this site.
 */
final class AiJobController
{
    /** The list. */
    public static function index(): void
    {
        $u = Auth::requireRole('tech');
        $all = query('all') === '1';
        View::render('ai_jobs/index', ['title' => 'Background work', 'nav' => 'todo', 'jobs' => Jobs::list($all ? null : (int) $u['id']), 'all' => $all]);
    }

    /** The top bar's numbers and newest jobs. */
    public static function summary(): void
    {
        $u = Auth::requireRole('tech');
        self::json(Jobs::summary((int) $u['id']));
    }

    /** One job. */
    public static function show(int $id): void
    {
        Auth::requireRole('tech');
        $j = self::find($id);
        if (query('open') === '1' && $j['status'] === 'done') {
            \Align\DB::run('UPDATE ai_jobs SET seen_at = COALESCE(seen_at, NOW()) WHERE id = ?', [$id]);
            flash('success', (string) $j['message']);
            redirect((string) $j['url']);
        }
        if ($j['status'] === 'failed') {
            \Align\DB::run('UPDATE ai_jobs SET seen_at = COALESCE(seen_at, NOW()) WHERE id = ?', [$id]);
        }
        View::render('ai_jobs/show', ['title' => $j['title'], 'nav' => 'todo', 'job' => $j, 'alive' => Jobs::alive()]);
    }

    /** One job's progress as JSON. */
    public static function status(int $id): void
    {
        Auth::requireRole('tech');
        $j = self::find($id);
        self::json(['status' => $j['status'], 'text' => Jobs::text($j)]);
    }

    /** Stops a job, or starts it again. */
    public static function update(int $id): void
    {
        Auth::requireRole('tech');
        $j = self::find($id);
        if (post('action') === 'stop' && Jobs::cancel($id)) {
            Audit::log('ai.job_stop', Jobs::KINDS[$j['kind']][0] . ': ' . $j['title']);
        } elseif (post('action') === 'retry') {
            if (Jobs::retry($id)) {
                Audit::log('ai.job_retry', Jobs::KINDS[$j['kind']][0] . ': ' . $j['title']);
                if (!Jobs::alive()) {
                    redirect(Jobs::here($id)); // nothing runs them here: in this page
                }
            } else {
                flash('info', 'The same work is already under way.');
            }
        } elseif (post('action') === 'now' && $j['status'] === 'queued' && !Jobs::alive()) {
            redirect(Jobs::here($id));
        }
        redirect("/ai/jobs/$id");
    }

    /** The job, or a 404 page (stops). */
    private static function find(int $id): array
    {
        Jobs::lost();
        $j = Jobs::get($id);
        if (!$j) {
            http_response_code(404);
            View::render('error', ['title' => 'Not found', 'message' => 'That work is no longer listed (finished work is kept 30 days).']);
            exit;
        }
        return $j;
    }

    /** Sends JSON (never cached). */
    private static function json(array $data): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
