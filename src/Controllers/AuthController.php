<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\View;

/**
 * Staff sign-in pages: password, two-factor code, the idle-timer ping and sign-out. The checks themselves (lockout,
 * hashes, codes, session renewal) are in Auth; this class only reads the form, picks the message and redirects.
 *
 * Security assumptions: every route here is public on purpose (routes.php). The Router has checked the CSRF token on
 * each POST (the sign-in form's token comes from the pre-sign-in session and is replaced on success). Redirect
 * targets from the request ("next") are only ever used after Security::safePath(), so they stay on this site.
 */
final class AuthController
{
    /** A same-site path to go to after signing in: $next when safePath() accepts it, else "/". $next is untrusted. */
    private static function safeNext(string $next): string
    {
        return \Align\Security::safePath($next);
    }

    /** The sign-in form (anyone). A signed-in user goes to the dashboard instead. */
    public static function loginForm(): void
    {
        if (Auth::user()) {
            redirect('/');
        }
        View::render('auth/login', ['title' => 'Sign in', 'next' => self::safeNext(query('next', '/')), 'microsoft' => \Align\Sso\Sso::enabled()], 'layout/bare');
    }

    /**
     * 2.43.0 "Sign in with Microsoft" (anyone, GET): sends the browser to Microsoft's sign-in page for the MSP's tenant
     * with a new state, nonce and PKCE verifier kept in this session (Sso\SignIn::begin). Only while Microsoft sign-in
     * is on. ?next= is untrusted and made a safe same-site path.
     */
    public static function microsoft(): void
    {
        if (!\Align\Sso\Sso::enabled()) {
            redirect('/login');
        }
        header('Location: ' . \Align\Sso\SignIn::begin(self::safeNext(query('next', '/')))); // Microsoft's fixed host (or a test install's mock)
        exit;
    }

    /**
     * 2.43.0 Where Microsoft sends the browser back (anyone, GET). Sso\SignIn::complete() checks the state against
     * this session, redeems the code and checks the id token in full before anyone is signed in. A "Test sign-in" by a
     * signed-in admin (settings page) links their own account and keeps them signed in, now as a Microsoft session.
     * Refusals are audited (with the account Microsoft named, if any) and shown to the person.
     */
    public static function microsoftCallback(): void
    {
        $flow = $_SESSION['sso_flow'] ?? null;
        $test = is_array($flow) && isset($flow['link']);
        try {
            $r = \Align\Sso\SignIn::complete($_GET);
        } catch (\Align\Sso\SignInException $e) {
            Audit::log('login.microsoft_failed', $e->reason . ($e->email !== '' ? ': ' . $e->email : ''));
            \Align\Security::logAuthFailure('staff-microsoft');
            flash('error', $e->getMessage());
            redirect($test && Auth::user() ? '/settings/sign-in' : '/login');
        }
        Auth::completeMicrosoftLogin($r['uid'], $r['oid'], $r['link'] !== null ? 'Microsoft 365, test sign-in from Settings' : $r['note']);
        if ($r['link'] !== null) {
            flash('success', 'Microsoft sign-in works for your account, and it\'s linked. This session now counts as a Microsoft sign-in.');
        }
        header('Location: ' . self::safeNext($r['next'])); // kept from begin(), checked again
        exit;
    }

    /**
     * Step 1 (anyone): email and password from the form, both untrusted. Auth::attempt() counts the attempt before
     * checking it. The same message is shown for an unknown email and a wrong password.
     */
    public static function login(): void
    {
        $next = self::safeNext(post('next', '/'));
        $result = Auth::attempt(post('email'), (string) ($_POST['password'] ?? ''));
        switch ($result) {
            case 'ok':
                header('Location: ' . $next); // safePath() above: a path on this site, no CR/LF
                exit;
            case '2fa':
                $_SESSION['login_next'] = $next;
                redirect('/login/2fa');
            case 'locked':
                flash('error', 'Too many failed attempts. Wait 15 minutes and try again.');
                break;
            default:
                // 2.43.0 While Microsoft sign-in is on only the break-glass admin signs in with a password: a refused
                // correct password gets the same answer as a wrong one, so the form doesn't confirm guessed passwords
                flash('error', \Align\Sso\Sso::enabled()
                    ? 'Email or password is incorrect, or the account signs in with Microsoft 365 (use Sign in with Microsoft).'
                    : 'Email or password is incorrect.');
        }
        redirect('/login', ['next' => $next]);
    }

    /** The code form, only while this session has a password step waiting for its code. */
    public static function twoFactorForm(): void
    {
        if (empty($_SESSION['pending_2fa'])) {
            redirect('/login');
        }
        View::render('auth/twofactor', ['title' => 'Two-factor code'], 'layout/bare');
    }

    /**
     * Step 2: the code for the pending sign-in in this session (Auth::verifySecondFactor checks it belongs to the
     * user whose password was just accepted, counts it and refuses replays). "Remember this browser" is the
     * posted checkbox; Auth ignores it when the feature is off.
     */
    public static function twoFactor(): void
    {
        $result = Auth::verifySecondFactor(post('code'), post('remember') === '1');
        if ($result === 'ok') {
            // Set by login() from safePath(); checked again in case the session held something else
            $next = self::safeNext($_SESSION['login_next'] ?? '/');
            unset($_SESSION['login_next']);
            header('Location: ' . $next);
            exit;
        }
        if ($result === 'expired') {
            flash('error', 'That sign-in took too long. Start again.');
            redirect('/login');
        }
        flash('error', $result === 'locked' ? 'Too many failed attempts. Wait 15 minutes.' : 'That code is not valid.');
        redirect('/login/2fa');
    }

    /**
     * Keep-alive / status for the automatic logoff timer in app.js. Answers 401 when signed out; tells a signed-in
     * user only that they are signed in and the idle limit, nothing else.
     */
    public static function ping(): void
    {
        header('Content-Type: application/json');
        if (!Auth::user()) {
            http_response_code(401);
            echo '{"signedIn":false}';
            return;
        }
        echo json_encode(['signedIn' => true, 'idle' => \Align\Security::idleSeconds()]);
    }

    /**
     * Signs out this session (POST with CSRF). Audited only when someone is actually signed in (2.2.1): before, any
     * visitor could take a token from the sign-in page and add anonymous "logout" entries to the audit log at will.
     */
    public static function logout(): void
    {
        if (Auth::user()) {
            Audit::log('logout');
        }
        Auth::logout();
        redirect('/login');
    }
}
