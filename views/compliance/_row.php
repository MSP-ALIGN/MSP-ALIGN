<?php
/**
 * 2.57.0 One control on the checklist: number, title, small marks and the status buttons. @var array $c (Checklist::rows), $client,
 * $fw; bool $canEdit; bool $on (optional: the control is open). checklist.js updates it from the server's answer after a save.
 * The data-* values are for the search and the filters; everything is escaped. Without JavaScript the title opens the page with
 * this control's details and a Save button.
 */
use Align\Compliance\Compliance;

$k = (int) $c['id'];
$n = count($c['proofs']) + (trim((string) $c['evidence']) !== '' ? 1 : 0);
$late = in_array('overdue', $c['is'], true);
$plan = array_filter($c['projects'], fn($p) => $p['status'] !== 'done');
?>
<div class="ck-row" id="c<?= $k ?>" data-row="<?= $k ?>" data-is="<?= e(implode(' ', $c['is'])) ?>" data-status="<?= e($c['status']) ?>" data-seen="<?= e($c['seen']) ?>" data-projects="<?= e(implode(' ', array_column($c['projects'], 'id'))) ?>" data-ck-fill="<?= $c['status'] === 'not_assessed' && ($c['xw']['suggest'] ?? null) !== null ? 1 : 0 ?>" data-text="<?= e(mb_strtolower($c['ref'] . ' ' . $c['title'] . ' ' . $c['owner'])) ?>">
  <?php if ($canEdit): ?><input type="checkbox" class="form-check-input ck-tick" value="<?= $k ?>" data-ck-tick aria-label="Tick <?= e($c['ref'] ?: $c['title']) ?>"><?php endif; ?>
  <a class="ck-title" href="?open=<?= $k ?>#c<?= $k ?>" data-ck-open aria-expanded="<?= !empty($on) ? 'true' : 'false' ?>"><i class="fas fa-chevron-right ck-chev" aria-hidden="true"></i><span class="ck-ref"><?= e($c['ref']) ?></span> <span><?= e($c['title']) ?></span></a>
  <span class="ck-marks" data-ck-marks>
    <?php if (in_array('recheck', $c['is'], true)): ?><span class="badge text-bg-warning" data-recheck>Please re-check</span><?php endif; ?>
    <?php if ($c['slip']): /* 2.60.0 */ ?><span class="badge text-bg-danger" data-slip title="<?= e($c['slip']['what']) ?>">May have slipped</span><?php endif; ?>
    <?php if ($c['old_proof']): ?><span class="ck-mark text-warning-emphasis" title="Its newest proof is from <?= e(fmt_date($c['old_proof'])) ?>"><i class="fas fa-hourglass-end" aria-hidden="true"></i>Old proof</span><?php endif; ?>
    <?php if ($c['review'] && $c['review']['done']): ?><span class="ck-mark text-success" title="Looked at in <?= e($c['review']['name']) ?><?= $c['review']['done']['user_name'] ? ' by ' . e($c['review']['done']['user_name']) : '' ?>"><i class="fas fa-circle-check" aria-hidden="true"></i><span class="visually-hidden">Looked at in this review</span></span><?php elseif ($c['review'] && $canEdit && $c['status'] !== 'not_assessed'): ?><button type="button" class="btn btn-xs btn-outline-success" data-ck-ok data-ck-js>Still correct</button><?php endif; ?>
    <?php if ($c['owner']): ?><span class="ck-mark" title="Owner"><i class="fas fa-user" aria-hidden="true"></i><span class="visually-hidden">Owner: </span><?= e(mb_strimwidth((string) $c['owner'], 0, 18, '…')) ?></span><?php endif; ?>
    <?php if ($c['due_date']): ?><span class="ck-mark<?= $late ? ' text-danger fw-semibold' : '' ?>" title="<?= $late ? 'Overdue' : 'Due' ?>"><i class="fas fa-calendar" aria-hidden="true"></i><span class="visually-hidden"><?= $late ? 'Overdue, was due' : 'Due' ?> </span><?= e(fmt_date($c['due_date'])) ?></span><?php endif; ?>
    <?php if ($n): ?><span class="ck-mark" title="<?= $n ?> <?= $n === 1 ? 'proof' : 'proofs' ?>"><i class="fas fa-paperclip" aria-hidden="true"></i><?= $n ?><span class="visually-hidden"> <?= $n === 1 ? 'proof' : 'proofs' ?></span></span><?php endif; ?>
    <?php if (trim((string) $c['notes']) !== ''): ?><span class="ck-mark" title="Has notes"><i class="fas fa-note-sticky" aria-hidden="true"></i><span class="visually-hidden">Has notes</span></span><?php endif; ?>
    <?php if ($plan): ?><span class="ck-mark" title="On the roadmap: <?= e(reset($plan)['title']) ?>"><i class="fas fa-road" aria-hidden="true"></i><span class="visually-hidden">On the roadmap</span></span><?php endif; ?>
    <?php if (($c['check']['suggest'] ?? null) !== null && $c['check']['suggest'] !== $c['status']): ?><span class="ck-mark text-info" title="An automatic check says: <?= e(Compliance::STATUSES[$c['check']['suggest']][0]) ?>"><i class="fas fa-robot" aria-hidden="true"></i><span class="visually-hidden">An automatic check says <?= e(Compliance::STATUSES[$c['check']['suggest']][0]) ?></span></span><?php endif; ?>
    <?php if ($c['status'] === 'not_assessed' && ($c['xw']['answered'] ?? 0)): ?><span class="ck-mark text-info" title="Answered in another framework"><i class="fas fa-link" aria-hidden="true"></i><span class="visually-hidden">Answered in another framework</span></span><?php endif; ?>
  </span>
  <span class="ck-said" data-ck-said></span>
  <span class="btn-group btn-group-sm ck-status" role="group" aria-label="Status of <?= e($c['ref'] ?: $c['title']) ?>">
    <?php foreach (Compliance::STATUSES as $sk => [$label, $tone, $icon]): $sel = $c['status'] === $sk; ?>
      <button type="button" class="btn btn-outline-<?= $tone === 'light' ? 'secondary' : $tone ?><?= $sel ? ' active' : '' ?>" data-ck-status="<?= $sk ?>" aria-pressed="<?= $sel ? 'true' : 'false' ?>" title="<?= e($label) ?>" aria-label="<?= e($label) ?>"<?= $canEdit ? '' : ' disabled' ?>><i class="fas <?= $icon ?>"></i><span class="ck-label"><?= e($label) ?></span></button>
    <?php endforeach; ?>
  </span>
</div>
