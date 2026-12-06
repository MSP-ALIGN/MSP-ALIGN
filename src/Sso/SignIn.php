<?php
declare(strict_types=1);

namespace Align\Sso;

use Align\DB;
use Align\M365\Entra;
use Align\Settings;

/**
 * 2.43.0 The "Sign in with Microsoft" round trip for staff (OpenID Connect authorization code flow with PKCE, a
 * confidential client): begin() sends the browser to Microsoft with a random state, nonce and PKCE verifier kept in
 * this session; complete() takes Microsoft's answer back, redeems the code with the app's certificate or secret,
 * checks the id token and finds the Align account it belongs to.
 *
 * The id token is checked in full even though it comes straight from Microsoft's token endpoint over HTTPS: its RS256
 * signature against the tenant's published signing keys (jwks(), x5c certificates), the issuer and tenant (the MSP's
 * own tenant only), the audience (this app), the times (5 minutes' leeway), and the nonce of this sign-in.
 *
 * Matching an account: by the Microsoft account's object id (oid, never reused) once linked; at the first sign-in, by
 * email (preferred_username or email, lower-case) to an active staff account that isn't linked yet, which then gets
 * linked. The break-glass admin is never linked or signed in this way. A disabled or unknown account is refused.
 *
 * Security assumptions: everything from the browser (code, state, error text) and from Microsoft (tokens, keys) is
 * untrusted until checked here. State and nonce are 128-bit random values compared in constant time, used once and
 * valid 10 minutes. The callback is reachable without signing in (it's how people sign in); it never signs anyone in
 * unless every check passed. Error text from Microsoft is cut and escaped by the caller's flash().
 */
final class SignIn
{
    /** A sign-in started here must come back within this many seconds. */
    public const FLOW_TTL = 600;
    /** Leeway for the id token's times (clock differences). */
    private const LEEWAY = 300;

    /**
     * The address to send the browser to, and the flow kept in the session. $next is where to go afterwards (already a
     * safe same-site path). $linkUid: a signed-in admin's "Test sign-in" from the settings page: the Microsoft account
     * must then be that admin's own (it links it and keeps them signed in). $hint: an email for login_hint, or ''.
     */
    public static function begin(string $next, ?int $linkUid = null, string $hint = ''): string
    {
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $_SESSION['sso_flow'] = ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'next' => $next, 'at' => time(), 'link' => $linkUid];
        $q = http_build_query(array_filter([
            'client_id' => Sso::appId(),
            'response_type' => 'code',
            'redirect_uri' => Sso::redirectUri(),
            'response_mode' => 'query',
            'scope' => implode(' ', Sso::SCOPES),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
            'login_hint' => filter_var($hint, FILTER_VALIDATE_EMAIL) ? $hint : null,
        ]));
        return Sso::loginBase() . '/' . rawurlencode(Sso::tenant()) . '/oauth2/v2.0/authorize?' . $q;
    }

    /**
     * Finishes the sign-in from the callback's query ($q: the untrusted $_GET). Returns ['uid' => int, 'oid' =>
     * string, 'next' => string, 'link' => ?int, 'note' => string] for the caller to sign in (Auth::completeMicrosoftLogin)
     * or link. Throws SignInException with a message for the person when anything doesn't check out; the flow is used
     * up either way.
     */
    public static function complete(array $q): array
    {
        $flow = $_SESSION['sso_flow'] ?? null;
        unset($_SESSION['sso_flow']);
        $state = is_string($q['state'] ?? null) ? $q['state'] : '';
        if (!is_array($flow) || !is_string($flow['state'] ?? null) || $state === '' || !hash_equals($flow['state'], $state)) {
            throw new SignInException('That sign-in didn\'t start here or was already used. Start again.', 'state');
        }
        if (time() - (int) ($flow['at'] ?? 0) > self::FLOW_TTL) {
            throw new SignInException('That sign-in took too long. Start again.', 'expired');
        }
        if (isset($q['error'])) {
            // Microsoft refused (a blocked or disabled account, a cancelled sign-in, missing consent): its message, cut
            $desc = is_string($q['error_description'] ?? null) ? $q['error_description'] : (is_string($q['error']) ? $q['error'] : '');
            // Microsoft appends "Trace ID: …", "Correlation ID: …" and a timestamp on new lines: cut those, then any control characters
            $desc = preg_replace('/\s*(Trace ID|Correlation ID|Timestamp):.*$/s', '', mb_scrub($desc, 'UTF-8')) ?? '';
            $desc = mb_strimwidth(trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $desc) ?? ''), 0, 240, '…');
            throw new SignInException('Microsoft didn\'t sign you in' . ($desc !== '' ? ": $desc" : '.'), 'refused');
        }
        $code = is_string($q['code'] ?? null) ? $q['code'] : '';
        if ($code === '' || strlen($code) > 4096) {
            throw new SignInException('Microsoft didn\'t send a sign-in back. Start again.', 'nocode');
        }
        if (!Sso::ready()) {
            throw new SignInException('Microsoft sign-in isn\'t set up.', 'notready');
        }
        try {
            $r = Sso::post(Sso::tokenUrl(), ['grant_type' => 'authorization_code', 'client_id' => Sso::appId(), 'code' => $code,
                'redirect_uri' => Sso::redirectUri(), 'code_verifier' => (string) $flow['verifier'], 'scope' => implode(' ', Sso::SCOPES)] + Sso::clientAuth());
        } catch (\Throwable $e) {
            throw new SignInException('Microsoft didn\'t accept the sign-in: ' . safe_error($e), 'token');
        }
        $claims = self::verify(is_string($r['id_token'] ?? null) ? $r['id_token'] : '', (string) $flow['nonce']);

        $oid = strtolower($claims['oid']);
        // The name Microsoft showed (for messages only: which Align account is decided by the directory, below)
        $email = is_string($claims['preferred_username'] ?? null) ? strtolower(trim($claims['preferred_username'])) : '';
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) && mb_strlen($email) <= 190 ? $email : '';
        $bg = Sso::breakGlassId();
        $link = isset($flow['link']) ? (int) $flow['link'] : null;
        if (!Sso::enabled() && $link === null) {
            // A sign-in started before an admin turned it off (only Test sign-in works while it's off)
            throw new SignInException('Microsoft sign-in is off. Sign in with your password.', 'off', $email);
        }
        // Which Align account: the one linked to this Microsoft account, else (first sign-in) the unlinked one whose
        // email is this account's sign-in name or mail address in the directory
        $u = DB::one('SELECT id, email, role, is_active, m365_oid FROM users WHERE m365_oid = ?', [$oid]);
        $linkNow = false;
        if (!$u) {
            $d = self::directoryUser($oid, $email);
            $email = $d['upn'];
            $u = DB::one('SELECT id, email, role, is_active, m365_oid FROM users WHERE email IN (?, ?) ORDER BY email = ? DESC LIMIT 1',
                [$d['upn'], $d['mail'] ?? $d['upn'], $d['upn']]);
            if (!$u || !$u['is_active']) {
                throw new SignInException("There's no active Align account for $email. Ask an administrator to add you (with this email address).", 'unknown', $email);
            }
            $email = strtolower((string) $u['email']);
            if ($u['m365_oid']) {
                // The Align account is linked to a different Microsoft account (e.g. an old one): an admin unlinks it first
                throw new SignInException("$email is linked to a different Microsoft 365 account. Ask an administrator to unlink it on the Users page.", 'other', $email);
            }
            $linkNow = true;
        } elseif (!$u['is_active']) {
            throw new SignInException('Your Align account is disabled. Ask an administrator.', 'disabled', (string) $u['email']);
        }
        if ($bg !== null && (int) $u['id'] === $bg) {
            throw new SignInException('This is the break-glass account: it signs in with its password and two-factor code, not with Microsoft.', 'breakglass', (string) $u['email']);
        }
        // A test sign-in from the settings page: only the admin's own account (checked before anything is linked)
        if ($link !== null && $link !== (int) $u['id']) {
            throw new SignInException('You signed in to Microsoft as ' . ($email ?: 'someone else') . ', which isn\'t your own Align account. Sign in to Microsoft with your own account.', 'notyou', $email);
        }
        // An admin account is never linked by a sign-in alone (someone able to rename users in Entra could otherwise
        // take it over): the admin links it with Test sign-in, or another admin links it on Settings → Sign-in
        if ($linkNow && $link === null && $u['role'] === 'admin') {
            throw new SignInException("$email is an administrator account: it's linked with Test sign-in, or by another administrator on Settings → Sign-in. Ask an administrator.", 'admin', $email);
        }
        $note = 'Microsoft 365';
        if ($linkNow) {
            $linked = DB::run('UPDATE users SET m365_oid = ?, m365_upn = ?, m365_linked_at = NOW() WHERE id = ? AND m365_oid IS NULL', [$oid, $email, $u['id']])->rowCount() === 1;
            if (!$linked) {
                throw new SignInException('That account was just linked somewhere else. Start again.', 'race', $email);
            }
            \Align\Audit::log('sso.linked', "$email linked to Microsoft 365 account $oid", (int) $u['id']);
            \Align\Mail\Notify::security('Staff account linked to Microsoft 365', "$email was linked to Microsoft 365 account $oid at its first Microsoft sign-in. From now on it signs in as that Microsoft account; if that's wrong, unlink it on the Users page.");
            $note = 'Microsoft 365, account linked at this first sign-in';
        }
        // Microsoft just signed the account in, so it's enabled now: any earlier block is lifted, and it counts as checked
        DB::run('UPDATE users SET m365_upn = COALESCE(?, m365_upn), m365_checked_at = NOW(), m365_blocked_at = NULL, m365_block_reason = NULL WHERE id = ?',
            [$email !== '' ? $email : null, $u['id']]);
        return ['uid' => (int) $u['id'], 'oid' => $oid, 'next' => (string) ($flow['next'] ?? '/'), 'link' => $link, 'note' => $note];
    }

    /**
     * The directory's record of the Microsoft account that is signing in for the first time (Graph, app token):
     * ['upn' => string, 'mail' => ?string], lowercased. Refuses guests (B2B accounts from other organizations) and
     * accounts the directory doesn't know. The Align account is matched on these, not on the id token's
     * preferred_username or email claims, which other tenants (guests) or the user can set. $shown: the name
     * Microsoft showed, for messages.
     */
    public static function directoryUser(string $oid, string $shown): array
    {
        try {
            $r = Sso::graphGet('/users/' . rawurlencode($oid) . '?$select=id,userType,userPrincipalName,mail', 10);
        } catch (\Align\M365\M365Exception $e) {
            if ($e->status === 404) {
                throw new SignInException("There's no active Align account for " . ($shown ?: 'that Microsoft account') . '. Ask an administrator to add you (with this email address).', 'unknown', $shown);
            }
            throw new SignInException('Align couldn\'t look up your account in Microsoft 365: ' . $e->getMessage(), 'directory', $shown);
        } catch (\Throwable $e) {
            throw new SignInException('Align couldn\'t look up your account in Microsoft 365: ' . safe_error($e), 'directory', $shown);
        }
        if (!is_array($r) || ($r['userType'] ?? null) !== 'Member') {
            throw new SignInException('Guest accounts can\'t sign in to Align. Sign in with your own organization account.', 'guest', $shown);
        }
        $norm = function ($v): ?string {
            $v = is_string($v) ? strtolower(trim($v)) : '';
            return filter_var($v, FILTER_VALIDATE_EMAIL) && mb_strlen($v) <= 190 ? $v : null;
        };
        $upn = $norm($r['userPrincipalName'] ?? null);
        if ($upn === null) {
            throw new SignInException('Microsoft didn\'t say which account signed in. Try again.', 'noemail', $shown);
        }
        return ['upn' => $upn, 'mail' => $norm($r['mail'] ?? null)];
    }

    /**
     * The checked claims of an id token: RS256 with a current signing key of the tenant, issuer and tid the MSP's
     * tenant, aud this app, not expired (and not from the future), the nonce of this sign-in, and an oid that is a
     * GUID. Throws SignInException otherwise.
     */
    public static function verify(string $jwt, string $nonce): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new SignInException('Microsoft\'s answer wasn\'t a sign-in token. Start again.', 'token');
        }
        $dec = fn(string $s) => base64_decode(strtr($s, '-_', '+/'), true);
        $head = json_decode((string) $dec($parts[0]), true);
        $claims = json_decode((string) $dec($parts[1]), true);
        $sig = $dec($parts[2]);
        if (!is_array($head) || !is_array($claims) || $sig === false || ($head['alg'] ?? '') !== 'RS256' || !is_string($head['kid'] ?? null)) {
            throw new SignInException('Microsoft\'s sign-in token isn\'t in the expected form.', 'token');
        }
        $pem = self::signingKey($head['kid']);
        $pub = $pem ? openssl_pkey_get_public($pem) : false;
        if (!$pub || openssl_verify($parts[0] . '.' . $parts[1], $sig, $pub, OPENSSL_ALGO_SHA256) !== 1) {
            throw new SignInException('Microsoft\'s sign-in token didn\'t check out (signature). Start again.', 'signature');
        }
        $tenant = Sso::tenant();
        $now = time();
        $problem = match (true) {
            !is_string($claims['tid'] ?? null) || strtolower($claims['tid']) !== $tenant => 'That account isn\'t from your organization\'s Microsoft 365. Sign in with your work account.',
            ($claims['iss'] ?? '') !== Sso::loginBase() . '/' . $tenant . '/v2.0' => 'Microsoft\'s sign-in token came from an unexpected issuer.',
            !is_string($claims['aud'] ?? null) || strtolower($claims['aud']) !== Sso::appId() => 'Microsoft\'s sign-in token is for a different app.',
            !is_numeric($claims['exp'] ?? null) || (int) $claims['exp'] < $now - self::LEEWAY => 'Microsoft\'s sign-in token has expired. Start again.',
            (is_numeric($claims['nbf'] ?? null) && (int) $claims['nbf'] > $now + self::LEEWAY) || (is_numeric($claims['iat'] ?? null) && (int) $claims['iat'] > $now + self::LEEWAY)
                => 'Microsoft\'s sign-in token isn\'t valid yet (check the server\'s clock).',
            !is_string($claims['nonce'] ?? null) || $nonce === '' || !hash_equals($nonce, $claims['nonce']) => 'That sign-in token belongs to a different sign-in. Start again.',
            !is_string($claims['oid'] ?? null) || !preg_match(Entra::GUID, $claims['oid']) => 'Microsoft didn\'t say which account signed in.',
            default => null,
        };
        if ($problem !== null) {
            throw new SignInException($problem, 'claims');
        }
        return $claims;
    }

    /**
     * The PEM certificate of the tenant's signing key $kid, from its published keys (cached a day in settings; fetched
     * again, at most every 5 minutes, when $kid isn't among them: Microsoft rolls its keys). Null when unknown.
     */
    private static function signingKey(string $kid): ?string
    {
        $keys = json_decode((string) Settings::get('sso_jwks', ''), true);
        $at = (int) Settings::get('sso_jwks_at', '0');
        $find = function ($keys) use ($kid): ?string {
            foreach (is_array($keys) ? $keys : [] as $k) {
                if (is_array($k) && ($k['kid'] ?? null) === $kid && is_string($k['x5c'][0] ?? null) && preg_match('#^[A-Za-z0-9+/=]+\z#', $k['x5c'][0])) {
                    return "-----BEGIN CERTIFICATE-----\n" . chunk_split($k['x5c'][0], 64, "\n") . "-----END CERTIFICATE-----\n";
                }
            }
            return null;
        };
        $pem = $at > time() - 86400 ? $find($keys) : null;
        if ($pem !== null || $at > time() - 300) {
            return $pem;
        }
        try {
            $r = (new \Align\Http\HttpClient(10, 1))->request('GET', Sso::loginBase() . '/' . rawurlencode(Sso::tenant()) . '/discovery/v2.0/keys', ['Accept' => 'application/json'], null, true);
        } catch (\Throwable) {
            return $find($keys); // keep using the keys we have when Microsoft can't be reached
        }
        $fresh = is_array($r['json']['keys'] ?? null) ? array_values(array_filter($r['json']['keys'], 'is_array')) : [];
        // Only what's needed: id and certificate, at most 50 keys
        $fresh = array_slice(array_map(fn($k) => ['kid' => is_string($k['kid'] ?? null) ? mb_substr($k['kid'], 0, 200) : '', 'x5c' => [is_string($k['x5c'][0] ?? null) ? $k['x5c'][0] : '']], $fresh), 0, 50);
        Settings::set('sso_jwks', (string) json_encode($fresh));
        Settings::set('sso_jwks_at', (string) time());
        return $find($fresh);
    }
}
