<?php
/** Settings sub-navigation (fixed links and labels). @var string $tab */
$tabs = \Align\Workflow\Menu::SETTINGS; // 2.51.0 shared with Find anything
$newer = \Align\System\Agent::updateAvailable();
?>
<h1 class="h3 mb-2"><i class="fas fa-gear text-secondary me-2"></i>Settings</h1>
<ul class="nav nav-tabs settings-tabs mb-3" role="tablist">
  <?php foreach ($tabs as $k => [$href, $label, $icon]): ?>
    <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= $href ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><i class="<?= str_contains($icon, 'fab') ? $icon : 'fas ' . $icon ?> fa-fw me-1"></i><?= e($label) ?><?= $k === 'system' && $newer ? ' <span class="badge text-bg-info">new</span>' : '' ?></a></li>
  <?php endforeach; ?>
  <li class="nav-item ms-auto"><a class="nav-link" href="/integrations" title="Integrations"><i class="fas fa-plug fa-fw"></i><span class="d-none d-xxl-inline ms-1">Integrations</span><span class="visually-hidden">Integrations</span></a></li>
  <li class="nav-item"><a class="nav-link" href="/help#guide-<?= ['system' => 'backup', 'notifications' => 'email', 'api' => 'api', 'diagnostics' => 'diagnostics', 'checks' => 'health', 'signin' => 'signin'][$tab] ?? 'settings' ?>" title="Help"><i class="fas fa-circle-question"></i><span class="visually-hidden">Help</span></a></li>
</ul>
