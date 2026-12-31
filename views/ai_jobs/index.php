<?php
/** 2.59.0 AI work: what I (or everyone) started, newest first. @var array $jobs (Jobs::list); bool $all. Escaped. */
use Align\Ai\Jobs;

$tone = ['queued' => 'secondary', 'running' => 'info', 'done' => 'success', 'failed' => 'danger', 'cancelled' => 'secondary'];
?>
<?= \Align\View::fetch('partials/page_header', ['icon' => 'fa-wand-magic-sparkles', 'title' => 'Background work', 'desc' => 'What AI and Align are doing for you, and what was finished in the last 30 days.', 'primary' => '',
    'secondary' => ['<a class="btn btn-sm btn-default" href="/ai/jobs' . ($all ? '' : '?all=1') . '">' . ($all ? 'Only mine' : 'Everyone\'s') . '</a>']]) ?>
<div class="card"><div class="card-body p-0 table-responsive">
  <table class="table table-hover mb-0" id="ai-jobs">
    <thead class="text-dark"><tr><th>What</th><th>Client</th><th>State</th><th>Started</th></tr></thead>
    <tbody>
    <?php foreach ($jobs as $j): $id = (int) $j['id']; ?>
      <tr><td><a class="fw-bold" href="/ai/jobs/<?= $id ?><?= $j['status'] === 'done' ? '?open=1' : '' ?>"><?= e($j['title']) ?></a><div class="small text-muted"><?= e(Jobs::KINDS[$j['kind']][0] ?? '') ?></div></td>
        <td class="small"><?= e($j['client_name'] ?? '—') ?></td>
        <td class="small"><span class="badge text-bg-<?= $tone[$j['status']] ?>"><?= e(['queued' => 'Waiting', 'running' => 'Working', 'done' => 'Done', 'failed' => 'Failed', 'cancelled' => 'Stopped'][$j['status']]) ?></span>
          <div class="text-muted"><?= e(mb_strimwidth((string) ($j['progress'] ?? $j['message'] ?? ''), 0, 160, '…')) ?></div></td>
        <td class="small text-nowrap"><?= e(rel_time($j['created_at'])) ?><div class="text-muted"><?= e($j['user_name']) ?></div></td></tr>
    <?php endforeach; ?>
    <?php if (!$jobs): ?><tr><td colspan="4" class="empty-state">Nothing yet. What you start shows here.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
