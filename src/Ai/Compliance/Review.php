<?php
declare(strict_types=1);

namespace Align\Ai\Compliance;

use Align\Ai\AiException;
use Align\Ai\Documents\Documents as Uploads;
use Align\Ai\Read\Eml;
use Align\Ai\Read\Reader;
use Align\Auth;
use Align\DB;
use Align\Docs\Files;

/**
 * 2.30.0 AI compliance review (step 1): a client's documents (its own pages and files, and files uploaded for the
 * review) are read by AI into short facts (Facts, one request), then the controls of the chosen frameworks are
 * matched against those facts in batches (Matching, one request per step, driven by the review page), and a person
 * ticks which suggested answers to apply (Apply). This class keeps the row (ai_reviews): starting a review, the
 * batch plan (groups), the rows the review page shows, discarding, and the 14-day cleanup.
 *
 * Groups: controls whose tags are the same non-empty string are one group (the crosswalk: the same requirement in
 * several frameworks gets one answer, applied to each control); a control without tags is a group of its own. Each
 * step sends BATCH groups. (A later step, drafting documents from templates, will start from the gaps listed here.)
 *
 * Security assumptions: callers check the role (techs and admins) and, to start, that AI and this feature are on.
 * Client documents are read only by the client's id (another client's document id is ignored); uploads go through
 * the 2.29.0 checks (Ai\Documents\Documents::store: count, size, extension, real uploads, random names in their own
 * folder). Frameworks must be assigned to the client or active. A review is always loaded with its client id, so one
 * client's review can't be opened, stepped or applied from another's page. Everything AI said is stored only after
 * Facts::clean / Matching::clean; rows are worked out again from the stored matches each time (rows()), so a posted
 * row id that isn't offered does nothing.
 */
final class Review
{
    /** Groups of controls sent in one matching request. */
    public const BATCH = 40; // 2.30.0 40 (was 60) so one batch's answer fits in Matching's output limit

    /** Client documents that can be picked for one review. */
    public const MAX_DOCS = 20;

    /** File types of client documents that can be read (the rest, like pictures and old Office files, aren't offered). */
    public const READ_TYPES = ['pdf', 'docx', 'xlsx', 'csv'];

    /** Days a review waits before it is discarded. */
    private const KEEP_DAYS = 14;

    /** 2.30.0 Days an applied review keeps the facts AI read (what drafting uses); then they are cleared. */
    public const FACTS_DAYS = 90;

    /** 2.30.0 What people are told when a review's facts were cleared. */
    public const FACTS_CLEARED = 'The facts this review read have been cleared (they are kept 90 days after it was applied). Review the documents with AI again to draft from them.';

    /** A source is stale when its last review is older than this many months. */
    public const STALE_MONTHS = 12;

    /** Where uploaded files wait for their review, inside the upload folder (apart from 2.29.0's ai/ folder). */
    public static function dir(): string
    {
        return \Align\Branding::uploadDir() . '/ai-reviews';
    }

    /**
     * The client's documents that can be read: active pages, and active files of READ_TYPES. Each with a rough token
     * estimate for the start page (text length / 3; a file's size / 4, at most what one request can carry).
     */
    public static function documents(int $clientId): array
    {
        $out = [];
        foreach (DB::all("SELECT id, title, category, kind, file_type, file_size, file_name, pages, review_due, CHAR_LENGTH(COALESCE(published_html, body_html)) AS len FROM documents
            WHERE client_id = ? AND status = 'active' ORDER BY title", [$clientId]) as $d) {
            if ($d['kind'] === 'file' && !in_array($d['file_type'], self::READ_TYPES, true)) {
                continue;
            }
            $d['tokens'] = $d['kind'] !== 'file' ? (int) ceil((int) $d['len'] / 3) : (($n = $d['file_type'] === 'pdf' ? self::pages($d) : 0) ? $n * 3000 : min(133_000, (int) ceil((int) $d['file_size'] / 4))); // 2.59.0 as it's reserved
            $out[] = $d;
        }
        return $out;
    }

    /** 2.59.0 A PDF document's pages, counted the first time and kept (0: it couldn't be read). $d: id, file_name, pages. */
    private static function pages(array $d): int
    {
        if ($d['pages'] === null) {
            $n = 0;
            try {
                $path = Files::path($d['file_name']);
                $n = $path ? count((new \Align\Pdf\PdfDoc((string) file_get_contents($path)))->pages()) : 0;
            } catch (\Throwable) {
                // an estimate only: reading it says what's wrong
            }
            DB::run('UPDATE documents SET pages = ? WHERE id = ?', [min(65_000, $n), $d['id']]);
            return $n;
        }
        return (int) $d['pages'];
    }

    /**
     * The frameworks the start page offers: those assigned to the client (assigned = true, ticked by default), then
     * its unassigned active ones. Each with its number of controls (each is checked on its own).
     */
    public static function frameworks(int $clientId): array
    {
        $rows = DB::all('SELECT f.id, f.name, (cf.client_id IS NOT NULL) AS assigned,
                (SELECT COUNT(*) FROM compliance_controls c WHERE c.framework_id = f.id) AS `groups`
            FROM compliance_frameworks f LEFT JOIN client_frameworks cf ON cf.framework_id = f.id AND cf.client_id = ?
            WHERE cf.client_id IS NOT NULL OR f.is_active = 1 ORDER BY assigned DESC, f.name', [$clientId]);
        foreach ($rows as &$r) {
            $r['assigned'] = (bool) $r['assigned'];
            $r['groups'] = (int) $r['groups'];
        }
        return $rows;
    }

    /**
     * Starts a review for $client: checks the picks, stores the uploads and plans the steps; nothing is read yet (2.59.0: job() does
     * that). $only: check only these controls of the frameworks (after a policy was changed). Returns the new review's id. Throws \InvalidArgumentException (a sentence for people) or
     * Ai\AiException; nothing is kept then.
     *
     * @param list<mixed> $docIds posted document ids (untrusted: only the client's active, readable ones are taken)
     * @param list<mixed> $fwIds posted framework ids (untrusted: only assigned or active ones are taken)
     * @param array $upload the $_FILES entry of the optional uploads (several files)
     */
    public static function create(array $client, array $docIds, array $fwIds, array $upload, array $only = []): int
    {
        $cid = (int) $client['id'];
        $offered = array_column(self::frameworks($cid), null, 'id');
        $fws = [];
        foreach ($fwIds as $f) {
            if (is_scalar($f) && isset($offered[(int) $f])) {
                $fws[(int) $f] = ['id' => (int) $f, 'name' => (string) $offered[(int) $f]['name']];
            }
        }
        if (!$fws) {
            throw new \InvalidArgumentException('Choose at least one framework to check against.');
        }
        $docs = array_column(self::documents($cid), null, 'id');
        $picked = [];
        foreach ($docIds as $d) {
            if (is_scalar($d) && isset($docs[(int) $d])) {
                $picked[(int) $d] = true;
            }
        }
        if (count($picked) > self::MAX_DOCS) {
            throw new \InvalidArgumentException('Choose at most ' . self::MAX_DOCS . ' documents at a time.');
        }
        $hasUpload = false;
        foreach ((array) ($upload['error'] ?? []) as $err) {
            $hasUpload = $hasUpload || (int) $err !== UPLOAD_ERR_NO_FILE;
        }
        if (!$picked && !$hasUpload) {
            throw new \InvalidArgumentException('Choose a document, or upload a file, for AI to read.');
        }
        $stored = $hasUpload ? Uploads::store($upload, self::dir()) : [];
        try {
            $u = Auth::user();
            $names = [...array_map(fn($d) => (string) $docs[$d]['title'], array_keys($picked)), ...array_column($stored, 'name')];
            return DB::insert('ai_reviews', ['client_id' => $cid, 'status' => 'reading', 'frameworks' => self::enc(array_values($fws)), 'docs' => self::enc(['ids' => array_keys($picked), 'names' => $names, 'only' => array_values(array_map('intval', $only))]), 'sources' => '[]',
                'files' => self::enc($stored), 'facts' => '[]', 'groups' => self::enc(self::plan(array_keys($fws), $only)), 'matches' => '{}', 'step' => 0,
                'created_by' => $u['id'] ?? null, 'created_name' => (string) ($u['name'] ?? '')]);
        } catch (\Throwable $e) {
            Uploads::forget($stored, self::dir());
            throw $e;
        }
    }

    /**
     * 2.59.0 Does review $params['review_id'] in the background (Jobs): reads each document by itself, so a long one can't crowd out the
     * others, then checks the controls in steps. Each document and step is saved as it's done, so a stopped review goes on from
     * there. In the page (in_page: nothing runs jobs here) it only reads; the review's page does the steps. $say: tells how far it is.
     */
    public static function job(array $client, array $params, callable $say): array
    {
        $cid = (int) $client['id'];
        $r = self::load((int) $params['review_id'], $cid) ?? throw new AiException('That review was deleted.');
        $url = "/clients/$cid/ai-reviews/{$r['id']}";
        if ($r['status'] === 'reading') {
            self::readAll($r, $say);
            $r = self::load((int) $r['id'], $cid) ?? throw new AiException('That review was deleted.');
        }
        while (empty($params['in_page']) && $r['status'] === 'review' && !self::finished($r)) {
            $say('Checking the controls, step ' . ((int) $r['step'] + 1) . ' of ' . self::total($r));
            Matching::step($r);
            $r = self::load((int) $r['id'], $cid) ?? throw new AiException('That review was deleted.');
        }
        $n = count(self::rows($r));
        return ['url' => $url, 'message' => self::finished($r) ? ($n ? "$n suggested " . ($n === 1 ? 'answer' : 'answers') . ' to look over.' : 'AI found nothing about these controls. See what is missing.') : 'AI read the documents.'];
    }

    /** Reads what review $r (status reading) has left to read, a document at a time, and moves it on to "review". */
    private static function readAll(array $r, callable $say): void
    {
        $units = [...array_map(fn($id) => ['doc' => (int) $id], $r['docs']['ids'] ?? []), ...array_map(fn($i) => ['file' => $i], array_keys($r['files']))];
        $most = max(20, min(Facts::MAX_FACTS, intdiv(self::FACTS_ALL, max(1, count($units))))); // a fair share each
        $sources = $r['sources'];
        $facts = $r['facts'];
        $doubt = null; // where it stood before a document that failed in a way that may not be the document's fault
        for ($i = (int) $r['read_n']; $i < count($units); $i++) {
            $u = $units[$i];
            $say('Reading ' . ($i + 1) . ' of ' . count($units) . ': ' . mb_substr((string) ($r['docs']['names'][$i] ?? 'document'), 0, 120));
            $from = count($sources);
            $name = (string) ($r['docs']['names'][$i] ?? 'Document');
            $src = [];
            $got = ['sources' => [], 'facts' => []];
            $why = null;
            try {
                [$parts, $src] = self::read((int) $r['client_id'], isset($u['doc']) ? [$u['doc']] : [], isset($u['file']) ? [$u['file'] => $r['files'][$u['file']]] : []);
                if (!$parts) {
                    $why = '"' . $name . '" was left out: it was unpublished, archived or deleted meanwhile.';
                } elseif (array_filter($parts, fn($p) => trim((string) $p['text']) !== '' || $p['bytes'] !== null)) {
                    $got = Facts::run($parts, (string) $r['client_name'], $most);
                }
            } catch (AiException | \InvalidArgumentException $e) {
                // About this document only: with others to read it's noted and the rest goes on. The limit, a wrong key, a busy provider
                // or somebody pressing Stop isn't, and ends it here (what was read is kept).
                if (count($units) === 1 || ($e instanceof AiException && !$e->material)) {
                    throw $e;
                }
                if ($e instanceof AiException && $e->doubt) {
                    if ($doubt) { // two in a row: the model or the account, most likely. Stop paying, and go on from the first of them
                        DB::run("UPDATE ai_reviews SET sources = ?, read_n = ? WHERE id = ? AND status = 'reading'", [self::enc($doubt[0]), $doubt[1], $r['id']]);
                        throw $e;
                    }
                    $doubt = [$sources, $i];
                }
                $why = str_starts_with($e->getMessage(), 'AI found nothing') ? 'AI read "' . $name . '" and found nothing in it about what the client does or requires.' : '"' . $name . '" was left out: ' . $e->getMessage();
            }
            if (!isset($e) || !($e instanceof AiException && $e->doubt)) {
                $doubt = null;
            }
            unset($e);
            if (!$src) {
                $src = [['n' => 1, 'kind' => 'document', 'document_id' => null, 'file' => null, 'part' => null, 'name' => $name, 'type' => 'page', 'title' => null, 'last_reviewed' => null, 'note' => null]];
            }
            if ($why !== null) {
                $src[0]['note'] = trim((string) $src[0]['note'] . ' ' . $why);
            }
            foreach ($src as $k => $s) {
                $sources[] = ['n' => $from + $k + 1] + ($got['sources'][$k + 1] ?? []) + $s;
            }
            if (count($got['facts']) >= $most) { // 2.56.0 never cut without saying so
                $sources[$from]['note'] = trim((string) $sources[$from]['note'] . ' AI listed the most it can from "' . $sources[$from]['name'] . "\" ($most facts), so it may have left some out. Review it on its own to be sure.");
            }
            foreach ($got['facts'] as $f) {
                $facts[] = ['id' => count($facts) + 1, 'source' => $from + (int) $f['source']] + $f;
            }
            if (!DB::run("UPDATE ai_reviews SET sources = ?, facts = ?, read_n = ? WHERE id = ? AND status = 'reading'", [self::enc($sources), self::enc($facts), $i + 1, $r['id']])->rowCount()) {
                throw new AiException('That review was discarded.');
            }
        }
        if (!$facts) {
            // Try again reads them all once more; what was left out says why
            DB::run("UPDATE ai_reviews SET sources = '[]', read_n = 0 WHERE id = ? AND status = 'reading'", [$r['id']]);
            $out = array_filter(array_map(fn($s) => (string) ($s['note'] ?? ''), $sources), fn($n) => str_contains($n, 'was left out: '));
            throw new \InvalidArgumentException('AI found nothing in ' . (count($units) === 1 ? 'that document' : 'those documents') . ' about what the client does or requires, so there is nothing to review.' . ($out ? ' ' . implode(' ', $out) : ''));
        }
        DB::run("UPDATE ai_reviews SET status = 'review' WHERE id = ? AND status = 'reading'", [$r['id']]);
    }

    /** Nothing is kept of a review that couldn't be read in the page: its row and uploads go (Jobs). */
    public static function dropJob(int $clientId, array $params): void
    {
        $r = self::load((int) ($params['review_id'] ?? 0), $clientId);
        if ($r && $r['status'] === 'reading' && (int) $r['read_n'] === 0) { // (what was read is paid for: kept)
            Uploads::forget($r['files'], self::dir());
            DB::run("DELETE FROM ai_reviews WHERE id = ? AND status = 'reading'", [$r['id']]);
        }
    }

    /** 2.59.0 The most facts one review takes, all documents together (every step sends them again). */
    private const FACTS_ALL = 400;

    /**
     * Reads the picked client documents and the stored uploads into Reader parts, with a source for each part (the
     * same order, so source n is part n): kind document (document_id) or upload (file: index in $stored, part: index
     * in that file's parts). A page's text is its HTML as plain text; a file is read from the documents folder.
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private static function read(int $clientId, array $docIds, array $stored): array
    {
        $parts = [];
        $sources = [];
        $add = function (array $p, array $src) use (&$parts, &$sources): void {
            $parts[] = $p;
            $sources[] = $src + ['n' => count($parts), 'name' => $p['name'], 'type' => $p['type'], 'note' => $p['note'], 'title' => null, 'last_reviewed' => null];
        };
        if ($docIds) {
            $in = implode(',', array_fill(0, count($docIds), '?'));
            foreach (DB::all("SELECT id, title, kind, category, template_id, COALESCE(published_html, body_html) AS body_html, file_name, file_orig, file_type FROM documents WHERE client_id = ? AND status = 'active' AND id IN ($in) ORDER BY title", [$clientId, ...$docIds]) as $d) {
                // 2.56.0 'policy': says what should happen (a policy or plan, or made from Align's template), so never proof that it does
                $src = ['kind' => 'document', 'document_id' => (int) $d['id'], 'file' => null, 'part' => null,
                    'policy' => $d['template_id'] !== null || in_array($d['category'], ['wisp', 'policy', 'procedure', 'plan'], true)];
                if ($d['kind'] !== 'file') {
                    $full = Eml::htmlToText((string) $d['body_html']);
                    $text = mb_substr($full, 0, Reader::MAX_TEXT);
                    $add(['name' => Reader::cleanName((string) $d['title']), 'type' => 'page', 'text' => $text, 'pages' => 0, 'bytes' => null,
                        'note' => trim($text) === '' ? '"' . Reader::cleanName((string) $d['title']) . '" is empty.' : (mb_strlen($full) > Reader::MAX_TEXT ? 'AI read only the first ' . number_format(Reader::MAX_TEXT) . ' characters of "' . Reader::cleanName((string) $d['title']) . '".' : null)], $src);
                    continue;
                }
                $path = Files::path($d['file_name']);
                if ($path === null || !in_array($d['file_type'], self::READ_TYPES, true)) {
                    throw new \InvalidArgumentException('"' . $d['title'] . '" has no file to read. Upload it again on its page, or leave it out.');
                }
                // Reader decides the type by the name's extension (and checks the content): the stored type, never the original name's
                $name = pathinfo(Reader::cleanName((string) ($d['file_orig'] ?: $d['title'])), PATHINFO_FILENAME) . '.' . $d['file_type'];
                foreach (Reader::read($path, $name) as $p) {
                    $p['name'] = Reader::cleanName((string) $d['title']);
                    $add($p, $src);
                }
            }
        }
        foreach ($stored as $i => $f) {
            $path = Uploads::path((string) $f['stored'], self::dir());
            if ($path === null) {
                throw new \InvalidArgumentException('An uploaded file is missing. Upload it again.');
            }
            foreach (Reader::read($path, (string) $f['name']) as $j => $p) {
                $add($p, ['kind' => 'upload', 'document_id' => null, 'file' => $i, 'part' => $j]);
            }
        }
        return [$parts, $sources];
    }

    /**
     * The batch plan for frameworks $fwIds: one group per control (2.56.0; before, controls with the same tags shared the
     * first one's answer), in framework and checklist order. Each: id (g1, g2…), controls (its id), ref, title and
     * guidance (cut to 300 characters) to show AI, and policy: whether a written document can be the proof (policyOk). $only: just these controls.
     */
    public static function plan(array $fwIds, array $only = []): array
    {
        if (!$fwIds) {
            return [];
        }
        $ids = array_map('intval', $fwIds);
        $in = implode(',', $ids);
        $only = $only ? ' AND id IN (' . implode(',', array_map('intval', $only)) . ')' : '';
        $groups = [];
        foreach (DB::all("SELECT id, framework_id, ref, title, guidance, tags FROM compliance_controls WHERE framework_id IN ($in)$only
            ORDER BY FIELD(framework_id, $in), sort, id") as $c) {
            $groups[] = ['id' => 'g' . (count($groups) + 1), 'controls' => [(int) $c['id']], 'ref' => (string) $c['ref'], 'title' => (string) $c['title'],
                'guidance' => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $c['guidance']) ?? ''), 0, 300), 'policy' => self::policyOk((string) $c['tags'], (string) $c['ref'])];
        }
        return $groups;
    }

    /**
     * 2.56.0 Whether a control (by its main tag) asks for something written: a policy, plan, procedure, notice or contract. Then a
     * document can show it's met; for any other control (also doing a risk assessment, a review or an audit, or separating
     * duties) it shows at most that somebody wrote it down (Partial). $ref: the few with such a tag that ask for more.
     */
    public static function policyOk(string $tags, string $ref = ''): bool
    {
        return !in_array($ref, ['AC.L2-3.1.22', 'AC.L1-b.1.iv', 'A.8.14'], true) && preg_match('/^\s*(gov_policy|gov_privacy_notice|ir_plan|bc_plan|vendor_contracts)\b/', $tags) === 1;
    }

    /** How many matching steps a review has (batches of BATCH groups). */
    public static function total(array $review): int
    {
        return (int) ceil(count($review['groups']) / self::BATCH);
    }

    /** Whether every batch has been matched. */
    public static function finished(array $review): bool
    {
        return (int) $review['step'] >= self::total($review);
    }

    /** JSON for a column (Unicode kept as is). */
    private static function enc(array $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** A review of client $clientId with its JSON columns decoded and its client's name, or null. */
    public static function load(int $id, int $clientId): ?array
    {
        $r = DB::one('SELECT r.*, c.name AS client_name FROM ai_reviews r JOIN clients c ON c.id = r.client_id WHERE r.id = ? AND r.client_id = ?', [$id, $clientId]);
        if (!$r) {
            return null;
        }
        foreach (['frameworks', 'sources', 'files', 'facts', 'groups', 'matches', 'docs'] as $k) {
            $r[$k] = is_string($r[$k]) ? (json_decode($r[$k], true) ?: []) : [];
        }
        return $r;
    }

    /** A client's reviews still waiting, newest first. */
    public static function waiting(int $clientId): array
    {
        return DB::all("SELECT id, status, created_name, created_at, sources, docs, frameworks FROM ai_reviews WHERE client_id = ? AND status IN ('review','reading') ORDER BY id DESC LIMIT 20", [$clientId]);
    }

    /** 2.59.0 A client's applied reviews, newest first. */
    public static function past(int $clientId, int $limit = 20): array
    {
        return DB::all("SELECT id, created_name, done_at, sources, docs, frameworks FROM ai_reviews WHERE client_id = ? AND status = 'applied' ORDER BY id DESC LIMIT " . max(1, $limit), [$clientId]);
    }

    /** Discards a waiting review, clears its facts (2.30.0) and deletes its uploads. False when it wasn't waiting (applied or discarded meanwhile). */
    public static function discard(array $review): bool
    {
        // 2.30.0 the facts AI read are cleared straight away: a discarded review is never used again
        $n = DB::run("UPDATE ai_reviews SET status = 'discarded', facts = '[]', done_by = ?, done_at = NOW() WHERE id = ? AND status IN ('review','reading')", [Auth::id(), $review['id']])->rowCount();
        if ($n) {
            Uploads::forget($review['files'], self::dir());
        }
        return $n > 0;
    }

    /**
     * Discards reviews left for KEEP_DAYS days (their uploads deleted), clears the facts of discarded reviews and of
     * reviews applied more than FACTS_DAYS days ago (2.30.0), and deletes files in dir() older than a day
     * that no waiting review lists (a review whose client was deleted, or a start that stopped half-way). Run on each
     * start and after each sync (SyncRunner, with 2.29.0's cleanup).
     */
    public static function cleanup(): void
    {
        foreach (DB::all("SELECT id, files FROM ai_reviews WHERE status IN ('review','reading') AND created_at < NOW() - INTERVAL " . self::KEEP_DAYS . ' DAY') as $r) {
            DB::run("UPDATE ai_reviews SET status = 'discarded', facts = '[]', done_at = NOW(), summary = 'Discarded after " . self::KEEP_DAYS . " days without a review.' WHERE id = ? AND status IN ('review','reading')", [$r['id']]);
            Uploads::forget(json_decode((string) $r['files'], true) ?: [], self::dir());
        }
        // 2.30.0 retention: an applied review keeps its facts FACTS_DAYS days (for drafting), then they are cleared
        // and noted in its summary; what was applied stays in the checklist, and the matches stay for the review page
        DB::run("UPDATE ai_reviews SET facts = '[]', summary = CONCAT(COALESCE(summary, ''), '\nThe facts AI read were cleared after " . self::FACTS_DAYS . " days.')
            WHERE status = 'applied' AND done_at < NOW() - INTERVAL " . self::FACTS_DAYS . " DAY AND JSON_LENGTH(facts) > 0");
        DB::run("UPDATE ai_reviews SET facts = '[]' WHERE status = 'discarded' AND JSON_LENGTH(facts) > 0");
        if (!is_dir(self::dir())) {
            return;
        }
        $keep = [];
        foreach (DB::all("SELECT files FROM ai_reviews WHERE status IN ('review','reading')") as $r) {
            foreach (json_decode((string) $r['files'], true) ?: [] as $f) {
                $keep[(string) ($f['stored'] ?? '')] = true;
            }
        }
        foreach (glob(self::dir() . '/ai-*') ?: [] as $p) {
            if (!isset($keep[basename($p)]) && filemtime($p) < time() - 86400) {
                @unlink($p);
            }
        }
    }

    // ---- What the review page shows

    /**
     * The suggested answers, worked out from the stored matches and the client's answers now. One row per control
     * of the review's frameworks whose group AI answered: id ("c<control id>"), control_id, framework_id, ref,
     * title, current (status now), current_notes, status (suggested), reason, facts (each with its source's title),
     * source (the first cited fact's source number), checked (ticked by default: only when the control isn't
     * assessed yet and (2.56.0) a quote was found in the document) and flag (why it isn't). Ordered by framework, then checklist order.
     */
    public static function rows(array $review): array
    {
        $fwIds = array_map(fn($f) => (int) $f['id'], $review['frameworks']);
        if (!$fwIds || !$review['matches']) {
            return [];
        }
        $groupOf = [];
        $by = []; // group id => the group
        foreach ($review['groups'] as $g) {
            $by[(string) $g['id']] = $g;
            foreach ($g['controls'] as $c) {
                $groupOf[(int) $c] = (string) $g['id'];
            }
        }
        $facts = array_column($review['facts'], null, 'id');
        $in = implode(',', $fwIds);
        $rows = [];
        foreach (DB::all("SELECT c.id, c.framework_id, c.ref, c.title, c.tags, COALESCE(s.status, 'not_assessed') AS current, s.notes
            FROM compliance_controls c LEFT JOIN client_control_status s ON s.control_id = c.id AND s.client_id = ?
            WHERE c.framework_id IN ($in) ORDER BY FIELD(c.framework_id, $in), c.sort, c.id", [$review['client_id']]) as $c) {
            $m = $review['matches'][$groupOf[(int) $c['id']] ?? ''] ?? null;
            if (!is_array($m)) {
                continue;
            }
            $cited = [];
            foreach ($m['fact_ids'] as $fid) {
                if (isset($facts[$fid])) {
                    $f = $facts[$fid];
                    $cited[] = $f + ['source_title' => self::sourceTitle($review, (int) $f['source'])];
                }
            }
            if (!$cited) {
                continue; // Matching::clean keeps only answers citing facts; checked again here
            }
            $fresh = $c['current'] === 'not_assessed';
            // 2.56.0 A written policy isn't proof that a setting or practice is in place: Partial at most. Ticked by default only
            // when words AI quoted are really in the document, and only for the control AI was asked about (a review started
            // before 2.56.0 answered similar controls together)
            $policy = $m['status'] === 'met' && !self::policyOk((string) $c['tags'], (string) $c['ref']) && !array_any($cited, fn($f) => ($f['kind'] ?? '') === 'done' && empty($review['sources'][$f['source'] - 1]['policy']));
            $first = (int) ($by[$groupOf[(int) $c['id']]]['controls'][0] ?? 0);
            $why = array_filter([$fresh ? null : 'Replaces what Align has', $first !== (int) $c['id'] ? 'Judged from ' . ($by[$groupOf[(int) $c['id']]]['ref'] ?? 'another control') . ', not this control' : null,
                array_any($cited, fn($f) => ($f['found'] ?? null) === true) ? null : 'Quote not confirmed',
                $m['status'] === 'met' && !$policy && !self::policyOk((string) $c['tags'], (string) $c['ref']) && ($review['sources'][$cited[0]['source'] - 1]['kind'] ?? '') === 'upload'
                    ? 'From an uploaded file: check it\'s a record, not a policy' : null]);
            $rows[] = ['id' => 'c' . $c['id'], 'control_id' => (int) $c['id'], 'framework_id' => (int) $c['framework_id'], 'ref' => (string) $c['ref'], 'title' => (string) $c['title'],
                'current' => $c['current'], 'current_notes' => $c['notes'], 'status' => $policy ? 'partial' : $m['status'],
                'reason' => trim((string) $m['reason'] . ($policy ? ' Written down, but not shown to be in place: attach proof to mark it Met.' : '')), 'facts' => $cited,
                'source' => (int) $cited[0]['source'], 'checked' => !$why, 'flag' => $why ? implode(' · ', $why) : null];
        }
        return $rows;
    }

    /** A source's title for people: its document's title (or file name), and the title AI read in it when different. */
    public static function sourceTitle(array $review, int $n): string
    {
        $s = $review['sources'][$n - 1] ?? null;
        if (!$s) {
            return 'Document ' . $n;
        }
        return (string) $s['name'] . (!empty($s['title']) && mb_strtolower((string) $s['title']) !== mb_strtolower((string) $s['name']) ? ' (' . $s['title'] . ')' : '');
    }

    /**
     * Controls of the review's frameworks assigned to the client now that AI found nothing for (no answer, or none
     * that cited a fact), leaving out those already Met or Not applicable (2.56.0), by framework id: [['ref', 'title']].
     */
    public static function gaps(array $review): array
    {
        $assigned = array_flip(array_map('intval', array_column(DB::all('SELECT framework_id FROM client_frameworks WHERE client_id = ?', [$review['client_id']]), 'framework_id')));
        $found = array_flip(array_column(self::rows($review), 'control_id'));
        $only = array_flip($review['docs']['only'] ?? []); // 2.59.0 a check of some controls says nothing about the others
        $out = [];
        foreach ($review['frameworks'] as $f) {
            if (!isset($assigned[(int) $f['id']])) {
                continue;
            }
            $out[(int) $f['id']] = [];
            foreach (DB::all("SELECT c.id, c.ref, c.title FROM compliance_controls c LEFT JOIN client_control_status s ON s.control_id = c.id AND s.client_id = ?
                WHERE c.framework_id = ? AND COALESCE(s.status, '') NOT IN ('met', 'na') ORDER BY c.sort, c.id", [$review['client_id'], $f['id']]) as $c) {
                if (!isset($found[(int) $c['id']]) && (!$only || isset($only[(int) $c['id']]))) {
                    $out[(int) $f['id']][] = $c;
                }
            }
        }
        return $out;
    }

    /**
     * Sources that look out of date: the last review AI read in them is older than STALE_MONTHS, or (a client
     * document) its own "review by" date has passed. [['title', 'why']].
     */
    public static function stale(array $review): array
    {
        $due = [];
        $ids = array_values(array_filter(array_map(fn($s) => (int) ($s['document_id'] ?? 0), $review['sources'])));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $due = array_column(DB::all("SELECT id, review_due FROM documents WHERE client_id = ? AND id IN ($in)", [$review['client_id'], ...$ids]), 'review_due', 'id');
        }
        $limit = date('Y-m-d', strtotime('-' . self::STALE_MONTHS . ' months'));
        $out = [];
        $seen = [];
        foreach ($review['sources'] as $s) {
            $why = [];
            if (!empty($s['last_reviewed']) && $s['last_reviewed'] < $limit) {
                $why[] = 'last reviewed ' . \Align\Fmt::date($s['last_reviewed']);
            }
            $d = $due[(int) ($s['document_id'] ?? 0)] ?? null;
            if ($d !== null && $d < date('Y-m-d')) {
                $why[] = 'its review was due ' . \Align\Fmt::date($d);
            }
            $key = ($s['document_id'] ?? null) !== null ? 'd' . $s['document_id'] : 'n' . $s['n'];
            if ($why && !isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = ['title' => self::sourceTitle($review, (int) $s['n']), 'why' => implode('; ', $why), 'document_id' => $s['document_id'] ?? null];
            }
        }
        return $out;
    }
}
