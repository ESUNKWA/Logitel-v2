<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Department;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ModulesRequest;
use App\Support\HotelSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Configuration → Modules (client request, 2026-11-30): what this hotel has — the public website,
 * the services besides the accommodation, « Commandes ». The Prestataire (software provider)
 * alone decides; the Gérant sees the result in Configuration → Hôtel. Switching a module off
 * deletes nothing: its menus are hidden and its pages blocked, its history stays in the figures.
 */
class ModulesController extends Controller
{
    public function edit(): View
    {
        return view('admin.modules.edit');
    }

    public function update(ModulesRequest $request): RedirectResponse
    {
        $ticked = (array) ($request->validated('services') ?? []);

        HotelSettings::save([
            'module_website' => $request->boolean('website') ? '1' : '0',
            // Stored in a fixed order; none ticked = none.
            'hotel_services' => implode(',', array_map(fn (Department $d) => $d->value,
                array_filter(Department::salesServices(), fn (Department $d) => in_array($d->value, $ticked, true)))),
            'hotel_orders' => $request->boolean('orders') ? '1' : '',
        ]);

        return redirect()->route('admin.modules.edit')->with('status', 'Modules de l\'hôtel enregistrés.');
    }
}
