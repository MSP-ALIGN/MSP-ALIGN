<?php
declare(strict_types=1);

namespace Align\Docs;

use Align\Auth;
use Align\DB;

/**
 * 2.47.0 A written document's published text and draft.
 *
 * The editor saves to the draft (documents.body_html). What the client portal, printouts, signing and
 * acknowledging use is the published text (documents.published_html), which only changes when someone presses
 * Publish: it then becomes the draft as it is, the published version goes up by one (v1, v2 …), the next review date
 * moves on (Overview::nextReview), and the history keeps a "Published vN" entry with the note. Status follows:
 * 'draft' until the first publish, 'active' (Published) after it, 'archived' when put away (restoring it goes back to
 * Published, or Draft if it was never published). Discard changes puts the draft back to the published text.
 * Uploaded files (kind 'file') have no draft: a new file is live at once, as before.
 *
 * A row with status Active but no published text (written before this release, or inserted directly) is treated as
 * published with its current text; freeze() records that before anything changes the draft, so the live text never
 * moves with the editor.
 *
 * Security assumptions: the controller (DocumentPublishController) has checked the role (tech or admin) and that
 * the document exists; every write locks the row and checks the state it read, so a publish can't race an autosave
 * (base_version must still be the version the person saw). The note is plain text, capped, escaped where shown.
 */
final class Publishing
{
    /** [label, Bootstrap colour] for each status, as people see it (the stored values stay draft/active/archived). */
    public const LABELS = ['draft' => ['Draft', 'secondary'], 'active' => ['Published', 'success'], 'archived' => ['Archived', 'secondary']];

    /** The text the client and signers see: the published text, or the draft for a document never published. */
    public static function live(array $doc): string
    {
        return (string) (($doc['kind'] ?? 'page') === 'page' && ($doc['published_html'] ?? null) !== null ? $doc['published_html'] : ($doc['body_html'] ?? ''));
    }

    /** Whether the draft differs from the published text (an Active written document only). */
    public static function pending(array $doc): bool
    {
        if (isset($doc['is_pending'])) { // 2.58.0 a list asked the database, without the texts
            return (bool) $doc['is_pending'];
        }
        return ($doc['kind'] ?? 'page') === 'page' && ($doc['status'] ?? '') === 'active'
            && ($doc['published_html'] ?? null) !== null && (string) $doc['body_html'] !== (string) $doc['published_html'];
    }

    /** The published version people see ("v3"): 0 for a draft never published; an uploaded file's upload count. */
    public static function number(array $doc): int
    {
        if (($doc['kind'] ?? 'page') === 'file') {
            return (int) $doc['version'];
        }
        return (int) ($doc['published_version'] ?? 0) ?: (($doc['status'] ?? '') === 'draft' ? 0 : 1);
    }

    /** The status as people see it: "Draft", "Published v3", "Published v3 · unpublished changes", "Archived". */
    public static function label(array $doc): string
    {
        $s = (string) ($doc['status'] ?? 'draft');
        if ($s === 'active') {
            return 'Published' . (($doc['kind'] ?? 'page') === 'page' ? ' v' . self::number($doc) : '') . (self::pending($doc) ? ' · unpublished changes' : '');
        }
        return self::LABELS[$s][0] ?? 'Draft';
    }

    /**
     * Records the current text as published for an Active written document that has none yet (see the class note).
     * Only Active: an archived one may never have been published (the migration recorded those from before).
     * Call it, inside the caller's transaction where there is one, before anything writes the draft.
     */
    public static function freeze(int $id): void
    {
        DB::run("UPDATE documents SET published_html = body_html, published_version = GREATEST(published_version, 1), published_at = COALESCE(published_at, updated_at),
            published_by = COALESCE(published_by, updated_by) WHERE id = ? AND kind = 'page' AND status = 'active' AND published_html IS NULL", [$id]);
    }

    /**
     * Publishes the draft: [true, the published version, the next review date, whether the policy review task
     * was done] or [false, a sentence for the person]. $base: the version the person was looking at (someone saving
     * since means they publish what they haven't seen, so it's refused). $note: what changed (optional). (2.58.0) $review: this was
     * the full review, so the next one moves on; the first publish always counts as one. The effective date and version the
     * template asked for are filled in (Stamp).
     */
    public static function publish(int $id, int $base, string $note, bool $review = false): array
    {
        $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $note)), 0, 200);
        $out = DB::transaction(function () use ($id, $base, $note, &$review) {
            self::freeze($id);
            $doc = DB::one('SELECT * FROM documents WHERE id = ? FOR UPDATE', [$id]);
            if (!$doc || $doc['kind'] !== 'page') {
                return [false, 'Only a written document can be published.'];
            }
            if ($doc['status'] === 'archived') {
                return [false, 'Restore it from the archive before publishing.'];
            }
            if ((int) $doc['version'] !== $base) {
                return [false, 'Someone changed this document since you opened it. Look over their changes, then publish.'];
            }
            if ($doc['status'] === 'active' && !self::pending($doc)) {
                return [false, 'There are no changes to publish.'];
            }
            if (trim(Html::excerpt((string) $doc['body_html'])) === '') {
                return [false, 'The document is empty.'];
            }
            $n = (int) $doc['published_version'] + 1;
            $review = $review || $doc['status'] === 'draft';
            $next = $review ? Overview::nextReview($doc['client_id'] ? (int) $doc['client_id'] : null) : $doc['review_due'];
            $body = Stamp::publish((string) $doc['body_html'], $n);
            DB::run("UPDATE documents SET body_html = ?, published_html = ?, published_version = ?, published_at = NOW(), published_by = ?, status = 'active', review_due = ?,
                version = version + 1, updated_by = ?, updated_at = NOW() WHERE id = ?", [$body, $body, $n, Auth::id(), $next, Auth::id(), $id]);
            $fresh = DB::one('SELECT * FROM documents WHERE id = ?', [$id]);
            Documents::snapshot($fresh, 'publish', 'Published v' . $n . ($note !== '' ? ': ' . $note : ''));
            DB::run("UPDATE document_versions SET pub_version = ? WHERE document_id = ? AND kind = 'publish' ORDER BY id DESC LIMIT 1", [$n, $id]);
            return [true, $n, $next, $fresh];
        });
        if (!$out[0]) {
            return $out;
        }
        $done = $review && $out[3]['client_id'] ? Overview::reviewDone($out[3]) : false;
        return [true, $out[1], $out[2], $done];
    }

    /**
     * Puts the draft back to the published text: true, or a sentence for the person. The draft is kept in
     * the history first, so nothing typed is lost.
     */
    public static function discard(int $id, int $base): true|string
    {
        return DB::transaction(function () use ($id, $base) {
            self::freeze($id);
            $doc = DB::one('SELECT * FROM documents WHERE id = ? FOR UPDATE', [$id]);
            if (!$doc || !self::pending($doc)) {
                return 'There are no unpublished changes to discard.';
            }
            if ((int) $doc['version'] !== $base) {
                return 'Someone changed this document since you opened it. Look over their changes first.';
            }
            Documents::snapshot($doc, 'manual', 'Unpublished changes discarded (kept here)');
            DB::run('UPDATE documents SET body_html = published_html, version = version + 1, updated_by = ?, updated_at = NOW() WHERE id = ?', [Auth::id(), $id]);
            return true;
        });
    }

    /** Archives the document, or (false) restores it: Published again, or Draft if it was never published. Returns the new status. */
    public static function archive(int $id, bool $on): string
    {
        return DB::transaction(function () use ($id, $on) {
            self::freeze($id);
            $doc = DB::one('SELECT * FROM documents WHERE id = ? FOR UPDATE', [$id]);
            if (!$doc) {
                return '';
            }
            $to = $on ? 'archived' : ((($doc['kind'] ?? 'page') === 'file' || (int) $doc['published_version'] > 0) ? 'active' : 'draft');
            DB::run('UPDATE documents SET status = ?, version = version + 1, updated_by = ?, updated_at = NOW() WHERE id = ?', [$to, Auth::id(), $id]);
            return $to;
        });
    }
}
