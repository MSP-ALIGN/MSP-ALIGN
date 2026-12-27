<?php
/**
 * 2.54.0 The My views menu in a list's toolbar: open one, back to everything, save or manage. The window is _views.php.
 * @var array $views (Lists\Views::page). Names are escaped.
 */
use Align\Lists\Views;

$cur = $views['current'];
$changed = $cur && $cur['query'] !== $views['query'];
?>
<div class="btn-group" data-views-menu><button type="button" class="btn btn-sm <?= $cur ? 'btn-secondary' : 'btn-default' ?> dropdown-toggle" data-bs-toggle="dropdown"><i class="fas fa-bookmark me-1"></i><?= e($cur ? mb_strimwidth($cur['name'], 0, 32, '…') : 'My views') ?><?php if ($cur): ?><span class="<?= $changed ? '' : 'd-none' ?>" title="Changed since it was saved" data-view-changed> *</span><?php endif; ?></button>
  <div class="dropdown-menu dropdown-menu-end">
    <?php foreach ($views['all'] as $v): ?><a class="dropdown-item<?= $cur && $cur['id'] === $v['id'] ? ' active' : '' ?>" href="<?= e(Views::link($v, $views['path'])) ?>"><?= e($v['name']) ?><?= $v['is_default'] ? ' <small class="opacity-75">default</small>' : '' ?></a><?php endforeach; ?>
    <?php if ($views['all']): ?><a class="dropdown-item<?= $cur ? '' : ' active' ?>" href="<?= e($views['path']) ?>?view=0">Everything (no view)</a><div class="dropdown-divider"></div>
    <?php else: ?><div class="px-3 py-1 small text-muted text-wrap">Save the filters, sort and columns you use often.</div><?php endif; ?>
    <?php if ($cur): // shown once the filters, sort or (app.js) columns differ from the view's ?><button type="submit" form="view-update" class="dropdown-item<?= $changed ? '' : ' d-none' ?>" data-view-changed><i class="fas fa-fw fa-rotate me-1"></i>Update "<?= e(mb_strimwidth($cur['name'], 0, 32, '…')) ?>"</button><?php endif; ?>
    <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modal-views"><i class="fas fa-fw fa-floppy-disk me-1"></i><?= $views['all'] ? 'Save or manage views…' : 'Save this view…' ?></a>
  </div></div>
