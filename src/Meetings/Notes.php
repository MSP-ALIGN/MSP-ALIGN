<?php
declare(strict_types=1);

namespace Align\Meetings;

use Align\Audit;
use Align\DB;

/**
 * 2.53.0 A meeting's notes, saved as you type. Each save says which version it was typed over (a hash of the notes as the
 * page had them): when someone else has saved since, nothing is written and both versions come back for the person to put
 * together, so two people taking notes never lose each other's.
 *
 * Security assumptions: callers check the tech role and CSRF. Notes are plain text for staff (never shown in the portal):
 * escape them.
 */
final class Notes
{
    public const MAX = 50000;

    /** Names a version of the notes. */
    public static function version(?string $notes): string
    {
        return sha1((string) $notes);
    }

    /**
     * Saves $text over the version $base. Returns ['ok' => true, 'version' => …], or ['ok' => false, 'theirs' => the notes
     * now, 'version' => theirs] when they aren't the version it was typed over, or ['ok' => false, 'error' => …] when they're too
     * long to keep whole (nothing is cut); null when the meeting is gone.
     */
    public static function save(int $id, string $text, string $base): ?array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (mb_strlen($text) > self::MAX || strlen($text) > 65535) { // the column holds 65,535 bytes
            return ['ok' => false, 'error' => 'Not saved: these notes are too long. Shorten them, or move part of them to a document.'];
        }
        $new = trim($text) !== '' ? $text : null;
        return DB::transaction(function () use ($id, $new, $base): ?array {
            $m = DB::one('SELECT title, notes FROM meetings WHERE id = ? FOR UPDATE', [$id]);
            if (!$m) {
                return null;
            }
            if ($m['notes'] === $new) {
                return ['ok' => true, 'version' => self::version($new)]; // saved already (a second try, or the same words)
            }
            if (!hash_equals(self::version($m['notes']), $base)) {
                return ['ok' => false, 'theirs' => (string) $m['notes'], 'version' => self::version($m['notes'])];
            }
            DB::run('UPDATE meetings SET notes = ? WHERE id = ?', [$new, $id]);
            self::audit($id, (string) $m['title']);
            return ['ok' => true, 'version' => self::version($new)];
        });
    }

    /** One line in the audit log per person and meeting every 15 minutes, not one per pause in typing. */
    private static function audit(int $id, string $title): void
    {
        $seen = array_filter((array) ($_SESSION['notes_logged'] ?? []), fn($t) => is_int($t) && time() - $t < 900);
        if (!isset($seen[$id])) {
            Audit::log('meeting.notes', $title);
            $seen[$id] = time();
        }
        $_SESSION['notes_logged'] = $seen;
    }
}
