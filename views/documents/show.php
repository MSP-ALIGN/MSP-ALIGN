<?php
use Align\Compliance\Compliance;
use Align\Docs\Documents;
use Align\Docs\Publishing;

if ($client) {
    require __DIR__ . '/../partials/client_header.php';
}
$id = (int) $doc['id'];
$kindLabel = ['auto' => 'Autosave', 'manual' => 'Saved', 'restore' => 'Restored', 'created' => 'Created', 'upload' => 'Uploaded', 'publish' => 'Published'];
// 2.47.0 the draft against the published text (Docs\Publishing)
$pending = Publishing::pending($doc);
$pubN = Publishing::number($doc);
$archived = $doc['status'] === 'archived';
$signedEver = (bool) array_filter($signatures ?? [], fn($sr) => $sr['status'] === 'completed');
// 2.46.0 the current text is signed: the page opens on it with the signatures in its approval block; Edit shows the
// editor. (2.47.0) Only while the draft is the published text: with unpublished changes the editor opens on them.
$signedBody = $client && !$pending ? \Align\Docs\Signing::signedBody($doc) : null;
$signedReq = null;
$openSign = array_values(array_filter($signatures ?? [], fn($sr) => in_array($sr['status'], ['sent', 'countersign'], true)))[0] ?? null; // 2.58.0
$step = \Align\Docs\Status::step(($state ?? $doc) + ['stale' => $stale, 'sign' => null]);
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
    <span class="badge text-bg-<?= $pending ? 'warning' : Publishing::LABELS[$doc['status']][1] ?> me-2" id="doc-pub-state" data-status="<?= e($doc['status']) ?>"><?= e(Publishing::label($doc)) ?></span>
    <span class="doc-save-state small me-3" id="doc-state"><?= $canEdit ? 'All changes saved' : 'Read-only' ?></span>
    <?php if ($canEdit && !$archived): /* 2.58.0 one main button: the next thing to do. docs.js swaps Fill and Publish as the text changes */ ?>
      <?= \Align\View::fetch('documents/_next', ['doc' => $doc, 'state' => ($state ?? $doc) + ['stale' => $stale, 'sign' => null], 'step' => $step, 'signatures' => $signatures ?? [], 'blanks' => $state['blanks'] ?? 0, 'pending' => $pending]) ?>
    <?php elseif (!$archived): ?><span class="badge text-bg-<?= \Align\Docs\Status::STEPS[$step][1] ?> me-2"><?= e(\Align\Docs\Status::STEPS[$step][0]) ?></span><?php endif; ?>
    <button type="button" class="btn btn-sm btn-default me-2 d-xl-none" id="doc-side-btn" data-bs-toggle="offcanvas" data-bs-target="#doc-side" aria-controls="doc-side"><i class="fas fa-list-check me-1"></i><span id="doc-side-n">Details</span></button>
    <div class="btn-group btn-group-sm">
      <a class="btn btn-default" href="/documents/<?= $id ?>/print" target="_blank"><i class="fas fa-print me-1"></i>Print / PDF</a>
      <?php $aiReview = $canEdit && $client && $doc['status'] === 'active' && \Align\Ai\Ai::usable('compliance'); $aiUpdate = $canEdit && $client && !$archived && \Align\Ai\Ai::usable('drafts');
      if ($aiReview || $aiUpdate): /* 2.58.0 */ ?>
        <div class="btn-group btn-group-sm"><button class="btn btn-default dropdown-toggle" data-bs-toggle="dropdown" data-doc-ai><i class="fas fa-wand-magic-sparkles me-1"></i>AI</button>
          <div class="dropdown-menu dropdown-menu-end">
            <?php if ($aiReview): ?><a class="dropdown-item" href="/clients/<?= (int) $client['id'] ?>/ai-reviews?doc=<?= $id ?>"><i class="fas fa-fw fa-clipboard-check me-2"></i>Review with AI</a>
              <a class="dropdown-item" href="/documents/<?= $id ?>?published=1" data-ai-recheck><i class="fas fa-fw fa-rotate me-2"></i>Check the controls it covers again</a><?php endif; ?>
            <?php if ($aiUpdate): ?><a class="dropdown-item" href="/clients/<?= (int) $client['id'] ?>/ai-drafts/<?= $id ?>"><i class="fas fa-fw fa-file-pen me-2"></i>Update with AI</a><?php endif; ?>
          </div></div>
      <?php endif; ?>
      <?php if ($canEdit): ?>
        <div class="btn-group">
          <button class="btn btn-default dropdown-toggle" data-bs-toggle="dropdown" aria-label="More"><i class="fas fa-ellipsis-vertical"></i></button>
          <div class="dropdown-menu dropdown-menu-end">
            <?php if ($doc['status'] === 'active'): /* 2.47.0 the yearly review, from the document too */ ?>
              <form method="post" action="/documents/<?= $id ?>/reviewed"><?= csrf_field() ?><input type="hidden" name="back" value="doc"><button class="dropdown-item" data-reviewed><i class="fas fa-fw fa-calendar-check me-2"></i>Mark reviewed (no changes)</button></form>
            <?php endif; ?>
            <?php if ($openSign && !$archived): /* 2.58.0 it's still out for signature: asks what to do with that */ ?>
              <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modal-archive"><i class="fas fa-fw fa-box-archive me-2"></i>Archive…</a>
            <?php else: ?>
            <form method="post" action="/documents/<?= $id ?>/archive"><?= csrf_field() ?><input type="hidden" name="archived" value="<?= $archived ? '0' : '1' ?>">
              <button class="dropdown-item"<?= $archived ? '' : ' data-confirm="' . e('Archive this document? It leaves the client portal and the lists of current documents. You can restore it later.') . '" data-confirm-danger="0" data-confirm-ok="Archive"' ?>><i class="fas fa-fw fa-box-archive me-2"></i><?= $archived ? 'Restore from the archive' : 'Archive' ?></button></form>
            <?php endif; ?>
            <?php if ($client && !$archived): /* 2.58.0 */ ?>
              <form method="post" action="/documents/<?= $id ?>/no-sign"><?= csrf_field() ?><input type="hidden" name="on" value="<?= $doc['no_sign'] ? '0' : '1' ?>"><button class="dropdown-item"><i class="fas fa-fw fa-file-signature me-2"></i><?= $doc['no_sign'] ? 'It needs a signature' : 'Doesn\'t need a signature' ?></button></form>
            <?php endif; ?>
            <div class="dropdown-divider"></div>
            <?php if (\Align\Auth::can('admin')): ?>
              <form method="post" action="/documents/templates"><?= csrf_field() ?><input type="hidden" name="from_document" value="<?= $id ?>"><button class="dropdown-item"><i class="fas fa-fw fa-shapes me-2"></i>Save as a new template</button></form>
            <?php endif; ?>
            <?php if (\Align\Auth::can('admin')): ?>
              <a class="dropdown-item text-danger" href="#" data-bs-toggle="modal" data-bs-target="#modal-delete-doc"><i class="fas fa-fw fa-trash me-2"></i>Delete…</a>
            <?php else: ?>
              <span class="dropdown-item-text small text-muted">To remove it, archive it.<br>Only an admin can delete it.</span>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="alert alert-warning d-none align-items-center" id="doc-conflict" role="alert">
    <i class="fas fa-code-merge me-2"></i><span class="me-auto" id="doc-conflict-text"></span>
    <button type="button" class="btn btn-sm btn-light ms-2" id="doc-load-theirs">Load their version</button>
    <button type="button" class="btn btn-sm btn-default ms-2" id="doc-keep-mine">Keep mine</button>
  </div>
  <div class="alert alert-danger d-none" id="doc-error" role="alert"></div>
  <?php if (query('published') === '1' && $aiReview && !$pending && \Align\Ai\Drafts\Templates::controls($doc)): /* 2.59.0 just published: does it change the answers? */ ?>
    <form method="post" action="/clients/<?= (int) $client['id'] ?>/ai-reviews/recheck" class="alert alert-info d-flex flex-wrap align-items-center gap-2"><?= csrf_field() ?><input type="hidden" name="doc_id" value="<?= $id ?>"><span class="me-auto"><i class="fas fa-wand-magic-sparkles me-1"></i>AI can check the controls this document covers again, against its published text.<?= \Align\View::fetch('ai_jobs/_sent', ['kind' => 'review']) ?></span><button class="btn btn-sm btn-primary">Check these controls again</button></form>
  <?php endif; ?>
  <?php if ($pending): /* 2.47.0 */ ?>
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" data-pending-banner>
      <i class="fas fa-pen-ruler"></i>
      <span class="me-auto"><b>Unpublished changes.</b> <?= $client ? 'The client portal, printouts and signing' : 'Printouts' ?> still use v<?= $pubN ?><?= $doc['published_at'] ? ', published ' . e(fmt_date($doc['published_at'])) : '' ?><?= $signedEver ? '. It\'s signed: publishing these changes means signing it again' : '' ?>.</span>
      <a class="btn btn-sm btn-default" href="/documents/<?= $id ?>/print?draft=1" target="_blank"><i class="fas fa-print me-1"></i>Print the draft</a>
      <?php if ($canEdit): ?><form method="post" action="/documents/<?= $id ?>/discard" data-doc-versioned><?= csrf_field() ?><input type="hidden" name="base_version" value="<?= (int) $doc['version'] ?>">
        <button class="btn btn-sm btn-default" data-confirm="<?= e('Discard the unpublished changes and go back to v' . $pubN . '? The changes are kept in the history.') ?>" data-confirm-ok="Discard changes"><i class="fas fa-rotate-left me-1"></i>Discard changes</button></form><?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if ($client && $stale): /* 2.41.0 answers changed since this page was filled (untouched values only) */ ?>
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" data-update-available>
      <i class="fas fa-arrows-rotate"></i>
      <span class="me-auto"><b><?= $doc['status'] === 'active' ? 'Update available' : 'Answers changed' ?>:</b>
        <?= e(implode('; ', array_map(fn($k, $c) => \Align\Docs\Fields::FIELDS[$k][0] . ': ' . $c[0] . ' → ' . $c[1], array_keys($stale), $stale))) ?>.
        <?= $doc['status'] === 'active' ? '<span class="small">The update goes into the draft; the client sees the published version until you publish.</span>' : '' ?></span>
      <?php if ($canEdit): ?><form method="post" action="/documents/<?= $id ?>/fields"><?= csrf_field() ?><button class="btn btn-sm btn-warning">Update the draft</button></form><?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if ($client && $rebuildable && $canEdit): /* 2.41.0 made before its template had named fields */ ?>
    <div class="alert alert-info d-flex flex-wrap align-items-center gap-2" data-rebuild>
      <i class="fas fa-list-check"></i><span class="me-auto">This document was made before its template used client answers. <b>Rebuild with answers</b> makes the draft again from the template, filled in with them; the text before stays in its history<?= $doc['status'] === 'active' ? ' and the client sees the published version until you publish' : '' ?>.</span>
      <a class="btn btn-sm btn-primary" href="/clients/<?= (int) $client['id'] ?>/document-answers?rebuild=<?= $id ?>">Rebuild with answers</a>
    </div>
  <?php endif; ?>

  <div class="row">
    <div class="col-xl-9">
      <div class="card doc-card">
        <div class="card-body pb-0">
          <?php if ($client && $fieldKeys): /* 2.41.0 the Form tab beside the editor: this document's answers */ ?>
            <ul class="nav nav-tabs mb-2 doc-tabs">
              <li class="nav-item"><span class="nav-link active" aria-current="page"><i class="fas fa-pen me-1"></i>Editor</span></li>
              <li class="nav-item"><a class="nav-link" href="/clients/<?= (int) $client['id'] ?>/document-answers?doc=<?= $id ?>" data-form-tab><i class="fas fa-list-check me-1"></i>Client answers <span class="badge text-bg-light"><?= count($fieldKeys) ?></span></a></li>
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
              <div class="form-control form-control-sm bg-body-tertiary text-truncate" id="doc-status-label" title="<?= $canEdit ? e('Publish changes what the client sees; Archive is in the ⋯ menu') : '' ?>"><i class="fas fa-fw fa-circle-dot me-1 text-<?= Publishing::LABELS[$doc['status']][1] ?>"></i><?= e(Publishing::LABELS[$doc['status']][0]) ?><?= $pubN && $doc['kind'] === 'page' && $doc['status'] !== 'draft' ? ' v' . $pubN : '' ?></div>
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
          <?php if ($signedBody !== null): ?><div class="alert alert-warning small mx-3 mb-2"><i class="fas fa-triangle-exclamation me-1"></i>This text is signed. Changes stay in the draft until you publish them; publishing them means signing it again. The signed copy is kept.</div><?php endif; ?>
          <div id="doc-editor" class="doc-editor"></div>
        </div>
        <?php /* Cleaned by Docs\Html::clean when saved; docs.js hands it to the editor */ ?>
        <template id="doc-initial"><?= $doc['body_html'] ?></template>
      </div>
    </div>

    <div class="col-xl-3">
      <?php /* 2.58.0 three tabs; under 1200 px they open from the button at the top (docs.js moves the windows inside out to the page) */
      $tab = in_array($step, ['blanks', 'activate', 'publish', 'update'], true) ? 'finish' : ($client ? 'sign' : 'info'); ?>
      <div class="offcanvas-xl offcanvas-end doc-side" tabindex="-1" id="doc-side" aria-label="About this document">
        <div class="offcanvas-header pb-0 d-xl-none"><h2 class="h6 mb-0 text-truncate"><?= e($doc['title']) ?></h2><button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#doc-side" aria-label="Close"></button></div>
        <div class="offcanvas-body d-block">
          <ul class="nav nav-pills nav-fill doc-side-tabs mb-2" role="tablist">
            <?php foreach (['finish' => 'To finish'] + ($client ? ['sign' => 'Sign &amp; share'] : []) + ['info' => 'Info'] as $k => $label): ?>
              <li class="nav-item" role="presentation"><button type="button" class="nav-link py-1 px-2 <?= $tab === $k ? 'active' : '' ?>" id="doc-tab-<?= $k ?>" data-bs-toggle="pill" data-bs-target="#doc-pane-<?= $k ?>" role="tab" aria-controls="doc-pane-<?= $k ?>" aria-selected="<?= $tab === $k ? 'true' : 'false' ?>"><?= $label ?></button></li>
            <?php endforeach; ?>
          </ul>
      <?= \Align\View::fetch('documents/_links_once', ['once' => $linksOnce ?? null]) /* (2.34.0) "Create link only" */ ?>
          <div class="tab-content">
            <div class="tab-pane <?= $tab === 'finish' ? 'show active' : '' ?>" id="doc-pane-finish" role="tabpanel" aria-labelledby="doc-tab-finish">
              <?php if ($signedBody !== null): ?><p class="small text-muted" data-signed-note>Nothing to finish: this text is signed.</p><?php endif; ?>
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
                  <button type="button" class="btn btn-xs btn-default" id="doc-fill-facts"><i class="fas fa-id-badge me-1"></i>Fill from the client answers</button>
                <?php else: ?>
                  <a href="/clients/<?= (int) $doc['client_id'] ?>/document-answers"><i class="fas fa-id-badge me-1"></i>Fill in the client answers</a> <span class="text-muted">to fill the security lead and other roles in every document.</span>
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

<?php if (!empty($related) && $client): /* 2.38.1 the documents this one relies on; (2.38.2) required, then supporting */ ?><?= \Align\View::fetch('documents/_related', ['client' => $client, 'rows' => $related,
    'heading' => 'Documents this one relies on', 'intro' => 'The documents its framework requires alongside this one. The supporting ones below are optional: this document can cover those topics itself.',
    'none' => 'Optional documents that cover topics this one relies on. Add the ones you want as separate documents.',
    'canEdit' => $canEdit]) ?><?php endif; ?>

            </div>
<?php if ($client): ?>            <div class="tab-pane <?= $tab === 'sign' ? 'show active' : '' ?>" id="doc-pane-sign" role="tabpanel" aria-labelledby="doc-tab-sign">
      <div class="card card-dark"><div class="card-body small">
            <div class="d-flex align-items-center">
              <span class="me-auto"><i class="fas fa-door-open me-1 text-muted"></i>Client portal:
                <b class="<?= $doc['portal_shared'] ? 'text-success' : 'text-muted' ?>"><?= $doc['portal_shared'] ? ($doc['status'] === 'active' ? 'Shared' : 'Shared once published') : 'Not shared' ?></b></span>
              <?php if ($canEdit): ?><form method="post" action="/documents/<?= $id ?>/portal"><?= csrf_field() ?><input type="hidden" name="shared" value="<?= $doc['portal_shared'] ? '0' : '1' ?>">
                <button class="btn btn-xs btn-default"<?= $doc['portal_shared'] ? '' : ' data-confirm="' . e('Share this document with ' . $doc['client_name'] . '\'s client portal? Their portal users who can see documents can read it' . ($doc['status'] === 'active' ? ' now.' : ' once it\'s published.')) . '" data-confirm-danger="0" data-confirm-ok="Share"' ?>><?= $doc['portal_shared'] ? 'Hide' : 'Share' ?></button></form><?php endif; ?>
            </div>
      </div></div>
<?php if ($doc['client_id']): /* 2.34.0 */ ?><?= \Align\View::fetch('documents/_signatures', ['doc' => $doc, 'canEdit' => $canEdit, 'signatures' => $signatures, 'signContacts' => $signContacts, 'resign' => $resign, 'me' => \Align\Auth::user()]) ?><?php endif; ?>
<?php if ($doc['client_id']): /* 2.34.0 staff acknowledgments */ ?><?= \Align\View::fetch('documents/_acknowledgments', ['doc' => $doc, 'canEdit' => $canEdit, 'acks' => $acks, 'ackAgain' => $ackAgain, 'contacts' => $signContacts, 'controls' => $ackControls]) ?><?php endif; ?>

            </div>
<?php endif; ?>            <div class="tab-pane <?= $tab === 'info' ? 'show active' : '' ?>" id="doc-pane-info" role="tabpanel" aria-labelledby="doc-tab-info">
      <div class="card card-dark">
        <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-circle-info me-2"></i>Details</h3></div>
        <div class="card-body small">
          <div class="mb-1"><span class="text-muted">Published</span> <?php if ($pubN && $doc['status'] !== 'draft'): ?><b>v<?= $pubN ?></b><?= $doc['published_at'] ? ' · ' . e(fmt_date($doc['published_at'])) : '' ?><?php else: ?><span class="text-muted">not yet</span><?php endif; ?></div>
          <div class="mb-1"><span class="text-muted">Last saved</span> <span id="doc-updated"><?= e(rel_time($doc['updated_at'])) ?><?= $doc['updated_by_name'] ? ' by ' . e($doc['updated_by_name']) : '' ?></span></div>
          <div class="mb-1"><span class="text-muted">Created</span> <?= e(fmt_date($doc['created_at'])) ?><?= $doc['created_by_name'] ? ' by ' . e($doc['created_by_name']) : '' ?></div>
          <div class="mb-1 d-flex align-items-center gap-2"><label class="text-muted" for="doc-owner">Owner</label><?php /* 2.58.0 */ if ($canEdit): ?>
            <form method="post" action="/documents/<?= $id ?>/owner" class="flex-fill"><?= csrf_field() ?><input type="hidden" name="back" value="doc"><select class="form-select form-select-sm" id="doc-owner" name="owner_id" data-autosubmit><option value="0">Nobody</option><?php foreach ($owners as $uid => $uname): ?><option value="<?= (int) $uid ?>" <?= (int) $doc['owner_id'] === (int) $uid ? 'selected' : '' ?>><?= e($uname) ?></option><?php endforeach; ?></select></form>
            <?php else: ?><b><?= e($state['owner_name'] ?? 'Nobody') ?></b><?php endif; ?></div>
          <?php if ($doc['client_id']): ?><div><span class="text-muted">Client</span> <a href="/clients/<?= (int) $doc['client_id'] ?>"><?= e($doc['client_name']) ?></a></div>
          <?php endif; ?>
        </div>
      </div>

      <div class="card card-dark">
        <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-clipboard-check me-2"></i>Compliance evidence</h3></div>
        <div class="card-body small">
          <?php foreach ($evidence as $ev): $st = Compliance::STATUSES[$ev['status']]; ?>
            <div class="mb-2"><i class="fas fa-fw <?= $st[2] ?> text-<?= $st[1] ?> me-1"></i><a href="/clients/<?= (int) $doc['client_id'] ?>/compliance/<?= (int) $ev['framework_id'] ?>?open=<?= (int) $ev['control_id'] ?>#c<?= (int) $ev['control_id'] ?>"><?= e($ev['framework']) ?></a>
              <div class="text-muted ms-4"><?= e($ev['ref']) ?> — <?= e($ev['title']) ?></div></div>
          <?php endforeach; ?>
          <?php if (!$evidence): ?><p class="text-muted mb-0"><?= $doc['client_id'] ? 'Not linked yet. On a compliance checklist, pick this document as the evidence for an item (e.g. the WISP for "written program on file").' : 'Internal documents can’t be linked to client compliance items.' ?></p><?php endif; ?>
        </div>
      </div>

      <div class="card card-dark">
        <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-clock-rotate-left me-2"></i>History</h3></div>
        <ul class="list-group list-group-flush small doc-history" id="doc-history">
          <?php $others = 0; foreach ($versions as $v): $pub = $v['kind'] === 'publish'; $others += $pub ? 0 : 1; /* 2.47.0 published versions first-class; other saves behind "Show all saves" */ ?>
            <li class="list-group-item py-2<?= $pub ? '' : ' collapse doc-hist-more' ?>"<?= $pub ? ' data-hist-publish' : '' ?>>
              <a href="/documents/<?= $id ?>/versions/<?= (int) $v['id'] ?>" class="d-flex">
                <span class="me-auto"><?= $pub ? '<b>v' . (int) $v['pub_version'] . '</b> · Published' : e($kindLabel[$v['kind']] ?? $v['kind']) ?></span>
                <span class="text-muted"><?= e(rel_time($v['saved_at'])) ?></span>
              </a>
              <div class="text-muted"><?= e($v['saved_by_name'] ?? '') ?><?= $v['note'] && $v['kind'] !== 'auto' ? ' — ' . e($pub ? (string) preg_replace('/^Published v\d+:?\s*/', '', (string) $v['note']) : $v['note']) : '' ?></div>
            </li>
          <?php endforeach; ?>
          <?php if (!array_filter($versions, fn($v) => $v['kind'] === 'publish')): ?><li class="list-group-item py-2 text-muted"><?= $doc['kind'] === 'page' && $doc['status'] === 'draft' ? 'Not published yet.' : 'Published before versions were numbered; its saves are below.' ?></li><?php endif; ?>
        </ul>
        <div class="card-footer small text-muted">
          <?php if ($others): ?><button type="button" class="btn btn-link btn-sm p-0 mb-1" data-bs-toggle="collapse" data-bs-target=".doc-hist-more" aria-expanded="false">Show all saves (<?= $others ?>)</button><br><?php endif; ?>
          Each publish is kept here. Autosaves are kept every 10 minutes per editor; restoring one puts it back into the draft.</div>
      </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<?php if ($canEdit): ?>
<?php if (!$archived): /* 2.47.0 Publish: the draft becomes what the client portal, printouts and signing use */ ?>
<div class="modal fade" id="modal-publish" tabindex="-1" aria-labelledby="modal-publish-title" aria-hidden="true">
  <div class="modal-dialog"><div class="modal-content">
    <form method="post" action="/documents/<?= $id ?>/publish" data-doc-versioned><?= csrf_field() ?><input type="hidden" name="base_version" value="<?= (int) $doc['version'] ?>">
      <div class="modal-header bg-dark"><h5 class="modal-title" id="modal-publish-title"><i class="fas fa-upload me-2"></i>Publish v<?= (int) ($doc['published_version'] ?? 0) + 1 ?></h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <p class="small"><?= $client ? 'Printouts, signing and (when it\'s shared) the client portal will use this text.' : 'Printouts will use this text.' ?> The effective date and version in it are filled in now.</p>
        <?php if ($signedEver): ?><div class="alert alert-warning small py-2"><i class="fas fa-file-signature me-1"></i>v<?= $pubN ?> is signed. Publishing changes it, so it will need signing again.</div><?php endif; ?>
        <div class="alert alert-warning small py-2 d-none" data-publish-blanks></div>
        <?php /* 2.58.0 */ $nextReview = fmt_date(\Align\Docs\Overview::nextReview($doc['client_id'] ? (int) $doc['client_id'] : null)); if ($doc['status'] === 'active'): ?>
          <fieldset class="mb-3"><legend class="form-label fs-6 mb-1">Was this the full review?</legend>
            <div class="form-check"><input class="form-check-input" type="radio" name="review" value="0" id="publish-small" checked><label class="form-check-label fw-normal" for="publish-small">No, a small change. The review stays <?= $doc['review_due'] ? 'due ' . e(fmt_date($doc['review_due'])) : 'without a date' ?>.</label></div>
            <div class="form-check"><input class="form-check-input" type="radio" name="review" value="1" id="publish-review"><label class="form-check-label fw-normal" for="publish-review">Yes, I read all of it. The next one is due <?= e($nextReview) ?>.</label></div></fieldset>
        <?php else: ?><p class="small">Its first review is due <b><?= e($nextReview) ?></b>.</p><?php endif; ?>
        <?php if ($client && (!$doc['portal_shared'] || $doc['status'] === 'draft')): /* a draft from before 2.58.0 may be set to share by itself: asked too */ ?>
          <input type="hidden" name="ask_share" value="1">
          <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="share" value="1" id="publish-share"<?= $doc['portal_shared'] ? ' checked' : '' ?>><label class="form-check-label fw-normal" for="publish-share">Share it in <?= e($client['name']) ?>'s portal</label></div>
        <?php endif; ?>
        <?php if ($openSign): ?>
          <div class="alert alert-warning small py-2" data-publish-open><b>v<?= (int) $openSign['doc_version'] ?> is still out for signature<?= $openSign['signed_count'] ? ', and ' . (int) $openSign['signed_count'] . ' of ' . count($openSign['signers']) . ' signed' : '' ?>.</b>
            <div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="replace" value="1" id="publish-replace"><label class="form-check-label fw-normal" for="publish-replace">Send the new version to the same people instead. The earlier links stop working<?= $openSign['signed_count'] ? ', and everyone signs again' : '' ?>.</label></div></div>
        <?php endif; ?>
        <label class="form-label" for="publish-note">What changed? <small class="text-muted">(optional, kept in the history)</small></label>
        <input class="form-control" id="publish-note" name="note" maxlength="200" placeholder="<?= $doc['status'] === 'active' ? 'e.g. Updated the backup section' : 'e.g. First version, approved by the client' ?>">
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light me-auto" data-bs-dismiss="modal">Cancel</button>
        <?php if ($client && !$openSign && !$doc['no_sign']): ?><button class="btn btn-default" name="then" value="sign"><i class="fas fa-pen-nib me-1"></i>Publish and send for signature</button><?php endif; ?>
        <button class="btn btn-primary"><i class="fas fa-upload me-1"></i><?= $signedEver || !$client ? 'Publish' : 'Publish only' ?></button>
      </div>
    </form>
  </div></div>
</div>
<?php endif; ?>
<?php if ($openSign && !$archived): /* 2.58.0 */ ?>
<div class="modal fade" id="modal-archive" tabindex="-1" aria-labelledby="modal-archive-title" aria-hidden="true">
  <div class="modal-dialog"><div class="modal-content">
    <form method="post" action="/documents/<?= $id ?>/archive"><?= csrf_field() ?><input type="hidden" name="archived" value="1">
      <div class="modal-header bg-dark"><h5 class="modal-title" id="modal-archive-title"><i class="fas fa-box-archive me-2"></i>Archive</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body"><p>It leaves the client portal and the lists of current documents. You can restore it later.</p>
        <div class="alert alert-warning small py-2 mb-0">v<?= (int) $openSign['doc_version'] ?> is still out for signature.
          <div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="cancel_sign" value="1" id="archive-cancel" checked><label class="form-check-label fw-normal" for="archive-cancel">Cancel that request too. The signing links stop working.</label></div></div></div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Archive</button></div>
    </form>
  </div></div>
</div>
<?php endif; ?>
<div class="modal fade" id="modal-delete-doc" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog"><div class="modal-content">
    <form method="post" action="/documents/<?= $id ?>/delete">
      <?= csrf_field() ?>
      <div class="modal-header bg-danger"><h5 class="modal-title"><i class="fas fa-trash me-2"></i>Delete document</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <p>This permanently deletes <b><?= e($doc['title']) ?></b> and its history. To keep it but hide it, use <b>Archive</b> in the ⋯ menu instead.</p>
        <label>Type <b>DELETE</b> to confirm</label><input name="confirm" class="form-control" autocomplete="off" required>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-danger">Delete permanently</button></div>
    </form>
  </div></div>
</div>
<?php endif; ?>
