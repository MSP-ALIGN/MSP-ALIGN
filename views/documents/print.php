<?php /* Staff and portal printouts. The text is printed as is: it was cleaned by Docs\Html::clean when saved.
   2.46.0 Once the current text is signed, its approval block shows the signatures (Docs\Signing::signedBody, which
   escapes what signers typed). 2.47.0 The published text (Docs\Publishing::live); staff can print the working draft
   instead ($printDraft, ?draft=1), marked DRAFT like a document never published. */
$printDraft = !empty($printDraft);
?>
<div class="doc-print"><?= $printDraft ? $doc['body_html'] : (\Align\Docs\Signing::signedBody($doc) ?? \Align\Docs\Publishing::live($doc)) ?></div>
<?php if ($doc['status'] === 'draft' || $printDraft): ?><div class="doc-draft-mark no-print-hide">DRAFT</div><?php endif; ?>
