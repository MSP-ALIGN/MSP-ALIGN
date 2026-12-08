<?php
declare(strict_types=1);

/**
 * 2.44.0 Answers for documents, sent to the client (Docs\ClientFields, DocumentFormController):
 *  - client_field_requests: one request per send: who it went to, the private link (its token stored as a SHA-256
 *    hash for lookup, and encrypted with the app key so the portal can link a signed-in contact to it, as compliance
 *    questions do), when it expires, and whether it is open, answered or cancelled.
 *  - client_field_answers: one row per field asked: the field key, the value Align had when it was sent (shown to the
 *    client to confirm or correct), the client's answer (or cleared = 1: "doesn't apply", the answer to be removed),
 *    and whether staff accepted or declined it. Nothing reaches the client's answers (client_document_facts) until
 *    staff accept.
 * All rows go with their client. Checks first, so the migration can safely run again after an interruption.
 */
return function (): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $has = fn(string $t) => (bool) Align\DB::value('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$t]);
    $pdo = Align\DB::pdo();
    if (!$has('client_field_requests')) {
        $pdo->exec("CREATE TABLE client_field_requests (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            client_id INT UNSIGNED NOT NULL,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL,
            token_hash CHAR(64) NULL,
            token_enc TEXT NULL,
            expires_at DATETIME NOT NULL,
            message TEXT NULL,
            status ENUM('open','answered','cancelled') NOT NULL DEFAULT 'open',
            sent_by INT UNSIGNED NULL,
            sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            answered_at DATETIME NULL,
            UNIQUE KEY uq_cfr_token (token_hash),
            KEY idx_cfr_client (client_id, status),
            CONSTRAINT fk_cfr_client FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE CASCADE
        ) $opts");
    }
    if (!$has('client_field_answers')) {
        $pdo->exec("CREATE TABLE client_field_answers (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            request_id INT UNSIGNED NOT NULL,
            client_id INT UNSIGNED NOT NULL,
            field VARCHAR(40) NOT NULL,
            sent_value VARCHAR(500) NOT NULL DEFAULT '',
            answer VARCHAR(500) NULL,
            cleared TINYINT(1) NOT NULL DEFAULT 0,
            answered_at DATETIME NULL,
            review ENUM('waiting','accepted','declined') NOT NULL DEFAULT 'waiting',
            reviewed_by INT UNSIGNED NULL,
            reviewed_at DATETIME NULL,
            UNIQUE KEY uq_cfa_field (request_id, field),
            KEY idx_cfa_client (client_id, review),
            CONSTRAINT fk_cfa_request FOREIGN KEY (request_id) REFERENCES client_field_requests (id) ON DELETE CASCADE,
            CONSTRAINT fk_cfa_client FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE CASCADE
        ) $opts");
    }
};
