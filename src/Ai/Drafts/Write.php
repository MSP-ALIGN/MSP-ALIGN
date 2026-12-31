<?php
declare(strict_types=1);

namespace Align\Ai\Drafts;

use Align\Ai\AiException;
use Align\Ai\Compliance\Review;
use Align\Audit;
use Align\DB;

/**
 * 2.59.0 Writing a draft or an update with AI, in the background (Ai\Jobs): what AiDraftController did in the page before.
 *  - draft: one of Align's templates filled for the client, with a review's facts when one is given: a new Draft, not shared.
 *  - update: a client document refreshed in its own structure, or moved onto a template (Draft::target / Draft::put decide where
 *    it goes; edits made while AI wrote are never replaced).
 *
 * Security assumptions: the controller checked the role and every id; all are looked up again here with the client's id, since
 * minutes may have passed. AI's answer is stored only after Html::clean (Draft::check).
 */
final class Write
{
    /** Does the job (Jobs::run): params kind, template_id, review_id, doc_id, mode. */
    public static function job(array $client, array $params, callable $say): array
    {
        try {
            return $params['kind'] === 'draft' ? self::draft($client, $params, $say) : self::update($client, $params, $say);
        } catch (AiException | \InvalidArgumentException $e) {
            Audit::log('ai.draft', "{$client['name']}: failed (" . mb_substr($e->getMessage(), 0, 200) . ')');
            throw $e;
        }
    }

    /** A new draft from a template. */
    private static function draft(array $client, array $p, callable $say): array
    {
        $tpl = Templates::find((int) $p['template_id']) ?? throw new AiException('That template was deleted.');
        $review = self::review($client, (int) ($p['review_id'] ?? 0), false);
        $say('Writing "' . $tpl['name'] . '"');
        $body = Draft::fromTemplate($client, $tpl, $review);
        $from = $review ? ' (review #' . (int) $review['id'] . ')' : '';
        return self::done(Draft::save($client, (string) $tpl['name'], (string) $tpl['category'], $body, (int) $tpl['id'], "AI draft from template: {$tpl['name']}$from"));
    }

    /** An update of a document. */
    private static function update(array $client, array $p, callable $say): array
    {
        $doc = DB::one("SELECT * FROM documents WHERE id = ? AND client_id = ? AND status <> 'archived'", [(int) $p['doc_id'], (int) $client['id']]) ?? throw new AiException('That document was deleted or archived. Nothing was saved.');
        $review = self::review($client, (int) ($p['review_id'] ?? 0), true);
        $tpl = ($p['mode'] ?? '') === 'move' ? (Templates::find((int) ($p['template_id'] ?? 0)) ?? throw new AiException('That template was deleted.')) : null;
        $say('Updating "' . $doc['title'] . '"');
        $target = Draft::target($doc); // 2.38.1 AI reads what it updates: this Draft page, or its Draft copy
        $body = $tpl ? Draft::fromTemplate($client, $tpl, $review, $target ?? $doc) : Draft::refresh($client, $target ?? $doc, $review);
        $from = $review ? ' (review #' . (int) $review['id'] . ')' : '';
        $note = $tpl ? "AI: #{$doc['id']} {$doc['title']} moved onto template {$tpl['name']}$from" : Draft::changeNote("AI update$from", $body);
        // 2.38.1 edits made while AI wrote are never replaced; (2.47.0) only a change to the text counts
        [$new, $how] = Draft::put($client, $doc, $body, $tpl ? (int) $tpl['id'] : null, $note, (string) ($tpl['name'] ?? $doc['title']), (string) ($tpl['category'] ?? $doc['category']),
            $target ? (int) $target['version'] : null, $target ? (string) $target['body_html'] : null);
        $was = in_array($how, ['updated', 'copy'], true) ? (int) DB::value("SELECT MAX(id) FROM document_versions WHERE document_id = ? AND note = 'Before AI update'", [$new]) : 0;
        $r = self::done($new, $how);
        return $was ? ['url' => "/documents/$new/compare?from=$was"] + $r : $r; // what really changed, first
    }

    /** The client's review whose facts to use, or null for none. $must: say so when the one asked for can't be used any more. */
    private static function review(array $client, int $id, bool $must): ?array
    {
        $r = $id ? Review::load($id, (int) $client['id']) : null;
        if ($id && (!$r || !in_array($r['status'], ['review', 'applied'], true) || !$r['facts'])) {
            return $must ? throw new AiException($r && $r['status'] === 'applied' ? Review::FACTS_CLEARED : 'That review can\'t be used any more.') : null;
        }
        return $r;
    }

    /**
     * Where the draft is, and what to do with it. 2.38.1 $how (Draft::put): 'updated' this document, 'copy' its existing draft copy, 'new'
     * a new draft document, 'changed' a new one because the draft was edited meanwhile, (2.47.0) 'kept' the document was edited
     * meanwhile, so AI's version is in its history only.
     */
    private static function done(int $id, string $how = 'new'): array
    {
        $check = ' Check every part and fill in each [To confirm: …] before you publish it.';
        return ['url' => "/documents/$id", 'message' => match ($how) {
            'updated' => 'AI updated the draft.' . $check . ' The text before is in its history: Restore puts it back.',
            'kept' => 'The draft was edited while AI was writing, so your edits were kept and AI\'s version was saved in the history: in History, under Show all saves, press Restore on it to use it.',
            'copy' => 'AI updated the draft copy of this document (the document itself isn\'t changed).' . $check . ' The text before is in its history.',
            'changed' => 'The draft was edited while AI was writing, so AI\'s version was saved as a new draft document and the edits were kept.' . $check,
            default => 'AI wrote a new draft document.' . $check . ' It isn\'t shared in the portal.',
        }];
    }
}
