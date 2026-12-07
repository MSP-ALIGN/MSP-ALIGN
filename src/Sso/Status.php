<?php
declare(strict_types=1);

namespace Align\Sso;

use Align\Audit;
use Align\DB;
use Align\M365\Entra;
use Align\M365\M365Exception;

/**
 * 2.43.0 Keeps Align in step with Microsoft 365 while Microsoft sign-in is on: an account blocked from signing in or
 * deleted in Microsoft 365 can't use Align either, and "Revoke sessions" in Entra ends the person's Align sessions.
 *
 *  - While someone uses Align, Auth::user() calls sessionProblem() on each request: their account is asked about at
 *    most every CHECK_SECONDS (5 minutes), one Graph request (GET /users/{oid}) shared by all their sessions.
 *  - Every few minutes the mail timer runs sweep(), which asks about every linked account not checked lately, so idle
 *    sessions end too and the Users page shows who is blocked.
 *  - A blocked or deleted account: the user's sessions end (session_version, Auth::revokeSessions), it's marked
 *    m365_blocked_at with the reason, audited, and admins get a security alert. When Microsoft shows it enabled
 *    again it's unmarked and the person can sign in with Microsoft again; nothing to undo in Align.
 *  - When Microsoft can't be asked (outage, throttling), a session keeps working for GRACE_SECONDS (30 minutes)
 *    after the last good answer, then has to sign in again (which Microsoft itself only allows for enabled accounts).
 *    A failing Microsoft is asked at most every RETRY_SECONDS per person.
 * The break-glass admin isn't linked and isn't checked (it's for when Microsoft can't be used).
 *
 * Security assumptions: user rows come from the database; the oid was set from a verified id token (SignIn). What
 * Graph answers is remote data: only accountEnabled (a boolean), signInSessionsValidFromDateTime (a date) and the
 * UPN (an email, cut) are read. The claim on m365_check_tried_at is one atomic UPDATE, so parallel requests don't
 * all ask Microsoft.
 */
final class Status
{
    public const CHECK_SECONDS = 300;
    public const GRACE_SECONDS = 1800;
    public const RETRY_SECONDS = 60;
    /** Seconds a person's request waits for Microsoft before carrying on (the grace period covers a slow answer). */
    private const REQUEST_TIMEOUT = 5;

    /**
     * Why this signed-in session must end, or null. $u is the user's row (Auth::user()), $session the session array.
     * Only called while Microsoft sign-in is on. Ends (returns a message for) a session that:
     *  - isn't a Microsoft sign-in, unless it's the break-glass admin's (password sessions from before it was on);
     *  - belongs to an account Microsoft has blocked or deleted, or whose sessions were revoked in Entra after this
     *    session started;
     *  - couldn't be confirmed with Microsoft for longer than GRACE_SECONDS.
     * May ask Microsoft (check()) when the account wasn't checked in the last CHECK_SECONDS.
     */
    public static function sessionProblem(array $u, array $session): ?string
    {
        $bg = Sso::breakGlassId();
        if ($bg !== null && (int) $u['id'] === $bg) {
            return null;
        }
        $oid = (string) ($u['m365_oid'] ?? '');
        if ($oid === '' || !hash_equals($oid, (string) ($session['sso_oid'] ?? ''))) {
            return 'Your organization signs in with Microsoft 365. Sign in with Microsoft to continue.';
        }
        $checked = $u['m365_checked_at'] ? (int) strtotime((string) $u['m365_checked_at']) : 0;
        if (time() - $checked >= self::CHECK_SECONDS && $u['m365_blocked_at'] === null) {
            $r = self::check($u, self::REQUEST_TIMEOUT);
            if ($r !== null) {
                $u = DB::one('SELECT * FROM users WHERE id = ?', [$u['id']]) ?? $u;
                $checked = $u['m365_checked_at'] ? (int) strtotime((string) $u['m365_checked_at']) : 0;
            }
        }
        if ($u['m365_blocked_at'] !== null) {
            return $u['m365_block_reason'] === 'deleted'
                ? 'Your Microsoft 365 account was deleted, so you were signed out of Align.'
                : 'Your Microsoft 365 account is blocked from signing in, so you were signed out of Align.';
        }
        $revoked = $u['m365_revoked_after'] ? (int) strtotime((string) $u['m365_revoked_after']) : 0;
        if ($revoked > 0 && $revoked > (int) ($session['login_at'] ?? 0)) {
            return 'Your Microsoft 365 sessions were revoked. Sign in with Microsoft again.';
        }
        if (time() - $checked > self::GRACE_SECONDS) {
            return 'Align couldn\'t confirm your Microsoft 365 account. Sign in with Microsoft again.';
        }
        return null;
    }

    /**
     * Asks Microsoft about one linked account and records the answer. Returns 'ok', 'blocked', 'deleted' or 'error',
     * or null when it wasn't asked (not linked, or another request asked in the last RETRY_SECONDS). A block ends
     * the person's sessions, is audited once and sends admins a security alert; an enabled account is unmarked.
     * $timeout: seconds per request to Microsoft.
     */
    public static function check(array $u, int $timeout = 10): ?string
    {
        $oid = strtolower((string) ($u['m365_oid'] ?? ''));
        if (!preg_match(Entra::GUID, $oid)) {
            return null;
        }
        // Claim this check: only one request at a time per person, and a failing Microsoft at most once a minute
        $claimed = DB::run('UPDATE users SET m365_check_tried_at = NOW() WHERE id = ? AND (m365_check_tried_at IS NULL OR m365_check_tried_at < NOW() - INTERVAL ? SECOND)',
            [$u['id'], self::RETRY_SECONDS])->rowCount() === 1;
        if (!$claimed) {
            return null;
        }
        try {
            $r = Sso::graphGet('/users/' . rawurlencode($oid) . '?$select=id,accountEnabled,userPrincipalName,signInSessionsValidFromDateTime', $timeout);
        } catch (M365Exception $e) {
            if ($e->status === 404) {
                self::block($u, 'deleted');
                return 'deleted';
            }
            self::failed($e->getMessage());
            return 'error';
        } catch (\Throwable $e) {
            self::failed(safe_error($e));
            return 'error';
        }
        if (!is_array($r) || !is_bool($r['accountEnabled'] ?? null)) {
            self::failed('Microsoft didn\'t say whether the account is enabled (is the User.Read.All permission granted?).');
            return 'error';
        }
        $revoked = null;
        if (is_string($r['signInSessionsValidFromDateTime'] ?? null) && ($t = strtotime($r['signInSessionsValidFromDateTime'])) !== false && $t > 0) {
            $revoked = date('Y-m-d H:i:s', min($t, time())); // never in the future: a sign-in right after it must count
        }
        $upn = is_string($r['userPrincipalName'] ?? null) && filter_var(strtolower($r['userPrincipalName']), FILTER_VALIDATE_EMAIL) ? mb_substr(strtolower($r['userPrincipalName']), 0, 255) : null;
        DB::run('UPDATE users SET m365_revoked_after = ?, m365_upn = COALESCE(?, m365_upn) WHERE id = ?', [$revoked, $upn, $u['id']]);
        \Align\Settings::set('sso_check_error', null);
        if (!$r['accountEnabled']) {
            self::block($u, 'blocked');
            return 'blocked';
        }
        $was = DB::value('SELECT m365_blocked_at FROM users WHERE id = ?', [$u['id']]);
        DB::run('UPDATE users SET m365_checked_at = NOW(), m365_blocked_at = NULL, m365_block_reason = NULL WHERE id = ?', [$u['id']]);
        if ($was) {
            Audit::log('sso.unblocked', ($u['email'] ?? '') . ': Microsoft 365 shows the account enabled again; it can sign in with Microsoft', (int) $u['id']);
        }
        return 'ok';
    }

    /**
     * Records a blocked or deleted Microsoft 365 account: marks it, ends every session of the person (and their
     * calendar feed link, as any revocation does), audits it and alerts admins, once per block.
     */
    private static function block(array $u, string $reason): void
    {
        $first = DB::run('UPDATE users SET m365_blocked_at = NOW(), m365_block_reason = ? WHERE id = ? AND m365_blocked_at IS NULL', [$reason, $u['id']])->rowCount() === 1;
        if (!$first) {
            return;
        }
        \Align\Auth::revokeSessions((int) $u['id']);
        $what = $reason === 'deleted' ? 'deleted in Microsoft 365' : 'blocked from signing in to Microsoft 365';
        Audit::log('sso.blocked', ($u['email'] ?? '') . " was $what: Align signed them out everywhere", (int) $u['id']);
        \Align\Mail\Notify::security('Staff account blocked in Microsoft 365', ($u['email'] ?? '') . " was $what. Align ended their sessions; they can't sign in until Microsoft 365 allows it again.");
    }

    /** Keeps the last failure (for the settings page), audited once per distinct message. */
    private static function failed(string $msg): void
    {
        $msg = mb_substr($msg, 0, 300);
        if (\Align\Settings::get('sso_check_error') !== $msg) {
            Audit::log('sso.check_failed', 'Couldn\'t check staff accounts with Microsoft 365: ' . $msg);
        }
        \Align\Settings::set('sso_check_error', $msg);
        \Align\Settings::set('sso_check_failed_at', date('Y-m-d H:i:s'));
    }

    /**
     * The background check (mail timer, every minute; does its work every CHECK_SECONDS): every active, linked
     * account not checked in the last CHECK_SECONDS, except the break-glass admin. Returns log lines. Nothing to do
     * while Microsoft sign-in is off. Stops after 50 accounts or 20 seconds, so a slow Microsoft can't hold up the mail timer;
     * the rest are checked on the next run.
     */
    public static function sweep(bool $force = false): array
    {
        if (!Sso::enabled()) {
            return [];
        }
        $last = (int) \Align\Settings::get('sso_sweep_at', '0');
        if (!$force && $last > time() - self::CHECK_SECONDS) {
            return [];
        }
        \Align\Settings::set('sso_sweep_at', (string) time());
        $start = time();
        $counts = ['ok' => 0, 'blocked' => 0, 'deleted' => 0, 'error' => 0];
        $rows = DB::all('SELECT * FROM users WHERE is_active = 1 AND m365_oid IS NOT NULL AND id <> ? AND (m365_checked_at IS NULL OR m365_checked_at < NOW() - INTERVAL ? SECOND)
            ORDER BY m365_checked_at IS NOT NULL, m365_checked_at LIMIT 50', [Sso::breakGlassId() ?? 0, self::CHECK_SECONDS - 30]);
        foreach ($rows as $u) {
            if (time() - $start > 20) {
                break;
            }
            $r = self::check($u, 10);
            if ($r !== null) {
                $counts[$r]++;
            }
            if ($r === 'error') {
                break; // Microsoft isn't answering: don't wait on it for everyone
            }
        }
        $n = array_sum($counts);
        return $n ? ['microsoft sign-in: checked ' . $n . ($counts['blocked'] + $counts['deleted'] ? ', ' . ($counts['blocked'] + $counts['deleted']) . ' blocked' : '') . ($counts['error'] ? ', Microsoft not answering' : '')] : [];
    }
}
