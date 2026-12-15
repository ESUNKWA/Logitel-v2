<?php

namespace App\Models;

use App\Enums\Department;
use App\Enums\InvoiceStatus;
use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Enums\RoomStatus;
use App\Models\Concerns\Audited;
use App\Models\Concerns\RecordsCreator;
use App\Support\Audit;
use App\Support\BusinessDay;
use App\Support\Taxes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * One guest file: either an *affectation* (guest moves in now, room board — origin
 * "affectation") or a *réservation* (booked ahead, reservations module — origin "reservation").
 * When a réservation's guest arrives it is checked in and becomes a stay too: it then shows on
 * the affectations side, while staying in the reservations history as "honorée". The invoice
 * (created with the file) and any deposit therefore follow the guest from booking to stay.
 */
class Reservation extends Model
{
    use Audited, HasFactory, RecordsCreator;

    public function auditFields(): array
    {
        return ['status' => 'Statut', 'room_id' => 'Chambre', 'guest_id' => 'Client', 'pricing_mode' => 'Formule', 'duration' => 'Durée',
            'check_in' => 'Entrée', 'check_out' => 'Sortie prévue', 'unit_rate' => 'Tarif', 'discount_amount' => 'Remise',
            'discount_reason' => 'Motif de la remise', 'negotiated_reason' => 'Motif du tarif négocié', 'total_amount' => 'Total', 'adults' => 'Adultes', 'children' => 'Enfants', 'notes' => 'Notes'];
    }

    public function auditKey(): string
    {
        return 'reservation';
    }

    public function auditCategory(): string
    {
        return 'dossier';
    }

    public function auditName(): string
    {
        return mb_strtolower($this->kindLabel()).' '.$this->reference();
    }

    public function auditReference(): ?string
    {
        return $this->reference();
    }

    public function auditMoneyFields(): array
    {
        return ['unit_rate', 'discount_amount', 'total_amount'];
    }

    public function auditDisplay(string $field, mixed $value): ?string
    {
        return match ($field) {
            'room_id' => $value ? 'N°'.(Room::query()->whereKey($value)->value('number') ?? $value) : null,
            'guest_id' => $value ? (Guest::query()->find($value)?->fullName() ?? '#'.$value) : null,
            'duration' => $value !== null && $this->pricing_mode ? $this->pricing_mode->durationLabel((int) $value, $this->stay_until) : null,
            'status' => $value instanceof ReservationStatus ? ($this->isStay() ? $value->affectationLabel() : $value->reservationLabel()) : null,
            default => null,
        };
    }

    /**
     * Check-in, check-out, cancellation, extension and discount get their own wording; the
     * other changes are a plain « Modification ».
     */
    public function auditAction(string $event, array $changes, array $dirty): ?array
    {
        $ref = $this->reference();
        $summary = ' — chambre N°'.($this->room?->number ?? '?').', '.$this->modeLabel().', '
            .($this->pricing_mode?->durationLabel((int) $this->duration, $this->stay_until) ?? '').', total '.Audit::money($this->total_amount);

        if ($event === 'created') {
            return $this->origin === self::ORIGIN_AFFECTATION
                ? ['affectation.created', 'Affectation '.$ref.' créée'.$summary]
                : ['reservation.created', 'Réservation '.$ref.' créée'.$summary.', arrivée le '.$this->check_in?->format('d/m/Y H\hi')];
        }
        if ($event === 'deleted') {
            return ['reservation.deleted', 'Suppression : '.$this->auditName()];
        }
        if (in_array('status', $dirty, true)) {
            return match ($this->status) {
                ReservationStatus::Enregistree => ['affectation.check_in', ($this->origin === self::ORIGIN_AFFECTATION ? 'Mise en chambre : ' : 'Arrivée du client (réservation '.$this->bookingReference().') : ').$ref.$summary],
                ReservationStatus::Terminee => ['affectation.check_out', 'Sortie : '.$ref.' — chambre N°'.($this->room?->number ?? '?')],
                ReservationStatus::Annulee => [$this->isStay() ? 'affectation.cancelled' : 'reservation.cancelled', 'Annulation : '.$this->auditName()],
                default => ['reservation.updated', 'Modification : '.$this->auditName()],
            };
        }
        if (in_array('duration', $dirty, true) && $this->status === ReservationStatus::Enregistree) {
            $longer = (int) $this->duration > (int) $this->getOriginal('duration');

            return [$longer ? 'affectation.extended' : 'affectation.shortened', ($longer ? 'Prolongation : ' : 'Durée réduite : ').$ref.$summary];
        }
        if (array_intersect($dirty, ['discount_amount', 'discount_reason']) !== [] && array_diff($dirty, ['discount_amount', 'discount_reason', 'total_amount']) === []) {
            return ['reservation.discount', 'Remise modifiée : '.$this->auditName().' ('.Audit::money($this->discount_amount).')'];
        }

        return null;
    }

    public const ORIGIN_RESERVATION = 'reservation';

    public const ORIGIN_AFFECTATION = 'affectation';

    protected $attributes = [
        'origin' => self::ORIGIN_RESERVATION,
    ];

    protected $fillable = [
        'guest_id',
        'room_id',
        'check_in',
        'check_out',
        'adults',
        'children',
        'status',
        'pricing_mode',
        'duration',
        'unit_rate',
        'origin',
        'total_amount',
        'notes',
        'discount_type',
        'discount_value',
        'discount_reason',
        'negotiated_reason',
    ];

    public const DISCOUNT_AMOUNT = 'montant';

    public const DISCOUNT_PERCENT = 'pourcentage';

    protected function casts(): array
    {
        return [
            'check_in' => 'datetime',
            'check_out' => 'datetime',
            'status' => ReservationStatus::class,
            'pricing_mode' => PricingMode::class,
            'duration' => 'integer',
            'unit_rate' => 'decimal:2',
            'special_price' => 'decimal:2',
            'perks' => 'array',
            'overdue_acknowledged_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_guaranteed' => 'boolean',
            'total_amount' => 'decimal:2',
            'tax_rules' => 'array',
            'tax_amount' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'discount_at' => 'datetime',
        ];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    /**
     * The group booking (company, several rooms at once) this réservation belongs to, if any.
     * Set only by App\Support\GroupBooking (not fillable).
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(ReservationGroup::class, 'reservation_group_id');
    }

    /**
     * The employee staying in the room of a group booking (the company stays the client and
     * payer). Set only by App\Support\GroupBooking::attribute() (not fillable).
     */
    public function occupant(): BelongsTo
    {
        return $this->belongsTo(Guest::class, 'occupant_guest_id');
    }

    /**
     * « Orange CI — occupant : Awa Koné », or the client's name alone.
     */
    public function clientLabel(): string
    {
        $client = (string) $this->guest?->fullName();

        return $this->occupant ? $client.' — occupant : '.$this->occupant->fullName() : $client;
    }

    /**
     * A room of a group booking still waiting for its employee: its arrival goes through the
     * group page (« Attribuer ») so the employee's name is always entered. Null otherwise.
     */
    public function attributionUrl(): ?string
    {
        return $this->reservation_group_id && ! $this->occupant_guest_id && $this->isPendingBooking()
            ? route('admin.reservation-groups.show', ['reservationGroup' => $this->reservation_group_id, 'attribuer' => $this->id]).'#attribuer'
            : null;
    }

    /**
     * Group rooms whose employee hasn't arrived (step 3, client request 2026-12-16): still waiting
     * for their attribution, planned arrival passed by more than the tolerance
     * (hotel.group_arrival_grace_minutes, 60 by default), period not over. Computed, never stored;
     * a silent alert only — nothing is done to the file.
     */
    public function scopeLateGroupArrivals(Builder $query): Builder
    {
        return $query
            ->whereNotNull('reservation_group_id')
            ->whereNull('occupant_guest_id')
            ->whereIn('status', [ReservationStatus::EnAttente, ReservationStatus::Confirmee])
            ->where('check_in', '<=', now()->subMinutes((int) config('hotel.group_arrival_grace_minutes', 60)))
            ->where('check_out', '>', now());
    }

    /** PHP mirror of scopeLateGroupArrivals() for one file. */
    public function isLateGroupArrival(): bool
    {
        return $this->reservation_group_id !== null && $this->occupant_guest_id === null && $this->isPendingBooking()
            && $this->check_in->lessThanOrEqualTo(now()->subMinutes((int) config('hotel.group_arrival_grace_minutes', 60)))
            && $this->check_out->greaterThan(now());
    }

    /** A group room whose period ended without anyone arriving (« Non venu »), until someone cancels it. */
    public function isGroupNoShow(): bool
    {
        return $this->reservation_group_id !== null && $this->isPendingBooking() && $this->check_out->lessThanOrEqualTo(now());
    }

    /**
     * The number to reach whoever is in the room: the occupant's, else the client's.
     */
    public function contactPhone(): ?string
    {
        return $this->occupant?->phone ?: $this->guest?->phone;
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * Réservations: files booked ahead (whatever happened next).
     */
    public function scopeBookings(Builder $query): Builder
    {
        return $query->where('origin', self::ORIGIN_RESERVATION);
    }

    /**
     * Affectations: stays that have started (checked in or out), plus affectations cancelled
     * right after being made.
     */
    public function scopeStays(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where('origin', self::ORIGIN_AFFECTATION)
            ->orWhereIn('status', [ReservationStatus::Enregistree, ReservationStatus::Terminee]));
    }

    public function isBooking(): bool
    {
        return $this->origin === self::ORIGIN_RESERVATION;
    }

    public function hasStarted(): bool
    {
        return in_array($this->status, [ReservationStatus::Enregistree, ReservationStatus::Terminee], true);
    }

    public function isStay(): bool
    {
        return $this->origin === self::ORIGIN_AFFECTATION || $this->hasStarted();
    }

    /**
     * Réservations not started (yet or ever): booked ahead and never checked in. Together with
     * stays() it splits every file in two, the way the UI labels them (see kind()).
     */
    public function scopeNotStartedBookings(Builder $query): Builder
    {
        return $query->where('origin', self::ORIGIN_RESERVATION)
            ->whereNotIn('status', [ReservationStatus::Enregistree, ReservationStatus::Terminee]);
    }

    /**
     * How the file is shown to staff: "affectation" (guest moved in, see isStay()) or
     * "reservation" (booked ahead, not arrived). Both live in this table; the UI never mixes them
     * (badge, color, icon and reference differ — see components/file-badge).
     */
    public function kind(): string
    {
        return $this->isStay() ? self::ORIGIN_AFFECTATION : self::ORIGIN_RESERVATION;
    }

    public function kindLabel(): string
    {
        return $this->isStay() ? 'Affectation' : 'Réservation';
    }

    /**
     * Staff-facing reference: AFF-000012 for an affectation, RES-000013 for a réservation (a
     * réservation whose guest arrived becomes AFF- with the same number, see bookingReference()).
     */
    public function reference(): string
    {
        return ($this->isStay() ? 'AFF-' : 'RES-').str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * The original réservation's reference (RES-…) for a file booked ahead, else null.
     */
    public function bookingReference(): ?string
    {
        return $this->isBooking() ? 'RES-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT) : null;
    }

    /**
     * The page of this file on its own side (affectation page or réservation page).
     */
    public function fileUrl(): string
    {
        return $this->isStay() ? route('admin.affectations.show', $this) : route('admin.reservations.edit', $this);
    }

    /**
     * A booking not started yet (en attente / confirmée).
     */
    public function isPendingBooking(): bool
    {
        return in_array($this->status, [ReservationStatus::EnAttente, ReservationStatus::Confirmee], true);
    }

    /**
     * Whether this file holds its room: a stay in progress always does; a pending booking only
     * once it's guaranteed (fully paid). Mirrors Room::constrainToConflicts().
     */
    public function holdsRoom(): bool
    {
        return $this->status === ReservationStatus::Enregistree || ($this->isPendingBooking() && $this->is_guaranteed);
    }

    /**
     * Recomputes `is_guaranteed` (never taken from input): a pending booking is guaranteed when
     * its invoice has nothing left to pay. Called by Invoice::recalculateStatus().
     */
    public function refreshGuarantee(): void
    {
        $guaranteed = $this->isPendingBooking()
            && $this->invoice !== null
            && bccomp($this->invoice->refresh()->remainingAmount(), '0', 2) <= 0;

        if ($guaranteed !== (bool) $this->is_guaranteed) {
            $this->forceFill(['is_guaranteed' => $guaranteed])->saveQuietly();
        }
    }

    /**
     * For a booking that doesn't hold its room: the stay or guaranteed booking that has taken
     * its slot, if any ("non garantie — chambre prise").
     */
    public function takenBy(): ?self
    {
        if ($this->holdsRoom() || ! $this->isPendingBooking() || ! $this->room) {
            return null;
        }

        return $this->room->conflictingReservation($this->check_in, $this->check_out, $this->id);
    }

    /**
     * Checked-in stays whose departure time has passed and whose alarm nobody acknowledged yet.
     */
    /**
     * Stays in progress whose departure time is reached: the end-of-stay alarm rings for them
     * until they are checked out or extended (« Couper 5 minutes » only pauses it, see
     * alarmSnoozedUntil()).
     */
    public function scopeOverdueCheckouts(Builder $query): Builder
    {
        return $query
            ->where('status', ReservationStatus::Enregistree)
            ->where('check_out', '<=', now());
    }

    /** « Couper 5 minutes » on the end-of-stay alarm. */
    public const ALARM_SNOOZE_MINUTES = 5;

    /**
     * End of the current snooze of this stay's alarm (`overdue_acknowledged_at` = when it was
     * last cut), or null when it rings.
     */
    public function alarmSnoozedUntil(): ?Carbon
    {
        $until = $this->overdue_acknowledged_at?->copy()->addMinutes(self::ALARM_SNOOZE_MINUTES);

        return $until && $until->isFuture() ? $until : null;
    }

    /**
     * The discount in FCFA for a subtotal: a percentage (capped at 100 %, rounded to the whole
     * franc) or an amount (capped at the subtotal), so the total never goes below zero.
     */
    public static function discountFor(string $subtotal, ?string $type, string $value): string
    {
        if (bccomp($value, '0', 2) <= 0 || bccomp($subtotal, '0', 2) <= 0) {
            return '0.00';
        }

        $discount = match ($type) {
            self::DISCOUNT_PERCENT => number_format(round((float) $subtotal * min((float) $value, 100) / 100), 2, '.', ''),
            self::DISCOUNT_AMOUNT => $value,
            default => '0.00',
        };

        return bccomp($discount, $subtotal, 2) > 0 ? bcadd($subtotal, '0', 2) : bcadd($discount, '0', 2);
    }

    /**
     * What the stay costs before the discount: its forfait's price when it got one, else
     * unit_rate × duration.
     */
    public function subtotal(): string
    {
        return $this->hasSpecialRate() ? bcadd((string) $this->special_price, '0', 2) : $this->normalSubtotal();
    }

    /** Units a fixed tax « par unité » counts: the duration (« Tarif négocié »: one agreement). */
    public function taxUnits(): int
    {
        return $this->pricing_mode?->isNegotiated() ? 1 : max(1, (int) $this->duration);
    }

    /** People a fixed tax « par personne et par unité » counts: adults + children (at least one). */
    public function taxPeople(): int
    {
        return max(1, (int) $this->adults + (int) $this->children);
    }

    /** The amount before taxes (subtotal − discount). */
    public function netAmount(): string
    {
        return bcsub((string) $this->total_amount, (string) ($this->tax_amount ?? '0'), 2);
    }

    /**
     * The file's tax lines, from its own snapshot (Taxes::lines()).
     *
     * @return list<array<string, mixed>>
     */
    public function taxLines(): array
    {
        return Taxes::lines($this->tax_rules, $this->netAmount(), $this->taxUnits(), $this->taxPeople());
    }

    /** What the invoice keeps of the taxes (never from input). */
    public function invoiceTaxAttributes(): array
    {
        $lines = $this->taxLines();

        return ['tax_lines' => $lines ?: null, 'tax_amount' => Taxes::total($lines)];
    }

    /**
     * unit_rate × duration — the price without forfait.
     */
    public function normalSubtotal(): string
    {
        return bcmul((string) $this->unit_rate, (string) $this->duration, 2);
    }

    /**
     * A forfait (special rate) was applied to this stay (affectations only).
     */
    public function hasSpecialRate(): bool
    {
        return $this->special_price !== null;
    }

    public function specialRate(): BelongsTo
    {
        return $this->belongsTo(SpecialRate::class);
    }

    /**
     * Picks the forfait of an affectation (SpecialRate::best()) and stamps its snapshot
     * (id, name, price), or clears it. Réservations never get one — not even once arrived.
     */
    private function applySpecialRate(): void
    {
        $best = null;
        // « Tarif négocié »: the agreed price is the price — no forfait on top.
        if ($this->origin === self::ORIGIN_AFFECTATION && $this->unit_rate !== null && $this->check_in && $this->pricing_mode?->isNegotiated() !== true) {
            $roomTypeId = Room::query()->whereKey($this->room_id)->value('room_type_id');
            $best = SpecialRate::best($roomTypeId, $this->pricing_mode, (int) $this->duration, $this->check_in, (string) $this->unit_rate);
        }

        $this->special_rate_id = $best?->id;
        $this->special_rate_name = $best?->name;
        $this->special_price = $best?->price;
    }

    /**
     * Snapshot of the included perks (Perk::labelsFor()) for this file's room type and mode —
     * affectations and réservations alike. Never from input.
     */
    private function applyPerks(): void
    {
        $roomTypeId = $this->room_id ? Room::query()->whereKey($this->room_id)->value('room_type_id') : null;
        // « Tarif négocié »: what is included is part of the agreement, not promised automatically.
        $labels = $this->pricing_mode?->isNegotiated() ? [] : Perk::labelsFor($roomTypeId, $this->pricing_mode ?? PricingMode::Nuitee);

        $this->perks = $labels === [] ? null : $labels;
    }

    /**
     * The included perks promised on this file (receipt, file pages).
     *
     * @return list<string>
     */
    public function perkLabels(): array
    {
        return array_values(array_filter((array) ($this->perks ?? []), 'is_string'));
    }

    public function hasDiscount(): bool
    {
        return bccomp((string) $this->discount_amount, '0', 2) > 0;
    }

    /**
     * "10 %" or "2 000 FCFA" (+ the reason), for lists, invoices and receipts.
     */
    public function discountLabel(bool $withReason = true): string
    {
        $label = $this->discount_type === self::DISCOUNT_PERCENT
            ? rtrim(rtrim(number_format((float) $this->discount_value, 2, ',', ' '), '0'), ',').' %'
            : number_format((float) $this->discount_amount, 0, ',', ' ').' FCFA';

        return $label.($withReason && $this->discount_reason ? ' — '.$this->discount_reason : '');
    }

    public function discountedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discount_by');
    }

    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    /**
     * Whose stay it is: the receptionist of its check-in's business day (prise de service), else
     * whoever checked it in (the board assignment,
     * a validated guest request or a réservation's arrival), else its creator; null for a
     * booking whose guest hasn't arrived yet. Load `attributedTo`, `checkedInBy` and `creator` first.
     */
    public function assignedBy(): ?User
    {
        if (! $this->isStay()) {
            return null;
        }

        return $this->attributedTo ?? $this->checkedInBy ?? ($this->origin === self::ORIGIN_AFFECTATION ? $this->creator : null);
    }

    /**
     * Whose sale the stay is: the receptionist of its check-in's business day (« prise de
     * service »), else whoever checked it in. `checkedInBy` stays who actually did it.
     */
    public function attributedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attributed_to');
    }

    public function checkedOutBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_out_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * The guest's request (sent from their phone) this affectation was validated from, if any.
     */
    public function stayRequest(): HasOne
    {
        return $this->hasOne(StayRequest::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    /**
     * "3 heures × 5 000 FCFA" — the billing line shown on the stay and its invoice.
     */
    /** « Séjour (24 h) » or « Séjour (jusqu'à 12h00) » for this file's own rule. */
    public function modeLabel(): string
    {
        return $this->pricing_mode->getLabel($this->stay_until);
    }

    /**
     * The departure this stay would have with `$duration` units of its formula — for a
     * « Tarif négocié », its agreed departure (never computed from a duration).
     */
    public function plannedEnd(int $duration): Carbon
    {
        if ($this->pricing_mode?->isNegotiated()) {
            return Carbon::instance($this->check_out);
        }

        return $this->pricing_mode->resolve($this->check_in, $duration, null, $this->stay_until)[1];
    }

    public function billingLabel(): string
    {
        if ($this->pricing_mode?->isNegotiated()) {
            return 'Tarif négocié : '.number_format((float) $this->unit_rate, 0, ',', ' ').' FCFA, sortie le '.$this->check_out?->format('d/m/Y à H\hi');
        }

        if ($this->hasSpecialRate()) {
            return 'Forfait '.$this->pricing_mode->durationLabel($this->duration, $this->stay_until)
                .' : '.number_format((float) $this->special_price, 0, ',', ' ').' FCFA'
                .' au lieu de '.number_format((float) $this->normalSubtotal(), 0, ',', ' ').' FCFA';
        }

        return $this->pricing_mode->durationLabel($this->duration, $this->stay_until)
            .' × '.number_format((float) $this->unit_rate, 0, ',', ' ').' FCFA';
    }

    protected static function booted(): void
    {
        // Server-side source of truth for the stay window and the amount: check_out and
        // total_amount are always derived (mode + arrival + duration, rate × duration), never
        // trusted from input. An explicit check_out is only used to infer the duration when none
        // is given (date-based reservations form: arrival date → departure date, as nuitées).
        static::saving(function (Reservation $reservation) {
            if (! $reservation->check_in) {
                return;
            }

            $mode = $reservation->pricing_mode ?? PricingMode::Nuitee;

            // Séjour ending the next day at a fixed time (room type setting, 2026-11-13): taken when
            // the file is made or moved to another room / formula, then kept — changing the setting
            // or the type later never moves an existing departure (an extension keeps it too).
            if (! $reservation->exists || $reservation->isDirty(['room_id', 'pricing_mode'])) {
                $reservation->stay_until = $mode === PricingMode::Sejour && $reservation->room_id
                    ? PricingMode::stayUntilFor(Room::query()->with('roomType')->find($reservation->room_id)?->roomType)
                    : null;
            }

            [$start, $end, $duration] = $mode->resolve($reservation->check_in, $reservation->duration, $reservation->check_out, $reservation->stay_until);

            $reservation->pricing_mode = $mode;
            $reservation->check_in = $start;
            $reservation->check_out = $end;
            $reservation->duration = $duration;
            // The agreement's reason belongs to « Tarif négocié » only.
            if (! $mode->isNegotiated()) {
                $reservation->negotiated_reason = null;
            }

            // Who did the check-in / check-out / cancellation, and when (never from input).
            if ($reservation->isDirty('status')) {
                $stamp = match ($reservation->status) {
                    ReservationStatus::Enregistree => 'checked_in',
                    ReservationStatus::Terminee => 'checked_out',
                    ReservationStatus::Annulee => 'cancelled',
                    default => null,
                };
                if ($stamp) {
                    $reservation->{$stamp.'_at'} = now();
                    $reservation->{$stamp.'_by'} = Auth::id();
                }
                // The stay is the sale of the receptionist on duty (« prise de service »), else of whoever checked it in.
                if ($stamp === 'checked_in') {
                    $reservation->attributed_to = DutyShift::attributeeAt(now()) ?? Auth::id() ?? $reservation->created_by;
                }
            }

            // A new departure time (stay extended/shortened) ends any snooze of the checkout alarm.
            if ($reservation->exists && $reservation->isDirty('check_out')) {
                $reservation->overdue_acknowledged_at = null;
                $reservation->overdue_acknowledged_by = null;
            }

            // Forfait (affectations only): chosen again whenever what it depends on changes — a
            // new stay, an extension/shortening (on the stay's entry day) — else the snapshot is
            // kept, so editing or deleting a forfait later never changes an existing invoice.
            if (! $reservation->exists || $reservation->isDirty(['duration', 'pricing_mode', 'unit_rate', 'room_id', 'check_in', 'origin'])) {
                $reservation->applySpecialRate();
            }

            // Included perks: taken again when the room or the formula changes (a new file, a
            // booking moved to another room/mode), else the snapshot is kept — editing or
            // deleting a perk later never changes what an existing file was promised.
            if (! $reservation->exists || $reservation->isDirty(['pricing_mode', 'room_id'])) {
                $reservation->applyPerks();
            }

            // Total = subtotal (forfait or rate × duration) − discount, always derived (never trusted from input).
            if ($reservation->unit_rate !== null) {
                $subtotal = $reservation->subtotal();
                $discount = self::discountFor($subtotal, $reservation->discount_type, (string) ($reservation->discount_value ?? '0'));

                if (bccomp($discount, '0', 2) <= 0) {
                    $reservation->discount_type = null;
                    $reservation->discount_value = 0;
                }
                $reservation->discount_amount = $discount;

                // Taxes and fees (client request, 2026-12-16), added on top: the taxes in force are
                // taken when the file is made, or when a booking not started yet changes formula —
                // then kept, so editing / deactivating a tax never changes an existing invoice (an
                // extension is re-taxed with the file's own snapshot).
                if (! $reservation->exists || ($reservation->isDirty('pricing_mode') && in_array($reservation->getOriginal('status'), [ReservationStatus::EnAttente, ReservationStatus::Confirmee], true))) {
                    $reservation->tax_rules = Tax::rulesFor(Department::Hebergement, $mode) ?: null;
                }
                $net = bcsub($subtotal, $discount, 2);
                $reservation->tax_amount = Taxes::amount($reservation->tax_rules, $net, $reservation->taxUnits(), $reservation->taxPeople());
                $reservation->total_amount = bcadd($net, (string) $reservation->tax_amount, 2);

                // Who granted the discount, and when (re-stamped when it changes; never from input).
                if ($reservation->isDirty(['discount_type', 'discount_value', 'discount_amount'])) {
                    $granted = bccomp($discount, '0', 2) > 0;
                    $reservation->discount_by = $granted ? (Auth::id() ?? $reservation->discount_by) : null;
                    $reservation->discount_at = $granted ? now() : null;
                }
            }
        });

        static::created(function (Reservation $reservation) {
            // Same transaction as the number allocation: the sequence row stays locked until the
            // invoice is inserted, and a failed insert doesn't burn a number.
            DB::transaction(fn () => $reservation->invoice()->make([
                'number' => Invoice::generateNumber(),
                'issued_at' => BusinessDay::today(), // invoices are dated by business day
                'amount' => $reservation->total_amount,
                'status' => InvoiceStatus::Impayee,
            ])->forceFill($reservation->invoiceTaxAttributes())->save());
        });

        static::updated(function (Reservation $reservation) {
            // Extending a stay or changing its rate re-bills it: the invoice follows the amount.
            if ($reservation->wasChanged(['total_amount', 'tax_amount']) && $reservation->invoice) {
                $reservation->invoice->forceFill(['amount' => $reservation->total_amount] + $reservation->invoiceTaxAttributes())->save();
                $reservation->invoice->recalculateStatus();
            }

            if (! $reservation->wasChanged('status')) {
                return;
            }

            // Leaving the pending states (arrival, cancellation) ends the booking's guarantee.
            $reservation->refreshGuarantee();

            match ($reservation->status) {
                // Automatic room states are consequences of the journal line of the stay itself.
                ReservationStatus::Enregistree => Audit::muted(fn () => $reservation->room->update(['status' => RoomStatus::Occupee])),
                // Check-out, or cancelling a stay in progress, frees the room straight away
                // ("Libre", client request — no cleaning step). Only an occupied room is touched: one
                // put hors service meanwhile stays so. A booking cancelled before arrival never held
                // the room physically.
                ReservationStatus::Terminee, ReservationStatus::Annulee => $reservation->getOriginal('status') === ReservationStatus::Enregistree
                    && $reservation->room->status === RoomStatus::Occupee
                        ? Audit::muted(fn () => $reservation->room->update(['status' => RoomStatus::Disponible]))
                        : null,
                default => null,
            };
        });
    }
}
