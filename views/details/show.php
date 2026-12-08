<?php
/**
 * 2.44.0 The client confirms or corrects the details their documents use (ClientFieldsController::show).
 * Each field is filled in with the value the MSP has now (sent_value); leaving it as it is confirms it.
 * @var array $r the request with its fields, $company, string $token. All text escaped.
 */
use Align\Docs\Fields;
?>
<div class="card card-body">
  <h1 class="h4 mb-1">A few details for your policies</h1>
  <p class="text-muted"><?= e($company['name']) ?> is preparing <?= e($r['client_name']) ?>'s security policies. Check each detail below: keep it if it's right, correct it if not, and fill in what's empty. Tick <b>Doesn't apply</b> when something isn't relevant to you, and leave anything you don't know blank.</p>
  <?php if ($r['message']): ?><div class="alert alert-light border small"><?= nl2br(e((string) $r['message'])) ?></div><?php endif; ?>
  <form method="post" action="/portal/details/<?= e($token) ?>">
    <?= csrf_field() ?>
    <?php foreach ($r['fields'] as $f): [$label, $help, $type, , $options, $max] = Fields::FIELDS[$f['field']]; $k = (string) $f['field']; $cur = (string) $f['sent_value']; ?>
      <div class="border rounded p-3 mb-3" data-detail="<?= e($k) ?>">
        <label class="form-label fw-bold mb-1" for="d-<?= e($k) ?>"><?= e($label) ?></label>
        <p class="small text-muted mb-2"><?= e($help) ?></p>
        <?php if ($type === 'select'): ?>
          <select class="form-select" id="d-<?= e($k) ?>" name="v[<?= e($k) ?>]">
            <option value="">Not sure</option>
            <?php foreach ($options as $o): ?><option value="<?= e($o) ?>" <?= $cur === $o ? 'selected' : '' ?>><?= e(ucfirst($o)) ?></option><?php endforeach; ?>
          </select>
        <?php else: ?>
          <?php /* (review) type text: a stored value that isn't an address mustn't block the whole page from sending */ ?>
          <input class="form-control" id="d-<?= e($k) ?>" name="v[<?= e($k) ?>]" value="<?= e($cur) ?>" maxlength="<?= (int) $max ?>" type="text"<?= $type === 'email' ? ' inputmode="email" autocomplete="email"' : '' ?>>
        <?php endif; ?>
        <?php if ($cur !== ''): ?><div class="form-text">What we have now. Keep it if it's right.</div><?php endif; ?>
        <div class="form-check small mt-2 mb-0"><input class="form-check-input" type="checkbox" name="c[<?= e($k) ?>]" value="1" id="c-<?= e($k) ?>">
          <label class="form-check-label" for="c-<?= e($k) ?>"><?= $cur !== '' ? 'This no longer applies: remove it' : 'Doesn\'t apply to us' ?></label></div>
      </div>
    <?php endforeach; ?>
    <button class="btn btn-primary"><i class="fas fa-paper-plane me-1"></i>Send</button>
    <p class="small text-muted mt-2 mb-0">Details you leave blank stay open on this link until it expires. <?= e($company['name']) ?> reviews each answer before it goes into your policies.</p>
  </form>
</div>
