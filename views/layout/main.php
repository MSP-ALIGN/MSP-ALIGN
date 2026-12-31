<?php
/**
 * The staff layout: top bar, menu, flash messages, banners and $content (the page, already rendered and escaped).
 * Vars: $title, $content; optional $nav, $client (sets the client menu), $clientNav, $refresh, $calendar, $editor,
 * $contractsJs, $modalClients, $noMeetingModal.
 *
 * Security: everything printed from data is escaped with e(): the app and company names, user names and emails,
 * client names, flash messages and badges (badge counts are cast to int). The brand colour CSS comes from
 * Branding::css(), which only prints a validated #rrggbb. The source link is http(s) only (LegalController::
 * sourceUrl). Hrefs are fixed paths or built from integer ids. Menu items are filtered by role here only for
 * display: every route checks its own role.
 */
use Align\Auth;

$u = Auth::user();
// Counts, problem badges and the meeting form's client and staff lists only once sign-in is complete: not while a
// temporary password or 2FA set-up is pending (those users can only reach /account) (1.45)
$ready = $u && !$u['must_change_password'] && $u['totp_enabled'];
$nav = $nav ?? '';
$client = $client ?? null;
$clientNav = $clientNav ?? '';
$v = e(APP_VERSION);

$todoCount = $ready && Auth::can('tech') ? \Align\Workflow\WorkList::badge($u) : 0; // 2.52.0 this person's own work
// Global menu (1.42), grouped by the vCIO workflow: know the clients -> plan -> meet and report -> stay compliant;
// setup tools live under Administration (2.35.0: the user menu) as pages with tabs (Integrations, People).
$isAdmin = $ready && Auth::can('admin');
$adminTabs = \Align\Workflow\Todo::adminTabs();
$navSections = \Align\Workflow\Menu::main($ready, $todoCount); // 2.51.0 shared with Find anything
// 2.35.0 The setup tools (Integrations, Libraries, Staff & portal users, Settings, Audit log) are the Administration area:
// opened from the user menu, with its own sidebar on its pages (Todo::adminSections, only what this role may open)
$adminSections = $ready ? \Align\Workflow\Todo::adminSections() : [];
$adminProblems = array_sum(array_map(fn($i) => is_int($i[5]) ? $i[5] : 0, $adminSections)); // integrations in an error state
$adminBadge = $adminProblems ? (string) $adminProblems : (array_filter($adminSections, fn($i) => is_string($i[5]) && $i[5] !== '') ? 'new' : ''); // or an update
// Pages that belong to a menu item with tabs (their own nav key picks the tab)
$navGroup = ['mapping' => 'integrations', 'hosted-backups' => 'integrations', 'sync' => 'integrations', 'users' => 'people', 'portal-users' => 'people', 'unassigned' => 'devices',
    'contract-templates' => 'contracts', 'welcome' => 'newclients', 'renewals' => 'licenses', 'vendors' => 'libraries', 'standards' => 'libraries'];
$tabKey = $nav;
$nav = $navGroup[$nav] ?? $nav;
$inAdmin = $ready && in_array($nav, ['admin', ...array_column($adminSections, 0)], true); // 2.35.0 an Administration page
// Client menu in workflow order: what they have -> the plan -> compliance -> meetings -> setup (2.55.0: six areas)
$cidM = $client ? (int) $client['id'] : 0;
$clientAreas = $client ? \Align\Workflow\Menu::clientAreas($client) : [];
$item = function (array $i, string $active) {
    [$key, $href, $label, $icon] = $i;
    $badge = !empty($i[5]) ? ' <span class="nav-badge badge text-bg-' . (is_string($i[5]) ? 'info' : 'warning') . ' me-2">' . (is_string($i[5]) ? e($i[5]) : (int) $i[5]) . '</span>' : '';
    return '<li class="nav-item"><a href="' . e($href) . '" class="nav-link' . ($active === $key ? ' active' : '') . '"' . ($active === $key ? ' aria-current="page"' : '') . '>'
        . '<i class="nav-icon fas fa-fw ' . e($icon) . '"></i><p>' . e($label) . $badge . '</p></a></li>';
};
// Light / dark (1.43): each user picks under Account; "auto" follows the computer (set before the page draws)
$theme = in_array($u['theme'] ?? 'auto', ['light', 'dark'], true) ? $u['theme'] : 'auto';
?><!doctype html>
<html lang="en" data-bs-theme="<?= $theme === 'dark' ? 'dark' : 'light' ?>" data-theme-pref="<?= e($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script src="/assets/theme.js?v=<?= $v ?>"></script>
<?php if (!empty($refresh)): ?><meta http-equiv="refresh" content="5"><?php endif; ?>
<?php if ($u): ?><meta name="align-idle" content="<?= \Align\Security::idleSeconds() ?>" data-ping="/session/ping" data-logout="/logout" data-login="/login" data-csrf="<?= e(csrf_token()) ?>"><?php endif; ?>
<title><?= \Align\Staging::on() ? '[TEST] ' : '' ?><?= e($title ?? '') ?> | <?= e(\Align\Branding::name()) ?></title>
<link rel="icon" href="<?= e(\Align\Branding::faviconUrl()) ?>"><?php // the browser icon (2.5.1; the built-in mark when none is uploaded) ?>
<link rel="stylesheet" href="/vendor/fontawesome/css/all.min.css?v=<?= $v ?>">
<link rel="stylesheet" href="/vendor/adminlte/adminlte.min.css?v=<?= $v ?>">
<link rel="stylesheet" href="/assets/app.css?v=<?= $v ?>">
<script src="/vendor/bootstrap/bootstrap.bundle.min.js?v=<?= $v ?>" defer></script>
<script src="/vendor/adminlte/adminlte.min.js?v=<?= $v ?>" defer></script>
<?php if (!empty($calendar)): ?><script src="/vendor/fullcalendar/index.global.min.js?v=<?= $v ?>" defer></script><?php endif; ?>
<?php if (!empty($editor)): ?><link rel="stylesheet" href="/vendor/quill/quill.snow.css?v=<?= $v ?>"><script src="/vendor/quill/quill.js?v=<?= $v ?>" defer></script><script src="/assets/docs.js?v=<?= $v ?>" defer></script><?php endif; ?>
<script src="/assets/app.js?v=<?= $v ?>" defer></script>
<?php if (!empty($checklistJs)): // 2.57.0 ?><script src="/assets/checklist.js?v=<?= $v ?>" defer></script><?php endif; ?>
<?php if (!empty($contractsJs)): ?><script src="/assets/pdfview.js?v=<?= $v ?>" defer></script><script src="/assets/contracts.js?v=<?= $v ?>" defer></script><?php endif; ?>
<?php if (!empty($pdfJs) && empty($contractsJs)): // 2.20.0 an uploaded PDF document, painted by PDF.js ?><script src="/assets/pdfview.js?v=<?= $v ?>" defer></script><?php endif; ?>
<?php if ($brandCss = \Align\Branding::css()): ?><style><?= $brandCss ?></style><?php endif; ?>
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-mini app-staff<?= \Align\Staging::on() ? ' is-staging' : '' ?>" data-fmt="<?= e(json_encode(\Align\Fmt::forJs(), JSON_UNESCAPED_UNICODE)) ?>">
<div class="app-wrapper">

  <nav class="app-header navbar navbar-expand">
    <div class="container-fluid">
      <ul class="navbar-nav">
        <li class="nav-item"><a class="nav-link" data-lte-toggle="sidebar" href="#" role="button" aria-label="Toggle menu"><i class="fas fa-bars"></i></a></li>
        <?php if ($client && $ready): // 2.51.0 which client, and a way to the same page of another one; its actions are next to it ?>
          <li class="nav-item d-flex align-items-center min-w-0"><?= \Align\View::fetch('partials/client_menu', ['client' => $client, 'clientNav' => $clientNav]) ?></li>
        <?php endif; ?>
      </ul>
      <?php // 2.51.0 Find anything (Ctrl K): a click opens it; without it (or from the keyboard) this is still the search form ?>
      <a class="nav-link d-flex align-items-center d-md-none px-2 ms-auto" href="/search" aria-label="Search" title="Search" data-quick-open><i class="fas fa-search"></i></a>
      <form class="d-none d-md-flex ms-2 app-search" action="/search" method="get" role="search">
        <div class="input-group input-group-sm navbar-search-wide">
          <span class="input-group-text"><i class="fas fa-search"></i></span>
          <input class="form-control" type="search" name="q" placeholder="Find anything" aria-label="Search" data-quick-open autocomplete="off" value="<?= e($nav === 'search' || $nav === 'clients' ? query('q') : '') ?>">
          <span class="input-group-text app-search-key d-none d-lg-inline-flex"><kbd data-quick-key>Ctrl K</kbd></span>
        </div>
      </form>
      <ul class="navbar-nav ms-md-auto align-items-center">
        <?php if ($ready && Auth::can('tech')): // (the meeting form it opens is only on the page once sign-in is complete) ?>
          <li class="nav-item dropdown">
            <a class="nav-link" data-bs-toggle="dropdown" href="#" title="Create" aria-label="Create"><i class="fas fa-plus"></i></a>
            <div class="dropdown-menu dropdown-menu-end">
              <a href="#" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modal-meeting"><i class="fas fa-fw fa-handshake me-2"></i>Schedule meeting</a>
              <a href="/todo?add=1<?= $client ? '&amp;client=' . (int) $client['id'] : '' ?>" class="dropdown-item"><i class="fas fa-fw fa-square-check me-2"></i>Add action item</a>
              <a href="/documents/add<?= $client ? '?client=' . (int) $client['id'] : '' ?>" class="dropdown-item"><i class="fas fa-fw fa-file-lines me-2"></i>Add document</a>
              <a href="/clients?add=1" class="dropdown-item"><i class="fas fa-fw fa-user-plus me-2"></i>New client</a>
              <?php if ($client): ?><a href="/clients/<?= (int) $client['id'] ?>/devices?add=1" class="dropdown-item"><i class="fas fa-fw fa-desktop me-2"></i>Add device to <?= e($client['name']) ?></a><?php endif; ?>
            </div>
          </li>
        <?php endif; ?>
        <?php $aiSum = null;
        if ($ready && Auth::can('tech')) { // 2.59.0 what runs in the background for me; app.js follows it. 2.60.0 where AI is off, only once there is something
          try { $aiSum = \Align\Ai\Jobs::summary((int) Auth::id()); } catch (\PDOException) { $aiSum = ['busy' => 0, 'fresh' => 0, 'jobs' => []]; } // (before migration 117)
        }
        if ($aiSum && ($aiSum['jobs'] || \Align\Ai\Ai::enabled())): ?>
          <li class="nav-item dropdown" id="ai-menu" data-ai-summary="<?= e(json_encode($aiSum, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
            <a class="nav-link position-relative" data-bs-toggle="dropdown" href="/ai/jobs" role="button" aria-expanded="false" title="Background work" aria-label="Background work"><i class="fas fa-wand-magic-sparkles"></i><span class="navbar-badge badge d-none" data-ai-badge></span></a>
            <div class="dropdown-menu dropdown-menu-end ai-menu"><div data-ai-list></div><div class="dropdown-divider"></div><a class="dropdown-item" href="/ai/jobs">All background work</a></div>
          </li>
        <?php endif; ?>
        <?php if ($ready && ($fbOn = \Align\Feedback\Feedback::enabled())): // 2.27.0 Feedback: bug reports and feature requests; admins see how many are new (2.27.1: once turned on in Settings)
          try { $fbNew = $isAdmin ? \Align\Feedback\Feedback::newCount() : 0; } catch (\PDOException) { $fbNew = 0; } // (before migration 086 has run) ?>
          <li class="nav-item dropdown">
            <a class="nav-link position-relative" data-bs-toggle="dropdown" href="#" role="button" aria-expanded="false" title="Feedback: report a bug or request a feature" aria-label="Feedback<?= $fbNew ? ', ' . (int) $fbNew . ' new' : '' ?>" id="feedback-menu">
              <i class="fas fa-comment-dots"></i><?php if ($fbNew): ?><span class="navbar-badge badge text-bg-warning" id="feedback-badge"><?= (int) $fbNew ?></span><?php endif; ?>
            </a>
            <div class="dropdown-menu dropdown-menu-end">
              <a href="#" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modal-feedback" data-feedback-kind="bug"><i class="fas fa-fw fa-bug me-2"></i>Report a bug</a>
              <a href="#" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modal-feedback" data-feedback-kind="feature"><i class="fas fa-fw fa-lightbulb me-2"></i>Request a feature</a>
              <div class="dropdown-divider"></div>
              <a href="/feedback" class="dropdown-item d-flex align-items-center"><i class="fas fa-fw fa-list me-2"></i>All feedback<?php if ($fbNew): ?><span class="badge text-bg-warning ms-auto ps-2"><?= (int) $fbNew ?> new</span><?php endif; ?></a>
            </div>
          </li>
        <?php endif; ?>
        <li class="nav-item d-none d-sm-block"><a class="nav-link" href="/help" title="Help &amp; how-to" aria-label="Help"><i class="fas fa-circle-question"></i></a></li>
        <li class="nav-item dropdown user-menu">
          <a href="#" class="nav-link dropdown-toggle d-flex align-items-center" data-bs-toggle="dropdown">
            <span class="position-relative d-inline-flex"><?= user_avatar($u ?? [], 'user-initials') ?><?php if ($adminBadge !== ''): // 2.35.0 something in Administration needs a look ?><span class="position-absolute top-0 start-100 translate-middle p-1 bg-warning border border-light rounded-circle" title="Administration needs a look"><span class="visually-hidden">Administration needs a look</span></span><?php endif; ?></span>
            <span class="d-none d-md-inline ms-2"><?= e($u['name'] ?? '') ?></span>
          </a>
          <div class="dropdown-menu dropdown-menu-end">
            <span class="dropdown-item-text small text-muted"><?= e($u['email'] ?? '') ?> · <?= e($u['role'] ?? '') ?></span>
            <?php if ($adminSections): // 2.35.0 the Administration area, for what this role may open ?>
              <a href="/admin" class="dropdown-item d-flex align-items-center<?= $inAdmin ? ' active' : '' ?>" id="menu-administration"><i class="fas fa-fw fa-screwdriver-wrench me-2"></i>Administration<?php if ($adminBadge !== ''): ?><span class="badge text-bg-<?= $adminProblems ? 'warning' : 'info' ?> ms-auto ps-2"><?= e($adminBadge) ?></span><?php endif; ?></a>
            <?php endif; ?>
            <a href="/help" class="dropdown-item"><i class="fas fa-fw fa-circle-info me-2"></i>Help &amp; how-to</a>
            <div class="dropdown-divider"></div>
            <a href="/account" class="dropdown-item"><i class="fas fa-fw fa-user-gear me-2"></i>Account &amp; 2FA</a>
            <a href="/account#appearance" class="dropdown-item"><i class="fas fa-fw fa-circle-half-stroke me-2"></i>Light or dark</a>
            <form method="post" action="/logout"><?= csrf_field() ?><button class="dropdown-item"><i class="fas fa-fw fa-right-from-bracket me-2"></i>Sign out</button></form>
          </div>
        </li>
      </ul>
    </div>
  </nav>

  <aside class="app-sidebar shadow<?= \Align\Branding::sidebar() === 'light' ? ' sidebar-light' : '' ?>" data-bs-theme="<?= \Align\Branding::sidebar() === 'light' ? 'light' : 'dark' ?>">
    <div class="sidebar-brand">
      <a href="/" class="brand-link<?= \Align\Branding::logoOnly() ? ' brand-logo-only' : '' ?>" title="<?= e(\Align\Branding::name()) ?>">
        <img src="<?= e(\Align\Branding::menuLogoUrl()) ?>" alt="<?= e(\Align\Branding::name()) ?>" class="brand-image<?= \Align\Branding::anyLogo() ? '' : ' is-builtin' ?>"><?php // built-in mark: on a white tile (2.2.2) ?>
        <?php if (!\Align\Branding::logoOnly()): ?><span class="brand-text fw-semibold"><?= e(\Align\Branding::name()) ?></span><?php endif; ?>
      </a>
    </div>
    <div class="sidebar-wrapper">
      <nav class="mt-2" aria-label="Main menu">
        <ul class="nav sidebar-menu flex-column" data-lte-toggle="treeview" data-accordion="<?= $client ? 'true' : 'false' ?>">
          <?php if ($client): ?>
            <li class="nav-item"><a href="/clients" class="nav-link"><i class="nav-icon fas fa-fw fa-arrow-left"></i><p>All clients</p></a></li>
            <li class="nav-item sidebar-client">
              <a href="/clients/<?= (int) $client['id'] ?>" class="sidebar-client-card" title="<?= e($client['name']) ?>">
                <span class="sidebar-client-badge"><?php if ($clientLogo = client_logo_url($client)): ?><img src="<?= e($clientLogo) ?>" alt=""><?php else: ?><?= e(initials($client['name'])) ?><?php endif; ?></span>
                <span class="sidebar-client-text"><span class="sidebar-client-label">Client</span><span class="sidebar-client-name"><?= e($client['name']) ?></span></span>
              </a>
            </li>
            <?php // 2.55.0 Six areas: one page is a link, more open (one area at a time, AdminLTE's treeview); the page's own is open
            foreach ($clientAreas as $area => [$aLabel, $aIcon, $pages]):
                if (count($pages) === 1) { echo $item($pages[0], $clientNav); continue; }
                $here = in_array($clientNav, array_column($pages, 0), true);
                $flags = array_values(array_filter(array_column($pages, 5), fn($b) => !empty($b))); // the only one: an onboarding under way (Setup), shown while the area is closed ?>
              <li class="nav-item nav-area<?= $here ? ' menu-open is-here' : '' ?>" data-area="<?= e($area) ?>">
                <button type="button" class="nav-link" title="<?= e($aLabel) ?>" aria-label="<?= e($aLabel . ($flags ? ', onboarding under way' : '')) ?>" aria-expanded="<?= $here ? 'true' : 'false' ?>" aria-controls="area-<?= e($area) ?>"><i class="nav-icon fas fa-fw <?= e($aIcon) ?>"></i><p><?= e($aLabel) ?><?php if ($flags): ?> <span class="nav-badge badge text-bg-info me-4 nav-area-badge">onboarding</span><?php endif; ?><i class="nav-arrow fas fa-angle-right"></i></p></button>
                <ul class="nav nav-treeview" id="area-<?= e($area) ?>"><?php foreach ($pages as $i) echo $item($i, $clientNav); ?></ul>
              </li>
            <?php endforeach; ?>
            <li class="nav-item mt-2">
              <a href="#" class="nav-link"><i class="nav-icon fas fa-fw fa-grip"></i><p>All tools<?= $todoCount ? ' <span class="nav-badge badge text-bg-warning me-4" title="To do">' . (int) $todoCount . '</span>' : '' ?><i class="nav-arrow fas fa-angle-right"></i></p></a>
              <ul class="nav nav-treeview">
                <?php foreach ($navSections as $sec => $items) foreach ($items as $i) if (Auth::can($i[4]) && $i[0] !== 'clients') echo $item($i, ''); ?>
              </ul>
            </li>
          <?php elseif ($inAdmin): // 2.35.0 the Administration area's own menu ?>
            <li class="nav-item"><a href="/" class="nav-link"><i class="nav-icon fas fa-fw fa-arrow-left"></i><p>Back to <?= e(\Align\Branding::name()) ?></p></a></li>
            <li class="nav-header">ADMINISTRATION</li>
            <?= $item(['admin', '/admin', 'Overview', 'fa-screwdriver-wrench'], $nav) ?>
            <?php foreach ($adminSections as $i) echo $item($i, $nav); ?>
          <?php else: ?>
            <?php foreach ($navSections as $sec => $items):
                $visible = array_filter($items, fn($i) => Auth::can($i[4]));
                if (!$visible) continue;
                if (trim($sec) !== '') echo '<li class="nav-header">' . e($sec) . '</li>';
                foreach ($visible as $i) echo $item($i, $nav);
            endforeach; ?>
          <?php endif; ?>
        </ul>
      </nav>
    </div>
  </aside>

  <main class="app-main">
    <div class="app-content">
      <div class="container-fluid pt-3 pb-4">
        <?php if (\Align\Staging::on()): ?>
          <div class="alert alert-warning py-2 mb-3" role="status"><i class="fas fa-flask me-2"></i><b>Test server.</b> Changes here don't reach
            <?= e(\Align\Providers\Providers::psaName()) ?> or anyone's inbox: email goes <?= \Align\Staging::mailTo() ? 'only to ' . e((string) \Align\Staging::mailTo()) : 'nowhere' ?>, and the client portal and API are off.</div>
        <?php endif; ?>
        <?php if ($u && \Align\Demo\Demo::loaded()): ?>
          <div class="alert alert-light border py-2 mb-3 d-flex flex-wrap align-items-center" role="status"><i class="fas fa-flask text-warning me-2"></i>
            <span class="me-auto"><b>Demo data.</b> The demo clients are made up. Remove them before adding real clients or connecting your PSA, RMM or backups.</span>
            <?php if (\Align\Auth::can('admin')): ?><a class="btn btn-xs btn-default" href="/settings/diagnostics#demo-data">Demo data settings</a><?php endif; ?></div>
        <?php endif; ?>
        <?php foreach (take_flashes() as $f): $t = ['success' => 'success', 'error' => 'danger', 'info' => 'info', 'warning' => 'warning'][$f['type']] ?? 'info'; ?>
          <div class="alert alert-<?= $t ?> alert-dismissible fade show">
            <i class="fas fa-<?= $t === 'success' ? 'check' : ($t === 'danger' || $t === 'warning' ? 'exclamation-triangle' : 'info-circle') ?> me-2"></i><?= e($f['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
          </div>
        <?php endforeach; ?>
        <?php if (!str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/settings') && $isAdmin && ($upd = \Align\System\Agent::updateAvailable())): // not before 2FA is set up, like the menu badge ?>
          <div class="alert alert-info py-2 d-flex align-items-center flex-wrap" role="status">
            <i class="fas fa-circle-arrow-up me-2"></i>
            <span class="me-3">MSP Align <b><?= e($upd['latest']) ?></b> is available. You have <?= $v ?>.</span>
            <a class="btn btn-sm btn-light ms-auto" href="/settings/system">See what's new and update</a>
          </div>
        <?php endif; ?>
        <?php if (isset($adminTabs[$nav])):
            $tabs = array_filter($adminTabs[$nav], fn($t) => Auth::can($t['role'])); if (count($tabs) > 1): ?>
          <ul class="nav nav-tabs group-tabs mb-3">
            <?php foreach ($tabs as $k => $t): ?><li class="nav-item"><a class="nav-link<?= $k === $tabKey ? ' active' : '' ?>" href="<?= e($t['href']) ?>"><i class="fas <?= e($t['icon']) ?> me-1"></i><?= e($t['label']) ?><?= !empty($t['badge']) ? ' <span class="badge text-bg-warning">' . (int) $t['badge'] . '</span>' : '' ?></a></li><?php endforeach; ?>
          </ul>
        <?php endif; endif; ?>
        <?= $content ?>
      </div>
    </div>
  </main>

  <footer class="app-footer small">
    <span class="text-muted"><?= e(\Align\Branding::name()) ?> v<?= $v ?><?= \Align\Settings::get('company_name') ? ' · ' . e(\Align\Settings::get('company_name')) : '' ?></span>
    <span class="float-end"><a href="/terms" class="text-muted">Terms of use</a> · <a href="/license" class="text-muted">License</a> · <a href="<?= e(\Align\Controllers\LegalController::sourceUrl()) ?>" class="text-muted" target="_blank" rel="noopener">Source</a></span>
  </footer>
</div>
<?php if ($ready): // 2.51.0 ?><?= \Align\View::fetch('partials/quick_find', ['client' => $client, 'clientNav' => $clientNav]) ?><?php endif; ?>
<?php if ($ready && !empty($fbOn)): // 2.27.0 ?><?= \Align\View::fetch('partials/feedback_modal', []) ?><?php endif; ?>
<?php if ($ready && Auth::can('tech') && empty($noMeetingModal)): ?>
  <?= \Align\View::fetch('partials/meeting_modal', [
      'modalClients' => $modalClients ?? \Align\DB::all('SELECT id, name FROM clients WHERE is_archived = 0 AND planning_excluded = 0 ORDER BY name'),
      'modalUsers' => \Align\Controllers\ClientController::users(),
      'presetClient' => $client['id'] ?? null,
  ]) ?>
<?php endif; ?>
</body>
</html>
