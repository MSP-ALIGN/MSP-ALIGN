<?php
declare(strict_types=1);

/**
 * 2.60.0 Yearly reviews and audits:
 *  - compliance_reviews: a client's reviews of a framework. While open, compliance_review_items says which controls were looked at
 *    (Compliance\Reviews). A finished one holds its own copy of every answer (snapshot) and is kept until its client is deleted,
 *    also when the framework is removed.
 *  - control_slips: Met answers whose automatic check fails now, and for how many nights (Compliance\Drift).
 *  - compliance_packages: audit packages made for download (Compliance\Package); the files are deleted after 7 days.
 *  - client_control_status.response: what an auditor reads. control_proofs.checked_at: when somebody said a proof is still current.
 * Safe to run again: only what is missing is added, and nothing is changed or deleted.
 */
return function (): void {
    $db = Align\DB::pdo();
    $has = fn(string $t, string $c): bool => (bool) Align\DB::value('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]);
    $db->exec("CREATE TABLE IF NOT EXISTS compliance_reviews (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NOT NULL,
        framework_id INT UNSIGNED NULL,
        framework VARCHAR(190) NOT NULL,
        name VARCHAR(100) NOT NULL,
        status ENUM('open','finished') NOT NULL DEFAULT 'open',
        due_date DATE NULL,
        lead_id INT UNSIGNED NULL,
        lead_name VARCHAR(190) NULL,
        started_by INT UNSIGNED NULL,
        started_name VARCHAR(190) NULL,
        started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        finished_by INT UNSIGNED NULL,
        finished_name VARCHAR(190) NULL,
        finished_at DATETIME NULL,
        note TEXT NULL,
        score TINYINT UNSIGNED NULL,
        score_label VARCHAR(30) NULL,
        unchecked INT UNSIGNED NOT NULL DEFAULT 0,
        snapshot LONGTEXT NULL,
        snapshot_hash CHAR(64) NULL,
        portal_shared TINYINT(1) NOT NULL DEFAULT 0,
        KEY idx_crv_client (client_id, framework_id, status),
        KEY idx_crv_framework (framework_id),
        CONSTRAINT fk_crv_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
        CONSTRAINT fk_crv_framework FOREIGN KEY (framework_id) REFERENCES compliance_frameworks(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS compliance_review_items (
        review_id INT UNSIGNED NOT NULL,
        control_id INT UNSIGNED NOT NULL,
        how ENUM('confirmed','changed') NOT NULL,
        user_id INT UNSIGNED NULL,
        user_name VARCHAR(190) NULL,
        at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (review_id, control_id),
        KEY idx_cri_control (control_id),
        CONSTRAINT fk_cri_review FOREIGN KEY (review_id) REFERENCES compliance_reviews(id) ON DELETE CASCADE,
        CONSTRAINT fk_cri_control FOREIGN KEY (control_id) REFERENCES compliance_controls(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS control_slips (
        client_id INT UNSIGNED NOT NULL,
        control_id INT UNSIGNED NOT NULL,
        nights SMALLINT UNSIGNED NOT NULL DEFAULT 1,
        first_on DATE NOT NULL,
        last_on DATE NOT NULL,
        measured_at DATETIME NULL,
        what VARCHAR(500) NOT NULL,
        ok_by INT UNSIGNED NULL,
        ok_at DATETIME NULL,
        PRIMARY KEY (client_id, control_id),
        KEY idx_csl_control (control_id),
        CONSTRAINT fk_csl_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
        CONSTRAINT fk_csl_control FOREIGN KEY (control_id) REFERENCES compliance_controls(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS compliance_packages (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NOT NULL,
        framework_id INT UNSIGNED NULL,
        framework VARCHAR(190) NOT NULL,
        review_id INT UNSIGNED NULL,
        notes TINYINT(1) NOT NULL DEFAULT 0,
        status ENUM('making','ready','deleted') NOT NULL DEFAULT 'making',
        file_name VARCHAR(60) NULL,
        file_size BIGINT UNSIGNED NULL,
        left_out TEXT NULL,
        created_by INT UNSIGNED NULL,
        created_name VARCHAR(190) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ready_at DATETIME NULL,
        downloads INT UNSIGNED NOT NULL DEFAULT 0,
        KEY idx_cpk_client (client_id, id),
        CONSTRAINT fk_cpk_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
        CONSTRAINT fk_cpk_framework FOREIGN KEY (framework_id) REFERENCES compliance_frameworks(id) ON DELETE SET NULL,
        CONSTRAINT fk_cpk_review FOREIGN KEY (review_id) REFERENCES compliance_reviews(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$has('client_control_status', 'response')) {
        $db->exec('ALTER TABLE client_control_status ADD COLUMN response TEXT NULL AFTER evidence');
    }
    if (!$has('control_proofs', 'checked_at')) {
        $db->exec('ALTER TABLE control_proofs ADD COLUMN checked_at DATETIME NULL');
    }
};
