<?php
/**
 * 2.59.0 "What AI is sent", on every page that starts AI, before the button. @var string $kind. The lists say what the code sends
 * (Ai\Drafts\Draft::details, Ai\Compliance\Facts, …): keep them true when that changes. SECURITY.md has the same.
 */
$sent = [
    'review' => ['The full text of the documents you tick or upload (PDFs as files, to a provider that reads them).', 'The client\'s name.', 'The controls\' titles and guidance.'],
    'draft' => ['The template, or the document you update, in full.', 'The client\'s name, address, phone and website, and its main contact\'s name and email.', 'Every client answer filled in: people in security roles with their contact details, lawyer, insurer and policy number, bank fraud line, and the tools used.',
        'The facts of the compliance review you pick.', 'Your company\'s name and contact details, and the client\'s vCIO\'s name.'],
    'documents' => ['The full text of the files you upload (PDFs as files, to a provider that reads them), with everything in them.', 'The client\'s name.'],
    'answers' => ['The client\'s name, industry and frameworks.', 'The client answers already filled in, names and contact details included.', 'The facts of the newest compliance review.'],
    'actions' => ['The meeting\'s notes, title and date, as typed: names in them too.', 'The client\'s name and the titles of its open roadmap projects.'],
    'writeup' => ['The review\'s score and counts.', 'The standards not met: title, priority, why, how and the usual fix.', 'The titles of the roadmap projects linked to them, as typed. No contacts, device names or notes on answers.'],
    'agenda' => ['The notes of the meeting before, as typed.', 'Counts and dates about the client, without costs or scores.', 'The titles of projects waiting for a decision.'],
][$kind] ?? [];
$p = \Align\Ai\Ai::provider();
?>
<details class="small text-muted my-2" data-ai-sent="<?= e($kind) ?>"><summary>What AI is sent</summary>
  <ul class="mb-1 mt-1"><?php foreach ($sent as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
  <p class="mb-0">It goes to <?= e($p ? $p->name() : 'your AI provider') ?>, under that company's terms. Align keeps how many tokens were used and by whom, not the text that was sent.</p>
</details>
