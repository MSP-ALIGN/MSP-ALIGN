<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\Docs\Documents;
use Align\DB;
use Align\Docs\Publishing;
use Align\Docs\Signing;
use Align\View;

/**
 * 2.47.0 Publishing a written document's draft (Docs\Publishing), and archiving.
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
        $r = Publishing::publish($id, (int) post('base_version'), (string) post('note'), post('review') === '1');
        if (!$r[0]) {
            flash('error', $r[1]);
            redirect("/documents/$id");
        }
        [, $n, $next, $done] = $r;
        Audit::log('document.publish', "#$id {$doc['title']} v$n" . (trim((string) post('note')) !== '' ? ': ' . mb_substr(trim((string) post('note')), 0, 200) : ''));
        // 2.58.0 sharing is asked each time it isn't shared yet; a request still out for an older version can be replaced
        $share = (bool) $doc['client_id'] && (post('ask_share') === '1' ? post('share') === '1' : $doc['portal_shared'] || post('share') === '1');
        if ($share !== (bool) $doc['portal_shared']) {
            DB::run('UPDATE documents SET portal_shared = ? WHERE id = ?', [(int) $share, $id]);
            Audit::log('document.portal_' . ($share ? 'shared' : 'hidden'), $doc['title']);
        }
        $sent = '';
        if (post('replace') === '1' && ($old = Signing::open($id))) {
            $sent = self::replace($id, $old);
            $_POST['then'] = '';
        }
        flash('success', 'Published v' . $n . '.' . ($next ? ' Next review: ' . \Align\Fmt::date($next) . '.' : '') . $sent
            . ($share ? ' The client portal shows it now.' : '')
            . ($done ? ' Every required document is reviewed, so the policy review task is done.' : ''));
        redirect("/documents/$id" . (post('then') === 'sign' && $doc['client_id'] ? '?sign=1' : ($doc['client_id'] && \Align\Ai\Ai::usable('compliance') ? '?published=1' : '')));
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

    /** Sends the version just published to the people of request $old and cancels that one: a sentence for the message. The old one stays when the new one can't be sent. */
    private static function replace(int $id, array $old): string
    {
        $links = fn() => empty($_SESSION['doclinks_once'][$id]) ? '' : ' Copy the new links below and send them yourself: nothing was emailed.';
        try {
            $doc = self::doc($id);
            if ($p = Signing::problem($doc)) {
                throw new \InvalidArgumentException($p);
            }
            Signing::again($doc, $old);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $made = Signing::open($id);
            return ($made && (int) $made['id'] > (int) $old['id'] ? ' The new version\'s signature request was made, but not everyone may have been emailed: ' : ' The new version was not sent for signature: ')
                . safe_error($e) . ' The earlier request is still open.';
        }
        return Signing::cancel($old, 'Replaced by a newer version')
            ? ' It was sent for signature in place of the earlier version.' . $links()
            : ' It was sent for signature. The earlier version was finished meanwhile, so that one is kept too.' . $links();
    }

    /** Archives or restores the document. (2.58.0) cancel_sign=1 also cancels a signature request that's still open. */
    public static function archive(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::doc($id);
        $on = post('archived') === '1';
        $to = Publishing::archive($id, $on);
        if ($on && post('cancel_sign') === '1' && ($r = Signing::open($id))) {
            Signing::cancel($r, 'The document was archived');
        }
        Audit::log('document.update', "#$id status {$doc['status']} → $to");
        flash('success', $on ? 'Archived. It no longer shows in the client portal or the lists of current documents.' : 'Restored: ' . Publishing::LABELS[$to][0] . '.');
        redirect("/documents/$id");
    }
}
