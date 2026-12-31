<?php
use Align\Auth;
use Align\Docs\Documents;
?>
<?= \Align\View::fetch('partials/page_header', [
    'icon' => 'fa-file-lines', 'title' => 'Documents',
    'desc' => 'Policies, plans and procedures for each client and for your own company, written here or uploaded as files (PDF, Word, Excel, pictures), with version history. Share a document to show it in the client portal.',
    'primary' => Auth::can('tech') ? '<button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#modal-new-doc" data-autoopen="add"><i class="fas fa-plus me-1"></i>New document</button>' : '',
    'secondary' => array_merge(Auth::can('tech') ? ['<button class="btn btn-sm btn-default" data-bs-toggle="modal" data-bs-target="#modal-upload-doc"><i class="fas fa-upload me-1"></i>Upload a file</button>'] : [],
        Auth::can('admin') ? ['<a class="btn btn-sm btn-default" href="/documents/templates"><i class="fas fa-shapes me-1"></i>Templates</a>'] : []),
]) ?>
<?php if ($missed): /* 2.56.0 */ ?>
  <div class="card border-warning" id="missed-blocks">
    <div class="card-header py-2"><h2 class="card-title h6 mt-1"><i class="fas fa-file-signature text-warning me-2"></i>Signed PDFs to look at (<?= count($missed) ?>)</h2></div>
    <div class="card-body py-2">
      <p class="small text-muted mb-2">These were sent before 2.56.0 after someone edited the document. Their PDF may show an empty approval block, with the signatures in a second block below it. The signatures themselves are fine. Open each one and decide whether to send it again.</p>
      <?php foreach ($missed as $m): ?>
        <div class="d-flex flex-wrap align-items-center gap-2 border-top py-1 small" data-missed="<?= (int) $m['id'] ?>">
          <a class="me-auto" href="/documents/<?= (int) $m['document_id'] ?>#signatures"><b><?= e($m['title']) ?></b> · <?= e($m['client_name']) ?></a>
          <span class="text-muted"><?= $m['status'] === 'completed' ? 'Signed' : 'Waiting for signatures' ?></span>
          <form method="post" action="/documents/<?= (int) $m['document_id'] ?>/signatures/<?= (int) $m['id'] ?>/block-ok"><?= csrf_field() ?><button class="btn btn-xs btn-default">It's fine</button></form>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>
<div class="card">
  <div class="card-header list-toolbar">
    <form class="d-flex flex-wrap align-items-center" method="get">
      <input type="search" class="form-control form-control-sm list-search me-2 my-1" data-filter-table="doc-table" placeholder="Filter documents…" aria-label="Filter documents">
      <select name="scope" class="form-select form-select-sm me-2" data-autosubmit>
        <option value="">All clients + internal</option>
        <option value="internal" <?= $scope === 'internal' ? 'selected' : '' ?>>Internal only</option>
        <?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $scope === (string) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
      </select>
      <select name="category" class="form-select form-select-sm me-2" data-autosubmit>
        <option value="">All categories</option>
        <?php foreach (Documents::CATEGORIES as $k => [$label]): ?><option value="<?= $k ?>" <?= $category === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
      </select>
      <select name="status" class="form-select form-select-sm" data-autosubmit>
        <option value="">Hide archived</option><option value="all" <?= $status === 'all' ? 'selected' : '' ?>>Include archived</option>
      </select>
    </form>
  </div>
  <div class="card-body p-0 table-responsive">
    <?php $showClient = true; require __DIR__ . '/_table.php'; ?>
  </div>
</div>
<?php if (Auth::can('tech')) echo \Align\View::fetch('documents/_new_modal', ['templates' => $templates, 'clients' => $clients]) . \Align\View::fetch('documents/_upload_modal', ['clients' => $clients]); // 2.20.0 ?>
