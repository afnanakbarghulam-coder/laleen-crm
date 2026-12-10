<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

class RestrictSalonStaffToPortal
{
    /**
     * Enforce strict server-side isolation so `salon_staff` users can ONLY access
     * the Staff Self-Service Portal (`/my-profile`), PIN-gated contract links (`/my-contract/*`),
     * and logout — blocking every operational CRM route and JSON/API endpoint with HTTP 403.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !$user->isSalonStaff()) {
            return $next($request);
        }

        if (!$user->is_active) {
            return EnsureActiveUser::logoutDeactivated($request);
        }

        $path = ltrim($request->path(), '/');

        // Always allow portal routes, staff contract portal links, read-only Monthly Offers, Marketing Content workspaces, policy-checked own document/certificate downloads, logout, and healthcheck.
        if (
            $path === 'my-profile'
            || str_starts_with($path, 'my-profile/')
            || str_starts_with($path, 'my-contract/')
            || ($request->isMethod('GET') && ($path === 'monthly-offers' || $path === 'offers'))
            || ($request->isMethod('GET') && preg_match('#^monthly-offers/\d+/graphic/download$#', $path) === 1)
            || ($request->isMethod('GET') && preg_match('#^monthly-offers/\d+/flyer$#', $path) === 1)
            || ($request->isMethod('GET') && (
                $path === 'kpis/social-media-kpis'
                || str_starts_with($path, 'kpis/social-media-kpis/')
                || $path === 'kpis/social-media-management'
                || str_starts_with($path, 'kpis/social-media-management/')
                || $path === 'marketing/content'
                || str_starts_with($path, 'marketing/content/')
                || $path === 'marketing/social-media-management'
                || str_starts_with($path, 'marketing/social-media-management/')
                || $path === 'marketing/social-media-kpis'
                || str_starts_with($path, 'marketing/social-media-kpis/')
                || $path === 'kpis/content-calendar'
                || $path === 'kpis/content'
            ))
            || preg_match('#^staff-documents/\d+/download$#', $path) === 1
            || preg_match('#^staff-leaves/\d+/certificate$#', $path) === 1
            || $path === 'logout'
            || ($request->isMethod('GET') && $path === 'csrf-token')
            || $path === 'up'
        ) {
            return $next($request);
        }

        // Redirect root / login attempts cleanly to the Staff Self-Service Portal.
        if ($path === '' || $path === 'login') {
            $portalUrl = Route::has('portal.profile') ? route('portal.profile') : '/my-profile';

            return redirect()->to($portalUrl);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'message' => 'Access restricted to the Staff Self-Service Portal.',
            ], 403);
        }

        abort(403, 'Access restricted to the Staff Self-Service Portal.');
    }
}
