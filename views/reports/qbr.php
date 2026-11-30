<?php
use Align\Reports\Ui;
use Align\View;

/**
 * Business review pack, in the order the meeting runs:
 *   1 Executive summary        where things stand, highlights, what's coming
 *   2 Service levels           how we did (look back)
 *   3 Assets & lifecycle       what you have: servers with hosts and VMs, network, computers
 *   4 Software & licensing     what you have: subscriptions and renewals
 *     Your vendors (2.10.0)    who they buy from and how to reach them
 *   5 Backup & recovery        is it protected
 *     Security (2.7.0)         Huntress, training and the security checks
 *   6 Compliance               is it secure and compliant
 *   7 Roadmap & projects       where we're going
 *   8 Technology budget        what it costs (this year, three years, dates to act on)
 *   9 Decisions & next steps   what we need from you, who to call, next meeting
 *   A Full inventory           appendix
 * @var array $client, $brand, $quarter, $opt, $provider, $people, $highlights
 * @var ?array $a, $r, $bd, $comp, $lic, $bk, $sla, $al (2.3.0 alignment, staff packs only), $ch (2.4.0 what changed),
 *   $hl (2.5.0 health headline: h, since), $sec (2.7.0 ReportData::security()), $ven (2.10.0 ReportData::vendors()),
 *   ?string $aiSummary (2.31.0 the saved executive summary as safe HTML from Summary::html(); staff packs only)
 *   ?string $alWriteup (2.32.0 the alignment review's write-up as safe HTML from Summary::html(); staff packs only)
 * @var callable $on  fn(section key): bool
 * 2.42.0 Each fact has one home: the executive summary is the overview (health headline, a few tiles, highlights) and
 * the sections hold the detail, so the pack no longer repeats itself. Left out of the pack (the standalone reports
 * keep them): the summary's "Coming up in the next six months" (the roadmap timeline's first two quarters), its "Need
 * action now" tile (the highlights say it), the compliance tile when the health headline shows that area, the health
 * headline's "Where to focus" line (the highlights again), Assets' Coming up table (the highlights; its "no in-service
 * date" and "OS support ending soon" notes stay in the standalone asset report) and
 * its replacement chart while the Roadmap or Budget section is on, and the Roadmap's money tiles and chart while the
 * Budget section is on. Proposed projects point to "Decisions needed" instead of repeating their description. With
 * an AI summary printed, the highlights become a one-line "At a glance" list.
 * Client-facing: everything shown is this one client's (the controller loaded it by its id) and escaped here or in
 * the section views. The executive summary uses only the sections switched on, like the rest of the pack (2.2.1).
 */
$costs = (bool) $opt['costs'];
$users = (bool) ($opt['users'] ?? true);
$clientLogo = client_logo_url($client);
$sections = [];
if (!empty($ch)) $sections['changes'] = 'Since our last review'; // 2.4.0: right after the summary
if (!empty($sla)) $sections['sla'] = 'Service levels';
if ($on('s_assets') && $a) $sections['assets'] = 'Assets & lifecycle';
if ($on('s_licensing') && $lic && $costs) $sections['licensing'] = 'Software & licensing'; // budget and licensing are all prices: left out when costs are off
if (!empty($ven)) $sections['vendors'] = 'Your vendors'; // 2.10.0 (costs only shown with costs on)
if ($bk) $sections['backup'] = 'Backup & recovery';
if (!empty($sec)) $sections['security'] = 'Security'; // 2.7.0
if ($on('s_compliance') && $comp && $comp['frameworks']) $sections['compliance'] = 'Compliance';
if (!empty($al)) $sections['alignment'] = 'Alignment with our standards'; // 2.3.0
if ($on('s_roadmap') && $r) $sections['roadmap'] = 'Roadmap & projects';
if ($on('s_budget') && $bd && $costs) $sections['budget'] = 'Technology budget';
$sumA = $on('s_assets') ? $a : null;
$sumBd = $on('s_budget') ? $bd : null;
$sumComp = $on('s_compliance') ? $comp : null;
$sumR = $on('s_roadmap') ? $r : null;
// Pending projects follow the Roadmap switch too (2.2.1): unticking it left their titles and prices in "Decisions"
$sections['people'] = !empty($sumR['pending']) ? 'Decisions & next steps' : 'Your team & next steps';
// 2.42.0 which money views the pack keeps: the budget owns the amounts; the roadmap's year tiles and the assets'
// replacement chart only when no section after them shows the same plan
$roadmapMoney = !isset($sections['budget']);
$assetsChart = !isset($sections['roadmap']) && !isset($sections['budget']);
$n = 1;
$numOf = [];
foreach ($sections as $k => $_) {
    $numOf[$k] = sprintf('%02d', ++$n);
}
?>
<!-- Cover -->
<div class="cover">
  <div class="cover-top">
    <?php if (\Align\Branding::anyLogo()): // 2.2.4: the light mode logo, else the dark mode one ?><img src="<?= e(\Align\Branding::lightLogoUrl()) ?>" alt="<?= e($brand['company']) ?>"><?php else: ?><b><?= e($brand['company']) ?></b><?php endif; ?>
    <span class="muted"><?= e(\Align\Fmt::date(time(), 'long')) ?></span>
  </div>
  <div class="cover-body">
    <?php if ($clientLogo): ?><img src="<?= e($clientLogo) ?>" alt="" class="cover-client-logo"><?php endif; ?>
    <div class="cover-kicker">Business review · <?= e($quarter['label']) ?></div>
    <h1>Technology Review<br>&amp; Plan</h1>
    <div class="cover-client"><?= e($client['name']) ?></div>
    <div class="cover-bar"></div>
    <div class="cover-meta">
      <div><span>Prepared for</span><?= e(empty($people['hidden']) && $client['contact_name'] ? $client['contact_name'] : $client['name']) ?></div>
      <div><span>Prepared by</span><?= e($brand['preparedBy'] ?: $brand['company']) ?></div>
      <div><span>Period</span><?= e($quarter['label']) ?> (<?= e($quarter['months']) ?>)</div>
    </div>
    <div class="toc">
      <div><span><b>01</b>Executive summary</span></div>
      <?php foreach ($sections as $k => $label): ?><div><span><b><?= $numOf[$k] ?></b><?= e($label) ?></span></div><?php endforeach; ?>
      <?php if (isset($sections['assets']) && $opt['inventory']): ?><div><span><b>A</b>Appendix: full inventory</span></div><?php endif; ?>
    </div>
  </div>
  <div class="cover-foot">
    <span><?= e($brand['company']) ?><?= $brand['phone'] ? ' · ' . e($brand['phone']) : '' ?><?= $brand['email'] ? ' · ' . e($brand['email']) : '' ?></span>
    <span>Confidential · prepared for <?= e($client['name']) ?></span>
  </div>
</div>

<!-- Executive summary -->
<section class="rsection page-break">
  <?= Ui::head('Executive summary', '01', $client['name']) ?>
  <p class="lede">Where your technology stands today, what's coming up, and the decisions we recommend for the next few quarters.</p>
  <?php if (!empty($aiSummary)): // 2.31.0 already escaped and limited to its own tags by Summary::html() ?>
    <div class="ai-summary"><?= $aiSummary ?></div>
  <?php endif; ?>
  <?php if (!empty($hl) && $hl['h']['score'] !== null): // 2.5.0 the health headline ?>
    <?= View::fetch('reports/sections/health', $hl + ['focus' => false]) // 2.42.0 the highlights below name what to fix ?>
  <?php endif; ?>
  <div class="kpi-row">
    <?php if ($sumA): $s = $sumA['summary']; $hp = $s['total'] ? (int) round($sumA['healthy'] / $s['total'] * 100) : 0; ?>
      <?= Ui::kpi($hp . '%', 'Devices healthy', $sumA['healthy'] . ' of ' . $s['total'] . ' within policy', $hp >= 80 ? 'ok' : ($hp >= 50 ? 'warn' : 'bad')) ?>
    <?php endif; ?>
    <?php if ($sumBd && $costs): ?><?= Ui::kpi(money($sumBd['yr']['total']), $sumBd['yr']['label'] . ' budget', money($sumBd['b']['runRate']) . '/mo recurring today', 'muted') ?><?php endif; ?>
    <?php // 2.42.0 the compliance tile only when the health headline doesn't already show the area's score
    // (the same test health.php uses to draw the area's bar: a score and a weight above 0)
    $cp = !empty($hl) && $hl['h']['score'] !== null ? ($hl['h']['pillars']['compliance'] ?? null) : null;
    $compInHead = $cp && $cp['score'] !== null && $cp['weight'] > 0; ?>
    <?php if ($sumComp && $sumComp['avg'] !== null && !$compInHead): ?><?= Ui::kpi($sumComp['avg'] . '%', 'Compliance', count($sumComp['frameworks']) . ' framework' . (count($sumComp['frameworks']) == 1 ? '' : 's'), $sumComp['avg'] >= 80 ? 'ok' : ($sumComp['avg'] >= 50 ? 'warn' : 'bad')) ?><?php endif; ?>
    <?php if ($sumR && (!$sumBd || !$costs || !$sumComp || $sumComp['avg'] === null || $compInHead)): // 2.42.0 also fills the compliance tile's place ?><?= Ui::kpi((string) count($sumR['active']), 'Active projects', count($sumR['pending']) . ' awaiting a decision', 'muted') ?><?php endif; ?>
  </div>

  <?php if (!empty($aiSummary)): // 2.42.0 the AI summary above already tells the story: the highlights as one line each ?>
  <h3>At a glance</h3>
  <ul class="glance">
    <?php foreach (array_slice($highlights, 0, 8) as $h): ?>
      <li class="t-<?= e($h['tone']) ?>"><?= e($h['title']) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php else: ?>
  <h3>Highlights</h3>
  <div class="callouts">
    <?php foreach (array_slice($highlights, 0, 8) as $h): // 2.42.0 eight (was six): the summary no longer has the six-month table ?>
      <div class="callout t-<?= e($h['tone']) ?>"><b><?= e($h['title']) ?></b><span><?= e($h['text']) ?></span></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <?php // 2.42.0 "Coming up in the next six months" left out: it was the first two quarters of the roadmap timeline ?>

</section>

<?php if (isset($sections['changes'])): ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/changes', ['ch' => $ch, 'client' => $client, 'costs' => $costs, 'num' => $numOf['changes']]) ?>
<?php endif; ?>

<?php if (isset($sections['sla'])): ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/sla', ['s' => $sla, 'num' => $numOf['sla'], 'missed' => !empty($opt['missed'])]) ?>
<?php endif; ?>

<?php if (isset($sections['assets'])): ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/assets_overview', ['a' => $a, 'costs' => $costs, 'users' => $users, 'num' => $numOf['assets']]) ?>
<?php if ($assetsChart): // 2.42.0 the Coming up table is left out (the highlights say it); the chart only without Roadmap and Budget ?>
<?= View::fetch('reports/sections/assets_plan', ['a' => $a, 'costs' => $costs, 'priorities' => false]) ?>
<?php endif; ?>
<?= View::fetch('reports/sections/assets_attention', ['a' => $a, 'costs' => $costs, 'users' => $users, 'limit' => 12, 'moreNote' => $opt['inventory'] ? 'Every device is listed in the inventory at the end.' : 'Ask us for the full asset report.']) ?>
<?php endif; ?>

<?php if (isset($sections['licensing'])): ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/licensing', ['l' => $lic, 'num' => $numOf['licensing']]) ?>
<?php endif; ?>

<?php if (isset($sections['vendors'])): // 2.10.0 ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/vendors', ['v' => $ven, 'num' => $numOf['vendors'], 'costs' => $costs]) ?>
<?php endif; ?>

<?php if (isset($sections['backup'])): ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/backup', ['b' => $bk, 'num' => $numOf['backup'], 'details' => true, 'machines' => true, 'limit' => 15]) ?>
<?php endif; ?>

<?php if (isset($sections['security'])): // 2.7.0 ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/security', ['s' => $sec, 'num' => $numOf['security']]) ?>
<?php endif; ?>

<?php if (isset($sections['compliance'])): ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/compliance', ['c' => $comp, 'num' => $numOf['compliance']]) ?>
<?php endif; ?>

<?php if (isset($sections['alignment'])): ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/alignment', ['al' => $al, 'num' => $numOf['alignment'], 'company' => $provider['company'], 'client' => $client, 'writeup' => $alWriteup ?? null]) ?>
<?php endif; ?>

<?php if (isset($sections['roadmap'])): ?>
<div class="page-break"></div>
<?php if ($roadmapMoney): // 2.42.0 the three-year money tiles and chart only when the Budget section doesn't follow ?>
<?= View::fetch('reports/sections/roadmap_overview', ['r' => $r, 'costs' => $costs, 'num' => $numOf['roadmap']]) ?>
<?php endif; ?>
<?= View::fetch('reports/sections/roadmap_timeline', ['r' => $r, 'costs' => $costs, 'num' => $roadmapMoney ? null : $numOf['roadmap']]) ?>
<?= View::fetch('reports/sections/roadmap_projects', ['r' => $r, 'costs' => $costs, 'notes' => (bool) $opt['notes'],
    'decisionRef' => !empty($sumR['pending']) ? $numOf['people'] : null]) // 2.42.0 proposed projects point to "Decisions needed" ?>
<?php endif; ?>

<?php if (isset($sections['budget'])): ?>
<div class="page-break"></div>
<?= View::fetch('reports/sections/budget_overview', ['bd' => $bd, 'num' => $numOf['budget']]) ?>
<?= View::fetch('reports/sections/budget_outlook', ['bd' => $bd, 'notes' => (bool) $opt['notes']]) ?>
<?= View::fetch('reports/sections/budget_contracts', ['bd' => $bd]) ?>
<?php endif; ?>

<div class="page-break"></div>
<?= View::fetch('reports/sections/people', ['p' => $people, 'provider' => $provider, 'num' => $numOf['people'], 'pending' => $sumR['pending'] ?? [], 'costs' => $costs, 'notes' => (bool) $opt['notes']]) ?>

<?php if (isset($sections['assets']) && $opt['inventory']): ?>
<?= View::fetch('reports/sections/assets_inventory', ['a' => $a, 'costs' => $costs, 'users' => $users, 'num' => 'A']) ?>
<?php endif; ?>
