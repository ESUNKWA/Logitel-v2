<?php

namespace App\Http\Requests\Admin;

use App\Enums\Department;
use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Enums\RoomStatus;
use App\Http\Requests\Admin\Concerns\ValidatesDiscount;
use App\Http\Requests\Admin\Concerns\ValidatesPaymentLines;
use App\Models\Guest;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\Tax;
use App\Rules\RoomIsAvailableForDates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A réservation: a stay booked ahead, in any of the four pricing modes (arrival + duration;
 * the form sends the arrival as arrival_date + arrival_time, rebuilt into check_in; a legacy
 * date-only nuitée check_in starts at 22:00). Arrivals now or in the past are
 * affectations, made from the room board, not réservations. An optional deposit ("acompte")
 * can be taken when booking. The legacy date-based shape (check_in → check_out, as nuitées)
 * is still accepted: the duration is then inferred. The rate is the room type's (not editable),
 * kept as booked when neither the room nor the mode changes; reductions are discounts.
 */
class ReservationRequest extends FormRequest
{
    use ValidatesDiscount;
    use ValidatesPaymentLines;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePaymentLines();

        // The form sends the arrival as a date + a time (two mandatory fields, client request
        // 2026-11-10): check_in is rebuilt from them, whatever the hidden field says.
        if ($this->sendsArrivalFields()) {
            $date = is_string($d = $this->input('arrival_date')) ? trim($d) : '';
            $time = is_string($t = $this->input('arrival_time')) ? trim($t) : '';
            $this->merge(['check_in' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && preg_match('/^\d{2}:\d{2}$/', $time) ? $date.' '.$time : null]);
        }
    }

    /**
     * The form's shape (arrival_date + arrival_time); without them, the legacy check_in.
     */
    private function sendsArrivalFields(): bool
    {
        return $this->has('arrival_date') || $this->has('arrival_time');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $reservation = $this->route('reservation');

        return [
            // The client: an existing one, or a new one entered here — only the phone is
            // required (client request); natural person or company.
            'guest_id' => ['nullable', 'exists:guests,id'],
            'new_client_type' => ['nullable', 'in:'.Guest::TYPE_PERSON.','.Guest::TYPE_COMPANY],
            'new_first_name' => ['nullable', 'string', 'max:255'],
            'new_last_name' => ['nullable', 'string', 'max:255'],
            'new_company_name' => ['nullable', 'string', 'max:255'],
            'new_tax_id' => ['nullable', 'string', 'max:100'],
            'new_phone' => ['required_without:guest_id', 'nullable', 'string', 'max:50'],
            // Editing: the booking's own client corrected in place (only used by editsCurrentClient()).
            'client_phone' => ['sometimes', 'required', 'string', 'max:50'],
            'client_first_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'client_last_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'client_company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'client_tax_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'pricing_mode' => ['nullable', Rule::in(array_column(PricingMode::rated(), 'value'))], // « Tarif négocié »: affectations only (2026-12-05)
            'arrival_date' => $this->sendsArrivalFields() ? ['required', 'date_format:Y-m-d'] : ['exclude'],
            'arrival_time' => $this->sendsArrivalFields() ? ['required', 'date_format:H:i'] : ['exclude'],
            'check_in' => $this->sendsArrivalFields() ? ['nullable', 'date'] : ['required', 'date'],
            'duration' => ['required_without:check_out', 'nullable', 'integer', 'min:1', 'max:365'],
            'check_out' => ['required_without:duration', 'nullable', 'date', 'after:check_in'],
            'adults' => ['required', 'integer', 'min:1'],
            'children' => ['required', 'integer', 'min:0'],
            'status' => ['required', Rule::in([ReservationStatus::EnAttente->value, ReservationStatus::Confirmee->value])],
            // The form's first choice (display aid): when sent, the room must be of that type.
            'room_type_id' => ['nullable', 'integer', 'exists:room_types,id'],
            'room_id' => ['required', 'exists:rooms,id', new RoomIsAvailableForDates($reservation?->id, fn () => $this->bookingsBlock())],
            'notes' => ['nullable', 'string'],
            // Created from an online booking request (« Demandes en ligne »), marked handled on save.
            'booking_request_id' => ['nullable', 'integer', 'exists:booking_requests,id'],
            ...$this->discountRules(),
            // Deposit (acompte) when booking, or a further one when editing (also possible from the invoice).
            ...$this->paymentLineRules(required: false),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->hasAny(['arrival_date', 'arrival_time', 'check_in', 'duration', 'check_out', 'room_id', 'pricing_mode']) || blank($this->input('check_in'))) {
                    return;
                }

                $mode = $this->pricingMode();
                [$start, , $duration] = $this->period();
                $existing = $this->route('reservation');

                // A réservation is for later; booking (or moving) it into the past is refused.
                $startChanged = ! $existing instanceof Reservation
                    || ! $existing->check_in->equalTo($start) || $existing->pricing_mode !== $mode;
                if ($startChanged && $start->lessThanOrEqualTo(now())) {
                    $validator->errors()->add('check_in', 'Une réservation porte sur une arrivée à venir. Pour un client qui arrive maintenant, affectez la chambre depuis le tableau des chambres.');
                }

                $room = Room::with('roomType')->find($this->input('room_id'));
                if ($room && $this->filled('room_type_id') && (int) $this->input('room_type_id') !== (int) $room->room_type_id) {
                    $validator->errors()->add('room_id', "La chambre N°{$room->number} n'est pas du type de chambre choisi : choisissez une chambre de ce type.");

                    return;
                }
                if ($room && $room->status === RoomStatus::HorsService) {
                    $validator->errors()->add('room_id', "La chambre N°{$room->number} est hors service : elle ne peut pas être réservée.");
                }
                if ($room && $mode->rateFor($room->roomType) === null) {
                    $validator->errors()->add('pricing_mode', "Le mode « {$mode->getLabel()} » n'est pas proposé pour ce type de chambre (aucun tarif défini).");

                    return;
                }

                $subtotal = bcmul($this->unitRate(), (string) $duration, 2);
                $this->checkDiscount($validator, $subtotal);
                // + taxes: a booking keeps its own while its formula doesn't change, else those in force.
                $rules = $existing instanceof Reservation && $existing->pricing_mode === $mode
                    ? $existing->tax_rules
                    : Tax::rulesFor(Department::Hebergement, $mode);
                $total = $this->withTaxes($this->totalAfterDiscount($subtotal), $rules, $mode, $duration);

                if ($existing instanceof Reservation) {
                    $paid = $existing->invoice?->amountPaid() ?? '0';
                    if (bccomp($total, $paid, 2) < 0) {
                        $validator->errors()->add('duration', 'Le nouveau montant ('.number_format((float) $total, 0, ',', ' ').' FCFA) serait inférieur à l\'acompte déjà encaissé ('
                            .number_format((float) $paid, 0, ',', ' ').' FCFA).');
                    } elseif ((array) $this->input('payments', []) !== []) {
                        // A further deposit: never above what is left of the new total.
                        $this->checkNotAboveDue($validator, bcsub($total, $paid, 2));
                        $this->checkCashReceivedEntered($validator);
                    }
                } else {
                    // Deposit optional (none, partial or full), never above the total.
                    $this->checkNotAboveDue($validator, $total);
                    $this->checkCashReceivedEntered($validator);
                }
            },
        ];
    }

    /**
     * The rate billed: unchanged for an existing booking keeping its room and mode (its price
     * stays the one agreed when booking), otherwise the room type's current rate for the mode.
     */
    public function unitRate(): string
    {
        $existing = $this->route('reservation');
        $mode = $this->pricingMode();

        if ($existing instanceof Reservation && (int) $existing->room_id === (int) $this->input('room_id') && $existing->pricing_mode === $mode) {
            return (string) $existing->unit_rate;
        }

        return (string) ($mode->rateFor(Room::with('roomType')->find($this->input('room_id'))?->roomType) ?? '0');
    }

    public function pricingMode(): PricingMode
    {
        return PricingMode::tryFrom((string) $this->input('pricing_mode')) ?? PricingMode::Nuitee;
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: int} [start, end, duration]
     */
    /**
     * Two réservations never share a room at the same time, paid or not (client decision A,
     * 2026-11-11): every new booking is checked against the other pending bookings, and so is an
     * existing one moved to another room or period. An edit that keeps its room and period (notes,
     * client, status…) isn't blocked by an overlap that predates the rule.
     */
    public function bookingsBlock(): bool
    {
        $reservation = $this->route('reservation');
        if (! $reservation instanceof Reservation) {
            return true;
        }

        [$start, $end] = $this->period();

        return (int) $this->input('room_id') !== (int) $reservation->room_id
            || ! $start->equalTo($reservation->check_in)
            || ! $end->equalTo($reservation->check_out);
    }

    public function period(): array
    {
        return $this->pricingMode()->resolve(
            Carbon::parse($this->input('check_in')),
            filled($this->input('duration')) ? (int) $this->input('duration') : null,
            filled($this->input('check_out')) ? Carbon::parse($this->input('check_out')) : null,
            $this->stayUntil(),
        );
    }

    /**
     * Séjour ending the next day at a fixed time (« 12:00 »), else null — same rule as the model:
     * a booking keeping its room and formula keeps its own rule, otherwise the room type's current one.
     */
    public function stayUntil(): ?string
    {
        if ($this->pricingMode() !== PricingMode::Sejour) {
            return null;
        }

        $existing = $this->route('reservation');
        if ($existing instanceof Reservation && (int) $existing->room_id === (int) $this->input('room_id') && $existing->pricing_mode === PricingMode::Sejour) {
            return $existing->stay_until;
        }

        return PricingMode::stayUntilFor(Room::query()->with('roomType')->find((int) $this->input('room_id'))?->roomType);
    }

    /**
     * Validated attributes ready for Reservation::create()/update(): mode, normalised arrival
     * and duration (the model derives check_out and the amount). Deposit lines excluded.
     *
     * @return array<string, mixed>
     */
    public function reservationAttributes(): array
    {
        [$start, , $duration] = $this->period();

        $data = collect($this->validated())->except([
            'check_out', 'payments', 'booking_request_id', 'discount_type', 'discount_value', 'discount_reason', 'arrival_date', 'arrival_time',
            'new_client_type', 'new_first_name', 'new_last_name', 'new_company_name', 'new_tax_id', 'new_phone',
            'client_phone', 'client_first_name', 'client_last_name', 'client_company_name', 'client_tax_id',
        ])->all();

        return [...$data, ...$this->discountAttributes(), 'unit_rate' => $this->unitRate(), 'pricing_mode' => $this->pricingMode(), 'check_in' => $start, 'duration' => $duration];
    }

    /**
     * The chosen client, or a new one created from the fields typed here. Call inside the
     * write transaction.
     */
    public function resolveGuestId(): int
    {
        if (filled($this->validated('guest_id'))) {
            return (int) $this->validated('guest_id');
        }

        $company = $this->validated('new_client_type') === Guest::TYPE_COMPANY;

        return Guest::create([
            'type' => $company ? Guest::TYPE_COMPANY : Guest::TYPE_PERSON,
            'first_name' => trim((string) $this->validated('new_first_name')),
            'last_name' => trim((string) $this->validated('new_last_name')),
            'company_name' => $company ? $this->validated('new_company_name') : null,
            'tax_id' => $company ? $this->validated('new_tax_id') : null,
            'phone' => trim((string) $this->validated('new_phone')),
        ])->id;
    }

    /**
     * Editing a booking whose client is kept: the corrected details of that client (company
     * fields only for a company), or null — when no client field was sent, when the booking's
     * client is replaced or switched (a guest_id other than the booking's own is never edited
     * here), or without guests.manage.
     *
     * @return array<string, string|null>|null
     */
    public function currentClientAttributes(): ?array
    {
        $reservation = $this->route('reservation');
        if (! $reservation instanceof Reservation || ! $this->has('client_phone')
            || (int) $this->validated('guest_id') !== (int) $reservation->guest_id
            || $this->user()?->cannot('guests.manage')) {
            return null;
        }

        $attributes = [
            'phone' => trim((string) $this->validated('client_phone')),
            'first_name' => trim((string) $this->validated('client_first_name')),
            'last_name' => trim((string) $this->validated('client_last_name')),
        ];

        if ($reservation->guest?->isCompany()) {
            $attributes['company_name'] = filled($this->validated('client_company_name')) ? trim((string) $this->validated('client_company_name')) : null;
            $attributes['tax_id'] = filled($this->validated('client_tax_id')) ? trim((string) $this->validated('client_tax_id')) : null;
        }

        return $attributes;
    }

    public function messages(): array
    {
        return [
            ...$this->paymentLineMessages(),
            'new_phone.required_without' => 'Saisissez au moins le téléphone du client.',
            'arrival_date.required' => "La date d'arrivée est obligatoire.",
            'arrival_time.required' => "L'heure d'arrivée est obligatoire.",
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            ...$this->paymentLineAttributes(),
            'payments' => 'acompte',
            'duration' => 'durée',
            'unit_rate' => 'tarif',
            'check_in' => 'arrivée',
            'arrival_date' => "date d'arrivée",
            'arrival_time' => "heure d'arrivée",
            'new_phone' => 'téléphone du client',
            'client_phone' => 'téléphone du client',
            'client_first_name' => 'prénom',
            'client_last_name' => 'nom',
            'client_company_name' => 'raison sociale',
            'client_tax_id' => 'n° RCCM / NCC',
            'new_company_name' => 'raison sociale',
            'new_tax_id' => 'n° RCCM / NCC',
            ...$this->discountAttributeNames(),
        ];
    }
}
