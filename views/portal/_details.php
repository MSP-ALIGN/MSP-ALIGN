<?php
/**
 * 2.44.0 "Details for your policies" on the client portal home: answers for documents the MSP sent to this portal
 * user's own address (Docs\ClientFields::forPortalUser: their client, their email, open, link live).
 * @var array $detailsWaiting (id, n unanswered, sent_at, expires_at). Escaped; the button goes to
 * PortalController::details, which checks the request is this user's own before redirecting to its private link.
 */
if (empty($detailsWaiting)) {
    return;
}
?>
<div class="card card-outline card-info" id="portal-details">
  <div class="card-header py-2"><h3 class="card-title mt-1"><i class="fas fa-fw fa-list-check text-info me-2"></i>Details for your policies</h3></div>
  <ul class="list-group list-group-flush">
    <?php foreach ($detailsWaiting as $w): ?>
      <li class="list-group-item py-2 d-flex flex-wrap align-items-center gap-2">
        <div class="me-auto"><b><?= (int) $w['n'] ?> <?= $w['n'] === 1 ? 'detail' : 'details' ?> to check</b><div class="small text-muted">Sent <?= e(fmt_date($w['sent_at'])) ?> · answer by <?= e(fmt_date($w['expires_at'])) ?></div></div>
        <a href="/portal/details-open/<?= (int) $w['id'] ?>" class="btn btn-sm btn-info"><i class="fas fa-pen me-1"></i>Check</a>
      </li>
    <?php endforeach; ?>
  </ul>
</div>
