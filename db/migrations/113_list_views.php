<?php
declare(strict_types=1);

/**
 * 2.54.0 list_views: the views a person saved of a list (Lists\Views): its filters, search and sort (a query string) and the
 * extra columns shown. Private to that person; they go with the account. Safe to run again after an interruption.
 */
return function (): void {
    Align\DB::pdo()->exec("CREATE TABLE IF NOT EXISTS list_views (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        list VARCHAR(20) NOT NULL,
        name VARCHAR(80) NOT NULL,
        query TEXT NOT NULL,
        cols VARCHAR(190) NULL,
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_list_views (user_id, list, name),
        CONSTRAINT fk_list_views_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
