<?php
/**
 * A meeting's page, guided (2.53.0): Prepare, Run and Wrap up as tabs, opening on the one the clock says; a summary once it's
 * completed or cancelled. @var array $m (meeting with client_name, owner_name); ?array $client; array $clients, $users,
 * $series; ?array $prep; ?array $ai (2.31.0: usable, agenda (AI's suggestion, not saved), waiting reviews; null for
 * viewers and internal meetings); string $stage (shown), $now (by the clock); bool $withClient; array $waiting, $decided
 * (Meetings\Decisions), $items, $before (Workflow\ActionItems), $staff (id => name); ?string $suggested (an agenda, not
 * saved), $nextDate, $typed (notes that couldn't be saved over someone else's); ?array $next (the next one booked).
 * Everything from the meeting is staff-typed or synced text and is escaped, and so is AI's suggested agenda; forms show
 * for techs and admins only (the controllers check the role again).
 */
use Align\Auth;
use Align\Meetings\Guide;
use Align\Meetings\Meetings;

if ($client) {
    require __DIR__ . '/../partials/client_header.php';
}
$canEdit = Auth::can('tech');
$id = (int) $m['id'];
$cid = (int) $m['client_id'];
$open = $m['status'] === 'scheduled';
$badge = ['scheduled' => 'primary', 'completed' => 'success', 'cancelled' => 'secondary'];
$url = fn(string $st): string => "/meetings/$id?stage=$st";
$canInvite = \Align\Mail\Invites::enabled();
// The parts used at more than one stage
$notes = fn(bool $tall = false): string => \Align\View::fetch('meetings/_notes', ['m' => $m, 'stage' => $stage, 'canEdit' => $canEdit, 'typed' => $typed, 'tall' => $tall]);
$decisions = fn(bool $decide): string => \Align\View::fetch('meetings/_decisions', ['m' => $m, 'stage' => $stage, 'canEdit' => $canEdit && $open, 'decide' => $decide, 'waiting' => $waiting, 'decided' => $decided]);
$actions = fn(bool $add): string => \Align\View::fetch('meetings/_items', ['m' => $m, 'list' => $items, 'staff' => $staff, 'canEdit' => $canEdit, 'add' => $add, 'back' => $open ? $url($stage) : "/meetings/$id",
    'title' => 'Action items', 'empty' => 'None written down.']);
?>
<div class="d-flex flex-wrap align-items-center mb-2">
  <div class="me-auto">
    <h1 class="h4 mb-1"><?= e($m['title']) ?></h1>
    <span class="badge text-bg-<?= e(Meetings::typeColor($m['type'])) ?>"><?= e(Meetings::typeLabel($m['type'])) ?></span>
    <span class="badge text-bg-<?= $badge[$m['status']] ?>"><?= e(ucfirst($m['status'])) ?></span>
    <?php if ($m['series_id']): ?><span class="badge text-bg-light border"><i class="fas fa-repeat me-1"></i>Series</span><?php endif; ?>
  </div>
  <div class="btn-group btn-group-sm mt-2 mt-md-0">
    <a class="btn btn-default" href="/meetings/<?= $id ?>/ics"><i class="fas fa-calendar-plus me-1"></i>Download invite</a>
    <?php if ($canEdit): ?>
      <button class="btn btn-default" data-bs-toggle="modal" data-bs-target="#modal-meeting-edit"><i class="fas fa-pen me-1"></i>Edit</button>
      <?php if ($open): ?>
        <form method="post" action="/meetings/<?= $id ?>" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="btn btn-outline-secondary btn-sm rounded-0" data-confirm="<?= e('Cancel this meeting?' . (!empty($m['invites_sent_at']) ? ' The attendees are sent a cancellation.' : '')) ?>" data-confirm-ok="Cancel meeting">Cancel meeting</button></form>
      <?php else: ?>
        <form method="post" action="/meetings/<?= $id ?>" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="reopen"><button class="btn btn-outline-primary btn-sm rounded-0">Reopen</button></form>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<ul class="list-inline small mb-3 meeting-facts">
  <li class="list-inline-item"><i class="far fa-fw fa-clock me-1 text-muted"></i><?= e(fmt_datetime($m['starts_at'])) ?> – <?= e(fmt_time($m['ends_at'])) ?></li>
  <li class="list-inline-item"><i class="fas fa-fw fa-building me-1 text-muted"></i><?= $cid ? '<a href="/clients/' . $cid . '">' . e($m['client_name']) . '</a>' : 'Internal' ?></li>
  <?php if ($m['location']): ?><li class="list-inline-item"><i class="fas fa-fw fa-location-dot me-1 text-muted"></i><?= e($m['location']) ?></li><?php endif; ?>
  <?php // The join link can also come from the calendar provider (Invites stores its online-meeting URL): link it only when it is http(s) (2.2.1)
  if ($m['video_url']): ?><li class="list-inline-item"><i class="fas fa-fw fa-video me-1 text-muted"></i><?= preg_match('#^https?://#i', (string) $m['video_url']) ? '<a href="' . e($m['video_url']) . '" target="_blank" rel="noopener">Join link</a>' : e($m['video_url']) ?></li><?php endif; ?>
  <li class="list-inline-item"><i class="fas fa-fw fa-user-tie me-1 text-muted"></i><?= e($m['owner_name'] ?? '—') ?></li>
  <?php if ($m['attendees']): ?><li class="list-inline-item"><i class="fas fa-fw fa-users me-1 text-muted"></i><?= e($m['attendees']) ?></li><?php endif; ?>
</ul>

<?php if ($open): $n = 0; ?>
  <ul class="nav nav-pills meeting-stages mb-3" aria-label="Stages of the meeting">
    <?php foreach (Guide::STAGES as $k => [$label, $icon]): $n++; ?>
      <li class="nav-item"><a class="nav-link<?= $k === $stage ? ' active' : '' ?>" href="<?= e($url($k)) ?>" data-stage="<?= $k ?>"<?= $k === $stage ? ' aria-current="page"' : '' ?>><i class="fas fa-fw <?= $icon ?> me-1"></i><?= $n ?> <?= $label ?><?php if ($k === $now && $k !== $stage): ?> <span class="badge text-bg-info ms-1">Now</span><?php endif; ?></a></li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>

<?php foreach ($stage === 'wrap' || $stage === 'summary' ? $ai['waiting'] ?? [] : [] as $w): // 2.31.0 reviews not applied yet ?>
  <div class="alert alert-info py-1 small"><i class="fas fa-wand-magic-sparkles me-1"></i><a href="/meetings/<?= $id ?>/ai-actions/<?= (int) $w['id'] ?>">Actions from these notes</a> are waiting for review (<?= e($w['created_name'] ?: '—') ?>, <?= e(rel_time($w['created_at'])) ?>).</div>
<?php endforeach; ?>

<?php
/** The client's reports as buttons; returns escaped HTML. */
$reports = function () use ($cid, $prep): string {
    ob_start(); ?>
          <div class="d-flex flex-wrap">
            <a class="btn btn-xs btn-primary me-1 mb-1" href="/clients/<?= $cid ?>/report/qbr" target="_blank"><i class="fas fa-book-open me-1"></i>Business review pack</a>
            <a class="btn btn-xs btn-default me-1 mb-1" href="/clients/<?= $cid ?>/report/assets" target="_blank"><i class="fas fa-desktop me-1"></i>Assets &amp; lifecycle</a>
            <a class="btn btn-xs btn-default me-1 mb-1" href="/clients/<?= $cid ?>/report/roadmap" target="_blank"><i class="fas fa-road me-1"></i>Roadmap</a>
            <a class="btn btn-xs btn-default me-1 mb-1" href="/clients/<?= $cid ?>/report/budget" target="_blank"><i class="fas fa-coins me-1"></i>Budget</a>
            <?php if (!empty($prep['sla'])): ?><a class="btn btn-xs btn-default me-1 mb-1" href="/clients/<?= $cid ?>/report/sla" target="_blank"><i class="fas fa-stopwatch me-1"></i>Service levels</a><?php endif; ?>
            <?php /* (2.36.0) the rest of QBR prep, otherwise only reachable from Reports */ ?>
            <a class="btn btn-xs btn-default me-1 mb-1" href="/clients/<?= $cid ?>/changes" target="_blank"><i class="fas fa-timeline me-1"></i>Since last QBR</a>
            <?php if (Auth::can('tech')): ?><a class="btn btn-xs btn-default me-1 mb-1" href="/clients/<?= $cid ?>/qbr-summary"><i class="fas fa-wand-magic-sparkles me-1"></i>Executive summary</a><?php endif; ?>
          </div>
    <?php return (string) ob_get_clean();
};
/** "Turn notes into actions" (2.31.0), when AI can be used; hidden until there are notes (app.js shows it); returns escaped HTML. */
$fromNotes = function () use ($id, $ai, $m): string {
    if (empty($ai['usable'])) {
        return '';
    }
    ob_start(); ?>
      <form method="post" action="/meetings/<?= $id ?>/ai-actions" class="mb-3<?= trim((string) $m['notes']) === '' ? ' d-none' : '' ?>" data-ai-upload data-needs-notes><?= csrf_field() ?>
        <button class="btn btn-sm btn-default" data-ai-submit><i class="fas fa-wand-magic-sparkles me-1"></i>Turn notes into actions</button>
        <span class="small d-none ms-1" data-ai-wait><span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Reading the notes…</span>
        <span class="small text-muted ms-1">Finds decisions, projects, action items and a follow-up for you to tick. The notes go to your AI provider as written.</span></form>
      <?= \Align\View::fetch('ai_jobs/_sent', ['kind' => 'actions']) ?>
    <?php return (string) ob_get_clean();
};
?>

<?php if ($stage === 'prepare'): ?>
<div class="row">
  <div class="col-lg-5">
    <?php if ($prep): $r = $prep['readiness']; ?>
      <div class="card card-outline card-primary">
        <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-clipboard-list me-2"></i>Prepare for this meeting</h3></div>
        <div class="card-body py-2 small">
          <div class="fw-bold mb-1">Bring these reports</div>
          <div class="mb-2"><?= $reports() ?></div>
          <?php if ($withClient): ?>
          <div class="fw-bold mb-1">Talking points <span class="fw-normal text-muted">for you, not the client</span></div>
          <ul class="ps-3 mb-2">
            <?php foreach ($prep['proposed'] as $p): ?><li>Approve: <a href="/clients/<?= $cid ?>/roadmap"><?= e($p['title']) ?></a><?= (float) $p['cost'] ? ' (' . money($p['cost']) . ')' : '' ?></li><?php endforeach; ?>
            <?php foreach (array_slice($prep['dates'], 0, 4) as $d): ?><li><?= e($d['label']) ?> <?= e(fmt_date($d['date'])) ?>: <a href="<?= e($d['link']) ?>"><?= e($d['name']) ?></a></li><?php endforeach; ?>
            <?php if (!empty($prep['sla']) && $prep['sla']['stats']['overall_pct'] !== null): $ps = $prep['sla']['stats']; ?>
              <li><a href="/clients/<?= $cid ?>/service-levels">Service levels</a>: <?= e(\Align\Service\Sla::pct($ps['resp_pct'])) ?> responded and <?= e(\Align\Service\Sla::pct($ps['res_pct'])) ?> resolved on time over 90 days<?= $ps['missed'] ? ' (' . (int) $ps['missed'] . ' missed)' : '' ?><?= $prep['sla']['open']['breached'] ? '; ' . (int) $prep['sla']['open']['breached'] . ' open past target' : '' ?></li>
            <?php endif; ?>
            <?php if ($prep['gaps']): ?><li><a href="/clients/<?= $cid ?>/compliance"><?= (int) $prep['gaps'] ?> compliance item<?= $prep['gaps'] === 1 ? '' : 's' ?></a> not met or partial</li><?php endif; ?>
            <?php if (!$prep['proposed'] && !$prep['dates'] && !$prep['gaps']): ?><li class="text-muted">No proposed projects, upcoming renewals or open compliance gaps.</li><?php endif; ?>
          </ul>
          <?php endif; ?>
          <div class="fw-bold mb-1">Planning checklist <span class="fw-normal text-muted"><?= (int) $r['done'] ?>/<?= (int) $r['total'] ?></span></div>
          <?php $todo = array_filter($r['steps'], fn($x) => $x['ok'] === false); ?>
          <?php if ($todo): ?><ul class="ps-3 mb-0"><?php foreach (array_slice($todo, 0, 4) as $t): ?><li><?= $t['link'] !== '' ? '<a href="' . e($t['link']) . '">' . e($t['label']) . '</a>' : e($t['label']) /* (2.36.0) no link to a page this role can't open */ ?> <span class="text-muted">— <?= e($t['detail']) ?></span></li><?php endforeach; ?></ul>
          <?php else: ?><p class="text-success mb-0"><i class="fas fa-circle-check me-1"></i>Everything's in place.</p><?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
    <?php if ($cid): ?>
      <?= \Align\View::fetch('meetings/_items', ['m' => $m, 'list' => $before, 'staff' => $staff, 'canEdit' => $canEdit, 'add' => false, 'back' => $url('prepare'),
          'title' => 'From last time', 'hint' => 'this client\'s open action items', 'empty' => 'No open action items for this client.']) ?>
    <?php endif; ?>
  </div>
  <div class="col-lg-7">
    <?php $draft = $suggested ?? $ai['agenda'] ?? null; $byAi = $suggested === null && $draft !== null; ?>
    <div class="card card-dark" id="ai-agenda">
      <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-list-ol me-2"></i>Agenda</h3></div>
      <div class="card-body">
        <?php if (!$canEdit): ?>
          <?= $m['agenda'] ? '<div class="pre-line">' . e($m['agenda']) . '</div>' : '<span class="text-muted">No agenda yet.</span>' ?>
        <?php else: ?>
          <div class="d-flex flex-wrap gap-2 mb-2">
            <?php if ($withClient): ?><a class="btn btn-sm btn-default" href="<?= e($url('prepare')) ?>&amp;suggest=1#ai-agenda" data-suggest><i class="fas fa-list-check me-1"></i>Suggest an agenda</a><?php endif; ?>
            <?php if (!empty($ai['usable'])): // 2.31.0 ?>
              <form method="post" action="/meetings/<?= $id ?>/ai-agenda" data-ai-upload><?= csrf_field() ?>
                <button class="btn btn-sm btn-default" data-ai-submit><i class="fas fa-wand-magic-sparkles me-1"></i>Draft agenda with AI</button>
                <span class="small d-none ms-1" data-ai-wait><span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Drafting…</span></form>
            <?php endif; ?>
          </div>
          <?php if (!empty($ai['usable'])): ?><?= \Align\View::fetch('ai_jobs/_sent', ['kind' => 'agenda']) ?><?php endif; ?>
          <?php if ($draft !== null): ?><div class="alert alert-info py-1 small mb-2"><b><?= $byAi ? 'Suggested by AI' : 'Suggested from what Align knows' ?>, not saved yet.</b> <?= $byAi ? 'Check it first: AI can be wrong.' : 'It names the projects waiting for a decision; prices are left out. Change what you like.' ?> <a href="<?= e($url('prepare')) ?>&amp;discard=1">Leave it as it was</a></div><?php endif; ?>
          <form method="post" action="/meetings/<?= $id ?>" data-unsaved>
            <?= csrf_field() ?><input type="hidden" name="action" value="agenda"><input type="hidden" name="stage" value="prepare"><?php if ($byAi): ?><input type="hidden" name="from_ai" value="1"><?php endif; ?>
            <textarea name="agenda" class="form-control mb-2" rows="14" aria-label="Agenda" placeholder="One topic a line"><?= "\n" . e($draft ?? (string) $m['agenda']) ?></textarea>
            <button class="btn btn-primary btn-sm"<?= $draft !== null && $m['agenda'] ? ' data-confirm="Replace the current agenda with this one?" data-confirm-ok="Replace"' : '' ?>><i class="fas fa-check me-1"></i><?= $draft !== null ? 'Use' : 'Save agenda' ?></button>
            <?php if ($withClient): ?><span class="small text-muted ms-2">The client sees the agenda in the invitation and their portal.</span><?php endif; ?>
          </form>
          <?php if ($draft !== null && $m['agenda']): ?><details class="small mt-3"><summary>The agenda now</summary><div class="pre-line border rounded p-2 mt-1"><?= e($m['agenda']) ?></div></details><?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?= $notes() ?>
  </div>
</div>

<?php elseif ($stage === 'run'): ?>
<div class="row">
  <div class="col-lg-7">
    <div class="d-flex flex-wrap gap-2 mb-3">
      <?php if ($cid): ?><a class="btn btn-sm btn-default" href="/clients/<?= $cid ?>/report/qbr" target="_blank"><i class="fas fa-book-open me-1"></i>Business review pack</a>
        <a class="btn btn-sm btn-default" href="/clients/<?= $cid ?>/roadmap" target="_blank"><i class="fas fa-road me-1"></i>Roadmap</a><?php endif; ?>
    </div>
    <div class="card card-dark"><div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-list-ol me-2"></i>Agenda</h3></div>
      <div class="card-body"><?= $m['agenda'] ? '<div class="pre-line meeting-agenda">' . e($m['agenda']) . '</div>' : '<span class="text-muted">No agenda.</span>' . ($canEdit ? ' <a href="' . e($url('prepare')) . '">Write one</a>' : '') ?></div></div>
    <?= $notes(true) ?>
  </div>
  <div class="col-lg-5">
    <?php if ($withClient): ?><?= $decisions(true) ?><?php endif; ?>
    <?= $actions(true) ?>
  </div>
</div>

<?php elseif ($stage === 'wrap'): $left = count($waiting); $put = count(array_filter($decided, fn($d) => $d['decision'] === 'later')); $made = count($decided) - $put; $todo = count(array_filter($items, fn($i) => !$i['done_at'])); $hasNotes = trim((string) $m['notes']) !== ''; ?>
<div class="row">
  <div class="col-lg-5">
    <div class="card card-outline card-primary">
      <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-flag-checkered me-2"></i>Finish up</h3></div>
      <ul class="list-group list-group-flush small" data-wrap-list>
        <?php
        $row = fn(bool $ok, string $html): string => '<li class="list-group-item d-flex py-2"><i class="' . ($ok ? 'fas fa-circle-check text-success' : 'far fa-circle text-muted') . ' fa-fw mt-1 me-2"></i><div>' . $html . '</div></li>'; // $html is escaped where it's made
        if ($withClient) {
            echo $row($left === 0, $made . ' decision' . ($made === 1 ? '' : 's') . ' made' . ($put ? ', ' . $put . ' left for later' : '') . ($left ? ', <a href="' . e($url('run')) . '">' . $left . ' project' . ($left === 1 ? '' : 's') . ' still waiting</a>' : ''));
        }
        echo $row($hasNotes, '<span data-notes-written>' . ($hasNotes ? 'Notes written' : 'No notes yet') . '</span>');
        echo $row((bool) $items, count($items) . ' action item' . (count($items) === 1 ? '' : 's') . ($items ? ', ' . $todo . ' still open' : ''));
        if ($withClient) {
            echo $row((bool) $next, $next ? 'Next: <a href="/meetings/' . (int) $next['id'] . '">' . e($next['title']) . '</a>, ' . e(fmt_date($next['starts_at'])) : 'No next meeting booked');
        }
        ?>
      </ul>
      <?php if ($canEdit): ?>
      <div class="card-body">
        <form method="post" action="/meetings/<?= $id ?>"><?= csrf_field() ?><input type="hidden" name="action" value="complete">
          <button class="btn btn-success"><i class="fas fa-check me-1"></i>Mark completed</button>
          <div class="small text-muted mt-2"><?= in_array($m['type'], \Align\Changes\Changes::REVIEW_TYPES, true) && $cid ? 'Saves today\'s figures, so the next review can say what changed. ' : '' ?>Nothing is emailed. You can leave things open.</div></form>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($withClient && !$next && $canEdit): $mins = max(15, min(600, (int) round((strtotime($m['ends_at']) - strtotime($m['starts_at'])) / 60))); ?>
      <div class="card">
        <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-calendar-plus me-2"></i>Book the next one</h3></div>
        <form method="post" action="/meetings" class="card-body" data-confirm-rules="<?= e(json_encode([['when' => '[name=send_invites][type=checkbox]:checked', 'title' => 'Email invitations to the attendees?', 'ok' => 'Book and send', 'text' => 'Everyone on this meeting\'s attendee list gets a calendar invitation.']])) ?>">
          <?= csrf_field() ?><input type="hidden" name="return" value="<?= e($url('wrap')) ?>"><input type="hidden" name="client_id" value="<?= $cid ?>"><input type="hidden" name="type" value="<?= e($m['type']) ?>">
          <input type="hidden" name="duration" value="<?= $mins ?>"><input type="hidden" name="location" value="<?= e((string) $m['location']) ?>"><input type="hidden" name="attendees" value="<?= e((string) $m['attendees']) ?>"><?php if ($m['video_url'] && !$m['invites_sent_at']): // typed by hand, not made for this meeting by the calendar ?><input type="hidden" name="video_url" value="<?= e($m['video_url']) ?>"><?php endif; ?><input type="hidden" name="owner_id" value="<?= (int) $m['owner_id'] ?>">
          <div class="mb-2"><label for="next-title">Title</label><input id="next-title" name="title" class="form-control form-control-sm" maxlength="255" value="<?= e(Meetings::typeLabel($m['type'])) ?>"></div>
          <div class="row g-2 mb-2">
            <div class="col-7"><label for="next-date">Date</label><input type="date" id="next-date" name="date" class="form-control form-control-sm" required value="<?= e((string) $nextDate) ?>"></div>
            <div class="col-5"><label for="next-time">Start time</label><input type="time" id="next-time" name="time" class="form-control form-control-sm" required value="<?= e(date('H:i', strtotime($m['starts_at']))) ?>"></div>
          </div>
          <?php if ($canInvite && $m['attendees']): ?><div class="form-check mb-2"><input type="checkbox" class="form-check-input" id="next-inv" name="send_invites" value="1"><label class="form-check-label fw-normal small" for="next-inv">Email invitations to <?= e($m['attendees']) ?></label></div><?php endif; ?>
          <button class="btn btn-sm btn-primary"><i class="fas fa-calendar-plus me-1"></i>Book it</button>
          <span class="small text-muted ms-1"><?= $mins ?> minutes, same people<?= $m['location'] ? ' and place' : '' ?>. <?= $canInvite && $m['attendees'] ? 'No invitation unless you tick the box.' : 'No invitation is sent.' ?><?= $m['attendees'] && \Align\Mail\Notifications::enabled('client_meeting_reminder') ? ' Attendees still get the usual reminder before it.' : '' ?></span>
        </form>
      </div>
    <?php endif; ?>
  </div>
  <div class="col-lg-7">
    <?= $fromNotes() ?>
    <?php if ($withClient || $decided): ?><?= $decisions(false) ?><?php endif; ?>
    <?= $actions(true) ?>
    <?= $notes() ?>
  </div>
</div>

<?php else: // the summary of a completed or cancelled meeting ?>
<div class="row">
  <div class="col-lg-7">
    <?= $fromNotes() ?>
    <?php if ($decided || ($withClient && $m['status'] === 'completed')): ?><?= $decisions(false) ?><?php endif; ?>
    <?= $actions($m['status'] === 'completed') ?>
    <?= $notes() ?>
  </div>
  <div class="col-lg-5">
    <?php if ($prep): // 2.50.0 a finished meeting keeps the reports ?><div class="card"><div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-print me-2"></i>Reports</h3></div><div class="card-body py-2 small"><?= $reports() ?></div></div><?php endif; ?>
    <div class="card card-dark"><div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-list-ol me-2"></i>Agenda</h3></div>
      <div class="card-body"><?= $m['agenda'] ? '<div class="pre-line">' . e($m['agenda']) . '</div>' : '<span class="text-muted">No agenda.</span>' ?></div></div>
  </div>
</div>
<?php endif; ?>

<?php if (count($series) > 1): ?>
  <details class="card card-body py-2 small mb-3"><summary><i class="fas fa-fw fa-repeat me-1"></i>The series: <?= count($series) ?> meetings</summary>
    <ul class="list-unstyled mb-0 mt-2">
      <?php foreach ($series as $s): ?><li<?= (int) $s['id'] === $id ? ' class="fw-bold"' : '' ?>><a href="/meetings/<?= (int) $s['id'] ?>"><?= e(fmt_date($s['starts_at'])) ?></a> <span class="text-muted"><?= e($s['status']) ?></span></li><?php endforeach; ?>
    </ul></details>
<?php endif; ?>

<?php if ($canEdit): ?>
  <?= \Align\View::fetch('partials/meeting_modal', ['m' => $m, 'modalClients' => $clients, 'modalUsers' => $users, 'presetClient' => null]) ?>
  <form method="post" action="/meetings/<?= (int) $m['id'] ?>/delete" class="text-end" data-confirm-rules="<?= e(json_encode([
      ['is' => ['scope' => 'future'], 'title' => 'Delete this and the later meetings in the series?', 'text' => 'Every later meeting in the series that isn\'t completed is deleted as well.'],
      ['title' => 'Delete this meeting?', 'danger' => true, 'ok' => 'Delete', 'text' => 'Its agenda and notes are deleted with it.' . (!empty($m['invites_sent_at']) ? ' The attendees are sent a cancellation.' : '')],
  ])) ?>">
    <?= csrf_field() ?>
    <?php if ($m['series_id']): ?>
      <select name="scope" class="form-select form-select-sm w-auto"><option value="one">Just this meeting</option><option value="future">This and later meetings in the series</option></select>
    <?php endif; ?>
    <button class="btn btn-sm btn-outline-danger"><i class="fas fa-trash me-1"></i>Delete</button>
  </form>
<?php endif; ?>
