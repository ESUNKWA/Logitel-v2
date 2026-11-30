{{-- Read-only list of the hotel's modules (Configuration → Hôtel): the Prestataire alone changes
     them (Configuration → Modules, client request 2026-11-30). --}}
@php
    $offered = \App\Enums\Department::offeredSalesServices();
    $modules = [
        ['far fa-bed', 'Hébergement', true],
        ['far fa-globe', 'Site web public', \App\Support\Modules::website()],
        ...array_map(fn ($d) => ['far '.$d->icon(), $d->getLabel(), in_array($d, $offered, true)], \App\Enums\Department::salesServices()),
        ['far fa-concierge-bell', 'Prise de commandes', \App\Models\OrderTab::enabled()],
    ];
@endphp
<div class="admin-card" id="services">
    <h5><i class="far fa-puzzle-piece me-2 text-primary"></i>Modules de l'hôtel</h5>
    <p class="text-muted small">Activés par votre prestataire selon votre abonnement. Pour en ajouter ou en retirer un, contactez-le.</p>
    <ul class="list-unstyled d-flex flex-wrap gap-2 mb-0">
        @foreach ($modules as [$icon, $label, $on])
            <li class="badge {{ $on ? 'bg-success' : 'bg-light text-muted border' }} fw-normal fs-6">
                <i class="{{ $icon }}" aria-hidden="true"></i> {{ $label }} <span class="visually-hidden">{{ $on ? 'activé' : 'désactivé' }}</span>
                @unless ($on)<span aria-hidden="true">· désactivé</span>@endunless
            </li>
        @endforeach
    </ul>
    @can('modules.manage')
        <a href="{{ route('admin.modules.edit') }}" class="btn btn-outline-primary btn-sm mt-3"><i class="far fa-puzzle-piece"></i> Gérer les modules</a>
    @endcan
</div>
