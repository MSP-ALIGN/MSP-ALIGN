<?php
/**
 * 2.54.0 A project's side panel on Projects: what it is and, for techs and admins, its title, status, priority, quarter and
 * costs. "Everything else" is the project's window (category, description, ticket, delete).
 * @var array $it (roadmap item with client_name); bool $canEdit; string $base (the values it was opened with), $back
 * (same-site path); array $devices (DeviceProjects::devicesFor). Every value is escaped.
 */
use Align\Roadmap\Plan;
use Align\Roadmap\Roadmap;

$id = (int) $it['id'];
$quarters = [];
foreach (Plan::quarters() as $q) {
    if (!$q['past'] || $it['target_quarter'] === $q['start']) {
        $quarters[$q['start']] = $q['label'] . ' (' . $q['months'] . ')';
    }
}
if ($it['target_quarter'] && !isset($quarters[$it['target_quarter']])) { // one outside the plan stays chosen
    $quarters = [$it['target_quarter'] => Plan::quarterFor($it['target_quarter'])['label'] ?? $it['target_quarter']] + $quarters;
}
$sym = e(\Align\Fmt::symbol());
$page = '/clients/' . (int) $it['client_id'] . '/roadmap';
/** One fact; $html is escaped where it's made. */
$fact = fn(string $label, string $html): string => $html === '' ? '' : '<dt>' . e($label) . '</dt><dd>' . $html . '</dd>';
?>
<div class="list-panel-head"><div class="min-w-0"><h2 class="h5 mb-0" tabindex="-1" data-panel-title><?= e($it['title']) ?></h2>
  <div class="small text-muted"><a href="/clients/<?= (int) $it['client_id'] ?>"><?= e($it['client_name']) ?></a> · <?= e(Roadmap::category($it['category'])[0]) ?></div></div>
  <button type="button" class="btn-close ms-auto" data-panel-close aria-label="Close"></button></div>
<div class="list-panel-body">
  <?php if (trim((string) $it['description']) !== ''): ?><div class="small pre-line list-panel-text mb-3"><?= e($it['description']) ?></div><?php endif; ?>
  <dl class="list-panel-facts">
    <?php if (!$canEdit) echo $fact('Status', e(Roadmap::STATUSES[$it['status']][0])) . $fact('Priority', e(Roadmap::PRIORITIES[$it['priority']][0])) . $fact('Quarter', $it['target_quarter'] ? e(Plan::quarterFor($it['target_quarter'])['label'] ?? '') : 'Unscheduled')
        . $fact('Budget', $it['cost'] !== null ? money((float) $it['cost']) : '') . $fact('Recurring', (float) $it['recurring_monthly'] ? money((float) $it['recurring_monthly']) . '/mo' : ''); ?>
    <?= $fact('Decided', $it['decided_at'] && in_array($it['status'], ['approved', 'scheduled', 'done', 'declined'], true) ? e((string) $it['decided_by_name']) . ' <span class="text-muted">· ' . e(fmt_date($it['decided_at'])) . '</span>' : '') ?>
    <?= $fact('Replaces', implode(', ', array_map(fn($x) => '<a href="/devices/' . (int) $x['id'] . '">' . e($x['name']) . '</a>', $devices))) ?>
  </dl>
  <?php if ($canEdit): ?>
    <form method="post" action="/projects/<?= $id ?>/panel" data-panel-form data-unsaved>
      <?= csrf_field() ?><input type="hidden" name="base" value="<?= e($base) ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
      <div class="mb-3"><label for="pp-title">Project</label><input id="pp-title" name="title" class="form-control" maxlength="255" required value="<?= e($it['title']) ?>"></div>
      <div class="row g-2 mb-3">
        <div class="col-6"><label for="pp-status">Status</label><select id="pp-status" name="status" class="form-select"><?php foreach (Roadmap::STATUSES as $k => [$l]): ?><option value="<?= $k ?>"<?= $k === $it['status'] ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-6"><label for="pp-prio">Priority</label><select id="pp-prio" name="priority" class="form-select"><?php foreach (Roadmap::PRIORITIES as $k => [$l]): ?><option value="<?= $k ?>"<?= $k === $it['priority'] ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="mb-3"><label for="pp-q">Target quarter</label><select id="pp-q" name="target_quarter" class="form-select"><option value="">Unscheduled</option><?php foreach ($quarters as $k => $l): ?><option value="<?= e($k) ?>"<?= $k === $it['target_quarter'] ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
      <div class="row g-2 mb-3">
        <div class="col-6"><label for="pp-cost">Budget</label><div class="input-group"><span class="input-group-text"><?= $sym ?></span><input id="pp-cost" type="number" min="0" step="any" name="cost" class="form-control" value="<?= e((string) $it['cost']) ?>"></div></div>
        <div class="col-6"><label for="pp-rec">A month</label><div class="input-group"><span class="input-group-text"><?= $sym ?></span><input id="pp-rec" type="number" min="0" step="any" name="recurring_monthly" class="form-control" value="<?= e((string) $it['recurring_monthly']) ?>"></div></div>
      </div>
      <button class="btn btn-primary"><i class="fas fa-check me-1"></i>Save</button>
      <a class="btn btn-default ms-1" href="<?= e($page) ?>#modal-roadmap-<?= $id ?>" data-lazy-modal="/projects/<?= $id ?>/form?back=<?= e(rawurlencode($back)) ?>" data-bs-target="#modal-roadmap-<?= $id ?>">Everything else…</a>
      <a class="btn btn-link" href="<?= e($page) ?>">Open the roadmap</a>
    </form>
  <?php else: ?><a class="btn btn-default" href="<?= e($page) ?>">Open the roadmap</a><?php endif; ?>
</div>
