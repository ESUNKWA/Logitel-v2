<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Creates (or resets) the Prestataire account (client request, 2026-11-30): the software
 * provider — every right of the Gérant, plus the hotel's modules (Configuration → Modules). The
 * only way to get this role: it is never offered in the application, and the Gérant sees the
 * account read-only. A strong password is required (not the staff's 4-character minimum).
 */
class CreateProviderAccount extends Command
{
    protected $signature = 'hotel:create-provider
        {email? : Adresse e-mail de connexion}
        {--name= : Nom affiché}
        {--password= : Mot de passe (sinon demandé de façon masquée)}';

    protected $description = 'Crée (ou réinitialise) le compte Prestataire : droits du gérant et modules de l\'hôtel';

    public function handle(): int
    {
        $role = Role::query()->where('slug', Role::PROVIDER)->first();
        if (! $role?->isProvider()) {
            $this->error('Rôle « Prestataire » introuvable : lancez d\'abord les migrations (php artisan migrate).');

            return self::FAILURE;
        }

        $email = $this->argument('email') ?: $this->ask('E-mail de connexion');
        $name = $this->option('name') ?: $this->ask('Nom affiché', 'Prestataire');
        $password = $this->option('password') ?: $this->secret('Mot de passe (12 caractères minimum, majuscules, minuscules et chiffres)');

        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'password' => $password],
            [
                'email' => ['required', 'email', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', Password::min(12)->mixedCase()->numbers()],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::query()->firstOrNew(['email' => $email]);
        $existed = $user->exists;
        $user->fill(['name' => $name, 'password' => $password]);
        $user->forceFill(['role_id' => $role->id, 'is_active' => true, 'must_change_password' => false])->save();

        if ($existed) {
            $user->logoutEverywhere();
        }

        $this->info(($existed ? 'Compte réinitialisé' : 'Compte créé')." : {$user->email} (Prestataire).");

        return self::SUCCESS;
    }
}
