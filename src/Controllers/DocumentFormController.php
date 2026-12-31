<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Ai\Ai;
use Align\Ai\AiException;
use Align\Audit;
use Align\Auth;
use Align\DB;
use Align\Docs\ClientFields;
use Align\Docs\Documents;
use Align\Docs\Facts;
use Align\Docs\Fields;
use Align\Docs\Html;
use Align\Docs\Overview;
use Align\View;

/**
 * 2.41.0 Form-based documents: a client's answers for its documents (Docs\Fields), a form per template that makes the
 * draft, and the actions of the Documents overview (Docs\Overview).
 *
 *  GET  /clients/{id}/document-answers           the form: every field, or one template's (?template=) or one
 *                                                document's (?doc=) fields; ?rebuild= an older document to rebuild
 *  POST /clients/{id}/document-answers           save the answers; then (go=create) make the template's draft,
 *                                                (go=rebuild) rebuild an older document's draft from its template (2.47.0),
 *                                                or go back to the document (doc=) or the form
 *  POST /clients/{id}/document-answers/suggest   "Suggest answers with AI" for the empty fields
 *  POST /clients/{id}/document-answers/dismiss   drop one AI suggestion
 *  POST /clients/{id}/document-answers/ask       (2.44.0) send the ticked questions to a client contact (Docs\ClientFields)
 *  POST /clients/{id}/document-answers/review    (2.44.0) accept or decline the client's answers (one, or all waiting)
 *  POST /clients/{id}/document-answers/cancel    (2.44.0) cancel a request sent to the client (its link stops working)
 *  POST /documents/{id}/fields                   "Update available": the new answers go into the page's own draft (2.47.0)
 *  POST /documents/{id}/reviewed                 "Reviewed, no changes" on an Active page
 *  POST /documents/{id}/owner                    set a document's owner
 *
 * Security assumptions: any signed-in staff user can read the form; techs and admins change answers and documents
 * (the people who edit documents). POSTs are CSRF-checked by the router. Answers are untrusted text, cleaned by
 * Fields::clean and only written into documents escaped (Fields), each body cleaned with Html::clean. Field keys,
 * template ids and document ids from the request are looked up exactly (a document must belong to the client in the
 * URL, a template must exist). The was[] values only decide which answers this save changes (so a page opened before
 * someone else's save doesn't put back the old answers); they are never written as answers themselves.
 */
final class DocumentFormController
{
    /** The client's page document $docId, or null (not the client's, not a page, or gone). */
    private static function clientDoc(int $clientId, int $docId): ?array
    {
        return $docId ? DB::one("SELECT * FROM documents WHERE id = ? AND client_id = ? AND kind = 'page'", [$docId, $clientId]) : null;
    }

    /** A template row by id, or null. */
    private static function template(int $id): ?array
    {
        return $id ? DB::one('SELECT * FROM document_templates WHERE id = ?', [$id]) : null;
    }

    /** The form. Any staff user (read-only for viewers). */
    public static function form(int $id): void
    {
        Auth::require();
        $client = ClientController::load($id);
        $tpl = self::template((int) query('template'));
        $doc = self::clientDoc($id, (int) query('doc'));
        $rebuild = self::clientDoc($id, (int) query('rebuild'));
        if ($rebuild && !$tpl && $rebuild['template_id']) {
            $tpl = self::template((int) $rebuild['template_id']);
        }
        if ($rebuild && (!$tpl || $rebuild['status'] === 'archived')) {
            $rebuild = null; // nothing to rebuild it from, or (2.47.0) archived: never changed
        }
        // Which fields: the template's or the document's; all of them otherwise
        $keys = null;
        if ($tpl) {
            $keys = Fields::keysIn((string) $tpl['body_html']);
        } elseif ($doc) {
            $keys = Fields::keysIn((string) $doc['body_html']);
        }
        Audit::access('documents', "answers ({$client['name']})");
        View::render('documents/form', [
            'title' => $client['name'] . ' · Client answers',
            'nav' => 'clients',
            'client' => $client,
            'clientNav' => 'documents',
            'tpl' => $tpl,
            'doc' => $doc,
            'rebuild' => $rebuild,
            'keys' => $keys,
            'groups' => Fields::grouped($keys),
            'values' => Fields::values($id),
            'canEdit' => Auth::can('tech'),
            'aiUsable' => Ai::usable('drafts'),
            // 2.44.0 sending questions to the client, and their answers waiting for review (the full form only)
            'clientSend' => !$tpl && !$doc && !$rebuild,
            'asked' => ClientFields::asked($id),
            'clientWaiting' => ClientFields::waiting($id),
            'requests' => !$tpl && !$doc && !$rebuild ? ClientFields::forClient($id) : [],
            'contacts' => Auth::can('tech') ? \Align\Docs\Signing::contacts($id) : [],
            'existing' => $tpl && !$rebuild ? DB::one("SELECT id, title, status FROM documents WHERE client_id = ? AND template_id = ? AND status <> 'archived' ORDER BY status = 'draft' DESC, id DESC LIMIT 1", [$id, (int) $tpl['id']]) : null,
        ]);
    }

    /** Where the form goes back to, keeping its template / document / rebuild choice (ids re-checked by form()). */
    private static function formUrl(int $id): string
    {
        $q = array_filter(['template' => (int) post('template'), 'doc' => (int) post('doc'), 'rebuild' => (int) post('rebuild')]);
        return "/clients/$id/document-answers" . ($q ? '?' . http_build_query($q) : '');
    }

    /** Saves the answers, updates the Draft pages that show them, then makes or opens a document (see the class comment). */
    public static function save(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $in = isset($_POST['answers']) && is_array($_POST['answers']) ? $_POST['answers'] : [];
        $was = isset($_POST['was']) && is_array($_POST['was']) ? $_POST['was'] : [];
        // Only answers changed on this page: a field left as it was loaded keeps whatever is stored now
        $input = [];
        foreach ($in as $k => $v) {
            if (!is_string($k) || !isset(Fields::FIELDS[$k]) || !is_string($v)) {
                continue;
            }
            if (array_key_exists($k, $was) && is_string($was[$k]) && Fields::clean($k, $v) === Fields::clean($k, $was[$k])) {
                continue;
            }
            $input[$k] = $v;
        }
        // "Use" on an AI suggestion: the stored suggestion becomes the answer (unless the field was typed in just now)
        $accept = isset($_POST['accept']) && is_array($_POST['accept']) ? array_keys($_POST['accept']) : [];
        if ($accept) {
            $stored = Fields::stored($id);
            foreach ($accept as $k) {
                if (is_string($k) && isset(Fields::FIELDS[$k]) && !isset($input[$k]) && ($stored[$k]['suggested'] ?? '') !== '') {
                    $input[$k] = $stored[$k]['suggested'];
                }
            }
        }
        $changes = $input ? Fields::save($id, $input) : [];
        $updated = [];
        if ($changes) {
            Audit::log('document.answers', $client['name'] . ': ' . implode(', ', array_map(fn($k) => Fields::FIELDS[$k][0], array_keys($changes))));
            $updated = Fields::updateDrafts($id);
            if ($updated) {
                Audit::log('document.answers_drafts', $client['name'] . ': ' . implode('; ', array_map(fn($t) => mb_substr($t, 0, 80), $updated)));
            }
            DocumentFactsController::offer($id, $changes); // drafts that name an old person as plain text (before 2.41.0)
        }
        $msg = $changes ? 'Answers saved.' . ($updated ? ' Updated ' . count($updated) . ' draft ' . (count($updated) === 1 ? 'document' : 'documents') . '.' : '') : 'No changes to the answers.';
        $go = post('go');
        $tpl = self::template((int) post('template'));
        if ($go === 'rebuild' && ($old = self::clientDoc($id, (int) post('rebuild')))) {
            $tpl = $tpl ?? self::template((int) $old['template_id']);
            if ($old['status'] === 'archived') {
                flash('warning', $msg . ' The document is archived, so it wasn\'t rebuilt.');
                redirect('/documents/' . (int) $old['id']);
            }
            if ($tpl) {
                // (2.47.0) into the document's own draft: the text before is in its history, and a published
                // document keeps its published text until someone publishes the rebuilt draft
                $body = Html::clean(Documents::fill((string) $tpl['body_html'], $client));
                $done = DB::transaction(function () use ($old, $body, $tpl) {
                    $d = DB::one("SELECT * FROM documents WHERE id = ? AND status <> 'archived' FOR UPDATE", [(int) $old['id']]);
                    if (!$d) {
                        return false;
                    }
                    Documents::snapshot($d, 'manual', 'Before rebuilding with the form');
                    Facts::store($d, $body, 'Rebuilt with the form from the template ' . mb_substr((string) $tpl['name'], 0, 120));
                    DB::run('UPDATE documents SET template_id = ? WHERE id = ?', [(int) $tpl['id'], (int) $d['id']]);
                    return true;
                });
                if (!$done) {
                    flash('warning', $msg . ' The document was archived, so it wasn\'t rebuilt.');
                    redirect('/documents/' . (int) $old['id']);
                }
                Audit::log('document.rebuild', "{$client['name']}: #" . (int) $old['id'] . " from template {$tpl['name']}");
                flash('success', $msg . ' The draft was rebuilt from the template with these answers. The text before is in its history: Restore puts it back.'
                    . ($old['status'] === 'active' ? ' The client sees the published version until you publish.' : ''));
                redirect('/documents/' . (int) $old['id']);
            }
        }
        if ($go === 'create' && $tpl) {
            $newId = DocumentController::make($client, $tpl, (string) $tpl['name'], (string) $tpl['category'], 'Created from the form: ' . $tpl['name']);
            flash('success', $msg . ' The draft is ready to review.');
            redirect("/documents/$newId");
        }
        if ($go === 'save' && ($doc = self::clientDoc($id, (int) post('doc')))) {
            flash('success', $msg);
            redirect('/documents/' . (int) $doc['id']);
        }
        flash($changes ? 'success' : 'info', $msg);
        redirect(self::formUrl($id));
    }

    /** "Suggest answers with AI" for the form's empty fields (the template's or document's, or all). */
    public static function suggest(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $back = self::formUrl($id);
        if (!Ai::usable('drafts')) {
            flash('danger', Ai::whyOff() ?? 'Drafting documents with AI is turned off. An admin can turn it on under Integrations → AI.');
            redirect($back);
        }
        $keys = null;
        if ($tpl = self::template((int) post('template'))) {
            $keys = Fields::keysIn((string) $tpl['body_html']);
        } elseif ($doc = self::clientDoc($id, (int) post('doc'))) {
            $keys = Fields::keysIn((string) $doc['body_html']);
        }
        try {
            $n = \Align\Ai\Drafts\Suggest::run($client, $keys);
        } catch (AiException $e) {
            flash('danger', $e->getMessage());
            redirect($back);
        }
        Audit::log('ai.suggest_answers', $client['name'] . ": $n suggested");
        flash($n ? 'success' : 'info', $n ? "AI suggested $n " . ($n === 1 ? 'answer' : 'answers') . '. Check each one: suggestions count only once you save the form.' : 'AI had nothing to suggest from what Align knows about this client.');
        redirect($back);
    }

    /** Drops one AI suggestion. */
    public static function dismiss(int $id): void
    {
        Auth::requireRole('tech');
        ClientController::load($id);
        Fields::dismiss($id, post('key'));
        redirect(self::formUrl($id));
    }

    /**
     * 2.44.0 Sends the ticked questions (fields[], Docs\ClientFields::SENDABLE only) to one of the client's own contacts
     * with an email address: emailed (action=send) or a link for staff to send themselves (action=link, shown once).
     */
    public static function ask(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $keys = is_array($_POST['fields'] ?? null) ? $_POST['fields'] : [];
        $linkOnly = post('action') === 'link';
        $c = DB::one("SELECT name, email FROM contacts WHERE id = ? AND client_id = ? AND archived_at IS NULL AND email IS NOT NULL AND email <> ''", [(int) post('contact_id'), $id]);
        $res = $c ? ClientFields::send($id, $keys, (string) $c['name'], (string) $c['email'], post('message'), $linkOnly) : 'Choose one of the client\'s contacts to ask.';
        if (is_string($res)) {
            flash('error', $res);
            redirect("/clients/$id/document-answers#client-send");
        }
        $n = (int) DB::value('SELECT COUNT(*) FROM client_field_answers WHERE request_id = ?', [$res[0]]);
        Audit::log('document.answers_ask', $client['name'] . ": $n question(s) to " . $c['email'] . ($linkOnly ? ' (link only)' : ''));
        // The link is shown once, in this message only (never logged); the portal still lists it for a portal user
        flash('success', $linkOnly ? 'Link created (works for ' . ClientFields::LINK_DAYS . ' days). Send it to ' . $c['email'] . ' yourself: ' . $res[1]
            : 'Sent ' . $n . ' ' . ($n === 1 ? 'question' : 'questions') . ' to ' . $c['email'] . '. Their answers will wait here for you to accept.');
        redirect("/clients/$id/document-answers#client-send");
    }

    /**
     * 2.44.0 Accepts or declines the client's answers: one (answer_id), or all of the ones the page showed (all=1 with
     * ids[]; (review) never an answer that arrived after the page loaded, and Accept all leaves out answers to a field
     * that changed since it was sent, for a person to look at). Accepted answers are saved like typed answers, then
     * the client's Draft documents are updated once.
     */
    public static function review(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $accept = post('accept') === '1';
        if (post('all') === '1') {
            $shown = array_map('intval', array_filter(is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [], 'is_scalar'));
            $ids = array_map(fn($a) => (int) $a['id'], array_filter(ClientFields::waiting($id), fn($a) => in_array((int) $a['id'], $shown, true) && (!$accept || !$a['changed'])));
        } else {
            $ids = [(int) post('answer_id')];
        }
        $done = 0;
        $changes = [];
        foreach ($ids as $aid) {
            $c = ClientFields::review($id, $aid, $accept);
            if ($c !== null) {
                $done++;
                // (review) two answers to one field: the first old value and the last new one
                foreach ($c as $k => [$old, $new]) {
                    $changes[$k] = [$changes[$k][0] ?? $old, $new];
                }
            }
        }
        if (!$done) {
            flash('error', 'That answer was already reviewed.');
            redirect("/clients/$id/document-answers#client-answers");
        }
        $updated = [];
        if ($changes) {
            Audit::log('document.answers', $client['name'] . ' (client answers): ' . implode(', ', array_map(fn($k) => Fields::FIELDS[$k][0], array_keys($changes))));
            $updated = Fields::updateDrafts($id);
            if ($updated) {
                Audit::log('document.answers_drafts', $client['name'] . ': ' . implode('; ', array_map(fn($t) => mb_substr($t, 0, 80), $updated)));
            }
            DocumentFactsController::offer($id, $changes);
        }
        Audit::log('document.answers_review', $client['name'] . ": $done client answer(s) " . ($accept ? 'accepted' : 'declined'));
        flash('success', $accept ? "Accepted $done " . ($done === 1 ? 'answer' : 'answers') . '.' . ($updated ? ' Updated ' . count($updated) . ' draft ' . (count($updated) === 1 ? 'document' : 'documents') . '.' : '')
            : "Declined $done " . ($done === 1 ? 'answer' : 'answers') . ': the answers are unchanged.');
        redirect("/clients/$id/document-answers#client-answers");
    }

    /** 2.44.0 Cancels an open request sent to the client. */
    public static function cancel(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        if (ClientFields::cancel($id, (int) post('request_id'))) {
            Audit::log('document.answers_ask_cancel', $client['name'] . ': request #' . (int) post('request_id'));
            flash('success', 'Cancelled: the link no longer works.');
        }
        redirect("/clients/$id/document-answers#client-send");
    }

    /** A document for the actions below: a client's page ((2.58.0) $any: or an uploaded file, or one of our own), or a 404. */
    private static function doc(int $docId, bool $any = false): array
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = ?' . ($any ? '' : " AND kind = 'page' AND client_id IS NOT NULL"), [$docId]);
        if (!$doc) {
            http_response_code(404);
            View::render('error', ['title' => 'Document not found', 'message' => 'That document does not exist.']);
            exit;
        }
        return $doc;
    }

    /**
     * "Update available": the page's new answers go into its own draft (2.47.0: a published document is
     * updated in its draft too, instead of a separate draft copy; the published text stays as it is until someone
     * publishes, Docs\Publishing). Docs\Facts::store keeps the published text of a document from before 2.47.0 first.
     * Redirects to the document.
     */
    public static function update(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::doc($id);
        $client = ClientController::load((int) $doc['client_id']);
        $shown = Fields::shown((int) $doc['client_id']);
        if ($doc['status'] === 'archived') {
            flash('info', 'Archived documents are never changed.');
            redirect("/documents/$id");
        }
        $n = DB::transaction(function () use ($id, $shown) {
            $d = DB::one("SELECT * FROM documents WHERE id = ? AND status <> 'archived' FOR UPDATE", [$id]);
            [$html, $n] = $d ? Fields::refresh((string) $d['body_html'], $shown) : ['', 0];
            if ($n > 0) {
                Facts::store($d, Html::clean($html), 'Answers updated');
            }
            return $n;
        });
        if ($n) {
            Audit::log('document.answers_update', "{$client['name']}: #$id ($n)");
        }
        $published = $doc['status'] === 'active';
        flash($n ? 'success' : 'info', $n
            ? "Updated $n " . ($n === 1 ? 'answer' : 'answers') . ' in the draft.' . ($published ? ' Check it, then press Publish changes: the client sees the published version until then.' : '')
            : 'The draft already shows the current answers.');
        redirect("/documents/$id");
    }

    /** Where an overview action goes back to: the client's Documents page, or the document (back=doc). */
    private static function back(array $doc): string
    {
        return post('back') === 'doc' || !$doc['client_id'] ? '/documents/' . (int) $doc['id'] : '/clients/' . (int) $doc['client_id'] . '/documents#doc-overview';
    }

    /** "Reviewed, no changes" on a published document, uploaded files and our own included (2.58.0; Docs\Overview::reviewed). */
    public static function reviewed(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::doc($id, true);
        $who = $doc['client_id'] ? ClientController::load((int) $doc['client_id'])['name'] : 'Internal';
        if ($doc['status'] !== 'active') {
            flash('info', 'Only a published document can be marked reviewed. Publish it first.');
            redirect(self::back($doc));
        }
        [$next, $done] = Overview::reviewed($doc);
        Audit::log('document.reviewed', "$who: #$id {$doc['title']} (next review $next)" . ($done ? '; policy review done' : ''));
        flash('success', 'Marked reviewed with no changes. Next review: ' . \Align\Fmt::date($next) . '.' . ($done ? ' Every required document is reviewed, so the policy review task is done.' : ''));
        redirect(self::back($doc));
    }

    /** Sets a document's owner, uploaded files and our own included (2.58.0;an active admin or tech; 0 for none). */
    public static function owner(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::doc($id, true);
        $who = $doc['client_id'] ? ClientController::load((int) $doc['client_id'])['name'] : 'Internal';
        $owner = (int) post('owner_id');
        $owners = Overview::owners();
        if ($owner && !isset($owners[$owner])) {
            flash('danger', 'Pick someone from the list.');
            redirect(self::back($doc));
        }
        DB::run('UPDATE documents SET owner_id = ? WHERE id = ?', [$owner ?: null, $id]);
        Audit::log('document.owner', "$who: #$id {$doc['title']} → " . ($owner ? $owners[$owner] : 'no owner'));
        flash('success', $owner ? 'Owner set to ' . $owners[$owner] . '.' : 'Owner removed.');
        redirect(self::back($doc));
    }
}
