<?php
declare(strict_types=1);

/**
 * 2.57.0 The checklist where each control saves itself:
 *  - client_control_history: every change to a control's answer, with who and what made it (Compliance\Answers). Kept for
 *    good: it goes only with its client, so a control or framework removed later keeps its past (ref and framework name are
 *    copied). It starts empty: earlier changes weren't recorded.
 *  - control_proofs: a control's proofs, documents of the client and web links (Compliance\Proofs). The document each answer
 *    links today becomes its first proof; client_control_status.document_id stays, as the main one.
 *  - roadmap_item_controls: the controls a roadmap project fixes.
 * Safe to run again: tables are made only when missing, and copying skips what is there.
 */
return function (): void {
    $db = Align\DB::pdo();
    $db->exec("CREATE TABLE IF NOT EXISTS client_control_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NOT NULL,
        control_id INT UNSIGNED NOT NULL,
        framework VARCHAR(190) NOT NULL,
        ref VARCHAR(40) NULL,
        source VARCHAR(20) NOT NULL,
        detail VARCHAR(190) NULL,
        user_id INT UNSIGNED NULL,
        user_name VARCHAR(190) NULL,
        changes MEDIUMTEXT NOT NULL,
        at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_cch_control (client_id, control_id, id),
        CONSTRAINT fk_cch_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS control_proofs (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NOT NULL,
        control_id INT UNSIGNED NOT NULL,
        document_id INT UNSIGNED NULL,
        url VARCHAR(2000) NULL,
        label VARCHAR(190) NULL,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_control_proofs (client_id, control_id, document_id),
        KEY idx_cp_document (document_id),
        KEY idx_cp_control (control_id),
        CONSTRAINT fk_cp_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
        CONSTRAINT fk_cp_control FOREIGN KEY (control_id) REFERENCES compliance_controls(id) ON DELETE CASCADE,
        CONSTRAINT fk_cp_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS roadmap_item_controls (
        roadmap_item_id INT UNSIGNED NOT NULL,
        control_id INT UNSIGNED NOT NULL,
        settled_at DATETIME NULL,
        PRIMARY KEY (roadmap_item_id, control_id),
        KEY idx_ric_control (control_id),
        CONSTRAINT fk_ric_item FOREIGN KEY (roadmap_item_id) REFERENCES roadmap_items(id) ON DELETE CASCADE,
        CONSTRAINT fk_ric_control FOREIGN KEY (control_id) REFERENCES compliance_controls(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    Align\DB::run('INSERT IGNORE INTO control_proofs (client_id, control_id, document_id, created_by, created_at)
        SELECT s.client_id, s.control_id, s.document_id, s.updated_by, s.updated_at FROM client_control_status s
        JOIN documents d ON d.id = s.document_id AND d.client_id = s.client_id');
};
