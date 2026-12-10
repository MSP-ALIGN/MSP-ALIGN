<?php
declare(strict_types=1);

/**
 * 2.47.0 Folds the separate draft copies into their documents. Before 2.47.0, "Make a draft with the update" and
 * "Update with AI" on an Active document made a Draft copy ("… (draft date)" / "… (AI draft date)", linked by
 * documents.ai_source_id). From 2.47.0 a written document has its own working draft (migration 108, Docs\Publishing),
 * so each document's newest Draft copy becomes that document's draft:
 *  - only when the document is a written one that is Published or Draft, of the same client, and has no unpublished
 *    changes of its own (anything else is left as it is: an uploaded file's copy stays a separate document);
 *  - the document keeps its published text (a document from before 2.47.0 gets it first, like Publishing::freeze);
 *    its draft before is saved in its history, then the copy's text becomes the draft, with a history entry naming
 *    the copy, ready to publish;
 *  - the copy is archived (not deleted: its history stays), with a history entry saying where it went.
 * Older copies of the same document are left as they are. Each copy is folded in its own transaction and a document
 * already folded (its "Before the draft copy #…" history entry) is skipped, so the migration can safely run again
 * after an interruption.
 */
return function (): void {
    $copies = Align\DB::all("SELECT c.id, c.ai_source_id, c.title, c.body_html, c.version, c.template_id, c.updated_by
        FROM documents c JOIN documents s ON s.id = c.ai_source_id AND s.client_id = c.client_id
        WHERE c.kind = 'page' AND c.status = 'draft' AND s.kind = 'page' AND s.status IN ('active', 'draft')
          AND (s.published_html IS NULL OR s.published_html = s.body_html)
          AND NOT EXISTS (SELECT 1 FROM document_versions v WHERE v.document_id = s.id AND v.note LIKE 'Before the draft copy #%')
        ORDER BY c.id DESC");
    $seen = [];
    foreach ($copies as $c) {
        $sid = (int) $c['ai_source_id'];
        if (isset($seen[$sid])) {
            continue; // an older copy of a document already folded
        }
        $seen[$sid] = true;
        Align\DB::transaction(function () use ($c, $sid) {
            $s = Align\DB::one("SELECT * FROM documents WHERE id = ? AND kind = 'page' AND status IN ('active', 'draft') FOR UPDATE", [$sid]);
            $copy = Align\DB::one("SELECT id FROM documents WHERE id = ? AND status = 'draft' FOR UPDATE", [(int) $c['id']]);
            $folded = Align\DB::value("SELECT 1 FROM document_versions WHERE document_id = ? AND note LIKE 'Before the draft copy #%' LIMIT 1", [$sid]);
            if (!$s || !$copy || $folded || ($s['published_html'] !== null && $s['published_html'] !== $s['body_html'])) {
                return;
            }
            $by = $c['updated_by'] !== null ? (int) $c['updated_by'] : null;
            Align\DB::run("UPDATE documents SET published_html = body_html, published_version = GREATEST(published_version, 1), published_at = COALESCE(published_at, updated_at),
                published_by = COALESCE(published_by, updated_by) WHERE id = ? AND status = 'active' AND published_html IS NULL", [$sid]);
            Align\DB::insert('document_versions', ['document_id' => $sid, 'version' => (int) $s['version'], 'title' => $s['title'], 'body_html' => $s['body_html'],
                'note' => 'Before the draft copy #' . (int) $c['id'] . ' was folded in', 'kind' => 'manual', 'saved_by' => $by]);
            $v = (int) $s['version'] + 1;
            Align\DB::run('UPDATE documents SET body_html = ?, template_id = COALESCE(?, template_id), version = ?, updated_at = NOW() WHERE id = ?',
                [$c['body_html'], $c['template_id'], $v, $sid]);
            Align\DB::insert('document_versions', ['document_id' => $sid, 'version' => $v, 'title' => $s['title'], 'body_html' => $c['body_html'],
                'note' => mb_substr('The draft copy #' . (int) $c['id'] . ' (' . $c['title'] . ') is now this draft: publish it when it\'s ready', 0, 255), 'kind' => 'manual', 'saved_by' => $by]);
            Align\DB::run("UPDATE documents SET status = 'archived', version = version + 1, updated_at = NOW() WHERE id = ?", [(int) $c['id']]);
            Align\DB::insert('document_versions', ['document_id' => (int) $c['id'], 'version' => (int) $c['version'] + 1, 'title' => $c['title'], 'body_html' => $c['body_html'],
                'note' => 'Archived: its text is now the draft of #' . $sid . ' (' . mb_substr((string) $s['title'], 0, 120) . ')', 'kind' => 'manual', 'saved_by' => $by]);
        });
    }
};
