<?php
/** 2.59.0 One piece of AI work: how far it is, its result, or why it failed (app.js follows it). @var array $job (Jobs::get); bool $alive. Escaped. */
use Align\Ai\Jobs;

$id = (int) $job['id'];
$busy = in_array($job['status'], ['queued', 'running'], true);
?>
<div class="small mb-1"><a href="/ai/jobs">Background work</a> /</div>
<h1 class="h4 mb-1"><i class="fas <?= $job['kind'] === 'package' ? 'fa-box-archive' : 'fa-wand-magic-sparkles' ?> text-secondary me-2"></i><?= e($job['title']) ?></h1>
<p class="small text-muted mb-3"><?= e(Jobs::KINDS[$job['kind']][0] ?? '') ?><?= $job['client_name'] ? ' · ' . e($job['client_name']) : '' ?> · started by <?= e($job['user_name'] ?: '—') ?> <?= e(rel_time($job['created_at'])) ?></p>
<div class="card" style="max-width: 720px"<?= $busy ? ' data-ai-job="' . $id . '"' : '' ?>>
  <div class="card-body">
    <?php if ($busy): ?>
      <div class="d-flex align-items-center gap-2 mb-2"><span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span><b data-ai-job-text role="status"><?= e(Jobs::text($job)) ?></b></div>
      <?php if ($job['message'] && $job['status'] === 'queued'): ?><p class="small text-muted"><?= e($job['message']) ?></p><?php endif; ?>
      <p class="mb-3">You can leave this page. The <i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i> button at the top shows when it's done, and what needs a look goes on <a href="/todo">To do</a>.</p>
      <?php if (!$alive && $job['status'] === 'queued'): ?><div class="alert alert-warning small py-2" data-ai-no-worker>Nothing runs work in the background on this server right now, so this waits. An admin can check the msp-align-ai timer.
        <form method="post" action="/ai/jobs/<?= $id ?>" class="mt-1" data-ai-upload><?= csrf_field() ?><input type="hidden" name="action" value="now"><button class="btn btn-sm btn-primary" data-ai-submit>Do it now in this page</button><span class="d-none ms-2" data-ai-wait>Working… keep this page open.</span></form></div><?php endif; ?>
      <form method="post" action="/ai/jobs/<?= $id ?>"><?= csrf_field() ?><button class="btn btn-sm btn-default" name="action" value="stop"><i class="fas fa-stop me-1"></i>Stop</button></form>
    <?php elseif ($job['status'] === 'done'): ?>
      <p><i class="fas fa-circle-check text-success me-1"></i><?= e((string) $job['message']) ?></p>
      <a class="btn btn-primary" href="/ai/jobs/<?= $id ?>?open=1">Open it</a>
    <?php else: ?>
      <p class="mb-3" data-ai-job-failed><i class="fas <?= $job['status'] === 'failed' ? 'fa-circle-exclamation text-danger' : 'fa-circle-stop text-muted' ?> me-1"></i><?= e((string) $job['message']) ?></p>
      <form method="post" action="/ai/jobs/<?= $id ?>" class="d-inline"><?= csrf_field() ?><button class="btn btn-primary" name="action" value="retry"><i class="fas fa-rotate-right me-1"></i>Try again</button></form>
      <?php if ($job['back_url']): ?><a class="btn btn-default ms-1" href="<?= e($job['back_url']) ?>">Back</a><?php endif; ?>
      <?php if (in_array($job['kind'], ['review', 'document'], true)): ?><p class="small text-muted mt-2 mb-0">What you chose and uploaded is kept for 14 days, so trying again goes on from where it stopped.</p><?php endif; ?>
    <?php endif; ?>
  </div>
</div>
