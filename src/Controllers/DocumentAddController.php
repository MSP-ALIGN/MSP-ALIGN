<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\DB;
use Align\Docs\Documents;
use Align\Docs\Fields;
use Align\Docs\Overview;
use Align\Docs\Related;
use Align\View;

/**
 * 2.58.0 The one way to start a document: from a template, an uploaded file or a blank page.
 *
 *  GET  /documents/add?client=&template=&how=    choose what to start from; with a template (the Start buttons on required
 *                                                documents), how to start that one, or the document the client has already
 *  POST /clients/{id}/required-documents         pick the document that counts as a required one (document_id 0: none)
 *  POST /documents/{id}/no-sign                  this document doesn't need a signature (on=1), or does (on=0)
 *
 * Making the document itself is DocumentController::create and upload, the client answers form, or AiDraftController.
 *
 * Security assumptions: techs and admins, checked first in each; POSTs are CSRF-checked by the router. Ids are looked up
 * exactly: a template must exist, and a document must be the client's in the URL. Titles are escaped in the view.
 */
final class DocumentAddController
{
    /** The Add document page. */
    public static function show(): void
    {
        Auth::requireRole('tech');
        $scope = query('client');
        $client = ctype_digit($scope) ? ClientController::load((int) $scope) : null;
        $tpl = ctype_digit(query('template')) ? DB::one('SELECT * FROM document_templates WHERE id = ?', [(int) query('template')]) : null;
        $id = (int) ($client['id'] ?? 0);
        $templates = DB::all('SELECT id, slug, name, category, description FROM document_templates ORDER BY is_builtin DESC, name');
        $need = [];
        $have = [];
        if ($client) {
            $need = array_column(Overview::required($id), 'frameworks', 'slug');
            $have = array_filter(array_column(Related::status($id, $templates), 'doc', 'id'));
            usort($templates, fn($a, $b) => [isset($need[$b['slug']]) && !isset($have[$b['id']]), isset($need[$b['slug']])] <=> [isset($need[$a['slug']]) && !isset($have[$a['id']]), isset($need[$a['slug']])]);
        }
        $keys = $tpl ? Fields::keysIn((string) $tpl['body_html']) : [];
        $shown = $client && $keys ? Fields::shown($id) : [];
        View::render('documents/add', [
            'title' => $tpl ? 'Start: ' . $tpl['name'] : 'Add document',
            'nav' => $client ? 'clients' : 'documents',
            'client' => $client,
            'clientNav' => 'documents',
            'chosen' => $client || $scope === 'internal',
            'clients' => $client ? [] : DB::all('SELECT id, name FROM clients WHERE is_archived = 0 AND planning_excluded = 0 ORDER BY name'),
            'templates' => $templates,
            'need' => $need,
            'have' => $have,
            'tpl' => $tpl,
            'how' => in_array(query('how'), ['upload', 'blank'], true) ? query('how') : 'template',
            'questions' => count($keys),
            'unanswered' => count(array_filter($keys, fn($k) => (string) ($shown[$k] ?? '') === '')),
            'docs' => $client && $tpl ? Documents::forClient($id) : [],
            'ai' => $client && \Align\Ai\Ai::usable('drafts'),
            'review' => $client ? ((int) query('review') && \Align\Ai\Compliance\Review::load((int) query('review'), $id) ? (int) query('review') : Related::reviewFor($id)) : 0, // 2.59.0 the review a gap was found in
        ]);
    }

    /** Picks (or clears) the document that counts as a required one. */
    public static function standIn(int $id): void
    {
        Auth::requireRole('tech');
        $client = ClientController::load($id);
        $tpl = DB::one('SELECT id, name FROM document_templates WHERE id = ?', [(int) post('template_id')]);
        $doc = (int) post('document_id') ? DB::one("SELECT id, title FROM documents WHERE id = ? AND client_id = ? AND status <> 'archived'", [(int) post('document_id'), $id]) : null;
        if (!$tpl || ((int) post('document_id') && !$doc)) {
            flash('error', 'Pick one of ' . $client['name'] . '\'s documents.');
            redirect("/clients/$id/documents");
        }
        self::countAs($id, (int) $tpl['id'], $doc ? (int) $doc['id'] : null);
        Audit::log('document.counts_as', "{$client['name']}: " . ($doc ? "#{$doc['id']} {$doc['title']} counts as" : 'no document picked for') . " {$tpl['name']}");
        flash('success', $doc ? '"' . $doc['title'] . '" now counts as the ' . $tpl['name'] . '.' : 'It no longer counts as the ' . $tpl['name'] . '. The document itself stays.');
        redirect("/clients/$id/documents#doc-overview");
    }

    /** Records that document $docId (null: none) is client $clientId's one for template $templateId. The caller checked all three. */
    public static function countAs(int $clientId, int $templateId, ?int $docId): void
    {
        if ($docId === null) {
            DB::run('DELETE FROM client_required_documents WHERE client_id = ? AND template_id = ?', [$clientId, $templateId]);
            return;
        }
        DB::upsert('client_required_documents', ['client_id' => $clientId, 'template_id' => $templateId, 'document_id' => $docId, 'created_by' => Auth::id()], ['client_id', 'template_id']);
    }

    /** Sets whether a client's document needs a signature. */
    public static function noSign(int $id): void
    {
        Auth::requireRole('tech');
        $doc = DB::one('SELECT id, title FROM documents WHERE id = ? AND client_id IS NOT NULL', [$id]);
        if ($doc) {
            $on = post('on') === '1';
            DB::run('UPDATE documents SET no_sign = ? WHERE id = ?', [(int) $on, $id]);
            Audit::log('document.no_sign', "#$id {$doc['title']}: " . ($on ? 'needs no signature' : 'needs a signature'));
        }
        redirect("/documents/$id");
    }
}
