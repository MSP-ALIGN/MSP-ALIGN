<?php
declare(strict_types=1);

/**
 * 2.47.0 Published text and working draft (Docs\Publishing):
 *  - documents.published_html: the text the client portal, printouts, signing and acknowledging use; body_html is the
 *    working draft the editor saves to. NULL until a written document is first published.
 *  - documents.published_version: 1, 2, 3 … each time it's published (0: never); published_at, published_by.
 *  - document_versions.pub_version and kind 'publish': the history entry each publish leaves.
 * A signature or acknowledgment request's doc_version is, from 2.47.0, the published version it was sent for.
 * Existing written documents that are Active or Archived become published version 1 with their current text, so
 * nothing the client sees changes; drafts stay unpublished. Uploaded files don't use these columns.
 * Checks first, so the migration can safely run again after an interruption. The Migrator records it once done, so the
 * backfill below only runs before the 2.47.0 code is in use (no document can yet be archived without being published).
 */
return function (): void {
    $col = fn(string $t, string $c) => (bool) Align\DB::value('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]);
    $pdo = Align\DB::pdo();
    if (!$col('documents', 'published_html')) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN published_html MEDIUMTEXT NULL AFTER body_html');
    }
    if (!$col('documents', 'published_version')) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN published_version INT UNSIGNED NOT NULL DEFAULT 0 AFTER published_html,
            ADD COLUMN published_at DATETIME NULL AFTER published_version, ADD COLUMN published_by INT UNSIGNED NULL AFTER published_at');
    }
    if (!$col('document_versions', 'pub_version')) {
        $pdo->exec('ALTER TABLE document_versions ADD COLUMN pub_version INT UNSIGNED NULL AFTER version');
    }
    $type = (string) Align\DB::value("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'document_versions' AND column_name = 'kind'");
    if (!str_contains($type, "'publish'")) {
        $pdo->exec("ALTER TABLE document_versions MODIFY kind ENUM('auto','manual','restore','created','upload','publish') NOT NULL DEFAULT 'auto'");
    }
    // What the client sees today is published version 1
    $pdo->exec("UPDATE documents SET published_html = body_html, published_version = 1, published_at = updated_at, published_by = updated_by
        WHERE kind = 'page' AND status IN ('active', 'archived') AND published_html IS NULL");
};
