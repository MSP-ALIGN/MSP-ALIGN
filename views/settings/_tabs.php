<?php
/**
 * The Settings pages' side list (2.55.0; a row of tabs before): grouped links, and a search over every single setting
 * (SettingsFind; app.js, data-settings-find). Beside the page on a wide screen, folded at the top on a smaller one.
 * @var string $tab (key of Menu::SETTINGS). Fixed links and labels, escaped.
 */
use Align\Workflow\Menu;
use Align\Workflow\SettingsFind;

$newer = \Align\System\Agent::updateAvailable();
$help = ['system' => 'backup', 'notifications' => 'email', 'api' => 'api', 'diagnostics' => 'diagnostics', 'checks' => 'health', 'signin' => 'signin'][$tab] ?? 'settings';
$ico = fn(string $i): string => str_contains($i, 'fab') ? $i : "fas $i";
?>
<h1 class="h3 mb-2"><i class="fas fa-gear text-secondary me-2"></i>Settings</h1>
<nav class="settings-nav" aria-label="Settings">
  <div class="settings-find" data-settings-find role="search">
    <input type="search" class="form-control form-control-sm" placeholder="Search settings" aria-label="Search settings" autocomplete="off" aria-controls="settings-found">
    <div class="visually-hidden" role="status" data-settings-count></div>
    <ul class="list-unstyled mb-0 mt-1" id="settings-found" hidden>
      <?php foreach (SettingsFind::all() as [$p, , $label, $words, $href]): ?><li hidden><a href="<?= e($href) ?>" data-words="<?= e(mb_strtolower($label . ' ' . $words . ' ' . Menu::SETTINGS[$p][1])) ?>"><?= e($label) ?><small><?= e(Menu::SETTINGS[$p][1]) ?></small></a></li><?php endforeach; ?>
      <li class="small text-muted px-2 py-1" data-settings-none hidden>No setting by that name. Connections are under <a href="/integrations">Integrations</a>, and welcome emails and onboarding links under <a href="/settings/onboarding">Welcome email &amp; guide</a>.</li>
    </ul>
  </div>
  <button type="button" class="btn btn-default btn-sm w-100 text-start d-xxl-none mt-2" data-bs-toggle="collapse" data-bs-target="#settings-pages" aria-expanded="false" aria-controls="settings-pages"><i class="<?= e($ico(Menu::SETTINGS[$tab][2])) ?> fa-fw me-1"></i><?= e(Menu::SETTINGS[$tab][1]) ?><?= $newer && $tab !== 'system' ? ' <span class="badge text-bg-info">update available</span>' : '' ?><i class="fas fa-angle-down float-end mt-1"></i></button>
  <div class="collapse d-xxl-block" id="settings-pages">
    <?php foreach (Menu::SETTINGS_GROUPS as $group => $keys): ?>
      <div class="settings-group" id="sg-<?= e(strtolower(strtok($group, ' '))) ?>"><?= e($group) ?></div>
      <ul class="nav flex-column" aria-labelledby="sg-<?= e(strtolower(strtok($group, ' '))) ?>">
        <?php foreach ($keys as $k): [$href, $label, $icon] = Menu::SETTINGS[$k]; ?>
          <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= e($href) ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><i class="<?= e($ico($icon)) ?> fa-fw me-2"></i><?= e($label) ?><?= $k === 'system' && $newer ? ' <span class="badge text-bg-info">new</span>' : '' ?></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endforeach; ?>
    <ul class="nav flex-column settings-more"><li class="nav-item"><a class="nav-link" href="/integrations"><i class="fas fa-plug fa-fw me-2"></i>Integrations</a></li>
      <li class="nav-item"><a class="nav-link" href="/help#guide-<?= e($help) ?>"><i class="fas fa-circle-question fa-fw me-2"></i>Help with this page</a></li></ul>
  </div>
</nav>
