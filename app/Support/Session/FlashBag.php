<?php

declare(strict_types=1);

namespace App\Support\Session;

use Illuminate\Session\Store;

/**
 * Namespaced flash bag that is safe to read during Inertia prop sharing.
 *
 * Laravel's `_flash.new` bag ages keys the moment they are read through
 * `Session::get()`. Inertia shares props *before* the response is rendered and
 * the session is saved again, so a flashed `error` read there can disappear on
 * the very next request (the user sees /login without any explanation).
 *
 * Keys under `flash_bag.*` are plain session data: they are not aged by reads,
 * but `Store::save()` clears the whole bag after the request — a one-request
 * redirect→render lifecycle, which is exactly what a flash message needs.
 */
final class FlashBag
{
    public const SESSION_KEY = 'flash_bag';

    private const KEYS = ['success', 'error', 'warning', 'info'];

    /**
     * Flash a message that survives exactly one render (redirect → page).
     *
     * The message is ALSO written to the framework flash bag (`Session::flash`)
     * so the very next request sees it through `session('error')` exactly like
     * Laravel's own `->with('error', ...)`; the namespaced bag covers Inertia
     * prop sharing, which reads the value before the response is rendered.
     */
    public static function flash(Store $session, string $key, string $message): void
    {
        if (! in_array($key, self::KEYS, true)) {
            return;
        }

        $session->flash($key, $message);

        $bag = $session->get(self::SESSION_KEY, []);
        $bag = is_array($bag) ? $bag : [];
        $bag[$key] = $message;

        $session->put(self::SESSION_KEY, $bag);
    }
}
