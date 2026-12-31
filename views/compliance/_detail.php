<?php
/**
 * 2.57.0 A control's details on the checklist: guidance, the automatic check, notes, owner, due date, proofs, matching answers,
 * roadmap projects and history. @var array $c (Checklist::rows), $client, $fw, $docs (the client's documents), $history
 * (Answers::history), $quarters; bool $canEdit. checklist.js saves each field as it changes ([data-ck-field]); without
 * JavaScript the page wraps this in a form with a Save button. Everything is escaped; links open in a new tab without a referrer.
 */
use Align\Compliance\Answers;
use Align\Compliance\Compliance;
use Align\Compliance\Proofs;
use Align\Compliance\Recheck;

$k = (int) $c['id'];
$ro = $canEdit ? '' : ' disabled';
$ind = $c['check'];
$short = fn(string $n) => trim(preg_replace('/\s*\(.*\)\s*$/', '', $n) ?? $n);
$linked = array_column($c['proofs'], 'document_id');
/** Text with its web addresses as links (the text is escaped first). */
$text = fn(string $t): string => preg_replace('~https?://[^\s<>"&]+(?:&amp;[^\s<>"&]+)*~i', '<a href="$0" target="_blank" rel="noopener noreferrer">$0</a>', e($t)) ?? e($t);
$val = fn(string $f, mixed $v): string => $v === null || $v === '' ? '(empty)' : ($f === 'status' ? (Compliance::STATUSES[$v][0] ?? (string) $v) : ($f === 'due_date' ? fmt_date((string) $v) : mb_strimwidth((string) $v, 0, 400, '…')));
$names = ['notes' => 'Notes', 'evidence' => 'Evidence', 'response' => 'Response for the auditor', 'owner' => 'Owner', 'due_date' => 'Due date'];
?>
<div class="ck-detail" data-ck-detail="<?= $k ?>">
  <div data-ck-part="top">
  <?php if ($c['guidance']): ?><p class="small text-muted mb-2"><?= e($c['guidance']) ?></p><?php endif; ?>
  <?php if (in_array('recheck', $c['is'], true)): ?>
    <div class="callout callout-warning py-2 small"><b>Please re-check.</b> <?= e(Recheck::WHY[$c['recheck']] ?? '') ?> <?php if ($canEdit): ?><button type="button" class="btn btn-xs btn-warning ms-1" data-ck-ok data-ck-js>Still correct</button><?php endif; ?></div>
  <?php endif; ?>
  <?php if ($c['slip']): /* 2.60.0 */ ?>
    <div class="callout callout-danger py-2 small"><b>May have slipped.</b> <?= e($c['slip']['what']) ?>, since <?= e(fmt_date($c['slip']['first_on'])) ?>. Fix it and set its new status<?php if ($canEdit): ?>, or say it's fine: <button type="button" class="btn btn-xs btn-default ms-1" data-ck-ok data-ck-js>Still correct</button><?php else: ?>.<?php endif; ?></div>
  <?php endif; ?>
  <?php if ($ind && empty($ind['unknown'])): ?>
    <div class="small mb-2 <?= $ind['ok'] ? 'text-success' : 'text-danger' ?>"><i class="fas fa-robot me-1"></i><?= e($ind['text']) ?><?php if ($ind['supports'] && $ind['ok']): ?> <span class="text-muted">· Supports this control; it doesn't show it's met</span><?php endif; ?>
      <?php if ($canEdit && $ind['suggest'] && $ind['suggest'] !== $c['status']): ?><button type="button" class="btn btn-xs btn-outline-secondary ms-1" data-ck-js data-ck-use data-from="check" data-status="<?= e($ind['suggest']) ?>" data-detail="<?= e($ind['label']) ?>">Use "<?= e(Compliance::STATUSES[$ind['suggest']][0]) ?>"</button><?php endif; ?></div>
  <?php endif; ?>
  </div>
  <div class="row g-3">
    <div class="col-lg-6">
      <label class="form-label small mb-1" for="ck-notes-<?= $k ?>">Notes or plan to fix it <span class="text-muted">(not shown to the client)</span></label>
      <textarea class="form-control form-control-sm" id="ck-notes-<?= $k ?>" name="c[<?= $k ?>][notes]" rows="3" maxlength="5000" data-ck-field="notes"<?= $ro ?>><?= e($c['notes']) ?></textarea>
      <div class="row g-2 mt-1">
        <div class="col-7"><label class="form-label small mb-1" for="ck-owner-<?= $k ?>">Owner</label><input class="form-control form-control-sm" id="ck-owner-<?= $k ?>" name="c[<?= $k ?>][owner]" maxlength="190" value="<?= e($c['owner']) ?>" data-ck-field="owner"<?= $ro ?>></div>
        <div class="col-5"><label class="form-label small mb-1" for="ck-due-<?= $k ?>">Due</label><input type="date" class="form-control form-control-sm" id="ck-due-<?= $k ?>" name="c[<?= $k ?>][due_date]" value="<?= e($c['due_date']) ?>" data-ck-field="due_date"<?= $ro ?>></div>
      </div>
      <div data-ck-part="roadmap"><?php if ($c['projects'] || ($canEdit && in_array('open', $c['is'], true))): ?>
        <div class="small mt-3"><b>Roadmap</b>
          <?php foreach ($c['projects'] as $p): ?><div><i class="fas fa-road text-muted me-1"></i><a href="/clients/<?= (int) $client['id'] ?>/roadmap"><?= e($p['title']) ?></a> <span class="text-muted">· <?= e(\Align\Roadmap\Roadmap::STATUSES[$p['status']][0] ?? $p['status']) ?><?= $p['target_quarter'] ? ', ' . e(quarter_label((string) $p['target_quarter'])) : '' ?></span></div><?php endforeach; ?>
          <?php if ($canEdit && in_array('open', $c['is'], true)): ?>
            <div class="d-flex flex-wrap gap-1 mt-1" data-ck-js><select class="form-select form-select-sm w-auto" data-ck-quarter aria-label="Quarter"><option value="">No quarter yet</option><?php foreach ($quarters as $q => $l): ?><option value="<?= e($q) ?>"><?= e($l) ?></option><?php endforeach; ?></select>
              <button type="button" class="btn btn-sm btn-default" data-ck-project><i class="fas fa-road me-1"></i>Add to roadmap</button></div>
          <?php endif; ?></div>
      <?php endif; ?></div>
    </div>
    <div class="col-lg-6">
      <div class="small mb-1"><b>Proof</b></div>
      <div class="ck-proofs">
        <div data-ck-part="proofs"><?php foreach ($c['proofs'] as $p): ?>
          <div class="ck-proof" data-proof="<?= (int) $p['id'] ?>"><i class="fas <?= $p['document_id'] !== null ? 'fa-file-lines' : 'fa-link' ?> text-muted"></i>
            <a href="<?= $p['document_id'] !== null ? '/documents/' . (int) $p['document_id'] : e((string) $p['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e(Proofs::name($p)) ?></a>
            <span class="text-muted"><?php if ($p['document_id'] !== null): ?><?= $p['doc_status'] !== 'active' ? '· ' . e(mb_strtolower(\Align\Docs\Documents::STATUSES[$p['doc_status']][0] ?? (string) $p['doc_status'])) . ' ' : '' ?><?= $p['portal_shared'] && $p['doc_status'] === 'active' ? '· shown to the client' : '' ?><?php endif; ?></span>
            <?php if ($canEdit): ?><button type="button" class="btn btn-link btn-sm p-0 ms-auto text-muted" data-ck-unproof="<?= (int) $p['id'] ?>" aria-label="Take <?= e(Proofs::name($p)) ?> off this control" title="Take off this control" data-ck-js><i class="fas fa-xmark" aria-hidden="true"></i></button><?php endif; ?></div>
        <?php endforeach; ?><?php if ($c['old_proof']): /* 2.60.0 */ ?><div class="small text-warning-emphasis mb-1">The newest is from <?= e(fmt_date($c['old_proof'])) ?>. Add newer proof<?php if ($canEdit): ?>, or <button type="button" class="btn btn-xs btn-default" data-ck-current data-ck-js>Still current</button><?php endif; ?></div><?php endif; ?></div>
        <?php if ($canEdit): ?>
          <div class="ck-add" data-ck-js>
            <label class="btn btn-sm btn-default mb-0"><i class="fas fa-upload me-1"></i>Upload a file<input type="file" class="visually-hidden" data-ck-file accept=".pdf,.docx,.xlsx,.csv,.png,.jpg,.jpeg"></label>
            <select class="form-select form-select-sm w-auto" data-ck-doc aria-label="Link one of the client's documents"><option value="">Link a document…</option><?php foreach ($docs as $d): if (in_array($d['id'], $linked)) continue; ?><option value="<?= (int) $d['id'] ?>"><?= e($d['title']) ?><?= $d['status'] === 'draft' ? ' (draft)' : '' ?></option><?php endforeach; ?></select>
            <button type="button" class="btn btn-sm btn-default" data-ck-link><i class="fas fa-link me-1"></i>Add a link</button>
          </div>
          <div class="input-group input-group-sm mt-1 d-none" data-ck-linkform><input type="url" class="form-control" placeholder="https://…" aria-label="Web address" data-ck-url maxlength="2000"><input class="form-control" placeholder="Name (optional)" aria-label="Name" data-ck-urlname maxlength="190"><button type="button" class="btn btn-default" data-ck-addlink>Add</button></div>
          <div class="small text-muted mt-1" data-ck-js>Or drop a file here. It's kept as a client document, not shared in the portal.</div>
        <?php endif; ?>
      </div>
      <label class="form-label small mb-1 mt-2" for="ck-ev-<?= $k ?>">Evidence in words <span class="text-muted">(where it is, who confirmed it)</span></label>
      <textarea class="form-control form-control-sm" id="ck-ev-<?= $k ?>" name="c[<?= $k ?>][evidence]" rows="2" maxlength="2000" data-ck-field="evidence"<?= $ro ?>><?= e($c['evidence']) ?></textarea>
      <label class="form-label small mb-1 mt-2" for="ck-resp-<?= $k ?>">Response for the auditor <span class="text-muted">(goes in the report and the audit package)</span></label>
      <textarea class="form-control form-control-sm" id="ck-resp-<?= $k ?>" name="c[<?= $k ?>][response]" rows="2" maxlength="5000" data-ck-field="response"<?= $ro ?>><?= e($c['response']) ?></textarea>
      <div data-ck-part="evidence"><?php if (preg_match('~https?://~i', (string) $c['evidence'])): ?><div class="small text-break mt-1" data-ck-evidence><?= nl2br($text((string) $c['evidence'])) ?></div><?php endif; ?></div>
    </div>
  </div>
  <div data-ck-part="matches"><?php if ($c['xw'] && $c['xw']['matches']): $xw = $c['xw']; ?>
    <details class="xw small mt-2"<?= $c['status'] === 'not_assessed' && $xw['answered'] ? ' open' : '' ?>><summary><i class="fas fa-link me-1"></i>Matches <?= count($xw['matches']) ?> control<?= count($xw['matches']) === 1 ? '' : 's' ?> in other frameworks<?= $xw['answered'] ? ' · ' . $xw['answered'] . ' answered' : '' ?></summary>
      <ul class="list-unstyled mb-0 mt-1"><?php foreach (array_slice($xw['matches'], 0, 8) as $m): [$ml, $mt] = Compliance::STATUSES[$m['status']]; ?>
        <li class="xw-match"><span class="badge text-bg-<?= $mt === 'light' ? 'secondary' : $mt ?>"><?= e($ml) ?></span> <span class="text-muted" title="<?= e($m['fw_name']) ?>"><?= e($short($m['fw_name'])) ?> ·</span> <strong><?= e($m['ref']) ?></strong> <?= e(mb_strimwidth($m['title'], 0, 110, '…')) ?>
          <?php if ($canEdit && $m['answered']): ?><button type="button" class="btn btn-xs btn-outline-info ms-1" data-ck-js data-ck-use data-from="match" data-status="<?= e($m['status']) ?>" data-notes="<?= e((string) $m['notes']) ?>" data-evidence="<?= e((string) $m['evidence']) ?>" data-doc="<?= (int) $m['document_id'] ?>" data-detail="<?= e($short($m['fw_name']) . ' ' . $m['ref']) ?>">Use this answer</button><?php endif; ?></li>
      <?php endforeach; ?><?php if (count($xw['matches']) > 8): ?><li class="text-muted">…and <?= count($xw['matches']) - 8 ?> more</li><?php endif; ?></ul></details>
  <?php endif; ?></div>
  <div data-ck-part="history"><details class="small mt-2" data-ck-history><summary class="text-muted"><i class="fas fa-clock-rotate-left me-1"></i>History<?= $history ? ' (' . count($history) . (count($history) === 50 ? '+' : '') . ')' : '' ?></summary>
    <?php if (!$history): ?><p class="text-muted mb-0 mt-1">No changes recorded yet. History starts with version 2.57.0<?= $c['at'] && $c['status'] !== 'not_assessed' ? '; this answer was last changed ' . e(fmt_date($c['at'])) . ($c['by'] ? ' by ' . e($c['by']) : '') : '' ?>.</p><?php endif; ?>
    <ul class="list-unstyled mb-0 mt-1"><?php foreach ($history as $h): ?>
      <li class="ck-hist"><span class="text-muted"><?= e(fmt_datetime($h['at'])) ?> · <?= e($h['user_name'] ?? ($h['source'] === 'api' ? 'API' : 'Align')) ?><?= in_array($h['source'], ['person'], true) ? '' : ' · ' . e(Answers::SOURCES[$h['source']] ?? '') ?><?= $h['detail'] ? ' (' . e($h['detail']) . ')' : '' ?></span>
        <?php foreach (array_diff_key($h['changes'], ['document_id' => 1]) as $f => [$was, $is]): ?><div><?php if ($f === 'status'): ?><b><?= e($val('status', $was)) ?> → <?= e($val('status', $is)) ?></b><?php elseif ($f === 'proof'): ?>Proof <?= $is !== null && $was !== null ? 'changed: ' . e((string) $was) . ' → ' . e((string) $is) : ($is !== null ? 'added: ' . e((string) $is) : 'taken off: ' . e((string) $was)) ?><?php elseif ($f === 'recheck'): ?>Confirmed<?php elseif ($f === 'confirmed'): /* 2.60.0 */ ?>Still correct: <?= e($val('status', $is)) ?><?php elseif ($f === 'current'): ?>Proof is still current<?php else: ?><?= e($names[$f] ?? $f) ?>: <span class="text-muted"><?= e($val($f, $was)) ?></span> → <?= e($val($f, $is)) ?><?php endif; ?></div><?php endforeach; ?></li>
    <?php endforeach; ?></ul></details></div>
</div>
