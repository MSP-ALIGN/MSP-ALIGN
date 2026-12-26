<?php
/**
 * The calendar page. @var array $clients, $users; ?string $feedUrl (shown once, escaped); bool $feedOn;
 * 2.23.0 ?array $outlook (your connection), bool $outlookAvailable, array $outlookPeople (who is connected: id => name).
 * Events come from /calendar/events as JSON; FullCalendar shows their titles as text.
 */
use Align\Auth;
use Align\Meetings\Meetings;

?>
<?= \Align\View::fetch('partials/page_header', [
    'icon' => 'fa-handshake', 'title' => 'Meetings',
    'desc' => 'Business reviews and other client meetings. Invitations and reminders go out from here; the calendar feed keeps your own calendar in step.',
    'primary' => Auth::can('tech') ? '<button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#modal-meeting"><i class="fas fa-plus me-1"></i>Schedule</button>' : '',
]) ?>
<?= \Align\View::fetch('partials/section_tabs', ['tabs' => [['/meetings', 'Meetings', 'fa-handshake', false], ['/calendar', 'Calendar', 'fa-calendar-days', true]]]) ?>
<div class="row">
  <div class="col-lg-9">
    <div class="card card-dark">
      <div class="card-header py-2">
        <h3 class="card-title mt-2"><i class="fas fa-fw fa-calendar-days me-2"></i>Calendar</h3>
        <div class="card-tools d-flex">
          <?php if ($outlookPeople): ?>
          <select class="form-select form-select-sm me-2 w-auto" id="calendar-outlook" aria-label="Outlook calendars">
            <option value="all">Everyone's Outlook</option>
            <?php foreach ($outlookPeople as $pid => $pname): ?><option value="<?= (int) $pid ?>"><?= e($pname) ?>'s Outlook</option><?php endforeach; ?>
            <option value="off">No Outlook events</option>
          </select>
          <?php endif; ?>
          <select class="form-select form-select-sm me-2 w-auto" id="calendar-client" aria-label="Filter by client">
            <option value="">All clients</option>
            <?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) ($_GET['client'] ?? 0) === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
          </select>
          <?php if (Auth::can('tech')): ?><button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#modal-meeting"><i class="fas fa-plus me-1"></i>Schedule</button><?php endif; ?>
        </div>
      </div>
      <div class="card-body">
        <div id="calendar" data-events="/calendar/events" data-can-create="<?= Auth::can('tech') ? '1' : '0' ?>" data-timezone="<?= e(date_default_timezone_get()) ?>" data-now="<?= e(date('Y-m-d\TH:i:s')) ?>"></div>
        <?php // 2.50.0 the same times as every other page, wherever the person looking is ?>
        <p class="small text-muted mt-2 mb-0" id="calendar-timezone">Times are in <?= e(str_replace('_', ' ', date_default_timezone_get())) ?>, as on every other page.</p>
      </div>
    </div>
  </div>
  <div class="col-lg-3">
    <div class="card card-dark">
      <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-tags me-2"></i>Meeting types</h3></div>
      <div class="card-body small">
        <?php foreach (Meetings::TYPES as $k => [$label, $color]): ?>
          <div class="mb-1"><span class="badge text-bg-<?= $color ?> me-2">&nbsp;</span><?= e($label) ?></div>
        <?php endforeach; ?>
        <div class="text-muted text-uppercase mt-3 mb-1" style="font-size:.7rem">Contract dates <a href="/renewals" class="text-lowercase">(all)</a></div>
        <div class="mb-1"><span class="badge me-2" style="background:#eb6834">&nbsp;</span>Renegotiate / give notice by</div>
        <div class="mb-1"><span class="badge me-2" style="background:#e34948">&nbsp;</span>Contract ends</div>
        <div class="mb-1"><span class="badge me-2" style="background:#6c757d">&nbsp;</span>License expires / renews</div>
      </div>
    </div>
    <?php if ($outlook || $outlookAvailable): ?>
    <div class="card card-dark" id="outlook">
      <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fab fa-fw fa-microsoft me-2"></i>Your Outlook</h3></div>
      <div class="card-body small"><?= \Align\View::fetch('calendar/_outlook', ['conn' => $outlook, 'available' => $outlookAvailable, 'return' => '/calendar']) ?></div>
    </div>
    <?php endif; ?>
    <?php if (Auth::can('tech')): // the feed is for techs and admins only (MeetingController::feedToken), so viewers aren't offered it (2.2.1) ?>
    <div class="card card-dark">
      <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-rss me-2"></i>Subscribe in Outlook</h3></div>
      <div class="card-body small">
        <?php if ($feedUrl): ?>
          <p>Add this link in Outlook under <b>Add calendar → Subscribe from web</b> (or Google/Apple "From URL"). It shows every Align meeting and refreshes on its own.</p>
          <input class="form-control form-control-sm mb-2 select-all" readonly value="<?= e($feedUrl) ?>">
          <p class="text-muted"><b>Copy it now:</b> it's shown only once. Treat it like a password: anyone with it can see meeting titles and times (never agendas or attendees).</p>
          <form method="post" action="/calendar/feed" class="d-inline"><?= csrf_field() ?><input type="hidden" name="return" value="/calendar"><button class="btn btn-xs btn-outline-secondary" data-confirm="Make a new link? The old one stops working.">New link</button></form>
          <form method="post" action="/calendar/feed" class="d-inline"><?= csrf_field() ?><input type="hidden" name="return" value="/calendar"><input type="hidden" name="action" value="revoke"><button class="btn btn-xs btn-outline-danger" data-confirm="Turn off your calendar feed? Calendars subscribed to it stop updating." data-confirm-ok="Turn off">Turn off</button></form>
        <?php elseif (!empty($feedOn)): ?>
          <p><span class="badge text-bg-success">On</span> Your feed link is active. It isn't shown again; make a new one if you need it.</p>
          <form method="post" action="/calendar/feed" class="d-inline"><?= csrf_field() ?><input type="hidden" name="return" value="/calendar"><button class="btn btn-xs btn-outline-secondary" data-confirm="Make a new link? The old one stops working.">New link</button></form>
          <form method="post" action="/calendar/feed" class="d-inline"><?= csrf_field() ?><input type="hidden" name="return" value="/calendar"><input type="hidden" name="action" value="revoke"><button class="btn btn-xs btn-outline-danger" data-confirm="Turn off your calendar feed? Calendars subscribed to it stop updating." data-confirm-ok="Turn off">Turn off</button></form>
        <?php else: ?>
          <p>Get a private link to see Align meetings in your Outlook calendar.</p>
          <form method="post" action="/calendar/feed"><?= csrf_field() ?><input type="hidden" name="return" value="/calendar"><button class="btn btn-sm btn-primary">Create my feed link</button></form>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php /* 2.23.0 An Outlook event's details (filled as text by app.js) */ ?>
<div class="modal fade" id="modal-outlook-event" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog"><div class="modal-content">
    <div class="modal-header"><h5 class="modal-title" data-oe="subject"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body small">
      <div class="mb-1"><span class="text-muted">From the Outlook calendar of</span> <b data-oe="person"></b></div>
      <div class="mb-1"><span class="text-muted">When</span> <span data-oe="when"></span></div>
      <div class="mb-1" data-oe-row="location"><span class="text-muted">Where</span> <span data-oe="location"></span></div>
      <div class="mb-1" data-oe-row="organizer"><span class="text-muted">Organizer</span> <span data-oe="organizer"></span></div>
      <div data-oe-row="attendees"><span class="text-muted">Attendees</span><ul class="mb-0 ps-3" data-oe="attendees"></ul></div>
    </div>
    <div class="modal-footer"><a class="btn btn-sm btn-default d-none" data-oe="link" target="_blank" rel="noopener">Open in Outlook</a><button type="button" class="btn btn-sm btn-light" data-bs-dismiss="modal">Close</button></div>
  </div></div>
</div>
