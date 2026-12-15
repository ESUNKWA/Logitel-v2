<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\DeletionBlocked;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TaxRequest;
use App\Models\Tax;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Configuration → Taxes et frais (client request, 2026-12-16): the manager defines the taxes
 * added on top of the prices (taxe de séjour, timbre…). Only active ones are taken by new files;
 * a file keeps the taxes in force when it was made, so nothing here changes an existing invoice.
 */
class TaxController extends Controller
{
    public function index(): View
    {
        return view('admin.taxes.index', ['taxes' => Tax::query()->ordered()->get()]);
    }

    public function create(): View
    {
        return view('admin.taxes.create', ['tax' => new Tax([
            'calculation' => Tax::PERCENT, 'base' => Tax::PER_INVOICE, 'departments' => ['hebergement'], 'is_active' => true, 'position' => 0,
        ])]);
    }

    public function store(TaxRequest $request): RedirectResponse
    {
        $tax = Tax::create($request->taxAttributes());

        return redirect()->route('admin.taxes.index')
            ->with('status', 'Taxe « '.$tax->name.' » créée'.($tax->is_active ? ' : elle s\'applique aux nouveaux dossiers.' : ' (inactive).'));
    }

    public function edit(Tax $tax): View
    {
        return view('admin.taxes.edit', ['tax' => $tax]);
    }

    public function update(TaxRequest $request, Tax $tax): RedirectResponse
    {
        $tax->update($request->taxAttributes());

        return redirect()->route('admin.taxes.index')
            ->with('status', 'Taxe « '.$tax->name.' » mise à jour. Les factures déjà établies ne changent pas.');
    }

    public function destroy(Tax $tax): RedirectResponse
    {
        try {
            $tax->delete();
        } catch (DeletionBlocked $e) {
            return back()->withErrors(['tax' => $e->getMessage()]);
        }

        return redirect()->route('admin.taxes.index')->with('status', 'Taxe supprimée.');
    }
}
