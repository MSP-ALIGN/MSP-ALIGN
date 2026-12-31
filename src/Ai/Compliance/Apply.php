<?php
declare(strict_types=1);

namespace Align\Ai\Compliance;

use Align\Ai\Documents\Documents as Uploads;
use Align\Ai\Read\Reader;
use Align\Audit;
use Align\Auth;
use Align\Compliance\Compliance;
use Align\DB;
use Align\Docs\Files;

/**
 * 2.30.0 Applies the rows a person ticked on an AI compliance review (Review::rows, worked out again now): each
 * control's answer gets the suggested status, a note "AI review (date): reason" added under its notes, the quoted
 * words as evidence, and the source document linked as evidence when it is one of the client's documents (an
 * uploaded file can be kept as a client document first and then linked). A framework that wasn't assigned to the
 * client is assigned only when at least one of its rows is applied. Audited as the checklist and the add-framework
 * form audit, marked "from AI review".
 *
 * Security assumptions: the caller checked the role (techs and admins), the CSRF token and that the review belongs
 * to the client in the URL. Only rows Review::rows offers now are applied, so a crafted row id (another control, a
 * control of a framework not in the review, another client's) does nothing. Values follow ComplianceController::save
 * rules: statuses from Compliance::STATUSES, notes at most 5000 characters, evidence 2000, a document only when it
 * is the client's own. 2.30.0: when the old text and the new note (or quotes) are over that size, the old text is
 * shortened (never the new); a quote already in the evidence isn't added again. A framework is assigned only while active (as ComplianceController::assign). The review is
 * claimed first (status review → applied in one statement), so it is applied once even if Apply is pressed twice.
 */
final class Apply
{
    /**
     * Applies the ticked row ids of review $review (Review::load, every batch finished). $keepFiles: keep the
     * uploaded PDF, Word, Excel and CSV files as client documents (and link them as evidence). $status (2.59.0): row id => the status a
     * person chose instead of AI's (untrusted: only real ones count). Returns lines for
     * people describing what happened, or null when the review was already applied or discarded.
     */
    public static function run(array $review, array $ticked, bool $keepFiles, array $status = []): ?array
    {
        $cid = (int) $review['client_id'];
        if (!DB::run("UPDATE ai_reviews SET status = 'applied', done_by = ?, done_at = NOW() WHERE id = ? AND status = 'review'", [Auth::id(), $review['id']])->rowCount()) {
            return null;
        }
        $client = DB::one('SELECT id, name FROM clients WHERE id = ?', [$cid]);
        $ticked = array_flip(array_filter($ticked, 'is_string'));
        $rows = array_values(array_filter(Review::rows($review), fn($r) => isset($ticked[$r['id']])));
        foreach ($rows as &$r) {
            $s = $status[$r['id']] ?? null;
            if (is_string($s) && in_array($s, ['met', 'partial', 'not_met', 'na'], true) && $s !== $r['status']) {
                $r['reason'] = 'AI suggested ' . Compliance::STATUSES[$r['status']][0] . '; ' . (Auth::user()['name'] ?? 'a person') . ' chose ' . Compliance::STATUSES[$s][0] . '. ' . $r['reason'];
                $r['status'] = $s;
            }
        }
        unset($r);
        $out = [];
        $applied = 0;
        $made = []; // control => its entry in the history, for undo()
        // Each change on its own: one that fails is reported and the rest still go ahead
        $try = function (callable $fn, string $what) use (&$out): mixed {
            try {
                return $fn();
            } catch (\Throwable $e) {
                $out[] = "$what failed: " . safe_error($e);
                return null;
            }
        };
        try {
            $kept = $keepFiles ? ($try(fn() => self::keepFiles($review), 'Keeping the files') ?? []) : [];
            if ($kept) {
                $out[] = 'Kept ' . count(array_unique($kept)) . ' file' . (count(array_unique($kept)) === 1 ? '' : 's') . ' as client documents.';
            }
            $clientDocs = array_column(DB::all('SELECT id FROM documents WHERE client_id = ?', [$cid]), 'id', 'id');
            $assigned = array_flip(array_map('intval', array_column(DB::all('SELECT framework_id FROM client_frameworks WHERE client_id = ?', [$cid]), 'framework_id')));
            $byFw = [];
            foreach ($rows as $r) {
                $byFw[$r['framework_id']][] = $r;
            }
            $date = \Align\Fmt::date(date('Y-m-d'));
            foreach ($review['frameworks'] as $f) {
                $fid = (int) $f['id'];
                $list = $byFw[$fid] ?? [];
                if (!$list) {
                    continue;
                }
                $fw = DB::one('SELECT id, name, is_active FROM compliance_frameworks WHERE id = ?', [$fid]);
                if (!$fw) {
                    continue;
                }
                if (!isset($assigned[$fid])) {
                    if (!$fw['is_active']) {
                        $out[] = "{$fw['name']} is inactive, so it wasn't added and its answers weren't saved.";
                        continue;
                    }
                    $ok = $try(function () use ($cid, $fw, $client) {
                        DB::run('INSERT IGNORE INTO client_frameworks (client_id, framework_id, next_review) VALUES (?, ?, ?)', [$cid, $fw['id'], date('Y-m-d', strtotime('+1 year'))]);
                        Audit::log('compliance.assign', "{$fw['name']} → {$client['name']} (from AI review)");
                        return true;
                    }, 'Adding ' . $fw['name']);
                    if (!$ok) {
                        continue;
                    }
                    $out[] = "Added {$fw['name']} to {$client['name']}.";
                }
                $n = 0;
                foreach ($list as $r) {
                    $done = $try(fn() => self::one($cid, $r, $review, $kept, $clientDocs, $date), 'Saving ' . trim($r['ref'] . ' ' . $r['title']));
                    $n += $done !== null && $done !== false ? 1 : 0;
                    if (is_int($done) && $done > 0) {
                        $made[$r['control_id']] = $done;
                    }
                }
                $applied += $n;
                Audit::log('compliance.save', "{$client['name']} / {$fw['name']}: $n control(s) (from AI review)");
                $out[] = "{$fw['name']}: saved $n answer" . ($n === 1 ? '' : 's') . '.';
            }
        } finally {
            Uploads::forget($review['files'], Review::dir());
            $out = array_values(array_filter($out));
            DB::update('ai_reviews', ['summary' => mb_substr(implode("\n", $out ?: ['Nothing was ticked, so nothing changed.']), 0, 60000), 'applied' => json_encode($made ?: new \stdClass())], ['id' => $review['id']]);
            Audit::log('ai.compliance_apply', $client['name'] . ': review #' . $review['id'] . " — $applied answer" . ($applied === 1 ? '' : 's') . ' applied');
        }
        return $out ?: ['Nothing was ticked, so nothing changed.'];
    }

    /**
     * Saves one row's answer (an upsert, as the checklist saves): the status, the note added under the existing notes,
     * the quotes as evidence (added under existing evidence), and the source document when it is the client's.
     * $kept: source number => document id of uploads kept just now. Returns the
     * history entry (0: nothing changed), or false.
     */
    private static function one(int $cid, array $r, array $review, array $kept, array $clientDocs, string $date): int|false
    {
        if (!isset(Compliance::STATUSES[$r['status']])) {
            return false;
        }
        $old = DB::one('SELECT notes, evidence, document_id FROM client_control_status WHERE client_id = ? AND control_id = ?', [$cid, $r['control_id']]) ?? [];
        $note = 'AI review (' . $date . '): ' . ($r['reason'] !== '' ? $r['reason'] : Compliance::STATUSES[$r['status']][0] . '.');
        $notes = trim((string) ($old['notes'] ?? ''));
        $evidence = trim((string) ($old['evidence'] ?? ''));
        $quotes = [];
        foreach ($r['facts'] as $f) {
            // 2.56.0 quote marks only around words found in the document; anything else is AI's summary and says so
            $quote = ($f['found'] ?? null) === true ? '“' . $f['quote'] . '”' : 'AI summary, not a quote: ' . $f['text'];
            if (!str_contains($evidence, $quote)) { // 2.30.0 the same words aren't added twice (an earlier review)
                $quotes[] = $quote . ' (' . $f['source_title'] . ')';
            }
        }
        $src = $review['sources'][$r['source'] - 1] ?? [];
        $doc = ($src['kind'] ?? '') === 'document' ? (int) $src['document_id'] : (int) ($kept[$r['source']] ?? 0);
        $entry = \Align\Compliance\Answers::write($cid, (int) $r['control_id'], [
            'status' => $r['status'],
            'notes' => self::join($notes, "\n\n", $note, 5000),
            'evidence' => self::join($evidence, "\n", implode("\n", array_unique($quotes)), 2000) ?: null,
        ] + (isset($clientDocs[$doc]) && empty($old['document_id']) ? ['document_id' => $doc] : []), 'ai', ['confirm' => true, 'detail' => $r['facts'][0]['source_title'] ?? null]);
        if (isset($clientDocs[$doc]) && !empty($old['document_id']) && (int) $old['document_id'] !== $doc) {
            \Align\Compliance\Proofs::add($cid, (int) $r['control_id'], $doc, source: 'ai'); // 2.57.0 beside the proof that was there
        }
        return (int) $entry;
    }

    /**
     * 2.59.0 Takes the answers applied review $review saved back to what they were. One somebody changed since is left alone.
     * Returns [how many were undone, how many had changed, how many couldn't be put back (Undo can be tried again for those)]. Proof added beside earlier proof, kept files and an added framework stay.
     */
    public static function undo(array $review): array
    {
        $made = json_decode((string) ($review['applied'] ?? ''), true) ?: [];
        // Claimed first, so pressing it twice undoes once
        if ($review['status'] !== 'applied' || !$made || !DB::run("UPDATE ai_reviews SET applied = NULL WHERE id = ? AND applied IS NOT NULL", [$review['id']])->rowCount()) {
            return [0, 0, 0];
        }
        $n = 0;
        $failed = [];
        foreach ($made as $control => $entry) {
            try {
                $n += \Align\Compliance\Answers::undo((int) $review['client_id'], (int) $control, (int) $entry) ? 1 : 0;
            } catch (\Throwable $e) {
                error_log('[msp-align] undoing AI review ' . $review['id'] . ': ' . $e->getMessage());
                $failed[$control] = $entry;
            }
        }
        if ($failed) { // these can be tried again
            DB::run('UPDATE ai_reviews SET applied = ? WHERE id = ?', [json_encode($failed), $review['id']]);
        }
        $left = count($made) - $n - count($failed);
        DB::run("UPDATE ai_reviews SET summary = CONCAT(COALESCE(summary, ''), ?) WHERE id = ?", ["\nUndone: $n " . ($n === 1 ? 'answer is' : 'answers are') . ' back to what ' . ($n === 1 ? 'it was' : 'they were') . ($left ? "; $left changed since, so left alone" : '') . ($failed ? '; ' . count($failed) . ' couldn\'t be put back, so Undo is still there' : '') . '.', $review['id']]);
        Audit::log('ai.compliance_undo', $review['client_name'] . ': review #' . $review['id'] . " — $n undone, $left left");
        return [$n, $left, count($failed)];
    }

    /**
     * 2.30.0 $old, then $sep and $new, in at most $max characters (multibyte-safe). The new text is kept whole (cut
     * only if it alone is longer than $max); the old text is shortened from its end, marked with "…", to make room.
     */
    public static function join(string $old, string $sep, string $new, int $max): string
    {
        if ($new === '') {
            return mb_substr($old, 0, $max);
        }
        if ($old === '') {
            return mb_substr($new, 0, $max);
        }
        if (mb_strlen($old) + mb_strlen($sep) + mb_strlen($new) <= $max) {
            return $old . $sep . $new;
        }
        $room = $max - mb_strlen($sep) - mb_strlen($new) - 1; // 1 for the "…"
        return $room > 0 ? rtrim(mb_substr($old, 0, $room)) . '…' . $sep . $new : mb_substr($new, 0, $max);
    }

    /**
     * Keeps the uploaded files AI read (PDF, Word, Excel, CSV; an email's attachments of those types too) as client
     * documents, each checked again by its content (Files::adopt) and stored under a new random name. Returns
     * source number => new document id.
     */
    private static function keepFiles(array $review): array
    {
        $map = [];
        foreach ($review['files'] as $i => $f) {
            $path = is_string($f['stored'] ?? null) ? Uploads::path($f['stored'], Review::dir()) : null;
            if ($path === null) {
                continue;
            }
            try {
                $parts = Reader::read($path, (string) $f['name']);
            } catch (\Throwable) {
                continue;
            }
            foreach ($parts as $j => $p) {
                if ($p['bytes'] === null || !in_array($p['type'], ['pdf', 'docx', 'xlsx', 'csv'], true)) {
                    continue;
                }
                $kept = Files::adopt($p['bytes'], $p['name'], $p['type']);
                if ($kept === null) {
                    continue;
                }
                try {
                    $id = DB::insert('documents', ['client_id' => (int) $review['client_id'], 'title' => mb_substr(pathinfo($p['name'], PATHINFO_FILENAME) ?: $p['name'], 0, 255), 'category' => 'policy',
                        'kind' => 'file', 'status' => 'active', 'body_html' => '', 'portal_shared' => 0, 'review_due' => null,
                        'created_by' => Auth::id(), 'updated_by' => Auth::id()] + $kept);
                    \Align\Docs\Documents::snapshot(\Align\Docs\Documents::load($id), 'upload', 'Kept from AI compliance review: ' . $kept['file_orig']);
                } catch (\Throwable $e) {
                    Files::forget([$kept['file_name']]);
                    throw $e;
                }
                Audit::log('document.upload', "{$review['client_name']}: {$kept['file_orig']} (kept from AI compliance review)");
                foreach ($review['sources'] as $s) {
                    if (($s['kind'] ?? '') === 'upload' && (int) $s['file'] === $i && (int) $s['part'] === $j) {
                        $map[(int) $s['n']] = $id;
                    }
                }
            }
        }
        return $map;
    }
}
