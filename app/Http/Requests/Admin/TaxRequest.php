<?php

namespace App\Http\Requests\Admin;

use App\Enums\Department;
use App\Enums\PricingMode;
use App\Models\Tax;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A tax or fee (Configuration → Taxes et frais): accommodation (step 1) and the sales services —
 * restaurant, bar, beach & pool, meetings & events (step 2) — the hotel offers. Bases counting
 * units / people are accommodation-only: a tax also on a sales service is a percentage or per invoice.
 */
class TaxRequest extends FormRequest
{
    /**
     * Services a tax may target: accommodation and the sales services offered (plus those a tax
     * being edited already has, so unticking a service in Hôtel never blocks saving it).
     *
     * @return list<string>
     */
    public function services(): array
    {
        $tax = $this->route('tax');
        $kept = $tax instanceof Tax ? (array) $tax->departments : [];

        return array_values(array_unique([
            Department::Hebergement->value,
            ...array_map(fn (Department $d) => $d->value, Department::offeredSalesServices()),
            ...array_filter($kept, fn ($v) => Department::tryFrom((string) $v) !== null),
        ]));
    }

    public function authorize(): bool
    {
        return true; // route: can:taxes.manage
    }

    protected function prepareForValidation(): void
    {
        // « 1 000 », « 18,5 » → plain numbers.
        $value = $this->input('value');
        if (is_string($value)) {
            $this->merge(['value' => str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], trim($value))]);
        }
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim(preg_replace('/\s+/u', ' ', $this->input('name')))]);
        }
    }

    public function rules(): array
    {
        $tax = $this->route('tax');

        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('taxes', 'name')->ignore($tax instanceof Tax ? $tax->id : null)],
            'description' => ['nullable', 'string', 'max:500'],
            'calculation' => ['required', 'string', Rule::in(array_keys(Tax::CALCULATIONS))],
            'value' => ['required', 'numeric', 'gt:0', 'max:100000000', 'decimal:0,2'],
            'base' => ['nullable', 'string', Rule::in(array_keys(Tax::BASES))],
            'departments' => ['required', 'array', 'min:1'],
            'departments.*' => ['string', Rule::in($this->services())],
            'modes' => ['nullable', 'array'],
            'modes.*' => ['string', Rule::in(array_map(fn (PricingMode $m) => $m->value, PricingMode::cases()))],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($this->input('calculation') === Tax::PERCENT && is_numeric($this->input('value')) && (float) $this->input('value') > 100) {
                    $validator->errors()->add('value', 'Un pourcentage ne peut pas dépasser 100 %.');
                }
                $departments = array_filter((array) $this->input('departments', []), 'is_string');
                if ($this->input('calculation') === Tax::FIXED && in_array($this->input('base'), Tax::UNIT_BASES, true)
                    && array_diff($departments, [Department::Hebergement->value]) !== []) {
                    $validator->errors()->add('base', 'Un montant « par unité » ou « par personne et par unité » ne concerne que l\'hébergement : pour les ventes et les salles, choisissez « par facture » ou un pourcentage.');
                }
                if ($this->input('calculation') === Tax::FIXED && blank($this->input('base'))) {
                    $validator->errors()->add('base', 'Choisissez sur quoi porte le montant fixe (par facture, par unité ou par personne et par unité).');
                }
            },
        ];
    }

    /** What is stored (never more than these fields). */
    public function taxAttributes(): array
    {
        $fixed = $this->validated('calculation') === Tax::FIXED;
        $modes = array_values(array_unique((array) $this->validated('modes', [])));
        $all = array_map(fn (PricingMode $m) => $m->value, PricingMode::cases());

        return [
            'name' => $this->validated('name'),
            'description' => filled($this->validated('description')) ? trim((string) $this->validated('description')) : null,
            'calculation' => $this->validated('calculation'),
            'value' => $this->validated('value'),
            'base' => $fixed ? $this->validated('base') : null,
            'departments' => array_values(array_unique((array) $this->validated('departments'))),
            // None or every formula ticked = every formula (incl. later ones).
            'modes' => $modes === [] || array_diff($all, $modes) === [] ? null : $modes,
            'position' => (int) ($this->validated('position') ?? 0),
            'is_active' => $this->boolean('is_active'),
        ];
    }

    public function messages(): array
    {
        return [
            'name.unique' => 'Une taxe porte déjà ce libellé.',
            'value.gt' => 'La valeur doit être supérieure à zéro.',
            'departments.required' => 'Cochez au moins un service.',
            'departments.*.in' => 'Ce service n\'est pas proposé par l\'hôtel (Configuration → Hôtel → Services proposés).',
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'libellé', 'value' => 'valeur', 'base' => 'base', 'calculation' => 'mode de calcul', 'departments' => 'services', 'modes' => 'formules'];
    }
}
