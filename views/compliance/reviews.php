<?php
/**
 * 2.60.0 A framework's yearly reviews for a client: the open one and how to finish it, or a form to start one, and the finished ones.
 * @var array $client, $fw (with last_reviewed, next_review), $rows (Checklist::rows, only while one is open), $finished (Reviews::finished), $people;
 *   ?array $open; bool $canEdit. Everything is escaped; the controller checks the role again.
 */
use Align\Compliance\Reviews;

require __DIR__ . '/../partials/client_header.php';
$cid = (int) $client['id'];
$fid = (int) $fw['id'];
$base = "/clients/$cid/compliance/$fid";
$total = count($rows);
$left = array_values(array_filter($rows, fn($c) => in_array('review', $c['is'], true)));
$look = array_filter($left, fn($c) => in_array('look', $c['is'], true));
$pct = $total ? (int) floor(($total - count($left)) / $total * 100) : 0;
?>
<div class="small"><a href="/clients/<?= $cid ?>/compliance">Compliance</a> / <a href="<?= $base ?>"><?= e($fw['name']) ?></a> /</div>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3"><h1 class="h4 mb-0 me-auto">Reviews</h1>
  <?php if ($canEdit): ?><a class="btn btn-sm btn-default" href="<?= $base ?>/package"><i class="fas fa-box-archive me-1"></i>Audit package</a><?php endif; ?></div>
<div class="row">
  <div class="col-lg-7">
    <?php if ($open): ?>
      <div class="card" id="review-open">
        <div class="card-header py-2"><h2 class="card-title h6 mt-1"><i class="fas fa-fw fa-calendar-check me-2"></i><?= e($open['name']) ?></h2></div>
        <div class="card-body">
          <div class="progress mb-1" role="img" aria-label="<?= $total - count($left) ?> of <?= $total ?> looked at"><div class="progress-bar bg-success" style="width: <?= $pct ?>%"></div></div>
          <p class="small text-muted"><b class="text-body"><?= $total - count($left) ?> of <?= $total ?></b> looked at<?= $open['due_date'] ? ' · due ' . e(fmt_date($open['due_date'])) : '' ?><?= $open['lead_name'] ? ' · ' . e($open['lead_name']) . ' leads it' : '' ?> · started <?= e(fmt_date($open['started_at'])) ?><?= $open['started_name'] ? ' by ' . e($open['started_name']) : '' ?></p>
          <div class="d-flex flex-wrap gap-2">
            <?php if ($look): ?><a class="btn btn-primary btn-sm" href="<?= $base ?>?filter=look">Look at these first (<?= count($look) ?>)</a><?php endif; ?>
            <?php if ($left): ?><a class="btn btn-<?= $look ? 'default' : 'primary' ?> btn-sm" href="<?= $base ?>?filter=review">All still to confirm (<?= count($left) ?>)</a><?php else: ?><span class="text-success"><i class="fas fa-circle-check me-1"></i>Every control was looked at.</span><?php endif; ?>
          </div>
          <?php if ($canEdit): ?>
            <hr>
            <form method="post" action="<?= $base ?>/reviews" id="review-finish"><?= csrf_field() ?><input type="hidden" name="review_id" value="<?= (int) $open['id'] ?>">
              <h3 class="h6">Finish it</h3>
              <p class="small text-muted">Finishing keeps a copy of every answer, its proof list and the score as they are now. The copy can't be changed afterwards.</p>
              <?php if ($left): ?><div class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="anyway" value="1" id="rv-any" required><label class="form-check-label" for="rv-any">Finish although <?= count($left) === 1 ? 'one control wasn\'t' : count($left) . ' controls weren\'t' ?> looked at. The copy says which.</label></div><?php endif; ?>
              <label class="form-label small mb-1" for="rv-note">Summary <span class="text-muted">(optional, for your team)</span></label><textarea class="form-control form-control-sm mb-2" id="rv-note" name="note" rows="3" maxlength="5000"></textarea>
              <input type="hidden" name="next_review_was" value="<?= e((string) $fw['next_review']) ?>"><label class="form-label small mb-1" for="rv-next">Next review</label><input type="date" class="form-control form-control-sm w-auto mb-2" id="rv-next" name="next_review" value="<?= date('Y-m-d', strtotime('+1 year')) ?>" required>
              <button class="btn btn-<?= $left ? 'default' : 'primary' ?>" name="action" value="finish">Finish the review</button>
            </form>
            <form method="post" action="<?= $base ?>/reviews" class="mt-2"><?= csrf_field() ?><input type="hidden" name="review_id" value="<?= (int) $open['id'] ?>"><button class="btn btn-link btn-sm text-danger p-0" name="action" value="stop" data-confirm="Stop <?= e($open['name']) ?>? The answers stay as they are now, but which controls were looked at is forgotten.">Stop this review</button></form>
          <?php endif; ?>
        </div>
      </div>
    <?php elseif ($canEdit): $name = Reviews::suggest($cid, $fid, $fw['next_review']); ?>
      <form method="post" action="<?= $base ?>/reviews" class="card" id="review-start"><?= csrf_field() ?>
        <div class="card-header py-2"><h2 class="card-title h6 mt-1"><i class="fas fa-fw fa-calendar-plus me-2"></i>Start a review</h2></div>
        <div class="card-body">
          <p class="small text-muted">Your answers stay as they are. You go through the controls and confirm each one or change it, starting with those that need a look. <?= $fw['next_review'] ? 'This framework\'s review is due ' . e(fmt_date($fw['next_review'])) . '.' : '' ?></p>
          <div class="row g-2">
            <div class="col-sm-4"><label class="form-label small mb-1" for="rs-name">Name</label><input class="form-control form-control-sm" id="rs-name" name="name" maxlength="100" value="<?= e($name) ?>" required></div>
            <div class="col-sm-4"><label class="form-label small mb-1" for="rs-due">Finish by</label><input type="date" class="form-control form-control-sm" id="rs-due" name="due_date" value="<?= e(max(date('Y-m-d', strtotime('+30 days')), (string) $fw['next_review'])) ?>"></div>
            <div class="col-sm-4"><label class="form-label small mb-1" for="rs-lead">Who leads it</label><select class="form-select form-select-sm" id="rs-lead" name="lead_id"><option value="">Nobody yet</option><?php foreach ($people as $pid => $p): ?><option value="<?= (int) $pid ?>"<?= (int) $pid === \Align\Auth::id() ? ' selected' : '' ?>><?= e($p) ?></option><?php endforeach; ?></select></div>
          </div>
          <button class="btn btn-primary mt-3" name="action" value="start">Start the review</button>
        </div>
      </form>
    <?php else: ?><div class="card card-body text-muted">No review is under way.</div><?php endif; ?>
  </div>
  <div class="col-lg-5">
    <div class="card" id="reviews-done"><div class="card-header py-2"><h2 class="card-title h6 mt-1"><i class="fas fa-fw fa-clock-rotate-left me-2"></i>Finished reviews</h2></div>
      <?php if ($finished): ?><ul class="list-group list-group-flush"><?php foreach ($finished as $r): ?>
        <li class="list-group-item py-2 d-flex align-items-center gap-2"><div class="me-auto"><a class="fw-bold" href="/clients/<?= $cid ?>/compliance-reviews/<?= (int) $r['id'] ?>"><?= e($r['name']) ?></a><div class="small text-muted"><?= e(fmt_date($r['finished_at'])) ?><?= $r['finished_name'] ? ' · ' . e($r['finished_name']) : '' ?><?= $r['portal_shared'] ? ' · shown to the client' : '' ?></div></div><b><?= e((string) $r['score_label']) ?></b></li>
      <?php endforeach; ?></ul>
      <?php else: ?><div class="card-body small text-muted">None yet. The first one you finish is what next year's is compared with.</div><?php endif; ?></div>
  </div>
</div>
