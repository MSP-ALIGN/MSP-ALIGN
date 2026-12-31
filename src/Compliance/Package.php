<?php
declare(strict_types=1);

namespace Align\Compliance;

use Align\Ai\Jobs;
use Align\Audit;
use Align\Auth;
use Align\Branding;
use Align\Contracts\PdfRender;
use Align\DB;
use Align\Docs\Documents;
use Align\Docs\Files;
use Align\Fmt;
use Align\Security;

/**
 * 2.60.0 An audit package: one ZIP for a client and framework, from the answers as they are now or from a finished review, with
 *   1 Report.pdf              the score and every control with its response for the auditor, evidence, owner and proofs
 *   2 Index by control.csv    each control with the files that prove it
 *   3 Recurring tasks.csv     the recurring compliance tasks and every time they were done
 *   Proof/, Policies/         the files, and written documents as PDF with their newest signed copy
 *   Read me.txt               what is in it, and what was left out and why
 * Made in the background (Ai\Jobs, kind package), kept KEEP_DAYS days outside the web folder, then deleted (purge).
 *
 * Security: techs and admins only (the controllers check; the job runs as the person who asked). Every document is read with the client's
 * id, also those a finished review names, so another client's can't get in. Names inside the ZIP are made safe (name()), CSV cells go through
 * Security::csvCell, and the PDF from escaped HTML. Internal notes only when asked for. Links are listed, never fetched.
 */
final class Package
{
    /** Days a package can be downloaded. */
    public const KEEP_DAYS = 7;

    /** Where packages are kept. */
    public static function dir(): string
    {
        return Branding::uploadDir() . '/packages';
    }

    /** Asks for a package and returns where to go. $reviewId: a finished review of the client and framework (checked by the caller), or null for today's answers. */
    public static function request(array $client, array $fw, ?int $reviewId, bool $notes): string
    {
        self::purge();
        $cid = (int) $client['id'];
        // Pressed twice: the one being made
        foreach (DB::all("SELECT id FROM compliance_packages WHERE client_id = ? AND framework_id = ? AND review_id <=> ? AND notes = ? AND status = 'making'", [$cid, $fw['id'], $reviewId, (int) $notes]) as $p) {
            if ($j = Jobs::busy($cid, 'package', 'package_id', (int) $p['id'])) {
                return '/ai/jobs/' . (int) $j['id'];
            }
        }
        $id = DB::insert('compliance_packages', ['client_id' => $cid, 'framework_id' => (int) $fw['id'], 'framework' => mb_substr((string) $fw['name'], 0, 190), 'review_id' => $reviewId, 'notes' => (int) $notes,
            'created_by' => Auth::id(), 'created_name' => Auth::user()['name'] ?? null]);
        Audit::log('compliance.package', "{$client['name']} / {$fw['name']}: asked for an audit package" . ($notes ? ' with internal notes' : ''));
        return Jobs::start('package', $client, 'Audit package: ' . $fw['name'], ['package_id' => $id], "/clients/$cid/compliance/{$fw['id']}/package");
    }

    /** The client's packages of the framework that can still be downloaded, newest first. */
    public static function ready(int $clientId, int $frameworkId): array
    {
        return DB::all("SELECT p.*, r.name AS review_name FROM compliance_packages p LEFT JOIN compliance_reviews r ON r.id = p.review_id WHERE p.client_id = ? AND p.framework_id = ? AND p.status = 'ready' AND p.ready_at > ? ORDER BY p.id DESC",
            [$clientId, $frameworkId, date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)]);
    }

    /** One of the client's packages with the full path of its file, or null when it's gone or over. */
    public static function file(int $clientId, int $id): ?array
    {
        $p = DB::one("SELECT * FROM compliance_packages WHERE id = ? AND client_id = ? AND status = 'ready' AND ready_at > ?", [$id, $clientId, date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)]);
        $path = $p ? self::path($p['file_name']) : null;
        return $path ? $p + ['path' => $path] : null;
    }

    /** The full path of a package's file, or null for a name that isn't ours or a file that's gone. */
    private static function path(?string $name): ?string
    {
        return $name && preg_match('/^audit-[a-f0-9]{32}\.zip$/', $name) && is_file(self::dir() . '/' . $name) ? self::dir() . '/' . $name : null;
    }

    /** Deletes packages past KEEP_DAYS, and files no package uses (its client was deleted, or making it was cut off). Returns how many files went. */
    public static function purge(): int
    {
        DB::run("UPDATE compliance_packages SET status = 'deleted', file_name = NULL WHERE status = 'ready' AND ready_at <= ?", [date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)]);
        $keep = array_flip(array_column(DB::all('SELECT file_name FROM compliance_packages WHERE file_name IS NOT NULL'), 'file_name'));
        $n = 0;
        foreach (glob(self::dir() . '/audit-*') ?: [] as $f) {
            if (!isset($keep[basename($f)]) && filemtime($f) < time() - (str_ends_with($f, '.zip') ? 600 : 86400)) { // (one just made isn't in the table yet)
                $n += @unlink($f) ? 1 : 0;
            }
        }
        return $n;
    }

    /** A name for a file in the ZIP: no slashes, dots first, control characters or names Windows refuses; at most 100 characters. */
    public static function name(string $s, string $ext = ''): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $s) ?? '') ?? '', " .\t");
        $s = mb_substr($s === '' || preg_match('/^(con|prn|aux|nul|com\d|lpt\d)$/i', $s) ? "File $s" : $s, 0, 100);
        return rtrim($s, ' .') . ($ext !== '' ? ".$ext" : '');
    }

    /**
     * What an auditor would miss, before it's made: [[title, [control refs and titles, or documents]], …]. $copy: Reviews::copy(), of today
     * or a finished review.
     */
    public static function missing(array $copy): array
    {
        $cs = $copy['controls'];
        $pick = fn(callable $f): array => array_map(fn($c) => trim($c['ref'] . ' ' . $c['title']), array_values(array_filter($cs, $f)));
        $done = fn($c) => in_array($c['status'], ['met', 'partial'], true);
        $out = [
            ['No answer yet', $pick(fn($c) => $c['status'] === 'not_assessed')],
            ['Met or Partial without proof', $pick(fn($c) => $done($c) && !array_filter($c['proofs'], Drift::counts(...)) && trim((string) $c['evidence']) === '')],
            ['May have slipped: an automatic check says otherwise', $pick(fn($c) => $c['slip'] !== null)],
            ['Proof that is only a link, which can\'t go in the package', $pick(fn($c) => $done($c) && $c['proofs'] && !array_filter($c['proofs'], fn($p) => isset($p['document_id'])))],
            ['No response for the auditor', $pick(fn($c) => $c['status'] !== 'not_assessed' && trim((string) $c['response']) === '')],
        ];
        $docs = array_map(fn($t) => $t['name'] . ' (' . ['missing' => 'missing', 'draft' => 'not published', 'overdue' => 'review overdue'][$t['state']] . ')', array_values(array_filter($copy['required'] ?? [], fn($t) => $t['state'] !== 'active')));
        $late = array_map(fn($t) => $t['label'] . ', due ' . Fmt::date($t['next_due']), array_values(array_filter($copy['tasks'] ?? [], fn($t) => $t['late'])));
        $out[] = ['Required documents', $docs];
        $out[] = ['Recurring tasks that are overdue', $late];
        return array_values(array_filter($out, fn($x) => $x[1]));
    }

    /** Makes package $params['package_id'] (Jobs). $say: tells how far it is. */
    public static function job(array $client, array $params, callable $say): array
    {
        $cid = (int) $client['id'];
        $p = DB::one("SELECT * FROM compliance_packages WHERE id = ? AND client_id = ? AND status = 'making'", [(int) $params['package_id'], $cid]);
        $fw = $p ? DB::one('SELECT f.* FROM compliance_frameworks f JOIN client_frameworks cf ON cf.framework_id = f.id AND cf.client_id = ? WHERE f.id = ?', [$cid, $p['framework_id']]) : null;
        if (!$fw) {
            throw new \InvalidArgumentException('The framework was removed from this client.');
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new \InvalidArgumentException('PHP\'s zip extension isn\'t installed on this server.');
        }
        $r = $p['review_id'] ? Reviews::load($cid, (int) $p['review_id']) : null;
        $say('Reading the answers');
        $copy = $r ? $r['copy'] : Reviews::copy($cid, $fw);
        $fw = $r ? ['name' => $r['framework']] + $fw : $fw; // as it was called then
        if (!is_dir(self::dir()) && !@mkdir(self::dir(), 0750, true) && !is_dir(self::dir())) {
            throw new \InvalidArgumentException('Align can\'t write to its upload folder.');
        }
        $name = 'audit-' . bin2hex(random_bytes(16));
        $tmp = self::dir() . "/$name.part";
        try {
            [$n, $left] = self::write($tmp, $client, $fw, $r, $copy, (bool) $p['notes'], $say, (int) ($params['job_id'] ?? 0));
            if (!rename($tmp, self::dir() . "/$name.zip")) {
                throw new \RuntimeException('The package couldn\'t be saved.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        $size = (int) filesize(self::dir() . "/$name.zip");
        DB::run("UPDATE compliance_packages SET status = 'ready', file_name = ?, file_size = ?, left_out = ?, ready_at = NOW() WHERE id = ?", ["$name.zip", $size, $left ? json_encode($left, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null, $p['id']]);
        Audit::log('compliance.package', "{$client['name']} / {$fw['name']}: audit package made ($n files, " . Files::size($size) . ')');
        return ['url' => "/clients/$cid/compliance/{$fw['id']}/package", 'message' => 'The audit package is ready: ' . $n . ' ' . ($n === 1 ? 'file' : 'files') . ', ' . Files::size($size) . '.' . ($left ? ' ' . count($left) . ' left out: see below.' : '')];
    }

    /** Writes the ZIP to $path. Returns [how many proof and policy files are in it, what was left out as sentences]. */
    private static function write(string $path, array $client, array $fw, ?array $r, array $copy, bool $notes, callable $say, int $job): array
    {
        $cid = (int) $client['id'];
        // Each document once, whichever controls it proves; then the required documents nobody linked
        $want = [];
        foreach ($copy['controls'] as $c) {
            foreach ($c['proofs'] as $x) {
                if (isset($x['document_id'])) {
                    $want[(int) $x['document_id']] ??= $x;
                }
            }
        }
        foreach ($copy['required'] ?? [] as $t) {
            if (($t['doc']['status'] ?? '') === 'active') {
                $want[(int) $t['doc']['document_id']] ??= $t['doc'];
            }
        }
        $files = $left = $used = $about = [];
        $total = 0;
        $z = new \ZipArchive();
        if ($z->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The package couldn\'t be started.');
        }
        $put = function (string $folder, string $base, string $ext, ?string $file, string $bytes = '') use ($z, &$used, &$total): string {
            $n = self::name($base, $ext);
            for ($i = 2; isset($used[mb_strtolower("$folder/$n")]); $i++) {
                $n = self::name(mb_substr($base, 0, 90) . " ($i)", $ext);
            }
            $used[mb_strtolower("$folder/$n")] = true;
            $total += $file !== null ? (int) filesize($file) : strlen($bytes);
            if (!($file !== null ? $z->addFile($file, "$folder/$n") : $z->addFromString("$folder/$n", $bytes))) {
                throw new \RuntimeException('A file couldn\'t be added to the package.');
            }
            return "$folder/$n";
        };
        try {
            $k = 0;
            foreach ($want as $id => $was) {
                $k++;
                $say("Adding file $k of " . count($want));
                if ($job && DB::value('SELECT cancel FROM ai_jobs WHERE id = ?', [$job])) {
                    throw new \Align\Ai\AiException('Stopped.', stopped: true);
                }
                $d = DB::one('SELECT * FROM documents WHERE id = ? AND client_id = ?', [$id, $cid]);
                $title = (string) ($d['title'] ?? $was['name'] ?? 'A document');
                if (!$d) {
                    $left[] = "\"$title\" was deleted since.";
                    continue;
                }
                $folder = in_array($d['category'], ['wisp', 'policy', 'procedure', 'plan'], true) ? 'Policies' : 'Proof';
                if ($d['kind'] === 'file') {
                    // For a finished review, the file as it was then: the same fingerprint, now or in the document's history
                    $f = $d;
                    if (($was['hash'] ?? null) !== null && $r && $was['hash'] !== $d['file_hash']) {
                        $f = DB::one('SELECT * FROM document_versions WHERE document_id = ? AND file_hash = ? ORDER BY id DESC LIMIT 1', [$id, $was['hash']]);
                    }
                    $file = $f ? Files::path($f['file_name']) : null;
                    if (!$file) {
                        $left[] = "\"$title\": " . ($f ? 'its file is missing on the server.' : 'the file from the time of the review is no longer kept.');
                        continue;
                    }
                    $files[$id][] = $put($folder, $title, (string) $f['file_type'], $file);
                } else {
                    $html = $d['published_html'];
                    $v = (int) $d['published_version'];
                    if ($r && ($was['version'] ?? $v) !== $v) {
                        $v = (int) $was['version'];
                        $html = DB::value("SELECT body_html FROM document_versions WHERE document_id = ? AND pub_version = ? AND kind = 'publish' ORDER BY id DESC LIMIT 1", [$id, $v]);
                    }
                    if ((string) $html === '') {
                        $left[] = "\"$title\" " . ($v ? "version $v, from the time of the review, is no longer kept." : 'isn\'t published, so it\'s left out.');
                        continue;
                    }
                    $files[$id][] = $put($folder, $title, 'pdf', null, PdfRender::document($title, "{$client['name']} · Version $v" . ($d['published_at'] && $v === (int) $d['published_version'] ? ' · ' . Fmt::date($d['published_at'], 'long') : ''), (string) $html, $title));
                }
                // The newest signed copy; for a finished review, the newest from before it. It may be of an earlier version: its name says which
                $s = DB::one("SELECT signed_file, completed_at, doc_version, doc_content_hash FROM doc_sign_requests WHERE document_id = ? AND client_id = ? AND kind = 'signature' AND status = 'completed' AND signed_file LIKE 'doc-%'" . ($r ? ' AND completed_at <= ?' : '') . ' ORDER BY id DESC LIMIT 1', [$id, $cid, ...($r ? [$r['finished_at']] : [])]);
                if ($s && ($file = Files::path($s['signed_file']))) {
                    // The text it was signed for against the one that's packed (numbers from before 2.47.0 were counted differently)
                    $other = $d['kind'] !== 'file' && !hash_equals((string) $s['doc_content_hash'], \Align\Docs\Signing::contentHash(['kind' => 'page', 'status' => 'active', 'published_html' => $html, 'body_html' => $html, 'published_version' => $v]));
                    $sv = $other && (int) $s['doc_version'] < $v ? (int) $s['doc_version'] : null;
                    $files[$id][] = $put($folder, "$title - signed " . ($other ? ($sv ? "version $sv " : 'earlier version ') : '') . substr((string) $s['completed_at'], 0, 10), 'pdf', $file);
                    if ($other) {
                        $about[] = "\"$title\": " . ($sv ? "version $sv" : 'an earlier version') . " is the newest that was signed; version $v is the one in force.";
                    }
                }
                if (($free = @disk_free_space(self::dir())) !== false && $free < $total + 100 * 1048576) {
                    throw new \InvalidArgumentException('There isn\'t enough free disk space for this package (' . Files::size($total) . ' or more).');
                }
            }
            $say('Writing the report and the index');
            $names = fn(array $c): array => array_merge(...array_map(fn($x) => isset($x['document_id']) ? ($files[(int) $x['document_id']] ?? [$x['name'] . ' (not included)']) : [trim($x['name'] . ' ' . ($x['name'] !== $x['url'] ? $x['url'] : ''))], $c['proofs']));
            $z->addFromString('1 Report.pdf', self::report($client, $fw, $r, $copy, $notes, $names));
            $rows = [['Section', 'Ref', 'Control', 'Status', 'Response', 'Evidence', 'Owner', 'Due', 'Files and links', ...($r ? ['Looked at by', 'Looked at on'] : []), ...($notes ? ['Internal notes'] : [])]];
            foreach ($copy['controls'] as $c) {
                $rows[] = [$c['section'], $c['ref'], $c['title'], Compliance::STATUSES[$c['status']][0], $c['response'], $c['evidence'], $c['owner'], $c['due_date'], implode("\n", $names($c)), ...($r ? [$c['checked_by'], substr((string) $c['checked_at'], 0, 10)] : []), ...($notes ? [$c['notes']] : [])];
            }
            $z->addFromString('2 Index by control.csv', self::csv($rows));
            $rows = [['Task', 'Every (months)', 'Done on', 'By', 'Document', 'Next due', ...($notes ? ['Internal note'] : [])]];
            foreach ($copy['tasks'] ?? [] as $t) {
                foreach ($t['log'] ?: [['done_on' => 'Not done yet', 'note' => '', 'by' => '', 'document' => '']] as $l) {
                    $rows[] = [$t['label'], $t['every'], $l['done_on'], $l['by'], $l['document'], $t['next_due'], ...($notes ? [$l['note']] : [])];
                }
            }
            $z->addFromString('3 Recurring tasks.csv', self::csv($rows));
            $z->addFromString('Read me.txt', str_replace("\n", "\r\n", "Audit package\n\n{$client['name']}\n{$fw['name']}\n" . ($r ? "{$r['name']}, finished " . Fmt::date($r['finished_at'], 'long') . "\nFingerprint of the review (SHA-256): {$r['snapshot_hash']}\n" : 'The answers as of ' . Fmt::date(time(), 'long') . "\n")
                . "Prepared by " . self::company() . ' on ' . Fmt::dateTime(time(), 'long') . "\n\n1 Report.pdf: the score and every control.\n2 Index by control.csv: which files prove each control.\n3 Recurring tasks.csv: the recurring work and when it was done.\nPolicies and Proof: the files.\n"
                . ($about ? "\nSignatures:\n- " . implode("\n- ", $about) . "\n" : '')
                . ($left ? "\nLeft out:\n- " . implode("\n- ", $left) . "\n" : '')));
        } catch (\Throwable $e) {
            $z->unchangeAll(); // else closing it, on the way out, would still write everything added so far
            throw $e;
        }
        $say('Saving the package');
        if (!$z->close()) {
            throw new \RuntimeException('The package couldn\'t be saved. A file may have been deleted meanwhile, or the disk is full.');
        }
        return [array_sum(array_map(count(...), $files)), $left];
    }

    /** The provider's name. */
    private static function company(): string
    {
        return (string) (\Align\Settings::get('company_name') ?: 'Your IT provider');
    }

    /** Rows as CSV for Excel (UTF-8 with its mark). */
    private static function csv(array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\u{FEFF}");
        foreach ($rows as $r) {
            fputcsv($h, array_map(Security::csvCell(...), $r), escape: '');
        }
        rewind($h);
        return (string) stream_get_contents($h);
    }

    /** The report as PDF. $names: a control's files and links as they're called in the package. */
    private static function report(array $client, array $fw, ?array $r, array $copy, bool $notes, callable $names): string
    {
        $s = $copy['score'];
        $line = fn(string $label, mixed $v): string => trim((string) $v) === '' ? '' : '<p><strong>' . e($label) . ':</strong> ' . nl2br(e(trim((string) $v))) . '</p>';
        $about = trim((string) ($copy['description'] ?? ''));
        $h = $about !== '' ? '<p>' . e($about) . '</p>' : '';
        $h .= '<h2>Summary</h2><p><strong>Score: ' . e((string) $s['label']) . '</strong> (' . (int) $s['assessed'] . '% assessed)</p><ul>';
        foreach (Compliance::STATUSES as $k => [$l]) {
            $h .= '<li>' . e($l) . ': ' . (int) $s[$k] . '</li>';
        }
        $h .= '</ul>' . ($r ? '<p>' . e("{$r['name']}, finished " . Fmt::date($r['finished_at'], 'long') . ' by ' . ($r['finished_name'] ?: 'unknown') . '.' . ($r['unchecked'] ? " {$r['unchecked']} controls weren't looked at in it." : '')) . '</p>' : '');
        $section = null;
        foreach ($copy['controls'] as $c) {
            if ($c['section'] !== $section) {
                $section = $c['section'];
                $h .= '<h2>' . e((string) $section) . '</h2>';
            }
            $h .= '<h3>' . e(trim($c['ref'] . ' ' . $c['title'])) . '</h3>' . $line('Status', Compliance::STATUSES[$c['status']][0]) . $line('Response', $c['response']) . $line('Evidence', $c['evidence'])
                . $line('Owner', $c['owner']) . $line('Due', $c['due_date'] && !in_array($c['status'], ['met', 'na'], true) ? Fmt::date($c['due_date']) : '') . $line('Internal notes', $notes ? $c['notes'] : '');
            if ($list = $names($c)) {
                $h .= '<p><strong>Proof:</strong></p><ul>' . implode('', array_map(fn($n) => '<li>' . e($n) . '</li>', $list)) . '</ul>';
            }
        }
        return PdfRender::document($fw['name'] . ': audit report', $client['name'] . ' · ' . ($r ? $r['name'] : Fmt::date(time(), 'long')) . ' · ' . self::company(), $h, $client['name'] . ' · ' . $fw['name'] . ' · Confidential');
    }
}
