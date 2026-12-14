@extends('admin.layouts.admin')

@section('title', 'Réservation de groupe')

{{-- Messages, errors and confirmations as SweetAlert pop-ups (admin.js). --}}
@section('sweetalert', '1')

@section('content')
    @php
        $oldLines = old('lines');
        $lines = is_array($oldLines) && $oldLines !== [] ? array_values(array_filter($oldLines, 'is_array')) : [['quantity' => 1, 'duration' => 1]];
        $mode = \App\Enums\PricingMode::tryFrom((string) old('pricing_mode')) ?? \App\Enums\PricingMode::Nuitee;
        $offers = fn ($case) => $roomTypes->contains(fn ($type) => $case->rateFor($type) !== null);
        if (! $offers($mode)) {
            $mode = collect(\App\Enums\PricingMode::rated())->first(fn ($case) => $offers($case)) ?? $mode;
        }
        $companyChoice = old('company_choice', $companies->isEmpty() ? 'new' : 'existing');
        $unitLabels = collect(\App\Enums\PricingMode::rated())->mapWithKeys(fn ($case) => [$case->value => ucfirst($case->unitPlural())]);
    @endphp

    <div class="admin-page-header">
        <div>
            <h1><x-admin::kind-icon kind="reservation" />Réservation de groupe</h1>
            <div class="dash-subtitle">Une entreprise réserve plusieurs chambres en une fois : indiquez les types et le nombre de chambres, l'application choisit les chambres libres.</div>
        </div>
        <a href="{{ route('admin.reservation-groups.index') }}" class="btn btn-outline-secondary"><i class="far fa-users"></i> Réservations de groupe</a>
    </div>

    <div class="admin-card">
        <form method="POST" action="{{ route('admin.reservation-groups.store') }}" data-group-form
              data-availability-url="{{ route('admin.reservation-groups.availability') }}"
              data-unit-labels="{{ json_encode($unitLabels) }}">
            @csrf

            {{-- The company: an existing client « personne morale », or a new one. --}}
            <h2 class="h6 text-uppercase text-muted fw-bold mb-3">Entreprise</h2>
            <div class="btn-group btn-group-sm mb-3" role="group" aria-label="Entreprise">
                <input type="radio" class="btn-check" name="company_choice" id="company-existing" value="existing" data-company-choice @checked($companyChoice === 'existing') @disabled($companies->isEmpty())>
                <label class="btn btn-outline-primary" for="company-existing"><i class="far fa-building me-1"></i> Entreprise existante</label>
                <input type="radio" class="btn-check" name="company_choice" id="company-new" value="new" data-company-choice @checked($companyChoice === 'new')>
                <label class="btn btn-outline-primary" for="company-new"><i class="far fa-plus me-1"></i> Nouvelle entreprise</label>
            </div>

            <div class="row g-2 mb-3" data-company-existing @if ($companyChoice !== 'existing') hidden @endif>
                <div class="col-md-6">
                    <label class="form-label" for="guest_id">Entreprise</label>
                    <select class="form-select @error('guest_id') is-invalid @enderror" id="guest_id" name="guest_id" @disabled($companyChoice !== 'existing')>
                        <option value="">Choisissez l'entreprise</option>
                        @foreach ($companies as $company)
                            <option value="{{ $company->id }}" @selected((string) old('guest_id') === (string) $company->id) data-hint="{{ \App\Support\PhoneFormat::display($company->phone) }}">{{ $company->fullName() }}</option>
                        @endforeach
                    </select>
                    @error('guest_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>

            <div class="row g-2 mb-3" data-company-new @if ($companyChoice !== 'new') hidden @endif>
                <div class="col-md-4">
                    <input type="text" class="form-control @error('new_company_name') is-invalid @enderror" name="new_company_name" value="{{ old('new_company_name') }}" placeholder="Raison sociale *" aria-label="Raison sociale" maxlength="255" @disabled($companyChoice !== 'new')>
                    @error('new_company_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <input type="tel" class="form-control @error('new_phone') is-invalid @enderror" name="new_phone" value="{{ old('new_phone') }}" placeholder="Téléphone *" aria-label="Téléphone de l'entreprise" maxlength="50" @disabled($companyChoice !== 'new')>
                    @error('new_phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <input type="text" class="form-control" name="new_tax_id" value="{{ old('new_tax_id') }}" placeholder="N° RCCM / NCC" aria-label="N° RCCM / NCC" maxlength="100" @disabled($companyChoice !== 'new')>
                </div>
                <div class="col-md-4">
                    <input type="text" class="form-control" name="new_first_name" value="{{ old('new_first_name') }}" placeholder="Prénom du contact" aria-label="Prénom du contact" maxlength="255" @disabled($companyChoice !== 'new')>
                </div>
                <div class="col-md-4">
                    <input type="text" class="form-control" name="new_last_name" value="{{ old('new_last_name') }}" placeholder="Nom du contact" aria-label="Nom du contact" maxlength="255" @disabled($companyChoice !== 'new')>
                </div>
            </div>

            <h2 class="h6 text-uppercase text-muted fw-bold mb-3 mt-4">Séjour</h2>
            <div class="row g-3">
                <div class="col-12">
                    <label class="form-label d-block">Mode</label>
                    <div class="btn-group w-100 booking-modes" role="group">
                        @foreach (\App\Enums\PricingMode::rated() as $case)
                            <input type="radio" class="btn-check" name="pricing_mode" id="group-mode-{{ $case->value }}" value="{{ $case->value }}" data-group-mode @checked($mode === $case) @disabled(! $offers($case))>
                            <label class="btn mode-btn mode--{{ $case->value }}" for="group-mode-{{ $case->value }}" @unless ($offers($case)) hidden @endunless><i class="fas {{ $case->icon() }}" aria-hidden="true"></i> {{ $case->getLabel() }}</label>
                        @endforeach
                    </div>
                    <div class="form-text">Le même mode pour toutes les chambres du groupe.</div>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label" for="expected_people">Personnes attendues</label>
                    <input type="number" min="1" max="5000" class="form-control @error('expected_people') is-invalid @enderror" id="expected_people" name="expected_people" value="{{ old('expected_people', 1) }}" required>
                    @error('expected_people')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label" for="status">Statut</label>
                    <select class="form-select" id="status" name="status" required>
                        @foreach ([\App\Enums\ReservationStatus::Confirmee, \App\Enums\ReservationStatus::EnAttente] as $status)
                            <option value="{{ $status->value }}" @selected(old('status', 'confirmee') === $status->value)>{{ $status->getLabel() }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            {{-- Lines: type × number of rooms, each with its own arrival (some people come later). --}}
            <h2 class="h6 text-uppercase text-muted fw-bold mb-2 mt-4">Chambres demandées</h2>
            <p class="text-muted small mb-3">Une ligne par type de chambre — ajoutez une autre ligne pour les personnes qui arrivent plus tard. Les chambres sont choisies automatiquement parmi celles qui sont libres.</p>
            <div data-group-lines>
                @foreach ($lines as $i => $line)
                    @include('admin.reservation-groups._line', ['index' => $i, 'line' => $line, 'roomTypes' => $roomTypes])
                @endforeach
            </div>
            <template data-group-line-template>
                @include('admin.reservation-groups._line', ['index' => '__INDEX__', 'line' => ['quantity' => 1, 'duration' => 1], 'roomTypes' => $roomTypes])
            </template>
            @error('lines')<div class="text-danger small mt-2">{{ $message }}</div>@enderror
            <button type="button" class="btn btn-sm btn-outline-primary mt-3" data-add-group-line><i class="far fa-plus"></i> Ajouter une ligne</button>

            {{-- Live check (read only): the rooms that would be given, shortages, total. --}}
            <div class="group-check mt-3" data-group-result aria-live="polite">
                <span class="text-muted">Choisissez le type, le nombre de chambres et l'arrivée pour voir les chambres libres.</span>
            </div>

            <div class="form-check mt-3" data-accept-partial-box @unless (old('accept_partial')) hidden @endunless>
                <input class="form-check-input" type="checkbox" name="accept_partial" value="1" id="accept_partial" @checked(old('accept_partial'))>
                <label class="form-check-label fw-semibold" for="accept_partial">Réserver seulement les chambres disponibles</label>
                <div class="form-text">Il n'y a pas assez de chambres libres pour toute la demande : cochez pour réserver celles qui le sont.</div>
            </div>

            <div class="row g-3 mt-1">
                <div class="col-12">
                    <label class="form-label" for="notes">Notes</label>
                    <textarea class="form-control" id="notes" name="notes" rows="2" maxlength="2000">{{ old('notes') }}</textarea>
                </div>
            </div>

            <div class="assign-pay mt-3">
                <h6 class="text-uppercase text-muted small fw-bold mb-3">Règlement</h6>
                <div class="assign-pay__total" data-group-total>—</div>
                <div class="row g-2 mb-3">
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="discount_percent">Remise (%)</label>
                        <input type="number" min="0" max="100" step="0.01" class="form-control @error('discount_percent') is-invalid @enderror" id="discount_percent" name="discount_percent" value="{{ old('discount_percent') }}" data-group-discount>
                        @error('discount_percent')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="discount_reason">Motif de la remise</label>
                        <input type="text" class="form-control" id="discount_reason" name="discount_reason" value="{{ old('discount_reason') }}" maxlength="255">
                    </div>
                    <div class="col-12 form-text mt-0">Appliquée à chaque chambre du groupe.</div>
                </div>
                @can('payments.create')
                    <div class="assign-pay__label">Acompte <span class="text-muted fw-normal">— facultatif ; réparti sur les factures des chambres, dans l'ordre</span></div>
                    @include('admin.payments._lines', ['due' => null, 'required' => false, 'prefill' => false, 'cashReceivedRequired' => true,
                        'sharedReceived' => true, 'idPrefix' => 'group'])
                @endcan
            </div>

            <div class="mt-4">
                <button type="submit" class="btn btn-primary">Réserver les chambres</button>
                <a href="{{ route('admin.reservations.index') }}" class="btn btn-outline-secondary">Annuler</a>
            </div>
        </form>
    </div>
@endsection
