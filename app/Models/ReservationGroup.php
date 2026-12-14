<?php

namespace App\Models;

use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Models\Concerns\Audited;
use App\Models\Concerns\RecordsCreator;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A group booking (client request, 2026-12-14): a company books several rooms for its staff in
 * one operation. The group only ties ordinary réservations together — one per room, each with
 * its own invoice, guarantee, arrival and cancellation (client decision A) — so every existing
 * rule (availability, pricing, check-in, receipt…) applies to each room unchanged.
 * Created only through App\Support\GroupBooking::book(); nothing is mass-assignable.
 */
class ReservationGroup extends Model
{
    use Audited, RecordsCreator;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'pricing_mode' => PricingMode::class,
            'requested_lines' => 'array',
            'expected_people' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }

    public function auditFields(): array
    {
        return ['guest_id' => 'Entreprise', 'expected_people' => 'Personnes attendues', 'pricing_mode' => 'Formule', 'notes' => 'Notes'];
    }

    public function auditKey(): string
    {
        return 'reservation_group';
    }

    public function auditCategory(): string
    {
        return 'dossier';
    }

    public function auditName(): string
    {
        return 'réservation de groupe '.$this->reference();
    }

    public function auditReference(): ?string
    {
        return $this->reference();
    }

    public function auditDisplay(string $field, mixed $value): ?string
    {
        return match ($field) {
            'guest_id' => $value ? (Guest::query()->find($value)?->fullName() ?? '#'.$value) : null,
            'pricing_mode' => $value instanceof PricingMode ? $value->shortLabel() : null,
            default => null,
        };
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /** GRP-000003. */
    public function reference(): string
    {
        return 'GRP-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /** Rooms asked for (sum of the requested quantities). */
    public function requestedRooms(): int
    {
        return (int) collect($this->requested_lines ?? [])->sum(fn ($line) => (int) ($line['quantity'] ?? 0));
    }

    /**
     * Cancels every room of the group whose guest hasn't arrived yet (en attente / confirmée),
     * through each réservation's own status change (journal, guarantee). Rooms already occupied
     * or finished are left alone. Returns how many were cancelled.
     */
    public function cancelPending(): int
    {
        return DB::transaction(function () {
            $group = static::query()->lockForUpdate()->findOrFail($this->getKey());

            $pending = $group->reservations()
                ->whereIn('status', [ReservationStatus::EnAttente, ReservationStatus::Confirmee])
                ->lockForUpdate()
                ->get();

            foreach ($pending as $reservation) {
                $reservation->update(['status' => ReservationStatus::Annulee]);
            }

            if ($pending->isNotEmpty()) {
                Audit::record('reservation_group.cancelled', 'dossier', 'Annulation de la réservation de groupe '.$group->reference()
                    .' : '.$pending->count().' chambre'.($pending->count() > 1 ? 's' : '').' annulée'.($pending->count() > 1 ? 's' : ''),
                    'reservation_group', (int) $group->id, $group->reference());
            }

            if (! $group->reservations()->where('status', '!=', ReservationStatus::Annulee)->exists()) {
                $group->forceFill(['cancelled_at' => now(), 'cancelled_by' => Auth::id()])->save();
            }

            $this->refresh();

            return $pending->count();
        });
    }
}
