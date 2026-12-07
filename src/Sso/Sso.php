<?php
declare(strict_types=1);

namespace Align\Sso;

use Align\M365\Entra;
use Align\M365\M365Exception;
use Align\Settings;

/**
 * 2.43.0 Sign in with Microsoft 365: the sign-in app and its settings (Settings → Sign-in, admins only).
 *
 * One app in the MSP's own Entra tenant, used only for staff sign-in and for asking Microsoft whether a linked
 * account is still allowed in (Status). Two ways to get it, as for Align's other Microsoft apps:
 *  - auto:   an admin signs in once with a device code (Microsoft's "Microsoft Graph Command Line Tools" client) and
 *            Align creates a single-tenant app: delegated openid, profile and email (granted for the whole
 *            organization, so nobody sees a consent screen), the User.Read.All application permission in this tenant
 *            only (to read whether an account is enabled), Application.ReadWrite.OwnedBy with itself as owner (to
 *            replace its certificate yearly, rotateIfDue()), the callback redirect URI and a certificate whose key
 *            never leaves Align.
 *  - manual: an app the MSP registered: its id, the tenant, a client secret and its expiry date.
 * Turning sign-in on (enabled()) is a separate step with a break-glass admin (breakGlassId()) who keeps signing in
 * with their password and two-factor code, so a Microsoft outage can't lock everyone out.
 *
 * Security assumptions: only admins set up, change or remove the app (SsoController checks the role; the router
 * checks CSRF). The admin's setup token is used only in provision() and never stored. Keys, certificates, the client
 * secret and the cached app token are encrypted settings. Tokens and assertions go only to Microsoft's fixed hosts;
 * the sso_login_base / sso_graph_base overrides apply only on an install that allows insecure integrations (the test
 * suites). Everything Microsoft returns is remote data: ids must be GUIDs, names are cut to their columns.
 */
final class Sso
{
    /** Delegated permissions the setup sign-in asks for: create the app and grant it its permissions. Used once, then dropped. */
    public const SETUP_SCOPES = 'https://graph.microsoft.com/Application.ReadWrite.All https://graph.microsoft.com/AppRoleAssignment.ReadWrite.All '
        . 'https://graph.microsoft.com/DelegatedPermissionGrant.ReadWrite.All https://graph.microsoft.com/User.Read';
    /** What staff sign in with: an id token naming the account, nothing else (no access to their mail or files). */
    public const SCOPES = ['openid', 'profile', 'email'];
    /** User.Read.All (Graph application permission): read whether an account is enabled, in the MSP's tenant only. */
    public const ROLE_USER_READ = 'df021288-bdef-4463-88db-98f22de89214';
    /** Certificate life and when it's replaced, as Align's other apps. */
    public const CERT_DAYS = 365;
    public const ROTATE_DAYS = 30;
    /** A new certificate waits this long before Align signs with it (Entra spreading it to all its servers). */
    public const SWITCH_AFTER = 3600;

    /** @var array{0:string,1:int}|null the app-only token for this process */
    private static ?array $token = null;

    // ---- Settings -------------------------------------------------------------------------------

    /** 'auto' (Align made the app), 'manual' (the MSP's own app and secret), or null when not set up. */
    public static function mode(): ?string
    {
        $m = Settings::get('sso_mode');
        return in_array($m, ['auto', 'manual'], true) ? $m : null;
    }

    /** Whether the app can be used: ids that look like GUIDs and a key (auto) or secret (manual) saved. */
    public static function ready(): bool
    {
        $m = self::mode();
        if (!$m || !preg_match(Entra::GUID, self::appId()) || !preg_match(Entra::GUID, self::tenant())) {
            return false;
        }
        return $m === 'auto' ? Settings::hasSecret('sso_key_pem') && Settings::hasSecret('sso_cert_pem') : Settings::hasSecret('sso_secret');
    }

    /**
     * Whether Microsoft sign-in is turned on and enforced: the app is ready and an admin switched it on. While it is,
     * staff sign in only with Microsoft (except the break-glass admin), and linked accounts are checked every few
     * minutes (Status).
     */
    public static function enabled(): bool
    {
        return Settings::get('sso_enabled') === '1' && self::ready();
    }

    /** The app's (client) id, lower-case, or ''. Public information (it's in every sign-in link). */
    public static function appId(): string
    {
        return strtolower((string) Settings::get('sso_app_id', ''));
    }

    /** The MSP's tenant id, lower-case, or ''. Only accounts of this tenant can sign in. */
    public static function tenant(): string
    {
        return strtolower((string) Settings::get('sso_tenant', ''));
    }

    /**
     * The break-glass admin's user id, or null: the one staff account that keeps signing in with its password and
     * two-factor code while Microsoft sign-in is on. It only counts while the account is an active admin with
     * two-factor sign-in set up (re-checked on every use, so demoting or disabling it takes the exception away).
     */
    public static function breakGlassId(): ?int
    {
        $id = (int) Settings::get('sso_breakglass_id', '0');
        if ($id <= 0) {
            return null;
        }
        $ok = \Align\DB::value("SELECT 1 FROM users WHERE id = ? AND is_active = 1 AND role = 'admin' AND totp_enabled = 1", [$id]);
        return $ok ? $id : null;
    }

    /** What the settings page shows: mode, ids, names, expiry, rotation, the break-glass admin (no secrets). */
    public static function info(): array
    {
        return ['mode' => self::mode(), 'ready' => self::ready(), 'enabled' => self::enabled(), 'app_id' => self::appId(), 'tenant' => self::tenant(),
            'tenant_name' => (string) Settings::get('sso_tenant_name', ''), 'app_name' => (string) Settings::get('sso_app_name', ''),
            'expires' => self::mode() === 'auto' ? Settings::get('sso_cert_expires') : Settings::get('sso_secret_expires'),
            'set_up_at' => Settings::get('sso_set_up_at'), 'rotated_at' => Settings::get('sso_rotated_at'), 'rotate_error' => Settings::get('sso_rotate_error'),
            'breakglass_id' => self::breakGlassId(), 'breakglass_set' => (int) Settings::get('sso_breakglass_id', '0'), 'enabled_at' => Settings::get('sso_enabled_at')];
    }

    /** Days until the certificate (auto) or secret (manual) expires, or null when unknown. */
    public static function daysLeft(): ?int
    {
        $d = self::info()['expires'];
        return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? (int) floor((strtotime("$d 00:00:00") - strtotime(date('Y-m-d'))) / 86400) : null;
    }

    /** Where Microsoft sends staff back after signing in (registered on the app). From base_url, as the other apps. */
    public static function redirectUri(): string
    {
        return \Align\Portal\PortalAuth::baseUrl() . '/login/microsoft/callback';
    }

    /** The Entra sign-in host (override: test installs only, so a database value can't send secrets elsewhere). */
    public static function loginBase(): string
    {
        $o = \Align\Config::get('allow_insecure_integrations', false) ? Settings::get('sso_login_base') : null;
        return rtrim((string) ($o ?: 'https://login.microsoftonline.com'), '/');
    }

    /** The Graph host (override: test installs only). */
    public static function graphBase(): string
    {
        $o = \Align\Config::get('allow_insecure_integrations', false) ? Settings::get('sso_graph_base') : null;
        return rtrim((string) ($o ?: 'https://graph.microsoft.com/v1.0'), '/');
    }

    /** The token endpoint of the MSP's tenant. */
    public static function tokenUrl(): string
    {
        return self::loginBase() . '/' . rawurlencode(self::tenant()) . '/oauth2/v2.0/token';
    }

    /**
     * Saves an app the MSP registered (manual mode), or renews its secret. Replacing the app Align made, or another
     * app, is refused while sign-in is on (people would be signed in to an app that no longer works). Admins only
     * (caller). Values are untrusted: GUIDs, a one-line secret, a real date. Throws \InvalidArgumentException.
     */
    public static function saveManual(string $appId, string $tenant, string $secret, string $expires): void
    {
        $appId = strtolower(trim($appId));
        $tenant = strtolower(trim($tenant));
        if (!preg_match(Entra::GUID, $appId) || !preg_match(Entra::GUID, $tenant)) {
            throw new \InvalidArgumentException('The application (client) ID and the directory (tenant) ID are both GUIDs, like 1a2b3c4d-....');
        }
        if (self::ready() && (self::mode() !== 'manual' || self::appId() !== $appId)) {
            throw new \InvalidArgumentException('A sign-in app is already set up. Remove it first (turn Microsoft sign-in off before that).');
        }
        if (self::enabled() && self::tenant() !== $tenant) {
            throw new \InvalidArgumentException('Turn Microsoft sign-in off before changing the tenant.');
        }
        $secret = trim($secret);
        $keep = self::mode() === 'manual' ? Settings::secret('sso_secret') : null;
        if ($secret === '' && $keep === null) {
            throw new \InvalidArgumentException('Paste the client secret (its Value, not its Secret ID).');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $secret) || strlen($secret) > 500) {
            throw new \InvalidArgumentException('The client secret can\'t contain line breaks. Paste it again.');
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $expires, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new \InvalidArgumentException('Enter the date the client secret expires (it\'s shown next to the secret in Entra ID).');
        }
        $wasOn = Settings::get('sso_enabled');
        self::clearApp();
        Settings::set('sso_enabled', $wasOn); // renewing the secret of the same app keeps sign-in as it was
        Settings::set('sso_mode', 'manual');
        Settings::set('sso_app_id', $appId);
        Settings::set('sso_tenant', $tenant);
        Settings::set('sso_secret_expires', $expires);
        Settings::set('sso_set_up_at', date('Y-m-d H:i:s'));
        Settings::setSecret('sso_secret', $secret !== '' ? $secret : (string) $keep);
    }

    /**
     * Removes the app from Align (ids, keys, certificate, secret, rotation state, cached token and signing keys).
     * Refused while sign-in is on (the caller turns it off first). The app stays in Entra ID. Linked accounts keep
     * their link, so a new app in the same tenant works for them at once. Admins only (caller).
     */
    public static function forget(): void
    {
        if (self::enabled()) {
            throw new \RuntimeException('Turn Microsoft sign-in off first.');
        }
        self::clearApp();
    }

    /** Clears everything about the app, sign-in switched off with it. */
    private static function clearApp(): void
    {
        foreach (['sso_key_pem', 'sso_cert_pem', 'sso_secret', 'sso_old_key_pem', 'sso_old_cert_pem', 'sso_next_key_pem', 'sso_next_cert_pem', 'sso_token_cache'] as $k) {
            Settings::clearSecret($k);
        }
        foreach (['sso_mode', 'sso_app_id', 'sso_app_object_id', 'sso_tenant', 'sso_tenant_name', 'sso_app_name', 'sso_cert_expires', 'sso_cert_key_id',
                'sso_old_key_id', 'sso_next_key_id', 'sso_next_expires', 'sso_next_since', 'sso_secret_expires', 'sso_rotated_at', 'sso_rotate_error',
                'sso_set_up_at', 'sso_enabled', 'sso_jwks', 'sso_jwks_at'] as $k) {
            Settings::set($k, null);
        }
        self::$token = null;
    }

    // ---- Setup: device code sign-in, then create the app ----------------------------------------

    /** Starts the setup sign-in (device code); see Entra::deviceStart(). */
    public static function startSetup(): array
    {
        return Entra::deviceStart(self::loginBase(), self::SETUP_SCOPES);
    }

    /** Asks whether the admin finished signing in; once they have, creates the app. ['status' => 'pending'|'done'|'error', 'message']. */
    public static function pollSetup(string $deviceCode): array
    {
        $r = Entra::devicePoll(self::loginBase(), $deviceCode);
        return $r['status'] === 'token' ? ['status' => 'done', 'message' => self::provision($r['token'])] : $r;
    }

    /**
     * Creates the app with the admin's token: reads Graph's delegated permission ids, creates the single-tenant app,
     * its service principal, the organization-wide grant of openid/profile/email, User.Read.All and
     * Application.ReadWrite.OwnedBy (this tenant only) and itself as owner. Saves the settings only once all of that
     * worked (deleting the app again if a step failed). Returns a line for the admin.
     */
    private static function provision(string $token): string
    {
        if (self::ready()) {
            throw new \RuntimeException('A sign-in app is already set up. Remove it first.');
        }
        $call = fn(string $m, string $p, ?array $b = null) => Entra::graphWith(self::graphBase(), $token, $m, $p, $b);
        $org = $call('GET', '/organization?$select=id,displayName')['value'][0] ?? null;
        $tenant = is_array($org) && is_string($org['id'] ?? null) && preg_match(Entra::GUID, $org['id']) ? strtolower($org['id']) : null;
        if (!$tenant) {
            throw new \RuntimeException('Couldn\'t read your Microsoft 365 organization. Sign in with an admin account of your own tenant.');
        }
        $gsp = $call('GET', '/servicePrincipals?$filter=' . rawurlencode("appId eq '" . Entra::GRAPH_APP . "'") . '&$select=id,oauth2PermissionScopes')['value'][0] ?? null;
        $graphSp = is_array($gsp) && is_string($gsp['id'] ?? null) && preg_match(Entra::GUID, $gsp['id']) ? $gsp['id'] : null;
        $ids = [];
        foreach (is_array($gsp['oauth2PermissionScopes'] ?? null) ? $gsp['oauth2PermissionScopes'] : [] as $sc) {
            if (is_array($sc) && in_array($sc['value'] ?? null, self::SCOPES, true) && is_string($sc['id'] ?? null) && preg_match(Entra::GUID, $sc['id'])) {
                $ids[$sc['value']] = $sc['id'];
            }
        }
        if (!$graphSp || array_diff(self::SCOPES, array_keys($ids))) {
            throw new \RuntimeException('Couldn\'t read Microsoft Graph\'s permissions in your tenant. Try again.');
        }
        [$keyPem, $certPem, $der, $expires] = Entra::makeCertificate('MSP Align sign-in', self::CERT_DAYS);
        $name = mb_substr(\Align\Branding::name() . ' sign-in', 0, 120);
        $app = $call('POST', '/applications', [
            'displayName' => $name,
            'signInAudience' => 'AzureADMyOrg', // this tenant's accounts only
            'web' => ['redirectUris' => [self::redirectUri()]],
            'requiredResourceAccess' => [['resourceAppId' => Entra::GRAPH_APP, 'resourceAccess' => [
                ...array_map(fn($id) => ['id' => $id, 'type' => 'Scope'], array_values($ids)),
                ['id' => self::ROLE_USER_READ, 'type' => 'Role'],
                ['id' => Entra::ROLE_OWNED_BY, 'type' => 'Role'],
            ]]],
            'keyCredentials' => [['type' => 'AsymmetricX509Cert', 'usage' => 'Verify', 'key' => $der, 'displayName' => 'MSP Align ' . date('Y-m-d')]],
        ]);
        $appId = is_string($app['appId'] ?? null) && preg_match(Entra::GUID, $app['appId']) ? strtolower($app['appId']) : null;
        $objectId = is_string($app['id'] ?? null) && preg_match(Entra::GUID, $app['id']) ? strtolower($app['id']) : null;
        if (!$appId || !$objectId) {
            throw new \RuntimeException('Microsoft didn\'t create the app. Sign in as a Global Administrator (or Application Administrator plus Privileged Role Administrator).');
        }
        $keyId = null;
        foreach ((array) ($app['keyCredentials'] ?? []) as $kc) {
            if (is_array($kc) && is_string($kc['keyId'] ?? null) && preg_match(Entra::GUID, $kc['keyId'])) {
                $keyId = strtolower($kc['keyId']);
            }
        }
        try {
            $sp = Entra::retry(fn() => $call('POST', '/servicePrincipals', ['appId' => $appId]));
            $spId = is_string($sp['id'] ?? null) && preg_match(Entra::GUID, $sp['id']) ? $sp['id'] : null;
            if (!$spId) {
                throw new \RuntimeException('Microsoft didn\'t create the app\'s service principal.');
            }
            // Sign-in for everyone in the organization without a consent screen; only the id token's basic claims
            Entra::retry(fn() => $call('POST', '/oauth2PermissionGrants', ['clientId' => $spId, 'consentType' => 'AllPrincipals', 'resourceId' => $graphSp,
                'scope' => implode(' ', self::SCOPES)]));
            // Reading whether accounts are enabled, and replacing its own certificate: granted here, in this tenant only
            foreach ([self::ROLE_USER_READ, Entra::ROLE_OWNED_BY] as $role) {
                Entra::retry(fn() => $call('POST', "/servicePrincipals/$graphSp/appRoleAssignedTo", ['principalId' => $spId, 'resourceId' => $graphSp, 'appRoleId' => $role]));
            }
            Entra::retry(fn() => $call('POST', "/applications/$objectId/owners/\$ref", ['@odata.id' => self::graphBase() . "/directoryObjects/$spId"]));
        } catch (\Throwable $e) {
            try {
                $call('DELETE', "/applications/$objectId");
                $left = '';
            } catch (\Throwable) {
                $left = " Delete \"$name\" under Entra ID → App registrations before trying again.";
            }
            throw new \RuntimeException(safe_error($e) . ' Granting the app its permissions needs a Global Administrator or Privileged Role Administrator.' . $left);
        }
        self::clearApp();
        Settings::setSecret('sso_key_pem', $keyPem);
        Settings::setSecret('sso_cert_pem', $certPem);
        foreach (['sso_mode' => 'auto', 'sso_app_id' => $appId, 'sso_app_object_id' => $objectId, 'sso_tenant' => $tenant,
                'sso_tenant_name' => mb_substr(is_string($org['displayName'] ?? null) ? $org['displayName'] : '', 0, 190), 'sso_app_name' => $name,
                'sso_cert_expires' => $expires, 'sso_cert_key_id' => $keyId, 'sso_set_up_at' => date('Y-m-d H:i:s')] as $k => $v) {
            Settings::set($k, $v);
        }
        return "Created \"$name\" in " . (Settings::get('sso_tenant_name') ?: 'your tenant') . '. Try it with "Test sign-in", choose the break-glass admin, then turn it on.';
    }

    // ---- Tokens ---------------------------------------------------------------------------------

    /**
     * The client authentication for the token endpoint: a certificate assertion (auto) or the client secret
     * (manual). Added to a token request's form by the caller.
     */
    public static function clientAuth(): array
    {
        if (self::mode() === 'auto') {
            return ['client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
                'client_assertion' => Entra::assertion(self::tokenUrl(), self::appId(), (string) Settings::secret('sso_key_pem'), (string) Settings::secret('sso_cert_pem'))];
        }
        return ['client_secret' => (string) Settings::secret('sso_secret')];
    }

    /**
     * An app-only Graph token for the MSP's tenant (User.Read.All, OwnedBy). Kept in this process and, encrypted, in
     * settings until two minutes before it expires, so the status check every few minutes doesn't sign in each time.
     * $timeout: seconds for the request (short when a person is waiting). Throws M365Exception.
     */
    public static function appToken(int $timeout = 10): string
    {
        if (self::$token && self::$token[1] > time() + 120) {
            return self::$token[0];
        }
        $c = json_decode((string) Settings::secret('sso_token_cache'), true);
        if (is_array($c) && is_string($c['t'] ?? null) && (int) ($c['e'] ?? 0) > time() + 120 && ($c['a'] ?? '') === self::appId()) {
            return (self::$token = [$c['t'], (int) $c['e']])[0];
        }
        $r = self::post(self::tokenUrl(), ['grant_type' => 'client_credentials', 'client_id' => self::appId(), 'scope' => 'https://graph.microsoft.com/.default'] + self::clientAuth(), $timeout);
        if (!is_string($r['access_token'] ?? null) || $r['access_token'] === '') {
            throw new M365Exception('Microsoft did not return an access token.');
        }
        self::$token = [$r['access_token'], time() + max(300, min(86400, (int) ($r['expires_in'] ?? 3600)))];
        Settings::setSecret('sso_token_cache', (string) json_encode(['t' => self::$token[0], 'e' => self::$token[1], 'a' => self::appId()]));
        return self::$token[0];
    }

    /** Forgets the cached app token (after Microsoft refused it). */
    public static function dropToken(): void
    {
        self::$token = null;
        Settings::clearSecret('sso_token_cache');
    }

    /** One Graph GET in the MSP's tenant with the app token. $path is built by the caller from fixed or encoded parts. */
    public static function graphGet(string $path, int $timeout = 10): ?array
    {
        $headers = ['Authorization' => 'Bearer ' . self::appToken($timeout), 'Accept' => 'application/json'];
        try {
            $r = (new \Align\Http\HttpClient($timeout, 1))->request('GET', self::graphBase() . $path, $headers, null, true);
        } catch (\Align\Http\HttpException $e) {
            if ($e->status === 401) {
                self::dropToken();
            }
            throw M365Exception::from($e);
        }
        return is_array($r['json'] ?? null) ? $r['json'] : null;
    }

    /** POSTs a form to the Microsoft login host with a timeout; returns the JSON answer, throws M365Exception. */
    public static function post(string $url, array $form, int $timeout = 15): array
    {
        try {
            $r = (new \Align\Http\HttpClient($timeout, 1))->request('POST', $url, ['Accept' => 'application/json'], $form, false);
        } catch (\Align\Http\HttpException $e) {
            throw M365Exception::from($e);
        }
        return is_array($r['json'] ?? null) ? $r['json'] : [];
    }

    // ---- Certificate rotation (as Mail\M365Setup::rotateIfDue, for this app) --------------------

    /**
     * Replaces the certificate in three steps over two daily runs: add a new one (when ROTATE_DAYS or fewer are
     * left, or now with $force), switch to it once it's SWITCH_AFTER old, then remove the old one. Auto apps only.
     * Returns a line for the log or null; a failure is kept in sso_rotate_error and audited once.
     */
    public static function rotateIfDue(bool $force = false): ?string
    {
        if (self::mode() !== 'auto' || !self::ready()) {
            return null;
        }
        $objectId = (string) Settings::get('sso_app_object_id');
        try {
            if (!preg_match(Entra::GUID, $objectId)) {
                throw new \RuntimeException('The app\'s object id is missing. Set it up again.');
            }
            if (Settings::get('sso_old_key_id')) {
                self::removeOldKey($objectId);
            }
            if (Settings::hasSecret('sso_next_key_pem')) {
                if (time() - (int) strtotime((string) Settings::get('sso_next_since')) < self::SWITCH_AFTER) {
                    return null;
                }
                Settings::setSecret('sso_old_key_pem', (string) Settings::secret('sso_key_pem'));
                Settings::setSecret('sso_old_cert_pem', (string) Settings::secret('sso_cert_pem'));
                Settings::set('sso_old_key_id', Settings::get('sso_cert_key_id'));
                Settings::setSecret('sso_key_pem', (string) Settings::secret('sso_next_key_pem'));
                Settings::setSecret('sso_cert_pem', (string) Settings::secret('sso_next_cert_pem'));
                Settings::set('sso_cert_key_id', Settings::get('sso_next_key_id'));
                Settings::set('sso_cert_expires', Settings::get('sso_next_expires'));
                Settings::clearSecret('sso_next_key_pem');
                Settings::clearSecret('sso_next_cert_pem');
                self::dropToken();
                foreach (['sso_next_key_id', 'sso_next_expires', 'sso_next_since', 'sso_rotate_error'] as $k) {
                    Settings::set($k, null);
                }
                Settings::set('sso_rotated_at', date('Y-m-d H:i:s'));
                self::removeOldKey($objectId);
                \Align\Audit::log('sso.rotated', 'The sign-in app now signs with its new certificate, which expires ' . Settings::get('sso_cert_expires'));
                return 'switched to the new certificate, expires ' . Settings::get('sso_cert_expires');
            }
            $left = self::daysLeft();
            if (!$force && $left !== null && $left > self::ROTATE_DAYS) {
                return null;
            }
            [$keyPem, $certPem, $der, $expires] = Entra::makeCertificate('MSP Align sign-in', self::CERT_DAYS);
            $added = Entra::graphWith(self::graphBase(), self::appToken(), 'POST', "/applications/$objectId/addKey", [
                'keyCredential' => ['type' => 'AsymmetricX509Cert', 'usage' => 'Verify', 'key' => $der, 'displayName' => 'MSP Align ' . date('Y-m-d')],
                'passwordCredential' => null,
                'proof' => Entra::proof($objectId, (string) Settings::secret('sso_key_pem'), (string) Settings::secret('sso_cert_pem')),
            ]);
            $newKeyId = is_string($added['keyId'] ?? null) && preg_match(Entra::GUID, $added['keyId']) ? strtolower($added['keyId']) : null;
            if (!$newKeyId) {
                throw new \RuntimeException('Microsoft didn\'t confirm the new certificate.');
            }
            Settings::setSecret('sso_next_key_pem', $keyPem);
            Settings::setSecret('sso_next_cert_pem', $certPem);
            Settings::set('sso_next_key_id', $newKeyId);
            Settings::set('sso_next_expires', $expires);
            Settings::set('sso_next_since', date('Y-m-d H:i:s'));
            Settings::set('sso_rotate_error', null);
            \Align\Audit::log('sso.rotated', "The sign-in app has a new certificate (expires $expires); Align switches to it on the next daily run");
            return 'new certificate added, switching to it on the next daily run';
        } catch (\Throwable $e) {
            $msg = mb_substr(safe_error($e), 0, 500);
            if (Settings::get('sso_rotate_error') !== $msg) {
                \Align\Audit::log('sso.rotate_failed', $msg);
            }
            Settings::set('sso_rotate_error', $msg);
            return 'rotation failed: ' . $msg;
        }
    }

    /** Removes the previous certificate from the app after a switch; kept for a later try when it fails. */
    private static function removeOldKey(string $objectId): void
    {
        $old = (string) Settings::get('sso_old_key_id');
        if (preg_match(Entra::GUID, $old)) {
            try {
                Entra::graphWith(self::graphBase(), self::appToken(), 'POST', "/applications/$objectId/removeKey",
                    ['keyId' => $old, 'proof' => Entra::proof($objectId, (string) Settings::secret('sso_key_pem'), (string) Settings::secret('sso_cert_pem'))]);
            } catch (\Throwable) {
                return; // the old certificate expires on its own; tried again tomorrow
            }
        }
        Settings::set('sso_old_key_id', null);
        Settings::clearSecret('sso_old_key_pem');
        Settings::clearSecret('sso_old_cert_pem');
    }
}
