<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DenySocialMediaRoles
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isSocialMediaTeam()) {
            abort(403, 'Social Media roles do not have access to Paid Ads.');
        }

        return $next($request);
    }
}
