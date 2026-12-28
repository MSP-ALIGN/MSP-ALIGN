<?php
/**
 * To do: the one work list (2.52.0; techs and admins). What Align finds and the action items people add, in sections by
 * how pressing they are, each with an owner and a snooze.
 * @var array $items (this page's rows, Workflow\WorkList); int $found; array $projects (every one in this view); int $total,
 * $urgent; array $by (count per kind), $views (count per view); string $who, $show, $state; int $snoozedCount; array $done
 * (action items finished lately); int $doneFound; int $clientId; array $clients (id => name), $staff and $admins (id => name); int $me;
 * array $formClients; ?array $openItem; string $moreUrl
 * Projects ready to start (2.2.2) have Not yet (1 month, or 2, 3 or 6 from its menu) and Ready to start, which opens the
 * confirm window (loaded when opened); with two or more, Ready to start: all opens one window for all of them.
 * Every value is escaped; the forms post to fixed paths (CSRF-checked by the router).
 */
use Align\Roadmap\ProjectTickets;
use Align\Workflow\ActionItems;
use Align\Workflow\WorkList;

$url = fn(array $x = []): string => '/todo?' . http_build_query(array_filter($x + ['who' => $who, 'show' => $show, 'client' => $clientId ?: null, 'state' => $state], fn($v) => $v !== null && $v !== ''));
$back = $url();
echo \Align\View::fetch('partials/page_header', [
    'icon' => 'fa-list-check', 'title' => 'To do', 'count' => $state === '' ? $total : null, 'help' => 'guide-todo',
    'desc' => 'Everything waiting on your team, from every client. What Align finds leaves the list by itself once it\'s fixed; action items stay until someone marks them done.',
    'primary' => '<button type="button" class="btn btn-sm btn-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#modal-work-new" data-autoopen="add"><i class="fas fa-plus me-1"></i>Add action item</button>',
]);
$withTicket = count(array_filter($projects, fn($i) => $i['project']['project']['ticket'])); // how many get a ticket (the rest are marked started)
$row = fn(array $i): string => \Align\View::fetch('todo/_row', ['i' => $i, 'back' => $back, 'me' => $me, 'state' => $state]);
?>
<div class="card" id="work">
  <div class="card-header list-toolbar">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <div class="btn-group btn-group-sm" role="group" aria-label="Whose work">
        <?php foreach (WorkList::VIEWS as $k => $label): ?>
          <a class="btn <?= $k === $who ? 'btn-primary' : 'btn-default' ?>" href="<?= e($url(['who' => $k])) ?>"<?= $k === $who ? ' aria-current="true"' : '' ?>><?= e($label) ?><?php if ($state !== 'done'): ?> <span class="badge <?= $k === $who ? 'text-bg-light' : 'text-bg-secondary' ?>"><?= num($views[$k]) ?></span><?php endif; ?></a>
        <?php endforeach; ?>
      </div>
      <form method="get" class="d-flex fit-select">
        <?php foreach (['who' => $who, 'show' => $show, 'state' => $state] as $k => $v): if ($v !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= e($v) ?>"><?php endif; endforeach; ?>
        <select name="client" class="form-select form-select-sm" aria-label="Client" data-autosubmit>
          <option value="">All clients</option>
          <?php foreach ($clients as $id => $name): ?><option value="<?= (int) $id ?>"<?= $id === $clientId ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
        </select><noscript><button class="btn btn-sm btn-default ms-1">Show</button></noscript>
      </form>
      <div class="ms-sm-auto d-flex gap-1">
        <?php foreach (['' => ['Waiting', null], 'snoozed' => ['Snoozed', $snoozedCount], 'done' => ['Done', null]] as $k => [$label, $n]): ?>
          <a class="btn btn-sm <?= $k === $state ? 'btn-default active' : 'btn-link' ?>" href="<?= e($url(['state' => $k, 'show' => ''])) ?>"<?= $k === $state ? ' aria-current="true"' : '' ?>><?= $label ?><?= $n ? ' (' . num($n) . ')' : '' ?></a>
        <?php endforeach; ?>
      </div>
    </div>
    <?php if ($state !== 'done' && (count($by) > 1 || $show !== '')): ?>
      <ul class="nav nav-pills view-tabs mt-2" aria-label="Kind of work">
        <?php foreach (['' => ['All', $total], 'urgent' => ['Urgent', $urgent]] + array_map(fn($c) => [$c[0], null], WorkList::CATEGORIES) as $k => [$label, $n]): $n ??= $by[$k] ?? 0; if (!$n && $k !== '' && $k !== $show) continue; ?>
          <li class="nav-item"><a class="nav-link<?= $k === $show ? ' active' : '' ?>" href="<?= e($url(['show' => $k])) ?>"<?= $k === $show ? ' aria-current="true"' : '' ?>><?= e($label) ?> <span class="badge <?= $k === $show ? 'text-bg-light' : 'text-bg-secondary' ?>"><?= num($n) ?></span></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>

  <?php if ($state === 'done'): ?>
    <ul class="list-group list-group-flush todo-list">
      <?php foreach ($done as $r): ?>
        <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-done="<?= (int) $r['id'] ?>">
          <i class="fas fa-fw fa-circle-check text-success fa-lg me-2"></i>
          <div class="todo-main"><b><?= e($r['title']) ?></b><?= $r['client_name'] ? ' <span class="text-muted">· ' . e($r['client_name']) . '</span>' : '' ?>
            <div class="small text-muted">Done <?= e(fmt_date($r['done_at'])) ?><?= $r['done_name'] ? ' by ' . e($r['done_name']) : '' ?></div>
            <?php if ($r['notes']): ?><div class="small pre-line todo-notes"><?= e($r['notes']) ?></div><?php endif; ?></div>
          <form method="post" action="/todo/items/<?= (int) $r['id'] ?>/reopen"><?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>"><button class="btn btn-sm btn-default">Open again</button></form>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if (!$done): ?><?= \Align\View::fetch('partials/empty', ['icon' => 'fa-circle-check', 'text' => 'No action items finished in the last ' . ActionItems::DONE_DAYS . ' days.']) ?><?php endif; ?>
    <?= \Align\View::fetch('partials/list_footer', ['shown' => count($done), 'total' => $doneFound, 'moreUrl' => $moreUrl]) ?>
  <?php else: ?>
    <ul class="list-group list-group-flush todo-list">
      <?php foreach (WorkList::GROUPS as $g => $label): $rows = array_filter($items, fn($i) => $i['group'] === $g); if (!$rows) continue; ?>
        <?php if ($g === 'projects'): ?>
          <li class="list-group-item d-flex flex-wrap align-items-center gap-2 bg-body-tertiary" data-todo-head="projects">
            <div class="me-auto"><h2 class="todo-head"><?= e($label) ?></h2>
              <div class="small text-muted">Approved and scheduled projects whose quarter is here (or has passed) and that haven't been started. Later quarters stay off this list.
                <?= $withTicket ? 'No ticket is made until you press Ready to start.' : 'Ready to start marks a project started and takes it off the list.' ?></div></div>
            <?php if (count($projects) > 1): ?><button type="button" class="btn btn-sm btn-outline-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#modal-start-all">Ready to start: all <?= count($projects) ?></button><?php endif; ?>
          </li>
        <?php else: ?>
          <li class="list-group-item bg-body-tertiary py-2" data-todo-head="<?= $g ?>"><h2 class="todo-head"><?= e($label) ?></h2></li>
        <?php endif; ?>
        <?php foreach ($rows as $i) echo $row($i); ?>
      <?php endforeach; ?>
    </ul>
    <?php if (!$items): ?>
      <?= \Align\View::fetch('partials/empty', $state === 'snoozed' ? ['icon' => 'fa-moon', 'text' => 'Nothing is snoozed here.']
          : ['icon' => 'fa-circle-check', 'text' => $who === 'mine' ? 'Nothing of yours is waiting.' : ($who === 'none' ? 'Everything has someone.' : 'Nothing waiting.'),
             'more' => $who === 'mine' ? 'What you\'re given, and what\'s waiting at clients you\'re the vCIO for, shows here.' : 'New items show up here as syncs bring them in.']) ?>
    <?php endif; ?>
    <?php if ($state === 'snoozed'): ?><div class="card-footer small text-muted">Projects set to <b>Not yet</b> are under <a href="/projects?ticket=waiting">Projects</a>.</div><?php endif; ?>
    <?= \Align\View::fetch('partials/list_footer', ['shown' => count($items), 'total' => $found, 'moreUrl' => $moreUrl]) ?>
  <?php endif; ?>
</div>
<?php // the owners a line can be given to (app.js, data-options); what only admins see, only to an admin ?>
<template id="work-owners-admin"><?php foreach ($admins as $id => $name): ?><option value="<?= (int) $id ?>"><?= e($name) ?><?= $id === $me ? ' (you)' : '' ?></option><?php endforeach; ?></template>
<template id="work-owners"><?php foreach ($staff as $id => $name): ?><option value="<?= (int) $id ?>"><?= e($name) ?><?= $id === $me ? ' (you)' : '' ?></option><?php endforeach; ?></template>
<?= \Align\View::fetch('todo/_action_modal', ['item' => null, 'clients' => $formClients, 'staff' => $staff, 'presetClient' => $clientId ?: null, 'back' => $back, 'me' => $me]) ?>
<?php if ($openItem): // a link to one action item (from the dashboard or an email) ?>
  <?= \Align\View::fetch('todo/_action_modal', ['item' => $openItem, 'clients' => \Align\Controllers\WorkController::clients($openItem), 'staff' => $staff, 'presetClient' => null, 'back' => $back, 'me' => $me, 'show' => true]) ?>
<?php endif; ?>

<?php if (count($projects) > 1): // Ready to start: all, every project ticked (each one is checked again when posted) ?>
<div class="modal fade" id="modal-start-all" tabindex="-1" aria-hidden="true" aria-labelledby="modal-start-all-title">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <form method="post" action="/projects/start-all">
        <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
        <div class="modal-header bg-dark">
          <h5 class="modal-title" id="modal-start-all-title"><i class="fas fa-fw fa-play me-2"></i><?= $withTicket === count($projects) ? 'Make ' . count($projects) . ' tickets in ' . e(psa_name()) : 'Start ' . count($projects) . ' projects' ?>?</h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <?php if ($withTicket): ?>
            <p><?= $withTicket < count($projects) ? 'Each project labeled <b>ticket</b>' : 'Each project' ?> gets its own <b>QUOTE-</b> ticket, with its devices (or description), quarter and budget, and no client contact.<?= $withTicket < count($projects) ? ' Those labeled <b>no ticket</b> are marked started instead.' : '' ?> Untick any that should wait.</p>
          <?php else: ?>
            <p>Each project is marked started, with the date and your name, and leaves To do. Untick any that should wait.</p>
          <?php endif; ?>
          <?php foreach ($projects as $i): $p = $i['project']['project']; ?>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="ids[]" value="<?= (int) $p['id'] ?>" id="sa-<?= (int) $p['id'] ?>" checked>
              <input type="hidden" name="mode[<?= (int) $p['id'] ?>]" value="<?= $p['ticket'] ? 'ticket' : 'mark' ?>"><?php // as listed; checked again when posted ?>
              <label class="form-check-label" for="sa-<?= (int) $p['id'] ?>"><b><?= e($p['title']) ?></b> <span class="text-muted">· <?= e($p['client']) ?> · <?= e($i['detail']) ?></span>
                <?php if ($withTicket && $withTicket < count($projects)): // mixed list: say which way each one goes ?><span class="badge text-bg-light border ms-1"><?= $p['ticket'] ? 'ticket' : 'no ticket' ?></span><?php endif; ?></label>
            </div>
          <?php endforeach; ?>
          <?php if ($withTicket): ?><p class="small text-muted mt-3 mb-0">One that <?= e(psa_name()) ?> refuses stays on To do with the reason.</p><?php endif; ?>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
          <button class="btn btn-primary" data-default-submit><?= $withTicket === count($projects) ? '<i class="fas fa-ticket me-1"></i>Create the tickets' : '<i class="fas fa-play me-1"></i>Start them' ?></button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>
