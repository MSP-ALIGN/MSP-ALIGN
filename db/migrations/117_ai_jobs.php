<?php
declare(strict_types=1);

/**
 * 2.59.0 AI works in the background (Align\Ai\Jobs):
 *  - ai_jobs: one row per piece of AI work somebody started (a compliance review, a draft, an update, a document to read): what to do
 *    (params: ids and choices, never a document's text), how far it is, and where its result is. Finished ones go after 30 days.
 *  - ai_reviews and ai_documents get the status "reading": started, with its files kept, and nothing to check yet. ai_reviews also
 *    keeps which documents were picked (docs) and how many were read (read_n), so a stopped review goes on where it was.
 *  - ai_reviews.applied: which history entry each saved answer is, so a whole review can be undone.
 *  - documents.pages: a PDF's pages, counted the first time they're needed, to say beforehand what reading it may cost.
 * Safe to run again: everything is checked first, and nothing is deleted.
 */
return function (): void {
    $db = Align\DB::pdo();
    $col = fn(string $t, string $c) => (string) Align\DB::value('SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]);
    $db->exec("CREATE TABLE IF NOT EXISTS ai_jobs (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NULL,
        kind VARCHAR(20) NOT NULL,
        title VARCHAR(255) NOT NULL,
        params TEXT NOT NULL,
        status ENUM('queued','running','done','failed','cancelled') NOT NULL DEFAULT 'queued',
        progress VARCHAR(190) NULL,
        message TEXT NULL,
        url VARCHAR(255) NULL,
        back_url VARCHAR(255) NULL,
        tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
        cancel TINYINT(1) NOT NULL DEFAULT 0,
        in_page TINYINT(1) NOT NULL DEFAULT 0,
        user_id INT UNSIGNED NULL,
        user_name VARCHAR(190) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        run_after DATETIME NULL,
        started_at DATETIME NULL,
        beat_at DATETIME NULL,
        finished_at DATETIME NULL,
        seen_at DATETIME NULL,
        KEY idx_ai_jobs_status (status, run_after),
        KEY idx_ai_jobs_user (user_id, id),
        KEY idx_ai_jobs_client (client_id, id),
        CONSTRAINT fk_ai_jobs_client FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE CASCADE,
        CONSTRAINT fk_ai_jobs_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach (['ai_reviews', 'ai_documents'] as $t) {
        if (!str_contains($col($t, 'status'), "'reading'")) {
            $db->exec("ALTER TABLE $t MODIFY status ENUM('review','applied','discarded','reading') NOT NULL DEFAULT 'review'");
        }
    }
    if ($col('ai_reviews', 'docs') === '') {
        $db->exec('ALTER TABLE ai_reviews ADD COLUMN docs TEXT NULL AFTER frameworks, ADD COLUMN read_n SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER docs');
    }
    if ($col('ai_reviews', 'applied') === '') {
        $db->exec('ALTER TABLE ai_reviews ADD COLUMN applied TEXT NULL AFTER summary');
    }
    if ($col('documents', 'pages') === '') {
        $db->exec('ALTER TABLE documents ADD COLUMN pages SMALLINT UNSIGNED NULL AFTER file_hash');
    }
};
