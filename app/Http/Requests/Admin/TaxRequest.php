<?php

namespace App\Http\Requests\Admin;

use App\Enums\PricingMode;
use App\Models\Tax;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A tax or fee (Configuration → Taxes et frais). Step 1 (2026-12-16): accommodation only — the
 * other services come with step 2. Bases counting units / people are accommodation-only anyway.
 */
class TaxRequest extends FormRequest
{
    /** Services a tax may target today. */
    public const SERVICES = ['hebergement'];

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
            'departments.*' => ['string', Rule::in(self::SERVICES)],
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
            'departments.*.in' => 'Pour l\'instant, les taxes s\'appliquent à l\'hébergement uniquement.',
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'libellé', 'value' => 'valeur', 'base' => 'base', 'calculation' => 'mode de calcul', 'departments' => 'services', 'modes' => 'formules'];
    }
}
