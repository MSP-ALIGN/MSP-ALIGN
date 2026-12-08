<?php
/**
 * 2.40.0 After the client sent their answers. @var array $company, int $count; (2.44.0) int $left: how many are still
 * open on the link (then it says the link still works for them).
 */
$left = (int) ($left ?? 0);
?>
<div class="card card-body text-center py-5">
  <i class="fas fa-circle-check fa-2x text-success mb-3"></i>
  <h1 class="h4">Thank you</h1>
  <p class="mb-0">Your <?= (int) $count ?> <?= $count === 1 ? 'answer was' : 'answers were' ?> sent to <?= e($company['name']) ?>.<?php if ($left): ?> <?= $left ?> <?= $left === 1 ? 'is' : 'are' ?> still open: use the same link to answer <?= $left === 1 ? 'it' : 'them' ?> later.<?php else: ?> You can close this page.<?php endif; ?></p>
</div>
