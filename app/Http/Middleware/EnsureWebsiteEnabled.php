<?php

namespace App\Http\Middleware;

use App\Support\Modules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Offer « Gestion » only (HOTEL_WEBSITE=false, config/modules.php): the public website's pages and
 * the application's « Site web » / online booking pages are not found (404) — except the site's
 * home "/", which opens the application (its login page for a visitor).
 */
class EnsureWebsiteEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Modules::website()) {
            return $next($request);
        }

        if ($request->routeIs('home')) {
            $application = route('admin.dashboard');
            // Never loop: on a host where the application itself answers at "/", it isn't us.
            abort_if(rtrim($application, '/') === rtrim($request->url(), '/'), 404);

            return redirect()->to($application);
        }

        abort(404);
    }
}
