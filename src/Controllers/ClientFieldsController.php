<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Docs\ClientFields;
use Align\Docs\Fields;
use Align\View;

/**
 * 2.44.0 The client's page for answers for documents sent from the Answers for documents form (Docs\ClientFields):
 * /portal/details/{token}, no sign-in. Each question shows with its help text and the value Align has now, filled in
 * to confirm or correct. The link closes once every question is answered (until then it shows the rest); the answers
 * wait for the MSP's staff to accept them.
 *
 * Security assumptions: the token is the only key (32 random bytes, looked up by its SHA-256 hash); an unknown,
 * expired, cancelled or answered link shows the same "expired" page, so it never says which. Answers are checked by
 * ClientFields::answer (only the request's unanswered fields, each cleaned by Fields::clean). POSTs are CSRF-checked
 * by the router. Everything is printed with e(). Nothing about the client beyond its name, the questions and the
 * values for those questions is shown.
 */
final class ClientFieldsController
{
    /** The open request for the token, or the expired page and exit. */
    private static function load(string $token): array
    {
        $r = ClientFields::byToken($token);
        if (!$r) {
            http_response_code(404);
            View::render('docack/expired', ['title' => 'Link expired', 'company' => WelcomeController::company()], 'layout/welcome');
            exit;
        }
        return $r;
    }

    /** The questions. */
    public static function show(string $token): void
    {
        $r = self::load($token);
        View::render('details/show', ['title' => 'Details for your policies', 'company' => WelcomeController::company(), 'r' => $r, 'token' => $token],
            'layout/welcome');
    }

    /**
     * POST: the answers (v[field key] = value; (review) c[field key] = 1 for "Doesn't apply"). At least one is needed.
     * The thank-you page says how many are still open on the link.
     */
    public static function save(string $token): void
    {
        $r = self::load($token);
        $v = is_array($_POST['v'] ?? null) ? $_POST['v'] : [];
        $c = is_array($_POST['c'] ?? null) ? array_keys(array_filter($_POST['c'], fn($x) => $x === '1')) : [];
        $count = ClientFields::answer($r, array_filter($v, fn($x, $k) => is_string($k) && is_string($x), ARRAY_FILTER_USE_BOTH), array_filter($c, 'is_string'));
        if ($count === 0) {
            flash('error', 'Fill in, confirm or mark at least one detail.');
            redirect('/portal/details/' . $token);
        }
        View::render('answers/done', ['title' => 'Thank you', 'company' => WelcomeController::company(), 'count' => $count,
            'left' => ClientFields::left((int) $r['id'])], 'layout/welcome');
    }
}
