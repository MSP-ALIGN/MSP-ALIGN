<?php
declare(strict_types=1);

namespace Align\Compliance;

use Align\Auth;
use Align\DB;

/**
 * 2.57.0 A control's proofs for a client (control_proofs): any number of the client's documents and web links, beside the
 * free text in its evidence field. client_control_status.document_id is its main document (the first, or the one the
 * API set), kept for the API, so both change together. Adding and removing goes in the control's history (Answers::log).
 *
 * Security: callers have checked the role and the control; a document must be the client's own (add checks it again), and a
 * link only http or https. Titles, labels and addresses are untrusted text: views escape them, and links open with
 * rel="noopener noreferrer". The portal shows only documents that are published and shared (shared()), never links.
 */
final class Proofs
{
    /** A proof (p) with what its document (d) says about its date and state. The file's date is when its newest version was uploaded (2.60.0). */
    public const FIELDS = "p.*, d.title, d.status AS doc_status, d.kind AS doc_kind, d.category AS doc_category, d.portal_shared, d.published_at, d.published_version, d.review_due, d.file_hash, d.created_at AS doc_created,
        (SELECT MAX(v.saved_at) FROM document_versions v WHERE v.document_id = d.id AND v.kind = 'upload') AS file_at";

    /** Most proofs one control can have. */
    public const MAX = 30;

    /** A client's proofs by control id, oldest first; for one framework, or one control. */
    public static function forClient(int $clientId, ?int $frameworkId = null, ?int $controlId = null): array
    {
        $out = [];
        foreach (DB::all('SELECT ' . self::FIELDS . ', u.name AS by_name FROM control_proofs p
            JOIN compliance_controls c ON c.id = p.control_id LEFT JOIN documents d ON d.id = p.document_id LEFT JOIN users u ON u.id = p.created_by
            WHERE p.client_id = ?' . ($frameworkId ? ' AND c.framework_id = ' . $frameworkId : '') . ($controlId ? ' AND p.control_id = ' . $controlId : '') . ' ORDER BY p.id', [$clientId]) as $p) {
            $out[(int) $p['control_id']][] = $p;
        }
        return $out;
    }

    /** Those of $proofs the client may see: published documents shared in the portal. */
    public static function shared(array $proofs): array
    {
        return array_values(array_filter($proofs, fn($p) => $p['document_id'] !== null && $p['doc_status'] === 'active' && $p['portal_shared']));
    }

    /** A proof's name: the document's title, the link's label or its address. */
    public static function name(array $p): string
    {
        return $p['document_id'] !== null ? (string) ($p['title'] ?? 'Document') : (string) (($p['label'] ?? '') !== '' ? $p['label'] : $p['url']);
    }

    /** A web address as stored, or null when it isn't one a link may open. */
    public static function url(string $url): ?string
    {
        $url = trim($url);
        return strlen($url) <= 2000 && preg_match('~^https?://[^\s<>"]+$~i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    /** Adds a document or a link ($source for the history: Answers::SOURCES). Returns null, or why not (a sentence for the person). */
    public static function add(int $clientId, int $controlId, ?int $documentId, ?string $url = null, ?string $label = null, string $source = 'person'): ?string
    {
        if ($documentId !== null) {
            $name = DB::value('SELECT title FROM documents WHERE id = ? AND client_id = ?', [$documentId, $clientId]);
            if ($name === null || $name === false) {
                return 'Pick one of this client\'s documents.';
            }
        } else {
            $url = self::url((string) $url);
            if ($url === null) {
                return 'Enter a web address that starts with https:// or http://.';
            }
            $label = mb_substr(trim((string) $label), 0, 190) ?: null;
            $name = $label ?? $url;
        }
        return DB::transaction(function () use ($clientId, $controlId, $documentId, $url, $label, $name, $source) {
            Answers::lock($clientId);
            $main = Answers::get($clientId, $controlId, true)['document_id'];
            if ($main !== null) { // always one of them (as follow() keeps it), whatever wrote it
                self::follow($clientId, $controlId, null, (int) $main, null);
            }
            $have = DB::all('SELECT document_id, url FROM control_proofs WHERE client_id = ? AND control_id = ? FOR UPDATE', [$clientId, $controlId]);
            if (array_any($have, fn($p) => $documentId !== null ? (int) $p['document_id'] === $documentId : $p['url'] === $url)) {
                return 'That is already a proof of this control.';
            }
            if (count($have) >= self::MAX) {
                return 'A control can have up to ' . self::MAX . ' proofs.';
            }
            DB::insert('control_proofs', ['client_id' => $clientId, 'control_id' => $controlId, 'document_id' => $documentId, 'url' => $documentId !== null ? null : $url,
                'label' => $documentId !== null ? null : $label, 'created_by' => Auth::id()]);
            if ($documentId !== null && $main === null) {
                self::main($clientId, $controlId, $documentId);
            } elseif ($main === null) {
                self::main($clientId, $controlId, null);
            }
            Answers::log($clientId, $controlId, ['proof' => [null, $name]], $source, null, Auth::id());
            return null;
        });
    }

    /** Takes a proof off (the document itself stays). False when it isn't this control's. */
    public static function remove(int $clientId, int $controlId, int $id): bool
    {
        return DB::transaction(function () use ($clientId, $controlId, $id) {
            Answers::lock($clientId);
            $main = Answers::get($clientId, $controlId, true)['document_id'];
            $p = DB::one('SELECT p.*, d.title FROM control_proofs p LEFT JOIN documents d ON d.id = p.document_id WHERE p.id = ? AND p.client_id = ? AND p.control_id = ?', [$id, $clientId, $controlId]);
            if (!$p) {
                return false;
            }
            DB::run('DELETE FROM control_proofs WHERE id = ?', [$id]);
            if ($p['document_id'] !== null && (int) $p['document_id'] === (int) $main) {
                self::next($clientId, $controlId);
            }
            Answers::log($clientId, $controlId, ['proof' => [self::name($p), null]], 'person', null, Auth::id());
            return true;
        });
    }

    /** document_id was changed from $old to $new by a caller that knows only one document: $new takes $old's place.
     * Cleared, only that one goes: another isn't promoted, so clearing again (a nightly sync) changes nothing more. */
    public static function follow(int $clientId, int $controlId, ?int $old, ?int $new, ?int $user): void
    {
        if ($old !== null) {
            DB::run('DELETE FROM control_proofs WHERE client_id = ? AND control_id = ? AND document_id = ?', [$clientId, $controlId, $old]);
        }
        if ($new !== null) {
            DB::run('INSERT IGNORE INTO control_proofs (client_id, control_id, document_id, created_by) SELECT ?, ?, id, ? FROM documents WHERE id = ? AND client_id = ?', [$clientId, $controlId, $user, $new, $clientId]);
        }
    }

    /** A document is about to be deleted: its proofs go, and where it was the main one the next takes its place. */
    public static function forgetDocument(int $documentId): void
    {
        $rows = DB::all('SELECT client_id, control_id FROM control_proofs WHERE document_id = ? UNION SELECT client_id, control_id FROM client_control_status WHERE document_id = ?', [$documentId, $documentId]);
        $title = (string) DB::value('SELECT title FROM documents WHERE id = ?', [$documentId]);
        $main = array_column(DB::all('SELECT control_id FROM client_control_status WHERE document_id = ?', [$documentId]), 'control_id', 'control_id');
        DB::run('DELETE FROM control_proofs WHERE document_id = ?', [$documentId]);
        foreach ($rows as $r) {
            if (isset($main[$r['control_id']])) {
                self::next((int) $r['client_id'], (int) $r['control_id']);
            }
            Answers::log((int) $r['client_id'], (int) $r['control_id'], ['proof' => [$title, null]], 'person', 'The document was deleted', Auth::id());
        }
    }

    /** Makes the control's first document proof its main one, or none. */
    private static function next(int $clientId, int $controlId): void
    {
        self::main($clientId, $controlId, ((int) DB::value('SELECT document_id FROM control_proofs WHERE client_id = ? AND control_id = ? AND document_id IS NOT NULL ORDER BY id LIMIT 1', [$clientId, $controlId])) ?: null);
    }

    /** Sets the main document; an answer's row is made when a proof comes first. */
    private static function main(int $clientId, int $controlId, ?int $documentId): void
    {
        DB::run('INSERT INTO client_control_status (client_id, control_id, document_id, updated_by) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE document_id = VALUES(document_id), updated_by = VALUES(updated_by)',
            [$clientId, $controlId, $documentId, Auth::id()]);
    }
}
