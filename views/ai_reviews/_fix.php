<?php
/**
 * 2.59.0 "Fix it" for one control of an AI review: draft or update the policy that covers it, add a roadmap project, or a task (app.js
 * posts those two, so the page's ticks stay). @var int $cid, $rid, $control; ?array $tpl (Templates::covering); array $projects; bool $canDraft. Escaped.
 */
?>
<details class="ai-fix d-inline-block" data-control="<?= $control ?>"><summary class="btn btn-xs btn-default">Fix it</summary>
  <div class="ai-fix-menu border rounded shadow-sm bg-body">
    <?php if ($tpl): $doc = $tpl['doc']; ?>
      <a class="dropdown-item" target="_blank" href="<?= $doc ? ($canDraft ? "/clients/$cid/ai-drafts/" . (int) $doc['id'] . "?review=$rid" : '/documents/' . (int) $doc['id']) : "/documents/add?client=$cid&amp;template=" . (int) $tpl['id'] . "&amp;review=$rid" ?>"><i class="fas fa-fw fa-file-pen me-1"></i><?= $doc ? 'Update "' . e($doc['title']) . '"' : 'Write the ' . e($tpl['name']) ?></a>
    <?php endif; ?>
    <?php if ($projects): ?><a class="dropdown-item" target="_blank" href="/clients/<?= $cid ?>/roadmap#modal-roadmap-<?= (int) $projects[0]['id'] ?>"><i class="fas fa-fw fa-road me-1"></i>On the roadmap: <?= e($projects[0]['title']) ?></a>
    <?php else: ?><button type="button" class="dropdown-item" data-ai-fix="roadmap"><i class="fas fa-fw fa-road me-1"></i>Add to roadmap</button><?php endif; ?>
    <button type="button" class="dropdown-item" data-ai-fix="task"><i class="fas fa-fw fa-square-check me-1"></i>Add a task</button>
  </div>
</details>
