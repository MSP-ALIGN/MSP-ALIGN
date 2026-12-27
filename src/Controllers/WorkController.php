<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Auth;
use Align\DB;
use Align\Security;
use Align\View;
use Align\Workflow\ActionItems;
use Align\Workflow\WorkList;

/**
 * 2.52.0 What people do to the work list (Workflow\WorkList) from To do: take on or hand over an item, snooze it, and add,
 * edit, finish and delete action items (Workflow\ActionItems). The page itself is TodoController::index().
 *
 * Security assumptions: techs and admins only (each action checks first); POSTs are CSRF-checked by the router. An item
 * is named by its key and changed only when the person's own list has it. ?back / back are same-site paths only
 * (Security::safePath).
 */
final class WorkController
{
    /** Where to go after a change: the list as it was. */
    private static function back(): string
    {
        return Security::safePath(post('back'), '/todo');
    }

    /** Gives an item to someone, or (owner empty) to nobody. */
    public static function assign(): void
    {
        $u = Auth::requireRole('tech');
        $owner = ctype_digit(post('owner')) && (int) post('owner') > 0 ? (int) post('owner') : null;
        if (!WorkList::assign($u, post('key'), $owner)) {
            flash('error', 'That wasn\'t changed: the item isn\'t on the list any more, or that person can\'t have it (viewers can\'t take on work, and some items are for admins).');
        } else {
            flash('success', $owner === null ? 'Nobody is assigned now. It counts as the client\'s vCIO\'s, when there is one.' : ($owner === (int) $u['id'] ? 'It\'s yours.' : 'Assigned to ' . WorkList::staff()[$owner] . '.'));
        }
        redirect(self::back());
    }

    /** Snoozes an item: until a day typed in (until), or one of the buttons (for: a day, week or month). */
    public static function snooze(): void
    {
        $u = Auth::requireRole('tech');
        $until = match (post('for')) {
            'day' => date('Y-m-d', strtotime('+1 day')),
            'week' => date('Y-m-d', strtotime('next monday')),
            'month' => \Align\Roadmap\ProjectTickets::addMonths(date('Y-m-d'), 1),
            default => post('until'),
        };
        $error = WorkList::snooze($u, post('key'), $until);
        flash($error === null ? 'success' : 'error', $error ?? 'Snoozed until ' . fmt_date($until) . '.' . (str_starts_with(post('key'), 'action-') ? '' : ' It comes back sooner if it gets worse.'));
        redirect(self::back());
    }

    /** Puts a snoozed item back on the list now. */
    public static function wake(): void
    {
        $u = Auth::requireRole('tech');
        flash(...(WorkList::wake($u, post('key')) ? ['success', 'It\'s back on the list.'] : ['error', 'That item isn\'t there any more: it was fixed.']));
        redirect(self::back());
    }

    /** Adds an action item. */
    public static function create(): void
    {
        $u = Auth::requireRole('tech');
        [$id, $error] = ActionItems::create($_POST, (int) $u['id']);
        // Says whose it is: the view being looked at may not show it
        $owner = $error === null ? (int) (ActionItems::get((int) $id)['owner_id'] ?? 0) : 0;
        flash($error === null ? 'success' : 'error', $error ?? ($owner === (int) $u['id'] ? 'Added to your list.' : ($owner ? 'Added for ' . WorkList::staff()[$owner] . '.' : 'Added, with no owner yet.')));
        redirect(self::back());
    }

    /** The edit window for one action item (loaded when opened). */
    public static function form(int $id): void
    {
        Auth::requireRole('tech');
        $item = ActionItems::get($id);
        if (!$item) {
            http_response_code(404);
            exit('Not found');
        }
        echo View::fetch('todo/_action_modal', ['item' => $item, 'clients' => self::clients($item), 'staff' => WorkList::staff(), 'presetClient' => null, 'back' => Security::safePath(query('back'), '/todo')]);
    }

    /** Saves the edit window. */
    public static function update(int $id): void
    {
        $u = Auth::requireRole('tech');
        $error = ActionItems::update($id, $_POST, (int) $u['id']);
        flash($error === null ? 'success' : 'error', $error ?? 'Saved.');
        redirect(self::back());
    }

    /** Marks an action item done. */
    public static function done(int $id): void
    {
        $u = Auth::requireRole('tech');
        self::finish($id, true, (int) $u['id']);
    }

    /** Opens a finished one again. */
    public static function reopen(int $id): void
    {
        $u = Auth::requireRole('tech');
        self::finish($id, false, (int) $u['id']);
    }

    /** done() and reopen(), which have checked the role. */
    private static function finish(int $id, bool $done, int $userId): void
    {
        $ok = ActionItems::finish($id, $done, $userId);
        flash($ok ? 'success' : 'error', $ok ? ($done ? 'Done. It\'s under Done if you need it back.' : 'It\'s back on the list.') : 'That action item was deleted.');
        redirect(self::back());
    }

    /** Deletes an action item for good. */
    public static function delete(int $id): void
    {
        Auth::requireRole('tech');
        $title = ActionItems::delete($id);
        flash($title !== null ? 'success' : 'error', $title !== null ? 'Deleted "' . $title . '".' : 'That action item was deleted already.');
        redirect(self::back());
    }

    /** Clients to choose from: those not archived, and $item's own whatever it is. */
    public static function clients(?array $item = null): array
    {
        return DB::all('SELECT id, name FROM clients WHERE is_archived = 0 OR id = ? ORDER BY name', [(int) ($item['client_id'] ?? 0)]);
    }
}
