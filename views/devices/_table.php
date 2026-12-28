<?php
/**
 * The device table (1.42), shared by a client's Devices & assets page and the all-clients list. Seven columns by
 * default; Type, Backup, Serial, Warranty and Est. cost are in the Columns menu (views/devices/_columns.php).
 * @var array $devices  the rows to draw (already filtered and cut to the page)
 * @var bool $showClient; bool $canBulk (select for bulk replacement); bool $bkOn (backup column); array $backupMap
 * Names, serials, users, models and OS names come from the RMM or PSA and are escaped; classes come from fixed lists.
 * 2.54.0: each row is _row.php, which the side panel also sends after a save.
 * 2.21.0: the asset tag shows under the name, with "duplicate" when another of the client's devices on the page has it.
 */
use Align\Lifecycle\Lifecycle;

$showClient = $showClient ?? false;
$canBulk = $canBulk ?? false;
$bkOn = $bkOn ?? false;
$backupMap = $backupMap ?? [];
$tableId = $tableId ?? 'device-table';
$sort = $sort ?? null; // 2.54.0 ?sort= (null: this list doesn't sort)
$panel = $panel ?? null; // 2.54.0 the list's key when its rows open the side panel
$cols = 7 + ($showClient ? 1 : 0) + ($canBulk ? 1 : 0) + 4 + ($bkOn ? 1 : 0);
$tagCount = []; // 2.21.0 asset tags per client (the page's devices), to flag duplicates
foreach ($devices as $td) {
    if (!empty($td['asset_tag']) && !empty($td['client_id'])) { // devices without a client aren't compared
        $k = $td['client_id'] . '|' . mb_strtolower($td['asset_tag']);
        $tagCount[$k] = ($tagCount[$k] ?? 0) + 1;
    }
}
?>
<div class="table-responsive">
<table class="table table-sm table-striped table-borderless table-hover mb-0 device-table<?= $panel ? ' list-cards' : '' ?>" id="<?= e($tableId) ?>"<?= $panel ? ' data-panel-list="' . e($panel) . '"' : '' ?>>
  <thead class="text-dark"><tr>
    <?php if ($canBulk): ?><th style="width:1%"><input type="checkbox" data-bulk-all="<?= e($tableId) ?>" aria-label="Select all"></th><?php endif; ?>
    <?php $th = fn(string $k, string $l, string $c = '') => \Align\Lists\Sort::th($k, $l, $sort, $c); // 2.54.0 headings sort ?>
    <?= $th('name', 'Name') ?><?php if ($showClient): ?><?= $th('client', 'Client') ?><?php endif; ?><?= $th('type', 'Type', 'col-opt col-type') ?><?= $th('user', 'Last user', 'cell-more') ?>
    <?php if ($bkOn): ?><?= $th('backup', 'Backup', 'col-opt col-backup') ?><?php endif; ?>
    <?= $th('model', 'Model', 'cell-more') ?><?= $th('serial', 'Serial', 'col-opt col-serial') ?><?= $th('os', 'OS', 'cell-more') ?><?= $th('start', 'In service', 'cell-more') ?><?= $th('warranty', 'Warranty', 'col-opt col-warranty') ?><?= $th('eol', 'End of life') ?><?= $th('status', 'Status') ?>
    <?= $th('cost', 'Est. cost', 'col-opt col-cost text-end') ?>
  </tr></thead>
  <tbody>
  <?php foreach ($devices as $d): ?>
    <?php require __DIR__ . '/_row.php'; ?>
  <?php endforeach; ?>
  <?php if (!$devices): ?><tr><td colspan="<?= $cols ?>" class="empty-state">No devices match.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
