@extends('admin.layouts.admin')

@section('title', 'Groupe '.$group->reference())

@section('sweetalert', '1')

@section('content')
    @php
        $fcfa = fn ($amount) => number_format((float) $amount, 0, ',', ' ').' FCFA';
    @endphp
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
            @if ($attributed->isNotEmpty())
                {{-- Printing is for computers (no print buttons on phones, client request 2026-10-17). --}}
                <a href="{{ route('admin.reservation-groups.presence', $group) }}" target="_blank" rel="noopener" class="btn btn-outline-primary phone-hidden"><i class="fas fa-print"></i> Liste de présence</a>
            @endif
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
                <div class="table-responsive">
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
                </div>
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

    @php
        $assignable = $pending->filter(fn ($r) => $reasons[$r->id] === null)->values();
        $canAttribute = auth()->user()->can('reservations.manage');
        // Reopened after a refused attribution, or opened from an « Attribuer » link (?attribuer=ID).
        $wanted = old('reservation_id', request()->query('attribuer'));
        $wanted = is_scalar($wanted) && $assignable->contains('id', (int) $wanted) ? (int) $wanted : null;
        $reopen = $canAttribute && $assignable->isNotEmpty() && (($errors->any() && old('reservation_id') !== null) || $wanted !== null);
        // Step 3 (client request, 2026-12-16): expected employees not arrived yet, and periods over without anyone.
        $late = $pending->filter(fn ($r) => $r->isLateGroupArrival());
        $noShows = $pending->filter(fn ($r) => $r->isGroupNoShow());
        $lateFor = function ($reservation) {
            $minutes = max(0, (int) $reservation->check_in->diffInMinutes(now()));
            $hours = intdiv($minutes, 60);
            return $hours > 0 ? $hours.' h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) : $minutes.' min';
        };
    @endphp

    @if ($late->isNotEmpty())
        <div class="alert alert-warning" data-group-late>
            <i class="fas fa-user-clock"></i>
            {{ $late->count() }} {{ $late->count() > 1 ? 'salariés attendus ne sont pas encore arrivés' : 'salarié attendu n\'est pas encore arrivé' }}
            (arrivée prévue le {{ $late->sortBy('check_in')->first()->check_in->format('d/m/Y à H\hi') }}).
        </div>
    @endif
    @if ($noShows->isNotEmpty())
        <div class="alert alert-secondary" data-group-no-show>
            <i class="far fa-user-times"></i>
            {{ $noShows->count() }} chambre{{ $noShows->count() > 1 ? 's' : '' }} non venue{{ $noShows->count() > 1 ? 's' : '' }} : la période est passée sans arrivée. Annulez-{{ $noShows->count() > 1 ? 'les' : 'la' }} depuis la réservation si personne ne viendra.
        </div>
    @endif

    {{-- Step 2 (client request, 2026-12-15): the employees arrive one by one; each gets one of the group's rooms. --}}
    <div class="admin-card mb-3" id="attribuer">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
            <h2 class="h6 text-uppercase text-muted fw-bold mb-0">À attribuer ({{ $pending->count() }})
                <span class="fw-normal">— {{ $attributed->count() }} / {{ $attributed->count() + $pending->count() }} chambre{{ $attributed->count() + $pending->count() > 1 ? 's' : '' }} attribuée{{ $attributed->count() > 1 ? 's' : '' }}</span></h2>
            @if ($canAttribute && $assignable->isNotEmpty())
                <button type="button" class="btn btn-success" data-attribute-open><i class="fas fa-user-check"></i> Accueillir un salarié</button>
            @endif
        </div>
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Chambre</th>
                    <th>Réservation</th>
                    <th>Arrivée prévue</th>
                    <th>Départ</th>
                    <th>État</th>
                    <th>Montant</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($pending as $reservation)
                    <tr>
                        <td><strong>N°{{ $reservation->room?->number }}</strong><div class="small text-muted">{{ $reservation->room?->roomType?->name }}</div></td>
                        <td><x-admin::file-badge :file="$reservation" /></td>
                        <td data-order="{{ $reservation->check_in->timestamp }}">{{ $reservation->check_in->format('d/m/Y H\hi') }}</td>
                        <td data-order="{{ $reservation->check_out->timestamp }}">{{ $reservation->check_out->format('d/m/Y H\hi') }}</td>
                        <td>
                            @if ($reservation->isGroupNoShow())
                                <span class="badge bg-secondary">Non venu</span>
                            @elseif ($reservation->isLateGroupArrival())
                                <span class="badge bg-danger">En retard depuis {{ $lateFor($reservation) }}</span>
                            @endif
                            @if ($reasons[$reservation->id] === null)
                                <span class="badge bg-success">Prête</span>
                            @else
                                <span class="small text-muted">{{ $reasons[$reservation->id] }}</span>
                            @endif
                        </td>
                        <td>{{ $fcfa($reservation->total_amount) }}
                            @if ($reservation->hasDiscount())
                                <div class="small text-success">remise − {{ number_format((float) $reservation->discount_amount, 0, ',', ' ') }}</div>
                            @endif
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex flex-wrap gap-1 justify-content-end">
                                @if ($canAttribute && $reasons[$reservation->id] === null)
                                    <button type="button" class="btn btn-sm btn-success" data-attribute-open="{{ $reservation->id }}"><i class="fas fa-user-check"></i> Attribuer</button>
                                @endif
                                @can('reservations.manage')
                                    <a href="{{ route('admin.reservations.edit', $reservation) }}" class="btn btn-sm btn-outline-primary">Ouvrir</a>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-4">Toutes les chambres du groupe sont attribuées.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="admin-card mb-3">
        <h2 class="h6 text-uppercase text-muted fw-bold">Attribuées ({{ $attributed->count() }})</h2>
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Chambre</th>
                    <th>Salarié</th>
                    <th>Téléphone</th>
                    <th>Installé le</th>
                    <th>Départ prévu</th>
                    <th>Statut</th>
                    <th>Reste dû</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($attributed as $reservation)
                    <tr>
                        <td><strong>N°{{ $reservation->room?->number }}</strong><div class="small text-muted">{{ $reservation->room?->roomType?->name }}</div></td>
                        <td>{{ $reservation->occupant?->fullName() ?? '—' }}<div><x-admin::file-badge :file="$reservation" /></div></td>
                        <td class="text-nowrap" data-search="{{ \App\Support\PhoneFormat::searchText($reservation->occupant?->phone) }}">@if ($reservation->occupant?->phone)<a href="tel:{{ preg_replace('/[^0-9+]/', '', $reservation->occupant->phone) }}">{{ \App\Support\PhoneFormat::display($reservation->occupant->phone) }}</a>@else — @endif</td>
                        <td data-order="{{ $reservation->checked_in_at?->timestamp }}">{{ $reservation->checked_in_at?->format('d/m/Y H\hi') ?? '—' }}<div class="small text-muted">par {{ $reservation->checkedInBy?->name ?? '—' }}</div></td>
                        <td data-order="{{ $reservation->check_out->timestamp }}">{{ $reservation->check_out->format('d/m/Y H\hi') }}</td>
                        <td><span class="badge bg-{{ $reservation->status->getColor() }}">{{ $reservation->status->affectationLabel() }}</span></td>
                        <td>{{ $fcfa($reservation->invoice?->remainingAmount() ?? 0) }}</td>
                        <td class="text-end">
                            @can('affectations.view')
                                <a href="{{ route('admin.affectations.show', $reservation) }}" class="btn btn-sm btn-outline-secondary">Voir l'affectation</a>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-4">Aucun salarié installé pour l'instant.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($cancelled->isNotEmpty())
        <div class="admin-card">
            <h2 class="h6 text-uppercase text-muted fw-bold">Annulées ({{ $cancelled->count() }})</h2>
            <table class="table align-middle">
                <thead>
                    <tr><th>Chambre</th><th>Réservation</th><th>Arrivée prévue</th><th>Acompte encaissé</th></tr>
                </thead>
                <tbody>
                    @foreach ($cancelled as $reservation)
                        <tr>
                            <td>N°{{ $reservation->room?->number }}</td>
                            <td><x-admin::file-badge :file="$reservation" /></td>
                            <td>{{ $reservation->check_in->format('d/m/Y H\hi') }}</td>
                            <td>{{ $fcfa($reservation->invoice?->amountPaid() ?? 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($canAttribute && $assignable->isNotEmpty())
        {{-- Attribution: the employee's name and phone, and one of the group's rooms ready now.
             Nothing is cashed (the company settles its invoices). admin.js [data-attribute-modal]. --}}
        <div class="modal fade" id="attributeModal" tabindex="-1" aria-labelledby="attributeModalTitle" aria-hidden="true" data-attribute-modal @if ($reopen) data-reopen="{{ $wanted ?? '' }}" @endif>
            <div class="modal-dialog modal-fullscreen-sm-down">
                <div class="modal-content">
                    <form method="POST" action="{{ route('admin.reservation-groups.attribute', $group) }}" class="modal-form">
                        @csrf
                        <div class="modal-header">
                            <h2 class="modal-title h5" id="attributeModalTitle"><i class="fas fa-user-check"></i> Accueillir un salarié</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                        </div>
                        <div class="modal-body">
                            <p class="small text-muted">{{ $group->guest?->fullName() }} — la chambre reste facturée à l'entreprise ; rien n'est encaissé ici.</p>
                            <div class="mb-3">
                                <label class="form-label" for="attribute-last-name">Nom *</label>
                                <input type="text" class="form-control @error('last_name') is-invalid @enderror" id="attribute-last-name" name="last_name" value="{{ old('last_name') }}" maxlength="255" required autocomplete="off">
                                @error('last_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="attribute-first-name">Prénom</label>
                                <input type="text" class="form-control @error('first_name') is-invalid @enderror" id="attribute-first-name" name="first_name" value="{{ old('first_name') }}" maxlength="255" autocomplete="off">
                                @error('first_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="attribute-phone">Téléphone *</label>
                                <input type="tel" class="form-control @error('phone') is-invalid @enderror" id="attribute-phone" name="phone" value="{{ old('phone') }}" maxlength="30" required autocomplete="off">
                                @error('phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="mb-1">
                                <label class="form-label" for="attribute-room">Chambre *</label>
                                <select class="form-select @error('reservation_id') is-invalid @enderror" id="attribute-room" name="reservation_id" required data-attribute-room>
                                    @foreach ($assignable as $reservation)
                                        <option value="{{ $reservation->id }}" @selected($wanted === $reservation->id) data-hint="{{ $reservation->room?->roomType?->name }} · départ {{ $reservation->check_out->format('d/m H\hi') }}">N°{{ $reservation->room?->number }} — {{ $reservation->room?->roomType?->name }}</option>
                                    @endforeach
                                </select>
                                @error('reservation_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-text">Seules les chambres du groupe prêtes maintenant sont proposées.</div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fermer</button>
                            <button type="submit" class="btn btn-success">Attribuer et installer</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
@endsection
