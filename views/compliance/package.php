<?php
/**
 * 2.60.0 An audit package: what an auditor would miss, a button that makes it, and those ready to download. @var array $client, $fw, $finished
 * (Reviews::finished), $missing (Package::missing), $ready (Package::ready); ?array $review (the finished one it's made from). Escaped.
 */
use Align\Compliance\Package;
use Align\Docs\Files;

require __DIR__ . '/../partials/client_header.php';
$cid = (int) $client['id'];
$base = "/clients/$cid/compliance/" . (int) $fw['id'];
?>
<div class="small"><a href="/clients/<?= $cid ?>/compliance">Compliance</a> / <a href="<?= $base ?>"><?= e($fw['name']) ?></a> /</div>
<h1 class="h4 mb-1">Audit package</h1>
<p class="text-muted small">One ZIP with the report, an index by control, the proof files, the policies with their signed copies, and the log of recurring tasks.</p>
<div class="row"><div class="col-lg-7">
  <?php foreach ($ready as $i => $p): $left = json_decode((string) $p['left_out'], true) ?: []; ?>
    <div class="card" data-package="<?= (int) $p['id'] ?>"><div class="card-body py-2 d-flex flex-wrap align-items-center gap-2">
      <div class="me-auto"><b><?= e($p['review_name'] ?? 'Answers of ' . fmt_date($p['ready_at'])) ?></b><div class="small text-muted"><?= e(Files::size((int) $p['file_size'])) ?> · made <?= e(rel_time($p['ready_at'])) ?><?= $p['created_name'] ? ' by ' . e($p['created_name']) : '' ?> · kept until <?= e(fmt_date(date('Y-m-d', strtotime((string) $p['ready_at']) + Package::KEEP_DAYS * 86400))) ?><?= $p['notes'] ? ' · <b class="text-danger">with internal notes</b>' : '' ?></div>
        <?php if ($left): ?><details class="small"><summary><?= count($left) ?> left out</summary><ul class="mb-0"><?php foreach ($left as $l): ?><li><?= e($l) ?></li><?php endforeach; ?></ul></details><?php endif; ?></div>
      <a class="btn btn-sm btn-<?= $i ? 'default' : 'primary' ?>" href="/clients/<?= $cid ?>/compliance-packages/<?= (int) $p['id'] ?>"><i class="fas fa-download me-1"></i>Download</a></div></div>
  <?php endforeach; ?>
  <form method="get" class="d-flex flex-wrap align-items-center gap-2 mb-2 fit-select"><label class="small" for="pk-from">Make it from</label>
    <select class="form-select form-select-sm w-auto" id="pk-from" name="review" data-autosubmit><option value="">The answers now</option><?php foreach ($finished as $r): ?><option value="<?= (int) $r['id'] ?>"<?= $review && (int) $review['id'] === (int) $r['id'] ? ' selected' : '' ?>><?= e($r['name'] . ', ' . fmt_date($r['finished_at'])) ?></option><?php endforeach; ?></select><noscript><button class="btn btn-sm btn-default">Show</button></noscript></form>
  <div class="card" id="package-missing"><div class="card-header py-2"><h2 class="card-title h6 mt-1"><?= $missing ? 'What an auditor would miss' : '<i class="fas fa-circle-check text-success me-1"></i>Nothing is missing' ?></h2></div>
    <?php if ($missing): ?><div class="card-body small"><?php foreach ($missing as [$l, $xs]): ?><details class="mb-1"><summary><?= e($l) ?>: <b><?= count($xs) ?></b></summary><ul class="mb-1"><?php foreach ($xs as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul></details><?php endforeach; ?></div><?php endif; ?></div>
  <form method="post" action="<?= $base ?>/package" class="card card-body" id="package-make"><?= csrf_field() ?><input type="hidden" name="review_id" value="<?= (int) ($review['id'] ?? 0) ?>">
    <div class="form-check mb-1"><input class="form-check-input" type="checkbox" name="notes" value="1" id="pk-notes"><label class="form-check-label" for="pk-notes">Include internal notes</label></div>
    <p class="small text-muted">Notes are written for your team. Auditors read the <b>Response for the auditor</b> and <b>Evidence</b> of each control, which are always included.</p>
    <div><button class="btn btn-<?= $ready ? 'default' : 'primary' ?>"><i class="fas fa-box-archive me-1"></i>Make the package</button></div>
    <p class="small text-muted mt-2 mb-0">It's made in the background. Techs and admins can download it for <?= Package::KEEP_DAYS ?> days, each download is logged, and then it's deleted.</p></form>
</div></div>
