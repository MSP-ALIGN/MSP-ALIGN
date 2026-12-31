<?php
/**
 * 2.58.0 A document's main button: the next thing to do (Docs\Status::step), for techs and admins. Fill and Publish are always
 * on a written document's page, one of them shown (docs.js follows the text); the others come from the server.
 * @var array $doc, $state (its Status::documents() row), $signatures; string $step; int $blanks; bool $pending. Escaped; forms post with CSRF.
 */
use Align\Docs\Signing;
use Align\Docs\Status;

$id = (int) $doc['id'];
$page = $doc['kind'] === 'page';
$changes = $page && ($doc['status'] === 'draft' || $pending);
$latest = array_values(array_filter($signatures, fn($r) => $r['status'] !== 'cancelled'))[0] ?? null;
$fill = $page && $blanks > 0;
// What shows once nothing is unpublished or blank: on its own page, the step after those
$shown = $step;
if ($doc['status'] === 'active' && in_array($step, ['publish', 'blanks'], true)) {
    $shown = Status::step(['pending' => false, 'blanks' => 0] + $state);
}
if ($shown === 'ok' && $doc['client_id'] && !$doc['no_sign'] && !$latest && Signing::problem($doc) === null) {
    $shown = 'sign';
}
$ours = $step === 'countersign'; // it waits for us: that stays the main button
?>
<?php if ($page): ?>
  <button type="button" class="btn btn-sm <?= $ours ? 'btn-default' : 'btn-primary' ?> me-2<?= $fill ? '' : ' d-none' ?>" id="doc-fill-btn"><i class="fas fa-pen-to-square me-1"></i>Fill <span data-fill-n><?= $blanks ?></span> <span data-fill-word><?= $blanks === 1 ? 'blank' : 'blanks' ?></span></button>
  <button type="button" class="btn btn-sm <?= $fill || $ours ? 'btn-default' : 'btn-primary' ?> me-2<?= $changes ? '' : ' d-none' ?>" id="doc-publish-btn" data-bs-toggle="modal" data-bs-target="#modal-publish"
    data-needs-changes="<?= $doc['status'] === 'active' ? '1' : '0' ?>" <?= $changes ? '' : 'disabled' ?>><i class="fas fa-upload me-1"></i><?= $doc['status'] === 'active' ? 'Publish changes' : 'Publish' ?></button>
<?php endif; ?>
<span id="doc-next" class="me-2<?= ($changes || $fill) && !$ours ? ' d-none' : '' ?>" data-step="<?= e($shown === 'sign' && $step === 'ok' ? 'sign' : $step) ?>">
  <?php if ($shown === 'countersign' && $latest): ?><button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#modal-countersign-<?= (int) $latest['id'] ?>"><i class="fas fa-pen-nib me-1"></i>Countersign</button>
  <?php elseif ($shown === 'sign'): ?><button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#modal-send-sign"><i class="fas fa-pen-nib me-1"></i>Send for signature</button>
  <?php elseif ($shown === 'resign' && $latest): ?><form method="post" action="/documents/<?= $id ?>/signatures/<?= (int) $latest['id'] ?>/again" class="d-inline"><?= csrf_field() ?><button class="btn btn-sm btn-primary" data-confirm="Send the published version to the same people to sign again?" data-confirm-danger="0" data-confirm-ok="Send it"><i class="fas fa-rotate me-1"></i>Send for signing again</button></form>
  <?php elseif ($shown === 'unsigned' || $shown === 'waiting'): ?><a href="#signatures" class="btn btn-sm <?= $shown === 'unsigned' ? 'btn-primary' : 'btn-default' ?>" data-doc-go="signatures"><i class="fas fa-file-signature me-1"></i><?= e($latest ? ($shown === 'unsigned' ? Signing::status($latest)[0] . ': see the request' : 'Waiting: ' . Signing::status($latest)[0]) : Status::STEPS[$shown][0]) ?></a>
  <?php elseif ($shown === 'overdue' || $shown === 'review'): ?><form method="post" action="/documents/<?= $id ?>/reviewed" class="d-inline"><?= csrf_field() ?><input type="hidden" name="back" value="doc"><button class="btn btn-sm btn-primary" data-confirm="Have you read all of it, and is it still right? If something needs changing, edit it and publish instead." data-confirm-danger="0" data-confirm-ok="Yes, mark reviewed"><i class="fas fa-calendar-check me-1"></i>Mark reviewed</button></form>
  <?php elseif ($shown === 'update'): ?><form method="post" action="/documents/<?= $id ?>/fields" class="d-inline"><?= csrf_field() ?><button class="btn btn-sm btn-primary"><i class="fas fa-arrows-rotate me-1"></i>Update the draft</button></form>
  <?php elseif ($shown === 'ok'): ?><span class="badge text-bg-success"><i class="fas fa-check me-1"></i>Up to date</span><?php endif; ?>
</span>
