@extends('admin.layouts.admin')

@section('title', 'Note « '.$tab->label.' »')
@section('sweetalert-confirm', '1')

@section('content')
    {{-- A customer's note (client request, 2026-11-28): rounds to serve / served, cashing at any time,
         room charge, closing. Phone first: the waitress's main screen. --}}
    @php
        $fcfa = fn ($v) => number_format((float) $v, 0, ',', ' ');
        $oldItems = (array) old('items', []);
        $orders = $tab->orders->reject(fn ($o) => $o->isCancelled())->values();
        $cancelled = $tab->orders->filter(fn ($o) => $o->isCancelled());
        $canClose = $tab->isOpen() && $figures['toServe'] === 0 && $figures['remaining'] <= 0;
        $number = 0;
    @endphp

    <div class="admin-page-header">
        <div>
            <a href="{{ route('admin.orders.index') }}" class="small"><i class="far fa-chevron-left"></i> Toutes les commandes</a>
            <h1 class="mt-1"><i class="far fa-concierge-bell text-primary me-2"></i>{{ $tab->label }}</h1>
            <div class="dash-subtitle">
                @if ($tab->isOpen())
                    <span class="badge bg-success">Ouverte</span>
                @else
                    <span class="badge bg-secondary">Fermée à {{ $tab->closed_at?->format('H\hi') }}</span>
                @endif
                depuis {{ $tab->created_at->format('H\hi') }} · ouverte par {{ $tab->opener?->name ?? '—' }}
                @if ($tab->stay)
                    · <i class="far fa-bed"></i> reportée sur la chambre N°{{ $tab->stay->room?->number }} ({{ $tab->stay->guest?->fullName() }})
                @endif
            </div>
        </div>
    </div>

    <section class="order-figures" aria-label="Montants de la note">
        <div class="order-figure"><span>Total</span><strong>{{ $fcfa($figures['total']) }} <small>F</small></strong></div>
        <div class="order-figure"><span>Payé</span><strong>{{ $fcfa($figures['paid']) }} <small>F</small></strong></div>
        <div class="order-figure {{ $figures['remaining'] > 0 ? 'is-due' : 'is-ok' }}"><span>Reste à payer</span><strong>{{ $fcfa($figures['remaining']) }} <small>F</small></strong></div>
        @if ($figures['charged'] > 0)
            <div class="order-figure"><span>Sur la chambre</span><strong>{{ $fcfa($figures['charged']) }} <small>F</small></strong></div>
        @endif
    </section>

    {{-- The rounds, oldest first --}}
    <section class="order-rounds" aria-label="Commandes">
        @forelse ($orders as $order)
            @php
                $number++;
                $minutes = (int) $order->created_at->diffInMinutes(now());
                $sales = $order->sales->where('status', \App\Models\Sale::STATUS_VALID);
            @endphp
            <article class="admin-card order-round {{ $order->isToServe() ? 'is-waiting' : 'is-served' }}">
                <div class="order-round__head">
                    <div>
                        <strong>Commande {{ $number }}</strong>
                        <span class="small text-muted">· {{ $order->created_at->format('H\hi') }} · {{ $order->creator?->name ?? '—' }}</span>
                    </div>
                    @if ($order->isToServe())
                        <span class="badge {{ $minutes >= 15 ? 'bg-danger' : 'bg-warning text-dark' }}"><i class="far fa-clock"></i> À servir · {{ $minutes }} min</span>
                    @else
                        <span class="badge bg-success"><i class="far fa-check"></i> Servie à {{ $order->served_at?->format('H\hi') }}</span>
                    @endif
                </div>
                <ul class="order-round__lines">
                    @foreach ($sales as $sale)
                        @foreach ($sale->lines as $line)
                            <li>
                                <span><i class="far {{ $sale->department->icon() }} text-muted"></i> <strong>{{ $line->quantity }} ×</strong> {{ $line->label }}</span>
                                <span class="text-nowrap">{{ $fcfa($line->line_total) }} F</span>
                            </li>
                        @endforeach
                    @endforeach
                </ul>
                <div class="order-round__foot">
                    <span class="fw-bold">{{ $fcfa($order->total()) }} F</span>
                    @if ($order->isToServe() && $tab->isOpen())
                        <div class="order-round__actions">
                            <form method="POST" action="{{ route('admin.orders.cancel', [$tab, $order]) }}" data-confirm="La commande {{ $number }} sera annulée (rien n'a été servi ni encaissé)." data-confirm-button="Oui, annuler la commande" data-confirm-danger>
                                @csrf
                                <button type="submit" class="btn btn-outline-danger"><i class="far fa-times"></i> Annuler</button>
                            </form>
                            <form method="POST" action="{{ route('admin.orders.serve', [$tab, $order]) }}">
                                @csrf
                                <button type="submit" class="btn btn-success"><i class="far fa-check"></i> Servie</button>
                            </form>
                        </div>
                    @endif
                </div>
            </article>
        @empty
            <p class="text-muted">Aucune commande pour l'instant : ajoutez la première ci-dessous.</p>
        @endforelse
        @if ($cancelled->isNotEmpty())
            <p class="small text-muted mb-0">{{ $cancelled->count() }} commande{{ $cancelled->count() > 1 ? 's' : '' }} annulée{{ $cancelled->count() > 1 ? 's' : '' }}.</p>
        @endif
    </section>

    @if ($tab->isOpen())
        {{-- New round: restaurant and bar together; one sale per service is recorded (OrderTab::addOrder). --}}
        <details class="admin-card order-add" @if ($orders->isEmpty() || $errors->has('items')) open @endif>
            <summary><i class="far fa-plus-circle text-primary"></i> {{ $orders->isEmpty() ? 'Commande' : 'Nouvelle commande' }}</summary>
            @if ($catalogue->isEmpty())
                <p class="text-muted mt-3 mb-0">Le catalogue du restaurant et du bar est vide : demandez au gérant de le compléter.</p>
            @else
                <form method="POST" action="{{ route('admin.orders.add', $tab) }}" data-sale-form class="mt-3"
                    data-tax-rules="{{ json_encode(collect($catalogue)->mapWithKeys(fn ($service) => [$service['department']->value => \App\Models\Tax::rulesFor($service['department'])])->all()) }}">
                    @csrf
                    <div class="sale-filter">
                        <div class="input-group">
                            <span class="input-group-text"><i class="far fa-search"></i></span>
                            <input type="search" class="form-control" placeholder="Filtrer : bissap, poulet…" aria-label="Filtrer les plats et boissons" autocomplete="off" enterkeyhint="search" data-sale-filter-input>
                        </div>
                        <p class="small text-muted mt-2 mb-0" data-sale-filter-empty hidden>Aucun article ne correspond.</p>
                    </div>
                    @foreach ($catalogue as $service)
                        <h3 class="order-service"><i class="far {{ $service['department']->icon() }}"></i> {{ $service['department']->getLabel() }}</h3>
                        @if ($service['department']->servesByDay() && $menuDay)
                            <div class="sale-menu-day"><i class="far fa-utensils"></i> Menu du jour — {{ $menuDay->translatedFormat('l j F') }}</div>
                        @endif
                        @include('admin.sales._items', ['groups' => $service['items']])
                        @if ($service['offMenu']->isNotEmpty())
                            <details class="sale-off-menu">
                                <summary>Hors menu du jour <span class="badge bg-light text-dark">{{ $service['offMenu']->flatten(1)->count() }}</span></summary>
                                @include('admin.sales._items', ['groups' => $service['offMenu']])
                            </details>
                        @endif
                    @endforeach
                    <div class="order-add__submit">
                        <span class="order-add__total" data-sale-total>Total : 0 F</span>
                        <button type="submit" class="btn btn-primary btn-lg"><i class="far fa-check"></i> Ajouter la commande</button>
                    </div>
                </form>
            @endif
        </details>
    @endif

    @if ($figures['remaining'] > 0)
        @can('payments.create')
            <section class="admin-card order-pay" aria-label="Encaisser">
                <h5><i class="far fa-coins text-primary"></i> Encaisser</h5>
                <p class="small text-muted">Avant ou après le service, tout ou une partie. Reste à payer : <strong>{{ $fcfa($figures['remaining']) }} FCFA</strong>.</p>
                <form method="POST" action="{{ route('admin.orders.settle', $tab) }}">
                    @csrf
                    @include('admin.payments._lines', ['due' => $figures['remaining'], 'required' => true, 'sharedReceived' => true, 'idPrefix' => 'tab',
                        'defaultAmount' => (string) (int) round($figures['remaining'])])
                    <button type="submit" class="btn btn-primary btn-lg w-100 mt-3"><i class="far fa-coins"></i> Enregistrer l'encaissement</button>
                </form>
            </section>
        @endcan
    @endif

    @if ($tab->isOpen())
        @if ($stays->isNotEmpty() || $tab->stay)
            <details class="admin-card order-room" @if ($errors->has('reservation_id')) open @endif>
                <summary><i class="far fa-bed text-primary"></i> Client de l'hôtel : reporter sur la chambre</summary>
                <form method="POST" action="{{ route('admin.orders.room', $tab) }}" class="mt-3">
                    @csrf
                    <select class="form-select" name="reservation_id" aria-label="Chambre du client">
                        <option value="">Non — le client paie sur place</option>
                        @foreach ($stays as $stay)
                            <option value="{{ $stay->id }}" @selected($tab->reservation_id === $stay->id)>N°{{ $stay->room?->number }} — {{ $stay->guest?->fullName() }}</option>
                        @endforeach
                    </select>
                    <p class="small text-muted mt-2 mb-2">Ce qui n'a pas encore été payé est réglé avec le séjour, à la sortie du client.</p>
                    <button type="submit" class="btn btn-outline-primary w-100">Enregistrer</button>
                </form>
            </details>
        @endif

        <section class="order-close">
            @if ($canClose)
                <form method="POST" action="{{ route('admin.orders.close', $tab) }}" data-confirm="La note « {{ $tab->label }} » sera fermée." data-confirm-button="Oui, fermer la note">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary btn-lg w-100"><i class="far fa-check-double"></i> Fermer la note</button>
                </form>
            @else
                <p class="small text-muted text-center mb-0">
                    La note se ferme quand tout est servi et réglé
                    @if ($figures['toServe'] > 0) — {{ $figures['toServe'] }} commande(s) à servir @endif
                    @if ($figures['remaining'] > 0) — {{ $fcfa($figures['remaining']) }} F à encaisser @endif.
                </p>
            @endif
        </section>
    @endif
@endsection
