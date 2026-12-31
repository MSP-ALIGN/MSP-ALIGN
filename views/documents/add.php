<?php
/**
 * 2.58.0 Add document: one question (from a template, an uploaded file or a blank page), or how to start one template's
 * document for a client. Every value is escaped; forms post with CSRF to handlers that check the role and the ids again.
 * @var ?array $client; bool $chosen; array $clients, $templates, $need (slug => frameworks), $have (template id => document), $docs; ?array $tpl
 * @var string $how; int $questions, $unanswered, $review; bool $ai
 */
use Align\Docs\Documents;
use Align\Docs\Files;

if ($client) {
    require __DIR__ . '/../partials/client_header.php';
}
$cid = (int) ($client['id'] ?? 0);
$scope = $client ? (string) $cid : 'internal';
$url = fn(array $q) => '/documents/add?' . http_build_query(array_filter(['client' => $chosen ? $scope : null] + $q));
$had = $tpl ? ($have[$tpl['id']] ?? null) : null;
$cats = function (string $on) { foreach (Documents::CATEGORIES as $k => [$label]): ?><option value="<?= $k ?>" <?= $k === $on ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; };
?>
<div class="mb-3">
  <div class="small"><a href="<?= $client ? "/clients/$cid/documents" : '/documents' ?>">Documents</a> /</div>
  <h1 class="h4 mb-0"><?= $tpl ? e($tpl['name']) : 'Add document' ?></h1>
  <?php if ($tpl): ?><p class="text-muted mb-0"><?= e((string) $tpl['description']) ?></p><?php endif; ?>
</div>

<?php if (!$chosen): ?>
  <div class="card doc-add"><div class="card-body">
    <form method="get" action="/documents/add" class="row g-2 align-items-end">
      <?php if ($tpl): ?><input type="hidden" name="template" value="<?= (int) $tpl['id'] ?>"><?php endif; ?>
      <div class="col-sm-8"><label class="form-label" for="add-client">Who is it for?</label>
        <select class="form-select" id="add-client" name="client" data-autosubmit required><option value="">Choose…</option><option value="internal">Our own company (internal)</option>
          <?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-4"><button class="btn btn-primary">Continue</button></div>
    </form>
  </div></div>
<?php elseif ($tpl): /* ---- how to start this one */ ?>
  <?php if ($had): ?>
    <div class="alert alert-info doc-add d-flex flex-wrap align-items-center gap-2" data-add-have>
      <span class="me-auto"><i class="fas fa-circle-info me-1"></i><?= e($client['name']) ?> already has this document: <b><?= e($had['title']) ?></b> (<?= e(mb_strtolower(\Align\Docs\Publishing::LABELS[$had['status']][0])) ?>).</span>
      <a class="btn btn-sm btn-primary" href="/documents/<?= (int) $had['id'] ?>">Open it</a>
      <form method="post" action="/documents" class="d-inline"><?= csrf_field() ?><input type="hidden" name="client_id" value="<?= $cid ?>"><input type="hidden" name="template_id" value="<?= (int) $tpl['id'] ?>"><input type="hidden" name="again" value="1">
        <button class="btn btn-sm btn-default">Make another</button></form>
    </div>
  <?php endif; $ask = $client && $questions && $unanswered; ?>
    <?php if ($had): ?><p class="small text-muted doc-add mb-2">Or count another one instead. The one above stays; it just isn't the one that counts.</p><?php endif; ?>
    <div class="list-group doc-add mb-3">
      <?php if (!$had): ?>
      <?php if ($client && $questions): ?>
        <div class="list-group-item d-flex flex-wrap align-items-center gap-2 py-3">
          <div class="doc-add-text"><b>Answer its questions first</b><div class="small text-muted"><?= $unanswered ? ($questions === 1 ? 'It uses one client answer, which is missing.' : $unanswered . ' of its ' . $questions . ' client answers ' . ($unanswered === 1 ? 'is' : 'are') . ' missing.') . ' Each is asked once and used in every document.' : ($questions === 1 ? 'It\'s' : 'All ' . $questions . ' are') . ' answered already. Look over first if you like.' ?></div></div>
          <a class="btn btn-sm <?= $ask ? 'btn-primary' : 'btn-default' ?>" href="/clients/<?= $cid ?>/document-answers?template=<?= (int) $tpl['id'] ?>" data-fill-form>Answer the questions</a>
        </div>
      <?php endif; ?>
      <div class="list-group-item d-flex flex-wrap align-items-center gap-2 py-3">
        <div class="doc-add-text"><b>Make the draft now</b><div class="small text-muted"><?= $client ? 'Filled in with what Align knows about ' . e($client['name']) . '. What it doesn\'t know is left as blanks to fill.' : 'For your own company, with blanks to fill.' ?></div></div>
        <form method="post" action="/documents"><?= csrf_field() ?><input type="hidden" name="client_id" value="<?= $cid ?: '' ?>"><input type="hidden" name="template_id" value="<?= (int) $tpl['id'] ?>">
          <button class="btn btn-sm <?= $ask ? 'btn-default' : 'btn-primary' ?>">Make the draft</button></form>
      </div>
      <?php if ($ai): ?>
        <div class="list-group-item d-flex flex-wrap align-items-center gap-2 py-3">
          <div class="doc-add-text"><b>Write it with AI</b><div class="small text-muted"><?= $review ? 'Uses the facts of the newest compliance review.' : 'Uses Align\'s details about the client.' ?> You check it before anything is published.</div><?= \Align\View::fetch('ai_jobs/_sent', ['kind' => 'draft']) ?></div>
          <form method="post" action="/clients/<?= $cid ?>/ai-drafts/template/<?= (int) $tpl['id'] ?>" data-ai-upload><?= csrf_field() ?><input type="hidden" name="review_id" value="<?= (int) $review ?>">
            <button class="btn btn-sm btn-default" data-ai-submit><i class="fas fa-wand-magic-sparkles me-1"></i>Draft with AI</button>
            <span class="small text-muted d-none" data-ai-wait><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Starting…</span></form>
        </div>
      <?php endif; ?>
      <?php endif; ?>
      <?php if ($client): ?>
        <?php if ($docs): ?>
          <form method="post" action="/clients/<?= $cid ?>/required-documents" class="list-group-item d-flex flex-wrap align-items-center gap-2 py-3" data-stand-in><?= csrf_field() ?><input type="hidden" name="template_id" value="<?= (int) $tpl['id'] ?>">
            <div class="doc-add-text"><label for="add-existing"><b>Use a document that's already here</b></label><div class="small text-muted">It then counts as this one, whatever it's called.</div>
              <select class="form-select form-select-sm mt-1" id="add-existing" name="document_id" required><option value="">Choose…</option><?php foreach ($docs as $d): if ($had && (int) $d['id'] === (int) $had['id']) continue; ?><option value="<?= (int) $d['id'] ?>"><?= e($d['title']) ?></option><?php endforeach; ?></select></div>
            <button class="btn btn-sm btn-default">Use it</button>
          </form>
        <?php endif; ?>
        <form method="post" action="/documents/upload" enctype="multipart/form-data" class="list-group-item d-flex flex-wrap align-items-center gap-2 py-3" data-add-own><?= csrf_field() ?><input type="hidden" name="client_id" value="<?= $cid ?>"><input type="hidden" name="counts_as" value="<?= (int) $tpl['id'] ?>"><input type="hidden" name="category" value="<?= e($tpl['category']) ?>">
          <div class="doc-add-text"><label for="add-own"><b>Upload their own</b></label><div class="small text-muted">For example a signed PDF. It counts as this document and isn't shared in the portal.</div>
            <input class="form-control form-control-sm mt-1" id="add-own" type="file" name="file" accept="<?= e(Files::ACCEPT) ?>" required></div>
          <button class="btn btn-sm btn-default">Upload</button>
        </form>
      <?php endif; ?>
    </div>
  <a class="small" href="<?= e($url([])) ?>">Choose something else</a>
<?php else: /* ---- the one question */ ?>
  <ul class="nav nav-pills doc-add mb-3" data-add-how>
    <?php foreach (['template' => ['From a template', 'fa-shapes'], 'upload' => ['Upload a file', 'fa-upload'], 'blank' => ['Blank page', 'fa-file']] as $k => [$label, $icon]): ?>
      <li class="nav-item"><a class="nav-link <?= $how === $k ? 'active' : '' ?>" <?= $how === $k ? 'aria-current="page"' : '' ?> href="<?= e($url(['how' => $k])) ?>"><i class="fas fa-fw <?= $icon ?> me-1"></i><?= $label ?></a></li>
    <?php endforeach; ?>
  </ul>
  <?php if ($how === 'template'): ?>
    <div class="card doc-add"><div class="card-body pb-2"><input type="search" class="form-control" data-filter-table="add-templates" placeholder="Find a template…" aria-label="Find a template"></div>
      <div class="list-group list-group-flush" id="add-templates">
        <?php foreach ($templates as $t): [, $ci, $cc] = Documents::category($t['category']); $h = $have[$t['id']] ?? null; ?>
          <a class="list-group-item list-group-item-action d-flex align-items-start gap-2" href="<?= e($url(['template' => (int) $t['id']])) ?>" data-template="<?= e((string) $t['slug']) ?>">
            <i class="fas <?= $ci ?> fa-fw text-<?= $cc ?> mt-1"></i>
            <span class="me-auto"><b><?= e($t['name']) ?></b><small class="d-block text-muted"><?= e((string) $t['description']) ?></small>
              <?php if (isset($need[$t['slug']])): ?><small class="d-block">Required by <?= e(implode(', ', $need[$t['slug']])) ?></small><?php endif; ?></span>
            <?php if ($h): ?><span class="badge text-bg-light border">Has it</span><?php elseif (isset($need[$t['slug']])): ?><span class="badge text-bg-warning">Missing</span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  <?php elseif ($how === 'upload'): ?>
    <form method="post" action="/documents/upload" enctype="multipart/form-data" class="card doc-add" id="add-upload"><div class="card-body"><?= csrf_field() ?><input type="hidden" name="client_id" value="<?= $cid ?: '' ?>">
      <div class="mb-3"><label for="up-file">File</label><input id="up-file" type="file" name="file" class="form-control" accept="<?= e(Files::ACCEPT) ?>" required>
        <div class="form-text">PDF, Word, Excel, CSV, PNG or JPEG, up to 25 MB. A Word file can be made into an editable document afterwards.</div></div>
      <div class="row g-2">
        <div class="mb-3 col-md-8"><label for="up-title">Title <small class="text-muted">(the file's name if left empty)</small></label><input id="up-title" name="title" class="form-control" maxlength="255"></div>
        <div class="mb-3 col-md-4"><label for="up-cat">Category</label><select id="up-cat" name="category" class="form-select"><?php $cats('other'); ?></select></div>
      </div>
      <?php if ($client): ?><div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="up-portal" name="portal" value="1"><label class="form-check-label fw-normal" for="up-portal">Show it in the client's portal</label></div><?php endif; ?>
      <button class="btn btn-primary"><i class="fas fa-upload me-1"></i>Upload</button>
      <span class="small text-muted ms-2">It's published straight away, with a review a year from now.</span>
    </div></form>
  <?php else: ?>
    <form method="post" action="/documents" class="card doc-add" id="add-blank"><div class="card-body"><?= csrf_field() ?><input type="hidden" name="client_id" value="<?= $cid ?: '' ?>"><input type="hidden" name="template_id" value="0">
      <div class="row g-2">
        <div class="mb-3 col-md-8"><label for="bl-title">Title</label><input id="bl-title" name="title" class="form-control" maxlength="255" required autofocus></div>
        <div class="mb-3 col-md-4"><label for="bl-cat">Category</label><select id="bl-cat" name="category" class="form-select"><?php $cats('policy'); ?></select></div>
      </div>
      <button class="btn btn-primary">Create and open</button>
    </div></form>
  <?php endif; ?>
<?php endif; ?>
