<?php
/**
 * One line of the work list (2.52.0): what it is and where, who has it, and its buttons. A project ready to start has Not
 * yet and Ready to start; an action item Done, and its title opens its window; anything else a button to where it's fixed.
 * @var array $i (Workflow\WorkList item); string $back (same-site path); int $me; string $state ('' or 'snoozed')
 * Every value is escaped. The owner list is filled in from the page's template when opened (app.js, data-options).
 */
use Align\Roadmap\ProjectTickets;
use Align\Workflow\WorkList;

$tone = ['bad' => 'danger', 'warn' => 'warning', 'info' => 'info'][$i['tone']];
$p = $i['project']['project'] ?? null;
$it = $i['item'] ?? null;
$name = $i['title'] . ($i['client'] ? ' (' . $i['client'] . ')' : '');
$given = $i['owner_id'] !== null && !$i['by_vcio'];
?>
<li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-todo="<?= e($i['key']) ?>" data-cat="<?= e($i['category']) ?>">
  <i class="fas fa-fw <?= e($i['icon']) ?> text-<?= $tone ?> fa-lg me-2" title="<?= e(WorkList::CATEGORIES[$i['category']][0]) ?>"></i>
  <div class="todo-main">
    <?php if ($it): ?><a href="/todo?open=<?= (int) $it['id'] ?>" class="fw-bold" data-lazy-modal="/todo/items/<?= (int) $it['id'] ?>/form?back=<?= e(rawurlencode($back)) ?>" data-bs-target="#modal-work-<?= (int) $it['id'] ?>"><?= e($i['title']) ?></a>
    <?php else: ?><b><?= e($i['title']) ?></b><?php endif; ?><?php if ($i['client']): ?> <span class="text-muted">· <?= $i['client_id'] ? '<a class="text-reset" href="/clients/' . (int) $i['client_id'] . '">' . e($i['client']) . '</a>' : e($i['client']) ?></span><?php endif; ?>
    <div class="small <?= $i['group'] === 'overdue' || !empty($i['project']['overdue']) ? 'text-warning' : 'text-muted' ?>"><?= e($i['detail']) ?></div>
    <?php if ($it && $it['notes']): ?><div class="small text-muted text-truncate todo-notes"><?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', $it['notes']), 0, 160, '…')) ?></div><?php endif; ?>
    <?php if (!empty($i['project']['error'])): ?><div class="small text-danger" data-ticket-error><i class="fas fa-triangle-exclamation me-1"></i><?= e($i['project']['error']) ?></div><?php endif; ?>
    <?php if ($i['hidden']): ?><div class="small"><i class="fas fa-moon me-1"></i>Snoozed until <?= e(fmt_date($i['snooze_until'])) ?><?= $i['snoozed_by'] ? ' by ' . e($i['snoozed_by']) : '' ?></div><?php endif; ?>
  </div>
  <form method="post" action="/todo/assign" class="todo-owner"><?= csrf_field() ?><input type="hidden" name="key" value="<?= e($i['key']) ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
    <select name="owner" class="form-select form-select-sm" data-options="work-owners<?= $i['role'] === 'admin' ? '-admin' : '' ?>" data-autosubmit data-submit-when-left aria-label="<?= e('Who has it: ' . $name) ?>">
      <option value=""<?= $given ? '' : ' selected' ?>><?= $i['by_vcio'] ? e($i['owner']) . ' (vCIO)' : 'Unassigned' ?></option>
      <?php if ($given): ?><option value="<?= (int) $i['owner_id'] ?>" selected><?= e($i['owner']) ?><?= $i['owner_id'] === $me ? ' (you)' : '' ?></option><?php endif; ?>
    </select><noscript><button class="btn btn-sm btn-default mt-1">Set</button></noscript></form>
  <?php if ($p): // Not yet: the button is a month; the menu offers the other lengths with the date each comes back ?>
    <form method="post" action="/projects/<?= (int) $p['id'] ?>/snooze" class="btn-group">
      <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
      <button class="btn btn-sm btn-default" name="months" value="<?= ProjectTickets::SNOOZE_MONTHS[0] ?>" title="Hide it from To do for a month" aria-label="<?= e('Not yet: ' . $name . ', for a month') ?>">Not yet</button>
      <button type="button" class="btn btn-sm btn-default dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= e('Not yet: ' . $name . ', choose how long') ?>"></button>
      <div class="dropdown-menu dropdown-menu-end">
        <h6 class="dropdown-header">Back on To do in</h6>
        <?php foreach (ProjectTickets::SNOOZE_MONTHS as $m): ?>
          <button class="dropdown-item d-flex justify-content-between gap-4" name="months" value="<?= $m ?>"><?= $m ?> month<?= $m === 1 ? '' : 's' ?> <span class="text-muted small"><?= e(fmt_date(ProjectTickets::addMonths(date('Y-m-d'), $m), 'short')) ?></span></button>
        <?php endforeach; ?>
      </div>
    </form>
    <a href="#" class="btn btn-sm btn-primary text-nowrap" data-lazy-modal="/projects/<?= (int) $p['id'] ?>/start?back=<?= e(rawurlencode($back)) ?>" data-bs-target="#modal-start-<?= (int) $p['id'] ?>" aria-label="<?= e('Ready to start: ' . $name) ?>">Ready to start</a>
  <?php elseif ($i['hidden']): ?>
    <form method="post" action="/todo/wake"><?= csrf_field() ?><input type="hidden" name="key" value="<?= e($i['key']) ?>"><input type="hidden" name="back" value="<?= e($back) ?>"><button class="btn btn-sm btn-default" aria-label="<?= e('Back on the list now: ' . $name) ?>">Back on the list</button></form>
  <?php else: ?>
    <form method="post" action="/todo/snooze" class="dropdown"><?= csrf_field() ?><input type="hidden" name="key" value="<?= e($i['key']) ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
      <button type="button" class="btn btn-sm btn-default dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="<?= e('Snooze: ' . $name) ?>">Snooze</button>
      <div class="dropdown-menu dropdown-menu-end todo-snooze">
        <button class="dropdown-item d-flex justify-content-between gap-4" name="for" value="day" data-enter-skip>Tomorrow <span class="text-muted small"><?= e(fmt_date(date('Y-m-d', strtotime('+1 day')), 'short')) ?></span></button>
        <button class="dropdown-item d-flex justify-content-between gap-4" name="for" value="week" data-enter-skip>Next week <span class="text-muted small"><?= e(fmt_date(date('Y-m-d', strtotime('next monday')), 'short')) ?></span></button>
        <button class="dropdown-item d-flex justify-content-between gap-4" name="for" value="month" data-enter-skip>A month <span class="text-muted small"><?= e(fmt_date(ProjectTickets::addMonths(date('Y-m-d'), 1), 'short')) ?></span></button>
        <div class="dropdown-divider"></div>
        <div class="px-3 pb-1 d-flex gap-1"><input type="date" name="until" class="form-control form-control-sm" aria-label="Snooze until" min="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" max="<?= e(date('Y-m-d', strtotime('+1 year'))) ?>"><button class="btn btn-sm btn-default" name="for" value="date" data-default-submit>Set</button></div>
      </div></form>
    <?php if ($it): ?>
      <form method="post" action="/todo/items/<?= (int) $it['id'] ?>/done"><?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>"><button class="btn btn-sm btn-outline-success text-nowrap" aria-label="<?= e('Done: ' . $name) ?>"><i class="fas fa-check me-1"></i>Done</button></form>
    <?php else: ?>
      <a class="btn btn-sm btn-outline-primary text-nowrap" href="<?= e($i['link']) ?>" aria-label="<?= e($i['action'] . ': ' . $name) ?>"><?= e($i['action']) ?> <i class="fas fa-arrow-right ms-1"></i></a>
    <?php endif; ?>
  <?php endif; ?>
</li>
