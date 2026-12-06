<?php
declare(strict_types=1);

/**
 * 2.43.0 Sign in with Microsoft 365 (Sso\Sso, Sso\SignIn, Sso\Status). Each staff account can be linked to one
 * Microsoft 365 account in the MSP's own tenant:
 *  - m365_oid: the account's object id in Entra (a GUID, never reused), set at the person's first Microsoft sign-in.
 *    Unique, so one Microsoft account can't sign in to two Align accounts.
 *  - m365_upn: the sign-in name Microsoft last gave (shown to admins only).
 *  - m365_linked_at: when it was linked.
 *  - m365_checked_at: the last time Microsoft confirmed the account is enabled (a sign-in or a status check).
 *  - m365_check_tried_at: the last time a status check started, so a slow or failing Microsoft is asked at most once
 *    a minute per person, and two requests never check the same person at once.
 *  - m365_blocked_at / m365_block_reason: when a check found the account blocked (sign-in disabled) or deleted in
 *    Microsoft 365, and which. Cleared when Microsoft shows it enabled again.
 *  - m365_revoked_after: Microsoft's signInSessionsValidFromDateTime ("Revoke sessions" in Entra): Align sessions
 *    that started before it end.
 *
 * Checks first, so the migration can safely run again after an interruption; a second run changes nothing.
 */
return function (): void {
    $db = Align\DB::pdo();
    $col = fn(string $c) => (bool) Align\DB::value('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = \'users\' AND column_name = ?', [$c]);
    if (!$col('m365_oid')) {
        $db->exec('ALTER TABLE users ADD COLUMN m365_oid CHAR(36) NULL, ADD COLUMN m365_upn VARCHAR(255) NULL, ADD COLUMN m365_linked_at DATETIME NULL,
            ADD COLUMN m365_checked_at DATETIME NULL, ADD COLUMN m365_check_tried_at DATETIME NULL, ADD COLUMN m365_blocked_at DATETIME NULL,
            ADD COLUMN m365_block_reason VARCHAR(20) NULL, ADD COLUMN m365_revoked_after DATETIME NULL');
    }
    if (!Align\DB::value("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'users' AND index_name = 'users_m365_oid'")) {
        $db->exec('CREATE UNIQUE INDEX users_m365_oid ON users (m365_oid)');
    }
};
