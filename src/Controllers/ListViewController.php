<?php
declare(strict_types=1);

namespace Align\Controllers;

use Align\Auth;
use Align\Lists\Views;
use Align\Security;

/**
 * 2.54.0 Saves, renames, updates and deletes a person's own views of a list (Lists\Views).
 *
 * Security assumptions: any staff role: a view is the person's own preference, like the columns they show, so it isn't
 * audited. Every change names the signed-in person's id; back is a same-site path. POSTs are CSRF-checked by the router.
 */
final class ListViewController
{
    /** Saves the list as it's looked at (query, cols) under a name, and opens it. */
    public static function create(): void
    {
        $u = Auth::require();
        $back = Security::safePath(post('back'), '/');
        if (!Views::has(post('list'))) {
            redirect($back);
        }
        [$id, $error] = Views::create((int) $u['id'], post('list'), post('name'), post('query'), isset($_POST['cols']) ? post('cols') : null, post('default') === '1');
        flash($error === null ? 'success' : 'error', $error ?? 'View saved. It\'s under My views.');
        $path = parse_url($back, PHP_URL_PATH) ?: '/';
        redirect($error === null ? Views::link(Views::get((int) $u['id'], $id), $path) : $back);
    }

    /** Changes one: action update (what's looked at now), delete, or its name and default. */
    public static function update(int $id): void
    {
        $u = Auth::require();
        $uid = (int) $u['id'];
        $back = Security::safePath(post('back'), '/');
        $path = parse_url($back, PHP_URL_PATH) ?: '/';
        $v = Views::get($uid, $id);
        if (!$v) {
            flash('error', 'That view was deleted.');
            redirect($back);
        }
        if (post('action') === 'delete') {
            Views::delete($uid, $id);
            flash('success', 'Deleted the view "' . $v['name'] . '".');
            redirect($back);
        }
        if (post('action') === 'update') {
            Views::update($uid, $v, post('query'), isset($_POST['cols']) ? post('cols') : null);
            flash('success', 'Updated "' . $v['name'] . '".');
            redirect(Views::link(Views::get($uid, $id), $path));
        }
        $error = Views::rename($uid, $v, post('name'), post('default') === '1');
        flash($error === null ? 'success' : 'error', $error ?? 'View saved.');
        redirect($back);
    }
}
