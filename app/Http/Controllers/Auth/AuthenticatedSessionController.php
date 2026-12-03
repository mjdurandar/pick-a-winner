<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $user = Auth::user();

        // Where they were heading when they were asked to sign in, if that is a
        // page they may open; otherwise the usual start page for their role.
        $home = $user->role === 'admin' ? route('dashboard') : route('events.index');

        return redirect($this->intendedPage($request, $user) ?? $home);
    }

    /**
     * The page remembered from before signing in, or null to use the default.
     *
     * The remembered address is always taken out of the session, used or not,
     * and only followed when it cannot bounce: it has to be a page on this
     * site that needs a sign-in (so never the login page itself or a public
     * one) and that this person's role is allowed to open. Anything else used
     * to send people round in circles, which is why it was once ignored
     * altogether.
     */
    private function intendedPage(Request $request, $user): ?string
    {
        $url = $request->session()->pull('url.intended');

        if (! is_string($url) || $url === '') {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || (isset($parts['host']) && strcasecmp($parts['host'], $request->getHost()) !== 0)) {
            return null; // Somewhere else entirely.
        }

        $path = '/'.ltrim($parts['path'] ?? '/', '/');

        try {
            $route = Route::getRoutes()->match(Request::create($path, 'GET'));
        } catch (\Throwable) {
            return null; // No such page.
        }

        $needsSignIn = false;

        foreach ($route->gatherMiddleware() as $middleware) {
            $middleware = (string) $middleware;

            if ($middleware === 'auth' || str_starts_with($middleware, 'auth:') || str_contains($middleware, 'Middleware\\Authenticate')) {
                $needsSignIn = true;
            }

            if (str_contains($middleware, 'RoleMiddleware:')) {
                $roles = explode(',', substr($middleware, strrpos($middleware, ':') + 1));
                if (! in_array($user->role, $roles, true)) {
                    return null; // Not a page for this role.
                }
            }

            if (str_contains($middleware, 'EnsureMasterSheetAccess') && ! $user->canManageMasterSheet()) {
                return null;
            }
        }

        if (! $needsSignIn) {
            return null;
        }

        // Path and query only: never a full address taken from the session.
        return $path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
