<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\GroupArrivalAlerts;
use Illuminate\Http\JsonResponse;

/**
 * Silent alert of the group bookings (client request, 2026-12-16): the employees expected more than
 * `hotel.group_arrival_grace_minutes` ago and not arrived yet, one entry per group. Polled by
 * public/app/js/admin.js for `alerts.group_arrivals` (Réception, Gérant). Company, reference, count
 * and time only — never an amount nor an employee's name.
 */
class GroupArrivalAlertController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(GroupArrivalAlerts::groups())
            ->header('Cache-Control', 'no-store');
    }
}
