<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\DB;
use Align\Mail\Notify;
use Align\Settings;
use Align\Sso\SignIn;
use Align\Sso\Sso;
use Align\Sso\Status;
use Align\View;

/**
 * 2.43.0 Settings → Sign-in (admins): set up the Microsoft 365 sign-in app (Align creates it, or the MSP's own), try
 * it, choose the break-glass admin, turn Microsoft sign-in on or off, check staff accounts against Microsoft 365, link
 * an account (the way admin accounts are linked) and unlink one (Users page).
 *
 * Security assumptions: every handler starts with Auth::requireRole('admin'); POSTs are CSRF-checked by the router.
 * Form values are untrusted: ids are cast to int and checked against the users table, the manual app's values are
 * validated by Sso::saveManual(). Turning sign-in on is refused unless a break-glass admin with two-factor sign-in is
 * chosen and the admin doing it stays signed in (they are the break-glass admin or used a Microsoft sign-in), so it
 * can't lock everyone out. Every change is audited and changes to who can sign in send admins a security alert.
 */
final class SsoController
{
    /** The settings page. ?check=1 also asks Microsoft about every active staff account (read-only). */
    public static function index(): void
    {
        $me = Auth::requireRole('admin');
        $users = DB::all("SELECT id, name, email, role, totp_enabled, m365_oid, m365_upn, m365_linked_at, m365_checked_at, m365_blocked_at, m365_block_reason
            FROM users WHERE is_active = 1 ORDER BY name");
        $check = null;
        if (query('check') === '1' && Sso::ready()) {
            set_time_limit(120);
            $check = self::checkUsers($users);
        }
        View::render('settings/sign_in', [
            'title' => 'Sign-in', 'nav' => 'settings', 'info' => Sso::info(), 'users' => $users, 'check' => $check, 'me' => $me,
            'setup' => $_SESSION['sso_setup'] ?? null, 'redirectUri' => Sso::redirectUri(), 'baseUrlSet' => (bool) \Align\Config::get('base_url'),
            'msSession' => !empty($_SESSION['sso_oid']) && $me['m365_oid'] && hash_equals((string) $me['m365_oid'], (string) $_SESSION['sso_oid']),
            'checkError' => Settings::get('sso_check_error'), 'daysLeft' => Sso::daysLeft(),
        ]);
    }

    /**
     * Asks Microsoft 365 about each staff account (at most 200): a linked one by its object id, another by its email
     * as sign-in name or mail address. Returns [user id => ['status' => linked|found|blocked|deleted|missing|guest|error,
     * 'upn' => ?string, 'message' => ?string]]. Read-only: nothing is linked or changed here. Emails are validated and
     * quoted for the OData filter (single quotes doubled).
     */
    private static function checkUsers(array $users): array
    {
        $out = [];
        $bg = Sso::breakGlassId();
        foreach (array_slice($users, 0, 200) as $u) {
            if ((int) $u['id'] === $bg) {
                $out[$u['id']] = ['status' => 'breakglass', 'upn' => null, 'message' => null];
                continue;
            }
            try {
                if ($u['m365_oid']) {
                    $r = Sso::graphGet('/users/' . rawurlencode($u['m365_oid']) . '?$select=id,accountEnabled,userPrincipalName');
                    $out[$u['id']] = ['status' => !empty($r['accountEnabled']) ? 'linked' : 'blocked', 'upn' => is_string($r['userPrincipalName'] ?? null) ? mb_substr($r['userPrincipalName'], 0, 255) : null, 'message' => null];
                    continue;
                }
                $email = strtolower((string) $u['email']);
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $out[$u['id']] = ['status' => 'missing', 'upn' => null, 'message' => null];
                    continue;
                }
                $lit = "'" . str_replace("'", "''", $email) . "'";
                $hit = self::findMember($email);
                $out[$u['id']] = match (true) {
                    $hit === null => ['status' => 'missing', 'upn' => null, 'message' => null],
                    $hit === 'guest' => ['status' => 'guest', 'upn' => null, 'message' => null],
                    default => ['status' => !empty($hit['accountEnabled']) ? 'found' : 'blocked', 'upn' => is_string($hit['userPrincipalName'] ?? null) ? mb_substr($hit['userPrincipalName'], 0, 255) : null, 'message' => null],
                };
            } catch (\Align\M365\M365Exception $e) {
                $out[$u['id']] = ['status' => $e->status === 404 ? 'deleted' : 'error', 'upn' => null, 'message' => $e->status === 404 ? null : $e->getMessage()];
                if ($e->status !== 404) {
                    break; // Microsoft isn't answering (or the permission is missing): one message is enough
                }
            }
        }
        return $out;
    }

    /**
     * The organization's own (member) Microsoft 365 account whose sign-in name or mail address is $email: Graph's
     * user (id, accountEnabled, userPrincipalName, mail), 'guest' when only a guest account has it, or null. $email
     * must be a valid address; it's quoted for the OData filter (single quotes doubled). Throws M365Exception.
     */
    private static function findMember(string $email): array|string|null
    {
        $lit = "'" . str_replace("'", "''", strtolower($email)) . "'";
        $r = Sso::graphGet('/users?$filter=' . rawurlencode("userPrincipalName eq $lit or mail eq $lit") . '&$select=id,accountEnabled,userPrincipalName,mail,userType&$top=5');
        $guest = false;
        foreach (is_array($r['value'] ?? null) ? $r['value'] : [] as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            if (($hit['userType'] ?? null) === 'Member' && is_string($hit['id'] ?? null) && preg_match(\Align\M365\Entra::GUID, strtolower($hit['id']))) {
                return $hit;
            }
            $guest = true;
        }
        return $guest ? 'guest' : null;
    }

    /**
     * Links a staff account to the member Microsoft 365 account with its email (Settings → Sign-in, Link). The way an
     * administrator account gets linked once Microsoft sign-in is on (a sign-in alone never links an admin); works for
     * any active, unlinked account except the break-glass admin. Audited, and admins get a security alert.
     */
    public static function link(int $id): void
    {
        $me = Auth::requireRole('admin');
        $u = DB::one('SELECT id, email, is_active, m365_oid FROM users WHERE id = ?', [$id]);
        $back = fn(string $type, string $msg) => [flash($type, $msg), redirect('/settings/sign-in#sso-users')];
        if (!$u || !$u['is_active'] || $u['m365_oid'] || $id === Sso::breakGlassId() || !Sso::ready()) {
            $back('error', 'That account can\'t be linked (it\'s linked already, disabled, or the break-glass admin).');
        }
        $email = strtolower((string) $u['email']);
        try {
            $hit = filter_var($email, FILTER_VALIDATE_EMAIL) ? self::findMember($email) : null;
        } catch (\Align\M365\M365Exception $e) {
            $back('error', 'Couldn\'t ask Microsoft 365: ' . $e->getMessage());
        }
        if (!is_array($hit)) {
            $back('error', $hit === 'guest' ? "Only a guest account has $email in Microsoft 365; guests can't sign in to Align." : "There's no Microsoft 365 account with the sign-in name or mail address $email.");
        }
        $oid = strtolower($hit['id']);
        if (DB::value('SELECT id FROM users WHERE m365_oid = ?', [$oid])) {
            $back('error', 'That Microsoft 365 account is already linked to another Align account.');
        }
        $upn = is_string($hit['userPrincipalName'] ?? null) ? mb_substr(strtolower($hit['userPrincipalName']), 0, 255) : null;
        if (DB::run('UPDATE users SET m365_oid = ?, m365_upn = ?, m365_linked_at = NOW() WHERE id = ? AND m365_oid IS NULL', [$oid, $upn, $id])->rowCount() !== 1) {
            $back('error', 'That account was just linked. Reload the page.');
        }
        Audit::log('sso.linked', "$email linked to Microsoft 365 account $oid by " . ($me['email'] ?? ''), $id);
        Notify::security('Staff account linked to Microsoft 365', "$email was linked to Microsoft 365 account " . ($upn ?? $oid) . ' by ' . ($me['email'] ?? '') . '. It now signs in as that Microsoft account.');
        $back('success', "Linked $email to " . ($upn ?? $oid) . '.');
    }

    /** Starts the device code sign-in that creates the app (kept in this admin's session). Refused when an app is set up. */
    public static function setupStart(): void
    {
        Auth::requireRole('admin');
        if (Sso::ready()) {
            flash('error', 'A sign-in app is already set up. Remove it first if you really want a new one.');
            redirect('/settings/sign-in');
        }
        try {
            $s = Sso::startSetup();
            $_SESSION['sso_setup'] = $s + ['expires' => time() + $s['expires_in']];
        } catch (\Throwable $e) {
            flash('error', 'Couldn\'t start the sign-in: ' . safe_error($e));
        }
        redirect('/settings/sign-in');
    }

    /** "Continue" after the admin signed in: creates the app. Audited, security alert (an app staff sign in with). */
    public static function setupFinish(): void
    {
        $u = Auth::requireRole('admin');
        set_time_limit(180);
        $s = $_SESSION['sso_setup'] ?? null;
        if (!is_array($s) || empty($s['device_code']) || ($s['expires'] ?? 0) < time()) {
            unset($_SESSION['sso_setup']);
            flash('error', 'The sign-in code expired. Start again.');
            redirect('/settings/sign-in');
        }
        try {
            $r = Sso::pollSetup((string) $s['device_code']);
        } catch (\Throwable $e) {
            $r = ['status' => 'error', 'message' => safe_error($e)];
        }
        if ($r['status'] === 'pending') {
            flash('warning', 'Microsoft says the sign-in isn\'t finished yet. Enter the code, sign in and accept, then press Continue again.');
            redirect('/settings/sign-in');
        }
        unset($_SESSION['sso_setup']);
        if ($r['status'] === 'done') {
            Audit::log('sso.app_created', $r['message']);
            Notify::security('Microsoft 365 sign-in app created', $r['message'] . ' By ' . ($u['email'] ?? ''));
            flash('success', $r['message']);
        } else {
            Audit::log('sso.app_failed', mb_substr($r['message'], 0, 500));
            flash('error', $r['message']);
        }
        redirect('/settings/sign-in');
    }

    /** Cancels a setup sign-in in progress (this admin's session only). */
    public static function setupCancel(): void
    {
        Auth::requireRole('admin');
        unset($_SESSION['sso_setup']);
        redirect('/settings/sign-in');
    }

    /** Saves the MSP's own app (manual mode) or renews its secret. Audited, security alert. */
    public static function manual(): void
    {
        $u = Auth::requireRole('admin');
        try {
            Sso::saveManual(post('app_id'), post('tenant'), (string) ($_POST['secret'] ?? ''), post('expires'));
        } catch (\InvalidArgumentException $e) {
            flash('error', $e->getMessage());
            redirect('/settings/sign-in');
        }
        Audit::log('sso.app_saved', 'Microsoft 365 sign-in app ' . Sso::appId() . ' saved (own app)');
        Notify::security('Microsoft 365 sign-in app saved', 'App ' . Sso::appId() . ' by ' . ($u['email'] ?? ''));
        flash('success', 'Saved. Try it with "Test sign-in" before turning it on.');
        redirect('/settings/sign-in');
    }

    /** Removes the app from Align (refused while sign-in is on). Audited, security alert. */
    public static function forget(): void
    {
        $u = Auth::requireRole('admin');
        $name = Sso::info()['app_name'] ?: Sso::appId();
        try {
            Sso::forget();
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/settings/sign-in');
        }
        Audit::log('sso.app_removed', (string) $name);
        Notify::security('Microsoft 365 sign-in app removed', "$name by " . ($u['email'] ?? ''));
        flash('success', 'Removed the sign-in app from Align. The app stays in Entra ID (delete it there if you won\'t use it).');
        redirect('/settings/sign-in');
    }

    /** Replaces the app's certificate now (normally done 30 days before it expires). */
    public static function rotate(): void
    {
        Auth::requireRole('admin');
        $r = Sso::rotateIfDue(true);
        flash(str_starts_with((string) $r, 'rotation failed') ? 'error' : 'success', $r ? ucfirst($r) . '.' : 'Nothing to do yet.');
        redirect('/settings/sign-in');
    }

    /**
     * "Test sign-in": sends this admin to Microsoft; when they come back as their own account it's linked and this
     * session becomes a Microsoft one (so turning sign-in on keeps them signed in). The break-glass admin can't.
     */
    public static function test(): void
    {
        $u = Auth::requireRole('admin');
        if (!Sso::ready()) {
            redirect('/settings/sign-in');
        }
        if ((int) $u['id'] === Sso::breakGlassId()) {
            flash('error', 'You are the break-glass admin: that account signs in with its password, not with Microsoft. Test with another admin account.');
            redirect('/settings/sign-in');
        }
        $url = SignIn::begin('/settings/sign-in', (int) $u['id'], (string) $u['email']);
        header('Location: ' . $url); // Microsoft's sign-in page (fixed host, or the test install's mock)
        exit;
    }

    /**
     * Saves the break-glass admin and turns Microsoft sign-in on or off. Turning it on needs the app, a break-glass
     * admin (active admin, two-factor on, not linked to Microsoft), that the app can read staff accounts in Graph
     * (User.Read.All) and that the admin doing it stays signed in: they're the break-glass admin, or this session is
     * a Microsoft sign-in. Changes are audited and alert admins.
     */
    public static function save(): void
    {
        $u = Auth::requireRole('admin');
        $bgId = (int) post('breakglass_id');
        $on = post('enabled') === '1';
        $wasOn = Sso::enabled();
        $back = fn(string $msg) => [flash('error', $msg), redirect('/settings/sign-in')];
        if ($bgId > 0) {
            $bg = DB::one("SELECT id, email, m365_oid FROM users WHERE id = ? AND is_active = 1 AND role = 'admin' AND totp_enabled = 1", [$bgId]);
            if (!$bg) {
                $back('The break-glass account must be an active admin with two-factor sign-in set up.');
            }
            if ($bg['m365_oid']) {
                $back("{$bg['email']} is linked to Microsoft 365. Choose an account that isn't (a separate admin account just for emergencies), or unlink it first.");
            }
        }
        if ($on) {
            if (!Sso::ready()) {
                $back('Set up the sign-in app first.');
            }
            if (!\Align\Config::get('base_url')) {
                $back('Set base_url in the config file first: Microsoft sends people back to that address, and it must not change.');
            }
            if ($bgId <= 0) {
                $back('Choose the break-glass admin before turning Microsoft sign-in on, so a Microsoft outage can\'t lock everyone out.');
            }
            if (!$wasOn) {
                // The status checks need User.Read.All: without it every staff member would be signed out every 30 minutes
                try {
                    Sso::graphGet('/users?$top=1&$select=id', 10);
                } catch (\Throwable $e) {
                    $back('Align can\'t read staff accounts in Microsoft 365, which it needs to sign out blocked accounts (is User.Read.All granted, with admin consent?): ' . safe_error($e));
                }
            }
            $msSession = !empty($_SESSION['sso_oid']) && $u['m365_oid'] && hash_equals((string) $u['m365_oid'], (string) $_SESSION['sso_oid']);
            if ((int) $u['id'] !== $bgId && !$msSession) {
                $back('Use "Test sign-in" first (or sign in as the break-glass admin): turning it on signs out everyone who didn\'t sign in with Microsoft, you included.');
            }
        }
        $oldBg = (int) Settings::get('sso_breakglass_id', '0');
        Settings::set('sso_breakglass_id', $bgId > 0 ? (string) $bgId : null);
        if ($bgId !== $oldBg) {
            $who = $bgId > 0 ? (string) DB::value('SELECT email FROM users WHERE id = ?', [$bgId]) : 'nobody';
            Audit::log('sso.breakglass', "Break-glass admin set to $who");
            Notify::security('Break-glass admin changed', "The break-glass admin (signs in with a password while Microsoft 365 sign-in is on) is now $who, set by " . ($u['email'] ?? ''));
        }
        if ($on !== $wasOn) {
            Settings::set('sso_enabled', $on ? '1' : null);
            Settings::set('sso_enabled_at', $on ? date('Y-m-d H:i:s') : null);
            Audit::log($on ? 'sso.enabled' : 'sso.disabled', $on ? 'Microsoft 365 sign-in turned on: staff sign in with Microsoft only (except the break-glass admin)' : 'Microsoft 365 sign-in turned off: passwords and two-factor codes work again');
            Notify::security($on ? 'Microsoft 365 sign-in turned on' : 'Microsoft 365 sign-in turned off', ($on ? 'Staff now sign in with Microsoft 365 only; accounts blocked there are signed out of Align within 5 minutes.' : 'Staff sign in with their Align password and two-factor code again.') . ' By ' . ($u['email'] ?? ''));
            if ($on) {
                Settings::set('sso_sweep_at', null);
                Status::sweep(true);
            }
        }
        flash('success', $on && !$wasOn ? 'Microsoft 365 sign-in is on.' : (!$on && $wasOn ? 'Microsoft 365 sign-in is off. Staff sign in with their password and code again.' : 'Saved.'));
        redirect('/settings/sign-in');
    }

    /**
     * Unlinks a staff account from its Microsoft 365 account (Users page; e.g. the person's Microsoft account was
     * recreated). Their Microsoft sessions end; the next Microsoft sign-in with their email links the new account (an admin
     * account is linked again on Settings → Sign-in).
     */
    public static function unlink(int $id): void
    {
        $me = Auth::requireRole('admin');
        $u = DB::one('SELECT id, email, m365_oid FROM users WHERE id = ?', [$id]);
        if ($u && $u['m365_oid']) {
            DB::run('UPDATE users SET m365_oid = NULL, m365_upn = NULL, m365_linked_at = NULL, m365_checked_at = NULL, m365_check_tried_at = NULL,
                m365_blocked_at = NULL, m365_block_reason = NULL, m365_revoked_after = NULL WHERE id = ?', [$id]);
            Auth::revokeSessions($id, (int) $me['id'] === $id);
            Audit::log('sso.unlinked', "{$u['email']} unlinked from Microsoft 365 account {$u['m365_oid']}", $id);
            flash('success', "Unlinked {$u['email']} from Microsoft 365. Their next Microsoft sign-in links the account again.");
        }
        redirect('/users');
    }
}
