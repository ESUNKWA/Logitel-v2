<?php

namespace App\Http\Requests\Admin;

use App\Enums\Department;
use App\Models\OrderTab;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Configuration → Hôtel: identity and contact details. Field names are the setting keys
 * (App\Support\HotelSettings::KEYS), the logo is uploaded separately.
 */
class HotelInfoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // A bare "www.example.ci" is accepted and stored as https://…
        foreach (['hotel_website', 'hotel_facebook', 'hotel_instagram'] as $key) {
            $value = trim((string) $this->input($key));
            if ($value !== '' && ! preg_match('#^https?://#i', $value)) {
                $this->merge([$key => 'https://'.$value]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * « Prise de commandes » (client request, 2026-11-29): only with the restaurant or the bar, and
     * never switched off while notes are still open (their rounds would become unreachable).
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

    public function rules(): array
    {
        $phone = ['nullable', 'string', 'max:40', 'regex:/^\+?[0-9][0-9 .\-\/()]{5,38}$/'];
        $url = ['nullable', 'string', 'max:200', 'url:http,https'];

        return [
            'hotel_name' => ['required', 'string', 'max:120'],
            'hotel_tagline' => ['nullable', 'string', 'max:160'],
            'hotel_phone' => ['required', ...array_slice($phone, 1)],
            'hotel_phone2' => $phone,
            'hotel_whatsapp' => $phone,
            'hotel_email' => ['nullable', 'string', 'max:120', 'email'],
            'hotel_website' => $url,
            'hotel_address' => ['nullable', 'string', 'max:200'],
            'hotel_city' => ['nullable', 'string', 'max:80'],
            'hotel_country' => ['nullable', 'string', 'max:80'],
            'hotel_rccm' => ['nullable', 'string', 'max:60'],
            'hotel_ncc' => ['nullable', 'string', 'max:60'],
            'hotel_tax_regime' => ['nullable', 'string', 'max:80'],
            'hotel_legal_other' => ['nullable', 'string', 'max:200'],
            'hotel_facebook' => $url,
            'hotel_instagram' => $url,
            // Services offered besides the accommodation (unticked = not offered: hidden and blocked).
            'services' => ['nullable', 'array', 'max:'.count(Department::salesServices())],
            'services.*' => ['distinct', Rule::in(array_map(fn ($d) => $d->value, Department::salesServices()))],
            'orders' => ['nullable', 'boolean'],
            // A real, decodable raster image (no SVG: it could carry scripts).
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:min_width=50,min_height=20,max_width=4000,max_height=4000'],
            'remove_logo' => ['nullable', 'boolean'],
            // Login page photo: a real raster image, large enough to cover a screen.
            'login_background' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=800,min_height=450,max_width=8000,max_height=8000'],
            'remove_login_background' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'hotel_name' => 'nom de l\'hôtel',
            'hotel_tagline' => 'slogan',
            'hotel_phone' => 'téléphone principal',
            'hotel_phone2' => 'deuxième téléphone',
            'hotel_whatsapp' => 'WhatsApp',
            'hotel_email' => 'e-mail',
            'hotel_website' => 'site web',
            'hotel_address' => 'adresse',
            'hotel_city' => 'ville',
            'hotel_country' => 'pays',
            'hotel_rccm' => 'RCCM',
            'hotel_ncc' => 'NCC',
            'hotel_tax_regime' => 'régime fiscal',
            'hotel_legal_other' => 'autres mentions',
            'hotel_facebook' => 'page Facebook',
            'hotel_instagram' => 'compte Instagram',
            'services' => 'services proposés',
            'orders' => 'prise de commandes',
            'services.*' => 'service',
            'logo' => 'logo',
            'login_background' => 'image de fond de la connexion',
        ];
    }

    public function messages(): array
    {
        return [
            'hotel_phone.regex' => 'Saisissez un numéro valide (chiffres, espaces, + au début), ex. +225 07 00 00 00 00.',
            'hotel_phone2.regex' => 'Saisissez un numéro valide (chiffres, espaces, + au début), ex. +225 07 00 00 00 00.',
            'hotel_whatsapp.regex' => 'Saisissez un numéro valide (chiffres, espaces, + au début), ex. +225 07 00 00 00 00.',
        ];
    }
}
