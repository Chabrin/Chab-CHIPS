<?php

namespace App\Http\Middleware;

use App\Services\TenantExitAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantExitAccess
{
    /**
     * Let the request through only when the user's role has the Tenant Exit page. Page loads and downloads go
     * back to the dashboard, like the access checker does; ajax calls get a 403 they can show.
     */
    public function handle(Request $request, Closure $next): Response {
        $user = $request->user();

        if (! $user || ! TenantExitAccess::allows($user)) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to use Tenant Exit.'], 403);
            }

            return redirect('/dashboard')->with('error', 'You do not have permission to access the page.');
        }

        return $next($request);
    }
}
