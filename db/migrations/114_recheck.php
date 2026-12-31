<?php
declare(strict_types=1);

/**
 * 2.56.0 Answers to look at again. Nothing anyone answered is changed.
 *  - client_control_status.recheck: why staff should confirm a Met answer from before 2.56.0 (Compliance\Recheck):
 *    'check' when "Use these results" set it from an automatic check that only supports the control
 *    (Compliance::SUPPORTS), 'ai' when it was applied from an AI review. Found by the note Align added at the time. An
 *    answer saved since keeps the note, so it may be asked about once more. updated_at stays as it was.
 *  - doc_sign_requests.block_missed: 1 when the PDF sent for signature didn't use the document's own approval block,
 *    because the editor had split it into paragraphs (Docs\SignBlock::split). The signed text is found by its fingerprint,
 *    in the document or its history; one that isn't found is left alone.
 *  - Built-in frameworks and templates: the rules that changed (db/corrections/2.56.0.php).
 * The marks are set once (a setting remembers it), so running it again never brings back one that was cleared.
 */
return function (): void {
    $has = fn(string $t, string $c): bool => (bool) Align\DB::value('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]);
    $done = fn(string $k): bool => Align\Settings::get("recheck256_$k") === '1';
    if (!$has('client_control_status', 'recheck')) {
        Align\DB::pdo()->exec('ALTER TABLE client_control_status ADD COLUMN recheck VARCHAR(10) NULL, ADD KEY idx_ccs_recheck (recheck)');
    }
    if (!$done('answers')) {
        Align\Compliance\Recheck::mark();
        Align\Settings::set('recheck256_answers', '1');
    }
    if (!$has('doc_sign_requests', 'block_missed')) {
        Align\DB::pdo()->exec('ALTER TABLE doc_sign_requests ADD COLUMN block_missed TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!$done('signed')) {
        Align\Docs\Signing::markMissedBlocks();
        Align\Settings::set('recheck256_signed', '1');
    }
    Align\Compliance\Corrections::apply('2.56.0', require APP_ROOT . '/db/corrections/2.56.0.php'); // checks each text first
};
