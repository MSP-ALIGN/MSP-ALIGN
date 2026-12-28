<?php
/**
 * 2.51.0 The client in the top bar: its name opens the client switcher (a plain link to its overview without
 * JavaScript), and next to it the client's actions, on every page but the overview, whose card has them. The windows
 * the actions open are in client_header.php. @var array $client; string $clientNav
 */
use Align\Auth;

$cid = (int) $client['id'];
$psaUrl = !empty($client['psa_id']) ? \Align\Providers\Providers::psaLink('client', $client['psa_id']) : null;
// The office's number and the contact's own, each named (and once, when they're the same)
$phones = array_unique(array_filter(['Office' => (string) ($client['main_phone'] ?? ''), 'Direct' => (string) ($client['contact_phone'] ?? ''), 'Mobile' => (string) ($client['contact_mobile'] ?? '')], fn($n) => $n !== ''));
$tech = Auth::can('tech');
?>
<a href="/clients/<?= $cid ?>" class="client-switch" id="client-switch" data-quick-open="clients" role="button" aria-haspopup="dialog" title="Switch client"><span class="visually-hidden">Switch client, now </span><span class="client-switch-name"><?= e($client['name']) ?></span><i class="fas fa-angle-down ms-2" aria-hidden="true"></i></a>
<?php if ($clientNav !== 'overview'): ?>
<div class="dropdown">
  <button class="nav-link border-0 bg-transparent px-2 ms-1" data-bs-toggle="dropdown" aria-expanded="false" id="client-actions" title="Client actions" aria-label="Client actions"><i class="fas fa-ellipsis"></i></button>
  <div class="dropdown-menu" aria-labelledby="client-actions">
    <?php if (!empty($client['contact_name']) || !empty($client['contact_email']) || $phones): ?>
      <div class="dropdown-item-text small" id="client-contact">
        <?php if (!empty($client['contact_name'])): ?><div class="fw-semibold"><?= e($client['contact_name']) ?></div><?php endif; ?>
        <?php if (!empty($client['contact_title'])): ?><div class="text-muted"><?= e($client['contact_title']) ?></div><?php endif; ?>
        <?php foreach ($phones as $label => $n): ?><div class="text-nowrap"><span class="text-muted"><?= e($label) ?></span> <a href="tel:<?= e(preg_replace('/[^\d+]/', '', $n)) ?>"><?= e($n) ?></a></div><?php endforeach; ?>
        <?php if (!empty($client['contact_email'])): ?><div class="text-break"><a href="mailto:<?= e($client['contact_email']) ?>"><?= e($client['contact_email']) ?></a></div><?php endif; ?>
      </div>
      <div class="dropdown-divider"></div>
    <?php endif; ?>
    <?php if ($tech): ?><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modal-meeting"><i class="fas fa-fw fa-handshake me-2"></i>Schedule meeting</a><?php endif; ?>
    <?php if ($tech): // 2.52.0 ?><a class="dropdown-item" href="/todo?who=all&amp;client=<?= $cid ?>"><i class="fas fa-fw fa-list-check me-2"></i>To do for this client</a><?php endif; ?>
    <a class="dropdown-item" href="/clients/<?= $cid ?>/report/qbr" target="_blank"><i class="fas fa-fw fa-book-open me-2"></i>Business review pack (QBR)</a>
    <a class="dropdown-item" href="/clients/<?= $cid ?>/reports"><i class="fas fa-fw fa-print me-2"></i>All reports…</a>
    <?php if ($psaUrl): ?><a class="dropdown-item" href="<?= e($psaUrl) ?>" target="_blank" rel="noopener"><i class="fas fa-fw fa-up-right-from-square me-2"></i>Open in <?= e(psa_name()) ?></a><?php endif; ?>
    <?php if ($tech): ?>
      <div class="dropdown-divider"></div>
      <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modal-client"><i class="fas fa-fw fa-pen me-2"></i>Edit client</a>
      <?php if (empty($client['planning_excluded'])): ?><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#modal-exclude"><i class="fas fa-fw fa-eye-slash me-2"></i>Remove from planning…</a><?php endif; ?>
      <?php if (($client['source'] ?? '') === 'manual' && Auth::can('admin')): ?><a class="dropdown-item text-danger" href="#" data-bs-toggle="modal" data-bs-target="#modal-delete-client"><i class="fas fa-fw fa-trash me-2"></i>Delete client…</a><?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
