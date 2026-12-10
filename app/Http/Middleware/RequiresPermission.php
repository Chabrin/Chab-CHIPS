<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A guard for one page or action, for a controller that lists its pages in `middleware()`.
 *
 * The menu settings (AccessChecker) only protect the pages listed in the menu, so a page that shows or changes pay, bank details or
 * contracts has to ask for its own permission. Whoever lacks it is sent back to the dashboard with a message, or gets a 403 when the
 * request came from a script on the page (a table loading its rows, for example).
 *
 * A permission is the same one ticked for a role on the roles screen, so who may open what stays in IT Settings.
 */
final class RequiresPermission
{
    /**
     * @param  string|array<int, string>  $permissions  the person needs at least one of these
     * @param  Closure|null  $unless  called with the request and the signed-in user; return true to let that person through without the
     *                                permission, for example to open their own record
     */
    public static function make(string|array $permissions, ?Closure $unless = null): Closure
    {
        $permissions = (array) $permissions;

        return function (Request $request, Closure $next) use ($permissions, $unless): Response {
            $user = $request->user();
            $allowed = $user !== null
                && (collect($permissions)->contains(fn (string $permission) => $user->isAbleTo($permission)) || ($unless !== null && $unless($request, $user)));

            if ($allowed) {
                return $next($request);
            }

            $message = 'You do not have permission to open that page.';
            if ($request->expectsJson() || $request->ajax()) {
                abort(403, $message);
            }

            return redirect('/dashboard')->with('error', $message);
        };
    }
}
