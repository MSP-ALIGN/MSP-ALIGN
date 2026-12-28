<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\DB;
use Align\Mail\Graph;
use Align\Mail\Google;
use Align\Mail\Mail;
use Align\Mail\Invites;
use Align\Mail\M365Setup;
use Align\Mail\Mailer;
use Align\Mail\Notifications as N;
use Align\Mail\Notify;
use Align\Mail\Smtp;
use Align\Mail\Template as T;
use Align\Settings;
use Align\View;

/**
 * Integrations → Email: Microsoft 365, Google Workspace or SMTP (connection), and Settings → Notifications (options, email log).
 * Security: every action is admin only (each checks it first); POST routes are CSRF-checked by the router. Saved
 * secrets are never sent back to the page (only whether one is saved), and a saved SMTP password is only sent to
 * the server and in the way it was entered for. Changes are audited; changes to who and where mail is sent as
 * raise a security alert. Error text shown or audited goes through safe_error() (no PHP or database details).
 */
final class EmailController
{
    private const TEXT = ['m365_tenant', 'm365_client_id', 'g_client_id', 'mail_from', 'mail_from_name', 'mail_reply_to', 'smtp_host', 'smtp_user'];
    private const SECRETS = ['m365_client_secret', 'm365_cert_pem', 'm365_key_pem', 'g_client_secret', 'g_sa_json', 'smtp_pass'];
    /** Changes to these raise a security notice (who and where mail is sent as). */
    private const SENSITIVE = ['mail_provider', 'mail_mode', 'm365_tenant', 'm365_client_id', 'g_client_id', 'mail_from', 'm365_client_secret', 'm365_cert_pem', 'm365_key_pem', 'g_client_secret', 'g_sa_json',
        'smtp_host', 'smtp_port', 'smtp_security', 'smtp_verify', 'smtp_user', 'smtp_pass'];

    /** The mail connection page. Passes setting values and, for secrets, only whether each is saved. */
    public static function index(): void
    {
        Auth::requireRole('admin');
        $v = [];
        foreach (array_merge(self::TEXT, ['mail_provider', 'g_connected_as', 'g_connected_name', 'g_connected_at', 'g_calendar_granted', 'mail_mode', 'm365_auth', 'mail_save_sent', 'mail_log_days', 'notif_digest_hour', 'notif_weekly_day', 'notif_meeting_reminder_hours',
            'mail_meeting_mode', 'mail_meeting_organizer', 'mail_teams_links', 'm365_connected_as', 'm365_connected_name', 'm365_connected_at', 'smtp_port', 'smtp_security', 'smtp_verify']) as $k) {
            $v[$k] = Settings::get($k);
        }
        $secrets = [];
        foreach (array_merge(self::SECRETS, ['m365_refresh_token', 'g_refresh_token']) as $k) {
            $secrets[$k] = Settings::hasSecret($k);
        }
        View::render('integrations/email', [
            'title' => 'Email',
            'nav' => 'integrations',
            'v' => $v,
            'secrets' => $secrets,
            'ready' => Mail::ready(),
            'provider' => Mail::provider(),
            'sa' => Google::serviceAccount(),
            'stats' => Mailer::stats(),
            'redirectUri' => Mail::redirectUri(),
            'baseUrlSet' => (string) \Align\Config::get('base_url', '') !== '',
            'certInfo' => self::certInfo(),
            'auto' => M365Setup::info(), // 2.23.0
            'autoSetup' => is_array($_SESSION['email_setup'] ?? null) && ($_SESSION['email_setup']['expires'] ?? 0) > time() ? $_SESSION['email_setup'] : null,
            'calendarRedirectUri' => M365Setup::calendarRedirectUri(),
            'calendars' => \Align\Calendar\Outlook::connections(), // 2.23.0 who connected their Outlook calendar
        ]);
    }

    /** Subject, expiry and thumbprint of the saved Microsoft certificate (public details only), or null. */
    private static function certInfo(): ?array
    {
        $pem = Settings::secret('m365_cert_pem');
        $c = $pem ? @openssl_x509_parse($pem) : false;
        if (!$c) {
            return null;
        }
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem) ?? '');
        return ['subject' => $c['subject']['CN'] ?? '', 'expires' => date('Y-m-d', (int) $c['validTo_time_t']), 'thumbprint' => strtoupper(sha1($der))];
    }

    /**
     * Saves the mail connection (also posted by the setup wizard's SMTP form, which has only some of the fields:
     * a field that isn't posted is left alone). A changed setting clears the cached access tokens, so the next send
     * signs in with the new details.
     *
     * Order (2.2.1): 1) validate the whole form into $set (plain settings), $secrets and $clear, refusing with a
     * message before anything is written; 2) run the "SMTP password follows its server" check on the values the
     * save would leave behind; 3) raise the security alert for sensitive changes while the current, trusted mail
     * settings are still in place (an alert sent through settings an attacker just chose could be swallowed);
     * 4) write everything, audit. Before 2.2.1 fields were written as they passed, so a refused certificate later
     * in the form left an earlier SMTP host change saved, unaudited, with the old password still attached to it.
     * Security: admin only; the router checks CSRF.
     */
    public static function save(): void
    {
        Auth::requireRole('admin');
        $back = setup_return('/integrations/email');
        $fail = static function (string $msg) use ($back): never {
            flash('error', $msg);
            redirect($back);
        };
        if (isset($_POST['smtp_port']) && post('smtp_port') !== '' && (!ctype_digit(post('smtp_port')) || (int) post('smtp_port') < 1 || (int) post('smtp_port') > 65535)) {
            $fail('The SMTP port is a number from 1 to 65535.');
        }
        if (post('mail_provider') === 'smtp' && post('mail_mode') === 'delegated') {
            $_POST['mail_mode'] = 'app'; // SMTP is on or off (the sign-in choice was hidden)
        }

        // 1) Validate everything; collect only real changes
        $set = [];
        foreach (self::TEXT as $k) {
            if (!isset($_POST[$k])) {
                continue; // not on this form (the setup wizard's SMTP form only has its own fields)
            }
            $val = trim(post($k));
            $err = match (true) {
                in_array($k, ['mail_from', 'mail_reply_to'], true) && $val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL)
                    => ($k === 'mail_from' ? 'From mailbox' : 'Reply-to') . ' must be an email address.',
                $k === 'm365_tenant' && $val !== '' && !preg_match('/^[A-Za-z0-9.-]{3,100}$/', $val)
                    => 'Tenant must be the Directory (tenant) ID or a domain such as contoso.onmicrosoft.com.',
                $k === 'g_client_id' && $val !== '' && !preg_match('/^[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com$/', $val)
                    => 'The Google OAuth client ID looks like 1234567890-abc123.apps.googleusercontent.com.',
                $k === 'smtp_host' && $val !== '' && !Smtp::validHost($val)
                    => 'The SMTP server is a name such as smtp.example.com or an IP address (no https:// and no port).',
                $k === 'smtp_user' && (bool) preg_match('/[\x00-\x1F\x7F]/', $val)
                    => 'The SMTP user name can\'t contain control characters.',
                $k === 'm365_client_id' && $val !== '' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $val)
                    => 'The Application (client) ID is a GUID like 11111111-2222-3333-4444-555555555555.',
                default => null,
            };
            if ($err !== null) {
                $fail($err);
            }
            if ($val !== (string) Settings::get($k)) {
                $set[$k] = $val;
            }
        }
        $choices = ['mail_provider' => array_keys(Mail::PROVIDERS), 'mail_mode' => array_keys(Mail::MODES), 'm365_auth' => ['secret', 'certificate'], 'smtp_security' => array_keys(Smtp::SECURITY)];
        foreach ($choices as $k => $allowed) {
            if (isset($_POST[$k]) && in_array(post($k), $allowed, true) && post($k) !== (string) Settings::get($k)) {
                $set[$k] = post($k);
            }
        }
        foreach (['mail_save_sent', 'smtp_verify'] as $k) {
            if (isset($_POST[$k . '_present'])) {
                $val = isset($_POST[$k]) ? '1' : '0';
                if ($val !== (string) Settings::get($k, '1')) {
                    $set[$k] = $val;
                }
            }
        }
        if (isset($_POST['smtp_port']) && post('smtp_port') === '' && (string) Settings::get('smtp_port') !== '') {
            $set['smtp_port'] = ''; // back to the usual port for the security choice
        }
        foreach (['mail_log_days' => [1, 365], 'smtp_port' => [1, 65535]] as $k => [$min, $max]) {
            if (isset($_POST[$k]) && is_numeric(post($k))) {
                $val = (string) max($min, min($max, (int) post($k)));
                if ($val !== (string) Settings::get($k)) {
                    $set[$k] = $val;
                }
            }
        }
        $secrets = [];
        $clear = [];
        // 2.23.0 An app Align made (M365Setup) keeps its own ids and certificate, and only signs in as a mailbox: the
        // form can't change those (the fields aren't shown; a crafted post is ignored here)
        $auto = M365Setup::auto();
        if ($auto) {
            unset($set['m365_tenant'], $set['m365_client_id'], $set['m365_auth']);
            if (($set['mail_mode'] ?? '') === 'app') {
                unset($set['mail_mode']);
            }
        }
        foreach (self::SECRETS as $k) {
            if ($auto && in_array($k, ['m365_client_secret', 'm365_cert_pem', 'm365_key_pem'], true)) {
                continue;
            }
            if (isset($_POST["clear_$k"])) {
                $clear[] = $k;
                continue;
            }
            $val = trim((string) ($_POST[$k] ?? ''));
            if ($val === '') {
                continue;
            }
            if ($k === 'm365_cert_pem' && !@openssl_x509_read($val)) {
                $fail('The certificate must be PEM text starting with -----BEGIN CERTIFICATE-----.');
            }
            if ($k === 'g_sa_json' && ($err = Google::validateServiceAccount($val))) {
                $fail($err);
            }
            if ($k === 'm365_key_pem' && !@openssl_pkey_get_private($val)) {
                $fail('The private key must be an unencrypted PEM key starting with -----BEGIN PRIVATE KEY-----.');
            }
            $secrets[$k] = $val;
        }

        // 2) The saved SMTP password is only sent to the server it was entered for, the way it was entered for:
        // another server, no encryption or no certificate check needs it typed again, so a borrowed admin session
        // can't send it somewhere and read it (1.45). Judged on the values this save leaves behind (2.2.1).
        if (Settings::hasSecret('smtp_pass') && !isset($secrets['smtp_pass']) && !in_array('smtp_pass', $clear, true)) {
            $now = fn(string $k, string $d = '') => (string) Settings::get($k, $d);
            $after = fn(string $k, string $d = '') => array_key_exists($k, $set) ? $set[$k] : $now($k, $d);
            $moved = strtolower($after('smtp_host')) !== strtolower($now('smtp_host'))
                || ($after('smtp_security', 'starttls') === 'none' && $now('smtp_security', 'starttls') !== 'none')
                || ($after('smtp_verify', '1') === '0' && $now('smtp_verify', '1') !== '0');
            if ($moved) {
                $fail('You changed the SMTP server, or turned off its encryption or certificate check. Enter the SMTP password again too: a saved password is only sent where and how it was entered for.');
            }
        }

        // 3) Alert first, through the mail settings trusted until now
        $changed = array_merge(array_keys($set), array_keys($secrets), array_map(fn($k) => "$k (cleared)", $clear));
        $sensitive = array_values(array_intersect(array_merge(array_keys($set), array_keys($secrets), $clear), self::SENSITIVE));
        if ($sensitive) {
            Notify::security('Email settings changed', implode(', ', array_map(fn($c) => str_replace(' (cleared)', ' removed', $c),
                array_filter($changed, fn($c) => in_array(str_replace(' (cleared)', '', $c), $sensitive, true)))) . ' by ' . (Auth::user()['email'] ?? ''));
        }

        // 2.23.0 Staff calendars signed in to the app (or tenant) being replaced can't sign in after this: disconnected
        // now, while the old app's details are still saved, so Align's copies can be removed from their calendars
        if (array_intersect(array_keys($set), ['m365_client_id', 'm365_tenant']) && \Align\DB::value("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'user_calendars'")) {
            set_time_limit(300);
            if ($n = \Align\Calendar\Outlook::disconnectAll()) {
                $changed[] = "$n staff calendar" . ($n === 1 ? '' : 's') . ' disconnected';
            }
        }

        // 4) Write (nothing below refuses)
        foreach ($set as $k => $val) {
            Settings::set($k, $val);
        }
        foreach ($secrets as $k => $val) {
            Settings::setSecret($k, $val);
        }
        foreach ($clear as $k) {
            Settings::clearSecret($k);
        }
        self::saveOptions($changed);
        if ($changed) {
            Settings::clearSecret('m365_token_cache');
            Settings::clearSecret('g_token_cache');
            Audit::log('settings.email', implode(', ', $changed));
        }
        flash('success', $changed ? 'Email settings saved.' : 'No changes.');
        redirect($back);
    }

    /** Schedule and meeting-invitation options (Settings → Notifications). */
    private static function saveOptions(array &$changed): void
    {
        foreach (['mail_meeting_mode' => array_keys(Invites::MODES), 'mail_meeting_organizer' => ['owner', 'mailbox']] as $k => $allowed) {
            if (isset($_POST[$k]) && in_array(post($k), $allowed, true) && post($k) !== (string) Settings::get($k)) {
                Settings::set($k, post($k));
                $changed[] = $k;
            }
        }
        if (isset($_POST['mail_teams_links_present'])) {
            $val = isset($_POST['mail_teams_links']) ? '1' : '0';
            if ($val !== (string) Settings::get('mail_teams_links', '1')) {
                Settings::set('mail_teams_links', $val);
                $changed[] = 'mail_teams_links';
            }
        }
        foreach (['notif_digest_hour' => [0, 23], 'notif_weekly_day' => [1, 7], 'notif_meeting_reminder_hours' => [1, 168]] as $k => [$min, $max]) {
            if (isset($_POST[$k]) && is_numeric(post($k))) {
                $val = (string) max($min, min($max, (int) post($k)));
                if ($val !== (string) Settings::get($k)) {
                    Settings::set($k, $val);
                    $changed[] = $k;
                }
            }
        }
    }

    /** Settings → Notifications. */
    public static function notificationsPage(): void
    {
        Auth::requireRole('admin');
        $v = [];
        foreach (['mail_mode', 'notif_digest_hour', 'notif_weekly_day', 'notif_meeting_reminder_hours', 'mail_meeting_mode', 'mail_meeting_organizer', 'mail_teams_links'] as $k) {
            $v[$k] = Settings::get($k);
        }
        View::render('settings/notifications', [
            'title' => 'Notifications',
            'nav' => 'settings',
            'v' => $v,
            'ready' => Mail::ready(),
            'provider' => Mail::provider(),
            'stats' => Mailer::stats(),
        ]);
    }

    /**
     * Saves which notifications are on, their default roles, vCIO choice and extra addresses (validated; invalid
     * ones are reported and left out). Security alerts always go to admins: their roles can't be changed here, and
     * switching them off sends one last alert first (2.2.1).
     */
    public static function notifications(): void
    {
        Auth::requireRole('admin');
        $changed = [];
        self::saveOptions($changed);
        foreach (N::CATALOG as $key => $c) {
            $on = isset($_POST['on'][$key]) ? '1' : '0';
            if ($on !== Settings::get("notif_$key", $c[7] ? '1' : '0')) {
                if ($key === 'security' && $on === '0') {
                    // The last alert, sent while alerts are still on: a borrowed admin session can't silence them quietly (2.2.1)
                    Notify::security('Security alerts turned off', 'Security alerts were switched off on Settings → Notifications by ' . (Auth::user()['email'] ?? ''));
                }
                Settings::set("notif_$key", $on);
                $changed[] = $key;
            }
            if ($c[2] !== 'staff') {
                continue;
            }
            if ($key !== 'security') {
                $roles = implode(',', array_values(array_intersect(['admin', 'tech', 'viewer'], (array) ($_POST['roles'][$key] ?? []))));
                if ($roles !== implode(',', N::roles($key))) {
                    Settings::set("notif_{$key}_roles", $roles);
                    $changed[] = "$key roles";
                }
                $vcio = isset($_POST['vcio'][$key]) ? '1' : '0';
                if ($vcio !== (N::toVcio($key) ? '1' : '0')) {
                    Settings::set("notif_{$key}_vcio", $vcio);
                    $changed[] = "$key vCIO";
                }
            }
            $raw = is_string($_POST['extra'][$key] ?? null) ? trim($_POST['extra'][$key]) : '';
            $valid = Mailer::recipients(preg_split('/[\s,;]+/', $raw) ?: []);
            $bad = array_filter(preg_split('/[\s,;]+/', $raw) ?: [], fn($x) => $x !== '' && !filter_var($x, FILTER_VALIDATE_EMAIL));
            if ($bad) {
                flash('error', 'Not an email address: ' . implode(', ', $bad) . ' (' . $c[0] . '). Other changes were saved.');
            }
            $val = implode(', ', array_column($valid, 'address'));
            if ($val !== (string) Settings::get("notif_{$key}_extra", '')) {
                Settings::set("notif_{$key}_extra", $val);
                $changed[] = "$key recipients";
            }
        }
        if ($changed) {
            Audit::log('settings.notifications', implode(', ', $changed));
        }
        flash('success', $changed ? 'Notification settings saved.' : 'No changes.');
        redirect('/settings/notifications');
    }

    /**
     * Sends a test email right away and reports what the provider said. The admin chooses the address (any valid
     * one). The provider's message is shown; PHP and database errors only as "an internal error" (safe_error).
     */
    public static function test(): void
    {
        Auth::requireRole('admin');
        $to = strtolower(trim(post('to')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Enter the address to send the test to.');
            redirect(setup_return('/integrations/email'));
        }
        try {
            $g = Mail::client();
            $html = T::render('Email is working', [
                T::p('This test message was sent by MSP Align through ' . Mail::providerName() . '.'),
                T::facts(['Provider' => Mail::providerName() . (Mail::provider() === 'smtp' ? ' ' . Smtp::host() . ':' . Smtp::port() : ''),
                    'Sign-in' => match (true) { Mail::provider() === 'smtp' => Settings::get('smtp_user') ? 'User name and password' : 'None (relay)', Mail::mode() === 'app' => Mail::provider() === 'google' ? 'Service account' : 'App-only', default => 'Connected account' },
                    'Sent from' => Mail::fromAddress(),
                    'Sent by' => Auth::user()['name'] ?? '', 'Time' => \Align\Fmt::dateTime(time(), 'day', ' ', true) . ' ' . date('T')]),
                T::button('Open Align', N::url('/')),
            ], 'Test message.');
            $logo = T::logo();
            $g->sendMail([['address' => $to]], 'MSP Align test email', $html, [], $logo ? [['name' => $logo['name'], 'type' => $logo['type'], 'content' => (string) file_get_contents($logo['path']), 'inline_id' => 'brandlogo']] : []);
            DB::insert('mail_queue', ['kind' => 'test', 'recipients' => json_encode([['address' => $to, 'name' => '']]), 'subject' => 'MSP Align test email',
                'status' => 'sent', 'attempts' => 1, 'send_after' => date('Y-m-d H:i:s'), 'sent_at' => date('Y-m-d H:i:s'), 'created_by' => Auth::id(), 'purged' => 1]);
            Audit::log('email.test', $to);
            flash('success', "Test email sent to $to. If it doesn't arrive in a minute, check junk mail" . (Mail::provider() === 'smtp' ? ' and the SMTP server\'s log' : ' and the mailbox\'s Sent Items') . '.');
        } catch (\Throwable $e) {
            $msg = safe_error($e);
            Audit::log('email.test_failed', "$to: " . $msg);
            flash('error', 'Test failed: ' . $msg);
        }
        redirect(setup_return('/integrations/email'));
    }

    /**
     * Starts "Connect with Microsoft" / "Connect with Google" (authorization code + PKCE). The state and verifier
     * are kept in this admin's session for 15 minutes; a GET only replaces this session's own pending sign-in.
     */
    public static function connect(): void
    {
        Auth::requireRole('admin');
        if (Mail::provider() === 'smtp') {
            redirect('/integrations/email'); // nothing to sign in to
        }
        $google = Mail::provider() === 'google';
        $missing = $google ? (!Settings::get('g_client_id') || !Settings::hasSecret('g_client_secret'))
            : (!Settings::get('m365_tenant') || !Settings::get('m365_client_id') || !Settings::hasSecret('m365_client_secret') && !Settings::hasSecret('m365_key_pem'));
        if ($missing) {
            flash('error', $google ? 'Save the OAuth client ID and client secret first, then connect.' : 'Save the tenant, client ID and a client secret or certificate first (or use Set up with Microsoft), then connect.');
            redirect('/integrations/email');
        }
        [$url, $state, $verifier] = $google ? Google::authorizeUrl() : Graph::authorizeUrl();
        $_SESSION['mail_oauth'] = ['state' => $state, 'verifier' => $verifier, 'at' => time(), 'provider' => Mail::provider()];
        header('Location: ' . $url, true, 302);
        exit;
    }

    /**
     * The OAuth redirect. Security: the state must match the one kept in this session (single use, 15 minutes, same
     * provider), so another site can't connect its own mailbox here or replay a response. Query values are
     * untrusted: the provider's error text is shown only for a response to this session's own sign-in (anyone can
     * link here with ?error_description=, 2.2.1). Errors are shown through safe_error().
     */
    public static function callback(): void
    {
        Auth::requireRole('admin');
        $saved = $_SESSION['mail_oauth'] ?? null;
        unset($_SESSION['mail_oauth']);
        $matches = is_array($saved) && time() - (int) ($saved['at'] ?? 0) <= 900 && hash_equals((string) ($saved['state'] ?? ''), query('state'))
            && ($saved['provider'] ?? '') === Mail::provider();
        if (query('error') !== '') {
            flash('error', $matches ? 'Sign-in was not completed: ' . mb_strimwidth(query('error_description') ?: query('error'), 0, 300, '…')
                : 'Sign-in was not completed. Click Connect again.');
            redirect('/integrations/email');
        }
        if (!$matches) {
            flash('error', 'That sign-in response did not match this browser session. Click Connect again.');
            redirect('/integrations/email');
        }
        try {
            $google = $saved['provider'] === 'google';
            $me = $google ? Google::completeSignIn(query('code'), (string) $saved['verifier']) : Graph::completeSignIn(query('code'), (string) $saved['verifier']);
            if (Settings::get('mail_mode') !== 'delegated') {
                Settings::set('mail_mode', 'delegated');
            }
            $name = Mail::providerName();
            Audit::log('email.connected', "$name: " . $me['address']);
            Notify::security("$name mailbox connected", $me['address'] . ' by ' . (Auth::user()['email'] ?? ''));
            $note = $google && Settings::get('g_calendar_granted') === '0' ? ' Calendar access wasn\'t granted, so meeting invitations will be sent as .ics emails.' : '';
            flash('success', "Connected to $name as " . $me['address'] . '. Send a test email to check.' . $note);
        } catch (\Throwable $e) {
            flash('error', 'Could not connect: ' . safe_error($e)); // Microsoft's and Google's messages are kept; internal errors aren't shown
        }
        redirect('/integrations/email');
    }

    /**
     * 2.23.0 "Set up with Microsoft": starts the admin's device code sign-in and keeps the code in their session; the
     * page shows the code and where to enter it. Admins. Refused while an app Align made is set up (remove it first).
     */
    public static function setupStart(): void
    {
        Auth::requireRole('admin');
        if (M365Setup::auto()) {
            flash('error', 'Align\'s email app is already set up. Remove it first if you really want a new one.');
            redirect('/integrations/email');
        }
        try {
            $s = M365Setup::start();
            $_SESSION['email_setup'] = $s + ['expires' => time() + $s['expires_in']];
        } catch (\Throwable $e) {
            flash('error', 'Couldn\'t start the sign-in: ' . safe_error($e));
        }
        redirect('/integrations/email');
    }

    /**
     * 2.23.0 "Continue" after signing in: redeems the device code from the admin's session and creates the app. Still
     * waiting keeps the code on the page. Admins; audited, with a security alert (an app that can send as whoever signs
     * in to it).
     */
    public static function setupFinish(): void
    {
        $u = Auth::requireRole('admin');
        set_time_limit(180); // several calls to Microsoft, some retried while Entra catches up
        $s = $_SESSION['email_setup'] ?? null;
        if (M365Setup::auto()) {
            unset($_SESSION['email_setup']);
            redirect('/integrations/email');
        }
        if (!is_array($s) || empty($s['device_code']) || ($s['expires'] ?? 0) < time()) {
            unset($_SESSION['email_setup']);
            flash('error', 'The sign-in code expired. Start again.');
            redirect('/integrations/email');
        }
        try {
            $r = M365Setup::poll((string) $s['device_code']);
        } catch (\Throwable $e) {
            $r = ['status' => 'error', 'message' => safe_error($e)];
        }
        if ($r['status'] === 'pending') {
            flash('warning', 'Microsoft says the sign-in isn\'t finished yet. Enter the code, sign in and accept, then press Continue again.');
            redirect('/integrations/email');
        }
        unset($_SESSION['email_setup']);
        if ($r['status'] === 'done') {
            Audit::log('email.app_created', $r['message']);
            Notify::security('Email app created in Microsoft 365', $r['message'] . ' By ' . ($u['email'] ?? ''));
            flash('success', $r['message']);
        } else {
            Audit::log('email.app_failed', mb_substr($r['message'], 0, 500));
            flash('error', $r['message']);
        }
        redirect('/integrations/email');
    }

    /** 2.23.0 Cancels a setup sign-in in progress (this admin's session only). */
    public static function setupCancel(): void
    {
        Auth::requireRole('admin');
        unset($_SESSION['email_setup']);
        redirect('/integrations/email');
    }

    /**
     * 2.23.0 Removes the app Align made from Align (its ids, key, certificate and the mailbox sign-in): email stops
     * until it's set up again. The app itself stays in Entra ID. Admins; audited, security alert.
     */
    public static function setupForget(): void
    {
        $u = Auth::requireRole('admin');
        set_time_limit(300); // removing Align's copies from each connected staff calendar
        if (!M365Setup::auto()) {
            redirect('/integrations/email');
        }
        $name = (string) Settings::get('m365_app_name');
        M365Setup::forget();
        Audit::log('email.app_removed', $name);
        Notify::security('Email app removed from Align', "$name by " . ($u['email'] ?? '') . '. Email is off until it is set up again.');
        flash('success', "Removed \"$name\" from Align. Email isn't sent until it's set up again. Delete the app under Entra ID → App registrations if you won't use it.");
        redirect('/integrations/email');
    }

    /** 2.23.0 Replaces the app's certificate now (normally done 30 days before it expires). Admins. */
    public static function setupRotate(): void
    {
        Auth::requireRole('admin');
        $r = M365Setup::rotateIfDue(true);
        flash(str_starts_with((string) $r, 'rotation failed') ? 'error' : 'success', $r ? ucfirst($r) . '.' : 'Nothing to do yet.');
        redirect('/integrations/email');
    }

    /** Forgets the connected mailbox's tokens (Google's are also revoked). */
    public static function disconnect(): void
    {
        Auth::requireRole('admin');
        if (Mail::provider() === 'smtp') {
            redirect('/integrations/email');
        }
        $was = (string) Mail::connectedAs();
        Mail::provider() === 'google' ? Google::disconnect() : Graph::disconnect();
        Audit::log('email.disconnected', Mail::providerName() . ": $was");
        flash('success', 'Disconnected from ' . Mail::providerName() . '. Align keeps nothing that can sign in to the mailbox.');
        redirect('/integrations/email');
    }

    /** The email log: the last 300 messages (who, what, status; never the body). */
    public static function log(): void
    {
        Auth::requireRole('admin');
        $status = in_array(query('status'), ['queued', 'sent', 'failed'], true) ? query('status') : '';
        View::render('settings/email_log', [
            'title' => 'Email log',
            'nav' => 'settings',
            'rows' => DB::all('SELECT q.id, q.kind, q.recipients, q.subject, q.status, q.attempts, q.last_error, q.created_at, q.sent_at, q.send_after, q.purged, c.name AS client_name
                FROM mail_queue q LEFT JOIN clients c ON c.id = q.client_id' . ($status ? ' WHERE q.status = ?' : '') . ' ORDER BY q.id DESC LIMIT 300', $status ? [$status] : []),
            'status' => $status,
            'stats' => Mailer::stats(),
        ]);
    }

    /**
     * Retry a failed message (only while its body is kept) or cancel a queued one. A security alert can't be
     * cancelled, so someone using a borrowed admin session can't hide the alert about what they did (2.2.1).
     */
    public static function logAction(int $id): void
    {
        Auth::requireRole('admin');
        $action = post('action');
        if (!in_array($action, ['retry', 'cancel'], true)) {
            redirect('/settings/notifications/log');
        }
        if ($action === 'cancel' && DB::value('SELECT kind FROM mail_queue WHERE id = ?', [$id]) === 'security') {
            flash('warning', 'Security alerts can\'t be cancelled.');
            redirect('/settings/notifications/log');
        }
        if ($action === 'retry') {
            $n = DB::run("UPDATE mail_queue SET status = 'queued', send_after = NOW(), attempts = 0 WHERE id = ? AND status = 'failed' AND purged = 0", [$id])->rowCount();
            if ($n) {
                Mailer::deliver($id);
            }
            flash($n ? 'success' : 'warning', $n ? 'Retried.' : 'That message can\'t be sent again: its body was cleared (a one-time link, or past the retention period). For a portal invite or reset, create a new link.');
        } elseif ($action === 'cancel') {
            DB::run("UPDATE mail_queue SET status = 'cancelled' WHERE id = ? AND status = 'queued'", [$id]);
            \Align\Mail\Mailer::wipeSensitive();
            flash('success', 'Cancelled.');
        }
        Audit::log('email.' . ($action === 'retry' ? 'retry' : 'cancel'), "#$id");
        redirect('/settings/notifications/log');
    }

    /** Sends everything that's due now instead of waiting for the timer. */
    public static function run(): void
    {
        Auth::requireRole('admin');
        [$sent, $failed] = Mailer::deliver();
        flash($failed ? 'warning' : 'success', "Sent $sent queued email" . ($sent === 1 ? '' : 's') . ($failed ? ", $failed failed (see the log)" : '') . '.');
        redirect('/settings/notifications/log');
    }

    /**
     * Preview of a digest as it would look for all clients (nothing is sent). The HTML is served with a CSP that
     * runs nothing and loads nothing from outside; $key must be one of the digests (404 otherwise).
     */
    public static function preview(string $key): void
    {
        Auth::requireRole('admin');
        $mail = match ($key) {
            'backup_digest' => Notify::backupDigest(null),
            'renewals' => Notify::renewalsDigest(null),
            'meetings_due' => Notify::meetingsDigest(null),
            'lifecycle' => Notify::lifecycleDigest(null),
            'weekly_digest' => Notify::weeklyDigest(null),
            'work_today' => Notify::workDigest(Auth::user()), // 2.52.0 (their own)
            default => false,
        };
        if ($mail === false) {
            http_response_code(404);
            exit('Not found');
        }
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; frame-ancestors 'self'");
        echo $mail ? str_replace('cid:brandlogo', 'data:,', T::render($mail[1], $mail[2], N::footer())) . '<!-- Subject: ' . e($mail[0]) . ' -->'
            : T::render('Nothing to send', [T::p('This digest would be skipped right now because there is nothing to report.')]);
    }

    /** Send a digest now to everyone who gets it (ignores the schedule, not the "once" rule for the day). */
    public static function sendDigest(string $key): void
    {
        Auth::requireRole('admin');
        if (!in_array($key, ['backup_digest', 'renewals', 'meetings_due', 'lifecycle', 'weekly_digest', 'work_today'], true)) {
            http_response_code(404);
            exit;
        }
        $n = Notify::digest($key, 'manual-' . date('Y-m-d-H-i'));
        Mailer::deliver();
        Audit::log('email.digest_now', $key);
        flash('success', $n ? "Sent to $n recipient" . ($n === 1 ? '' : 's') . '.' : 'Nothing to send: nobody gets this digest or there is nothing to report.');
        redirect('/settings/notifications');
    }
}
