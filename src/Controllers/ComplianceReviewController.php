<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\Compliance\Checklist;
use Align\Compliance\Drift;
use Align\Compliance\Package;
use Align\Compliance\Reviews;
use Align\DB;
use Align\Docs\Overview;
use Align\View;

/**
 * 2.60.0 Yearly reviews and audit packages of a client's framework.
 *
 *  GET  /clients/{id}/compliance/{fw}/reviews    start one, finish the open one, and the finished ones
 *  POST /clients/{id}/compliance/{fw}/reviews    action=start, stop or finish
 *  GET  /clients/{id}/compliance-reviews/{rid}   a finished one; ?with= another one's id, or now, to compare
 *  POST /clients/{id}/compliance-reviews/{rid}   shared=1 or 0: whether the client sees it in the portal
 *  GET  /clients/{id}/compliance/{fw}/package    what's missing, and the packages ready to download
 *  POST /clients/{id}/compliance/{fw}/package    makes one
 *  GET  /clients/{id}/compliance-packages/{pid}  downloads one
 *
 * Security: reading reviews needs any staff role; changing them and everything about packages a tech or admin. The client is loaded
 * first (404), the framework must be assigned to it, and reviews and packages are read with the client's id. The router checks CSRF.
 */
final class ComplianceReviewController
{
    /** [client, framework with its assignment's dates]; back to the client's compliance page when it isn't assigned. */
    private static function load(int $id, int $fw): array
    {
        $client = ClientController::load($id);
        $f = DB::one('SELECT f.*, cf.last_reviewed, cf.next_review FROM client_frameworks cf JOIN compliance_frameworks f ON f.id = cf.framework_id WHERE cf.client_id = ? AND cf.framework_id = ?', [$id, $fw]);
        if (!$f) {
            flash('error', 'That framework isn\'t assigned to this client.');
            redirect("/clients/$id/compliance");
        }
        return [$client, $f];
    }

    /** A real Y-m-d date, or null. */
    private static function date(string $v): ?string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) && (int) $m[1] >= 2000 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : null;
    }

    /** The reviews page of a framework. */
    public static function index(int $id, int $fw): void
    {
        Auth::require();
        [$client, $f] = self::load($id, $fw);
        Audit::access('compliance', "{$client['name']} / {$f['name']}: reviews");
        $open = Reviews::open($id, $fw);
        View::render('compliance/reviews', ['title' => $client['name'] . ' · ' . $f['name'] . ' reviews', 'nav' => 'clients', 'client' => $client, 'clientNav' => 'compliance', 'fw' => $f, 'open' => $open,
            'rows' => $open ? Checklist::rows($id, $f, null, false) : [], 'finished' => Reviews::finished($id, $fw), 'people' => Overview::owners(), 'canEdit' => Auth::can('tech')]);
    }

    /** Starts, stops or finishes a review. */
    public static function update(int $id, int $fw): void
    {
        Auth::requireRole('tech');
        [$client, $f] = self::load($id, $fw);
        $back = "/clients/$id/compliance/$fw/reviews";
        $open = Reviews::open($id, $fw);
        if (post('action') === 'start') {
            if ($open) {
                flash('info', $open['name'] . ' is already under way.');
                redirect($back);
            }
            Reviews::start($id, $f, post('name') ?: Reviews::suggest($id, $fw, $f['next_review']), self::date(post('due_date')), (int) post('lead_id'));
            Audit::log('compliance.review_start', "{$client['name']} / {$f['name']}: " . (post('name') ?: Reviews::suggest($id, $fw, $f['next_review'])));
            flash('success', 'Started. Your answers are as they were: confirm each control or change it.');
            redirect("/clients/$id/compliance/$fw?filter=" . (array_filter(Checklist::rows($id, $f, null, false), fn($c) => in_array('look', $c['is'], true)) ? 'look' : 'review'));
        }
        if (!$open || (int) post('review_id') !== (int) $open['id']) {
            flash('error', 'That review isn\'t open any more.');
            redirect($back);
        }
        if (post('action') === 'stop' && Reviews::stop($id, (int) $open['id'])) {
            Audit::log('compliance.review_stop', "{$client['name']} / {$f['name']}: {$open['name']}");
            flash('success', $open['name'] . ' is stopped. The answers stay as they are.');
            redirect($back);
        }
        if (post('action') === 'finish') {
            $next = self::date(post('next_review'));
            if ($next === null && post('next_review') !== '') {
                flash('error', 'The next review date isn\'t a date.');
                redirect($back);
            }
            // Set by somebody else, or the API, since the page opened: kept, unless it's so near that it's this review's own deadline
            $moved = isset($_POST['next_review_was']) && post('next_review_was') !== (string) $f['next_review'] && (string) $f['next_review'] > date('Y-m-d', strtotime('+' . Reviews::SOON_DAYS . ' days'));
            $why = Reviews::finish($id, (int) $open['id'], post('note'), $moved ? $f['next_review'] : $next, post('anyway') === '1');
            if ($why !== null) {
                flash('error', $why);
                redirect($back);
            }
            Audit::log('compliance.review_finish', "{$client['name']} / {$f['name']}: {$open['name']}");
            flash('success', $open['name'] . ' is finished. A copy of every answer is kept.' . ($moved ? ' The next review date was changed meanwhile, so that one stays: ' . fmt_date($f['next_review']) . '.' : ''));
            redirect("/clients/$id/compliance-reviews/" . (int) $open['id']);
        }
        redirect($back);
    }

    /** A finished review, alone or compared with another one or with today. */
    public static function show(int $id, int $rid): void
    {
        Auth::require();
        $client = ClientController::load($id);
        $r = Reviews::load($id, $rid);
        if (!$r) {
            http_response_code(404);
            View::render('error', ['title' => 'Not found', 'message' => 'That review isn\'t this client\'s, or isn\'t finished.']);
            return;
        }
        Audit::access('compliance', "{$client['name']} / {$r['framework']}: {$r['name']}");
        $fid = (int) $r['framework_id'];
        $f = $fid ? DB::one('SELECT f.* FROM client_frameworks cf JOIN compliance_frameworks f ON f.id = cf.framework_id WHERE cf.client_id = ? AND f.id = ?', [$id, $fid]) : null;
        $others = array_values(array_filter($fid ? Reviews::finished($id, $fid) : [], fn($x) => (int) $x['id'] !== $rid));
        $with = query('with');
        $cmp = null;
        if ($with === 'now' && $f) {
            $cmp = ['a' => $r['name'], 'b' => 'Now', 'then' => $r['copy']['score'], 'now' => ($now = Reviews::copy($id, $f, [], false))['score'], 'd' => Reviews::compare($r['copy'], $now)];
        } elseif ((int) $with && in_array((int) $with, array_map(intval(...), array_column($others, 'id')), true)) {
            $o = Reviews::load($id, (int) $with);
            [$a, $b] = [$o['finished_at'], (int) $o['id']] < [$r['finished_at'], $rid] ? [$o, $r] : [$r, $o]; // the earlier one first
            $cmp = ['a' => $a['name'], 'b' => $b['name'], 'then' => $a['copy']['score'], 'now' => $b['copy']['score'], 'd' => Reviews::compare($a['copy'], $b['copy'])];
        }
        View::render('compliance/review', ['title' => $client['name'] . ' · ' . $r['name'], 'nav' => 'clients', 'client' => $client, 'clientNav' => 'compliance', 'r' => $r, 'fw' => $f, 'others' => $others, 'with' => $with, 'cmp' => $cmp, 'canEdit' => Auth::can('tech')]);
    }

    /** Shows a finished review in the client's portal, or not any more. */
    public static function share(int $id, int $rid): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $on = post('shared') === '1';
        if (Reviews::share($id, $rid, $on)) {
            Audit::log('compliance.review_share', "{$client['name']}: review #$rid " . ($on ? 'shown in the portal' : 'no longer in the portal'));
            flash('success', $on ? 'The client sees this review in the portal: the statuses and score, without notes or proof.' : 'The client no longer sees this review.');
        }
        redirect("/clients/$id/compliance-reviews/$rid");
    }

    /** What an audit package would miss, and those ready to download. */
    public static function package(int $id, int $fw): void
    {
        Auth::requireRole('tech');
        [$client, $f] = self::load($id, $fw);
        $r = (int) query('review') ? Reviews::load($id, (int) query('review')) : null;
        $r = $r && (int) $r['framework_id'] === $fw ? $r : null;
        View::render('compliance/package', ['title' => $client['name'] . ' · Audit package', 'nav' => 'clients', 'client' => $client, 'clientNav' => 'compliance', 'fw' => $f, 'review' => $r, 'finished' => Reviews::finished($id, $fw),
            'missing' => Package::missing($r ? $r['copy'] : Reviews::copy($id, $f)), 'ready' => Package::ready($id, $fw)]);
    }

    /** Makes an audit package in the background. */
    public static function make(int $id, int $fw): void
    {
        Auth::requireRole('tech');
        [$client, $f] = self::load($id, $fw);
        $rid = (int) post('review_id');
        if ($rid && !DB::value("SELECT 1 FROM compliance_reviews WHERE id = ? AND client_id = ? AND framework_id = ? AND status = 'finished'", [$rid, $id, $fw])) {
            flash('error', 'Choose one of this framework\'s finished reviews.');
            redirect("/clients/$id/compliance/$fw/package");
        }
        redirect(Package::request($client, $f, $rid ?: null, post('notes') === '1'));
    }

    /** Downloads a package (audited, and counted). */
    public static function download(int $id, int $pid): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $p = Package::file($id, $pid);
        if (!$p) {
            http_response_code(404);
            View::render('error', ['title' => 'Not found', 'message' => 'That package is gone: packages are deleted after ' . Package::KEEP_DAYS . ' days. Make a new one.']);
            return;
        }
        Audit::log('compliance.package_download', "{$client['name']} / {$p['framework']}: audit package #$pid" . ($p['notes'] ? ' (with internal notes)' : ''));
        DB::run('UPDATE compliance_packages SET downloads = downloads + 1 WHERE id = ?', [$pid]);
        session_write_close();
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/zip');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Disposition: attachment; ' . content_filename(Package::name($client['name'] . ' - ' . $p['framework'] . ' audit ' . substr((string) $p['ready_at'], 0, 10), 'zip')));
        header('Content-Length: ' . $p['file_size']);
        readfile($p['path']);
        exit;
    }
}
