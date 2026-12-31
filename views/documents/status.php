<?php
/**
 * 2.58.0 Documents · Status: one row per client with how many of its documents need something (Docs\Status::clients); each number
 * opens those documents. @var array $rows
 */
use Align\Auth;
use Align\Docs\Status;

$busy = array_filter($rows, fn($r) => $r['missing'] || array_filter(array_intersect_key($r, Status::SHOW)));
?>
<?= \Align\View::fetch('partials/page_header', ['icon' => 'fa-file-lines', 'title' => 'Documents', 'desc' => 'What each client\'s documents still need. Press a number to see them.',
    'primary' => Auth::can('tech') ? '<a class="btn btn-sm btn-primary" href="/documents/add"><i class="fas fa-plus me-1"></i>Add document</a>' : '', 'secondary' => []]) ?>
<?= \Align\View::fetch('documents/_tabs', ['tab' => 'status']) ?>
<div class="card">
  <div class="card-body p-0 table-responsive">
    <table class="table table-hover mb-0" id="doc-status">
      <thead class="text-dark"><tr><th>Client</th><th class="text-center" title="Required by its frameworks, and not there yet">Missing</th>
        <?php foreach (Status::SHOW as [$label, $what]): ?><th class="text-center" title="<?= e($what) ?>"><?= e($label) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $home = $r['id'] ? '/clients/' . $r['id'] . '/documents' : '/documents?scope=internal'; $scope = $r['id'] ?: 'internal'; ?>
        <tr data-client="<?= $r['id'] ?>">
          <td><a class="fw-bold" href="<?= $home ?>"><?= e($r['name']) ?></a><div class="small text-muted"><?= $r['total'] ?> <?= $r['total'] === 1 ? 'document' : 'documents' ?></div></td>
          <td class="text-center align-middle"><?php if ($r['missing']): ?><a class="badge text-bg-warning" data-n="missing" href="<?= $home ?>#doc-overview"><?= $r['missing'] ?></a><?php else: ?><span class="text-muted">–</span><?php endif; ?></td>
          <?php foreach (Status::SHOW as $k => [$label]): $over = $k === 'review' && $r['overdue']; ?>
            <td class="text-center align-middle"><?php if ($r[$k]): ?><a class="badge text-bg-<?= $over ? 'danger' : ($k === 'waiting' ? 'info' : ($k === 'draft' ? 'secondary' : 'warning')) ?>" data-n="<?= $k ?>" href="/documents?show=<?= $k ?>&amp;scope=<?= $scope ?>" aria-label="<?= e($r[$k] . ' · ' . $label . ' · ' . $r['name'] . ($over ? ' (' . $r['overdue'] . ' overdue)' : '')) ?>"><?= $r[$k] ?></a><?php else: ?><span class="text-muted">–</span><?php endif; ?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="7" class="empty-state">No clients yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php if ($rows && !$busy): ?><p class="text-muted"><i class="fas fa-circle-check text-success me-1"></i>Nothing to do: every document is up to date.</p><?php endif; ?>
