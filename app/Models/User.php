<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Permission;
use App\Models\Concerns\Audited;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Audited, HasFactory, Notifiable;

    /**
     * Password of every account created from « Personnel » (client request, 2026-12-10): no field
     * on the form, the creator is told on screen. Known by everyone, so always temporary — the
     * account is confined to « Mon profil » until it is changed (EnsureStaffAccountIsUsable), and
     * it can never be chosen again (PasswordUpdateRequest).
     */
    public const DEFAULT_PASSWORD = '12345';

    /** Never the password's value: only that it changed (auditDisplay). */
    public function auditFields(): array
    {
        return ['name' => 'Nom', 'email' => 'E-mail', 'phone' => 'Téléphone', 'role_id' => 'Rôle', 'is_active' => 'Compte actif',
            'must_change_password' => 'Mot de passe temporaire', 'password' => 'Mot de passe'];
    }

    public function auditKey(): string
    {
        return 'user';
    }

    public function auditCategory(): string
    {
        return 'personnel';
    }

    public function auditName(): string
    {
        return 'compte de '.$this->name;
    }

    public function auditDisplay(string $field, mixed $value): ?string
    {
        return match ($field) {
            'password' => $value ? '••••••' : '—',
            'role_id' => $value ? (Role::query()->whereKey($value)->value('name') ?? '#'.$value) : '—',
            default => null,
        };
    }

    public function auditAction(string $event, array $changes, array $dirty): ?array
    {
        if ($event === 'updated' && $dirty === ['password']) {
            return ['user.password', 'Mot de passe modifié : '.$this->auditName()];
        }

        return null;
    }

    /**
     * The attributes that are mass assignable. `role_id`, `is_active` and `must_change_password`
     * are deliberately absent: they are only ever set explicitly after an authorization check.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
    ];

    /**
     * A staff phone number as stored: the 10 digits, typing separators (spaces, dots, dashes)
     * removed. Anything else (a « + », an international prefix, letters) is left in place so
     * the « exactly 10 digits » rule refuses it.
     */
    public static function normalizePhone(?string $phone): ?string
    {
        $phone = preg_replace('/[\s.\-]+/u', '', (string) $phone);

        return $phone === '' ? null : $phone;
    }

    /**
     * What identifies the account on screen: its e-mail, else its phone number.
     */
    public function loginLabel(): string
    {
        return $this->email ?: (string) $this->phone;
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * The end-of-stay alarm rings for staff whose role explicitly grants `alerts.checkout` (the
     * Réception) — never for the Gérant's system role, which holds every permission implicitly
     * (client request: the manager must not hear it).
     */
    public function receivesCheckoutAlarm(): bool
    {
        return $this->is_active && $this->role !== null && ! $this->role->is_system
            && $this->role->grants(Permission::AlertsCheckout);
    }

    /**
     * Receptionists must take their service (« prise de service ») before working: staff whose
     * role explicitly grants `duty.take` — never the Gérant's system role (client request,
     * 2026-10-25: the manager's own sales go to the receptionist of the day too).
     */
    public function takesDuty(): bool
    {
        return $this->is_active && $this->role !== null && ! $this->role->is_system
            && $this->role->grants(Permission::DutyTake);
    }

    /**
     * Waiters and waitresses (client request, 2026-11-28): they take and cash the customers' orders
     * but take no « prise de service » — what they cash is theirs, not the receptionist's of the day.
     */
    public function keepsOwnTill(): bool
    {
        return $this->is_active && $this->role !== null && ! $this->role->is_system
            && $this->role->grants(Permission::OrdersManage) && ! $this->role->grants(Permission::DutyTake);
    }

    public function hasPermission(Permission|string $permission): bool
    {
        return $this->is_active && $this->role !== null && $this->role->grants($permission);
    }

    /**
     * @return list<string>
     */
    public function permissionValues(): array
    {
        return $this->is_active && $this->role !== null ? $this->role->permissionValues() : [];
    }

    /**
     * Privilege-escalation guard: a role (or a set of permissions) may only be handed out by
     * someone who already holds every permission it contains.
     *
     * @param  list<string>  $permissions
     */
    public function canGrantPermissions(array $permissions): bool
    {
        return array_diff($permissions, $this->permissionValues()) === [];
    }

    public function canGrantRole(Role $role): bool
    {
        return $this->canGrantPermissions($role->permissionValues());
    }

    /**
     * Staff can't administer their own account through the users module (role, status, password
     * reset) — that goes through the profile page — nor anyone whose role outranks theirs.
     */
    public function canManageUser(User $target): bool
    {
        return $target->isNot($this)
            && ($target->role === null || $this->canGrantRole($target->role));
    }

    /**
     * Ends every session of this user (except, optionally, the current one) and rotates the
     * "remember me" token so long-lived cookies stop working too.
     */
    public function logoutEverywhere(?string $exceptSessionId = null): void
    {
        $this->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $this->getKey())
                ->when($exceptSessionId, fn ($query, $id) => $query->where('id', '!=', $id))
                ->delete();
        }
    }

    public const UI_SIMPLE = 'simple';

    public const UI_FULL = 'complet';

    /**
     * Cookie set by the admin layout's head script on phone-sized screens (≤ 860 px), so the
     * server knows the device is a phone. Per device, not encrypted (EncryptCookies except).
     */
    public const PHONE_COOKIE = 'ek_phone';

    /**
     * Back-office layout: "Mode simple" by default, always on phones (client request,
     * 2026-10-17 — no switch there); elsewhere the staff member's choice (`ui_mode`).
     */
    public function usesSimpleUi(): bool
    {
        return $this->prefersSimpleUi() || self::onPhone();
    }

    /**
     * The layout this staff member chose with the topbar switch (kept for wider screens).
     */
    public function prefersSimpleUi(): bool
    {
        return $this->ui_mode !== self::UI_FULL;
    }

    public static function onPhone(): bool
    {
        return request()->cookie(self::PHONE_COOKIE) === '1';
    }
}
