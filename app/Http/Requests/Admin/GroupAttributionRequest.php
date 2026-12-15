<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * An employee of the company arriving for a group booking (client request, 2026-12-15): last
 * name and phone required, first name optional, and the group's room given to him or her. Only
 * these fields are read; the room must belong to the group (checked by GroupBooking::attribute()).
 */
class GroupAttributionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reservation_id' => ['required', 'integer'],
            'last_name' => ['required', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 .\/-]{5,29}$/'],
        ];
    }

    /**
     * @return array{last_name: string, first_name: ?string, phone: string}
     */
    public function person(): array
    {
        return [
            'last_name' => (string) $this->validated('last_name'),
            'first_name' => $this->validated('first_name'),
            'phone' => (string) $this->validated('phone'),
        ];
    }

    public function messages(): array
    {
        return [
            'reservation_id.required' => 'Choisissez la chambre à attribuer.',
            'phone.regex' => 'Le téléphone ne doit contenir que des chiffres (espaces, points ou tirets permis).',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'reservation_id' => 'chambre',
            'last_name' => 'nom du salarié',
            'first_name' => 'prénom du salarié',
            'phone' => 'téléphone du salarié',
        ];
    }
}
