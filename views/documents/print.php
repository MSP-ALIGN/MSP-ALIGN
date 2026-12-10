<?php /* Staff and portal printouts. body_html is printed as is: it was cleaned by Docs\Html::clean when saved.
   2.46.0 Once the current text is signed, its approval block shows the signatures (Docs\Signing::signedBody, which
   escapes what signers typed). */ ?>
<div class="doc-print"><?= \Align\Docs\Signing::signedBody($doc) ?? $doc['body_html'] ?></div>
<?php if ($doc['status'] === 'draft'): ?><div class="doc-draft-mark no-print-hide">DRAFT</div><?php endif; ?>
