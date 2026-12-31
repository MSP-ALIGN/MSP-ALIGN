<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Audit;
use Align\Auth;
use Align\Integrations\Connector;
use Align\Integrations\Registry;
use Align\Settings;
use Align\View;

/**
 * Integrations: one page listing every connected service, and a page per integration (from Registry).
 *
 * Security assumptions: every action is admin-only (checked first in each); POSTs carry the CSRF token (the router
 * checks it). Secrets are never put on a page, only whether one is saved. Errors from a test are shown and audited
 * through safe_error (database and PHP errors become "an internal error"); connector messages never contain a
 * secret (see Connector::test).
 */
final class IntegrationController
{
    /** The Integrations page: every connector card by category, the last sync run and unmapped clients. */
    public static function index(): void
    {
        Auth::requireRole('admin');
        $groups = [];
        foreach (Registry::all() as $c) {
            $groups[$c->category()][] = $c;
        }
        uksort($groups, fn($a, $b) => array_search($a, Registry::CATEGORIES, true) <=> array_search($b, Registry::CATEGORIES, true));
        $last = \Align\DB::one('SELECT id, status, started_at, finished_at FROM sync_runs ORDER BY id DESC LIMIT 1');
        View::render('integrations/index', [
            'title' => 'Integrations',
            'nav' => 'integrations',
            'groups' => $groups,
            'lastRun' => $last,
            'unmapped' => \Align\Providers\Providers::anyRmm() ? (int) \Align\DB::value('SELECT COUNT(*) FROM clients c WHERE c.is_archived = 0 AND c.planning_excluded = 0 AND NOT ' . \Align\Providers\ClientLinks::rmmLinkedSql()) : 0,
        ]);
    }

    /**
     * The connector for a key from the URL; renders 404 and stops for an unknown one, and sends a connector with its
     * own page (email) there. The caller checked the role.
     */
    private static function connector(string $key): Connector
    {
        $c = Registry::get($key);
        if (!$c) {
            http_response_code(404);
            View::render('error', ['title' => 'Page not found', 'message' => 'There is no integration called that.']);
            exit;
        }
        if ($c->url() !== '/integrations/' . $key) {
            redirect($c->url());
        }
        return $c;
    }

    /** One connector's settings form. Secret fields get only true/false (saved or not), never the value. */
    public static function show(string $key): void
    {
        Auth::requireRole('admin');
        $c = self::connector($key);
        $values = [];
        foreach ($c->fields() as $f) {
            $values[$f['name']] = $f['type'] === 'secret' ? Settings::hasSecret($f['name']) : Settings::get($f['name'], isset($f['default']) ? (string) $f['default'] : null);
        }
        View::render('integrations/show', [
            'title' => $c->name(),
            'nav' => 'integrations',
            'c' => $c,
            'values' => $values,
            'status' => $c->status(),
        ]);
    }

    /**
     * Saves one connector's form (Connector::save validates it and enforces the 1.45 address rule). Audits the
     * changed setting names (never values) and raises a security alert when a secret changed. A PSA, RMM or backup
     * connector can't be saved while demo data is loaded.
     */
    public static function save(string $key): void
    {
        Auth::requireRole('admin');
        $c = self::connector($key);
        // A PSA, RMM or backup service would sync real clients in next to the made-up ones
        if (\Align\Demo\Demo::loaded() && ($c instanceof \Align\Integrations\PsaConnector || $c instanceof \Align\Integrations\RmmConnector || $c instanceof \Align\Integrations\BackupConnector)) {
            flash('error', 'Remove the demo data first (Settings → Diagnostics → Demo data): ' . $c->name() . ' would bring your real clients in next to the made-up ones.');
            redirect(setup_return('/integrations/' . $key));
        }
        // 2.12.0 The PSA in use before this save (on an install from before psa_provider was always set, the first one set up)
        $psaBefore = \Align\Providers\Providers::psaConfigured() ? \Align\Providers\Providers::psaKey() : null;
        try {
            $changed = $c->save($_POST);
        } catch (\InvalidArgumentException $e) {
            flash('error', $e->getMessage() . ' Nothing was saved.');
            redirect(setup_return('/integrations/' . $key));
        }
        // The first PSA set up becomes the install's PSA (the source of truth for clients). 2.12.0: when one was already
        // in use without the setting, that one is written down, so setting up a second PSA never switches the client list
        if ($c instanceof \Align\Integrations\PsaConnector && $c->configured() && (string) \Align\Settings::get('psa_provider', '') === '') {
            \Align\Settings::set('psa_provider', $psaBefore ?? $c->key());
            $changed[] = 'psa_provider';
        } elseif ($c instanceof \Align\Integrations\PsaConnector && $c->configured() && $psaBefore === null && !$c->inUse()
            && !\Align\DB::value('SELECT 1 FROM clients WHERE psa_id IS NOT NULL LIMIT 1')) {
            // 2.12.0 The named PSA isn't set up any more and no client came from one: this PSA takes over. Once clients
            // have come from a PSA it never switches (the other PSA's ids would land on them)
            \Align\Settings::set('psa_provider', $c->key());
            $changed[] = 'psa_provider';
        }
        // 2.49.0 the managed-services estimate switched off: its stored estimates go at once, not at the next sync
        if (in_array('budget_msp_estimate', $changed, true) && !\Align\Budget\Billing::enabled()) {
            \Align\Budget\Billing::clear();
        }
        if ($changed) {
            Audit::log('integration.save', $c->name() . ': ' . implode(', ', $changed));
            $secrets = array_filter($changed, fn($x) => in_array(preg_replace('/ \(cleared\)$/', '', $x), $c->secretNames(), true));
            if ($secrets) {
                \Align\Mail\Notify::security('Integration keys changed', $c->name() . ': ' . implode(', ', $secrets) . ' by ' . (Auth::user()['email'] ?? ''));
            }
        }
        flash('success', $changed ? $c->name() . ' saved.' . ($c->hasTest() ? ' Press Test to check the connection.' : '') : 'No changes.');
        redirect(setup_return('/integrations/' . $key));
    }

    /** Runs the connector's connection test with the saved settings; the result is flashed and audited (300 characters). */
    public static function test(string $key): void
    {
        Auth::requireRole('admin');
        $c = self::connector($key);
        try {
            flash('success', $c->name() . ': ' . $c->test());
            Audit::log('integration.test', $c->name() . ': OK');
        } catch (\Throwable $e) {
            flash('error', $c->name() . ' test failed: ' . safe_error($e));
            Audit::log('integration.test', $c->name() . ': ' . mb_substr(safe_error($e), 0, 300));
        }
        redirect(setup_return('/integrations/' . $key));
    }

    /** 2.59.0 The models the saved AI key can use, as JSON {models: [{id, name}]} or {error}. Admins only. */
    public static function aiModels(): void
    {
        Auth::requireRole('admin');
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            echo json_encode(['models' => (new \Align\Integrations\Connectors\Ai())->models()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $e) {
            echo json_encode(['error' => safe_error($e)], JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }
}
