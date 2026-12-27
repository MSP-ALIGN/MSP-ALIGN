<?php
declare(strict_types=1);

namespace Align\Lists;

/**
 * 2.54.0 What the side panel on a list sends and gets. A panel is a piece of HTML (GET); saving it answers JSON: the row as
 * it is now, and the panel again. Its form names the values it was opened with (base), so a save over someone else's
 * change is refused instead of undoing it.
 *
 * Security assumptions: callers check the role and CSRF, and escape in their views. Nothing is cached.
 */
final class Panel
{
    /** Names the values a form shows (its editable fields as they are now). */
    public static function base(array $values): string
    {
        return sha1(json_encode(array_map(fn($v) => $v === null ? null : (string) $v, $values), JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** Sends a panel, or a 404 for a row that's gone. */
    public static function html(?string $html): void
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        if ($html === null) {
            http_response_code(404);
            $html = '<p class="p-3">It was deleted.</p>';
        }
        echo $html;
    }

    /** Sends a save's answer and ends. $code: 200, 404 gone, 409 changed by someone else, 422 not valid. */
    public static function json(int $code, array $body): never
    {
        http_response_code($code);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => $code === 200] + $body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
