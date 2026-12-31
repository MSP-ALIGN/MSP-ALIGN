<?php
/**
 * 2.60.0 A finished review: its copy of every answer, or what changed against another one. @var array $client, $r (Reviews::load), $others (the
 * framework's other finished ones); ?array $fw (null: no longer assigned), $cmp (a, b, then, now, d: Reviews::compare); string $with; bool $canEdit.
 * Read from the kept copy, not from today's checklist. Everything is escaped.
 */
use Align\Compliance\Compliance;

require __DIR__ . '/../partials/client_header.php';
$cid = (int) $client['id'];
$rid = (int) $r['id'];
$s = $r['copy']['score'];
$badge = function (?string $st): string { [$l, $t] = Compliance::STATUSES[$st] ?? ['–', 'light']; return '<span class="badge text-bg-' . $t . ($t === 'light' ? ' border' : '') . '">' . e($l) . '</span>'; };
?>
<div class="small"><a href="/clients/<?= $cid ?>/compliance">Compliance</a> / <?php if ($fw): ?><a href="/clients/<?= $cid ?>/compliance/<?= (int) $fw['id'] ?>"><?= e($r['framework']) ?></a> / <a href="/clients/<?= $cid ?>/compliance/<?= (int) $fw['id'] ?>/reviews">Reviews</a> /<?php else: ?><?= e($r['framework']) ?> /<?php endif; ?></div>
<div class="d-flex flex-wrap align-items-center gap-2 mb-1">
  <h1 class="h4 mb-0 me-auto"><?= e($r['name']) ?> <span class="badge text-bg-<?= e((string) ($s['tone'] ?? 'secondary')) ?> align-middle"><?= e((string) $r['score_label']) ?></span></h1>
  <?php if ($fw && $canEdit): ?><a class="btn btn-sm btn-default" href="/clients/<?= $cid ?>/compliance/<?= (int) $fw['id'] ?>/package?review=<?= $rid ?>"><i class="fas fa-box-archive me-1"></i>Audit package</a><?php endif; ?>
  <?php if ($canEdit): ?><form method="post" action="/clients/<?= $cid ?>/compliance-reviews/<?= $rid ?>"><?= csrf_field() ?><button class="btn btn-sm btn-default" name="shared" value="<?= $r['portal_shared'] ? 0 : 1 ?>"><?= $r['portal_shared'] ? '<i class="fas fa-eye-slash me-1"></i>Hide from the client' : '<i class="fas fa-share-nodes me-1"></i>Show to the client' ?></button></form><?php endif; ?>
</div>
<p class="small text-muted"><?= e($r['framework']) ?> · finished <?= e(fmt_date($r['finished_at'])) ?><?= $r['finished_name'] ? ' by ' . e($r['finished_name']) : '' ?><?= $r['lead_name'] ? ' · led by ' . e($r['lead_name']) : '' ?><?= (int) $r['unchecked'] ? ' · ' . (int) $r['unchecked'] . ' not looked at' : '' ?><?= $r['portal_shared'] ? ' · shown to the client' : '' ?></p>
<?php if ($r['intact']): ?><p class="small"><i class="fas fa-lock text-muted me-1"></i>This is the copy kept when the review was finished. Later changes don't touch it. <span class="text-muted text-break">SHA-256 <?= e($r['snapshot_hash']) ?></span></p>
<?php else: ?><div class="alert alert-danger">This copy was changed in the database after the review was finished, so don't rely on it.</div><?php endif; ?>
<?php if ($r['note']): ?><div class="card card-body py-2"><?= nl2br(e($r['note'])) ?></div><?php endif; ?>

<?php if ($fw || $others): ?>
  <form method="get" class="d-flex flex-wrap align-items-center gap-2 mb-3 fit-select"><label class="small" for="rv-with">Compare with</label>
    <select class="form-select form-select-sm w-auto" id="rv-with" name="with" data-autosubmit><option value="">Nothing: show this review</option><?php if ($fw): ?><option value="now"<?= $with === 'now' ? ' selected' : '' ?>>The answers now</option><?php endif; ?><?php foreach ($others as $o): ?><option value="<?= (int) $o['id'] ?>"<?= $with === (string) $o['id'] ? ' selected' : '' ?>><?= e($o['name'] . ', ' . fmt_date($o['finished_at'])) ?></option><?php endforeach; ?></select>
    <noscript><button class="btn btn-sm btn-default">Compare</button></noscript></form>
<?php endif; ?>

<?php if ($cmp): $d = $cmp['d']; ?>
  <div class="card" id="review-compare"><div class="card-header py-2"><h2 class="card-title h6 mt-1"><?= e($cmp['a']) ?> → <?= e($cmp['b']) ?></h2></div>
    <div class="card-body"><p class="mb-2">Score <b><?= e((string) $cmp['then']['label']) ?></b> → <b><?= e((string) $cmp['now']['label']) ?></b> · <span class="text-success"><?= count($d['better']) ?> better</span> · <span class="text-danger"><?= count($d['worse']) ?> worse</span></p>
      <?php if (!array_filter($d)): ?><p class="text-muted mb-0">Every control has the same status.</p><?php endif; ?>
      <?php foreach (['worse' => 'Worse', 'better' => 'Better', 'other' => 'Changed otherwise', 'new' => 'New controls', 'gone' => 'No longer in the framework'] as $k => $l): if (!$d[$k]) continue; ?>
        <h3 class="h6 mt-3"><?= $l ?> (<?= count($d[$k]) ?>)</h3>
        <ul class="list-unstyled mb-0"><?php foreach ($d[$k] as [$c, $was, $is]): ?><li class="py-1 border-top d-flex flex-wrap gap-2 small" data-cmp="<?= $k ?>"><span class="me-auto"><span class="text-muted"><?= e($c['ref']) ?></span> <?= e($c['title']) ?></span><span class="text-nowrap"><?= $was !== null ? $badge($was) : '' ?><?= $was !== null && $is !== null ? ' → ' : '' ?><?= $is !== null ? $badge($is) : '' ?></span></li><?php endforeach; ?></ul>
      <?php endforeach; ?>
    </div></div>
<?php else: $section = null; ?>
  <div class="card"><div class="card-body p-0 table-responsive"><table class="table mb-0" id="review-copy">
    <thead class="text-dark"><tr><th>Control</th><th>Status</th><th>Response and evidence</th><th>Proof</th><th>Looked at</th></tr></thead><tbody>
    <?php foreach ($r['copy']['controls'] as $c): if ($c['section'] !== $section): $section = $c['section']; ?><tr><th colspan="5" class="bg-body-tertiary small"><?= e($section) ?></th></tr><?php endif; ?>
      <tr><td><span class="text-muted small"><?= e($c['ref']) ?></span> <?= e($c['title']) ?><?= $c['owner'] ? '<div class="small text-muted">' . e($c['owner']) . '</div>' : '' ?></td><td><?= $badge($c['status']) ?><?= $c['slip'] ? '<div class="small text-danger">' . e($c['slip']) . '</div>' : '' ?></td>
        <td class="small text-break"><?= nl2br(e(trim($c['response'] . "\n" . $c['evidence']))) ?><?php if (trim((string) $c['notes']) !== ''): ?><details><summary class="text-muted">Internal notes</summary><?= nl2br(e($c['notes'])) ?></details><?php endif; ?></td>
        <td class="small text-break"><?php foreach ($c['proofs'] as $p): ?><div><?= e($p['name']) ?> <span class="text-muted"><?= e(fmt_date($p['date'])) ?></span></div><?php endforeach; ?></td>
        <td class="small"><?= $c['checked_at'] ? e(fmt_date($c['checked_at'])) . '<div class="text-muted">' . e((string) $c['checked_by']) . '</div>' : '<span class="text-danger">No</span>' ?></td></tr>
    <?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
