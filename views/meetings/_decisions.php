<?php
/**
 * 2.53.0 What the client decided in the meeting, and ($decide) the projects still waiting with their buttons.
 * @var array $m, $waiting, $decided (Meetings\Decisions); string $stage; bool $canEdit, $decide. Every value is escaped.
 */
use Align\Roadmap\Plan;
use Align\Roadmap\Roadmap;

$to = '/meetings/' . (int) $m['id'] . '/decide';
$quarters = array_filter(Plan::quarters(), fn($q) => !$q['past']);
/** What a project costs, for people. */
$cost = fn(array $p): string => implode(' + ', array_filter([(float) $p['cost'] ? money($p['cost']) : '', (float) $p['recurring_monthly'] ? money($p['recurring_monthly']) . ' a month' : '']));
$label = fn(?string $q): string => $q ? (Plan::quarterFor($q)['label'] ?? quarter_label($q)) : '';
/** Undo for one project; returns escaped HTML. */
$undo = fn(array $p): string => $canEdit ? '<form method="post" action="' . $to . '" class="ms-auto">' . csrf_field() . '<input type="hidden" name="stage" value="' . e($stage) . '"><input type="hidden" name="item" value="' . (int) $p['id'] . '"><button class="btn btn-xs btn-default" name="decision" value="undo" aria-label="' . e('Undo: ' . $p['title']) . '">Undo</button></form>' : '';
?>
<div class="card card-dark" id="decisions">
  <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-gavel me-2"></i>Decisions</h3></div>
  <ul class="list-group list-group-flush">
    <?php foreach ($decided as $p): [$word, $icon] = ['approved' => ['Approved', 'fa-circle-check text-success'], 'declined' => ['Declined', 'fa-circle-xmark text-danger'], 'later' => ['Later', 'fa-clock text-muted']][$p['decision']];
      $same = $p['status'] === ($p['decision'] === 'later' ? 'proposed' : $p['decision']); // else what became of it since ?>
      <li class="list-group-item py-2 d-flex align-items-center" data-<?= $p['decision'] === 'later' ? 'later' : 'decided' ?>="<?= (int) $p['id'] ?>"><i class="fas fa-fw <?= $icon ?> me-2"></i>
        <div><b><?= $word ?>:</b> <?= e($p['title']) ?><div class="small text-muted"><?= e(implode(' · ', array_filter([$cost($p), $p['decision'] === 'approved' ? $label($p['set_quarter']) : '', $same ? '' : 'now ' . mb_strtolower(Roadmap::STATUSES[$p['status']][0] ?? $p['status'])]))) ?></div></div>
        <?= $p['undo'] ? $undo($p) : '' ?></li>
    <?php endforeach; ?>
    <?php if ($decide): foreach ($waiting as $p): $pid = (int) $p['id']; ?>
      <li class="list-group-item py-2" data-waiting="<?= $pid ?>">
        <div class="fw-bold"><?= e($p['title']) ?></div>
        <div class="small text-muted mb-2"><?= e(implode(' · ', array_filter([$cost($p), $label($p['target_quarter']) ?: 'No quarter yet']))) ?></div>
        <?php if ($canEdit): ?>
        <form method="post" action="<?= $to ?>" class="d-flex flex-wrap align-items-center gap-1">
          <?= csrf_field() ?><input type="hidden" name="stage" value="<?= e($stage) ?>"><input type="hidden" name="item" value="<?= $pid ?>">
          <button class="btn btn-sm btn-success" name="decision" value="approve" aria-label="<?= e('Approve: ' . $p['title']) ?>">Approve</button>
          <select name="quarter" class="form-select form-select-sm w-auto mw-100" aria-label="<?= e('Quarter if approved: ' . $p['title']) ?>">
            <option value=""><?= $p['target_quarter'] ? 'as planned' : 'no quarter' ?></option>
            <?php foreach ($quarters as $q): ?><option value="<?= e($q['start']) ?>">for <?= e($q['label']) ?></option><?php endforeach; ?></select>
          <button class="btn btn-sm btn-outline-danger" name="decision" value="decline" aria-label="<?= e('Decline: ' . $p['title']) ?>">Decline</button>
          <button class="btn btn-sm btn-default" name="decision" value="later" aria-label="<?= e('Later: ' . $p['title']) ?>">Later</button>
        </form>
        <?php endif; ?>
      </li>
    <?php endforeach; endif; ?>
    <?php if (!$decided && (!$decide || !$waiting)): ?><li class="list-group-item text-muted small"><?= $waiting ? 'None made yet.' : 'No projects waiting for a decision.' ?></li><?php endif; ?>
  </ul>
</div>
