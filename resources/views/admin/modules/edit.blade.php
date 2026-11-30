@extends('admin.layouts.admin')

@section('title', 'Modules')

@section('content')
    {{-- Configuration → Modules (client request, 2026-11-30): the Prestataire alone switches the
         hotel's modules. Off: menus hidden, pages blocked, nothing deleted. --}}
    @php
        $website = (bool) old('website', \App\Support\Modules::website() ? '1' : '0');
        $ticked = old('services', array_map(fn ($d) => $d->value, \App\Enums\Department::offeredSalesServices()));
        $orders = old('orders', (string) config('hotel.orders', '') === '1' ? '1' : '0') === '1';
    @endphp

    <div class="admin-page-header">
        <div>
            <h1><i class="far fa-puzzle-piece text-primary me-2"></i>Modules de l'hôtel</h1>
            <div class="dash-subtitle">Réservé au prestataire. L'hébergement est toujours actif. Désactiver un module ne supprime rien : ses menus disparaissent, ses pages sont bloquées, et ses ventes passées restent dans les chiffres.</div>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.modules.update') }}">
        @csrf
        @method('PUT')

        <div class="admin-card">
            <h5><i class="far fa-globe me-2 text-primary"></i>Site web public</h5>
            <input type="hidden" name="website" value="0">
            <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" role="switch" name="website" value="1" id="module-website" @checked($website)>
                <label class="form-check-label fw-semibold" for="module-website">Site web de l'hôtel (offre « Gestion + Site »)</label>
            </div>
            <div class="form-text">Désactivé (offre « Gestion ») : l'adresse du site ouvre l'application, les pages du site répondent « introuvable », et les menus « Site web » et « Demandes en ligne » disparaissent. La page des clients <code>/demande</code> (QR code) reste disponible.</div>
            @error('website')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
        </div>

        <div class="admin-card" id="services">
            <h5><i class="far fa-concierge-bell me-2 text-primary"></i>Services proposés</h5>
            <p class="text-muted small">En plus de l'hébergement. Seuls les services cochés apparaissent dans les menus, le catalogue, les recettes et le pilotage.</p>
            <div class="d-flex flex-wrap gap-4">
                @foreach (\App\Enums\Department::salesServices() as $service)
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="services[]" value="{{ $service->value }}" id="service-{{ $service->value }}" @checked(in_array($service->value, (array) $ticked, true))>
                        <label class="form-check-label" for="service-{{ $service->value }}"><i class="far {{ $service->icon() }} text-muted"></i> {{ $service->getLabel() }}</label>
                    </div>
                @endforeach
            </div>
            @error('services')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
            @error('services.*')<div class="text-danger small mt-1">{{ $message }}</div>@enderror

            {{-- « Commandes » (2026-11-29): off by default, needs the restaurant or the bar. --}}
            <div class="hotel-option mt-3">
                <input type="hidden" name="orders" value="0">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" name="orders" value="1" id="option-orders" @checked($orders)>
                    <label class="form-check-label fw-semibold" for="option-orders"><i class="far fa-concierge-bell text-muted"></i> Prise de commandes au restaurant et au bar</label>
                </div>
                <div class="form-text">Les serveurs et serveuses ouvrent une note par table ou par client, ajoutent les commandes, les marquent servies et les encaissent (menu « Commandes », rôle « Serveur / Serveuse »). Demande la restauration ou le bar. Désactivée, les ventes se font comme avant avec « Nouvelle vente ».</div>
                @error('orders')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
            </div>
        </div>

        <button type="submit" class="btn btn-primary">Enregistrer les modules</button>
    </form>
@endsection
