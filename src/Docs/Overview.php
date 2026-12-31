<?php
declare(strict_types=1);

namespace Align\Docs;

use Align\Auth;
use Align\Compliance\Tasks;
use Align\DB;

/**
 * 2.41.0 A client's Documents overview: every document its frameworks require (Docs\Related::REQUIRED, merged over
 * the client's frameworks), where each stands and what to do next, and "Reviewed, no changes" for an Active one.
 *
 * Next actions, in order: no document → fill the form (a draft from the template); a Draft with blanks → fill the
 * blanks; a Draft without → ready to publish; a published one whose draft hasn't the changed answers yet → update
 * available; (2.47.0) a published one with unpublished changes → publish them; review overdue or due within Tasks::SOON_DAYS → review it; otherwise up to date.
 *
 * "Reviewed, no changes" moves the document's next review date on by the client's policy review interval (its
 * policy_review task, else 12 months) and adds a history entry. When every required document exists, is Active and
 * has been reviewed for the current cycle (its next review falls after the task's due date), and the one reviewed is
 * one of them, the client's policy review task is marked done, with the document as its proof.
 *
 * Security assumptions: read-only except reviewed(), which the caller has authorised (tech) for a document it found
 * by id and that belongs to a client; framework and template rows are Align's own data. Titles and names are plain
 * text: views escape them.
 */
final class Overview
{
    /**
     * The client's required documents: list of rows with the template (id, slug, name, category), 'frameworks'
     * (names that require it), 'notes', 'doc' (the client's document or null: id, title, status, review_due,
     * owner_id, owner_name, blanks, stale), 'action' (a Status::STEPS key). Empty when the client has no framework that
     * lists required documents.
     */
    public static function forClient(int $clientId): array
    {
        $rows = self::required($clientId);
        $ids = array_values(array_filter(array_map(fn($r) => (int) ($r['doc']['id'] ?? 0), $rows)));
        $in = $ids ? implode(',', array_fill(0, count($ids), '?')) : '0';
        $docs = $ids ? array_column(Status::documents("d.id IN ($in)", $ids), null, 'id') : [];
        // (2.47.0) an update goes into the draft, so it's the draft that is checked: once it has the new answers, the next step
        // is publishing it. Only a text with marked answers is read.
        $drafts = $ids ? array_column(DB::all("SELECT id, body_html FROM documents WHERE status = 'active' AND body_html LIKE '%data-field%' AND id IN ($in)", $ids), 'body_html', 'id') : [];
        foreach ($rows as &$r) {
            if ($r['doc'] && ($d = $docs[$r['doc']['id']] ?? null)) {
                $r['doc'] = $d + $r['doc'];
                $r['doc']['stale'] = isset($drafts[$d['id']]) ? Fields::staleFor((string) $drafts[$d['id']], $clientId) : [];
            }
            $r['action'] = Status::step($r['doc'] ? $r['doc'] + ['sign' => null] : null);
        }
        unset($r);
        return $rows;
    }

    /** 2.58.0 The client's required documents without their state: the template, 'frameworks', 'notes' and 'doc' (Related::status). */
    public static function required(int $clientId): array
    {
        $fws = DB::all('SELECT f.slug, f.name FROM client_frameworks cf JOIN compliance_frameworks f ON f.id = cf.framework_id WHERE cf.client_id = ? ORDER BY f.name', [$clientId]);
        $need = [];
        foreach ($fws as $f) {
            foreach (Related::REQUIRED[$f['slug']] ?? [] as $slug => $note) {
                $need[$slug]['frameworks'][] = $f['name'];
                $need[$slug]['notes'][] = $f['name'] . ': ' . $note;
            }
        }
        if (!$need) {
            return [];
        }
        $slugs = array_keys($need);
        $tpls = DB::all('SELECT id, slug, name, category FROM document_templates WHERE slug IN (' . implode(',', array_fill(0, count($slugs), '?')) . ') ORDER BY name', $slugs);
        $rows = Related::status($clientId, $tpls);
        foreach ($rows as &$r) {
            $r['frameworks'] = $need[$r['slug']]['frameworks'];
            $r['notes'] = $need[$r['slug']]['notes'];
        }
        unset($r);
        return $rows;
    }

    /** How many rows need something done (Status::STEPS). */
    public static function todo(array $rows): int
    {
        return count(array_filter($rows, fn($r) => Status::STEPS[$r['action']][2]));
    }

    /** The client's active policy review task, or null. */
    private static function policyTask(int $clientId): ?array
    {
        return DB::one("SELECT * FROM compliance_tasks WHERE client_id = ? AND kind = 'policy_review' AND active = 1 ORDER BY id LIMIT 1", [$clientId]);
    }

    /**
     * "Reviewed, no changes" for an Active page of the client ($doc, a row the caller loaded and checked): the next
     * review date moves on by the policy review interval, with a history entry. Returns [the new review date, whether
     * the client's policy review task was marked done]. (2.47.0) Publishing changes moves it on too (Publishing).
     */
    public static function reviewed(array $doc): array
    {
        $next = self::nextReview($doc['client_id'] ? (int) $doc['client_id'] : null);
        DB::transaction(function () use ($doc, $next) {
            $row = DB::one('SELECT * FROM documents WHERE id = ? FOR UPDATE', [(int) $doc['id']]);
            DB::run('UPDATE documents SET review_due = ?, updated_by = ?, updated_at = NOW() WHERE id = ?', [$next, Auth::id(), (int) $doc['id']]);
            Documents::snapshot($row, 'manual', 'Reviewed, no changes (next review ' . \Align\Fmt::date($next) . ')');
        });
        return [$next, $doc['client_id'] ? self::reviewDone($doc) : false];
    }

    /** 2.47.0 The next review date from today: the client's policy review interval (12 months without one, or for an internal document). */
    public static function nextReview(?int $clientId): string
    {
        $task = $clientId ? self::policyTask($clientId) : null;
        return Tasks::addMonths(date('Y-m-d'), $task ? max(1, (int) $task['every_months']) : 12);
    }

    /**
     * Marks the client's policy review task done for this cycle once $doc (a client document just reviewed or
     * published) has been: true when it was. (2.47.0: split out of reviewed() for Publishing.)
     */
    public static function reviewDone(array $doc): bool
    {
        $clientId = (int) $doc['client_id'];
        $task = self::policyTask($clientId);
        if (!$task) {
            return false;
        }
        // (2.41.0 review) Done for this cycle only when every required document exists and is Active, this one is
        // among them, and each one's next review is after the task's due date. The task row is locked while this
        // is checked, so two reviews at once complete it once (the second sees the moved due date).
        return DB::transaction(function () use ($clientId, $task, $doc) {
            $t = DB::one('SELECT * FROM compliance_tasks WHERE id = ? AND active = 1 FOR UPDATE', [(int) $task['id']]);
            if (!$t) {
                return false;
            }
            $rows = self::forClient($clientId);
            $mine = array_filter($rows, fn($r) => (int) ($r['doc']['id'] ?? 0) === (int) $doc['id']);
            $all = $rows && $mine && !array_filter($rows, fn($r) => ($r['doc']['status'] ?? null) !== 'active'
                || (string) ($r['doc']['review_due'] ?? '') <= (string) $t['next_due']);
            if (!$all) {
                return false;
            }
            $titles = implode('; ', array_map(fn($r) => (string) $r['doc']['title'], $rows));
            return Tasks::complete($clientId, (int) $t['id'], mb_substr('Required documents reviewed: ' . $titles, 0, 5000), (int) $doc['id'], date('Y-m-d')) === null;
        });
    }

    /** Active staff who can own a document: id => name. */
    public static function owners(): array
    {
        return array_column(DB::all("SELECT id, name FROM users WHERE is_active = 1 AND role IN ('admin','tech') ORDER BY name"), 'name', 'id');
    }
}
