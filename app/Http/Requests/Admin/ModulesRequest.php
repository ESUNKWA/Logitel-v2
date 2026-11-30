<?php

namespace App\Http\Requests\Admin;

use App\Enums\Department;
use App\Models\OrderTab;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Configuration → Modules (the Prestataire only, client request 2026-11-30): the website, the
 * services offered besides the accommodation, and « Commandes ».
 */
class ModulesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route: can:modules.manage
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'website' => ['nullable', 'boolean'],
            // Services offered besides the accommodation (unticked = not offered: hidden and blocked).
            'services' => ['nullable', 'array', 'max:'.count(Department::salesServices())],
            'services.*' => ['distinct', Rule::in(array_map(fn ($d) => $d->value, Department::salesServices()))],
            'orders' => ['nullable', 'boolean'],
        ];
    }

    /**
     * « Commandes » (2026-11-29): only with the restaurant or the bar, and never switched off while
     * notes are still open (their rounds would become unreachable).
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $services = (array) $this->input('services', []);
                $withFood = in_array(Department::Restauration->value, $services, true) || in_array(Department::Bar->value, $services, true);
                $wanted = $this->boolean('orders') && $withFood;
                if ($this->boolean('orders') && ! $withFood) {
                    $validator->errors()->add('orders', 'La prise de commandes demande la restauration ou le bar : cochez au moins l\'un des deux.');
                }
                $open = OrderTab::query()->open()->count();
                if (! $wanted && $open > 0 && OrderTab::enabled()) {
                    $validator->errors()->add('orders', $open.' note'.($open > 1 ? 's sont encore ouvertes' : ' est encore ouverte').' dans « Commandes » : fermez-'.($open > 1 ? 'les' : 'la').' avant de désactiver la prise de commandes.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['website' => 'site web', 'services' => 'services proposés', 'services.*' => 'service', 'orders' => 'prise de commandes'];
    }
}
