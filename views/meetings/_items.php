<?php
/**
 * 2.53.0 Action items on a meeting's page: tick off, open, and ($add) write a new one, which goes on To do.
 * @var array $m, $list (Workflow\ActionItems rows), $staff (id => name); bool $canEdit, $add; string $back (same-site
 * path), $title, $empty; ?string $hint. Every value is escaped; clients never see action items.
 */
$who = fn(array $i): string => $i['owner_name'] ?: ($m['client_id'] ? 'The client\'s vCIO' : 'No owner');
?>
<div class="card card-dark">
  <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-square-check me-2"></i><?= e($title) ?><?php if (!empty($hint)): ?> <small class="text-muted fw-normal"><?= e($hint) ?></small><?php endif; ?></h3></div>
  <ul class="list-group list-group-flush">
    <?php foreach ($list as $i): $iid = (int) $i['id']; $late = !$i['done_at'] && $i['due_date'] && $i['due_date'] < date('Y-m-d'); ?>
      <li class="list-group-item py-2 d-flex align-items-center" data-item="<?= $iid ?>">
        <div class="me-2 min-w-0"><?php if ($canEdit): ?><a href="/todo?open=<?= $iid ?>" class="<?= $i['done_at'] ? 'text-decoration-line-through text-muted' : 'fw-bold' ?>" data-lazy-modal="/todo/items/<?= $iid ?>/form?back=<?= e(rawurlencode($back)) ?>" data-bs-target="#modal-work-<?= $iid ?>"><?= e($i['title']) ?></a>
          <?php else: ?><span class="<?= $i['done_at'] ? 'text-decoration-line-through text-muted' : 'fw-bold' ?>"><?= e($i['title']) ?></span><?php endif; ?>
          <div class="small <?= $late ? 'text-warning' : 'text-muted' ?>"><?= (int) $i['client_id'] !== (int) $m['client_id'] && $i['client_name'] ? e($i['client_name']) . ' · ' : '' ?><?= e($who($i)) ?><?= $i['due_date'] ? ' · ' . ($late ? 'was due ' : 'due ') . e(fmt_date($i['due_date'])) : '' ?></div></div>
        <?php if ($canEdit): ?><form method="post" action="/todo/items/<?= $iid ?>/<?= $i['done_at'] ? 'reopen' : 'done' ?>" class="ms-auto"><?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
          <button class="btn btn-xs <?= $i['done_at'] ? 'btn-default' : 'btn-outline-success' ?> text-nowrap" aria-label="<?= e(($i['done_at'] ? 'Open again: ' : 'Done: ') . $i['title']) ?>"><?= $i['done_at'] ? 'Open again' : 'Done' ?></button></form><?php endif; ?>
      </li>
    <?php endforeach; ?>
    <?php if (!$list): ?><li class="list-group-item text-muted small"><?= e($empty) ?></li><?php endif; ?>
  </ul>
  <?php if ($add && $canEdit): ?>
    <form method="post" action="/todo/items" class="card-body py-2 border-top" data-unsaved>
      <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>"><input type="hidden" name="meeting_id" value="<?= (int) $m['id'] ?>">
      <input name="title" class="form-control form-control-sm mb-1" maxlength="255" required aria-label="New action item" placeholder="e.g. Send the firewall quote" autocomplete="off">
      <div class="d-flex flex-wrap gap-1">
        <select name="owner_id" class="form-select form-select-sm w-auto mw-100" aria-label="Owner"><option value=""><?= $m['client_id'] ? 'The client\'s vCIO' : 'No owner' ?></option><?php foreach ($staff as $sid => $name): ?><option value="<?= (int) $sid ?>"<?= $sid === (int) \Align\Auth::id() ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select>
        <input type="date" name="due_date" class="form-control form-control-sm w-auto" aria-label="Due">
        <button class="btn btn-sm btn-primary"><i class="fas fa-plus me-1"></i>Add</button>
      </div>
    </form>
  <?php endif; ?>
</div>
