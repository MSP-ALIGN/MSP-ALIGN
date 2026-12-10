<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\Docs\Documents;
use Align\Docs\Publishing;
use Align\View;

/**
 * 2.47.0 Publishing a written document's working draft (Docs\Publishing), and archiving.
 *
 *  POST /documents/{id}/publish     publish the draft (base_version, note; then=sign opens Send for signature)
 *  POST /documents/{id}/discard     put the draft back to the published text
 *  POST /documents/{id}/archive     archive (archived=1) or restore (archived=0) the document
 *
 * Security assumptions: techs and admins only (the people who edit documents); POSTs are CSRF-checked by the router.
 * The document id comes from the URL and is loaded exactly; the note is plain text, capped in Publishing and escaped
 * where it's shown. Each action is audited.
 */
final class DocumentPublishController
{
    /** The document, or a 404 page. */
    private static function doc(int $id): array
    {
        $doc = Documents::load($id);
        if (!$doc) {
            http_response_code(404);
            View::render('error', ['title' => 'Document not found', 'message' => 'That document does not exist or was deleted.']);
            exit;
        }
        return $doc;
    }

    /** Publishes the draft and goes back to the document (with the signing window open for then=sign). */
    public static function publish(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::doc($id);
        $r = Publishing::publish($id, (int) post('base_version'), (string) post('note'));
        if (!$r[0]) {
            flash('error', $r[1]);
            redirect("/documents/$id");
        }
        [, $n, $next, $done] = $r;
        Audit::log('document.publish', "#$id {$doc['title']} v$n" . (trim((string) post('note')) !== '' ? ': ' . mb_substr(trim((string) post('note')), 0, 200) : ''));
        flash('success', 'Published v' . $n . '. Next review: ' . \Align\Fmt::date($next) . '.'
            . ($doc['client_id'] && $doc['portal_shared'] ? ' The client portal shows it now.' : '')
            . ($done ? ' Every required document is reviewed, so the policy review task is done.' : ''));
        redirect("/documents/$id" . (post('then') === 'sign' && $doc['client_id'] ? '?sign=1' : ''));
    }

    /** Discards the unpublished changes (kept in the history). */
    public static function discard(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::doc($id);
        $r = Publishing::discard($id, (int) post('base_version'));
        if ($r !== true) {
            flash('error', $r);
            redirect("/documents/$id");
        }
        Audit::log('document.discard', "#$id {$doc['title']}");
        flash('success', 'Unpublished changes discarded. They are kept in the history if you need them.');
        redirect("/documents/$id");
    }

    /** Archives or restores the document. */
    public static function archive(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::doc($id);
        $on = post('archived') === '1';
        $to = Publishing::archive($id, $on);
        Audit::log('document.update', "#$id status {$doc['status']} → $to");
        flash('success', $on ? 'Archived. It no longer shows in the client portal or the lists of current documents.' : 'Restored: ' . Publishing::LABELS[$to][0] . '.');
        redirect("/documents/$id");
    }
}
