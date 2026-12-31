<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\DB;
use Align\Docs\Documents;
use Align\Docs\Files;
use Align\Docs\Html;
use Align\Settings;
use Align\View;

/**
 * Documents (policies, plans, procedures) with autosave, version history and portal sharing, and their templates.
 * Security assumptions: the router checks CSRF on every POST. Any signed-in staff user (viewer and up) may read every
 * document; techs and admins edit, share and restore; only admins delete documents (the whole history goes) and manage
 * templates. Bodies are untrusted HTML from the editor: every write goes through Docs\Html::clean, and the views
 * print the stored (cleaned) HTML as is. The client portal reads documents through PortalController, never here.
 * 2.20.0: a document can be an uploaded file instead (kind 'file'): Docs\Files checks and stores it and sends it
 * back with a fixed type, nosniff and a sandbox CSP; a Word file can be imported into a new editable document
 * (Docs\Docx, then Html::clean). Uploads, replacements and imports are techs and admins, and audited.
 */
final class DocumentController
{
    /** Sends a JSON response (never cached) and stops. */
    private static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data);
        exit;
    }

    /** The document with its client and editor names, or a 404 page (stops). */
    private static function find(int $id): array
    {
        $doc = Documents::load($id);
        if (!$doc) {
            http_response_code(404);
            View::render('error', ['title' => 'Document not found', 'message' => 'That document does not exist or was deleted.']);
            exit;
        }
        return $doc;
    }

    /** Documents for a list. $where is built by the caller from fixed SQL only; values go in $params. */
    private static function list(string $where, array $params): array
    {
        return DB::all("SELECT d.id, d.client_id, d.title, d.category, d.kind, d.file_type, d.file_size, d.file_orig, d.status, d.version, d.review_due, d.updated_at, d.published_version,
                LEFT(d.body_html, 3000) AS body_html, -- 2.58.0 enough for the excerpt: the texts stay in the database
                (d.kind = 'page' AND d.status = 'active' AND d.published_html IS NOT NULL AND BINARY d.published_html <> BINARY COALESCE(d.body_html, '')) AS is_pending,
                c.name AS client_name, u.name AS updated_by_name,
                (SELECT COUNT(*) FROM control_proofs p WHERE p.document_id = d.id) AS evidence_count
            FROM documents d LEFT JOIN clients c ON c.id = d.client_id LEFT JOIN users u ON u.id = d.updated_by
            WHERE $where ORDER BY d.status = 'archived', d.updated_at DESC", $params);
    }

    /** All documents, filtered by client/internal, category and status. Any signed-in staff user; the view is audited. */
    public static function index(): void
    {
        Auth::require();
        $where = ['1=1'];
        $params = [];
        $scope = query('scope');
        if ($scope === 'internal') {
            $where[] = 'd.client_id IS NULL';
        } elseif (ctype_digit($scope)) {
            $where[] = 'd.client_id = ?';
            $params[] = (int) $scope;
        } else {
            $where[] = '(d.client_id IS NULL OR (c.is_archived = 0 AND c.planning_excluded = 0))';
        }
        if (isset(Documents::CATEGORIES[query('category')])) {
            $where[] = 'd.category = ?';
            $params[] = query('category');
        }
        if (query('status') !== 'all') {
            $where[] = "d.status <> 'archived'";
        }
        if (query('show') === 'mine') { // 2.58.0
            $where[] = 'd.owner_id = ?';
            $params[] = Auth::id();
        } elseif (isset(\Align\Docs\Status::SHOW[query('show')])) {
            $ids = array_column(array_filter(\Align\Docs\Status::documents(implode(' AND ', $where), $params, false), fn($d) => \Align\Docs\Status::shows($d, query('show'))), 'id');
            $where[] = 'd.id IN (' . ($ids ? implode(',', array_map('intval', $ids)) : '0') . ')';
        }
        Audit::access('documents', 'list' . ($scope === 'internal' ? ' (internal)' : (ctype_digit($scope) ? " (client #$scope)" : ' (all)'))); // titles and excerpts (2.2.1)
        View::render('documents/index', [
            'title' => 'Documents',
            'nav' => 'documents',
            'docs' => self::list(implode(' AND ', $where), $params),
            'clients' => DB::all('SELECT id, name FROM clients WHERE is_archived = 0 AND planning_excluded = 0 ORDER BY name'),
            'show' => query('show') === 'mine' || isset(\Align\Docs\Status::SHOW[query('show')]) ? query('show') : '',
            'missed' => Auth::can('tech') ? \Align\Docs\Signing::missedBlocks() : [], // 2.56.0
            'scope' => $scope,
            'category' => query('category'),
            'status' => query('status'),
        ]);
    }

    /** 2.58.0 The Status tab: every client's documents that need something. Any signed-in staff user; the view is audited. */
    public static function status(): void
    {
        Auth::require();
        Audit::access('documents', 'status (all)');
        View::render('documents/status', ['title' => 'Documents · Status', 'nav' => 'documents', 'rows' => \Align\Docs\Status::clients()]);
    }

    /** One client's documents (and, for techs and admins, its contracts). Any signed-in staff user; the view is audited. */
    public static function clientIndex(int $id): void
    {
        Auth::require();
        $client = ClientController::load($id);
        Audit::access('documents', "list ({$client['name']})"); // its documents and contracts (2.2.1)
        View::render('documents/client', [
            'title' => $client['name'] . ' · Documents',
            'nav' => 'clients',
            'client' => $client,
            'clientNav' => 'documents',
            'docs' => self::list('d.client_id = ?' . (query('status') === 'all' ? '' : " AND d.status <> 'archived'"), [$id]),
            'status' => query('status'),
            'contracts' => Auth::can('tech') ? \Align\Contracts\Contracts::forClient($id) : [],
            'contractTemplates' => Auth::can('tech') ? \Align\Contracts\Template::all(true) : [],
            'facts' => \Align\Docs\Facts::forClient($id), // 2.39.0 client answers
            'factsPending' => Auth::can('tech') ? DocumentFactsController::pending($id) : null,
            'overview' => \Align\Docs\Overview::forClient($id), // 2.41.0 required documents across the client's frameworks
            'answerValues' => \Align\Docs\Fields::values($id), // 2.41.0 client answers
            'cfWaiting' => count(\Align\Docs\ClientFields::waiting($id)), // 2.44.0 the client's answers waiting for review
            'owners' => Auth::can('tech') ? \Align\Docs\Overview::owners() : [],
        ]);
    }

    /**
     * New document, blank or from a template filled with the client's details. Techs and admins.
     * Placeholder values are escaped by Documents::fill and the result is cleaned like any other body.
     */
    public static function create(): void
    {
        Auth::requireRole('tech');
        $clientId = (int) post('client_id') ?: null;
        $client = $clientId ? ClientController::load($clientId) : null;
        $tpl = (int) post('template_id') ? DB::one('SELECT * FROM document_templates WHERE id = ?', [(int) post('template_id')]) : null;
        $category = isset(Documents::CATEGORIES[post('category')]) ? post('category') : ($tpl['category'] ?? 'policy');
        if ($client && $tpl && post('again') !== '1' && !empty(\Align\Docs\Related::status($clientId, [$tpl])[0]['doc'])) {
            redirect("/documents/add?client=$clientId&template=" . (int) $tpl['id']); // 2.58.0 it has one: that page offers to open it, or to make another
        }
        $title = mb_substr(post('title'), 0, 255) ?: ($tpl ? $tpl['name'] : 'Untitled document');
        $id = self::make($client, $tpl, $title, $category, $tpl ? 'Created from template: ' . $tpl['name'] : 'Created');
        redirect("/documents/$id");
    }

    /**
     * 2.41.0 Saves a new Draft page for $client (null: an MSP document) from template $tpl filled with the client's
     * details and answers (Documents::fill, cleaned), or blank without a template, with a history entry ($note, plain
     * text) and the audit entry. $client comes from ClientController::load, $tpl is a document_templates row. Shared
     * by New document and the document form. Returns the new document's id.
     */
    public static function make(?array $client, ?array $tpl, string $title, string $category, string $note): int
    {
        $clientId = $client ? (int) $client['id'] : null;
        $title = mb_substr($title, 0, 255);
        $category = isset(Documents::CATEGORIES[$category]) ? $category : 'policy';
        $body = $tpl ? Html::clean(Documents::fill((string) $tpl['body_html'], $client)) : '';
        $id = DB::transaction(function () use ($clientId, $title, $category, $body, $tpl, $note) {
            $id = DB::insert('documents', [
                'client_id' => $clientId,
                'title' => $title,
                'category' => $category,
                'body_html' => $body,
                'template_id' => $tpl['id'] ?? null,
                'portal_shared' => 0, // 2.58.0 asked when it's published
                'review_due' => date('Y-m-d', strtotime('+1 year')),
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);
            Documents::snapshot(Documents::load($id), 'created', $note);
            return $id;
        });
        Audit::log('document.create', ($client ? $client['name'] . ': ' : '') . $title);
        return $id;
    }

    /** The editor (read-only for viewers). Any signed-in staff user; the view is audited. */
    public static function show(int $id): void
    {
        $u = Auth::require();
        $doc = self::find($id);
        $client = $doc['client_id'] ? ClientController::load((int) $doc['client_id']) : null;
        Audit::access('document', "#$id {$doc['title']}" . ($client ? " ({$client['name']})" : ''));
        \Align\Ai\Jobs::seen("/documents/$id"); // 2.59.0
        $file = $doc['kind'] === 'file'; // 2.20.0: an uploaded file has its own page (no editor)
        if (!$file) {
            DB::upsert('document_presence', ['document_id' => $id, 'user_id' => $u['id'], 'last_seen' => date('Y-m-d H:i:s'), 'editing' => 0], ['document_id', 'user_id']);
        }
        View::render($file ? 'documents/file' : 'documents/show', [
            'title' => $doc['title'],
            'nav' => $client ? 'clients' : 'documents',
            'client' => $client,
            'clientNav' => 'documents',
            'doc' => $doc,
            'canEdit' => Auth::can('tech'),
            'owners' => Auth::can('tech') ? \Align\Docs\Overview::owners() : [], // 2.58.0
            'state' => \Align\Docs\Status::documents('d.id = ?', [$id])[0] ?? null,
            // 2.47.0 every published version, and the latest 50 other saves
            'versions' => DB::all("SELECT v.id, v.version, v.pub_version, v.kind, v.note, v.saved_at, u.name AS saved_by_name FROM document_versions v
                LEFT JOIN users u ON u.id = v.saved_by WHERE v.document_id = ? AND (v.kind = 'publish' OR v.id >= COALESCE((SELECT MIN(x.id) FROM (SELECT id FROM document_versions
                WHERE document_id = ? AND kind <> 'publish' ORDER BY id DESC LIMIT 50) x), 0)) ORDER BY v.id DESC", [$id, $id]),
            'evidence' => DB::all('SELECT c.ref, c.title, f.name AS framework, f.id AS framework_id, c.id AS control_id, COALESCE(s.status, \'not_assessed\') AS status FROM control_proofs p
                LEFT JOIN client_control_status s ON s.client_id = p.client_id AND s.control_id = p.control_id
                JOIN compliance_controls c ON c.id = p.control_id JOIN compliance_frameworks f ON f.id = c.framework_id
                WHERE p.document_id = ? ORDER BY f.name, c.sort, c.id', [$id]),
            'editor' => !$file,
            'pdfJs' => $file && $doc['file_type'] === 'pdf',
            'related' => self::related($doc), // 2.38.1
            'factCount' => $doc['client_id'] ? count(\Align\Docs\Facts::forClient((int) $doc['client_id'])) : 0, // 2.39.0
        ] + self::signatureVars($doc) + self::formVars($doc));
    }

    /**
     * 2.41.0 The document form's state for the editor: the field keys the page uses ('fieldKeys'), the answers that
     * changed since it was filled ('stale', for an Active or Draft page: Fields::stale) and whether it can be rebuilt
     * with the form ('rebuildable': made from a template that now has named fields, and none of its own).
     */
    private static function formVars(array $doc): array
    {
        if ($doc['kind'] !== 'page' || !$doc['client_id']) {
            return ['fieldKeys' => [], 'stale' => [], 'rebuildable' => false];
        }
        $body = (string) $doc['body_html'];
        $keys = \Align\Docs\Fields::keysIn($body);
        $stale = $keys && $doc['status'] !== 'archived' ? \Align\Docs\Fields::staleFor($body, (int) $doc['client_id']) : [];
        $rebuildable = !$keys && $doc['template_id'] && $doc['status'] !== 'archived'
            && \Align\Docs\Fields::keysIn((string) DB::value('SELECT body_html FROM document_templates WHERE id = ?', [(int) $doc['template_id']]));
        return ['fieldKeys' => $keys, 'stale' => $stale, 'rebuildable' => (bool) $rebuildable];
    }

    /**
     * 2.38.1 The related-documents checklist for a client's program document (Docs\Related::DEPENDS, by the template
     * it was made from): the documents it relies on and where the client stands on each. [] for any other document.
     */
    private static function related(array $doc): array
    {
        if (!$doc['client_id'] || !$doc['template_id']) {
            return [];
        }
        $slug = DB::value('SELECT slug FROM document_templates WHERE id = ?', [(int) $doc['template_id']]);
        return \Align\Docs\Related::status((int) $doc['client_id'], \Align\Docs\Related::forTemplate(is_string($slug) ? $slug : null));
    }

    /**
     * 2.34.0 The document page's Signatures card (documents/_signatures): its requests, the client's contacts who can
     * sign, "Needs signing again", and the signature pad's script when a countersignature is waiting; (2.34.0) and the
     * Acknowledgments card's requests, "Needs acknowledging again" and the client's compliance controls. Nothing for an
     * internal document.
     */
    private static function signatureVars(array $doc): array
    {
        if (!$doc['client_id']) {
            return ['signatures' => [], 'signContacts' => [], 'resign' => null, 'acks' => [], 'ackAgain' => null, 'ackControls' => []];
        }
        $reqs = \Align\Docs\Signing::forDocument((int) $doc['id']);
        // (2.34.0) staff acknowledgments (documents/_acknowledgments): requests, "Needs acknowledging again", controls
        $acks = \Align\Docs\Acknowledging::forDocument((int) $doc['id']);
        return ['signatures' => $reqs, 'signContacts' => Auth::can('tech') ? \Align\Docs\Signing::contacts((int) $doc['client_id']) : [],
            'resign' => \Align\Docs\Signing::needsResign($doc, $reqs),
            'contractsJs' => Auth::can('tech') && array_filter($reqs, fn($r) => $r['status'] === 'countersign'),
            'acks' => $acks, 'ackAgain' => \Align\Docs\Acknowledging::needsAgain($doc, $acks),
            'ackControls' => Auth::can('tech') ? \Align\Docs\Acknowledging::controls((int) $doc['client_id']) : [],
            'linksOnce' => Auth::can('tech') ? \Align\Docs\Signing::takeOnce((int) $doc['id']) : null]; // (2.34.0) "Create link only", shown once
    }

    /**
     * Share or hide a client document in the client portal. Techs and admins; internal documents can't be shared.
     * The portal shows a shared document only while it is Active, and only to its own client's users with document access.
     */
    public static function portalShare(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::find($id);
        if (!$doc['client_id']) {
            redirect("/documents/$id");
        }
        $on = post('shared') === '1' ? 1 : 0;
        DB::run('UPDATE documents SET portal_shared = ? WHERE id = ?', [$on, $id]);
        Audit::log('document.portal_' . ($on ? 'shared' : 'hidden'), $doc['title']);
        flash('success', $on ? 'Shared in the client portal. Client users with document access can read it once it is published.' : 'Hidden from the client portal.');
        redirect("/documents/$id");
    }

    /**
     * JSON autosave with optimistic concurrency (base_version must match unless force=1). Techs and admins.
     * The row is locked while it is compared and written, so two editors can't both save on the same version.
     * Every field is checked: the body is cleaned, the category must be known, the review date a real date.
     * 2.47.0 The body is the draft (Docs\Publishing): the published text is never written here, and the
     * status isn't either (Publish and Archive set it), so an autosave can't change what the client sees.
     */
    public static function save(int $id): void
    {
        Auth::requireRole('tech');
        $base = (int) post('base_version');
        $force = post('force') === '1';
        $checkpoint = post('checkpoint') === '1';
        // Cleaned before the row is locked: parsing a large body shouldn't hold up other editors' saves.
        // body[]=… (not a string) is ignored; it used to save the word "Array"
        $body = isset($_POST['body']) && is_string($_POST['body']) ? Html::clean($_POST['body']) : null;
        $result = DB::transaction(function () use ($id, $base, $force, $checkpoint, $body) {
            \Align\Docs\Publishing::freeze($id); // 2.47.0 an Active document from before keeps its text as published
            $doc = DB::one('SELECT * FROM documents WHERE id = ? FOR UPDATE', [$id]);
            if (!$doc) {
                return ['status' => 404, 'body' => ['error' => 'Document not found']];
            }
            if ($doc['kind'] === 'file') { // 2.20.0: an uploaded file's details are saved by details()
                return ['status' => 409, 'body' => ['error' => 'This document is an uploaded file.']];
            }
            if ((int) $doc['version'] !== $base && !$force) {
                $by = DB::value('SELECT name FROM users WHERE id = ?', [$doc['updated_by']]);
                return ['status' => 409, 'body' => [
                    'conflict' => true, 'version' => (int) $doc['version'], 'updated_by' => $by,
                    'updated_at' => $doc['updated_at'], 'updated_ago' => rel_time($doc['updated_at']),
                ]];
            }
            $fields = [];
            if ($body !== null) {
                $fields['body_html'] = $body;
            }
            if (isset($_POST['title'])) {
                $fields['title'] = mb_substr(post('title'), 0, 255) ?: 'Untitled document';
            }
            if (isset($_POST['category']) && isset(Documents::CATEGORIES[post('category')])) {
                $fields['category'] = post('category');
            }
            if (isset($_POST['review_due'])) {
                // A real calendar date: 2026-02-30 used to reach the database, which refused it (error 500, nothing saved)
                $fields['review_due'] = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', post('review_due'), $d) && checkdate((int) $d[2], (int) $d[3], (int) $d[1])
                    ? post('review_due') : null;
            }
            $changed = false;
            $meta = [];
            foreach ($fields as $k => $v) {
                if ((string) $doc[$k] !== (string) $v) {
                    $changed = true;
                    if ($k !== 'body_html') {
                        $meta[] = $k === 'title' ? 'title "' . mb_substr((string) $doc[$k], 0, 80) . '" → "' . mb_substr((string) $v, 0, 80) . '"' : "$k {$doc[$k]} → $v";
                    }
                }
            }
            if (!$changed && !$checkpoint) {
                return ['status' => 200, 'body' => ['ok' => true, 'version' => (int) $doc['version'], 'saved_at' => $doc['updated_at'], 'unchanged' => true,
                    'pending' => \Align\Docs\Publishing::pending($doc), 'label' => \Align\Docs\Publishing::label($doc)]];
            }
            $now = date('Y-m-d H:i:s');
            $newVersion = (int) $doc['version'] + ($changed ? 1 : 0);
            if ($force && $changed && (int) $doc['version'] !== $base) { // 2.58.0 Keep mine: the other person's text isn't lost
                Documents::snapshot($doc, 'manual', 'Before "Keep mine" replaced it');
            }
            $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($fields)));
            DB::run("UPDATE documents SET " . ($sets ? "$sets, " : '') . "version = ?, updated_by = ?, updated_at = ? WHERE id = ?",
                [...array_values($fields), $newVersion, Auth::id(), $now, $id]);
            $fresh = DB::one('SELECT * FROM documents WHERE id = ?', [$id]);
            if ($checkpoint || Documents::snapshotDue($id)) {
                Documents::snapshot($fresh, $checkpoint ? 'manual' : 'auto', $checkpoint ? (post('note') ?: 'Saved version') : null);
            }
            return ['status' => 200, 'meta' => $meta, 'edited' => $changed, 'title' => $fresh['title'], 'body' => ['ok' => true, 'version' => $newVersion, 'saved_at' => $now, 'checkpoint' => $checkpoint,
                'body' => $force ? $fresh['body_html'] : null, 'pending' => \Align\Docs\Publishing::pending($fresh), 'label' => \Align\Docs\Publishing::label($fresh)]]; // 2.47.0
        });
        if ($result['status'] === 200 && !empty($result['body']['checkpoint'])) {
            Audit::log('document.version', "#$id v{$result['body']['version']}");
        }
        // Autosaves in the audit log (1.45): a status, title or category change every time (status decides what the
        // client portal shows); text edits once per document per 15 minutes per session, so the log stays readable
        if ($result['status'] === 200 && !empty($result['meta'])) {
            Audit::log('document.update', "#$id " . implode('; ', $result['meta']));
        } elseif ($result['status'] === 200 && !empty($result['edited'])) {
            $seen = array_filter($_SESSION['_doc_edit_logged'] ?? [], fn($t) => time() - $t < 900);
            if (!isset($seen[$id])) {
                Audit::log('document.edit', "#$id {$result['title']}");
                $seen[$id] = time();
            }
            $_SESSION['_doc_edit_logged'] = array_slice($seen, -100, null, true);
        }
        self::json($result['body'], $result['status']);
    }

    /** Presence heartbeat: records that I'm here, returns who else is and the latest version. Any signed-in staff user. */
    public static function presence(int $id): void
    {
        $u = Auth::require();
        $doc = DB::one('SELECT d.version, d.updated_at, u.name AS updated_by_name FROM documents d LEFT JOIN users u ON u.id = d.updated_by WHERE d.id = ?', [$id]);
        if (!$doc) {
            self::json(['error' => 'gone'], 404);
        }
        DB::upsert('document_presence', [
            'document_id' => $id, 'user_id' => $u['id'], 'last_seen' => date('Y-m-d H:i:s'), 'editing' => post('editing') === '1' ? 1 : 0,
        ], ['document_id', 'user_id']);
        self::json([
            'version' => (int) $doc['version'],
            'updated_by' => $doc['updated_by_name'],
            'updated_ago' => rel_time($doc['updated_at']),
            'others' => array_map(fn($p) => ['name' => $p['name'], 'initials' => initials($p['name']), 'editing' => (bool) $p['editing'],
                'avatar' => avatar_url(['id' => $p['user_id'], 'avatar_file' => $p['avatar_file']])], Documents::presence($id)),
        ]);
    }

    /**
     * The current content as JSON (to load another editor's version). Any signed-in staff user. (2.46.0) 'signed':
     * whether the current text is still what was signed, so a page open on the signed text leaves it when it isn't.
     * (2.47.0) 'pending' and 'label': the draft against the published text, for the status line.
     */
    public static function content(int $id): void
    {
        Auth::require();
        $doc = Documents::load($id);
        if (!$doc) {
            self::json(['error' => 'gone'], 404);
        }
        self::json(['version' => (int) $doc['version'], 'title' => $doc['title'], 'body' => $doc['body_html'],
            'category' => $doc['category'], 'status' => $doc['status'], 'review_due' => $doc['review_due'],
            'updated_by' => $doc['updated_by_name'], 'updated_ago' => rel_time($doc['updated_at']),
            'signed' => !empty($doc['client_id']) && \Align\Docs\Signing::signedBody($doc) !== null && !\Align\Docs\Publishing::pending($doc),
            'pending' => \Align\Docs\Publishing::pending($doc), 'label' => \Align\Docs\Publishing::label($doc)]); // 2.47.0
    }

    /** 2.59.0 What changed between a saved version and the draft now (?from=<version id>). Any signed-in staff user; audited as a view. */
    public static function compare(int $id): void
    {
        Auth::require();
        $doc = self::find($id);
        $v = DB::one('SELECT id, body_html, note, saved_at, file_name FROM document_versions WHERE id = ? AND document_id = ?', [(int) query('from'), $id]);
        if (!$v || $doc['kind'] === 'file' || !empty($v['file_name'])) {
            redirect("/documents/$id");
        }
        $client = $doc['client_id'] ? ClientController::load((int) $doc['client_id']) : null;
        Audit::access('document', "#$id {$doc['title']} (what changed)" . ($client ? " ({$client['name']})" : ''));
        \Align\Ai\Jobs::seen("/documents/$id/compare?from=" . (int) $v['id']);
        View::render('documents/compare', ['title' => $doc['title'] . ' · What changed', 'nav' => $client ? 'clients' : 'documents', 'client' => $client, 'clientNav' => 'documents',
            'doc' => $doc, 'v' => $v, 'c' => \Align\Docs\Compare::html((string) $v['body_html'], (string) $doc['body_html']), 'canEdit' => Auth::can('tech')]);
    }

    /** One saved version, read-only. Any signed-in staff user; $vid must belong to $id. The view is audited. */
    public static function version(int $id, int $vid): void
    {
        Auth::require();
        $doc = self::find($id);
        $v = DB::one('SELECT v.*, u.name AS saved_by_name FROM document_versions v LEFT JOIN users u ON u.id = v.saved_by WHERE v.id = ? AND v.document_id = ?', [$vid, $id]);
        if (!$v) {
            redirect("/documents/$id");
        }
        $client = $doc['client_id'] ? ClientController::load((int) $doc['client_id']) : null;
        Audit::access('document', "#$id {$doc['title']} version {$v['version']}" . ($client ? " ({$client['name']})" : ''));
        View::render('documents/version', [
            'pdfJs' => ($v['file_type'] ?? '') === 'pdf',
            'title' => $doc['title'] . ' · version ' . $v['version'],
            'nav' => $client ? 'clients' : 'documents',
            'client' => $client,
            'clientNav' => 'documents',
            'doc' => $doc,
            'v' => $v,
            'editor' => empty($v['file_name']),
        ]);
    }

    /**
     * Puts an old version back, after saving the current content in the history (2.20.0: for an uploaded document,
     * that version's file, which is already in the history; nothing happens, and it says why, when the file is
     * missing or the kinds don't match). Techs and admins; $vid must belong to $id. The stored version was cleaned
     * when it was saved.
     */
    public static function restore(int $id, int $vid): void
    {
        Auth::requireRole('tech');
        $doc = self::find($id);
        $v = DB::one('SELECT * FROM document_versions WHERE id = ? AND document_id = ?', [$vid, $id]);
        if (!$v) {
            redirect("/documents/$id");
        }
        $restored = DB::transaction(function () use ($v, $id) {
            // The content kept is read under the lock: an autosave between loading the page and restoring would
            // otherwise be overwritten without being in the history
            $doc = DB::one('SELECT * FROM documents WHERE id = ? FOR UPDATE', [$id]);
            if (!$doc) {
                return 'That document was deleted.'; // nothing to restore into
            }
            if ($doc['kind'] === 'file') {
                if (!Files::path($v['file_name'])) {
                    return 'That version has no file to put back (it may be missing from the server).';
                }
                // 2.20.0: an uploaded file's version puts that file back (every file stays in the history)
                DB::run('UPDATE documents SET title = ?, file_name = ?, file_orig = ?, file_type = ?, file_size = ?, file_hash = ?, pages = NULL, version = version + 1, updated_by = ?, updated_at = NOW() WHERE id = ?', [
                    $v['title'], $v['file_name'], $v['file_orig'], $v['file_type'], $v['file_size'], $v['file_hash'], Auth::id(), $id,
                ]);
                Documents::snapshot(Documents::load($id), 'restore', 'Restored version ' . $v['version'] . ' (' . $v['file_orig'] . ')');
                return null;
            }
            if (!empty($v['file_name'])) {
                return 'A file can\'t be restored into a written document.';
            }
            \Align\Docs\Publishing::freeze($id); // 2.47.0 restoring changes the draft, never the published text
            Documents::snapshot($doc, 'auto', 'Before restoring version ' . $v['version']);
            // Cleaned again (2.2.1): a version saved before a sanitizer fix would otherwise come back as it was
            DB::run('UPDATE documents SET title = ?, body_html = ?, version = version + 1, updated_by = ?, updated_at = NOW() WHERE id = ?', [
                $v['title'], Html::clean((string) $v['body_html']), Auth::id(), $id,
            ]);
            Documents::snapshot(Documents::load($id), 'restore', 'Restored version ' . $v['version'] . ' from ' . \Align\Fmt::dateTime($v['saved_at'], 'date', ' '));
            return null;
        });
        if ($restored !== null) {
            flash('error', $restored);
            redirect("/documents/$id");
        }
        Audit::log('document.restore', "#$id → v{$v['version']}");
        flash('success', ($doc['kind'] ?? 'page') === 'page' && $doc['status'] !== 'draft'
            ? 'Restored into the draft. Publish it when it\'s ready; the previous draft was saved in the history first.'
            : 'Version restored. The previous content was saved in the history first.');
        redirect("/documents/$id");
    }

    /** Deletes a document and its history (2.20.0: and its files) after typing DELETE. Admins only. Evidence links are cleared, not deleted. */
    public static function delete(int $id): void
    {
        // Deleting removes the whole version history (policies are often kept for years as compliance records): admins only (1.45)
        Auth::requireRole('admin');
        $doc = self::find($id);
        if (post('confirm') !== 'DELETE') {
            flash('error', 'Type DELETE to confirm. Or archive it to keep it but hide it.');
            redirect("/documents/$id");
        }
        $files = DB::transaction(function () use ($id, $doc) { // both or neither: evidence never points at a deleted document
            if ($doc['client_id']) {
                \Align\Compliance\Answers::lock((int) $doc['client_id']); // as every change to its answers
            }
            $files = array_column(DB::all('SELECT file_name FROM documents WHERE id = ? AND file_name IS NOT NULL FOR UPDATE', [$id]), 'file_name');
            $files = array_merge($files, array_column(DB::all('SELECT file_name FROM document_versions WHERE document_id = ? AND file_name IS NOT NULL', [$id]), 'file_name'));
            // 2.34.0 the PDFs sent for signature and the signed copies go with it (their requests cascade)
            foreach (DB::all('SELECT source_file, signed_file FROM doc_sign_requests WHERE document_id = ?', [$id]) as $sr) {
                array_push($files, $sr['source_file'], (string) $sr['signed_file']);
            }
            \Align\Compliance\Proofs::forgetDocument($id); // 2.57.0
            DB::run('DELETE FROM documents WHERE id = ?', [$id]);
            return $files;
        });
        Files::forget($files); // 2.20.0: an uploaded file's copies go with it (after the rows, so nothing points at a missing file)
        Audit::log('document.delete', ($doc['client_name'] ? $doc['client_name'] . ': ' : '') . $doc['title']);
        flash('success', "Deleted \"{$doc['title']}\".");
        redirect($doc['client_id'] ? "/clients/{$doc['client_id']}/documents" : '/documents');
    }

    /**
     * Printable copy (the browser saves it as PDF). Any signed-in staff user; audited. (2.47.0) The published text,
     * or the draft with ?draft=1 (marked DRAFT) when there are unpublished changes.
     */
    public static function print(int $id): void
    {
        Auth::require();
        $doc = self::find($id);
        if ($doc['kind'] === 'file') {
            redirect("/documents/$id/file"); // 2.20.0: an uploaded file is printed from its own program
        }
        $draft = query('draft') === '1' && \Align\Docs\Publishing::pending($doc);
        Audit::log('document.print', $doc['title'] . ($draft ? ' (draft)' : ''));
        $n = \Align\Docs\Publishing::number($doc);
        View::render('documents/print', [
            'title' => ($doc['client_name'] ? $doc['client_name'] . ' — ' : '') . $doc['title'],
            'reportTitle' => $doc['title'],
            'reportSubtitle' => trim(($doc['client_name'] ?? '') . ' · ' . ($draft || !$n ? 'Draft · Updated ' . fmt_date($doc['updated_at']) : 'Version ' . $n . ' · Published ' . fmt_date($doc['published_at'] ?: $doc['updated_at'])), ' ·'),
            'doc' => $doc,
            'printDraft' => $draft,
            'opt' => [],
            'brand' => [
                'company' => Settings::get('company_name') ?: 'Your company',
                'phone' => Settings::get('company_phone'),
                'email' => Settings::get('company_email'),
                'website' => Settings::get('company_website'),
                'footer' => $doc['client_name'] ? 'Confidential — prepared for ' . $doc['client_name'] : 'Confidential',
                'preparedBy' => $doc['updated_by_name'] ?? '',
            ],
            'docPrint' => true,
        ], 'layout/print');
    }

    // ---- 2.20.0 Uploaded files ------------------------------------------------

    /**
     * A new document from an uploaded file (PDF, Word, Excel, CSV, PNG, JPEG; Docs\Files). Techs and admins. It is
     * Active straight away (it's a finished file) and shown in the client portal only when "show in portal" is ticked.
     */
    public static function upload(): void
    {
        Auth::requireRole('tech');
        $clientId = (int) post('client_id') ?: null;
        $client = $clientId ? ClientController::load($clientId) : null;
        $back = $clientId ? "/clients/$clientId/documents" : '/documents';
        try {
            $f = Files::store($_FILES['file'] ?? []);
        } catch (\InvalidArgumentException $e) {
            flash('error', $e->getMessage());
            redirect($back);
        }
        $category = isset(Documents::CATEGORIES[post('category')]) ? post('category') : 'other';
        $title = mb_substr(trim(post('title')), 0, 255) ?: mb_substr(pathinfo($f['file_orig'], PATHINFO_FILENAME) ?: 'Uploaded file', 0, 255);
        try {
            $id = DB::transaction(function () use ($clientId, $title, $category, $f) {
            $id = DB::insert('documents', [
                'client_id' => $clientId, 'title' => $title, 'category' => $category, 'kind' => 'file', 'status' => 'active', 'body_html' => '',
                'portal_shared' => $clientId && post('portal') === '1' ? 1 : 0,
                'review_due' => date('Y-m-d', strtotime('+1 year')), 'created_by' => Auth::id(), 'updated_by' => Auth::id(),
            ] + $f);
            Documents::snapshot(Documents::load($id), 'upload', 'Uploaded ' . $f['file_orig']);
            if ($clientId && ($t = (int) DB::value('SELECT id FROM document_templates WHERE id = ?', [(int) post('counts_as')]))) { // 2.58.0 the client's own copy of a required document
                DocumentAddController::countAs($clientId, $t, $id);
            }
            return $id;
            });
        } catch (\Throwable $e) {
            Files::forget([$f['file_name']]); // nothing points at it
            throw $e;
        }
        Audit::log('document.upload', ($client ? $client['name'] . ': ' : '') . "$title ({$f['file_orig']}, " . Files::size($f['file_size']) . ')');
        flash('success', "Uploaded \"$title\".");
        redirect("/documents/$id");
    }

    /** Replaces an uploaded document's file with a new one; the old one stays in the history. Techs and admins. */
    public static function replace(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::find($id);
        if ($doc['kind'] !== 'file') {
            redirect("/documents/$id");
        }
        try {
            $f = Files::store($_FILES['file'] ?? []);
        } catch (\InvalidArgumentException $e) {
            flash('error', $e->getMessage());
            redirect("/documents/$id");
        }
        try {
            $done = DB::transaction(function () use ($id, $f) {
                if (!DB::value("SELECT 1 FROM documents WHERE id = ? AND kind = 'file' FOR UPDATE", [$id])) {
                    return false; // deleted meanwhile
                }
                $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($f)));
                DB::run("UPDATE documents SET $sets, pages = NULL, version = version + 1, updated_by = ?, updated_at = NOW() WHERE id = ?", [...array_values($f), Auth::id(), $id]);
                Documents::snapshot(Documents::load($id), 'upload', mb_substr(post('note'), 0, 200) ?: 'Replaced with ' . $f['file_orig']);
                return true;
            });
        } catch (\Throwable $e) {
            Files::forget([$f['file_name']]);
            throw $e;
        }
        if (!$done) {
            Files::forget([$f['file_name']]);
            flash('error', 'That document was deleted.');
            redirect('/documents');
        }
        Audit::log('document.replace', "#$id {$doc['title']}: {$f['file_orig']}");
        flash('success', 'Replaced. The previous file is kept in the history.');
        redirect("/documents/$id");
    }

    /**
     * Sends an uploaded document's file (?v=<version id> an earlier one; ?download=1 as a download). Any staff role;
     * audited as a view.
     */
    public static function file(int $id): void
    {
        Auth::require();
        $doc = self::find($id);
        $row = $doc;
        if (ctype_digit(query('v'))) {
            $row = DB::one('SELECT * FROM document_versions WHERE id = ? AND document_id = ?', [(int) query('v'), $id]) ?: [];
        }
        Audit::access('document', "#$id {$doc['title']} (file" . (isset($row['version']) && $row !== $doc ? ', version ' . $row['version'] : '') . ')');
        Files::send($row, query('download') === '1');
    }

    /** Saves an uploaded document's title, category, status and review date (the editor does this for pages). Techs and admins. */
    public static function details(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::find($id);
        if ($doc['kind'] !== 'file') {
            redirect("/documents/$id"); // a written document's details are saved by the editor (save())
        }
        $review = post('review_due');
        $f = [
            'title' => mb_substr(trim(post('title')), 0, 255) ?: $doc['title'],
            'category' => isset(Documents::CATEGORIES[post('category')]) ? post('category') : $doc['category'],
            'status' => isset(Documents::STATUSES[post('status')]) ? post('status') : $doc['status'],
            'review_due' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $review, $d) && checkdate((int) $d[2], (int) $d[3], (int) $d[1]) ? $review : null,
        ];
        $changes = [];
        foreach ($f as $k => $v) {
            if ((string) $doc[$k] !== (string) $v) {
                $changes[] = "$k " . mb_substr((string) $doc[$k], 0, 80) . ' → ' . mb_substr((string) $v, 0, 80);
            }
        }
        if ($changes) {
            DB::run('UPDATE documents SET title = ?, category = ?, status = ?, review_due = ?, updated_by = ?, updated_at = NOW() WHERE id = ?',
                [$f['title'], $f['category'], $f['status'], $f['review_due'], Auth::id(), $id]);
            Audit::log('document.update', "#$id " . implode('; ', $changes));
        }
        flash('success', $changes ? 'Saved.' : 'Nothing changed.');
        redirect("/documents/$id");
    }

    /**
     * Imports an uploaded Word (.docx) document into a new editable document for the same client and category (a
     * Draft, not in the portal); the uploaded file stays as it is. Techs and admins.
     */
    public static function import(int $id): void
    {
        Auth::requireRole('tech');
        $doc = self::find($id);
        $path = $doc['kind'] === 'file' && $doc['file_type'] === 'docx' ? Files::path($doc['file_name']) : null;
        if (!$path) {
            flash('error', 'Only a Word (.docx) file can be imported. Save an older .doc file as .docx in Word first.');
            redirect("/documents/$id");
        }
        try {
            $body = \Align\Docs\Docx::toHtml($path);
        } catch (\InvalidArgumentException $e) {
            flash('error', $e->getMessage());
            redirect("/documents/$id");
        }
        if (trim(Html::excerpt($body)) === '') {
            flash('error', 'No text was found in that Word file to import.');
            redirect("/documents/$id");
        }
        $new = DB::transaction(function () use ($doc, $body) {
            $new = DB::insert('documents', [
                'client_id' => $doc['client_id'], 'title' => $doc['title'], 'category' => $doc['category'], 'body_html' => $body,
                'portal_shared' => 0, 'review_due' => $doc['review_due'], 'created_by' => Auth::id(), 'updated_by' => Auth::id(),
            ]);
            Documents::snapshot(Documents::load($new), 'created', 'Imported from Word: ' . $doc['file_orig']);
            return $new;
        });
        Audit::log('document.import', "#$id {$doc['title']} → #$new");
        flash('success', 'Imported as a new editable document (a Draft, not shared). Check the layout, then publish it; you can archive the Word file once you\'re happy with it.');
        redirect("/documents/$new");
    }

    // ---- Templates (admin) ----------------------------------------------------

    /** Template list. Admins only. */
    public static function templates(): void
    {
        Auth::requireRole('admin');
        View::render('documents/templates', [
            'title' => 'Document templates',
            'nav' => 'documents',
            'templates' => DB::all('SELECT t.*, (SELECT COUNT(*) FROM documents d WHERE d.template_id = t.id) AS used FROM document_templates t ORDER BY t.is_builtin DESC, t.name'),
            'placeholders' => [...array_keys(Documents::placeholders(null)), ...array_keys(\Align\Docs\Stamp::KEYS)],
            'pending' => \Align\Compliance\Corrections::counts()['template'], // 2.38.3
        ]);
    }

    /**
     * New template, blank or copied from a document (whose body is already clean). Admins only. 2.56.0: from a client's document,
     * its published text with the client taken out (Docs\Generalize); the template then opens to be checked.
     */
    public static function templateCreate(): void
    {
        Auth::requireRole('admin');
        $from = (int) post('from_document');
        $doc = $from ? Documents::load($from) : null;
        $body = $doc ? \Align\Docs\Publishing::live($doc) : '<h1>Title</h1><p>Prepared for {{client_name}} by {{company_name}}.</p>';
        $n = 0;
        if ($doc && $doc['client_id']) {
            [$body, $n] = \Align\Docs\Generalize::html($body, (int) $doc['client_id']);
            $body = \Align\Docs\Html::clean($body);
        }
        $id = DB::insert('document_templates', [
            'name' => mb_substr(post('name'), 0, 190) ?: ($doc ? mb_substr(\Align\Docs\Generalize::title((string) $doc['title'], (string) $doc['client_name']), 0, 190) : 'New template'),
            'category' => isset(Documents::CATEGORIES[post('category')]) ? post('category') : ($doc['category'] ?? 'policy'),
            'description' => mb_substr(post('description'), 0, 1000) ?: null,
            'body_html' => $body,
        ]);
        Audit::log('template.create', (string) $id);
        if ($doc && $doc['client_id']) {
            flash('warning', 'Template made from ' . $doc['client_name'] . "'s published text, with $n client " . ($n === 1 ? 'detail' : 'details') . ' replaced by placeholders. Read it through before using it: anything else about this client (sites, systems, people) is still in it.'
                . (\Align\Docs\Generalize::finds((string) $doc['client_name']) ? '' : ' Its name is too short to search for, so it was left as it is.'));
        }
        redirect("/documents/templates/$id");
    }

    /** Template editor. Admins only. */
    public static function templateShow(int $id): void
    {
        Auth::requireRole('admin');
        $t = DB::one('SELECT * FROM document_templates WHERE id = ?', [$id]);
        if (!$t) {
            redirect('/documents/templates');
        }
        View::render('documents/template', [
            'title' => $t['name'],
            'nav' => 'documents',
            't' => $t,
            'placeholders' => [...array_keys(Documents::placeholders(null)), ...array_keys(\Align\Docs\Stamp::KEYS)],
            'editor' => true,
            'corrections' => \Align\Compliance\Corrections::forTemplate($id), // 2.38.3
        ]);
    }

    /** Saves or deletes a template. Admins only. The body is cleaned like a document's. */
    public static function templateSave(int $id): void
    {
        Auth::requireRole('admin');
        $t = DB::one('SELECT * FROM document_templates WHERE id = ?', [$id]);
        if (!$t) {
            redirect('/documents/templates');
        }
        if (post('action') === 'delete') {
            DB::run('UPDATE documents SET template_id = NULL WHERE template_id = ?', [$id]);
            DB::run('DELETE FROM document_templates WHERE id = ?', [$id]);
            Audit::log('template.delete', $t['name']);
            flash('success', 'Template deleted. Documents made from it are not affected.');
            redirect('/documents/templates');
        }
        DB::run('UPDATE document_templates SET name = ?, category = ?, description = ?, body_html = ? WHERE id = ?', [
            mb_substr(post('name'), 0, 190) ?: $t['name'],
            isset(Documents::CATEGORIES[post('category')]) ? post('category') : $t['category'],
            mb_substr(post('description'), 0, 1000) ?: null,
            is_string($_POST['body'] ?? null) ? Html::clean($_POST['body']) : $t['body_html'], // not a string: keep the text
            $id,
        ]);
        Audit::log('template.save', $t['name']);
        flash('success', 'Template saved. New documents will use this version.');
        redirect("/documents/templates/$id");
    }
}
