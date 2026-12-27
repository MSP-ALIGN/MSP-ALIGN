<?php
/**
 * 2.52.0 The window to add an action item, or edit one ($item), on To do. @var ?array $item (Workflow\ActionItems row);
 * array $clients (id, name), $staff (id => name); ?int $presetClient; string $back; ?int $me; ?bool $show (open it at once)
 * Techs and admins only (WorkController). Every value is escaped.
 */
$id = $item ? (int) $item['id'] : 'new';
$client = $item ? (int) $item['client_id'] : (int) $presetClient;
?>
<div class="modal fade" id="modal-work-<?= $id ?>" tabindex="-1" aria-hidden="true" aria-labelledby="modal-work-<?= $id ?>-title"<?= !empty($show) ? ' data-open-now' : '' ?>>
  <div class="modal-dialog"><div class="modal-content">
    <form method="post" action="<?= $item ? '/todo/items/' . $id : '/todo/items' ?>" data-unsaved>
      <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
      <div class="modal-header bg-dark"><h5 class="modal-title" id="modal-work-<?= $id ?>-title"><i class="fas fa-fw fa-square-check me-2"></i><?= $item ? 'Action item' : 'Add action item' ?></h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <div class="mb-3"><label for="w-title-<?= $id ?>">What needs doing</label><input id="w-title-<?= $id ?>" name="title" class="form-control" maxlength="255" required value="<?= e($item['title'] ?? '') ?>" placeholder="e.g. Send the firewall quote"></div>
        <div class="row g-3 mb-3">
          <div class="col-sm-6"><label for="w-client-<?= $id ?>">Client <small class="text-muted">(optional)</small></label>
            <select id="w-client-<?= $id ?>" name="client_id" class="form-select"><option value="">No client</option><?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (int) $c['id'] === $client ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
          <div class="col-sm-6"><label for="w-owner-<?= $id ?>">Owner</label>
            <select id="w-owner-<?= $id ?>" name="owner_id" class="form-select"><option value="">The client's vCIO, or nobody</option><?php foreach ($staff as $sid => $name): ?><option value="<?= (int) $sid ?>"<?= $sid === ($item ? (int) $item['owner_id'] : (int) ($me ?? 0)) ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select></div>
          <div class="col-sm-6"><label for="w-due-<?= $id ?>">Due <small class="text-muted">(optional)</small></label><input type="date" id="w-due-<?= $id ?>" name="due_date" class="form-control" value="<?= e($item['due_date'] ?? '') ?>"></div>
        </div>
        <div class="mb-0"><label for="w-notes-<?= $id ?>">Notes <small class="text-muted">(optional)</small></label><textarea id="w-notes-<?= $id ?>" name="notes" class="form-control" rows="4" maxlength="5000"><?= e($item['notes'] ?? '') ?></textarea></div>
        <?php if ($item): ?><p class="small text-muted mt-2 mb-0">Added <?= e(fmt_date($item['created_at'])) ?><?= $item['created_name'] ? ' by ' . e($item['created_name']) : '' ?><?= $item['meeting_id'] ? ' in <a href="/meetings/' . (int) $item['meeting_id'] . '">' . e($item['meeting_title']) . '</a>' : '' ?><?= $item['done_at'] ? ' · done ' . e(fmt_date($item['done_at'])) : '' ?>. Clients never see action items.</p>
        <?php else: ?><p class="small text-muted mt-2 mb-0">Clients never see action items.</p><?php endif; ?>
      </div>
      <div class="modal-footer">
        <?php if ($item): ?><button class="btn btn-outline-danger me-auto" formaction="/todo/items/<?= $id ?>/delete" formnovalidate data-confirm="Delete this action item?" data-confirm-ok="Delete"><i class="fas fa-trash me-1"></i>Delete</button><?php endif; ?>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary" data-default-submit><i class="fas fa-check me-1"></i><?= $item ? 'Save' : 'Add' ?></button>
      </div>
    </form>
  </div></div>
</div>
