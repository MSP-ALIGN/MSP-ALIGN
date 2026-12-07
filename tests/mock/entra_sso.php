<?php
/**
 * 2.43.0 Mock Microsoft Entra for "Sign in with Microsoft 365" (Sso\*), made-up data only. Included by
 * tests/mock-server.php with $path, $method and $json in scope; answers only /sso-login/..., /sso-graph/... and
 * /mock/sso-*, and returns true once it has answered.
 *
 *   /sso-login/organizations/oauth2/v2.0/devicecode|token   setup sign-in (device code; always approved)
 *   /sso-login/{tenant}/oauth2/v2.0/authorize                 the person "signs in" as state.user and is sent back
 *                                                             with a code (or state.refuse: an AADSTS error)
 *   /sso-login/{tenant}/oauth2/v2.0/token                     authorization_code (PKCE, redirect URI and client checked)
 *                                                             -> an RS256 id token signed with this mock's key;
 *                                                             client_credentials -> the app token for Graph
 *   /sso-login/{tenant}/discovery/v2.0/keys                   the signing key (x5c), kid "mock-kid-1"
 *   /sso-graph/v1.0/...                                       setup calls (setup token) and GET /users/{oid},
 *                                                             GET /users?$filter=... (app token)
 *   POST /mock/sso-set   {merges keys into the state: "user": {oid, email, name}, "refuse": "AADSTS50057: ...",
 *                         "directory": {oid: {"enabled": bool, "upn": email, "mail": email, "type": "Member"|"Guest",
 *                         "revoked": "ISO date"}}, "graph_down": bool,
 *                         "tamper": "sig"|"aud"|"tid"|"iss"|"expired"|"nonce"|"kid"|"oid", "reset": true}
 *   GET  /mock/sso-state  the state with the request log
 */
declare(strict_types=1);

$ssoState = sys_get_temp_dir() . '/align-mock-sso.json';
$ssoKey = sys_get_temp_dir() . '/align-mock-sso-key.pem';
$ssoCert = sys_get_temp_dir() . '/align-mock-sso-cert.pem';
const SSO_HOME = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';
const SSO_APP = 'cccccccc-0000-4000-8000-00000000000c';

$ssoLoad = function () use ($ssoState): array {
    $s = json_decode((string) @file_get_contents($ssoState), true);
    return is_array($s) ? $s : ['user' => null, 'directory' => [], 'codes' => [], 'log' => [], 'app' => null];
};
$ssoSave = fn(array $s) => file_put_contents($ssoState, json_encode($s), LOCK_EX);

if ($path === '/mock/sso-set') {
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $s = !empty($in['reset']) ? ['user' => null, 'directory' => [], 'codes' => [], 'log' => [], 'app' => null] : $ssoLoad();
    unset($in['reset']);
    foreach ($in as $k => $v) {
        $s[$k] = $v;
    }
    $ssoSave($s);
    $json(['ok' => true]);
    return true;
}
if ($path === '/mock/sso-state') {
    $json($ssoLoad());
    return true;
}
if (!str_starts_with($path, '/sso-login/') && !str_starts_with($path, '/sso-graph/')) {
    return false;
}

// The mock's signing key and certificate, made once
if (!is_file($ssoKey) || !is_file($ssoCert)) {
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $x = openssl_csr_sign(openssl_csr_new(['commonName' => 'mock entra'], $k, ['digest_alg' => 'sha256']), null, $k, 30, ['digest_alg' => 'sha256']);
    openssl_pkey_export($k, $pem);
    openssl_x509_export($x, $cpem);
    file_put_contents($ssoKey, $pem, LOCK_EX);
    file_put_contents($ssoCert, $cpem, LOCK_EX);
}
$b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$jwtBody = fn(string $jwt) => json_decode((string) base64_decode(strtr(explode('.', $jwt . '..')[1], '-_', '+/')), true) ?: [];
$self = 'http://' . $_SERVER['HTTP_HOST'];
$s = $ssoLoad();
$s['log'][] = $method . ' ' . $path . (isset($_POST['grant_type']) ? ' grant=' . $_POST['grant_type'] : '');
$s['log'] = array_slice($s['log'], -200);
$ssoSave($s);
$err = function (string $e, string $d, int $code = 400) use ($json) {
    http_response_code($code);
    $json(['error' => $e, 'error_description' => $d]);
};
/** The client's authentication: a certificate assertion for this token URL issued by the app, or the manual secret. */
$clientOk = function () use ($self, $path, $jwtBody, $s): bool {
    $cid = $_POST['client_id'] ?? '';
    if (isset($_POST['client_secret'])) {
        return $cid === ($s['manual_app'] ?? '') && $_POST['client_secret'] === ($s['manual_secret'] ?? '');
    }
    $a = $jwtBody((string) ($_POST['client_assertion'] ?? ''));
    return $cid === SSO_APP && ($a['iss'] ?? '') === SSO_APP && ($a['aud'] ?? '') === $self . $path && (int) ($a['exp'] ?? 0) > time();
};

if (preg_match('#^/sso-login/organizations/oauth2/v2\.0/(devicecode|token)$#', $path, $m)) {
    if ($m[1] === 'devicecode') {
        $json(['device_code' => 'sso-dc', 'user_code' => 'SSO-CODE', 'verification_uri' => 'https://microsoft.com/devicelogin', 'expires_in' => 900, 'interval' => 5]);
    } elseif (($_POST['device_code'] ?? '') === 'sso-dc') {
        $json(['token_type' => 'Bearer', 'expires_in' => 3599, 'access_token' => 'sso-setup-token']);
    } else {
        $err('invalid_grant', 'AADSTS70000: bad device code');
    }
    return true;
}
if (preg_match('#^/sso-login/([^/]+)/discovery/v2\.0/keys$#', $path)) {
    $der = preg_replace('/-----[^-]+-----|\s+/', '', (string) file_get_contents($ssoCert));
    $json(['keys' => [['kty' => 'RSA', 'use' => 'sig', 'kid' => 'mock-kid-1', 'x5c' => [$der]]]]);
    return true;
}
if (preg_match('#^/sso-login/([^/]+)/oauth2/v2\.0/authorize$#', $path, $m)) {
    $back = (string) ($_GET['redirect_uri'] ?? '');
    $st = (string) ($_GET['state'] ?? '');
    $cid = (string) ($_GET['client_id'] ?? '');
    if ($cid !== SSO_APP && $cid !== ($s['manual_app'] ?? '')) {
        http_response_code(400);
        echo 'AADSTS700016: Application not found';
        return true;
    }
    if (!empty($s['refuse'])) {
        header('Location: ' . $back . '?' . http_build_query(['error' => 'access_denied', 'error_description' => $s['refuse'] . "\r\nTrace ID: 1234", 'state' => $st]), true, 302);
        return true;
    }
    $code = bin2hex(random_bytes(12));
    $s['codes'][$code] = ['nonce' => (string) ($_GET['nonce'] ?? ''), 'challenge' => (string) ($_GET['code_challenge'] ?? ''), 'redirect' => $back,
        'client' => $cid, 'user' => $s['user'], 'tenant' => $m[1], 'scope' => (string) ($_GET['scope'] ?? '')];
    $ssoSave($s);
    header('Location: ' . $back . '?' . http_build_query(['code' => $code, 'state' => $st]), true, 302);
    return true;
}
if (preg_match('#^/sso-login/([^/]+)/oauth2/v2\.0/token$#', $path, $m)) {
    $grant = $_POST['grant_type'] ?? '';
    if (!$clientOk()) {
        $err('invalid_client', 'AADSTS7000215: Invalid client secret or assertion.', 401);
        return true;
    }
    if ($grant === 'client_credentials') {
        $json(['token_type' => 'Bearer', 'expires_in' => 3599, 'access_token' => 'sso-app-token']);
        return true;
    }
    $c = $s['codes'][$_POST['code'] ?? ''] ?? null;
    unset($s['codes'][$_POST['code'] ?? '']);
    $ssoSave($s);
    if ($grant !== 'authorization_code' || !$c || $c['redirect'] !== ($_POST['redirect_uri'] ?? '') || $c['client'] !== ($_POST['client_id'] ?? '')
        || $b64(hash('sha256', (string) ($_POST['code_verifier'] ?? ''), true)) !== $c['challenge']) {
        $err('invalid_grant', 'AADSTS70008: The provided authorization code or PKCE verifier is invalid or has expired.');
        return true;
    }
    $u = $c['user'] ?: ['oid' => '00000000-0000-4000-8000-000000000000', 'email' => 'nobody@example.test', 'name' => 'Nobody'];
    $t = $s['tamper'] ?? '';
    $tid = $t === 'tid' ? 'dddddddd-0000-4000-8000-00000000000d' : $c['tenant'];
    $now = time();
    $claims = ['iss' => $t === 'iss' ? 'https://evil.example/' . $tid . '/v2.0' : $self . '/sso-login/' . $tid . '/v2.0', 'aud' => $t === 'aud' ? 'eeeeeeee-0000-4000-8000-00000000000e' : $c['client'],
        'tid' => $tid, 'oid' => $t === 'oid' ? 'not-a-guid' : $u['oid'], 'preferred_username' => $u['email'], 'name' => $u['name'] ?? '', 'nonce' => $t === 'nonce' ? 'other' : $c['nonce'],
        'iat' => $now, 'nbf' => $now, 'exp' => $t === 'expired' ? $now - 3600 : $now + 3600, 'ver' => '2.0'];
    $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $t === 'kid' ? 'unknown-kid' : 'mock-kid-1']));
    $body = $b64(json_encode($claims, JSON_UNESCAPED_SLASHES));
    if ($t === 'sig') {
        // signed by a different key: looks right, doesn't verify
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_sign("$head.$body", $sig, $other, OPENSSL_ALGO_SHA256);
    } else {
        openssl_sign("$head.$body", $sig, openssl_pkey_get_private((string) file_get_contents($ssoKey)), OPENSSL_ALGO_SHA256);
    }
    $json(['token_type' => 'Bearer', 'expires_in' => 3599, 'access_token' => 'sso-user-token', 'id_token' => "$head.$body." . $b64($sig)]);
    return true;
}

// ---- Graph ----
$sub = substr($path, strlen('/sso-graph/v1.0'));
$auth = substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', 7);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$no = function (int $code, string $c, string $msg) use ($json) {
    http_response_code($code);
    $json(['error' => ['code' => $c, 'message' => $msg]]);
};
if ($auth === 'sso-setup-token') {
    if (str_starts_with($sub, '/organization')) {
        $json(['value' => [['id' => SSO_HOME, 'displayName' => 'Example MSP']]]);
    } elseif ($method === 'GET' && $sub === '/servicePrincipals') {
        $json(['value' => [['id' => '99999999-0000-4000-8000-000000000099', 'oauth2PermissionScopes' => [
            ['value' => 'openid', 'id' => '37f7f235-527c-4136-accd-4a02d197296e'], ['value' => 'profile', 'id' => '14dad69e-099b-42c9-810b-d002981feec1'],
            ['value' => 'email', 'id' => '64a6cdd6-aab1-4aaf-94b8-3cc8405e90d0'], ['value' => 'User.Read', 'id' => 'e1fe6dd8-ba31-4d61-89e7-88639da4683d']]]]]);
    } elseif ($method === 'POST' && $sub === '/applications') {
        $s['app'] = ['id' => '12121212-0000-4000-8000-000000000012', 'appId' => SSO_APP, 'body' => $body, 'grants' => [], 'roles' => [], 'owners' => []];
        $ssoSave($s);
        $json(['id' => $s['app']['id'], 'appId' => SSO_APP, 'keyCredentials' => [['keyId' => '34343434-0000-4000-8000-000000000034']]]);
    } elseif ($method === 'POST' && $sub === '/servicePrincipals') {
        $json(['id' => '56565656-0000-4000-8000-000000000056', 'appId' => $body['appId'] ?? '']);
    } elseif ($method === 'POST' && $sub === '/oauth2PermissionGrants') {
        $s['app']['grants'][] = $body;
        $ssoSave($s);
        $json(['id' => 'grant-1']);
    } elseif ($method === 'POST' && preg_match('#^/servicePrincipals/[^/]+/appRoleAssignedTo$#', $sub)) {
        $s['app']['roles'][] = $body['appRoleId'] ?? '';
        $ssoSave($s);
        $json(['id' => 'role-1']);
    } elseif ($method === 'POST' && preg_match('#^/applications/[^/]+/owners/\$ref$#', $sub)) {
        $s['app']['owners'][] = $body['@odata.id'] ?? '';
        $ssoSave($s);
        http_response_code(204);
    } else {
        $no(404, 'Request_ResourceNotFound', "Not mocked: $method $sub");
    }
    return true;
}
if ($auth !== 'sso-app-token') {
    $no(401, 'InvalidAuthenticationToken', 'Access token is empty.');
    return true;
}
if (!empty($s['graph_down'])) {
    $no(503, 'serviceNotAvailable', 'Service unavailable');
    return true;
}
if ($method === 'GET' && preg_match('#^/users/([^/?]+)$#', $sub, $m)) {
    $d = $s['directory'][strtolower(rawurldecode($m[1]))] ?? null;
    if (!$d) {
        $no(404, 'Request_ResourceNotFound', "Resource '{$m[1]}' does not exist or one of its queried reference-property objects are not present.");
        return true;
    }
    $json(['id' => $m[1], 'accountEnabled' => (bool) $d['enabled'], 'userPrincipalName' => $d['upn'] ?? null, 'mail' => $d['mail'] ?? ($d['upn'] ?? null),
        'userType' => $d['type'] ?? 'Member', 'signInSessionsValidFromDateTime' => $d['revoked'] ?? '2026-01-01T00:00:00Z']);
    return true;
}
if ($method === 'GET' && $sub === '/users') {
    preg_match_all("/'((?:[^']|'')*)'/", (string) ($_GET['$filter'] ?? ''), $mm);
    $want = array_map(fn($v) => strtolower(str_replace("''", "'", $v)), $mm[1]);
    $hits = [];
    foreach ($s['directory'] as $oid => $d) {
        $mail = $d['mail'] ?? ($d['upn'] ?? '');
        if (in_array(strtolower((string) ($d['upn'] ?? '')), $want, true) || in_array(strtolower((string) $mail), $want, true)) {
            $hits[] = ['id' => $oid, 'accountEnabled' => (bool) $d['enabled'], 'userPrincipalName' => $d['upn'], 'mail' => $mail, 'userType' => $d['type'] ?? 'Member'];
        }
    }
    $json(['value' => $hits]);
    return true;
}
if ($method === 'POST' && preg_match('#^/applications/[^/]+/(addKey|removeKey)$#', $sub, $m)) {
    $m[1] === 'addKey' ? $json(['keyId' => '78787878-0000-4000-8000-000000000078']) : http_response_code(204);
    return true;
}
$no(404, 'Request_ResourceNotFound', "Not mocked: $method $sub");
return true;
