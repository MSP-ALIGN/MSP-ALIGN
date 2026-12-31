<?php
/**
 * 2.41.0 A client's answers for its documents (Docs\Fields), as one form: every field, or one template's fields
 * (then "Save and make the draft"), or one document's fields (then back to it), or a rebuild of an older document.
 * Each field shows where its value comes from: typed (an answer), from a connection (used until someone types an
 * answer), or an AI suggestion waiting to be confirmed ("Use" makes it the answer). was[] carries the typed value the
 * page was loaded with, so saving changes only the answers changed here.
 * Vars: $client, $tpl (template row or null), $doc (document row or null), $rebuild (older document or null), $keys,
 * $groups, $values (Fields::values), $canEdit, $aiUsable, $existing (the template's newest document or null).
 * (2.44.0) $clientSend (the full form: questions can be sent to the client), $asked (fields on an open request),
 * $clientWaiting (the client's answers waiting for review), $requests (requests sent), $contacts (who can be asked).
 * All text is escaped with e(); values are plain text.
 */
use Align\Docs\ClientFields;
use Align\Docs\Fields;

require __DIR__ . '/../partials/client_header.php';
$cid = (int) $client['id'];
$answered = count(array_filter($keys ?? array_keys(Fields::FIELDS), fn($k) => $values[$k]['value'] !== ''));
$total = count($keys ?? Fields::FIELDS);
$hidden = fn() => ($tpl ? '<input type="hidden" name="template" value="' . (int) $tpl['id'] . '">' : '')
    . ($doc ? '<input type="hidden" name="doc" value="' . (int) $doc['id'] . '">' : '')
    . ($rebuild ? '<input type="hidden" name="rebuild" value="' . (int) $rebuild['id'] . '">' : '');
?>
<div class="card card-dark" id="doc-form">
  <div class="card-header py-2">
    <h1 class="card-title mt-2 h3"><i class="fas fa-fw fa-list-check me-2"></i><?php if ($rebuild): ?>Rebuild “<?= e($rebuild['title']) ?>”<?php elseif ($tpl): ?>Client answers: <?= e($tpl['name']) ?><?php elseif ($doc): ?>Client answers: <?= e($doc['title']) ?><?php else: ?>Client answers<?php endif; ?>
      <span class="badge text-bg-light ms-1" data-answered><?= $answered ?> of <?= $total ?> answered</span></h1>
    <div class="card-tools d-flex">
      <?php if ($canEdit && $aiUsable && $answered < $total): /* AI suggests only empty fields; suggestions wait to be confirmed */ ?>
        <form method="post" action="/clients/<?= $cid ?>/document-answers/suggest" class="me-2" data-ai-upload><?= csrf_field() ?><?= $hidden() ?>
          <span class="small text-muted d-none me-1" data-ai-wait><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Asking AI…</span>
          <button class="btn btn-sm btn-default" data-ai-submit data-suggest><i class="fas fa-wand-magic-sparkles me-1"></i>Suggest answers with AI</button></form>
      <?php endif; ?>
      <a class="btn btn-sm btn-default" href="<?= $doc ? '/documents/' . (int) $doc['id'] : "/clients/$cid/documents" ?>"><i class="fas fa-arrow-left me-1"></i><?= $doc ? 'Back to the document' : 'Documents' ?></a>
    </div>
  </div>
  <div class="card-body">
    <?php if ($canEdit && $aiUsable && $answered < $total): ?><?= \Align\View::fetch('ai_jobs/_sent', ['kind' => 'answers']) ?><?php endif; ?>
    <?php if ($rebuild): ?>
      <p class="mb-2">Answer the questions below, then <b>Save and rebuild</b> rebuilds the draft of “<?= e($rebuild['title']) ?>” from the template “<?= e($tpl['name']) ?>” with these answers. The text before stays in its history (Restore puts it back)<?= $rebuild['status'] === 'active' ? ', and the client sees the published version until you publish' : '' ?>.</p>
    <?php elseif ($tpl): ?>
      <p class="mb-2">These answers fill “<?= e($tpl['name']) ?>”. They're shared with every document of <?= e($client['name']) ?> that uses them, so you answer each one once.
        <?php if ($existing): ?><br><span class="text-muted small"><?= e($client['name']) ?> already has “<a href="/documents/<?= (int) $existing['id'] ?>"><?= e($existing['title']) ?></a>” (<?= e(\Align\Docs\Documents::STATUSES[$existing['status']][0] ?? $existing['status']) ?>) from this template. Saving updates the answers in its drafts; <b>Save and make the draft</b> makes another one.</span><?php endif; ?></p>
    <?php elseif ($doc): ?>
      <p class="mb-2">The answers this document uses. Saving updates them in this document<?= $doc['status'] === 'draft' ? '' : '’s draft when you choose Update' ?> and in the client's other drafts. Text you edited by hand in a document is never replaced.</p>
    <?php else: ?>
      <p class="mb-2">Answer once, and every document of <?= e($client['name']) ?> made from a template uses the answer. Draft documents update when an answer changes; a published document shows <b>Update available</b> and gets a new draft, so what the client sees doesn't change until someone publishes it. Text you edited by hand in a document is never replaced.</p>
    <?php endif; ?>
    <p class="small text-muted mb-3"><span class="badge text-bg-success me-1">Answer</span> typed by your team · <span class="badge text-bg-info me-1">From a connection</span> used until someone types an answer · <span class="badge text-bg-warning me-1">AI suggested, confirm</span> counts only after <b>Use</b>.</p>
    <?php if ($clientWaiting): /* 2.44.0 the client's answers wait here until a tech accepts them */ ?>
      <div class="border border-warning rounded p-3 mb-3" id="client-answers">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <h2 class="h6 mb-0 me-auto"><i class="fas fa-inbox me-1 text-warning"></i>Answers from <?= e($client['name']) ?> waiting for you</h2>
          <?php $plain = array_filter($clientWaiting, fn($w) => !$w['changed']); /* (review) Accept all: only what this page shows, never an answer to a changed field */ ?>
          <?php if ($canEdit && count($plain) > 1): ?>
            <form method="post" action="/clients/<?= $cid ?>/document-answers/review" class="d-inline"><?= csrf_field() ?><input type="hidden" name="all" value="1"><input type="hidden" name="accept" value="1">
              <?php foreach ($plain as $w): ?><input type="hidden" name="ids[]" value="<?= (int) $w['id'] ?>"><?php endforeach; ?>
              <button class="btn btn-xs btn-success" data-accept-all>Accept all <?= count($plain) ?><?= count($plain) < count($clientWaiting) ? ' unchanged' : '' ?></button></form>
          <?php endif; ?>
        </div>
        <p class="small text-muted mb-2">Accepting an answer saves it like one your team typed, and updates the client's draft documents.</p>
        <?php foreach ($clientWaiting as $w): $k = (string) $w['field']; $now = $values[$k]['value'] ?? ''; ?>
          <div class="border-top py-2 d-flex flex-wrap align-items-center gap-2" data-client-answer="<?= (int) $w['id'] ?>" data-client-field="<?= e($k) ?>">
            <div class="me-auto">
              <div class="fw-semibold"><?= e(Fields::FIELDS[$k][0]) ?></div>
              <div><?php if ($w['cleared']): ?><i>Doesn't apply</i> <span class="text-muted small">(accepting removes the answer)</span><?php else: ?><?= e($w['answer']) ?><?php endif; ?>
                <?php if (!$w['cleared'] && $w['answer'] === $now): ?> <span class="badge text-bg-light">Same as now</span><?php endif; ?>
                <?php if ($w['changed']): ?> <span class="badge text-bg-warning" data-changed-since title="Someone saved another answer after this was sent: the client saw <?= e($w['sent_value'] !== '' ? $w['sent_value'] : 'nothing') ?>">Changed since sent</span><?php endif; ?></div>
              <div class="small text-muted"><?= e($w['from_name']) ?> · <?= e(fmt_date($w['answered_at'])) ?><?php if ($now !== '' && $w['answer'] !== $now): ?> · now: <?= e($now) ?><?php endif; ?><?php if ($w['changed']): ?> · they saw: <?= e($w['sent_value'] !== '' ? $w['sent_value'] : 'nothing') ?><?php endif; ?></div>
            </div>
            <?php if ($canEdit): ?>
              <form method="post" action="/clients/<?= $cid ?>/document-answers/review" class="d-inline"><?= csrf_field() ?><input type="hidden" name="answer_id" value="<?= (int) $w['id'] ?>"><input type="hidden" name="accept" value="1">
                <button class="btn btn-xs btn-success">Accept</button></form>
              <form method="post" action="/clients/<?= $cid ?>/document-answers/review" class="d-inline"><?= csrf_field() ?><input type="hidden" name="answer_id" value="<?= (int) $w['id'] ?>">
                <button class="btn btn-xs btn-default">Decline</button></form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if (!$groups): ?>
      <p class="empty-state mb-0">This <?= $tpl ? 'template' : 'document' ?> has no named fields. Fill its blanks in the editor (the Blanks list shows them).</p>
    <?php else: ?>
    <?php /* (2.44.0 review) data-unsaved: sending questions (another form) warns before typed answers are lost */ ?>
    <form method="post" action="/clients/<?= $cid ?>/document-answers" data-answers-form data-unsaved>
      <?php /* (2.41.0 review) Enter in a field submits the form's first button: make that a plain save, never Use or Dismiss */ ?>
      <?php if ($canEdit): ?><button class="visually-hidden" name="go" value="save" tabindex="-1" aria-hidden="true">Save</button><?php endif; ?>
      <?= csrf_field() ?><?= $hidden() ?>
      <?php foreach ($groups as $g => $fields): ?>
        <h2 class="h6 text-uppercase text-muted mt-3 mb-2"><?= e(Fields::GROUPS[$g]) ?></h2>
        <div class="row g-3">
          <?php foreach ($fields as $k => [$label, $help, $type, , $options, $max]): $v = $values[$k]; $typed = $v['source'] === 'typed' ? $v['value'] : ''; ?>
            <div class="col-md-6 col-xl-4" data-field-row="<?= e($k) ?>">
              <label class="form-label mb-1 d-flex align-items-center gap-1" for="ans-<?= e($k) ?>"><?= e($label) ?>
                <?php if ($v['source'] === 'typed'): ?><span class="badge text-bg-success">Answer</span>
                <?php elseif ($v['source'] === 'auto'): ?><span class="badge text-bg-info" title="<?= e($v['from']) ?>">From a connection</span><?php endif; ?></label>
              <?php /* was[]: the typed answer when the page was loaded (a connection's value is never saved as an answer unless typed) */ ?>
              <input type="hidden" name="was[<?= e($k) ?>]" value="<?= e($typed) ?>">
              <?php if ($type === 'select'): ?>
                <select class="form-select form-select-sm" id="ans-<?= e($k) ?>" name="answers[<?= e($k) ?>]" <?= $canEdit ? '' : 'disabled' ?>>
                  <option value="">Not answered</option>
                  <?php foreach ($options as $o): ?><option value="<?= e($o) ?>" <?= $typed === $o ? 'selected' : '' ?>><?= e($o) ?></option><?php endforeach; ?>
                </select>
              <?php else: ?>
                <input class="form-control form-control-sm" id="ans-<?= e($k) ?>" name="answers[<?= e($k) ?>]" value="<?= e($typed) ?>" maxlength="<?= (int) $max ?>"
                  type="<?= $type === 'email' ? 'email' : 'text' ?>" placeholder="<?= e($v['source'] === 'auto' ? $v['auto'] : '') ?>" <?= $canEdit ? '' : 'readonly' ?>>
              <?php endif; ?>
              <?php if ($v['source'] === 'auto'): ?><div class="form-text text-info-emphasis">From <?= e($v['from']) ?>: <b><?= e($v['auto']) ?></b>. Type an answer to use something else.</div>
              <?php elseif ($v['source'] === 'typed' && $v['auto'] !== '' && $v['auto'] !== $v['value']): /* "Refresh from connections": the connection now says something else */ ?>
                <div class="form-text text-warning-emphasis" data-differs>Your connections say <b><?= e($v['auto']) ?></b> (<?= e($v['from']) ?>). Clear the answer to use it.</div><?php endif; ?>
              <?php if ($v['suggested'] !== '' && $v['source'] !== 'typed'): ?>
                <div class="alert alert-warning py-1 px-2 mt-1 mb-0 small d-flex align-items-center gap-2" data-suggestion>
                  <span><span class="badge text-bg-warning me-1">AI suggested, confirm</span><?= e($v['suggested']) ?></span>
                  <?php if ($canEdit): ?><button class="btn btn-xs btn-primary ms-auto" name="accept[<?= e($k) ?>]" value="1">Use</button>
                    <button class="btn btn-xs btn-light" formaction="/clients/<?= $cid ?>/document-answers/dismiss" name="key" value="<?= e($k) ?>" formnovalidate>Dismiss</button><?php endif; ?>
                </div>
              <?php endif; ?>
              <div class="form-text"><?= e($help) ?></div>
              <?php if ($clientSend && $canEdit && ClientFields::sendable($k)): /* 2.44.0 ticked boxes belong to the send form below */ ?>
                <?php if (($asked[$k] ?? '') === 'waiting'): ?><div class="small text-warning mt-1" data-asked><i class="fas fa-inbox me-1"></i>Client answer waiting above</div>
                <?php elseif (isset($asked[$k])): ?><div class="small text-warning mt-1" data-asked><i class="fas fa-hourglass-half me-1"></i>Asked the client</div>
                <?php else: ?><div class="form-check small mt-1 mb-0"><input class="form-check-input" type="checkbox" form="ask-form" name="fields[]" value="<?= e($k) ?>" id="askf-<?= e($k) ?>">
                  <label class="form-check-label" for="askf-<?= e($k) ?>">Ask the client</label></div><?php endif; ?>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($canEdit): ?>
        <div class="mt-4 d-flex flex-wrap gap-2">
          <?php if ($rebuild): ?><button class="btn btn-primary" name="go" value="rebuild"><i class="fas fa-rotate me-1"></i>Save and rebuild</button>
          <?php elseif ($tpl): ?><button class="btn btn-primary" name="go" value="create"><i class="fas fa-file-circle-plus me-1"></i>Save and make the draft</button><?php endif; ?>
          <button class="btn <?= $tpl || $rebuild ? 'btn-default' : 'btn-primary' ?>" name="go" value="save"><i class="fas fa-check me-1"></i><?= $doc ? 'Save and go back' : 'Save answers' ?></button>
        </div>
      <?php endif; ?>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php if ($clientSend && ($canEdit || $requests)): /* 2.44.0 send questions to the client; what was sent */ ?>
<div class="card card-dark" id="client-send">
  <div class="card-header py-2"><h2 class="card-title h5 mt-1"><i class="fas fa-paper-plane me-2"></i>Ask the client</h2></div>
  <div class="card-body">
    <?php if ($canEdit): ?>
      <form method="post" action="/clients/<?= $cid ?>/document-answers/ask" id="ask-form" class="mb-3">
        <?= csrf_field() ?>
        <p class="small text-muted mb-2">Tick <b>Ask the client</b> on the questions above that only <?= e($client['name']) ?> can answer, choose who to ask and send. They get a private link (no sign-in; a portal user also sees it in the portal) showing what you have now, to confirm or correct. Nothing changes until you accept their answers.</p>
        <?php if (!$contacts): ?>
          <p class="small text-warning mb-0">Add a contact with an email address to <?= e($client['name']) ?> first.</p>
        <?php else: ?>
          <div class="row g-2">
            <div class="col-md-5"><select class="form-select form-select-sm" name="contact_id" aria-label="Contact" required><option value="">Choose a contact…</option>
              <?php foreach ($contacts as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['name']) ?><?= $c['title'] ? ' (' . e($c['title']) . ')' : '' ?> · <?= e($c['email']) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-7"><input class="form-control form-control-sm" name="message" maxlength="2000" placeholder="Message (optional)" aria-label="Message"></div>
          </div>
          <div class="mt-2"><button class="btn btn-sm btn-primary" name="action" value="send" <?= \Align\Mail\Mail::ready() ? '' : 'disabled title="Email isn\'t set up"' ?>><i class="fas fa-paper-plane me-1"></i>Send ticked questions</button>
            <button class="btn btn-sm btn-outline-primary" name="action" value="link" title="Nothing is emailed: you send the link yourself"><i class="fas fa-link me-1"></i>Create link only</button></div>
        <?php endif; ?>
      </form>
    <?php endif; ?>
    <?php if ($requests): ?>
      <h3 class="h6">Sent</h3>
      <ul class="list-group list-group-flush small">
        <?php foreach ($requests as $r): $done = count(array_filter($r['fields'], fn($f) => $f['answer'] !== null)); $n = count($r['fields']); ?>
          <li class="list-group-item px-0 d-flex flex-wrap align-items-center gap-2" data-request="<?= (int) $r['id'] ?>">
            <span class="me-auto"><?= e($r['name']) ?> · <?= $n ?> <?= $n === 1 ? 'question' : 'questions' ?> · sent <?= e(fmt_date($r['sent_at'])) ?><?= $r['sent_by_name'] ? ' by ' . e($r['sent_by_name']) : '' ?></span>
            <span class="badge text-bg-<?= $r['status'] === 'answered' ? 'success' : ($r['status'] === 'cancelled' || $r['expired'] ? 'secondary' : 'info') ?>"><?= e($r['status'] === 'open' ? ($r['expired'] ? 'Expired' : "Waiting ($done of $n)") : ucfirst($r['status'])) ?></span>
            <?php if ($canEdit && $r['status'] === 'open' && !$r['expired']): ?><form method="post" action="/clients/<?= $cid ?>/document-answers/cancel" class="d-inline"><?= csrf_field() ?><input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>"><button class="btn btn-xs btn-outline-danger" data-confirm="Cancel this request? The link stops working." data-confirm-ok="Cancel">Cancel</button></form><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
