<?php
/**
 * 2.43.0 Settings → Sign-in (admins): Microsoft 365 sign-in.
 * Vars: $info (Sso::info(), no secrets), $users (active staff with their Microsoft link), $check (null, or
 * [user id => status] from "Check staff accounts"), $me (the signed-in admin), $setup (a device code sign-in in
 * progress, this admin's session), $redirectUri, $baseUrlSet, $msSession (this session is a Microsoft sign-in),
 * $checkError (the last failed status check), $daysLeft.
 * Security: every value is escaped; forms post to fixed admin routes with the CSRF field.
 */
$bgId = $info['breakglass_id'];
$admins = array_values(array_filter($users, fn($u) => $u['role'] === 'admin'));
$linked = count(array_filter($users, fn($u) => $u['m365_oid'] && (int) $u['id'] !== $bgId));
$notLinked = array_values(array_filter($users, fn($u) => !$u['m365_oid'] && (int) $u['id'] !== $bgId));
$badge = fn(string $tone, string $text) => '<span class="badge text-bg-' . $tone . '">' . e($text) . '</span>';
?>
<?= \Align\View::fetch('settings/_tabs', ['tab' => 'signin']) ?>
<?php foreach (['start', 'finish', 'cancel', 'forget', 'rotate', 'test'] as $a): ?><form method="post" action="/settings/sign-in/<?= $a === 'test' || $a === 'forget' || $a === 'rotate' ? $a : 'setup/' . $a ?>" id="sso-<?= $a ?>" class="d-none"><?= csrf_field() ?></form><?php endforeach; ?>
<div class="row">
  <div class="col-xl-7">
    <div class="card card-dark" id="sso-app">
      <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fab fa-microsoft fa-fw me-2"></i>Sign in with Microsoft 365</h3>
        <div class="card-tools"><?= $info['enabled'] ? $badge('success', 'On') : ($info['ready'] ? $badge('secondary', 'Set up, off') : $badge('light border', 'Not set up')) ?></div></div>
      <div class="card-body">
        <p class="small">Staff sign in with their Microsoft 365 work account instead of an Align password and code. Microsoft's own sign-in (and its MFA) replaces Align's two-factor step.
          While it's on, <b>an account that is blocked or deleted in Microsoft 365 can't use Align</b>: Microsoft refuses its sign-in, and Align checks every signed-in account at least every 5 minutes and signs it out.
          "Revoke sessions" in Entra ID signs the person out of Align too. One break-glass admin keeps signing in with a password and code, for when Microsoft can't be used.</p>
        <?php if (!$baseUrlSet): ?>
          <div class="alert alert-warning small py-2">Set <code>base_url</code> in the config file first: Microsoft sends people back to <code><?= e($redirectUri) ?></code>, and that address must not change.</div>
        <?php endif; ?>

        <?php if ($info['ready']): ?>
          <div class="border rounded p-2 small mb-3">
            <div class="d-flex align-items-start"><i class="fab fa-microsoft text-primary me-2 mt-1"></i>
              <div class="me-auto">
                <?php if ($info['mode'] === 'auto'): ?>
                  Align's own app <b><?= e($info['app_name']) ?></b><?= $info['tenant_name'] ? ' in ' . e($info['tenant_name']) : '' ?>, set up <?= e(fmt_date((string) $info['set_up_at'])) ?>.
                  <div class="text-muted">Certificate expires <?= e(fmt_date((string) $info['expires'])) ?> and is replaced automatically 30 days before.<?= $info['rotated_at'] ? ' Last replaced ' . e(fmt_date((string) $info['rotated_at'])) . '.' : '' ?></div>
                  <?php if ($info['rotate_error']): ?><div class="text-danger">Replacing the certificate failed: <?= e($info['rotate_error']) ?></div><?php endif; ?>
                <?php else: ?>
                  Your own app <code><?= e($info['app_id']) ?></code> in tenant <code><?= e($info['tenant']) ?></code>.
                  <div class="<?= $daysLeft !== null && $daysLeft <= 30 ? 'text-danger' : 'text-muted' ?>">Client secret expires <?= e(fmt_date((string) $info['expires'])) ?><?= $daysLeft !== null && $daysLeft <= 30 ? ': renew it in Entra ID and save the new one below, or nobody can sign in with Microsoft.' : '.' ?></div>
                <?php endif; ?>
                <div class="text-muted">Microsoft sends people back to <code><?= e($redirectUri) ?></code>.</div>
              </div>
              <div class="ms-2 text-nowrap">
                <button class="btn btn-xs btn-default" form="sso-test"<?= (int) $me['id'] === $bgId ? ' disabled title="The break-glass account doesn\'t sign in with Microsoft"' : '' ?>><i class="fab fa-microsoft me-1"></i>Test sign-in</button>
                <?php if ($info['mode'] === 'auto'): ?><button class="btn btn-xs btn-default" form="sso-rotate">Replace certificate</button><?php endif; ?>
                <?php if (!$info['enabled']): ?><button class="btn btn-xs btn-outline-danger" form="sso-forget" data-confirm="Remove the sign-in app from Align? The app stays in Entra ID (delete it there if you won't use it). Linked accounts stay linked." data-confirm-ok="Remove">Remove</button><?php endif; ?>
              </div>
            </div>
            <?php if ($msSession): ?><div class="text-success mt-1"><i class="fas fa-check me-1"></i>You're signed in with Microsoft in this session.</div><?php endif; ?>
          </div>
        <?php elseif ($setup): ?>
          <div class="border border-primary rounded p-3 small mb-3">
            <div class="fw-bold mb-2"><i class="fab fa-microsoft me-1"></i>Sign in to create Align's sign-in app</div>
            <ol class="ps-3 mb-2">
              <li class="mb-2">Open <a href="<?= e($setup['verification_uri']) ?>" target="_blank" rel="noopener"><?= e(preg_replace('#^https://#', '', $setup['verification_uri'])) ?></a> and enter this code:
                <div class="h3 fw-bold my-2 font-monospace" id="sso-user-code"><?= e($setup['user_code']) ?></div></li>
              <li class="mb-2">Sign in as a <b>Global Administrator</b> of your own Microsoft 365 and accept.</li>
              <li>Come back and press <b>Continue</b>.</li>
            </ol>
            <button class="btn btn-sm btn-primary" form="sso-finish"><i class="fas fa-arrow-right me-1"></i>Continue</button>
            <button class="btn btn-sm btn-link" form="sso-cancel">Cancel</button>
          </div>
        <?php else: ?>
          <div class="border rounded p-2 small d-flex align-items-center flex-wrap gap-2 mb-2">
            <div class="me-auto"><b>Set up with Microsoft</b> (recommended): sign in once as a Global Administrator and Align creates its own sign-in app in your tenant, with a certificate it renews itself.
              <span class="text-muted">It can sign people in (their name and email only) and read whether accounts are enabled. Nothing else: no mail, no files.</span></div>
            <button class="btn btn-sm btn-primary" form="sso-start"><i class="fab fa-microsoft me-1"></i>Set up with Microsoft</button>
          </div>
        <?php endif; ?>

        <?php if (!$info['ready'] || $info['mode'] === 'manual'): ?>
          <details class="small"<?= $info['mode'] === 'manual' && $daysLeft !== null && $daysLeft <= 30 ? ' open' : '' ?>>
            <summary><?= $info['mode'] === 'manual' ? 'Renew the client secret' : 'Or use an app you register yourself' ?></summary>
            <ol class="ps-3 mt-2 text-muted">
              <li>Entra ID → App registrations → New registration: single tenant, redirect URI (Web) <code><?= e($redirectUri) ?></code>.</li>
              <li>API permissions → Microsoft Graph: delegated <code>openid</code>, <code>profile</code>, <code>email</code>, and application <code>User.Read.All</code>. Grant admin consent.</li>
              <li>Certificates &amp; secrets → New client secret. Paste its Value below with its expiry date.</li>
            </ol>
            <form method="post" action="/settings/sign-in/manual" class="row g-2">
              <?= csrf_field() ?>
              <div class="col-md-6"><label class="small" for="sso-app-id">Application (client) ID</label><input id="sso-app-id" name="app_id" class="form-control form-control-sm" value="<?= e($info['mode'] === 'manual' ? $info['app_id'] : '') ?>" required></div>
              <div class="col-md-6"><label class="small" for="sso-tenant">Directory (tenant) ID</label><input id="sso-tenant" name="tenant" class="form-control form-control-sm" value="<?= e($info['mode'] === 'manual' ? $info['tenant'] : '') ?>" required></div>
              <div class="col-md-8"><label class="small" for="sso-secret">Client secret (Value)</label><input id="sso-secret" type="password" name="secret" class="form-control form-control-sm" autocomplete="off" placeholder="<?= $info['mode'] === 'manual' ? 'Saved; paste a new one to replace it' : '' ?>"></div>
              <div class="col-md-4"><label class="small" for="sso-expires">Secret expires</label><input id="sso-expires" type="date" name="expires" class="form-control form-control-sm" value="<?= e($info['mode'] === 'manual' ? (string) $info['expires'] : '') ?>" required></div>
              <div class="col-12"><button class="btn btn-sm btn-default">Save app</button></div>
            </form>
          </details>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($info['ready']): ?>
    <div class="card card-dark" id="sso-switch">
      <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-toggle-on fa-fw me-2"></i>Turn it on</h3></div>
      <div class="card-body">
        <form method="post" action="/settings/sign-in" data-unsaved data-confirm-rules="<?= e(json_encode([
            ['changed' => 'enabled', 'when' => '#sso-enabled:checked', 'title' => 'Turn on Microsoft 365 sign-in?', 'ok' => 'Turn on', 'danger' => true,
             'text' => 'Everyone who didn\'t sign in with Microsoft (except the break-glass admin) is signed out at their next click and signs in with Microsoft from then on.'],
            ['changed' => 'enabled', 'when' => '#sso-enabled:not(:checked)', 'title' => 'Turn off Microsoft 365 sign-in?', 'ok' => 'Turn off', 'danger' => true,
             'text' => 'Staff sign in with their Align password and two-factor code again, and accounts blocked in Microsoft 365 are no longer signed out of Align.'],
        ])) ?>">
          <?= csrf_field() ?>
          <div class="mb-3">
            <label class="small" for="sso-bg">Break-glass admin</label>
            <select id="sso-bg" name="breakglass_id" class="form-select form-select-sm">
              <option value="0">Choose…</option>
              <?php foreach ($admins as $a): ?>
                <option value="<?= (int) $a['id'] ?>"<?= (int) $a['id'] === (int) $info['breakglass_set'] ? ' selected' : '' ?><?= !$a['totp_enabled'] || $a['m365_oid'] ? ' disabled' : '' ?>><?= e($a['name'] . ' (' . $a['email'] . ')') ?><?= !$a['totp_enabled'] ? ' – no two-factor' : ($a['m365_oid'] ? ' – linked to Microsoft' : '') ?></option>
              <?php endforeach; ?>
            </select>
            <small class="text-muted">An admin account just for emergencies, not linked to Microsoft 365, with a long password and two-factor sign-in. It keeps signing in with them (under "Break-glass sign-in" on the sign-in page); every use is logged and emailed to the admins.</small>
            <?php if ($info['breakglass_set'] && !$bgId): ?><div class="text-danger small mt-1">The chosen break-glass account is no longer an active admin with two-factor sign-in. Choose another.</div><?php endif; ?>
          </div>
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="enabled" value="1" id="sso-enabled"<?= $info['enabled'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="sso-enabled">Staff sign in with Microsoft 365 only</label>
          </div>
          <p class="small text-muted">When it's on, everyone except the break-glass admin is signed out at their next click unless they signed in with Microsoft. Each person's account is linked at their first Microsoft sign-in, by their Align email address (administrators' accounts with <b>Link</b> under Staff accounts).
            <?php if (!$info['enabled']): ?>Before turning it on, press <b>Test sign-in</b> (so you stay signed in) and <a href="/settings/sign-in?check=1#sso-users">check staff accounts</a>.<?php endif; ?></p>
          <button class="btn btn-primary btn-sm"><i class="fas fa-check me-1"></i>Save</button>
        </form>
        <?php if ($info['enabled'] && $checkError): ?><div class="alert alert-warning small py-2 mt-3 mb-0">The last check with Microsoft failed: <?= e($checkError) ?> Signed-in staff keep working for up to 30 minutes after their last good check, then sign in again.</div><?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <div class="col-xl-5">
    <div class="card card-dark" id="sso-users">
      <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-users fa-fw me-2"></i>Staff accounts</h3>
        <?php if ($info['ready']): ?><div class="card-tools"><a class="btn btn-xs btn-default" href="/settings/sign-in?check=1#sso-users">Check with Microsoft 365</a></div><?php endif; ?></div>
      <div class="card-body p-0">
        <table class="table table-sm small mb-0">
          <thead><tr><th>Name</th><th>Microsoft 365</th></tr></thead>
          <tbody>
          <?php foreach ($users as $u): $id = (int) $u['id']; $c = $check[$id] ?? null; ?>
            <tr data-user="<?= $id ?>">
              <td><?= e($u['name']) ?><div class="text-muted"><?= e($u['email']) ?></div></td>
              <td>
                <?php if ($id === $bgId): ?><?= $badge('warning', 'Break-glass') ?> <span class="text-muted">password and code</span>
                <?php elseif ($u['m365_blocked_at']): ?><?= $badge('danger', $u['m365_block_reason'] === 'deleted' ? 'Deleted in Microsoft 365' : 'Blocked in Microsoft 365') ?> <span class="text-muted"><?= e(fmt_date((string) $u['m365_blocked_at'], 'datetime')) ?></span>
                <?php elseif ($u['m365_oid']): ?><?= $badge('success', 'Linked') ?> <span class="text-muted"><?= e((string) $u['m365_upn']) ?><?= $u['m365_checked_at'] ? ' · checked ' . e(rel_time((string) $u['m365_checked_at'])) : '' ?></span>
                <?php else: ?><?= $badge('light border', 'Not linked yet') ?>
                  <?php if ($info['ready']): ?><form method="post" action="/settings/sign-in/link/<?= $id ?>" class="d-inline"><?= csrf_field() ?><button class="btn btn-xs btn-default ms-1" data-link="<?= $id ?>" title="Link to the Microsoft 365 account with this email (the way administrator accounts are linked)">Link</button></form><?php endif; ?>
                <?php endif; ?>
                <?php if ($c): ?>
                  <div class="mt-1"><?= match ($c['status']) {
                      'linked', 'found' => '<span class="text-success"><i class="fas fa-check me-1"></i>' . ($c['status'] === 'found' ? 'Found: ' . e((string) $c['upn']) . ', links at first sign-in' : 'Enabled in Microsoft 365') . '</span>',
                      'blocked' => '<span class="text-danger"><i class="fas fa-ban me-1"></i>Blocked from signing in to Microsoft 365</span>',
                      'deleted' => '<span class="text-danger"><i class="fas fa-ban me-1"></i>Not in Microsoft 365 any more</span>',
                      'missing' => '<span class="text-danger"><i class="fas fa-triangle-exclamation me-1"></i>No Microsoft 365 account with this email: they can\'t sign in once it\'s on</span>',
                      'guest' => '<span class="text-danger"><i class="fas fa-triangle-exclamation me-1"></i>Only a guest account has this email: guests can\'t sign in to Align</span>',
                      'breakglass' => '',
                      default => '<span class="text-warning">Couldn\'t check: ' . e((string) $c['message']) . '</span>',
                  } ?></div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="card-footer small text-muted"><?= $linked ?> linked<?= $notLinked ? ', ' . count($notLinked) . ' not linked yet (linked at their first Microsoft sign-in; administrators with Link)' : '' ?>. Unlink an account on the <a href="/users">Users</a> page.</div>
    </div>
  </div>
</div>
