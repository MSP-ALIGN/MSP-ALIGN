<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\Compliance\Answers;
use Align\Compliance\Checklist;
use Align\Compliance\Compliance;
use Align\Compliance\Fixes;
use Align\Compliance\Proofs;
use Align\DB;
use Align\Docs\Documents;
use Align\Docs\Files;
use Align\Lists\Panel;
use Align\Roadmap\Plan;
use Align\View;

/**
 * 2.57.0 What each control on a client's checklist does by itself: its details, saving a field, undo, proofs, a roadmap
 * project, and the same for several ticked controls. The page is ComplianceController::checklist; public/assets/checklist.js
 * calls these and puts the rows they answer with in place.
 *
 * Security: every handler checks the role (details: any staff; the rest: tech), that the client exists, that the framework is
 * assigned to it and that every control is the framework's (load, ids); the router checks CSRF. Answers are JSON with HTML
 * from the same escaped views as the page. Untrusted: ids, texts, the uploaded file (Docs\Files checks it) and link addresses.
 */
final class ChecklistController
{
    /** [client, framework] for an assigned framework; else 404 and the end. */
    private static function load(int $id, int $fw): array
    {
        $client = ClientController::load($id);
        $f = DB::one('SELECT f.* FROM client_frameworks cf JOIN compliance_frameworks f ON f.id = cf.framework_id WHERE cf.client_id = ? AND cf.framework_id = ?', [$id, $fw]);
        if (!$f) {
            Panel::json(404, ['message' => 'This framework isn\'t assigned to the client any more. Reload the page.']);
        }
        return [$client, $f];
    }

    /** $ids limited to the framework's controls. */
    private static function ids(int $fw, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn($v) => is_scalar($v) ? (int) $v : 0, $ids))));
        return $ids ? array_map(intval(...), array_column(DB::all('SELECT id FROM compliance_controls WHERE framework_id = ' . $fw . ' AND id IN (' . implode(',', $ids) . ') ORDER BY sort, id'), 'id')) : [];
    }

    /** The control, or 404 and the end. */
    private static function control(int $fw, int $control): int
    {
        return self::ids($fw, [$control])[0] ?? Panel::json(404, ['message' => 'This control was removed from the framework. Reload the page.']);
    }

    /** The rows of $ids as the page shows them, and the header's numbers. $list: Checklist::rows() when already read. */
    private static function rows(array $client, array $f, array $ids, ?array $list = null): array
    {
        $out = [];
        foreach ($list ?? Checklist::rows((int) $client['id'], $f, $ids) as $c) {
            $out[(int) $c['id']] = ['html' => View::fetch('compliance/_row', ['c' => $c, 'client' => $client, 'fw' => $f, 'canEdit' => true]), 'seen' => $c['seen'], 'status' => $c['status']];
        }
        return ['rows' => $out, 'summary' => Checklist::summary((int) $client['id'], (int) $f['id'])];
    }

    /** One control's details as HTML. */
    private static function fetch(array $client, array $f, int $control, ?array $c = null): string
    {
        $c ??= Checklist::rows((int) $client['id'], $f, [$control])[0];
        return View::fetch('compliance/_detail', ['c' => $c, 'client' => $client, 'fw' => $f, 'canEdit' => Auth::can('tech'), 'docs' => Documents::forClient((int) $client['id']),
            'history' => Answers::history((int) $client['id'], $control, 50), 'quarters' => Plan::choices(2)]);
    }

    /** A save's answer for one control: its row, details and history. */
    private static function answer(array $client, array $f, int $control, array $more = []): never
    {
        $list = Checklist::rows((int) $client['id'], $f, [$control]); // read once for both
        Panel::json(200, self::rows($client, $f, [$control], $list) + ['detail' => self::fetch($client, $f, $control, $list[0])] + $more);
    }

    /** Audits a change to one control. */
    private static function audit(array $client, array $f, int $control, string $what): void
    {
        Audit::log('compliance.save', "{$client['name']} / {$f['name']}: " . trim(DB::value('SELECT ref FROM compliance_controls WHERE id = ?', [$control]) . ' ' . $what));
    }

    /** GET: this session's CSRF token, for a page that was open while its person signed in again elsewhere. */
    public static function token(int $id, int $fw): void
    {
        Auth::requireRole('tech');
        Panel::json(200, ['csrf' => csrf_token()]);
    }

    /** GET: a control's details (any staff role), with its row as it is now in a <template>, so both say the same. */
    public static function detail(int $id, int $fw, int $control): void
    {
        Auth::require();
        [$client, $f] = self::load($id, $fw);
        $c = Checklist::rows($id, $f, [self::control($fw, $control)])[0];
        Panel::html(self::fetch($client, $f, (int) $c['id'], $c) . '<template data-ck-fresh>' . View::fetch('compliance/_row', ['c' => $c, 'client' => $client, 'fw' => $f, 'canEdit' => Auth::can('tech')]) . '</template>');
    }

    /** A posted date: Y-m-d, null when empty; anything else ends with a message. */
    private static function date(string $v): ?string
    {
        if (trim($v) === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($v));
        if (!$d || $d->format('Y-m-d') !== trim($v) || (int) $d->format('Y') < 1000) {
            Panel::json(422, ['message' => 'That isn\'t a date.']);
        }
        return trim($v);
    }

    /**
     * POST: saves the fields sent (status, notes, evidence, owner, due_date), or confirms the answer (ok=1). base[field] is what
     * each started from: one that somebody else changed since, and nothing is written; 409 has both versions and names the
     * fields (Answers::clashes).
     * from: match or check (a button that filled them in), with detail naming it; fill=1 only fills empty texts.
     */
    public static function save(int $id, int $fw, int $control): void
    {
        Auth::requireRole('tech');
        [$client, $f] = self::load($id, $fw);
        $control = self::control($fw, $control);
        $in = [];
        foreach (['status', 'notes', 'evidence', 'response', 'owner', 'due_date'] as $k) {
            if (isset($_POST[$k]) && is_string($_POST[$k])) {
                $in[$k] = $k === 'due_date' ? self::date($_POST[$k]) : $_POST[$k];
            }
        }
        if (isset($in['status']) && !isset(Compliance::STATUSES[$in['status']])) {
            Panel::json(422, ['message' => 'Pick a status.']);
        }
        if (post('ok') === '1' && !$in) { // 2.60.0 "Still correct": refused when the answer isn't the one the person saw
            if (is_string($_POST['base']['status'] ?? null) && $_POST['base']['status'] !== Answers::get($id, $control)['status']) {
                Panel::json(409, self::rows($client, $f, [$control]) + ['message' => 'Somebody changed this answer meanwhile. Look at it again.']);
            }
            if (Answers::confirm($id, $control) !== null) {
                self::audit($client, $f, $control, 'confirmed');
            }
            self::answer($client, $f, $control);
        }
        $from = in_array(post('from'), ['match', 'check'], true) ? post('from') : 'person';
        $now = Answers::get($id, $control);
        $base = array_filter(is_array($_POST['base'] ?? null) ? $_POST['base'] : [], is_string(...));
        if (post('fill') === '1') {
            $base += array_diff_key($now, ['status' => 1]); // only empty texts are filled, by what is there now
            $in = array_filter($in, fn($v, $k) => $k === 'status' || trim((string) $now[$k]) === '', ARRAY_FILTER_USE_BOTH);
            if ($now['document_id'] === null && ($doc = (int) post('document_id')) && DB::value('SELECT 1 FROM documents WHERE id = ? AND client_id = ?', [$doc, $id])) {
                $in['document_id'] = $doc;
            }
        }
        $h = Answers::write($id, $control, $in, $from, ['base' => $base, 'confirm' => post('ok') === '1', 'detail' => $from === 'person' ? null : post('detail')]);
        if ($h === false) {
            $c = Checklist::rows($id, $f, [$control])[0];
            $clash = array_values(Answers::clashes($c, $in, $base));
            Panel::json(409, self::rows($client, $f, [$control], [$c]) + ['detail' => self::fetch($client, $f, $control, $c), 'message' => ($c['by'] ?? 'Somebody') . ' changed this control while you had it open.',
                'conflict' => View::fetch('compliance/_conflict', ['c' => $c, 'mine' => array_intersect_key($in, array_flip($clash)), 'docs' => []]), 'fields' => $clash]);
        }
        if ($h !== null) {
            self::audit($client, $f, $control, implode(', ', array_keys($in)) ?: 'confirmed');
        }
        self::answer($client, $f, $control, ['undo' => $h !== null && isset($in['status']) && $in['status'] !== $now['status'] ? [$control => $h] : null]);
    }

    /** POST: takes back changes just made: h[control id] = history entry. Those changed again since are left alone. */
    public static function undo(int $id, int $fw): void
    {
        Auth::requireRole('tech');
        [$client, $f] = self::load($id, $fw);
        $h = is_array($_POST['h'] ?? null) ? $_POST['h'] : [];
        $done = array_filter(self::ids($fw, array_keys($h)), fn($c) => is_scalar($h[$c] ?? null) && Answers::undo($id, $c, (int) $h[$c]));
        Audit::log('compliance.save', "{$client['name']} / {$f['name']}: undid " . count($done) . ' change(s)');
        Panel::json($done ? 200 : 409, self::rows($client, $f, self::ids($fw, array_keys($h))) + ['done' => array_values($done), 'message' => $done ? (count($done) === count($h) ? 'Undone.' : 'Undid ' . count($done) . ' of ' . count($h) . ': the others changed since.') : 'It changed since, so it can\'t be undone.']);
    }

    /** POST: adds a proof: an uploaded file (kept as a client document, not shared in the portal), one of the client's documents, or a link. */
    public static function proof(int $id, int $fw, int $control): void
    {
        Auth::requireRole('tech');
        [$client, $f] = self::load($id, $fw);
        $control = self::control($fw, $control);
        if (post('action') === 'current') { // 2.60.0
            if (\Align\Compliance\Drift::current($id, $control)) {
                Answers::log($id, $control, ['current' => [null, 'yes']], 'person', null, Auth::id());
                self::audit($client, $f, $control, 'proof still current');
            }
            self::answer($client, $f, $control, ['message' => 'Noted.']);
        }
        $file = $_FILES['file'] ?? null;
        if (is_array($file) && !is_array($file['error'] ?? null) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $s = Files::store($file);
            } catch (\InvalidArgumentException $e) {
                Panel::json(422, ['message' => $e->getMessage()]);
            }
            $title = mb_substr(pathinfo($s['file_orig'], PATHINFO_FILENAME) ?: 'Uploaded file', 0, 255);
            try {
                $err = DB::transaction(function () use ($id, $control, $title, $s) {
                    Answers::lock($id); // before the document's row takes a weaker lock on the client
                    $doc = (int) DB::insert('documents', ['client_id' => $id, 'title' => $title, 'category' => 'assessment', 'kind' => 'file', 'status' => 'active', 'body_html' => '', 'portal_shared' => 0,
                        'review_due' => date('Y-m-d', strtotime('+1 year')), 'created_by' => Auth::id(), 'updated_by' => Auth::id()] + $s);
                    Documents::snapshot(Documents::load($doc), 'upload', 'Uploaded ' . $s['file_orig']);
                    if ($err = Proofs::add($id, $control, $doc)) {
                        throw new \InvalidArgumentException($err);
                    }
                    return null;
                });
            } catch (\Throwable $e) {
                Files::forget([$s['file_name']]); // nothing points at it
                $e instanceof \InvalidArgumentException ? Panel::json(422, ['message' => $e->getMessage()]) : throw $e;
            }
            Audit::log('document.upload', "{$client['name']}: $title ({$s['file_orig']}, " . Files::size($s['file_size']) . ', proof)');
        } elseif ((int) post('document_id')) {
            $err = Proofs::add($id, $control, (int) post('document_id'));
        } elseif (trim(post('url')) !== '') {
            $err = Proofs::add($id, $control, null, post('url'), post('label'));
        } else {
            $err = $_POST || $_FILES ? 'Choose a file, a document or a link.' : 'The file is larger than the server accepts.';
        }
        if ($err) {
            Panel::json(422, ['message' => $err]);
        }
        self::audit($client, $f, $control, 'proof added');
        self::answer($client, $f, $control, ['message' => 'Proof added.']);
    }

    /** POST: takes a proof off a control; the document stays. */
    public static function proofRemove(int $id, int $fw, int $control, int $pid): void
    {
        Auth::requireRole('tech');
        [$client, $f] = self::load($id, $fw);
        $control = self::control($fw, $control);
        if (Proofs::remove($id, $control, $pid)) {
            self::audit($client, $f, $control, 'proof removed');
        }
        self::answer($client, $f, $control, ['message' => 'Taken off this control. The document itself is kept.']);
    }

    /** POST: one proposed roadmap project for the controls ids[] (title and quarter optional). */
    public static function project(int $id, int $fw): void
    {
        Auth::requireRole('tech');
        [$client, $f] = self::load($id, $fw);
        $ids = self::ids($fw, is_array($_POST['ids'] ?? null) ? $_POST['ids'] : []);
        $controls = $ids ? DB::all("SELECT c.id, c.ref, c.title FROM compliance_controls c JOIN client_control_status s ON s.control_id = c.id AND s.client_id = ? AND s.status IN ('not_met', 'partial')
            WHERE c.id IN (" . implode(',', $ids) . ') ORDER BY c.sort, c.id', [$id]) : [];
        if (!$controls) {
            Panel::json(422, ['message' => 'Only controls that are Not met or Partial can go on the roadmap.']);
        }
        $q = isset(Plan::choices(2)[post('quarter')]) ? post('quarter') : null;
        $pid = Fixes::propose($id, (string) $f['name'], $controls, post('title'), $q);
        $title = (string) DB::value('SELECT title FROM roadmap_items WHERE id = ?', [$pid]);
        Audit::log('roadmap.create', "{$client['name']}: $title (" . count($controls) . " {$f['name']} control(s))");
        $left = count($ids) - count($controls);
        Panel::json(200, self::rows($client, $f, array_column($controls, 'id')) + ['message' => "Added \"$title\" to the roadmap as a proposed project." . ($left ? " $left left out: they aren't Not met or Partial." : '')]
            + (count($controls) === 1 ? ['detail' => self::fetch($client, $f, (int) $controls[0]['id'])] : []));
    }

    /**
     * POST: the same status, owner or due date for ids[] (set[]: which of them), or action=fill: the matching answers; action=ok confirms them in a review. Controls
     * a new status would raise from Not met or Partial come back in "raise" and stay as they are unless replace=1.
     */
    public static function bulk(int $id, int $fw): void
    {
        Auth::requireRole('tech');
        [$client, $f] = self::load($id, $fw);
        $ids = self::ids($fw, is_array($_POST['ids'] ?? null) ? $_POST['ids'] : []);
        if (!$ids) {
            Panel::json(422, ['message' => 'Tick the controls first.']);
        }
        if (post('action') === 'ok') { // 2.60.0 confirm several in a review; those that need a look are done one by one
            $rows = Checklist::rows($id, $f, $ids, false);
            $go = array_filter($rows, fn($c) => in_array('review', $c['is'], true) && !in_array('look', $c['is'], true));
            DB::transaction(function () use ($go, $id) {
                foreach ($go as $c) {
                    Answers::confirm($id, (int) $c['id']);
                }
            });
            if ($go) {
                Audit::log('compliance.save', "{$client['name']} / {$f['name']}: " . count($go) . ' control(s) confirmed');
            }
            $left = count(array_filter($rows, fn($c) => in_array('look', $c['is'], true)));
            Panel::json(200, self::rows($client, $f, $ids) + ['message' => ($go ? 'Confirmed ' . count($go) . '.' : 'Nothing to confirm.') . ($left ? " $left need a look first: open " . ($left === 1 ? 'it' : 'each') . ' and confirm or change it.' : '')]);
        }
        $undo = $raise = [];
        $same = 0;
        if (post('action') === 'fill') {
            $rows = array_filter(Checklist::rows($id, $f, $ids), fn($c) => $c['status'] === 'not_assessed' && ($c['xw']['suggest'] ?? null) !== null);
            DB::transaction(function () use ($rows, $id, &$undo) {
                Answers::lock($id);
                foreach ($rows as $c) {
                    $m = $c['xw']['suggest'];
                    $in = ['status' => $m['status']] + array_filter(['notes' => $m['notes'], 'evidence' => $m['evidence']], fn($v, $k) => trim((string) $v) !== '' && trim((string) $c[$k]) === '', ARRAY_FILTER_USE_BOTH)
                        + ($c['document_id'] === null && $m['document_id'] ? ['document_id' => (int) $m['document_id']] : []);
                    $undo[(int) $c['id']] = Answers::write($id, (int) $c['id'], $in, 'match', ['detail' => trim($m['fw_name'] . ' ' . $m['ref'])]);
                }
            });
        } else {
            $set = is_array($_POST['set'] ?? null) ? $_POST['set'] : [];
            $in = (in_array('status', $set, true) && isset(Compliance::STATUSES[post('status')]) ? ['status' => post('status')] : [])
                + (in_array('owner', $set, true) ? ['owner' => post('owner')] : []) + (in_array('due_date', $set, true) ? ['due_date' => self::date(post('due_date'))] : []);
            if (!$in) {
                Panel::json(422, ['message' => 'Choose what to change.']);
            }
            $review = \Align\Compliance\Reviews::open($id, $fw) !== null;
            DB::transaction(function () use ($ids, $id, $in, $review, &$undo, &$raise, &$same) {
                Answers::lock($id);
                foreach ($ids as $c) {
                    if ($review && isset($in['status']) && Answers::get($id, $c, true)['status'] === $in['status']) { // 2.60.0 given the status it has: confirmed
                        $same += Answers::confirm($id, $c) !== null ? 1 : 0;
                    }
                    $hold = isset($in['status']) && post('replace') !== '1' && Answers::raises((string) Answers::get($id, $c, true)['status'], $in['status']);
                    if ($hold) {
                        $raise[] = $c;
                    }
                    $undo[$c] = Answers::write($id, $c, $hold ? array_diff_key($in, ['status' => 1]) : $in, 'bulk');
                }
            });
        }
        $undo = array_filter($undo);
        if ($same) {
            Audit::log('compliance.save', "{$client['name']} / {$f['name']}: $same control(s) confirmed");
        }
        if ($undo) {
            Audit::log('compliance.save', "{$client['name']} / {$f['name']}: " . count($undo) . ' control(s), ' . (post('action') === 'fill' ? 'matching answers' : implode(', ', array_keys($in)) . ' for several'));
        }
        $names = $raise ? array_map(fn($c) => trim($c['ref'] . ' ' . $c['title']) . ' (' . Compliance::STATUSES[$c['status']][0] . ')', Checklist::rows($id, $f, $raise, false)) : [];
        Panel::json(200, self::rows($client, $f, $ids) + ['undo' => $undo ?: null, 'raise' => $raise, 'raiseNames' => $names,
            'message' => trim(($undo ? 'Changed ' . count($undo) . (count($undo) === 1 ? ' control.' : ' controls.') : ($raise || $same ? '' : 'Nothing to change.')) . ($same ? " Confirmed $same." : ''))]);
    }

    /** POST: "They stay as they are" for a finished project's controls: To do stops asking. */
    public static function settle(int $id, int $fw, int $pid): void
    {
        Auth::requireRole('tech');
        [$client] = self::load($id, $fw);
        if (Fixes::settle($id, $pid)) {
            Audit::log('compliance.project_settled', "{$client['name']}: project #$pid");
            flash('success', 'OK. To do won\'t ask about this project again.');
        }
        redirect("/clients/$id/compliance/$fw");
    }
}
