<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts the master sheet sync screen to the people who may use it
 * (User::canManageMasterSheet — every admin).
 *
 * A hidden nav entry is not a permission, so the routes themselves refuse
 * anyone else.
 */
class EnsureMasterSheetAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->canManageMasterSheet()) {
            abort(403, 'The master sheet sync is for admins only.');
        }

        return $next($request);
    }
}
