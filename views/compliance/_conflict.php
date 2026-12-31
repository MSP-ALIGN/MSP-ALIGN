<?php
/**
 * 2.57.0 A control somebody else changed while this person was changing it: what it says now and what wasn't saved. @var array
 * $c (a Checklist row), $mine (field => value), $docs (for a document's title). Escaped; used by the page and by checklist.js.
 */
use Align\Compliance\Compliance;

$val = fn(string $f, mixed $v): string => match (true) {
    $v === null || $v === '' => '(empty)',
    $f === 'status' => Compliance::STATUSES[$v][0] ?? (string) $v,
    $f === 'due_date' => fmt_date((string) $v),
    $f === 'document_id' => (string) (array_column($docs, 'title', 'id')[(int) $v] ?? 'Document #' . (int) $v),
    default => mb_strimwidth((string) $v, 0, 300, '…'),
};
$names = ['status' => 'Status', 'notes' => 'Notes', 'evidence' => 'Evidence', 'owner' => 'Owner', 'due_date' => 'Due date', 'document_id' => 'Document'];
foreach ($mine as $f => $v): ?>
  <div class="small row g-2"><div class="col-md-2 text-muted"><?= e($names[$f] ?? $f) ?></div>
    <div class="col-md-5"><span class="text-muted">Now<?= $c['by'] ? ' (' . e($c['by']) . ')' : '' ?>:</span> <?= e($val($f, $c[$f] ?? null)) ?></div>
    <div class="col-md-5"><span class="text-muted">Yours:</span> <?= e($val($f, $v)) ?></div></div>
<?php endforeach; ?>
