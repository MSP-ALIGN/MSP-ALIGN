<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Ai\Ai;
use Align\Ai\AiException;
use Align\Ai\Jobs;
use Align\Ai\Compliance\Apply;
use Align\Ai\Compliance\Facts;
use Align\Ai\Compliance\Matching;
use Align\Ai\Compliance\Review;
use Align\Audit;
use Align\Auth;
use Align\DB;
use Align\View;

/**
 * 2.30.0 AI compliance review, from a client's Compliance page or one of its documents: pick the client's documents
 * (and upload more if you like) and the frameworks to check, let AI read them into facts and match the facts with
 * the controls step by step, then review the suggested answers and apply the ones you tick (Ai\Compliance). Techs
 * and admins.
 *
 * Security assumptions: every handler checks the role first (Auth::requireRole('tech')); POSTs are CSRF-checked by
 * the router (the step's JavaScript posts the page's token). The client comes from the URL and must exist
 * (ClientController::load); a review is only ever found with that client's id. Starting and stepping need AI usable
 * for this feature (Ai::usable; Ai::ask checks again); viewing, applying and discarding work without it (nothing is
 * sent). What AI found is escaped where it's shown, and only rows Review::rows offers now can be applied.
 */
final class AiReviewController
{
    /** The start form (documents, uploads, frameworks, an estimate) and the client's reviews still waiting. Techs and admins. */
    public static function index(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        View::render('ai_reviews/index', [
            'title' => $client['name'] . ' · Review documents with AI', 'nav' => 'clients', 'client' => $client, 'clientNav' => 'compliance',
            'usable' => Ai::usable('compliance'), 'perDoc' => Ai::estimate(6000, Facts::MAX_OUTPUT, 0, 'low'), 'perStep' => Ai::estimate(3000, Matching::MAX_OUTPUT), 'why' => self::why(), 'docs' => Review::documents($id), 'frameworks' => Review::frameworks($id),
            'preselect' => (int) query('doc'), 'only' => (int) query('framework'), 'remaining' => Ai::remaining(), 'waiting' => Review::waiting($id), 'past' => Review::past($id),
        ]);
    }

    /** Reads the picked documents and uploads with AI (the facts) and opens the review, which then matches them step by step. Techs and admins; audited. */
    public static function start(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $back = "/clients/$id/ai-reviews";
        if (!Ai::usable('compliance')) {
            flash('error', self::why() ?? 'AI isn\'t available.');
            redirect($back);
        }
        Review::cleanup();
        try {
            $rid = Review::create($client, array_values((array) ($_POST['docs'] ?? [])), array_values((array) ($_POST['frameworks'] ?? [])), $_FILES['files'] ?? []);
        } catch (\InvalidArgumentException $e) {
            flash('error', $e->getMessage());
            redirect($back);
        } catch (\RuntimeException $e) {
            // 2.30.0 e.g. a database error (PDOException): Review::create deleted the uploads; people see safe_error's sentence
            flash('error', 'Starting the review failed: ' . safe_error($e) . '.');
            redirect($back);
        }
        Audit::log('ai.compliance_read', "{$client['name']}: review #$rid");
        redirect(self::run($client, $rid));
    }

    /** 2.59.0 Has review $rid worked on in the background; returns where to go. */
    private static function run(array $client, int $rid): string
    {
        $names = Review::load($rid, (int) $client['id'])['docs']['names'] ?? [];
        return Jobs::start('review', $client, mb_strimwidth(implode(', ', $names) ?: 'Documents', 0, 200, '…'), ['review_id' => $rid], "/clients/{$client['id']}/ai-reviews");
    }

    /**
     * One review: the matching progress while batches remain, then the suggested answers, gaps and stale documents,
     * and (2.30.0) drafting: the templates its gaps suggest and the documents it read. Techs and admins.
     */
    public static function show(int $id, int $rid): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $r = Review::load($rid, $id);
        if (!$r) {
            redirect("/clients/$id/ai-reviews");
        }
        if ($job = Jobs::busy($id, 'review', 'review_id', $rid)) { // 2.59.0 still being worked on
            redirect('/ai/jobs/' . (int) $job['id']);
        }
        Audit::access('ai_review', "{$client['name']}: review #$rid");
        Jobs::seen("/clients/$id/ai-reviews/$rid");
        $ready = $r['status'] === 'review' && Review::finished($r);
        // 2.30.0 drafting from this review's facts: once it's matched (or applied), with AI usable for drafts
        $drafts = ($ready || $r['status'] === 'applied') && $r['facts'] && Ai::usable('drafts');
        $done = $r['status'] === 'applied';
        $gaps = $ready || $drafts || $done ? Review::gaps($r) : [];
        $rows = $ready || $done ? Review::rows($r) : [];
        // 2.59.0 what each gap, Not met or Partial can be fixed with: the policy that covers it, a project, a task
        $need = [...array_column(array_filter($rows, fn($x) => in_array($done ? $x['current'] : $x['status'], ['not_met', 'partial'], true)), 'control_id'), ...array_map(fn($c) => (int) $c['id'], array_merge(...array_values($gaps) ?: [[]]))];
        $fix = \Align\Ai\Drafts\Templates::covering($id, $need) + array_fill_keys($need, null);
        $projects = [];
        foreach ($r['frameworks'] as $f) {
            $projects += \Align\Compliance\Fixes::forClient($id, (int) $f['id']);
        }
        View::render('ai_reviews/show', [
            'title' => $client['name'] . ' · AI compliance review', 'nav' => 'clients', 'client' => $client, 'clientNav' => 'compliance',
            'review' => $r, 'total' => Review::total($r), 'ready' => $ready,
            'rows' => $rows, 'gaps' => $ready || $r['status'] === 'applied' ? $gaps : [], 'fix' => $fix, 'projects' => $projects, 'stale' => $ready ? Review::stale($r) : [],
            'drafts' => $drafts, 'suggest' => $drafts ? \Align\Ai\Drafts\Templates::suggest($r, $gaps) : [], 'templates' => $drafts ? \Align\Ai\Drafts\Templates::all() : [],
            'assigned' => array_flip(array_map('intval', array_column(\Align\DB::all('SELECT framework_id FROM client_frameworks WHERE client_id = ?', [$id]), 'framework_id'))),
        ]);
    }

    /**
     * Matches the next batch (one AI request) and answers JSON {ok, done, step, total, message}. The review page
     * calls it until done. Techs and admins. A failure leaves the review as it was (message for people; 2.30.0: any
     * error answers JSON, an internal one only as safe_error's sentence, never a database or PHP message).
     */
    public static function step(int $id, int $rid): void
    {
        Auth::requireRole('tech');
        ClientController::load($id);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $r = Review::load($rid, $id);
        if (!$r || $r['status'] !== 'review') {
            echo json_encode(['ok' => false, 'done' => false, 'message' => 'That review was already applied or discarded.']);
            return;
        }
        @set_time_limit(300);
        try {
            $s = Matching::step($r);
            echo json_encode(['ok' => true, 'message' => null] + $s);
        } catch (\Throwable $e) {
            // 2.30.0 any failure answers JSON; a database or PHP error only as safe_error's sentence (the details go to the log)
            $msg = $e instanceof AiException || $e instanceof \InvalidArgumentException || $e instanceof \JsonException ? $e->getMessage() : safe_error($e);
            echo json_encode(['ok' => false, 'done' => false, 'step' => (int) $r['step'], 'total' => Review::total($r), 'message' => $msg]);
        }
    }

    /** Applies the ticked rows, or discards the review (post action). Techs and admins; audited. */
    public static function update(int $id, int $rid): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $r = Review::load($rid, $id);
        $back = "/clients/$id/compliance";
        if (!$r) {
            redirect($back);
        }
        if (post('action') === 'undo') { // 2.59.0
            [$n, $left, $failed] = Apply::undo($r);
            $more = $failed ? " $failed couldn't be put back. Try again." : '';
            flash($failed ? 'error' : ($n ? 'success' : 'info'), $n ? "$n " . ($n === 1 ? 'answer is' : 'answers are') . ' back to what ' . ($n === 1 ? 'it was' : 'they were') . '.' . ($left ? " $left changed since, so left alone." : '') . $more : 'Nothing was undone.' . ($failed ? $more : ($left ? ' Every answer changed since.' : ' This review was undone before, or saved nothing.')));
            redirect("/clients/$id/ai-reviews/$rid");
        }
        if (post('action') === 'continue' && $r['status'] === 'reading') { // 2.59.0 it stopped before the documents were read
            redirect(self::run($client, $rid));
        }
        if (post('action') === 'discard') {
            if (Review::discard($r)) {
                Audit::log('ai.compliance_discard', "{$client['name']}: review #$rid");
                flash('success', 'Discarded. Nothing was changed, and any uploaded files were deleted.');
            } else {
                flash('error', 'That review was already applied or discarded.');
            }
            redirect($back);
        }
        if ($r['status'] === 'review' && !Review::finished($r)) {
            flash('error', 'AI hasn\'t finished checking the controls yet.');
            redirect("/clients/$id/ai-reviews/$rid");
        }
        $out = Apply::run($r, array_values((array) ($_POST['rows'] ?? [])), post('keep') === '1', is_array($_POST['status'] ?? null) ? $_POST['status'] : []);
        if ($out === null) {
            flash('error', 'That review was already applied or discarded.');
            redirect($back);
        }
        flash('success', implode(' ', $out));
        redirect("/clients/$id/ai-reviews/$rid"); // 2.59.0 stays here: what's next is on this page
    }

    /** Why AI can't review documents now, for people, or null when it can. */
    private static function why(): ?string
    {
        return Ai::whyOff() ?? (!Ai::featureOn('compliance') ? 'Reviewing compliance documents is turned off. An admin can turn it on under Integrations → AI.' : null);
    }

    /**
     * 2.59.0 From a finding to a fix (post control, what=roadmap or task): adds a proposed project linked to the control, or a To do action
     * item. JSON {ok, message}, because the page's ticks aren't saved yet. Techs and admins; audited. The control must be in one
     * of the review's frameworks.
     */
    public static function fix(int $id, int $rid): void
    {
        $u = Auth::requireRole('tech');
        $client = ClientController::load($id);
        $r = Review::load($rid, $id);
        $fws = $r ? array_column($r['frameworks'], 'name', 'id') : [];
        $c = DB::one('SELECT id, ref, title, framework_id FROM compliance_controls WHERE id = ?', [(int) post('control')]);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (!$c || !isset($fws[$c['framework_id']]) || !in_array(post('what'), ['roadmap', 'task'], true)) {
            echo json_encode(['ok' => false, 'message' => 'That control isn\'t in this review any more. Reload the page.']);
            return;
        }
        $fw = (string) $fws[$c['framework_id']];
        $name = trim($c['ref'] . ' ' . $c['title']);
        if (post('what') === 'roadmap') {
            if (\Align\Compliance\Fixes::forClient($id, (int) $c['framework_id'])[(int) $c['id']] ?? []) {
                echo json_encode(['ok' => true, 'message' => 'Already on the roadmap']);
                return;
            }
            \Align\Compliance\Fixes::propose($id, $fw, [$c], '', null);
            Audit::log('roadmap.create', "{$client['name']}: {$c['title']} ($fw, from AI review #$rid)");
            echo json_encode(['ok' => true, 'message' => 'On the roadmap, proposed']);
            return;
        }
        if (DB::value('SELECT 1 FROM action_items WHERE client_id = ? AND title = ? AND done_at IS NULL LIMIT 1', [$id, mb_substr('Fix ' . $name, 0, 255)])) {
            echo json_encode(['ok' => true, 'message' => 'Already on To do']);
            return;
        }
        [$made, $error] = \Align\Workflow\ActionItems::create(['title' => mb_substr('Fix ' . $name, 0, 255), 'client_id' => (string) $id, 'notes' => "$fw: $name. From an AI review of the client's documents."], (int) $u['id']);
        echo json_encode($made ? ['ok' => true, 'message' => 'On To do'] : ['ok' => false, 'message' => $error]);
    }

    /** 2.59.0 Checks the controls a published document covers again, that document only (post doc_id). Techs and admins; audited. */
    public static function recheck(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $doc = DB::one("SELECT * FROM documents WHERE id = ? AND client_id = ? AND status = 'active'", [(int) post('doc_id'), $id]);
        $controls = $doc ? \Align\Ai\Drafts\Templates::controls($doc) : [];
        if (!$controls || !Ai::usable('compliance')) {
            flash('error', !$doc ? 'Publish the document first.' : (!$controls ? 'No control of ' . $client['name'] . '\'s frameworks is linked to this document. Use Review with AI to check it against a whole framework.' : (string) (self::why() ?? 'AI isn\'t available.')));
            redirect($doc ? '/documents/' . (int) $doc['id'] : "/clients/$id/documents");
        }
        // Pressed twice: the one that's being worked on
        foreach (DB::all("SELECT id, docs FROM ai_reviews WHERE client_id = ? AND status = 'reading' ORDER BY id DESC LIMIT 5", [$id]) as $w) {
            $d = json_decode((string) $w['docs'], true) ?: [];
            if (($d['ids'] ?? []) === [(int) $doc['id']] && !empty($d['only']) && ($job = Jobs::busy($id, 'review', 'review_id', (int) $w['id']))) {
                redirect('/ai/jobs/' . (int) $job['id']);
            }
        }
        $fws = array_column(DB::all('SELECT DISTINCT framework_id FROM compliance_controls WHERE id IN (' . implode(',', $controls) . ')'), 'framework_id');
        try {
            $rid = Review::create($client, [(int) $doc['id']], $fws, [], $controls);
        } catch (\InvalidArgumentException $e) {
            flash('error', $e->getMessage());
            redirect('/documents/' . (int) $doc['id']);
        }
        Audit::log('ai.compliance_read', "{$client['name']}: review #$rid (" . count($controls) . " controls, #{$doc['id']} again)");
        redirect(self::run($client, $rid));
    }
}
