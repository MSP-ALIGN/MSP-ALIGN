<?php
/**
 * A client's checklist for one framework. 2.57.0: one short row per control that saves itself (compliance/_row; details in
 * compliance/_detail, loaded when opened), with search, filters and changes to several at once (public/assets/checklist.js).
 * @var array $client, $fw, $link, $controls (Checklist::rows), $score, $summary, $conflicts, $docs, $history, $quarters, $related; ?array $project, $review (the open review, 2.60.0);
 *   string $filter (one of Checklist::FILTERS or 'project'); int $open (a control opened by the address); bool $canEdit
 * Control texts and answers are escaped (data-* values too); buttons are disabled for viewers, and the controllers check the role
 * again on every save. Without JavaScript the filters are links and an opened control has a Save button.
 */
use Align\Compliance\Checklist;

require __DIR__ . '/../partials/client_header.php';
$cid = (int) $client['id'];
$fid = (int) $fw['id'];
$sections = [];
foreach ($controls as $c) {
    $sections[$c['section'] ?: 'General'][] = $c;
}
$count = fn(string $f) => count(array_filter($controls, fn($c) => in_array($f, $c['is'], true)));
$shown = fn(array $c) => match ($filter) {
    '' => true,
    'project' => in_array((int) $project['id'], array_map(intval(...), array_column($c['projects'], 'id')), true),
    default => in_array($filter, $c['is'], true),
};
$fill = count(array_filter($controls, fn($c) => $c['status'] === 'not_assessed' && ($c['xw']['suggest'] ?? null) !== null));
$su = \Align\Compliance\Setup::get($cid, $fid); /* 2.40.0 */
$req = array_filter($related ?? [], fn($r) => !empty($r['required']));
$in = count(array_filter($req, fn($r) => $r['state'] === 'active'));
?>
<div class="d-flex flex-wrap align-items-center mb-2 gap-2">
  <div class="me-auto">
    <div class="small"><a href="/clients/<?= $cid ?>/compliance">Compliance</a> /</div>
    <h1 class="h4 mb-0"><?= e($fw['name']) ?> <span class="badge text-bg-<?= $score['tone'] ?> align-middle" data-ck-score><?= e($score['label']) ?></span></h1>
  </div>
  <a class="btn btn-sm <?= $su && $su['finished_at'] ? 'btn-default' : 'btn-outline-primary' ?>" href="/clients/<?= $cid ?>/compliance/<?= $fid ?>/setup"><i class="fas fa-route me-1"></i><?= !$su ? 'Guided setup' : ($su['finished_at'] ? 'Setup' : 'Continue setup') ?></a>
  <div class="btn-group btn-group-sm">
    <a class="btn btn-default" href="/clients/<?= $cid ?>/compliance/<?= $fid ?>/reviews"><i class="fas fa-calendar-check me-1"></i>Reviews</a>
    <?php if ($canEdit): ?><a class="btn btn-default" href="/clients/<?= $cid ?>/compliance/<?= $fid ?>/package"><i class="fas fa-box-archive me-1"></i>Audit package</a><?php endif; ?>
    <a class="btn btn-default" href="/clients/<?= $cid ?>/compliance/<?= $fid ?>/export"><i class="fas fa-file-csv me-1"></i>CSV</a>
    <a class="btn btn-default" href="/clients/<?= $cid ?>/report/compliance/<?= $fid ?>" target="_blank" rel="noopener"><i class="fas fa-print me-1"></i>Print report</a>
  </div>
</div>
<?php if ($review): $rvLeft = $count('review'); $rvLook = $count('look'); /* 2.60.0 checklist.js keeps the numbers */ ?>
  <div class="callout callout-info py-2 d-flex flex-wrap align-items-center gap-2 small" id="ck-review" data-total="<?= count($controls) ?>"><div class="me-auto"><b><?= e($review['name']) ?></b>: <span data-ck-rvdone><?= count($controls) - $rvLeft ?></span> of <?= count($controls) ?> looked at<?= $review['due_date'] ? ', due ' . e(fmt_date($review['due_date'])) : '' ?>. <?php if ($canEdit): ?>Press <b>Still correct</b> on each control, or give it a new status.<?php endif; ?></div>
    <a class="btn btn-xs btn-<?= $rvLeft ? 'default' : 'primary' ?>" href="/clients/<?= $cid ?>/compliance/<?= $fid ?>/reviews" data-ck-rvfinish><?= $rvLeft ? 'About this review' : 'Finish the review' ?></a></div>
<?php endif; ?>
<?php if ($fw['description']): ?><details class="small mb-2"><summary class="text-muted">About this framework</summary><p class="text-muted mb-0 mt-1"><?= e($fw['description']) ?></p></details><?php endif; ?>
<?php if ($conflicts): /* 2.56.0 answers a save without JavaScript held back */ ?>
  <div class="card border-warning" id="checklist-conflicts">
    <div class="card-header py-2"><h2 class="card-title h6 mt-1"><i class="fas fa-code-branch text-warning me-2"></i>Not saved: somebody else changed these first</h2></div>
    <div class="card-body py-2">
      <?php foreach ($conflicts as ['control' => $c, 'mine' => $mine]): $k = (int) $c['id']; ?>
        <form method="post" action="/clients/<?= $cid ?>/compliance/<?= $fid ?>" class="border-bottom py-2" data-conflict="<?= $k ?>">
          <?= csrf_field() ?><input type="hidden" name="c[<?= $k ?>][seen]" value="<?= e($c['seen']) ?>">
          <div class="mb-1"><b><?= e($c['ref']) ?></b> <?= e($c['title']) ?></div>
          <?= \Align\View::fetch('compliance/_conflict', ['c' => $c, 'mine' => $mine, 'docs' => $docs]) ?>
          <?php foreach ($mine as $f => $v): ?><input type="hidden" name="c[<?= $k ?>][<?= e($f) ?>]" value="<?= e((string) $v) ?>"><?php endforeach; ?>
          <button class="btn btn-xs btn-warning mt-2">Use mine</button> <span class="small text-muted ms-1">or leave it: the other answer is already saved.</span>
        </form>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>
<?php if ($project): $left = count(array_filter($controls, fn($c) => $shown($c) && in_array('open', $c['is'], true))); ?>
  <div class="callout callout-info py-2 d-flex flex-wrap align-items-center gap-2 small" id="ck-project"><div class="me-auto"><b><?= e($project['title']) ?></b><?= $project['status'] === 'done' ? ' is done. Check each control below and set its new answer.' : ': the controls it fixes.' ?></div>
    <?php if ($canEdit && $project['status'] === 'done' && $left): ?><form method="post" action="/clients/<?= $cid ?>/compliance/<?= $fid ?>/projects/<?= (int) $project['id'] ?>/settle"><?= csrf_field() ?><button class="btn btn-xs btn-default">They stay as they are</button></form><?php endif; ?></div>
<?php elseif ($filter === 'slipped' && $count('slipped')): /* 2.60.0 */ ?>
  <div class="callout callout-warning py-2 small">These are <b>Met</b>, but an automatic check has said otherwise two nights in a row. Open each one: fix it and set its new status, or press <b>Still correct</b>.</div>
<?php elseif ($filter === 'oldproof' && $count('oldproof')): ?>
  <div class="callout callout-info py-2 small">The newest proof of these is over a year old, or older than the framework asks for. Add newer proof, or press <b>Still current</b> in the control.</div>
<?php elseif ($filter === 'recheck' && $count('recheck')): ?>
  <div class="callout callout-warning py-2 small">These were marked <b>Met</b> before 2.56.0 by an automatic check or an AI review that may not show it. Open each one and press <b>Still correct</b>, or pick another status.</div>
<?php endif; ?>
<?php if ($related): ?>
  <?php if ($canEdit && \Align\Ai\Ai::usable('compliance')): /* 2.59.0 */ ?><a class="btn btn-sm btn-default float-end" href="/clients/<?= $cid ?>/ai-reviews?framework=<?= $fid ?>"><i class="fas fa-wand-magic-sparkles me-1"></i>Review documents with AI</a><?php endif; ?>
  <details class="ck-docs mb-2"<?= $filter === '' && !$open && $req && $in === 0 && $score['assessed'] === 0 ? ' open' : '' ?>><summary><i class="fas fa-file-lines text-muted me-1"></i><b>Documents</b> <span class="text-muted"><?= $req ? $in . ' of ' . count($req) . ' ' . \Align\Docs\Related::word((string) $fw['slug']) . ' in place' : 'optional ones that can be proof' ?></span></summary>
    <?php /* 2.38.1 the documents this framework needs, with where the client stands on each; (2.38.2) required, then supporting */ ?>
    <?= \Align\View::fetch('documents/_related', ['client' => $client, 'rows' => $related, 'heading' => 'Documents for ' . $fw['name'],
        'word' => \Align\Docs\Related::word((string) $fw['slug']), 'note' => \Align\Docs\Related::FRAMEWORK_NOTE[(string) $fw['slug']] ?? null,
        'intro' => (\Align\Docs\Related::word((string) $fw['slug']) === 'expected' ? 'The written documents usually expected for this framework' : 'The written documents this framework calls for that Align has templates for') . ', with where it asks for each. Supporting documents are optional: policies that cover some of its controls and can be linked as evidence below.',
        'none' => 'This framework checks settings and practices rather than asking for written documents. These optional policies cover some of its controls and can be linked as evidence below.',
        'canEdit' => $canEdit]) ?>
  </details>
<?php endif; ?>

<div class="ck" id="checklist" data-base="/clients/<?= $cid ?>/compliance/<?= $fid ?>/controls" data-csrf="<?= e(csrf_token()) ?>" data-filter="<?= e($filter) ?>" data-project="<?= (int) ($project['id'] ?? 0) ?>" data-open="<?= $open ?>"<?= $canEdit ? ' data-edit' : '' ?>>
  <div class="ck-bar" data-ck-bar>
    <input type="search" class="form-control form-control-sm ck-search" data-ck-search placeholder="Search controls (press /)" aria-label="Search controls" data-ck-js>
    <select class="form-select form-select-sm ck-section" data-ck-section aria-label="Section" data-ck-js><option value="">All sections</option><?php foreach (array_keys($sections) as $i => $s): ?><option value="<?= $i ?>"><?= e($s) ?></option><?php endforeach; ?></select>
    <div class="ck-filters" role="group" aria-label="Show">
      <?php foreach (Checklist::FILTERS as $f => $l): $n = $f === '' ? count($controls) : $count($f); if (in_array($f, Checklist::RARE, true) && !$n && $filter !== $f && !($review && in_array($f, ['look', 'review'], true))) continue; if (!$review && in_array($f, ['look', 'review'], true)) continue; ?><a class="btn btn-sm <?= $filter === $f ? 'btn-primary' : 'btn-default' ?>" href="?filter=<?= $f ?>" data-ck-filter="<?= $f ?>"<?= $filter === $f ? ' aria-current="true"' : '' ?>><?= $l ?> <span class="ck-n"><?= $n ?></span></a><?php endforeach; ?>
    </div>
    <?php if ($canEdit && $fill): ?><button type="button" class="btn btn-sm btn-info" id="xw-fill-all" data-count="<?= $fill ?>" data-ck-js title="Controls that ask for the same thing in the client's other frameworks"><i class="fas fa-link me-1"></i>Fill <?= $fill ?> from matching answers</button><?php endif; ?>
    <?php if ($canEdit): ?>
      <div class="ck-bulk d-none" data-ck-bulk><b><span data-ck-ticked>0</span> ticked</b>
        <select class="form-select form-select-sm w-auto" data-ck-bstatus aria-label="Set status"><option value="">Status…</option><?php foreach (\Align\Compliance\Compliance::STATUSES as $sk => [$l]): ?><option value="<?= $sk ?>"><?= e($l) ?></option><?php endforeach; ?></select>
        <input class="form-control form-control-sm ck-bowner" placeholder="Owner" aria-label="Set owner" maxlength="190" data-ck-bowner>
        <input type="date" class="form-control form-control-sm w-auto" aria-label="Set due date" data-ck-bdue>
        <button type="button" class="btn btn-sm btn-primary" data-ck-bapply>Change</button>
        <?php if ($review): /* 2.60.0 */ ?><button type="button" class="btn btn-sm btn-success" data-ck-bok><i class="fas fa-check me-1"></i>Still correct</button><?php endif; ?>
        <button type="button" class="btn btn-sm btn-default" data-ck-bproject><i class="fas fa-road me-1"></i>One roadmap project</button>
        <button type="button" class="btn btn-sm btn-link" data-ck-bnone>Untick all</button></div>
    <?php endif; ?>
    <div class="ck-msg d-none" role="status" data-ck-msg></div><div class="visually-hidden" role="status" data-ck-live></div>
  </div>
  <?php $i = 0; foreach ($sections as $name => $list): $vis = array_filter($list, $shown); ?>
    <section class="card ck-sec" data-ck-sec="<?= $i++ ?>" data-name="<?= e($name) ?>"<?= $vis ? '' : ' hidden' ?>>
      <div class="card-header py-2 d-flex align-items-center"><?php if ($canEdit): ?><input type="checkbox" class="form-check-input ck-tick mt-0" data-ck-tickall data-ck-js aria-label="Tick all shown in <?= e($name) ?>"><?php endif; ?><h2 class="card-title h6 mb-0"><?= e($name) ?></h2><span class="ms-auto small text-body-secondary" data-ck-met><?= e($summary['sections'][$name] ?? '') ?></span></div>
      <?php foreach ($list as $c): $on = $open === (int) $c['id']; ?>
        <div class="ck-item<?= $on ? ' open' : '' ?>"<?= $shown($c) || $on ? '' : ' hidden' ?>>
          <?= \Align\View::fetch('compliance/_row', ['c' => $c, 'client' => $client, 'fw' => $fw, 'canEdit' => $canEdit, 'on' => $on]) ?>
          <?php if ($on): ?><form method="post" action="/clients/<?= $cid ?>/compliance/<?= $fid ?>" class="ck-body" data-ck-body><?= csrf_field() ?><input type="hidden" name="open" value="<?= $open ?>"><input type="hidden" name="c[<?= $open ?>][seen]" value="<?= e($c['seen']) ?>">
            <?= \Align\View::fetch('compliance/_detail', ['c' => $c, 'client' => $client, 'fw' => $fw, 'canEdit' => $canEdit, 'docs' => $docs, 'history' => $history, 'quarters' => $quarters]) ?>
            <?php if ($canEdit): ?><noscript><div class="d-flex gap-2 mt-2"><select name="c[<?= $open ?>][status]" class="form-select form-select-sm w-auto" aria-label="Status"><?php foreach (\Align\Compliance\Compliance::STATUSES as $sk => [$l]): ?><option value="<?= $sk ?>"<?= $c['status'] === $sk ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-primary">Save</button><?php if ($c['status'] !== 'not_assessed' && ($review || $c['slip'])): /* 2.60.0 */ ?><button class="btn btn-sm btn-default" name="c[<?= $open ?>][ok]" value="1">Still correct</button><?php endif; ?></div></noscript><?php endif; ?></form><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endforeach; ?>
  <p class="empty-state<?= array_filter($controls, $shown) ? ' d-none' : '' ?>" data-ck-none>Nothing here matches. <a href="?" data-ck-clear>Show all controls</a></p>
  <?php if ($canEdit): ?><p class="small text-muted" data-ck-js>Changes save as you go. Keys: arrows move, 1 to 5 set the status, Enter opens a control, / searches.</p><?php endif; ?>
</div>

<?php if ($canEdit): ?>
  <form method="post" action="/clients/<?= $cid ?>/compliance/<?= $fid ?>" class="card card-body py-2 mt-3" id="checklist-review"><?= csrf_field() ?>
    <div class="d-flex flex-wrap align-items-center gap-2 small"><b>Review</b> <span class="text-muted me-auto"><?= $link['last_reviewed'] ? 'Last reviewed ' . e(fmt_date($link['last_reviewed'])) : 'Never reviewed' ?></span>
      <label for="ck-next">Next review</label><input type="hidden" name="next_review_was" value="<?= e($link['next_review']) ?>"><input type="date" id="ck-next" name="next_review" class="form-control form-control-sm w-auto" value="<?= e($link['next_review']) ?>">
      <button class="btn btn-sm btn-default">Save date</button> <a class="btn btn-sm btn-primary" href="/clients/<?= $cid ?>/compliance/<?= $fid ?>/reviews"><?= $review ? 'Go to ' . e($review['name']) : 'Start the ' . e(\Align\Compliance\Reviews::suggest($cid, $fid, $link['next_review'])) ?></a></div>
  </form>
  <form method="post" action="/clients/<?= $cid ?>/compliance/<?= $fid ?>/remove" class="text-end mt-2">
    <?= csrf_field() ?><button class="btn btn-xs btn-outline-danger" data-confirm="Remove <?= e($fw['name']) ?> from this client? Answers are kept if you add it back.">Remove framework from client</button>
  </form>
<?php endif; ?>
