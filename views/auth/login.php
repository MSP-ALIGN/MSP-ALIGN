<?php
/**
 * Staff sign-in form. Vars: $next (already a safe same-site path, escaped again here), $microsoft (2.43.0: Microsoft
 * 365 sign-in is on: the Microsoft button leads, and the password form is only for the break-glass admin).
 */
$microsoft = !empty($microsoft);
?><p class="login-box-msg"><?= e(\Align\Branding::loginMessage()) ?></p>
<?php if ($microsoft): ?>
  <a class="btn btn-primary w-100 mb-3" href="/login/microsoft?<?= e(http_build_query(['next' => $next])) ?>" id="ms-signin"><i class="fab fa-microsoft me-2"></i>Sign in with Microsoft</a>
  <details class="small text-muted" id="breakglass">
    <summary>Break-glass sign-in</summary>
    <p class="mt-2 mb-2">Only for the emergency admin account, when Microsoft sign-in can't be used. Every use is logged and reported to the admins.</p>
<?php endif; ?>
<form method="post" action="/login">
  <?= csrf_field() ?>
  <input type="hidden" name="next" value="<?= e($next) ?>">
  <div class="input-group mb-3">
    <input type="email" name="email" class="form-control" placeholder="Email" autocomplete="username" required<?= $microsoft ? '' : ' autofocus' ?>>
    <span class="input-group-text"><span class="fas fa-envelope"></span></span>
  </div>
  <div class="input-group mb-3">
    <input type="password" name="password" class="form-control" placeholder="Password" autocomplete="current-password" required>
    <span class="input-group-text"><span class="fas fa-lock"></span></span>
  </div>
  <button class="btn <?= $microsoft ? 'btn-outline-secondary' : 'btn-primary' ?> w-100">Sign in</button>
</form>
<?php if ($microsoft): ?>
  </details>
<?php endif; ?>
