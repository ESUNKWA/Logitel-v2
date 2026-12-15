<?php

namespace App\Http\Requests\Admin;

use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Http\Requests\Admin\Concerns\ValidatesPaymentLines;
use App\Models\Guest;
use App\Models\RoomType;
use App\Support\GroupBooking;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A group booking (client request, 2026-12-14): a company (existing client « personne morale »,
 * or a new one typed here), the number of people expected, one formula, and lines « room type ×
 * quantity » each with its own arrival and duration (some staff come later). The rooms and the
 * prices are never taken from input: App\Support\GroupBooking picks free rooms of each type and
 * prices them from the type's rate. An optional percentage discount and an optional deposit.
 *
 * Also used, without the client/payment part, by the live availability check (shapeRules()).
 */
class GroupReservationRequest extends FormRequest
{
    use ValidatesPaymentLines;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePaymentLines();
        $this->merge(['lines' => self::cleanLines($this->input('lines'))]);
    }

    /**
     * Lines left completely empty in the form are dropped; the others are re-indexed.
     */
    public static function cleanLines(mixed $lines): mixed
    {
        if (! is_array($lines)) {
            return $lines;
        }

        return array_values(array_filter($lines, fn ($line) => ! is_array($line)
            || collect(['room_type_id', 'quantity', 'arrival_date', 'arrival_time'])->contains(fn ($key) => filled($line[$key] ?? null))));
    }

    /**
     * Rules of the formula and the lines (shared with the live availability check).
     *
     * @return array<string, mixed>
     */
    public static function shapeRules(): array
    {
        return [
            'pricing_mode' => ['required', Rule::in(array_column(PricingMode::rated(), 'value'))],
            'expected_people' => ['required', 'integer', 'min:1', 'max:5000'],
            'lines' => ['required', 'array', 'min:1', 'max:'.GroupBooking::MAX_LINES],
            'lines.*' => ['array:room_type_id,quantity,arrival_date,arrival_time,duration'],
            'lines.*.room_type_id' => ['required', 'integer', Rule::exists('room_types', 'id')->where('is_active', true)],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:'.GroupBooking::MAX_PER_LINE],
            'lines.*.arrival_date' => ['required', 'date_format:Y-m-d'],
            'lines.*.arrival_time' => ['required', 'date_format:H:i'],
            'lines.*.duration' => ['required', 'integer', 'min:1', 'max:365'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...self::shapeRules(),
            // The company: an existing client « personne morale », or a new one (name + phone).
            'guest_id' => ['nullable', 'integer', Rule::exists('guests', 'id')->where('type', Guest::TYPE_COMPANY)],
            'new_company_name' => ['required_without:guest_id', 'nullable', 'string', 'max:255'],
            'new_phone' => ['required_without:guest_id', 'nullable', 'string', 'max:50'],
            'new_tax_id' => ['nullable', 'string', 'max:100'],
            'new_first_name' => ['nullable', 'string', 'max:255'],
            'new_last_name' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in([ReservationStatus::EnAttente->value, ReservationStatus::Confirmee->value])],
            'accept_partial' => ['nullable', 'boolean'],
            'discount_reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            ...$this->paymentLineRules(required: false),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if (self::shapeFailed($validator)) {
                    return;
                }

                if (! self::checkLines($validator, $this->pricingMode(), (array) $this->input('lines'))) {
                    return;
                }

                $plan = GroupBooking::plan($this->pricingMode(), $this->lines());
                $shortages = GroupBooking::shortages($plan);

                if (GroupBooking::roomCount($plan) === 0) {
                    $validator->errors()->add('lines', 'Aucune chambre libre pour cette demande. '.implode(' ', $shortages));

                    return;
                }
                if ($shortages !== [] && ! $this->boolean('accept_partial')) {
                    $validator->errors()->add('lines', 'Il n\'y a pas assez de chambres libres : '.implode(' ', $shortages)
                        .' Cochez « Réserver seulement les chambres disponibles » pour continuer.');

                    return;
                }

                // Deposit: optional, never above what would be booked (re-checked when booking).
                $this->checkNotAboveDue($validator, GroupBooking::total($plan, $this->discountPercent(), $this->pricingMode(), (int) $this->input('expected_people')));
                $this->checkCashReceivedEntered($validator);
            },
        ];
    }

    /**
     * True when the formula, the people or a line failed its basic rules (nothing more to check).
     */
    public static function shapeFailed(Validator $validator): bool
    {
        return collect($validator->errors()->keys())->contains(fn (string $key) => in_array($key, ['pricing_mode', 'lines', 'expected_people', 'discount_percent'], true)
            || str_starts_with($key, 'lines.'));
    }

    /**
     * Each line's type must offer the formula, its arrival must be ahead, and the group must stay
     * within GroupBooking::MAX_ROOMS. Adds the errors; false when there are some.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function checkLines(Validator $validator, PricingMode $mode, array $lines): bool
    {
        $types = RoomType::query()->whereKey(array_map(fn ($l) => (int) ($l['room_type_id'] ?? 0), $lines))->get()->keyBy('id');
        $ok = true;

        foreach ($lines as $i => $line) {
            $type = $types->get((int) $line['room_type_id']);
            if ($type && $mode->rateFor($type) === null) {
                $validator->errors()->add("lines.{$i}.room_type_id", "Le type « {$type->name} » ne propose pas le mode « {$mode->getLabel()} » (aucun tarif défini).");
                $ok = false;
            }
            $arrival = Carbon::createFromFormat('Y-m-d H:i', $line['arrival_date'].' '.$line['arrival_time']);
            if ($mode->start($arrival)->lessThanOrEqualTo(now())) {
                $validator->errors()->add("lines.{$i}.arrival_date", 'Une réservation porte sur une arrivée à venir : choisissez une date et une heure d\'arrivée futures.');
                $ok = false;
            }
        }

        if (array_sum(array_map(fn ($l) => (int) $l['quantity'], $lines)) > GroupBooking::MAX_ROOMS) {
            $validator->errors()->add('lines', 'Une réservation de groupe compte au plus '.GroupBooking::MAX_ROOMS.' chambres.');
            $ok = false;
        }

        return $ok;
    }

    public function pricingMode(): PricingMode
    {
        return PricingMode::from((string) $this->input('pricing_mode'));
    }

    public function discountPercent(): ?string
    {
        $value = $this->input('discount_percent');

        return is_numeric($value) && (float) $value > 0 ? (string) $value : null;
    }

    /**
     * The validated lines, ready for GroupBooking.
     *
     * @return list<array{room_type_id: int, quantity: int, arrival: Carbon, duration: int}>
     */
    public function lines(): array
    {
        return self::toBookingLines((array) $this->input('lines'));
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array{room_type_id: int, quantity: int, arrival: Carbon, duration: int}>
     */
    public static function toBookingLines(array $lines): array
    {
        return array_values(array_map(fn (array $line) => [
            'room_type_id' => (int) $line['room_type_id'],
            'quantity' => (int) $line['quantity'],
            'arrival' => Carbon::createFromFormat('Y-m-d H:i', $line['arrival_date'].' '.$line['arrival_time'])->second(0),
            'duration' => (int) $line['duration'],
        ], $lines));
    }

    /**
     * The company chosen, or a new one created from the fields typed here (a client « personne
     * morale »). Call inside the write transaction.
     */
    public function resolveCompanyId(): int
    {
        if (filled($this->validated('guest_id'))) {
            return (int) $this->validated('guest_id');
        }

        return Guest::create([
            'type' => Guest::TYPE_COMPANY,
            'company_name' => trim((string) $this->validated('new_company_name')),
            'tax_id' => filled($this->validated('new_tax_id')) ? trim((string) $this->validated('new_tax_id')) : null,
            'first_name' => trim((string) $this->validated('new_first_name')),
            'last_name' => trim((string) $this->validated('new_last_name')),
            'phone' => trim((string) $this->validated('new_phone')),
        ])->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function bookingData(int $guestId): array
    {
        return [
            'guest_id' => $guestId,
            'expected_people' => (int) $this->validated('expected_people'),
            'status' => (string) $this->validated('status'),
            'notes' => filled($this->validated('notes')) ? trim((string) $this->validated('notes')) : null,
            'discount_percent' => $this->discountPercent(),
            'discount_reason' => filled($this->validated('discount_reason')) ? trim((string) $this->validated('discount_reason')) : null,
            'accept_partial' => $this->boolean('accept_partial'),
        ];
    }

    public function messages(): array
    {
        return [
            ...$this->paymentLineMessages(),
            'guest_id.exists' => 'Choisissez une entreprise parmi les clients « personne morale ».',
            'new_company_name.required_without' => 'Choisissez une entreprise ou saisissez la raison sociale de la nouvelle entreprise.',
            'new_phone.required_without' => 'Saisissez le téléphone de la nouvelle entreprise.',
            'lines.required' => 'Ajoutez au moins une ligne « type de chambre × nombre de chambres ».',
            'lines.*.room_type_id.exists' => 'Ce type de chambre n\'existe pas ou n\'est plus actif.',
            'lines.*.array' => 'Ligne de chambres invalide.',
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
            'pricing_mode' => 'mode',
            'expected_people' => 'nombre de personnes',
            'lines' => 'chambres demandées',
            'lines.*.room_type_id' => 'type de chambre',
            'lines.*.quantity' => 'nombre de chambres',
            'lines.*.arrival_date' => 'date d\'arrivée',
            'lines.*.arrival_time' => 'heure d\'arrivée',
            'lines.*.duration' => 'durée',
            'discount_percent' => 'remise (%)',
            'discount_reason' => 'motif de la remise',
            'new_company_name' => 'raison sociale',
            'new_phone' => 'téléphone de l\'entreprise',
            'new_tax_id' => 'n° RCCM / NCC',
            'notes' => 'notes',
        ];
    }
}
