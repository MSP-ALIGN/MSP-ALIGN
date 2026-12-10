<?php
/**
 * 2.39.0 "N blanks still to fill" in the Send for signature and Ask to acknowledge dialogs of a written document.
 * (2.47.0) The count is the published text's (Docs\Publishing::live), which is what is sent; when the working draft
 * has unpublished changes it also says those aren't included (docs.js shows or hides that line as the draft changes). Uploaded files have no blanks. A warning only: sending
 * is still allowed.
 * Expects $doc. Numbers only, nothing from the document's text.
 */
if (($doc['kind'] ?? 'page') !== 'page') {
    return;
}
$n = \Align\Docs\Blanks::count(\Align\Docs\Publishing::live($doc));
$pending = \Align\Docs\Publishing::pending($doc);
?>
<div class="alert alert-info small py-2" data-unpublished-note<?= $pending ? '' : ' hidden' ?>>
  <i class="fas fa-circle-info me-1"></i>This sends published v<?= \Align\Docs\Publishing::number($doc) ?>. Your unpublished changes aren't included: publish them first to send them.
</div>
<div class="alert alert-warning small py-2" data-blank-warning<?= $n ? '' : ' hidden' ?>>
  <i class="fas fa-pen-to-square me-1"></i>This document still has <b data-blank-n><?= $n ?></b> <span data-blank-word><?= $n === 1 ? 'blank' : 'blanks' ?></span> to fill in the published text, like <code>[name, title]</code>.
</div>
