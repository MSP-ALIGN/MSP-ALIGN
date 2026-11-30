<?php
use Align\Reports\Ui;

/**
 * @var array $a; bool $costs; ?string $num
 * @var ?bool $planChart false leaves out the replacement chart; ?bool $priorities 2.42.0 false leaves out the Coming up
 *   table (the QBR pack, where the highlights already give the same counts)
 */
$bars = array_map(fn($b) => ['label' => $b['short'], 'value' => $costs ? $b['cost'] : $b['count'], 'past' => $b['past'], 'current' => $b['current'], 'sub' => $costs && $b['count'] ? $b['count'] . ' dev' : ''], array_values($a['forecast']));
$curYear = \Align\Roadmap\Plan::quarters()[\Align\Roadmap\Plan::currentIndex()]['year'];
?>
<?php if ($planChart ?? true): ?>
<section class="rsection avoid-break">
  <?= Ui::head('Replacement plan', $num ?? null, 'Hardware reaching end of life, by quarter') ?>
  <div class="year-row">
    <?php foreach ($a['years'] as $y => $yr): ?>
      <div class="year-tile <?= $y === $curYear ? 'is-current' : '' ?>">
        <div class="yt-lbl"><?= e($yr['label']) ?> · <?= e($yr['range']) ?></div>
        <div class="yt-val"><?= $costs ? money($yr['cost']) : (int) $yr['count'] . ' devices' ?></div>
        <div class="yt-sub"><?= (int) $yr['count'] ?> device<?= $yr['count'] == 1 ? '' : 's' ?> to replace<?= $y === $curYear && $a['summary']['replace'] ? ', including ' . (int) $a['summary']['replace'] . ' overdue' : '' ?></div>
      </div>
    <?php endforeach; ?>
  </div>
  <?= Ui::quarterChart($bars, array_column($a['years'], 'label'), true, $costs ? null : fn($v) => (string) (int) $v) ?>
  <p class="footnote"><?= $costs ? 'Estimated replacement cost per quarter. ' : 'Devices reaching end of life per quarter. ' ?>Devices already past end of life are counted in the current quarter. Lifespans: <?= e(implode(', ', array_map(fn($c, $l) => \Align\Lifecycle\Lifecycle::CLASSES[$c] . ' ' . $l . ' yrs', array_keys($a['policy']['lifespan']), $a['policy']['lifespan']))) ?>.</p>
</section>
<?php endif; ?>
<?php
// 2.42.0 "Coming up" (was Priorities): only what the Fleet at a glance tiles don't already count. Past end of life,
// unsupported OS and out of warranty (with "expiring soon" under it) are tiles; this lists what's next.
$coming = array_values(array_filter($a['issues'], fn($i) => in_array($i['key'], ['plan', 'os_soon', 'unplanned'], true)));
?>
<?php if (($priorities ?? true) && $coming): ?>
<section class="rsection avoid-break">
  <h3>Coming up</h3>
  <table class="rtable">
    <thead><tr><th>Finding</th><th>What it means</th><th class="num">Devices</th><?php if ($costs): ?><th class="num">Est. cost</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($coming as $i): ?>
      <tr><td class="name"><?= Ui::pill(['bad' => 'Now', 'warn' => 'Soon', 'muted' => 'Note'][$i['tone']], $i['tone']) ?> <?= e($i['title']) ?></td><td class="muted"><?= e($i['desc']) ?></td>
        <td class="num"><?= (int) $i['count'] ?></td><?php if ($costs): ?><td class="num"><?= $i['key'] === 'plan' && $i['cost'] ? money($i['cost']) : '—' ?></td><?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>
