<?php
declare(strict_types=1);

/**
 * 2.52.0 One work list (Workflow\WorkList, Workflow\ActionItems):
 *  - action_items: work people write down themselves, with an optional client, owner and due date. Open until done_at is
 *    set. meeting_id is for the meeting it came from (used from 2.53.0). A client's items go with the client; an owner's
 *    are kept when the account is deleted, with no owner. Staff only: nothing in the client portal reads them.
 *  - work_states: who took on, or snoozed, an item Align finds itself (a failed backup, a renewal). item_key names the
 *    item, the same each time it's found; role is the lowest role that sees it. snooze_tone and snooze_count are how bad
 *    it was when snoozed, so it can come back early when it gets worse. gone_at: when it was first no longer found; a
 *    day later the row is deleted, so a problem that returns starts fresh.
 *  - users.work_view: the To do view each person last used (all, mine, none). NULL: all.
 * Nothing existing changes. Checks first, so it can safely run again after an interruption.
 */
return function (): void {
    $db = Align\DB::pdo();
    $db->exec("CREATE TABLE IF NOT EXISTS action_items (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NULL,
        meeting_id INT UNSIGNED NULL,
        title VARCHAR(255) NOT NULL,
        notes TEXT NULL,
        owner_id INT UNSIGNED NULL,
        owner_at DATETIME NULL,
        owner_by INT UNSIGNED NULL,
        due_date DATE NULL,
        snooze_until DATE NULL,
        snoozed_by INT UNSIGNED NULL,
        done_at DATETIME NULL,
        done_by INT UNSIGNED NULL,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY k_action_open (done_at, due_date),
        CONSTRAINT fk_action_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
        CONSTRAINT fk_action_meeting FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE SET NULL,
        CONSTRAINT fk_action_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS work_states (
        item_key VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
        role VARCHAR(10) NOT NULL DEFAULT 'viewer',
        owner_id INT UNSIGNED NULL,
        owner_at DATETIME NULL,
        owner_by INT UNSIGNED NULL,
        snooze_until DATE NULL,
        snooze_tone VARCHAR(5) NULL,
        snooze_count INT UNSIGNED NULL,
        snoozed_by INT UNSIGNED NULL,
        gone_at DATETIME NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_work_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!Align\DB::value("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'work_view'")) {
        $db->exec('ALTER TABLE users ADD COLUMN work_view VARCHAR(5) NULL AFTER notify_scope');
    }
};
