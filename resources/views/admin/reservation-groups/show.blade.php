@extends('admin.layouts.admin')

@section('title', 'Groupe '.$group->reference())

@section('sweetalert', '1')

@section('content')
    @php($fcfa = fn ($amount) => number_format((float) $amount, 0, ',', ' ').' FCFA')
    <div class="admin-page-header">
        <div>
            <h1><x-admin::kind-icon kind="reservation" />{{ $group->guest?->fullName() }}</h1>
            <div class="dash-subtitle">
                <span class="file-ref">{{ $group->reference() }}</span> · réservation de groupe
                · {{ $group->expected_people }} personne{{ $group->expected_people > 1 ? 's' : '' }} attendue{{ $group->expected_people > 1 ? 's' : '' }}
                · <x-admin::mode-badge :mode="$group->pricing_mode" />
                · créée par {{ $group->creator?->name ?? '—' }} le {{ $group->created_at?->format('d/m/Y à H\hi') }}
                @if ($group->cancelled_at)
                    · <span class="badge bg-secondary">Annulée le {{ $group->cancelled_at->format('d/m/Y') }} par {{ $group->cancelledBy?->name ?? '—' }}</span>
                @endif
            </div>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="{{ route('admin.reservation-groups.index') }}" class="btn btn-outline-secondary">Tous les groupes</a>
            @if ($pendingCount > 0)
                @can('reservations.cancel')
                    <form method="POST" action="{{ route('admin.reservation-groups.cancel', $group) }}"
                          data-confirm="Les {{ $pendingCount }} chambre{{ $pendingCount > 1 ? 's' : '' }} du groupe dont le client n'est pas encore arrivé seront annulées. Les chambres déjà occupées ne changent pas ; les acomptes restent sur les factures."
                          data-confirm-title="Annuler la réservation de groupe ?" data-confirm-button="Oui, annuler le groupe" data-confirm-cancel="Non, le garder" data-confirm-danger>
                        @csrf
                        <button type="submit" class="btn btn-outline-danger"><i class="far fa-times"></i> Annuler le groupe</button>
                    </form>
                @endcan
            @endif
        </div>
    </div>

    @if (session('group_notes'))
        <div class="alert alert-warning">
            @foreach ((array) session('group_notes') as $note)
                <div><i class="far fa-exclamation-triangle"></i> {{ $note }}</div>
            @endforeach
        </div>
    @endif

    <div class="row g-3 mb-3">
        <div class="col-md-6">
            <div class="admin-card h-100">
                <h2 class="h6 text-uppercase text-muted fw-bold">Demande</h2>
                <table class="table table-sm table-keep mb-0">
                    <thead>
                        <tr><th>Type</th><th>Arrivée</th><th>Durée</th><th class="text-end">Demandées</th><th class="text-end">Réservées</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($group->requested_lines ?? [] as $line)
                            <tr>
                                <td>{{ $line['room_type'] ?? '—' }}</td>
                                <td>{{ isset($line['arrival']) ? \Illuminate\Support\Carbon::parse($line['arrival'])->format('d/m/Y H\hi') : '—' }}</td>
                                <td>{{ $group->pricing_mode->durationLabel((int) ($line['duration'] ?? 1)) }}</td>
                                <td class="text-end">{{ (int) ($line['quantity'] ?? 0) }}</td>
                                <td class="text-end {{ (int) ($line['booked'] ?? 0) < (int) ($line['quantity'] ?? 0) ? 'text-danger fw-semibold' : '' }}">{{ (int) ($line['booked'] ?? 0) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($group->notes)
                    <div class="mt-2 small"><strong>Notes :</strong> {!! nl2br(e($group->notes)) !!}</div>
                @endif
            </div>
        </div>
        <div class="col-md-6">
            <div class="admin-card h-100">
                <h2 class="h6 text-uppercase text-muted fw-bold">Montants <span class="fw-normal">(hors chambres annulées)</span></h2>
                <dl class="row mb-0">
                    <dt class="col-6">Total</dt><dd class="col-6 text-end">{{ $fcfa($totals['amount']) }}</dd>
                    <dt class="col-6">Encaissé</dt><dd class="col-6 text-end">{{ $fcfa($totals['paid']) }}</dd>
                    <dt class="col-6">Reste dû</dt><dd class="col-6 text-end fw-bold">{{ $fcfa($totals['due']) }}</dd>
                    @if ($totals['paidAll'] > $totals['paid'])
                        <dt class="col-6 text-muted fw-normal">Acomptes sur chambres annulées</dt><dd class="col-6 text-end text-muted">{{ $fcfa($totals['paidAll'] - $totals['paid']) }}</dd>
                    @endif
                </dl>
                <div class="form-text">Chaque chambre a sa propre facture : encaissez depuis la réservation de la chambre ou à l'arrivée du client.</div>
            </div>
        </div>
    </div>

    <div class="admin-card">
        <h2 class="h6 text-uppercase text-muted fw-bold">Chambres du groupe ({{ $reservations->count() }})</h2>
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Réservation</th>
                    <th>Chambre</th>
                    <th>Arrivée</th>
                    <th>Départ</th>
                    <th>Statut</th>
                    <th>Montant</th>
                    <th>Reste dû</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($reservations as $reservation)
                    <tr>
                        <td><x-admin::file-badge :file="$reservation" /></td>
                        <td>N°{{ $reservation->room?->number }} <div class="small text-muted">{{ $reservation->room?->roomType?->name }}</div></td>
                        <td data-order="{{ $reservation->check_in->timestamp }}">{{ $reservation->check_in->format('d/m/Y H\hi') }}</td>
                        <td data-order="{{ $reservation->check_out->timestamp }}">{{ $reservation->check_out->format('d/m/Y H\hi') }}</td>
                        <td>
                            <span class="badge bg-{{ $reservation->status->reservationColor() }}">{{ $reservation->status->reservationLabel() }}</span>
                            @if ($reservation->isPendingBooking())
                                @if ($reservation->is_guaranteed)
                                    <div><span class="badge bg-success">Soldée · chambre garantie</span></div>
                                @else
                                    <div><span class="badge bg-warning">Non soldée · non garantie</span></div>
                                @endif
                            @endif
                        </td>
                        <td>{{ $fcfa($reservation->total_amount) }}
                            @if ($reservation->hasDiscount())
                                <div class="small text-success">remise − {{ number_format((float) $reservation->discount_amount, 0, ',', ' ') }}</div>
                            @endif
                        </td>
                        <td>{{ $reservation->status === \App\Enums\ReservationStatus::Annulee ? '—' : $fcfa($reservation->invoice?->remainingAmount() ?? 0) }}</td>
                        <td class="text-end">
                            @if ($reservation->hasStarted())
                                @can('affectations.view')
                                    <a href="{{ route('admin.affectations.show', $reservation) }}" class="btn btn-sm btn-outline-secondary">Voir l'affectation</a>
                                @endcan
                            @elseif ($reservation->isPendingBooking())
                                @can('reservations.manage')
                                    <a href="{{ route('admin.reservations.edit', $reservation) }}" class="btn btn-sm btn-outline-primary">Ouvrir</a>
                                @endcan
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-4">Aucune chambre dans ce groupe.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
