<?php
/**
 * 2.54.0 A device's side panel on the lists: the main facts, why it needs attention, its backup and project, and (techs and
 * admins) its type and replacement quarter. @var array $d (evaluated device); bool $canEdit, $canPlan; string $base (the
 * values it was opened with); array|false|null $backup (Backup::deviceMap entry; false: no backup; null: no backup tool)
 * Everything from the RMM or PSA is escaped.
 */
use Align\Lifecycle\Lifecycle;
use Align\Roadmap\Plan;
use Align\Roadmap\Roadmap;

$id = (int) $d['id'];
$place = Lifecycle::placement($d);
/** One fact; $html is escaped where it's made. */
$fact = fn(string $label, string $html): string => $html === '' ? '' : '<dt>' . e($label) . '</dt><dd>' . $html . '</dd>';
$choices = Plan::choices(6);
if ($d['o_replace'] && !isset($choices[$d['o_replace']])) {
    $choices = [$d['o_replace'] => Plan::quarterFor($d['o_replace'])['label'] ?? $d['o_replace']] + $choices; // one that has passed stays chosen
}
$auto = $d['eol_date'] ? Plan::quarterFor($d['eol_date'])['label'] ?? '' : '';
?>
<div class="list-panel-head"><div class="min-w-0"><h2 class="h5 mb-0" tabindex="-1" data-panel-title><i class="fas fa-fw <?= e($d['icon']) ?> text-secondary me-1"></i><?= e($d['name']) ?></h2>
  <div class="small text-muted"><?= $d['client_id'] ? '<a href="/clients/' . (int) $d['client_id'] . '">' . e($d['client_name']) . '</a> · ' : '' ?><?= e($d['type']) ?></div></div>
  <button type="button" class="btn-close ms-auto" data-panel-close aria-label="Close"></button></div>
<div class="list-panel-body">
  <div class="mb-3"><?php require __DIR__ . '/../partials/status.php'; ?></div>
  <dl class="list-panel-facts">
    <?= $fact('Model', e(trim(short_make($d['manufacturer']) . ' ' . ($d['model'] ?? '')))) ?>
    <?= $fact('Serial', e((string) $d['serial'])) ?>
    <?= $fact('Asset tag', e((string) ($d['asset_tag'] ?? ''))) ?>
    <?= $fact('OS', $d['os_name'] ? e(os_label($d['os_name'], $d['os_build'], $d['os_rule'])) . ($d['os_rule'] ? ' <span class="text-muted">· support ' . ($d['os_rule']['eos_date'] < date('Y-m-d') ? 'ended' : 'ends') . ' ' . e(fmt_date($d['os_rule']['eos_date'])) . '</span>' : '') : e((string) $d['firmware'])) ?>
    <?= $fact('Last user', $d['last_user'] ? e(short_user($d['last_user'])) . ($d['last_contact'] ? ' <span class="text-muted">· ' . e(rel_time($d['last_contact'])) . '</span>' : '') : '') ?>
    <?= $fact('In service', $d['start_date'] ? e(fmt_date($d['start_date'], 'month')) . ($d['age_years'] !== null ? ' <span class="text-muted">· ' . e($d['age_years']) . ' yrs' . ($d['start_estimated'] ? ', estimated' : '') . '</span>' : '') : '') ?>
    <?= $fact('Warranty', $d['warranty_end'] ? e(fmt_date($d['warranty_end'])) : '') ?>
    <?= $fact('End of life', $d['eol_date'] ? e(fmt_date($d['eol_date'], 'month')) : '') ?>
    <?= $fact('Est. cost', $d['is_hardware'] && !Lifecycle::inactive($d) ? money($d['replacement_cost']) : '') ?>
    <?php if ($backup !== null && !$d['removed_at']) echo $fact('Backup', $backup === false ? ($d['device_class'] === 'server' && $d['type'] !== 'Hypervisor host' && !Lifecycle::notInUse($d) ? '<span class="text-danger">None: no job protects this server</span>' : '<span class="text-muted">None</span>')
        : (!empty($backup['exempt']) ? '<span class="text-muted">Not required</span>' : '<span class="text-' . e(tone_class($backup['tone'])) . '">' . e($backup['last_point'] ? rel_time($backup['last_point']) : 'No restore point') . '</span>')); ?>
    <?php if (!empty($d['project'])) echo $fact('Project', '<a href="/clients/' . (int) $d['project']['client_id'] . '/roadmap#modal-roadmap-' . (int) $d['project']['id'] . '">' . e($d['project']['title']) . '</a> <span class="text-muted">· ' . e(Roadmap::STATUSES[$d['project']['status']][0]) . '</span>'); ?>
    <?= $fact('IT plan', '<b>' . e($place['label']) . '</b> <span class="text-muted">· ' . e($place['reason']) . '</span>') ?>
  </dl>
  <?php if ($canEdit): ?>
    <form method="post" action="/devices/<?= $id ?>/panel" data-panel-form data-unsaved>
      <?= csrf_field() ?><input type="hidden" name="base" value="<?= e($base) ?>">
      <?php if ($canPlan): ?>
        <div class="mb-3"><label for="pd-on">Replace in</label><select id="pd-on" name="replace_on" class="form-select">
          <option value="">Automatic (end of life<?= $auto !== '' ? ', ' . e($auto) : '' ?>)</option><?php foreach ($choices as $k => $l): ?><option value="<?= e($k) ?>"<?= $d['o_replace'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="mb-3"><label for="pd-note">Reason <small class="text-muted">(optional, kept with a quarter)</small></label><input id="pd-note" name="replace_note" class="form-control" maxlength="255" value="<?= e((string) $d['o_replace_note']) ?>"></div>
      <?php elseif (!empty($d['project'])): ?><p class="small text-muted">Its project sets when it's replaced.</p><?php endif; ?>
      <div class="mb-3"><label for="pd-type">Type</label><select id="pd-type" name="device_type" class="form-select"><?php foreach (array_keys(Lifecycle::types() + [$d['type'] => 1]) as $t): ?><option<?= (string) $t === $d['type'] ? ' selected' : '' ?>><?= e((string) $t) ?></option><?php endforeach; ?></select></div>
      <button class="btn btn-primary"><i class="fas fa-check me-1"></i>Save</button>
      <a class="btn btn-default ms-1" href="/devices/<?= $id ?>">Open full page</a>
    </form>
  <?php else: ?><a class="btn btn-default" href="/devices/<?= $id ?>">Open full page</a><?php endif; ?>
</div>
