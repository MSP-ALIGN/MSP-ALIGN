<?php
/**
 * 2.53.0 A meeting's notes. With JavaScript they save as you type (app.js, data-notes, to /meetings/{id}/notes); without,
 * with the button. What isn't saved yet is also kept in the browser tab (data-keep, this meeting and person) and comes back
 * the next time the notes are opened in it. @var array $m; string $stage; bool $canEdit, $tall; ?string $typed (typed over someone else's, unsaved)
 * Every value is escaped. data-version names the notes this page has, so a save can't overwrite someone else's.
 */
use Align\Meetings\Notes;
?>
<div class="card card-dark">
  <div class="card-header py-2 d-flex align-items-center"><h3 class="card-title mt-1 me-auto"><i class="fas fa-fw fa-note-sticky me-2"></i>Notes</h3><span class="small" data-notes-state></span></div>
  <div class="card-body">
    <?php if ($canEdit): ?>
      <form method="post" action="/meetings/<?= (int) $m['id'] ?>" data-notes="/meetings/<?= (int) $m['id'] ?>/notes" data-keep="<?= 'align-notes-' . (int) $m['id'] . '-' . (int) \Align\Auth::id() ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="notes"><input type="hidden" name="stage" value="<?= e($stage) ?>"><input type="hidden" name="version" autocomplete="off" value="<?= e(Notes::version($m['notes'])) ?>">
        <textarea name="notes" class="form-control" rows="<?= $tall ? 16 : 8 ?>" autocomplete="off" aria-label="Notes" placeholder="What was said. Only your team sees this."><?= "\n" . e((string) $m['notes']) ?></textarea>
        <button class="btn btn-primary btn-sm mt-2" data-notes-button><i class="fas fa-check me-1"></i>Save notes</button>
        <div class="alert alert-warning small mt-2 mb-0 d-none" role="alert" data-notes-conflict>
          <b>Someone else changed these notes while you were typing.</b> Yours are in the box and aren't saved. Copy over what you need from theirs, then save.
          <textarea class="form-control form-control-sm my-2" rows="8" readonly aria-label="Their notes" data-notes-theirs></textarea>
          <button type="button" class="btn btn-sm btn-default" data-notes-both>Add theirs under mine</button>
          <button type="button" class="btn btn-sm btn-primary" data-notes-merged>Save what's in the box</button>
        </div>
      </form>
      <?php if ($typed !== null): ?><div class="mt-3"><label class="small fw-bold" for="notes-typed">Yours, not saved</label><textarea class="form-control form-control-sm" id="notes-typed" rows="8" readonly><?= "\n" . e($typed) ?></textarea></div><?php endif; ?>
    <?php else: ?>
      <?= $m['notes'] ? '<div class="pre-line">' . e($m['notes']) . '</div>' : '<span class="text-muted">No notes.</span>' ?>
    <?php endif; ?>
  </div>
</div>
