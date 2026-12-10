<?php
use Align\Compliance\Compliance;
use Align\Docs\Documents;

if ($client) {
    require __DIR__ . '/../partials/client_header.php';
}
$id = (int) $doc['id'];
$kindLabel = ['auto' => 'Autosave', 'manual' => 'Saved version', 'restore' => 'Restored', 'created' => 'Created'];
// 2.46.0 the current text is signed: the page opens on it with the signatures in its approval block; Edit shows the editor
$signedBody = $client ? \Align\Docs\Signing::signedBody($doc) : null;
$signedReq = null;
foreach ($signedBody !== null ? ($signatures ?? []) : [] as $sr) {
    if ($sr['status'] === 'completed') {
        $signedReq = $sr;
        break;
    }
}
?>
<h1 class="visually-hidden"><?= e($doc['title']) ?></h1>
<div id="doc-app" data-id="<?= $id ?>" data-version="<?= (int) $doc['version'] ?>" data-can-edit="<?= $canEdit ? '1' : '0' ?>" data-csrf="<?= e(csrf_token()) ?>">
  <div class="d-flex flex-wrap align-items-center mb-2">
    <div class="small me-auto">
      <?php if ($client): ?><a href="/clients/<?= (int) $client['id'] ?>/documents">Documents</a><?php else: ?><a href="/documents">Documents</a> · <span class="text-muted">Internal</span><?php endif; ?> /
    </div>
    <div class="doc-presence me-3" id="doc-presence" aria-live="polite"></div>
    <span class="doc-save-state small me-3" id="doc-state"><?= $canEdit ? 'All changes saved' : 'Read-only' ?></span>
    <div class="btn-group btn-group-sm">
      <?php if ($canEdit): ?><button type="button" class="btn btn-default" data-bs-toggle="modal" data-bs-target="#modal-checkpoint"><i class="fas fa-bookmark me-1"></i>Save version</button><?php endif; ?>
      <a class="btn btn-default" href="/documents/<?= $id ?>/print" target="_blank"><i class="fas fa-print me-1"></i>Print / PDF</a>
      <?php if ($canEdit && $client && $doc['status'] === 'active' && \Align\Ai\Ai::usable('compliance')): /* 2.30.0 */ ?><a class="btn btn-default" href="/clients/<?= (int) $client['id'] ?>/ai-reviews?doc=<?= $id ?>"><i class="fas fa-wand-magic-sparkles me-1"></i>Review with AI</a><?php endif; ?>
      <?php if ($canEdit && $client && $doc['status'] !== 'archived' && \Align\Ai\Ai::usable('drafts')): /* 2.30.0 */ ?><a class="btn btn-default" href="/clients/<?= (int) $client['id'] ?>/ai-drafts/<?= $id ?>"><i class="fas fa-file-pen me-1"></i>Update with AI</a><?php endif; ?>
      <?php if ($canEdit): ?>
        <div class="btn-group">
          <button class="btn btn-default dropdown-toggle" data-bs-toggle="dropdown" aria-label="More"><i class="fas fa-ellipsis-vertical"></i></button>
          <div class="dropdown-menu dropdown-menu-end">
            <?php if (\Align\Auth::can('admin')): ?>
              <form method="post" action="/documents/templates"><?= csrf_field() ?><input type="hidden" name="from_document" value="<?= $id ?>"><button class="dropdown-item"><i class="fas fa-fw fa-shapes me-2"></i>Save as a new template</button></form>
            <?php endif; ?>
            <?php if (\Align\Auth::can('admin')): ?>
              <a class="dropdown-item text-danger" href="#" data-bs-toggle="modal" data-bs-target="#modal-delete-doc"><i class="fas fa-fw fa-trash me-2"></i>Delete…</a>
            <?php else: ?>
              <span class="dropdown-item-text small text-muted">To remove it, set the status to Archived.<br>Only an admin can delete it.</span>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="alert alert-warning d-none align-items-center" id="doc-conflict" role="alert">
    <i class="fas fa-code-merge me-2"></i><span class="me-auto" id="doc-conflict-text"></span>
    <button type="button" class="btn btn-sm btn-light ms-2" id="doc-load-theirs">Load their version</button>
    <button type="button" class="btn btn-sm btn-default ms-2" id="doc-keep-mine">Keep mine (overwrite)</button>
  </div>
  <div class="alert alert-danger d-none" id="doc-error" role="alert"></div>
  <?php if ($client && $stale): /* 2.41.0 answers changed since this page was filled (untouched values only) */ ?>
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" data-update-available>
      <i class="fas fa-arrows-rotate"></i>
      <span class="me-auto"><b><?= $doc['status'] === 'active' ? 'Update available' : 'Answers changed' ?>:</b>
        <?= e(implode('; ', array_map(fn($k, $c) => \Align\Docs\Fields::FIELDS[$k][0] . ': ' . $c[0] . ' → ' . $c[1], array_keys($stale), $stale))) ?>.
        <?= $doc['status'] === 'active' ? '<span class="small">This Active document stays as it was approved; the update goes into a draft.</span>' : '' ?></span>
      <?php if ($canEdit): ?><form method="post" action="/documents/<?= $id ?>/fields"><?= csrf_field() ?><button class="btn btn-sm btn-warning"><?= $doc['status'] === 'active' ? 'Make a draft with the update' : 'Update this draft' ?></button></form><?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if ($client && $rebuildable && $canEdit): /* 2.41.0 made before its template had named fields */ ?>
    <div class="alert alert-info d-flex flex-wrap align-items-center gap-2" data-rebuild>
      <i class="fas fa-list-check"></i><span class="me-auto">This document was made before its template had a form. <b>Rebuild with form</b> makes a new draft from the template with the client's answers; this one is kept as it is.</span>
      <a class="btn btn-sm btn-primary" href="/clients/<?= (int) $client['id'] ?>/document-answers?rebuild=<?= $id ?>">Rebuild with form</a>
    </div>
  <?php endif; ?>

  <div class="row">
    <div class="col-xl-9">
      <div class="card doc-card">
        <div class="card-body pb-0">
          <?php if ($client && $fieldKeys): /* 2.41.0 the Form tab beside the editor: this document's answers */ ?>
            <ul class="nav nav-tabs mb-2 doc-tabs">
              <li class="nav-item"><span class="nav-link active" aria-current="page"><i class="fas fa-pen me-1"></i>Editor</span></li>
              <li class="nav-item"><a class="nav-link" href="/clients/<?= (int) $client['id'] ?>/document-answers?doc=<?= $id ?>" data-form-tab><i class="fas fa-list-check me-1"></i>Form <span class="badge text-bg-light"><?= count($fieldKeys) ?></span></a></li>
            </ul>
          <?php endif; ?>
          <input class="form-control doc-title" id="doc-title" value="<?= e($doc['title']) ?>" maxlength="255" aria-label="Title" <?= $canEdit ? '' : 'readonly' ?>>
          <div class="row g-2 doc-meta mt-2">
            <div class="col-sm-4 mb-2">
              <select class="form-select form-select-sm" id="doc-category" aria-label="Category" <?= $canEdit ? '' : 'disabled' ?>>
                <?php foreach (Documents::CATEGORIES as $k => [$label]): ?><option value="<?= $k ?>" <?= $doc['category'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-4 mb-2">
              <select class="form-select form-select-sm" id="doc-status" aria-label="Status" <?= $canEdit ? '' : 'disabled' ?>>
                <?php foreach (Documents::STATUSES as $k => [$label]): ?><option value="<?= $k ?>" <?= $doc['status'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-4 mb-2">
              <div class="input-group input-group-sm"><span class="input-group-text">Review by</span>
                <input type="date" class="form-control" id="doc-review" value="<?= e($doc['review_due']) ?>" <?= $canEdit ? '' : 'readonly' ?>></div>
            </div>
          </div>
        </div>
        <?php if ($signedBody !== null): ?>
          <div id="doc-signed" class="px-3 pb-3" data-doc-signed>
            <div class="alert alert-success d-flex flex-wrap align-items-center gap-2 small mb-3">
              <i class="fas fa-file-signature"></i>
              <span class="me-auto">Signed by <?= e(implode(', ', array_column(array_filter($signedReq['signers'] ?? [], fn($s) => $s['status'] === 'signed'), 'name'))) ?><?= !empty($signedReq['countersign_name']) ? ', countersigned by ' . e($signedReq['countersign_name']) : '' ?><?= !empty($signedReq['completed_at']) ? ' on ' . e(fmt_date($signedReq['completed_at'])) : '' ?>. This is the text they signed.</span>
              <?php if ($canEdit): ?><button type="button" class="btn btn-sm btn-default" data-doc-edit><i class="fas fa-pen me-1"></i>Edit</button><?php endif; ?>
            </div>
            <div class="doc-readonly doc-signed-view"><?= $signedBody /* cleaned when saved; signers' text escaped */ ?></div>
          </div>
        <?php endif; ?>
        <div id="doc-editor-wrap" class="<?= $signedBody !== null ? 'd-none' : '' ?>">
          <?php if ($signedBody !== null): ?><div class="alert alert-warning small mx-3 mb-2"><i class="fas fa-triangle-exclamation me-1"></i>This text is signed. Changing it means sending it for signature again; the signed copy is kept.</div><?php endif; ?>
          <div id="doc-editor" class="doc-editor"></div>
        </div>
        <?php /* Cleaned by Docs\Html::clean when saved; docs.js hands it to the editor */ ?>
        <template id="doc-initial"><?= $doc['body_html'] ?></template>
      </div>
    </div>

    <div class="col-xl-3">
      <?php /* 2.39.0 Blanks left to fill and the section outline: docs.js reads them from the editor (no server data
         but whether the client has details to fill with) and keeps them current as the document changes */ ?>
      <div class="card card-dark doc-guide<?= $signedBody !== null ? ' d-none' : '' /* 2.46.0 nothing to fill in signed text; shown with Edit */ ?>" id="doc-guide" data-client="<?= (int) ($doc['client_id'] ?? 0) ?>" data-facts="<?= (int) ($factCount ?? 0) ?>">
        <div class="card-header py-2 d-flex align-items-center">
          <ul class="nav nav-pills nav-sm doc-guide-tabs" role="tablist">
            <li class="nav-item"><button type="button" class="nav-link active py-1 px-2" data-bs-toggle="pill" data-bs-target="#doc-guide-blanks" role="tab" aria-selected="true"><i class="fas fa-pen-to-square me-1"></i>Blanks <span class="badge text-bg-warning ms-1" id="doc-blank-count">0</span></button></li>
            <li class="nav-item"><button type="button" class="nav-link py-1 px-2" data-bs-toggle="pill" data-bs-target="#doc-guide-outline" role="tab" aria-selected="false"><i class="fas fa-list-ul me-1"></i>Outline</button></li>
          </ul>
        </div>
        <div class="tab-content">
          <div class="tab-pane fade show active" id="doc-guide-blanks" role="tabpanel">
            <?php if ($canEdit && $doc['client_id']): ?>
              <div class="px-3 pt-2 small">
                <?php if (($factCount ?? 0) > 0): ?>
                  <button type="button" class="btn btn-xs btn-default" id="doc-fill-facts"><i class="fas fa-id-badge me-1"></i>Fill from client details</button>
                <?php else: ?>
                  <a href="/clients/<?= (int) $doc['client_id'] ?>/documents#doc-facts"><i class="fas fa-id-badge me-1"></i>Add client details</a> <span class="text-muted">to fill the security lead and other roles in every document.</span>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <div class="doc-guide-list small" id="doc-blanks" aria-live="polite"></div>
          </div>
          <div class="tab-pane fade" id="doc-guide-outline" role="tabpanel">
            <div class="doc-guide-list small" id="doc-outline"></div>
          </div>
        </div>
      </div>

      <div class="card card-dark">
        <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-circle-info me-2"></i>Details</h3></div>
        <div class="card-body small">
          <div class="mb-1"><span class="text-muted">Version</span> <b id="doc-version-label"><?= (int) $doc['version'] ?></b></div>
          <div class="mb-1"><span class="text-muted">Last saved</span> <span id="doc-updated"><?= e(rel_time($doc['updated_at'])) ?><?= $doc['updated_by_name'] ? ' by ' . e($doc['updated_by_name']) : '' ?></span></div>
          <div class="mb-1"><span class="text-muted">Created</span> <?= e(fmt_date($doc['created_at'])) ?><?= $doc['created_by_name'] ? ' by ' . e($doc['created_by_name']) : '' ?></div>
          <?php if ($doc['client_id']): ?><div><span class="text-muted">Client</span> <a href="/clients/<?= (int) $doc['client_id'] ?>"><?= e($doc['client_name']) ?></a></div>
            <div class="mt-2 pt-2 border-top d-flex align-items-center">
              <span class="me-auto"><i class="fas fa-door-open me-1 text-muted"></i>Client portal:
                <b class="<?= $doc['portal_shared'] ? 'text-success' : 'text-muted' ?>"><?= $doc['portal_shared'] ? ($doc['status'] === 'active' ? 'Shared' : 'Shared once Active') : 'Not shared' ?></b></span>
              <?php if ($canEdit): ?><form method="post" action="/documents/<?= $id ?>/portal"><?= csrf_field() ?><input type="hidden" name="shared" value="<?= $doc['portal_shared'] ? '0' : '1' ?>">
                <button class="btn btn-xs btn-default"<?= $doc['portal_shared'] ? '' : ' data-confirm="' . e('Share this document with ' . $doc['client_name'] . '\'s client portal? Their portal users who can see documents can read it' . ($doc['status'] === 'active' ? ' now.' : ' once it\'s Active.')) . '" data-confirm-danger="0" data-confirm-ok="Share"' ?>><?= $doc['portal_shared'] ? 'Hide' : 'Share' ?></button></form><?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <?= \Align\View::fetch('documents/_links_once', ['once' => $linksOnce ?? null]) /* (2.34.0) "Create link only" */ ?>
<?php if (!empty($related) && $client): /* 2.38.1 the documents this one relies on; (2.38.2) required, then supporting */ ?><?= \Align\View::fetch('documents/_related', ['client' => $client, 'rows' => $related,
    'heading' => 'Documents this one relies on', 'intro' => 'The documents its framework requires alongside this one. The supporting ones below are optional: this document can cover those topics itself.',
    'none' => 'Optional documents that cover topics this one relies on. Add the ones you want as separate documents.',
    'canEdit' => $canEdit, 'ai' => $canEdit && \Align\Ai\Ai::usable('drafts'), 'review' => $canEdit ? \Align\Docs\Related::reviewFor((int) $client['id']) : 0]) ?><?php endif; ?>
<?php if ($doc['client_id']): /* 2.34.0 */ ?><?= \Align\View::fetch('documents/_signatures', ['doc' => $doc, 'canEdit' => $canEdit, 'signatures' => $signatures, 'signContacts' => $signContacts, 'resign' => $resign, 'me' => \Align\Auth::user()]) ?><?php endif; ?>
<?php if ($doc['client_id']): /* 2.34.0 staff acknowledgments */ ?><?= \Align\View::fetch('documents/_acknowledgments', ['doc' => $doc, 'canEdit' => $canEdit, 'acks' => $acks, 'ackAgain' => $ackAgain, 'contacts' => $signContacts, 'controls' => $ackControls]) ?><?php endif; ?>

      <div class="card card-dark">
        <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-clipboard-check me-2"></i>Compliance evidence</h3></div>
        <div class="card-body small">
          <?php foreach ($evidence as $ev): $st = Compliance::STATUSES[$ev['status']]; ?>
            <div class="mb-2"><i class="fas fa-fw <?= $st[2] ?> text-<?= $st[1] ?> me-1"></i><a href="/clients/<?= (int) $doc['client_id'] ?>/compliance/<?= (int) $ev['framework_id'] ?>"><?= e($ev['framework']) ?></a>
              <div class="text-muted ms-4"><?= e($ev['ref']) ?> — <?= e($ev['title']) ?></div></div>
          <?php endforeach; ?>
          <?php if (!$evidence): ?><p class="text-muted mb-0"><?= $doc['client_id'] ? 'Not linked yet. On a compliance checklist, pick this document as the evidence for an item (e.g. the WISP for "written program on file").' : 'Internal documents can’t be linked to client compliance items.' ?></p><?php endif; ?>
        </div>
      </div>

      <div class="card card-dark">
        <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-clock-rotate-left me-2"></i>History</h3></div>
        <ul class="list-group list-group-flush small doc-history" id="doc-history">
          <?php foreach ($versions as $v): ?>
            <li class="list-group-item py-2">
              <a href="/documents/<?= $id ?>/versions/<?= (int) $v['id'] ?>" class="d-flex">
                <span class="me-auto"><b>v<?= (int) $v['version'] ?></b> · <?= e($kindLabel[$v['kind']] ?? $v['kind']) ?></span>
                <span class="text-muted"><?= e(rel_time($v['saved_at'])) ?></span>
              </a>
              <div class="text-muted"><?= e($v['saved_by_name'] ?? '') ?><?= $v['note'] && $v['kind'] !== 'auto' ? ' — ' . e($v['note']) : '' ?></div>
            </li>
          <?php endforeach; ?>
        </ul>
        <div class="card-footer small text-muted">Autosaves keep a snapshot every 10 minutes per editor. Use <b>Save version</b> to mark a milestone.</div>
      </div>
    </div>
  </div>
</div>

<?php if ($canEdit): ?>
<div class="modal fade" id="modal-checkpoint" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog"><div class="modal-content">
    <div class="modal-header bg-dark"><h5 class="modal-title"><i class="fas fa-bookmark me-2"></i>Save a version</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
      <label>Note <small class="text-muted">(optional)</small></label>
      <input class="form-control" id="checkpoint-note" maxlength="255" placeholder="e.g. Approved by client 2026-09-30">
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="doc-checkpoint">Save version</button></div>
  </div></div>
</div>
<div class="modal fade" id="modal-delete-doc" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog"><div class="modal-content">
    <form method="post" action="/documents/<?= $id ?>/delete">
      <?= csrf_field() ?>
      <div class="modal-header bg-danger"><h5 class="modal-title"><i class="fas fa-trash me-2"></i>Delete document</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <p>This permanently deletes <b><?= e($doc['title']) ?></b> and its history. To keep it but hide it, set the status to <b>Archived</b> instead.</p>
        <label>Type <b>DELETE</b> to confirm</label><input name="confirm" class="form-control" autocomplete="off" required>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-danger">Delete permanently</button></div>
    </form>
  </div></div>
</div>
<?php endif; ?>
