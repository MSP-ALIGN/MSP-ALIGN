<?php
/**
 * Projects across clients by quarter. @var array $quarters, $unscheduled, $beyond, $years, $clients; int $count, $limit,
 * $clientId; ?int $year; ?array $flat (sorted: one list, 2.54.0); string $sort; array $views (Lists\Views::page); string $q, $status, $category, $ticket; bool $ticketsOn (a PSA makes tickets: the column and menu say Ticket, else Started)
 * Titles, descriptions and client names are escaped; the edit windows load lazily for techs and admins. 2.2.2: the
 * Ticket column (Started without a PSA that makes tickets; each row's ticket_state from Roadmap\ProjectTickets); Ready
 * to start opens the confirm window (techs and admins).
 */
use Align\Auth;
use Align\Controllers\ProjectController;
use Align\Roadmap\Roadmap;

$canEdit = Auth::can('tech');
$qs = fn(array $over) => '/projects?' . http_build_query(array_filter(array_merge(
    ['status' => $status === 'open' ? '' : $status, 'client' => $clientId ?: '', 'category' => $category, 'year' => $year === null ? '' : (string) $year, 'ticket' => $ticket, 'q' => $q, 'sort' => $sort, 'view' => $views['keep']], $over
), fn($v) => $v !== '' && $v !== null));
$back = $_SERVER['REQUEST_URI'] ?? '/projects';

$shown = 0;
// Draws project rows until the page's limit is reached ($shown counts across every group)
$cols = 8 + ($flat !== null ? 1 : 0); // group headers span every column, Ticket / Started included
$renderRows = function (array $items) use ($canEdit, $back, $limit, $flat, &$shown) {
    foreach ($items as $it) {
        if ($shown >= $limit) {
            return; // paged (1.42): the rest are one "Show more" away
        }
        $shown++;
        echo \Align\View::fetch('projects/_row', ['it' => $it, 'canEdit' => $canEdit, 'back' => $back, 'flat' => $flat !== null]);
    }
};
?>
<?php
echo \Align\View::fetch('partials/page_header', [
    'icon' => 'fa-diagram-project', 'title' => 'Projects', 'count' => (int) $count,
    'desc' => 'Planned work across all clients, placed in the quarter it\'s targeted for. Budgets roll into each client\'s 3-year IT plan alongside hardware replacements. Overdue open projects show in the current quarter.',
    'primary' => $canEdit ? '<button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modal-roadmap"><i class="fas fa-plus me-1"></i>Add project</button>' : '',
    'secondary' => ['<a class="btn btn-sm btn-default" href="/budget"><i class="fas fa-coins me-1"></i>Budgets</a>'],
]);
$tiles = [];
foreach ($years as $y => $yr) {
    $tiles[] = ['label' => $yr['label'] . ' projects · ' . (int) $yr['count'], 'value' => money($yr['cost']), 'tone' => 'dark', 'href' => $qs(['year' => $year === $y ? '' : (string) $y]), 'active' => $year === $y, 'title' => $yr['range'] . ($year === $y ? ' · showing only this year (click again for all)' : '')];
}
echo \Align\View::fetch('partials/tiles', ['tiles' => $tiles]);
$tabs = [];
foreach (ProjectController::VIEWS as $k => $label) {
    $tabs[] = [$label, $qs(['status' => $k === 'open' ? '' : $k]), $status === $k];
}
$cats = array_map(fn($c) => $c[0], Roadmap::CATEGORIES);
?>
<div class="card">
  <?= \Align\View::fetch('partials/toolbar', ['tabs' => $tabs,
      'search' => ['action' => '/projects', 'value' => $q, 'hidden' => ['status' => $status === 'open' ? '' : $status, 'client' => $clientId ?: '', 'category' => $category, 'year' => $year === null ? '' : (string) $year, 'ticket' => $ticket, 'sort' => $sort, 'view' => $views['keep']], 'table' => 'projects-table', 'placeholder' => 'Search project, client'],
      'menus' => array_merge([\Align\View::fetch('lists/_menu', ['views' => $views]), \Align\Lists\Sort::menu(\Align\Lists\Sort::PROJECTS, $sort), toolbar_menu('Client', $clients, $clientId ?: '', fn($v) => $qs(['client' => $v]), 'All clients'), toolbar_menu('Category', $cats, $category, fn($v) => $qs(['category' => $v]), 'All categories')],
          [toolbar_menu($ticketsOn ? 'Ticket' : 'Started', ProjectController::TICKET_VIEWS, $ticket, fn($v) => $qs(['ticket' => $v]), 'All')])]) ?>
  <?php if ($flat !== null): ?><div class="px-3 py-2 small border-bottom d-none d-md-block"><a href="<?= e(\Align\Lists\Sort::url('', $sort)) ?>"><i class="fas fa-arrow-left me-1"></i>Back to quarters</a></div><?php endif; ?>
  <div class="card-body p-0 table-responsive">
    <table class="table table-sm table-hover mb-0 projects-table list-cards" id="projects-table" data-panel-list="projects"<?= $flat !== null ? ' data-flat="1"' : '' ?>>
      <?php $th = fn(string $k, string $l, string $c = '') => \Align\Lists\Sort::th($k, $l, $sort, $c); // 2.54.0 headings sort ?>
      <thead><tr><?= $th('title', 'Project') ?><?= $flat !== null ? $th('quarter', 'Quarter') : '' ?><?= $th('client', 'Client') ?><?= $th('category', 'Category', 'cell-more') ?><?= $th('status', 'Status') ?><?= $th('priority', 'Priority', 'cell-more') ?><?= $th('cost', 'Budget', 'text-end') ?><?= $th('recurring', 'Recurring', 'text-end cell-more') ?><?= $th('ticket', $ticketsOn ? 'Ticket' : 'Started', 'cell-more') ?></tr></thead>
      <tbody>
      <?php if ($flat !== null): $any = (bool) $flat; $renderRows($flat); else: ?>
      <?php $any = false; foreach ($quarters as $qt): if (!$qt['items']) continue; $any = true; if ($shown >= $limit) break; ?>
        <tr class="proj-quarter" data-live="q-<?= e($qt['start']) ?>"><th colspan="5" data-span-open="3"><?= e($qt['label']) ?> <small class="text-muted fw-normal"><?= e($qt['months']) ?><?= $qt['current'] ? ' · current quarter' : '' ?></small></th>
          <th class="text-end text-nowrap" data-sum><?= money($qt['cost']) ?></th><th class="text-end small fw-normal text-nowrap cell-more" data-sum><?= $qt['recurring'] ? '+' . money($qt['recurring']) . '/mo' : '' ?></th><th class="cell-more"></th></tr>
        <?php $renderRows($qt['items']); ?>
      <?php endforeach; ?>
      <?php if ($beyond): $any = true; if ($shown < $limit): ?>
        <tr class="proj-quarter" data-live="q-beyond"><th colspan="<?= $cols ?>">Beyond the 3-year plan</th></tr>
        <?php $renderRows($beyond); ?>
      <?php endif; endif; ?>
      <?php if ($unscheduled): $any = true; if ($shown < $limit): ?>
        <tr class="proj-quarter" data-live="q-none"><th colspan="<?= $cols ?>">Not scheduled yet <small class="text-muted fw-normal">pick a target quarter to include it in the plan budget</small></th></tr>
        <?php $renderRows($unscheduled); ?>
      <?php endif; endif; ?>
      <?php endif; ?>
      <?php if (!$any): ?>
        <tr><td colspan="<?= $cols ?>" class="empty-state">No projects match.<?= $canEdit ? ' Use <b>Add project</b> to plan one.' : '' ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?= \Align\View::fetch('partials/list_footer', ['shown' => $shown, 'total' => (int) $count, 'moreUrl' => \Align\Paging::moreUrl($limit)]) ?>
</div>

<?php if ($canEdit): ?>
  <?php
  $cid = $clientId ?: 0;
  echo \Align\View::fetch('roadmap/_modal', ['it' => null, 'cid' => $cid, 'pickClients' => $clients, 'back' => $back]);
  ?>
<?php endif; ?>
<?= \Align\View::fetch('lists/_views', ['views' => $views]) ?>
