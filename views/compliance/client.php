<?php
/**
 * A client's compliance summary. @var array $client, $assigned (frameworks with score and gaps), $available, $indicators;
 * (2.40.0) $tasks (Compliance\Tasks::forClient), $waitingAnswers (client answers to review), $docs (for marking a task done).
 * The add-framework form shows for techs only; so does 2.30.0's "Review documents with AI" (when AI is usable for it).
 */
use Align\Auth;
use Align\Compliance\Compliance;

require __DIR__ . '/../partials/client_header.php';
$cid = (int) $client['id'];
?>
<h1 class="h4 mb-3"><i class="fas fa-fw fa-clipboard-check text-secondary me-1"></i>Compliance</h1>
<?php if (Auth::can('tech') && \Align\Ai\Ai::usable('compliance')): /* 2.30.0 */ ?>
  <div class="d-flex justify-content-end mb-2"><a class="btn btn-sm btn-default" href="/clients/<?= $cid ?>/ai-reviews"><i class="fas fa-wand-magic-sparkles me-1"></i>Review documents with AI</a></div>
  <?php $aiPast = \Align\Ai\Compliance\Review::past($cid, 3); if ($aiPast): /* 2.59.0 */ ?><p class="small text-muted text-end mb-2" data-ai-past>AI reviews: <?php foreach ($aiPast as $i => $w): ?><?= $i ? ' · ' : '' ?><a href="/clients/<?= $cid ?>/ai-reviews/<?= (int) $w['id'] ?>"><?= e(fmt_date($w['done_at'])) ?></a><?php endforeach; ?></p><?php endif; ?>
<?php endif; ?>
<?php if (!empty($waitingAnswers)): /* 2.40.0 */ ?>
  <div class="alert alert-warning py-2"><i class="fas fa-inbox me-1"></i><?= (int) $waitingAnswers ?> <?= $waitingAnswers === 1 ? 'answer' : 'answers' ?> from the client <?= $waitingAnswers === 1 ? 'is' : 'are' ?> waiting for you: open the framework's guided setup, step 5.</div>
<?php endif; ?>
<div class="row">
  <div class="col-lg-8">
    <?php foreach ($assigned as $fw): $s = $fw['score']; ?>
      <div class="card card-dark">
        <div class="card-header py-2">
          <h3 class="card-title mt-2"><i class="fas fa-fw fa-clipboard-check me-2"></i><?= e($fw['name']) ?></h3>
          <div class="card-tools">
            <?php $su = \Align\Compliance\Setup::get($cid, (int) $fw['id']); /* 2.40.0 */ ?>
            <a href="/clients/<?= $cid ?>/compliance/<?= (int) $fw['id'] ?>/setup" class="btn btn-sm btn-default"><i class="fas fa-route me-1"></i><?= !$su ? 'Guided setup' : ($su['finished_at'] ? 'Setup' : 'Continue setup (' . (int) $su['step'] . '/' . count(\Align\Compliance\Setup::STEPS) . ')') ?></a>
            <a href="/clients/<?= $cid ?>/compliance/<?= (int) $fw['id'] ?>" class="btn btn-sm btn-primary"><i class="fas fa-list-check me-1"></i>Open checklist</a>
          </div>
        </div>
        <div class="card-body">
          <div class="d-flex align-items-center mb-2">
            <div class="score-ring me-3 text-<?= $s['tone'] ?>"><b<?= $s['counts'] ? '' : ' class="small"' ?>><?= $s['counts'] ? $s['score'] . '%' : '–' ?></b></div>
            <div class="flex-grow-1">
              <div class="progress mb-1">
                <?php foreach (['met' => 'success', 'partial' => 'warning', 'not_met' => 'danger', 'na' => 'light', 'not_assessed' => 'secondary'] as $k => $bg): if (!$s[$k]) continue; ?>
                  <div class="progress-bar bg-<?= $bg ?>" style="width: <?= round($s[$k] / max(1, $s['total']) * 100, 2) ?>%" title="<?= e(Compliance::STATUSES[$k][0]) ?>: <?= $s[$k] ?>"></div>
                <?php endforeach; ?>
              </div>
              <div class="small text-muted">
                <span class="text-success"><?= $s['met'] ?> met</span> · <span class="text-warning"><?= $s['partial'] ?> partial</span> · <span class="text-danger"><?= $s['not_met'] ?> not met</span> · <?= $s['na'] ?> N/A · <?= $s['not_assessed'] ?> not assessed
                <span class="float-end">
                  <a class="text-reset" href="/clients/<?= $cid ?>/compliance/<?= (int) $fw['id'] ?>/reviews"><?= $fw['last_reviewed'] ? 'Reviewed ' . e(fmt_date($fw['last_reviewed'])) : 'Never reviewed' ?></a>
                  <?php if ($fw['next_review']): ?> · next <?= $fw['next_review'] < date('Y-m-d') ? '<span class="badge text-bg-warning">' . e(fmt_date($fw['next_review'])) . '</span>' : e(fmt_date($fw['next_review'])) ?><?php endif; ?>
                </span>
              </div>
            </div>
          </div>
          <?php $rv = $fw['review']; $soon = !$rv && $fw['next_review'] && $fw['next_review'] <= date('Y-m-d', strtotime('+' . \Align\Compliance\Reviews::SOON_DAYS . ' days')); if ($rv || $soon || $fw['drift']): /* 2.60.0 */ $u = "/clients/$cid/compliance/" . (int) $fw['id']; ?>
            <div class="d-flex flex-wrap gap-2 small" data-fw-review="<?= (int) $fw['id'] ?>">
              <?php if ($rv): ?><a class="badge text-bg-info text-decoration-none" href="<?= $u ?>/reviews"><?= e($rv['name']) ?>: <?= (int) $rv['done'] ?> of <?= (int) $rv['total'] ?></a><?php elseif ($soon): ?><a class="badge text-bg-warning text-decoration-none" href="<?= $u ?>/reviews">Start the <?= e(\Align\Compliance\Reviews::suggest($cid, (int) $fw['id'], $fw['next_review'])) ?></a><?php endif; ?>
              <?php if ($fw['drift']['slipped'] ?? 0): ?><a class="badge text-bg-danger text-decoration-none" href="<?= $u ?>?filter=slipped"><?= (int) $fw['drift']['slipped'] ?> may have slipped</a><?php endif; ?>
              <?php if ($fw['drift']['old'] ?? 0): ?><a class="badge text-bg-secondary text-decoration-none" href="<?= $u ?>?filter=oldproof"><?= (int) $fw['drift']['old'] ?> with old proof</a><?php endif; ?></div>
          <?php endif; ?>
          <?php if ($fw['gaps']): ?>
            <h6 class="text-uppercase text-muted small mt-3">Open gaps</h6>
            <ul class="list-unstyled mb-0 small">
              <?php foreach ($fw['gaps'] as $g): $st = Compliance::STATUSES[$g['status']]; ?>
                <li class="mb-1"><i class="fas fa-fw <?= $st[2] ?> text-<?= $st[1] ?> me-1"></i><a class="text-body" href="/clients/<?= $cid ?>/compliance/<?= (int) $fw['id'] ?>?open=<?= (int) $g['id'] ?>#c<?= (int) $g['id'] ?>"><span class="text-muted"><?= e($g['ref']) ?></span> <?= e($g['title']) ?></a>
                  <?php if ($g['owner'] || $g['due_date']): ?><span class="text-muted">— <?= e($g['owner'] ?? '') ?><?= $g['due_date'] ? ' by ' . e(fmt_date($g['due_date'])) : '' ?></span><?php endif; ?></li>
              <?php endforeach; ?>
            </ul>
          <?php elseif ($s['assessed'] < 100): ?>
            <p class="small text-muted mb-0">No gaps recorded yet. <?= (int) $s['not_assessed'] ?> <?= (int) $s['not_assessed'] === 1 ? 'control still needs' : 'controls still need' ?> an answer.</p>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>

    <?php if (!$assigned): ?>
      <div class="callout callout-info">
        <h5>No frameworks yet</h5>
        <p class="mb-0">Add one below to start tracking. Most clients start with the <b>MSP Security Baseline</b>; add <b>HIPAA</b> for healthcare, dental and vet practices, and <b>Cyber Insurance Readiness</b> before a policy renewal.</p>
      </div>
    <?php endif; ?>

    <?php $gone = array_filter($pastReviews ?? [], fn($r) => !in_array((int) $r['framework_id'], array_map(intval(...), array_column($assigned, 'id')), true)); if ($gone): /* 2.60.0 */ ?>
      <div class="card card-body py-2 small" id="reviews-gone"><b>Finished reviews of frameworks this client no longer has</b><?php foreach ($gone as $r): ?><div><a href="/clients/<?= $cid ?>/compliance-reviews/<?= (int) $r['id'] ?>"><?= e($r['framework'] . ': ' . $r['name']) ?></a> <span class="text-muted"><?= e((string) $r['score_label']) ?>, <?= e(fmt_date($r['finished_at'])) ?></span></div><?php endforeach; ?></div>
    <?php endif; ?>
    <?php if (Auth::can('tech') && $available): ?>
      <form method="post" action="/clients/<?= $cid ?>/compliance" class="d-flex flex-wrap align-items-center fit-select">
        <?= csrf_field() ?>
        <select name="framework_id" class="form-select form-select-sm me-2 my-1" aria-label="Framework to add">
          <?php foreach ($available as $f): ?><option value="<?= (int) $f['id'] ?>"><?= e($f['name']) ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-sm btn-primary"><i class="fas fa-plus me-1"></i>Add framework</button>
      </form>
    <?php endif; ?>
  </div>

  <div class="col-lg-4">
    <?= \Align\View::fetch('compliance/_tasks', ['client' => $client, 'tasks' => $tasks ?? [], 'docs' => $docs ?? []]) /* 2.40.0 */ ?>
    <div class="card card-dark">
      <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-robot me-2"></i>From device data</h3></div>
      <ul class="list-group list-group-flush">
        <?php foreach ($indicators as $ind): ?>
          <li class="list-group-item py-2">
            <i class="fas fa-fw <?= $ind['unknown'] ? 'fa-circle-question text-secondary' : ($ind['ok'] ? 'fa-circle-check text-success' : 'fa-circle-xmark text-danger') ?> me-1"></i>
            <b><?= e($ind['label']) ?></b><div class="small text-muted ms-4"><?= e($ind['text']) ?></div>
          </li>
        <?php endforeach; ?>
      </ul>
      <div class="card-footer small text-muted">Shown next to matching controls in each checklist as a suggestion. You still set the answer.</div>
    </div>
    <?php if (Auth::can('tech')): // 2.18.0 ?>
      <div class="card card-dark" id="evidence-check">
        <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-scale-balanced me-2"></i>Evidence check</h3></div>
        <div class="card-body small">
          <p class="mb-2">Check Align's automatic security results (Huntress, Microsoft 365, Google Workspace, email, training) against this client's own systems: you answer each one without seeing Align's result, then see where you agree.</p>
          <a class="btn btn-sm btn-default" href="/clients/<?= $cid ?>/evidence"><i class="fas fa-pen me-1"></i>Answer the checks</a>
          <a class="btn btn-sm btn-default" href="/clients/<?= $cid ?>/evidence?results=1">Results</a>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>
