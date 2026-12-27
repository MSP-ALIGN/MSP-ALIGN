<?php
declare(strict_types=1);

/**
 * 2.53.0 meeting_decisions: what was decided about a client's project in a meeting (Meetings\Decisions): approved, declined
 * or later, who recorded it and when, and what Undo puts back (the quarter before and the one the approval set, and the
 * line "later" added to the description). The meeting's own record: what happens to the project afterwards doesn't
 * change it. It goes when the meeting or the project is deleted. Safe to run again after an interruption.
 */
return function (): void {
    Align\DB::pdo()->exec("CREATE TABLE IF NOT EXISTS meeting_decisions (
        meeting_id INT UNSIGNED NOT NULL,
        roadmap_item_id INT UNSIGNED NOT NULL,
        client_id INT UNSIGNED NOT NULL,
        decision ENUM('approved','declined','later') NOT NULL,
        decided_at DATETIME NOT NULL,
        decided_by INT UNSIGNED NULL,
        was_quarter DATE NULL,
        set_quarter DATE NULL,
        line VARCHAR(190) NULL,
        PRIMARY KEY (meeting_id, roadmap_item_id),
        KEY idx_md_item (roadmap_item_id),
        CONSTRAINT fk_md_meeting FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
        CONSTRAINT fk_md_item FOREIGN KEY (roadmap_item_id) REFERENCES roadmap_items(id) ON DELETE CASCADE,
        CONSTRAINT fk_md_user FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
