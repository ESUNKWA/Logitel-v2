@extends('admin.layouts.admin')

@section('title', 'Réservations de groupe')

@section('sweetalert', '1')

@section('content')
    <div class="admin-page-header">
        <div>
            <h1><x-admin::kind-icon kind="reservation" />Réservations de groupe</h1>
            <div class="dash-subtitle">Plusieurs chambres réservées en une fois par une entreprise. Chaque chambre reste une réservation ordinaire, dans <a href="{{ route('admin.reservations.index') }}">Réservations</a>.</div>
        </div>
        @can('reservations.manage')
            <a href="{{ route('admin.reservation-groups.create') }}" class="btn btn-primary"><i class="far fa-plus"></i> Nouvelle réservation de groupe</a>
        @endcan
    </div>

    <div class="admin-card">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Groupe</th>
                    <th>Entreprise</th>
                    <th>Formule</th>
                    <th>Première arrivée</th>
                    <th>Chambres</th>
                    <th>Montant</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($groups as $group)
                    <tr>
                        <td><span class="file-ref">{{ $group->reference() }}</span><div class="small text-muted">par {{ $group->creator?->name ?? '—' }}, le {{ $group->created_at?->format('d/m/Y') }}</div></td>
                        <td>{{ $group->guest?->fullName() }}<div class="small text-muted">{{ $group->expected_people }} personne{{ $group->expected_people > 1 ? 's' : '' }}</div></td>
                        <td><x-admin::mode-badge :mode="$group->pricing_mode" /></td>
                        <td>{{ $group->first_arrival ? \Illuminate\Support\Carbon::parse($group->first_arrival)->format('d/m/Y H\hi') : '—' }}</td>
                        <td>
                            {{ $group->active_count }} / {{ $group->requestedRooms() }}
                            @if ($group->late_count)
                                <div><span class="badge bg-danger" data-late-badge>{{ $group->late_count }} en retard</span></div>
                            @endif
                            @if ($group->arrived_count)
                                <div class="small text-muted">{{ $group->arrived_count }} arrivée{{ $group->arrived_count > 1 ? 's' : '' }}</div>
                            @endif
                            @if ($group->cancelled_at)
                                <div><span class="badge bg-secondary">Annulé</span></div>
                            @endif
                        </td>
                        <td>{{ number_format((float) $group->total, 0, ',', ' ') }} FCFA</td>
                        <td class="text-end"><a href="{{ route('admin.reservation-groups.show', $group) }}" class="btn btn-sm btn-outline-primary">Ouvrir</a></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-4">Aucune réservation de groupe pour l'instant.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $groups->links() }}
@endsection
