<?php
/**
 * 2.51.0 Find anything (Ctrl K) and the client switcher: one window, filled by app.js from /search/quick (QuickFind).
 * Everything found is set as text there. @var ?array $client; string $clientNav (the client menu key of this page)
 */
?>
<div class="modal quick-find" id="modal-quick" tabindex="-1" aria-label="Find anything" aria-hidden="true" data-client="<?= (int) ($client['id'] ?? 0) ?>" data-nav="<?= e($clientNav) ?>">
  <div class="modal-dialog"><div class="modal-content">
    <div class="quick-find-top"><i class="fas fa-search" aria-hidden="true"></i>
      <input type="text" class="quick-find-input" id="quick-input" role="combobox" aria-expanded="false" aria-controls="quick-list" aria-autocomplete="list" aria-label="Find anything" maxlength="100" autocomplete="off" autocapitalize="off" spellcheck="false">
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="quick-find-list" id="quick-list" role="listbox" aria-label="Results"></div>
    <div class="quick-find-empty text-muted small visually-hidden" role="status" data-quick-status></div>
    <div class="quick-find-foot small text-muted d-none d-md-flex" aria-hidden="true"><span><kbd>↑</kbd> <kbd>↓</kbd> to move</span><span><kbd>Enter</kbd> to open</span><span><kbd>Esc</kbd> to close</span></div>
  </div></div>
</div>
