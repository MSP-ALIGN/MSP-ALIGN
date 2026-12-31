<?php
/** 2.60.0 A finished compliance review the client may see. @var array $r (Reviews::forPortal: no notes, evidence, proofs or people); bool $assigned. Escaped. */
use Align\Compliance\Compliance;

$section = null;
?>
<div class="portal-page-head"><a href="/portal/compliance<?= $assigned ? '/' . (int) $r['framework_id'] : '' ?>" class="small"><i class="fas fa-arrow-left me-1"></i><?= e($assigned ? $r['framework'] : 'Compliance') ?></a>
  <h1 class="h4 mb-0"><?= e($r['name']) ?> <span class="badge text-bg-<?= e((string) ($r['copy']['score']['tone'] ?? 'secondary')) ?> align-middle"><?= e((string) $r['score_label']) ?></span></h1>
  <div class="small text-muted"><?= e($r['framework']) ?> · as reviewed on <?= e(fmt_date($r['finished_at'])) ?></div></div>
<div class="card"><div class="card-body p-0 table-responsive"><table class="table table-sm mb-0"><tbody>
  <?php foreach ($r['copy']['controls'] as $c): [$l, $t] = Compliance::STATUSES[$c['status']] ?? Compliance::STATUSES['not_assessed']; if ($c['section'] !== $section): $section = $c['section']; ?><tr><th colspan="3" class="bg-body-tertiary small"><?= e($section) ?></th></tr><?php endif; ?>
    <tr><td class="text-nowrap small text-muted" style="width:70px"><?= e($c['ref']) ?></td><td><?= e($c['title']) ?></td><td class="text-end"><span class="badge text-bg-<?= $t ?> border"><?= e($l) ?></span></td></tr>
  <?php endforeach; ?></tbody></table></div></div>
