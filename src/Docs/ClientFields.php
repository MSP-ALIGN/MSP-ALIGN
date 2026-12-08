<?php
declare(strict_types=1);

namespace Align\Docs;

use Align\Auth;
use Align\Contracts\Contracts;
use Align\Crypto;
use Align\DB;
use Align\Mail\Mail;
use Align\Mail\Mailer;
use Align\Mail\Notifications;
use Align\Mail\Template as MailTemplate;
use Align\Settings;

/**
 * 2.44.0 Answers for documents, sent to the client. Staff tick the questions only the client knows (the security
 * lead, legal counsel, cyber insurance, the bank's fraud line, the data it holds ...; SENDABLE) on the client's
 * Answers for documents form and pick a contact; the contact gets an emailed private link (/portal/details/{token},
 * no sign-in; a portal user with the same email also sees it in the portal). Each question shows the value Align
 * has now, to confirm or correct. Nothing changes in the client's answers (Fields) until staff accept an answer,
 * which then saves it like a typed answer (Fields::save) and updates the client's Draft documents.
 *
 * Security assumptions: the link token is 32 random bytes; only its SHA-256 hash is used to find a request, and an
 * encrypted copy (Crypto, the app key) lets the portal link a signed-in contact to it. Links expire after LINK_DAYS,
 * when cancelled, and once every question is answered. The page shows only the client's name, the questions and the
 * values Align holds for those questions (the client's own details; never a connection's secret, which Fields never
 * holds). Everything the client sends is untrusted text: only the request's own unanswered fields are taken, each
 * cleaned by Fields::clean (one line, the field's length, a select's options only), and all of it printed with e().
 * Staff-side callers check the role (tech) and the client; answer and request ids are always looked up together with
 * the client id. Field keys are only used after an exact match against SENDABLE and Fields::FIELDS.
 */
final class ClientFields
{
    /** How long a link works. */
    public const LINK_DAYS = 21;

    /** Mail kind (Mailer::SENSITIVE: the body holds the private link, so it is wiped once sent). */
    public const MAIL_KIND = 'client_fields';

    /**
     * The fields that can be sent: the ones the client knows best. Left out: what Align fills from connections or the
     * IT provider runs (endpoints, email platform, RMM, backup tool, MDR, DNS filtering, training, logs, ticketing,
     * time source), which the client usually can't answer.
     */
    public const SENDABLE = [
        'security_lead', 'security_lead_phone', 'privacy_official', 'executive_sponsor', 'qualified_individual', 'affirming_official', 'system_owner',
        'legal_counsel', 'cyber_insurance', 'bank_fraud', 'privacy_email', 'privacy_phone', 'security_email',
        'data_types', 'lob_apps', 'cage_code',
        'backup_offsite', 'password_manager', 'remote_access',
        'mfa_scope', 'offboarding',
    ];

    /** Whether $key is a field that can be sent to the client. */
    public static function sendable(string $key): bool
    {
        return in_array($key, self::SENDABLE, true) && isset(Fields::FIELDS[$key]);
    }

    /**
     * Sends the fields $keys (SENDABLE only; others ignored) to one of the client's contacts, by email with a private
     * link. Returns [request id, link] or an error message string. $linkOnly creates the link without emailing it
     * (staff send it themselves).
     */
    public static function send(int $clientId, array $keys, string $name, string $email, string $message, bool $linkOnly = false): array|string
    {
        $email = strtolower(trim($email));
        $name = mb_substr(trim($name), 0, 255);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
            return 'Pick a contact with a valid email address.';
        }
        if (!$linkOnly && !Mail::ready()) {
            return 'Email isn\'t set up: use Create link only and send the link yourself.';
        }
        // Registry order, whatever order the boxes were ticked in
        $keys = array_values(array_filter(self::SENDABLE, fn($k) => in_array($k, array_filter($keys, 'is_string'), true)));
        // (2.44.0 review) Not a field already out on a live link or with an answer waiting: one answer per field at a time
        $busy = self::asked($clientId);
        $keys = array_values(array_filter($keys, fn($k) => !isset($busy[$k])));
        if (!$keys) {
            return 'Tick Ask the client on at least one question that isn\'t already waiting for the client.';
        }
        $values = Fields::values($clientId);
        $token = Contracts::token();
        $id = DB::transaction(function () use ($clientId, $keys, $values, $name, $email, $message, $token) {
            $id = (int) DB::insert('client_field_requests', [
                'client_id' => $clientId, 'name' => $name ?: $email, 'email' => $email,
                'token_hash' => hash('sha256', $token), 'token_enc' => Crypto::encrypt($token),
                'expires_at' => date('Y-m-d H:i:s', strtotime('+' . self::LINK_DAYS . ' days')),
                'message' => mb_substr(trim($message), 0, 2000) ?: null, 'sent_by' => Auth::id(),
            ]);
            foreach ($keys as $k) {
                DB::insert('client_field_answers', ['request_id' => $id, 'client_id' => $clientId, 'field' => $k,
                    'sent_value' => mb_substr((string) ($values[$k]['value'] ?? ''), 0, 500)]);
            }
            return $id;
        });
        if (!$linkOnly) {
            self::mail($id, $token);
        }
        return [$id, self::url($token)];
    }

    /** The link's full URL, from the configured base_url (never the request's Host header). */
    public static function url(string $token): string
    {
        return Notifications::url('/portal/details/' . $token);
    }

    /** Emails the person their link. The link is never logged. */
    private static function mail(int $id, string $token): void
    {
        $r = DB::one('SELECT r.*, u.email AS sent_by_email, c.name AS client_name FROM client_field_requests r JOIN clients c ON c.id = r.client_id
            LEFT JOIN users u ON u.id = r.sent_by WHERE r.id = ?', [$id]);
        $n = (int) DB::value('SELECT COUNT(*) FROM client_field_answers WHERE request_id = ?', [$id]);
        $company = Settings::get('company_name') ?: 'Your IT provider';
        $first = explode(' ', trim((string) $r['name']))[0] ?: 'there';
        if (str_contains($first, '@')) {
            $first = 'there';
        }
        $paras = [MailTemplate::p("Hi $first,"), MailTemplate::p("$company is preparing " . $r['client_name'] . '\'s security policies and needs '
            . ($n === 1 ? 'one detail' : "$n details") . ' only you can confirm. Check what we have, correct anything that\'s wrong and fill in what\'s missing.')];
        if ($r['message']) {
            $paras[] = MailTemplate::p((string) $r['message']);
        }
        $url = self::url($token);
        Mailer::queue(self::MAIL_KIND, [['address' => $r['email'], 'name' => $r['name']]], 'A few details for your security policies, from ' . $company,
            MailTemplate::render('A few details for your policies', [
                ...$paras,
                MailTemplate::button('Check the details', $url),
                '<p style="margin:0 0 12px;font-size:12px;color:#5b6573">Or copy this link: ' . e($url) . '</p>',
            ], 'This link is private to you and works for ' . self::LINK_DAYS . ' days.'),
            ['client_id' => $r['client_id'], 'immediate' => true, 'reply_to' => $r['sent_by_email'] ?: null, 'created_by' => Auth::id()]);
    }

    /** An open request and its unanswered fields for a link token, or null (unknown, expired, cancelled or answered). */
    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{40,60}$/', $token)) {
            return null;
        }
        $r = DB::one("SELECT r.*, c.name AS client_name FROM client_field_requests r JOIN clients c ON c.id = r.client_id
            WHERE r.token_hash = ? AND r.status = 'open' AND r.expires_at > NOW()", [hash('sha256', $token)]);
        if (!$r) {
            return null;
        }
        // Only the fields not answered yet (a field from a later release, unknown here, is left out)
        $r['fields'] = array_values(array_filter(
            DB::all('SELECT id, field, sent_value FROM client_field_answers WHERE request_id = ? AND answer IS NULL ORDER BY id', [$r['id']]),
            fn($f) => self::sendable((string) $f['field'])));
        return $r['fields'] ? $r : null;
    }

    /**
     * Saves the client's answers to an open request ($answers: field key => value; only the request's unanswered
     * fields count, each cleaned by Fields::clean; an empty value leaves the field open). (2.44.0 review) A key in
     * $cleared ("Doesn't apply") answers the field with nothing, to remove the answer once staff accept. The request
     * closes, so the link stops working, once every field is answered; until then the link shows the rest. Returns
     * how many were answered now.
     */
    public static function answer(array $r, array $answers, array $cleared = []): int
    {
        $n = 0;
        DB::transaction(function () use ($r, $answers, $cleared, &$n) {
            if (!DB::value("SELECT 1 FROM client_field_requests WHERE id = ? AND status = 'open' AND expires_at > NOW() FOR UPDATE", [$r['id']])) {
                return;
            }
            foreach ($r['fields'] as $f) {
                $clear = in_array($f['field'], $cleared, true);
                $v = $clear ? '' : Fields::clean((string) $f['field'], $answers[$f['field']] ?? '');
                if ($v === '' && !$clear) {
                    continue;
                }
                $n += DB::run('UPDATE client_field_answers SET answer = ?, cleared = ?, answered_at = NOW() WHERE id = ? AND answer IS NULL', [$v, $clear ? 1 : 0, $f['id']])->rowCount();
            }
            // Closed (the link stops working and its encrypted copy is dropped) once every field has an answer
            if ($n && !DB::value('SELECT 1 FROM client_field_answers WHERE request_id = ? AND answer IS NULL', [$r['id']])) {
                DB::run("UPDATE client_field_requests SET status = 'answered', answered_at = NOW(), token_enc = NULL WHERE id = ?", [$r['id']]);
            }
        });
        return $n;
    }

    /** How many fields of a request are still unanswered (the thank-you page says what's left). */
    public static function left(int $requestId): int
    {
        return (int) DB::value('SELECT COUNT(*) FROM client_field_answers WHERE request_id = ? AND answer IS NULL', [$requestId]);
    }

    /** The client's requests, newest first, each with its fields (for the Answers for documents form). */
    public static function forClient(int $clientId): array
    {
        $rows = DB::all('SELECT r.*, u.name AS sent_by_name FROM client_field_requests r LEFT JOIN users u ON u.id = r.sent_by
            WHERE r.client_id = ? ORDER BY r.id DESC LIMIT 20', [$clientId]);
        foreach ($rows as &$r) {
            $r['fields'] = DB::all('SELECT * FROM client_field_answers WHERE request_id = ? ORDER BY id', [$r['id']]);
            $r['expired'] = $r['status'] === 'open' && strtotime((string) $r['expires_at']) < time();
        }
        return $rows;
    }

    /**
     * Fields out with the client: key => 'asked' (on a request that is still open and live) or 'waiting' (answered,
     * waiting for staff). The form shows these instead of "Ask the client", and send() leaves them out.
     */
    public static function asked(int $clientId): array
    {
        $out = [];
        foreach (DB::all("SELECT a.field, a.answer IS NOT NULL AS answered FROM client_field_answers a JOIN client_field_requests r ON r.id = a.request_id
            WHERE a.client_id = ? AND ((a.answer IS NULL AND r.status = 'open' AND r.expires_at > NOW()) OR (a.answer IS NOT NULL AND a.review = 'waiting'))", [$clientId]) as $row) {
            $out[$row['field']] = ($out[$row['field']] ?? '') === 'waiting' || $row['answered'] ? 'waiting' : 'asked';
        }
        return $out;
    }

    /**
     * The client's answers waiting for staff, oldest first (known fields only). (2.44.0 review) Each has 'changed':
     * true when the field's value has changed since it was sent (someone saved another answer meanwhile), so the
     * client saw an older value; Accept all leaves those for a person to look at.
     */
    public static function waiting(int $clientId): array
    {
        $values = Fields::values($clientId);
        return array_map(fn($a) => $a + ['changed' => ($values[$a['field']]['value'] ?? '') !== (string) $a['sent_value']], self::rawWaiting($clientId));
    }

    /** waiting() without the changed flags. */
    private static function rawWaiting(int $clientId): array
    {
        return array_values(array_filter(DB::all("SELECT a.*, r.name AS from_name FROM client_field_answers a JOIN client_field_requests r ON r.id = a.request_id
            WHERE a.client_id = ? AND a.answer IS NOT NULL AND a.review = 'waiting' ORDER BY a.answered_at, a.id", [$clientId]),
            fn($a) => self::sendable((string) $a['field'])));
    }

    /** Every client's answers waiting for staff (for the To do list): [client_id, client_name, n]. */
    public static function waitingAll(): array
    {
        return DB::all("SELECT a.client_id, c.name AS client_name, COUNT(*) AS n FROM client_field_answers a JOIN clients c ON c.id = a.client_id
            WHERE a.answer IS NOT NULL AND a.review = 'waiting' AND a.field IN (" . implode(',', array_fill(0, count(self::SENDABLE), '?')) . ")
            AND c.is_archived = 0 AND c.is_demo = 0 GROUP BY a.client_id, c.name ORDER BY c.name", self::SENDABLE);
    }

    /**
     * Accepts or declines one of the client's waiting answers. Accepting saves it as the field's answer (Fields::save:
     * it wins over a connection's value and clears an AI suggestion); a "Doesn't apply" answer removes the typed
     * answer. (2.44.0 review) An answer that no longer passes Fields::clean (a select option a later release renamed)
     * is declined instead, so it can't wipe the answer there is. Returns what changed in what documents show
     * (Fields::save's key => [old, new]; empty when the answer was already the same), or null when the answer isn't
     * the client's or isn't waiting.
     */
    public static function review(int $clientId, int $answerId, bool $accept): ?array
    {
        return DB::transaction(function () use ($clientId, $answerId, $accept) {
            $a = DB::one("SELECT * FROM client_field_answers WHERE id = ? AND client_id = ? AND answer IS NOT NULL AND review = 'waiting' FOR UPDATE", [$answerId, $clientId]);
            if (!$a || !self::sendable((string) $a['field'])) {
                return null;
            }
            $value = Fields::clean((string) $a['field'], (string) $a['answer']);
            if ($accept && $value === '' && !$a['cleared']) {
                $accept = false;
            }
            $changes = $accept ? Fields::save($clientId, [$a['field'] => $value]) : [];
            DB::run('UPDATE client_field_answers SET review = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?', [$accept ? 'accepted' : 'declined', Auth::id(), $a['id']]);
            return $changes;
        });
    }

    /** Cancels an open request of the client's (its link stops working). */
    public static function cancel(int $clientId, int $requestId): bool
    {
        return DB::run("UPDATE client_field_requests SET status = 'cancelled', token_enc = NULL WHERE id = ? AND client_id = ? AND status = 'open'", [$requestId, $clientId])->rowCount() > 0;
    }

    /**
     * A portal user's open requests (matched by their email at their own client): id, unanswered count, dates. The
     * link isn't on the page: PortalController::details decrypts it on click (portalToken) and redirects.
     */
    public static function forPortalUser(array $pu): array
    {
        return array_map(fn($r) => ['id' => (int) $r['id'], 'n' => (int) $r['n'], 'sent_at' => $r['sent_at'], 'expires_at' => $r['expires_at']],
            DB::all("SELECT r.id, r.sent_at, r.expires_at, (SELECT COUNT(*) FROM client_field_answers a WHERE a.request_id = r.id AND a.answer IS NULL) AS n
            FROM client_field_requests r WHERE r.client_id = ? AND LOWER(r.email) = ? AND r.status = 'open' AND r.expires_at > NOW() AND r.token_enc IS NOT NULL ORDER BY r.id DESC",
            [(int) $pu['client_id'], strtolower(trim((string) $pu['email']))]));
    }

    /**
     * The link token of one of a portal user's own open requests (their client, their email), or null. A copy that
     * can't be decrypted (a changed app key) gives null instead of an error.
     */
    public static function portalToken(array $pu, int $requestId): ?string
    {
        $enc = DB::value("SELECT token_enc FROM client_field_requests WHERE id = ? AND client_id = ? AND LOWER(email) = ? AND status = 'open' AND expires_at > NOW()",
            [$requestId, (int) $pu['client_id'], strtolower(trim((string) $pu['email']))]);
        if (!is_string($enc) || $enc === '') {
            return null;
        }
        try {
            return Crypto::decrypt($enc);
        } catch (\Throwable) {
            return null;
        }
    }
}
