<?php /** 2.58.0 The Documents pages: the list, the Status of every client, and mine. @var string $tab (all, status or mine) */ ?>
<ul class="nav nav-tabs mb-3" data-doc-tabs>
  <?php foreach (['all' => ['All documents', '/documents'], 'status' => ['Status', '/documents/status'], 'mine' => ['Mine', '/documents?show=mine']] as $k => [$label, $href]): ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?> href="<?= $href ?>"><?= $label ?></a></li>
  <?php endforeach; ?>
</ul>
