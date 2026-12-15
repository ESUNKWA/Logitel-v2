<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ValidatesPaymentLines;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\SpecialRate;
use App\Support\Taxes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * Extending a stay in progress at the guest's request, whenever it is asked (client request,
 * 2026-10-25): `extra` more units of the stay's own formula (the mode never changes), and an
 * optional encaissement of the supplement — it may also stay due and be paid later.
 * The new departure and total are derived by the model, as for any duration change.
 */
class AffectationExtensionRequest extends FormRequest
{
    use ValidatesPaymentLines;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePaymentLines();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // « Tarif négocié » (2026-12-05): a new agreed departure and the agreed supplement.
        if ($this->isNegotiated()) {
            return [
                'new_check_out' => ['required', 'date'],
                'supplement' => ['required', 'numeric', 'min:0', 'max:100000000'],
                ...$this->paymentLineRules(required: false),
            ];
        }

        return [
            'extra' => ['required', 'integer', 'min:1', 'max:365'],
            ...$this->paymentLineRules(required: false),
        ];
    }

    public function isNegotiated(): bool
    {
        $stay = $this->route('affectation');

        return $stay instanceof Reservation && $stay->pricing_mode?->isNegotiated() === true;
    }

    /** The new agreed departure (minutes precision). */
    public function newCheckOut(): Carbon
    {
        return Carbon::parse((string) $this->input('new_check_out'))->second(0);
    }

    /** The agreed price once extended: the current one + the supplement. */
    public function newNegotiatedPrice(): string
    {
        return bcadd((string) $this->route('affectation')->unit_rate, (string) $this->input('supplement'), 2);
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $stay = $this->route('affectation');

                if ($stay instanceof Reservation && $this->isNegotiated()) {
                    $this->checkNegotiatedExtension($validator, $stay);

                    return;
                }

                if (! $stay instanceof Reservation || $validator->errors()->has('extra')) {
                    return;
                }

                $duration = $this->newDuration();
                if ($duration > 365) {
                    $validator->errors()->add('extra', 'La durée totale ne peut pas dépasser 365 '.$stay->pricing_mode->unitPlural().'.');

                    return;
                }

                [, $end] = $stay->pricing_mode->resolve($stay->check_in, $duration, null, $stay->stay_until);
                $error = Room::find($stay->room_id)?->availabilityError($stay->check_in, $end, $stay->id);
                if ($error) {
                    $validator->errors()->add('extra', 'Impossible de prolonger jusqu\'au '.$end->format('d/m/Y à H\hi').' : '.lcfirst($error));

                    return;
                }

                // Same total as the model will compute: forfait of the new duration on the entry
                // day (affectations only), else rate × duration, minus the stay's discount.
                $total = $this->newTotal($stay, $duration);
                $paid = $stay->invoice?->amountPaid() ?? '0';
                if (bccomp($total, $paid, 2) < 0) {
                    $validator->errors()->add('extra', 'Le nouveau montant ('.number_format((float) $total, 0, ',', ' ').' FCFA) serait inférieur à ce qui a déjà été encaissé ('
                        .number_format((float) $paid, 0, ',', ' ').' FCFA).');

                    return;
                }

                if ((array) $this->input('payments', []) !== []) {
                    $this->checkNotAboveDue($validator, bcsub($total, $paid, 2));
                    $this->checkCashReceivedEntered($validator);
                }
            },
        ];
    }

    /** Read from the input (already checked as an integer): also used inside after(). */
    private function checkNegotiatedExtension(Validator $validator, Reservation $stay): void
    {
        if ($validator->errors()->hasAny(['new_check_out', 'supplement'])) {
            return;
        }

        $end = $this->newCheckOut();
        if ($end->lte($stay->check_out)) {
            $validator->errors()->add('new_check_out', 'La nouvelle sortie doit être après la sortie actuelle ('.$stay->check_out->format('d/m/Y à H\hi').').');

            return;
        }
        if ($end->gt($stay->check_in->copy()->addDays(365))) {
            $validator->errors()->add('new_check_out', 'Un séjour ne peut pas dépasser 365 jours.');

            return;
        }
        $error = Room::find($stay->room_id)?->availabilityError($stay->check_in, $end, $stay->id);
        if ($error) {
            $validator->errors()->add('new_check_out', 'Impossible de prolonger jusqu\'au '.$end->format('d/m/Y à H\hi').' : '.lcfirst($error));

            return;
        }

        $subtotal = $this->newNegotiatedPrice();
        $net = bcsub($subtotal, Reservation::discountFor($subtotal, $stay->discount_type, (string) ($stay->discount_value ?? '0')), 2);
        // + the stay's own taxes (its snapshot), as the model will compute them.
        $total = bcadd($net, Taxes::amount($stay->tax_rules, $net, 1, $stay->taxPeople()), 2);
        $paid = $stay->invoice?->amountPaid() ?? '0';
        if ((array) $this->input('payments', []) !== []) {
            $this->checkNotAboveDue($validator, bcsub($total, $paid, 2));
            $this->checkCashReceivedEntered($validator);
        }
    }

    public function newDuration(): int
    {
        return (int) $this->route('affectation')->duration + (int) $this->input('extra');
    }

    private function newTotal(Reservation $stay, int $duration): string
    {
        $special = $stay->origin === Reservation::ORIGIN_AFFECTATION
            ? SpecialRate::best($stay->room?->room_type_id, $stay->pricing_mode, $duration, $stay->check_in, (string) $stay->unit_rate)
            : null;
        $subtotal = $special ? bcadd((string) $special->price, '0', 2) : bcmul((string) $stay->unit_rate, (string) $duration, 2);

        $net = bcsub($subtotal, Reservation::discountFor($subtotal, $stay->discount_type, (string) ($stay->discount_value ?? '0')), 2);

        // + the stay's own taxes (its snapshot), as the model will compute them.
        return bcadd($net, Taxes::amount($stay->tax_rules, $net, $duration, $stay->taxPeople()), 2);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->paymentLineMessages();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['extra' => 'prolongation', 'new_check_out' => 'nouvelle sortie', 'supplement' => 'supplément', ...$this->paymentLineAttributes()];
    }
}
