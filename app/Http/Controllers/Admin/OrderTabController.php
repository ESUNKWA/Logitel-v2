<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Department;
use App\Enums\ReservationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderTabPaymentRequest;
use App\Models\CatalogItem;
use App\Models\OrderTab;
use App\Models\Reservation;
use App\Models\Sale;
use App\Models\TabOrder;
use App\Support\BusinessDay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * « Commandes » (client request, 2026-11-28): the customers' notes at the restaurant and the bar,
 * for the waitresses (and the réception) — phone first. See OrderTab / TabOrder.
 */
class OrderTabController extends Controller
{
    public function index(Request $request): View
    {
        // The option is off (Configuration → Hôtel): say so — a waitress lands here when she logs in.
        if (! OrderTab::enabled()) {
            return view('admin.orders.disabled');
        }

        $closed = $request->query('onglet') === 'fermees';
        [$dayStart] = BusinessDay::current();
        $tabs = OrderTab::query()
            ->when($closed, fn ($q) => $q->where('status', OrderTab::STATUS_CLOSED)->where('closed_at', '>=', $dayStart)->orderByDesc('closed_at'),
                fn ($q) => $q->open()->orderBy('created_at'))
            ->with(['orders', 'stay.room', 'opener'])
            ->get();

        $cards = $tabs->map(fn (OrderTab $tab) => ['tab' => $tab, 'figures' => $tab->figures(), 'waiting' => $tab->orders->firstWhere('status', TabOrder::STATUS_TO_SERVE)]);
        if (! $closed) {
            // Most urgent first: rounds to serve (oldest first), then what is left to cash, then the rest.
            $cards = $cards->sortBy(fn (array $c) => [
                $c['figures']['toServe'] > 0 ? 0 : ($c['figures']['remaining'] > 0 ? 1 : 2),
                $c['waiting']?->created_at?->timestamp ?? $c['tab']->created_at->timestamp,
            ])->values();
        }

        return view('admin.orders.index', [
            'closed' => $closed,
            'cards' => $cards,
            'openCount' => OrderTab::query()->open()->count(),
            'closedCount' => OrderTab::query()->where('status', OrderTab::STATUS_CLOSED)->where('closed_at', '>=', $dayStart)->count(),
            'stays' => $this->staysInProgress(),
            'services' => OrderTab::services(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'reservation_id' => ['nullable', 'integer', 'exists:reservations,id'],
        ], [], ['label' => 'nom de la note', 'reservation_id' => 'chambre']);
        $tab = OrderTab::open($data['label'], $request->user(), isset($data['reservation_id']) ? Reservation::query()->find($data['reservation_id']) : null);

        return redirect()->route('admin.orders.show', $tab)->with('status', 'Note « '.$tab->label.' » ouverte : ajoutez la commande.');
    }

    public function show(OrderTab $tab): View
    {
        $tab->load(['orders.sales.lines', 'orders.creator', 'orders.server', 'stay.room', 'stay.guest', 'opener', 'closer']);
        $day = BusinessDay::today();
        // The catalogue of each service: restaurant (today's menu first, the other dishes folded) and bar.
        $catalogue = collect(OrderTab::services())->map(function (Department $department) use ($day) {
            $items = CatalogItem::query()->ofDepartment($department)->active()->ordered()->get();
            $byCategory = fn (Collection $list) => $list->groupBy(fn (CatalogItem $i) => $i->category ?? '');

            return [
                'department' => $department,
                'items' => $byCategory($items->filter(fn (CatalogItem $i) => $i->servedOn($day))),
                'offMenu' => $byCategory($items->reject(fn (CatalogItem $i) => $i->servedOn($day))),
            ];
        })->filter(fn (array $c) => $c['items']->isNotEmpty() || $c['offMenu']->isNotEmpty())->values();

        return view('admin.orders.show', [
            'tab' => $tab,
            'figures' => $tab->figures(),
            'catalogue' => $catalogue,
            'menuDay' => Department::Restauration->isOffered() ? $day : null,
            'stays' => $this->staysInProgress(),
        ]);
    }

    public function addOrder(Request $request, OrderTab $tab): RedirectResponse
    {
        $data = $request->validate(['items' => ['required', 'array'], 'items.*' => ['nullable', 'integer', 'min:0', 'max:'.Sale::MAX_QUANTITY]]);
        $order = $tab->addOrder($data['items']);

        return redirect()->route('admin.orders.show', $tab)
            ->with('status', 'Commande ajoutée ('.number_format($order->total(), 0, ',', ' ').' FCFA) : à servir.');
    }

    public function serve(Request $request, OrderTab $tab, TabOrder $order): RedirectResponse
    {
        abort_unless($order->order_tab_id === $tab->id, 404);
        $order->markServed($request->user());

        return back()->with('status', 'Commande servie.');
    }

    public function cancelOrder(Request $request, OrderTab $tab, TabOrder $order): RedirectResponse
    {
        abort_unless($order->order_tab_id === $tab->id, 404);
        $order->cancel($request->user());

        return redirect()->route('admin.orders.show', $tab)->with('status', 'Commande annulée.');
    }

    public function settle(OrderTabPaymentRequest $request, OrderTab $tab): RedirectResponse
    {
        $lines = $request->paymentLines();
        $change = $tab->settle($lines, now());
        $amount = array_sum(array_map(fn (array $l) => (float) $l['amount'], $lines));

        return redirect()->route('admin.orders.show', $tab)->with('status', 'Encaissé : '.number_format($amount, 0, ',', ' ').' FCFA.'
            .($change > 0 ? ' Monnaie à rendre : '.number_format($change, 0, ',', ' ').' FCFA.' : ''));
    }

    public function chargeRoom(Request $request, OrderTab $tab): RedirectResponse
    {
        $data = $request->validate(['reservation_id' => ['nullable', 'integer', 'exists:reservations,id']], [], ['reservation_id' => 'chambre']);
        $stay = isset($data['reservation_id']) ? Reservation::query()->find($data['reservation_id']) : null;
        $tab->chargeTo($stay);

        return redirect()->route('admin.orders.show', $tab)->with('status', $stay ? 'Note reportée sur la chambre N°'.$stay->room?->number.' : réglée avec le séjour.' : 'La note n\'est plus reportée sur une chambre.');
    }

    public function close(Request $request, OrderTab $tab): RedirectResponse
    {
        $tab->close($request->user());

        return redirect()->route('admin.orders.index')->with('status', 'Note « '.$tab->label.' » fermée.');
    }

    /** Guests in-house, for « Reporter sur la chambre ». */
    private function staysInProgress(): Collection
    {
        // Same list as the sales' « Reporter sur la chambre » (SaleController::staysInProgress).
        return Reservation::query()->where('status', ReservationStatus::Enregistree)
            ->with(['room', 'guest'])->get()
            ->filter(fn (Reservation $r) => $r->isStay())
            ->sortBy(fn (Reservation $r) => (string) $r->room?->number, SORT_NATURAL)->values();
    }
}
