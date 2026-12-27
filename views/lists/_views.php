<?php
/**
 * 2.54.0 The window behind My views: save what's looked at now as a view, and rename, delete or make one the default.
 * @var array $views (Lists\Views::page). Every value is escaped. The columns ticked are added as it's sent (app.js, data-view-cols).
 */
$back = $views['path'] . (($qs = http_build_query(array_diff_key($_GET, ['add' => 1]))) !== '' ? "?$qs" : ''); // (?add=1 opens the Add window: once)
$cur = $views['current'];
?>
<?php if ($cur): ?><form method="post" action="/list-views/<?= (int) $cur['id'] ?>" id="view-update" class="d-none" data-view-cols><?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="query" value="<?= e($views['query']) ?>"><input type="hidden" name="back" value="<?= e($back) ?>"></form><?php endif; ?>
<div class="modal fade" id="modal-views" tabindex="-1" aria-hidden="true" aria-labelledby="modal-views-title">
  <div class="modal-dialog"><div class="modal-content">
    <div class="modal-header bg-dark"><h5 class="modal-title" id="modal-views-title"><i class="fas fa-fw fa-bookmark me-2"></i>My views</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <form method="post" action="/list-views" data-view-cols>
        <?= csrf_field() ?><input type="hidden" name="list" value="<?= e($views['list']) ?>"><input type="hidden" name="query" value="<?= e($views['query']) ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
        <label for="view-name">Save what you're looking at as</label>
        <div class="d-flex gap-2"><input id="view-name" name="name" class="form-control" maxlength="80" required placeholder="e.g. Servers due this year" autocomplete="off"><button class="btn btn-primary text-nowrap">Save view</button></div>
        <div class="form-check mt-2"><input type="checkbox" class="form-check-input" id="view-default" name="default" value="1"><label class="form-check-label fw-normal" for="view-default">Open this list on it (my default)</label></div>
        <p class="small text-muted mt-2 mb-0">It keeps the filters, search, sort<?= $views['list'] === 'projects' ? '' : ' and columns' ?>, not the rows. Only you see your views<?= $views['list'] === 'client-devices' ? ', and they work for every client' : '' ?>.</p>
      </form>
      <?php if ($views['all']): ?>
        <hr><h6 class="mb-2">Saved</h6>
        <?php foreach ($views['all'] as $v): $vid = (int) $v['id']; ?>
          <form method="post" action="/list-views/<?= $vid ?>" class="d-flex flex-wrap align-items-center gap-2 mb-2" data-view="<?= $vid ?>">
            <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
            <input name="name" class="form-control form-control-sm w-auto flex-grow-1" maxlength="80" required value="<?= e($v['name']) ?>" aria-label="Name of the view">
            <div class="form-check mb-0"><input type="checkbox" class="form-check-input" id="view-d-<?= $vid ?>" name="default" value="1"<?= $v['is_default'] ? ' checked' : '' ?>><label class="form-check-label fw-normal small" for="view-d-<?= $vid ?>">Default</label></div>
            <button class="btn btn-sm btn-default" name="action" value="save" data-default-submit aria-label="<?= e('Save ' . $v['name']) ?>">Save</button>
            <button class="btn btn-sm btn-outline-danger" name="action" value="delete" formnovalidate data-confirm="<?= e('Delete the view "' . $v['name'] . '"?') ?>" data-confirm-ok="Delete" aria-label="<?= e('Delete ' . $v['name']) ?>"><i class="fas fa-trash"></i></button>
          </form>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div></div>
</div>
