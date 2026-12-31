<?php
/**
 * 2.59.0 What changed in a document since one of its saved texts (Docs\Compare), e.g. after AI updated it. @var ?array $client; array $doc,
 * $v (the earlier version), $c (Compare::html); bool $canEdit. The compared words are escaped by Compare; the rest here.
 */
if ($client) {
    require __DIR__ . '/../partials/client_header.php';
}
$id = (int) $doc['id'];
$parts = array_filter([$c['changed'] ? $c['changed'] . ' reworded' : '', $c['added'] ? $c['added'] . ' added' : '', $c['removed'] ? $c['removed'] . ' removed' : '']);
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-2">
  <div class="me-auto">
    <div class="small"><a href="/documents/<?= $id ?>"><?= e($doc['title']) ?></a> /</div>
    <h1 class="h4 mb-0">What changed</h1>
    <div class="small text-muted">From the text saved <?= e(rel_time($v['saved_at'])) ?><?= $v['note'] ? ' (' . e($v['note']) . ')' : '' ?> to the draft now<?= $parts ? ': ' . e(implode(', ', $parts)) : '' ?>.</div>
  </div>
  <a class="btn btn-sm btn-primary" href="/documents/<?= $id ?>"><i class="fas fa-pen me-1"></i>Open the draft</a>
  <?php if ($canEdit): ?><form method="post" action="/documents/<?= $id ?>/versions/<?= (int) $v['id'] ?>/restore"><?= csrf_field() ?><button class="btn btn-sm btn-default" data-confirm="Put the earlier text back into the draft? The text now is kept in the history." data-confirm-danger="0" data-confirm-ok="Put it back"><i class="fas fa-rotate-left me-1"></i>Put the earlier text back</button></form><?php endif; ?>
</div>
<div class="card doc-card"><div class="card-body cmp-body" id="doc-compare">
  <?php if ($c['html'] === ''): ?><p class="text-muted mb-0">The words and links are the same. Only formatting may differ.</p><?php else: ?>
    <p class="small text-muted"><ins>Added words</ins> and <del>removed words</del> are marked.</p><?= $c['html'] ?>
  <?php endif; ?>
</div></div>
