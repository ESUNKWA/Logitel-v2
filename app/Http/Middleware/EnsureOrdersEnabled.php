<?php

namespace App\Http\Middleware;

use App\Models\OrderTab;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * « Commandes » is an option of Configuration → Hôtel (client request, 2026-11-29): when it is off
 * (or neither the restaurant nor the bar is offered), its pages and actions are blocked (404), like
 * a service not offered. The list page itself shows a message instead (OrderTabController::index),
 * so a waitress logging in knows why.
 */
class EnsureOrdersEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(OrderTab::enabled(), 404);

        return $next($request);
    }
}
