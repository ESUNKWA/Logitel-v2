@extends('admin.layouts.admin')

@section('title', 'Commandes')

@section('content')
    {{-- Customers' notes at the restaurant and the bar (client request, 2026-11-28), phone first. --}}
    @php
        $fcfa = fn ($v) => number_format((float) $v, 0, ',', ' ');
    @endphp

    <div class="admin-page-header">
        <div>
            <h1><i class="far fa-concierge-bell text-primary me-2"></i>Commandes</h1>
            <div class="dash-subtitle">Les notes des clients du restaurant et du bar : commandes à servir, servies, à encaisser.</div>
        </div>
    </div>

    @if ($services === [])
        <div class="alert alert-info">Ni la restauration ni le bar ne sont proposés{{ auth()->user()->can('modules.manage') ? ' : cochez-les dans Configuration → Modules' : ' : contactez votre prestataire' }}.</div>
    @else
        <form method="POST" action="{{ route('admin.orders.store') }}" class="admin-card order-new">
            @csrf
            <label class="form-label fw-bold" for="tab-label">Nouvelle note</label>
            <div class="order-new__row">
                <input type="text" class="form-control form-control-lg @error('label') is-invalid @enderror" id="tab-label" name="label" maxlength="120"
                    value="{{ old('label') }}" placeholder="Table 4, M. Bakayoko, Terrasse…" autocomplete="off" required>
                <button type="submit" class="btn btn-primary btn-lg"><i class="far fa-plus"></i> Ouvrir</button>
            </div>
            @error('label')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
            @if ($stays->isNotEmpty())
                <details class="order-new__room mt-2" @if (old('reservation_id')) open @endif>
                    <summary class="small">Client de l'hôtel ? Reporter la note sur sa chambre</summary>
                    <select class="form-select mt-2" name="reservation_id" aria-label="Chambre du client">
                        <option value="">Non — le client paie sur place</option>
                        @foreach ($stays as $stay)
                            <option value="{{ $stay->id }}" @selected((string) old('reservation_id') === (string) $stay->id)>N°{{ $stay->room?->number }} — {{ $stay->guest?->fullName() }}</option>
                        @endforeach
                    </select>
                </details>
            @endif
        </form>

        {{-- Refreshed every 15 s (admin.js [data-orders-refresh]) while nobody types in it. --}}
        <div id="orders-board" data-orders-refresh>
            <ul class="nav nav-pills mb-3 reservation-tabs">
                <li class="nav-item"><a class="nav-link {{ $closed ? '' : 'active' }}" href="{{ route('admin.orders.index') }}">En cours <span class="badge bg-light text-dark">{{ $openCount }}</span></a></li>
                <li class="nav-item"><a class="nav-link {{ $closed ? 'active' : '' }}" href="{{ route('admin.orders.index', ['onglet' => 'fermees']) }}">Fermées aujourd'hui <span class="badge bg-light text-dark">{{ $closedCount }}</span></a></li>
            </ul>

            <div class="order-cards">
                @forelse ($cards as $card)
                    @php
                        $tab = $card['tab'];
                        $f = $card['figures'];
                        $waitingFor = $card['waiting'] ? (int) $card['waiting']->created_at->diffInMinutes(now()) : null;
                    @endphp
                    <a href="{{ route('admin.orders.show', $tab) }}" class="order-card {{ $f['toServe'] > 0 ? 'is-waiting' : ($f['remaining'] > 0 ? 'is-due' : 'is-done') }}">
                        <div class="order-card__head">
                            <span class="order-card__label">{{ $tab->label }}</span>
                            <span class="order-card__total">{{ $fcfa($f['total']) }} F</span>
                        </div>
                        <div class="order-card__badges">
                            @if (! $tab->isOpen())
                                <span class="badge bg-secondary">Fermée à {{ $tab->closed_at?->format('H\hi') }}</span>
                            @endif
                            @if ($f['toServe'] > 0)
                                <span class="badge {{ $waitingFor >= 15 ? 'bg-danger' : 'bg-warning text-dark' }}"><i class="far fa-clock"></i> {{ $f['toServe'] }} à servir · {{ $waitingFor }} min</span>
                            @elseif ($tab->isOpen() && $tab->orders->isNotEmpty())
                                <span class="badge bg-success"><i class="far fa-check"></i> Servie</span>
                            @elseif ($tab->isOpen())
                                <span class="badge bg-light text-dark">Aucune commande</span>
                            @endif
                            @if ($f['remaining'] > 0)
                                <span class="badge bg-danger">Reste {{ $fcfa($f['remaining']) }} F</span>
                            @elseif ($f['total'] > 0 && $f['charged'] <= 0)
                                <span class="badge bg-success">Réglée</span>
                            @endif
                            @if ($tab->stay)
                                <span class="badge bg-info"><i class="far fa-bed"></i> Ch. N°{{ $tab->stay->room?->number }}</span>
                            @endif
                        </div>
                        <div class="order-card__meta">Ouverte à {{ $tab->created_at->format('H\hi') }} par {{ $tab->opener?->name ?? '—' }} · {{ trans_choice(':count commande|:count commandes', $tab->orders->where('status', '!=', \App\Models\TabOrder::STATUS_CANCELLED)->count()) }}</div>
                    </a>
                @empty
                    <div class="fd-empty"><i class="far fa-concierge-bell"></i> {{ $closed ? 'Aucune note fermée aujourd\'hui.' : 'Aucune note en cours : ouvrez-en une ci-dessus.' }}</div>
                @endforelse
            </div>
        </div>
    @endif
@endsection
