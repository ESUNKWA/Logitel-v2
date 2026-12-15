@csrf
@if ($bookingRequest ?? null)
    <input type="hidden" name="booking_request_id" value="{{ $bookingRequest->id }}">
@endif

{{-- A réservation in any of the four modes (public/js/admin.js, [data-booking-form]). The arrival
     is typed as a date + a time (client request, 2026-11-10: two separate, mandatory fields, empty
     on a new booking); admin.js keeps the hidden check_in (= date + time) for the room list and
     the preview, and ReservationRequest rebuilds it from the two fields. --}}
@php
    $mode = \App\Enums\PricingMode::tryFrom((string) old('pricing_mode', $reservation->pricing_mode?->value)) ?? \App\Enums\PricingMode::Nuitee;
    $isNight = $mode === \App\Enums\PricingMode::Nuitee;
    $arrivalDate = (string) old('arrival_date', $reservation->check_in?->toDateString() ?? '');
    $arrivalTime = (string) old('arrival_time', $reservation->check_in?->format('H:i') ?? '');
    $checkIn = $arrivalDate !== '' && $arrivalTime !== '' ? $arrivalDate.'T'.$arrivalTime : '';
@endphp

<div
    class="row g-3"
    data-booking-form
    data-night-from="{{ config('hotel.night.from') }}"
    data-night-until="{{ config('hotel.night.until') }}"
    data-day-hours="{{ config('hotel.day_hours') }}"
    data-stay-hours="{{ config('hotel.stay_min_hours') }}"
    {{-- Taxes for the preview: those in force, or — editing a booking that keeps its formula — its own. --}}
    data-tax-rules="{{ json_encode(\App\Models\Tax::previewRules()) }}"
    @if ($reservation->exists && $reservation->pricing_mode)
        data-tax-kept="{{ json_encode($reservation->tax_rules ?? []) }}"
        data-tax-kept-mode="{{ $reservation->pricing_mode->value }}"
    @endif
>
    {{-- Client: no search of existing clients any more (client request, 2026-11-10) — a new client
         is entered here (only the phone is required), natural person or company. A booking that
         already has one (editing, or an online request matched by phone) keeps it unless « Remplacer
         par un nouveau client » is ticked (admin.js then stops sending guest_id). --}}
    @php
        $currentGuest = filled(old('guest_id')) ? \App\Models\Guest::find(old('guest_id')) : $reservation->guest;
        $replacing = $currentGuest && old('replace_client');
        $newType = old('new_client_type', \App\Models\Guest::TYPE_PERSON);
        // Editing a booking: its own client's details are corrected right here (needs guests.manage).
        $editClient = $reservation->exists && $currentGuest && (int) $currentGuest->id === (int) $reservation->guest_id
            && auth()->user()->can('guests.manage');
    @endphp
    <div class="col-12">
        <div class="booking-client" data-client-form>
            <label class="form-label d-block">Client</label>
            @if ($currentGuest)
                <div class="booking-current-client mb-2" data-current-client>
                    <div><i class="far fa-user me-1"></i> <strong>{{ $currentGuest->fullName() }}</strong>@if ($currentGuest->phone) — {{ \App\Support\PhoneFormat::display($currentGuest->phone) }}@endif</div>
                    @if ($editClient)
                        {{-- The booking's client, editable (disabled by admin.js while « Remplacer » is ticked). --}}
                        <div class="row g-2 mt-1" data-current-client-fields @if ($replacing) hidden @endif>
                            <div class="col-md-4">
                                <input type="tel" class="form-control @error('client_phone') is-invalid @enderror" name="client_phone" value="{{ old('client_phone', $currentGuest->phone) }}" placeholder="Téléphone *" aria-label="Téléphone du client" data-current-client-field required @disabled($replacing)>
                                @error('client_phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            @if ($currentGuest->isCompany())
                                <div class="col-md-4">
                                    <input type="text" class="form-control @error('client_company_name') is-invalid @enderror" name="client_company_name" value="{{ old('client_company_name', $currentGuest->company_name) }}" placeholder="Raison sociale" aria-label="Raison sociale du client" data-current-client-field @disabled($replacing)>
                                    @error('client_company_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-md-4">
                                    <input type="text" class="form-control @error('client_tax_id') is-invalid @enderror" name="client_tax_id" value="{{ old('client_tax_id', $currentGuest->tax_id) }}" placeholder="N° RCCM / NCC" aria-label="N° RCCM / NCC du client" data-current-client-field @disabled($replacing)>
                                    @error('client_tax_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                            @endif
                            <div class="col-md-4">
                                <input type="text" class="form-control @error('client_first_name') is-invalid @enderror" name="client_first_name" value="{{ old('client_first_name', $currentGuest->first_name) }}" placeholder="Prénom" aria-label="Prénom du client" data-current-client-field @disabled($replacing)>
                                @error('client_first_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-4">
                                <input type="text" class="form-control @error('client_last_name') is-invalid @enderror" name="client_last_name" value="{{ old('client_last_name', $currentGuest->last_name) }}" placeholder="Nom" aria-label="Nom du client" data-current-client-field @disabled($replacing)>
                                @error('client_last_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            @if ($currentGuest->isCompany())
                                <div class="col-12 form-text mt-0">Prénom et nom de la personne à contacter.</div>
                            @endif
                        </div>
                    @endif
                    <input type="hidden" name="guest_id" value="{{ $currentGuest->id }}" data-current-client-id @disabled($replacing)>
                    <div class="form-check mt-1">
                        <input class="form-check-input" type="checkbox" name="replace_client" value="1" id="replace-client" data-replace-client @checked($replacing)>
                        <label class="form-check-label" for="replace-client">Remplacer par un nouveau client</label>
                    </div>
                </div>
            @endif

            <div data-new-client @if ($currentGuest && ! $replacing) hidden @endif>
                <p class="text-muted small mb-2">Nouveau client <span class="fw-semibold">(seul le téléphone est obligatoire)</span> :</p>
                <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Type de client">
                    <input type="radio" class="btn-check" name="new_client_type" id="new-type-physique" value="physique" data-client-type @checked($newType !== 'morale')>
                    <label class="btn btn-outline-primary" for="new-type-physique"><i class="far fa-user me-1"></i> Particulier</label>
                    <input type="radio" class="btn-check" name="new_client_type" id="new-type-morale" value="morale" data-client-type @checked($newType === 'morale')>
                    <label class="btn btn-outline-primary" for="new-type-morale"><i class="far fa-building me-1"></i> Entreprise</label>
                </div>
                <div class="row g-2">
                    <div class="col-md-4">
                        <input type="tel" class="form-control @error('new_phone') is-invalid @enderror" name="new_phone" value="{{ old('new_phone', $prefillClient['phone'] ?? '') }}" placeholder="Téléphone *" aria-label="Téléphone du nouveau client" data-new-client-phone @if (! $currentGuest || $replacing) required @endif>
                        @error('new_phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4" data-client-only="morale">
                        <input type="text" class="form-control" name="new_company_name" value="{{ old('new_company_name') }}" placeholder="Raison sociale" aria-label="Raison sociale">
                    </div>
                    <div class="col-md-4" data-client-only="morale">
                        <input type="text" class="form-control" name="new_tax_id" value="{{ old('new_tax_id') }}" placeholder="N° RCCM / NCC" aria-label="N° RCCM / NCC">
                    </div>
                    <div class="col-md-4">
                        <input type="text" class="form-control" name="new_first_name" value="{{ old('new_first_name', $prefillClient['first_name'] ?? '') }}" placeholder="Prénom" aria-label="Prénom">
                    </div>
                    <div class="col-md-4">
                        <input type="text" class="form-control" name="new_last_name" value="{{ old('new_last_name', $prefillClient['last_name'] ?? '') }}" placeholder="Nom" aria-label="Nom">
                    </div>
                </div>
                <div class="form-text" data-client-only="morale">Pour une entreprise, prénom et nom sont ceux de la personne à contacter.</div>
            </div>
        </div>
    </div>
    {{-- The room is chosen directly, its rates shown in the list, and the room type follows from
         it (client request, 2026-12-10 — before, the type came first). The mode comes first: the
         list only holds rooms whose type offers it (RoomController::available). --}}
    @php
        $roomTypes = $roomTypes ?? collect();
        $selectedTypeId = (string) ($reservation->room?->room_type_id ?? ($bookingRequest ?? null)?->room_type_id ?? '');
        $selectedType = $roomTypes->first(fn ($type) => (string) $type->id === $selectedTypeId);
        // Modes no room type offers stay hidden; the others are all shown (the room list follows the mode).
        $offers = fn ($case) => $roomTypes->contains(fn ($type) => $case->rateFor($type) !== null);
        $perkMenus = \App\Models\Perk::menusFor($roomTypes); // « Inclus : … » under the modes
    @endphp
    <div class="col-12">
        <label class="form-label d-block">Mode</label>
        <div class="btn-group w-100 booking-modes" role="group">
            @foreach (\App\Enums\PricingMode::rated() as $case)
                <input type="radio" class="btn-check" name="pricing_mode" id="booking-mode-{{ $case->value }}" value="{{ $case->value }}" data-booking-mode data-availability-trigger @checked($mode === $case)@disabled(! $offers($case))>
                <label class="btn mode-btn mode--{{ $case->value }}" for="booking-mode-{{ $case->value }}"@unless ($offers($case)) hidden @endunless><i class="fas {{ $case->icon() }}" aria-hidden="true"></i> {{ $case->getLabel($selectedType ? \App\Enums\PricingMode::stayUntilFor($selectedType) : null) }}</label>
            @endforeach
        </div>
        <div class="form-text">La liste des chambres ne montre que celles qui proposent le mode choisi.</div>
        <div class="perks-hint mt-2" data-perks-hint hidden></div>
    </div>

    {{-- Room and type on the same row from tablets up, stacked on phones (client request, 2026-11-28). --}}
    <div class="col-12 col-sm-6">
        <label class="form-label" for="room_id">Chambre</label>
        <select
            class="form-select"
            id="room_id"
            name="room_id"
            data-room-select
            data-availability-url="{{ route('admin.rooms.available') }}"
            data-exclude-reservation-id="{{ $reservation->id }}"
            data-refresh-on-load
            @if ($bookingRequest ?? null) data-preferred-type="{{ $bookingRequest->room_type_id }}" @endif
            @if (! ($currentRoomOption ?? null) && is_scalar(old('room_id', $prefillRoomId ?? null))) data-old-room="{{ old('room_id', $prefillRoomId ?? null) }}" @endif
            required
        >
            @if ($currentRoomOption ?? null)
                <option value="{{ $currentRoomOption['id'] }}" data-rate="{{ $currentRoomOption['rate'] }}" data-room-type-id="{{ $currentRoomOption['room_type_id'] }}" data-hint="{{ $currentRoomOption['rates'] }}" selected>{{ $currentRoomOption['label'] }}</option>
            @else
                <option value="">Choisissez une chambre</option>
            @endif
        </select>
        <div class="form-text" data-room-hint hidden></div>
    </div>
    <div class="col-12 col-sm-6">
        <label class="form-label" for="booking_room_type_name">Type de chambre</label>
        <input type="text" class="form-control rate-locked" id="booking_room_type_name" value="{{ $selectedType?->name }}" placeholder="Renseigné avec la chambre" data-booking-type-name readonly tabindex="-1">
        {{-- Not posted (no name): the server takes the type from the room. Holds each type's modes,
             séjour rule and perks for admin.js, which selects the chosen room's type here. --}}
        <select data-booking-type data-no-search hidden aria-hidden="true" tabindex="-1">
            <option value=""></option>
            @foreach ($roomTypes as $type)
                <option value="{{ $type->id }}" @selected((string) $type->id === $selectedTypeId)@foreach (\App\Enums\PricingMode::rated() as $case) data-{{ $case->value }}="{{ $case->rateFor($type) !== null ? '1' : '' }}"@endforeach data-perks="{{ json_encode((object) ($perkMenus[$type->id] ?? [])) }}" data-stay-until="{{ $reservation->exists && $reservation->pricing_mode === \App\Enums\PricingMode::Sejour && $reservation->room?->room_type_id === $type->id ? $reservation->stay_until : \App\Enums\PricingMode::stayUntilFor($type) }}">{{ $type->name }}</option>
            @endforeach
        </select>
    </div>

    <div class="col-6 col-md-3">
        <label class="form-label" for="arrival_date">Date d'arrivée</label>
        <input type="date" class="form-control @error('arrival_date') is-invalid @enderror" id="arrival_date" name="arrival_date" value="{{ $arrivalDate }}" data-arrival-date data-availability-trigger required>
        @error('arrival_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label" for="arrival_time">Heure d'arrivée</label>
        <input type="time" class="form-control @error('arrival_time') is-invalid @enderror" id="arrival_time" name="arrival_time" value="{{ $arrivalTime }}" data-arrival-time data-availability-trigger required>
        @error('arrival_time')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text" data-night-hint @unless ($isNight) hidden @endunless>Nuitée : de {{ str_replace(':', 'h', config('hotel.night.from')) }} à {{ str_replace(':', 'h', config('hotel.night.until')) }} le lendemain.</div>
        <input type="hidden" name="check_in" value="{{ $checkIn }}" data-check-in-input>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="duration" data-booking-duration-label>Nombre de {{ $mode->unitPlural() }}</label>
        <input type="number" min="1" max="365" class="form-control" id="duration" name="duration" value="{{ old('duration', $reservation->duration ?? 1) }}" data-booking-duration data-availability-trigger required>
    </div>

    {{-- Statut sits with the rate and occupants, so type and room share their own row. --}}
    <div class="col-md-3">
        <label class="form-label" for="status">Statut</label>
        <select class="form-select" id="status" name="status" required>
            @foreach ($statuses as $status)
                <option value="{{ $status->value }}" @selected(old('status', $reservation->status?->value ?? 'confirmee') === $status->value)>{{ $status->getLabel() }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="unit_rate">Tarif <span data-booking-rate-unit>{{ $mode->rateUnit() }}</span> (FCFA)</label>
        <input type="text" class="form-control rate-locked" id="unit_rate" value="{{ $reservation->unit_rate !== null ? number_format((float) $reservation->unit_rate, 0, ',', ' ') : '' }}" data-money data-rate-target data-booking-rate readonly tabindex="-1">
        <div class="form-text">Tarif du type de chambre (non modifiable).</div>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="adults">Adultes</label>
        <input type="number" min="1" class="form-control" id="adults" name="adults" value="{{ old('adults', $reservation->adults ?? 2) }}" required>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="children">Enfants</label>
        <input type="number" min="0" class="form-control" id="children" name="children" value="{{ old('children', $reservation->children ?? 0) }}" required>
    </div>

    <div class="col-12">
        <label class="form-label" for="notes">Notes</label>
        <textarea class="form-control" id="notes" name="notes" rows="2">{{ old('notes', $reservation->notes) }}</textarea>
    </div>

    {{-- « Règlement », in the order it's typed: discount, total, then the optional deposit. --}}
    <div class="col-12">
        <div class="assign-pay">
            <h6 class="text-uppercase text-muted small fw-bold mb-3">Règlement</h6>
            <div class="assign-pay__total" data-booking-preview>—</div>
            @php
                $discountFields = view('admin.partials._discount-fields', ['file' => $reservation->exists ? $reservation : null, 'idPrefix' => 'booking'])->render();
                $withDeposit = auth()->user()->can('payments.create');
                // Editing: a further deposit, on top of what was already cashed — never pre-filled,
                // so changing a date or a note never cashes anything by mistake.
                $alreadyPaid = $reservation->exists ? (float) ($reservation->invoice?->amountPaid() ?? 0) : 0;
            @endphp
            @if ($withDeposit)
                {{-- Deposit lines, then — right under « Ajouter un mode » — the discount and the cash received. --}}
                @if ($reservation->exists)
                    <div class="assign-pay__label" data-deposit-paid="{{ $alreadyPaid }}">Acompte supplémentaire
                        <span class="text-muted fw-normal">— facultatif ; déjà encaissé : {{ number_format($alreadyPaid, 0, ',', ' ') }} FCFA</span></div>
                @else
                    <div class="assign-pay__label">Acompte <span class="text-muted fw-normal">— facultatif : tout, une partie ou rien pour l'instant</span></div>
                @endif
                @include('admin.payments._lines', ['due' => null, 'required' => false, 'prefill' => ! $reservation->exists, 'cashReceivedRequired' => true,
                    'sharedReceived' => true, 'idPrefix' => 'booking', 'afterActions' => $discountFields])
            @else
                {!! $discountFields !!}
            @endif
        </div>
    </div>
</div>

<div class="mt-4">
    <button type="submit" class="btn btn-primary">Enregistrer</button>
    <a href="{{ route('admin.reservations.index') }}" class="btn btn-outline-secondary">Annuler</a>
</div>
