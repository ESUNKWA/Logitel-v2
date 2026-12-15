<?php

namespace App\Support;

use App\Enums\Department;
use App\Enums\PaymentMethod;
use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Enums\RoomStatus;
use App\Models\Guest;
use App\Models\Reservation;
use App\Models\ReservationGroup;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\StayRequest;
use App\Models\Tax;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Group bookings (client request, 2026-12-14): rooms picked automatically by type for a company.
 *
 * - plan(): what would be booked now — for each requested line (room type, quantity, arrival,
 *   duration) the free rooms in natural number order, the period, rate and amount. Read only, no
 *   lock: used by the form's live check and by the validation.
 * - book(): the same allocation again, inside one transaction, after locking every candidate room
 *   (in id order, so two group bookings never deadlock), then one ordinary réservation per room.
 *   Nothing typed in the form decides the rooms or the prices.
 *
 * A room is free with the réservations' rule (every pending booking blocks, paid or not — client
 * decision A of 2026-11-11), the cleaning time and the guest requests included: the same
 * Room::availableBetween() / availabilityError() as a single réservation. Two lines of the same
 * type never get the same room over overlapping periods.
 */
final class GroupBooking
{
    /** At most this many lines per group, and rooms per line / per group (sanity bounds). */
    public const MAX_LINES = 20;

    public const MAX_PER_LINE = 200;

    public const MAX_ROOMS = 300;

    /**
     * Rooms of the requested types that a group may ever receive: not hors service, of an active
     * type offering the mode.
     *
     * @param  list<int>  $typeIds
     * @return Collection<int, Room>
     */
    private static function candidates(array $typeIds, PricingMode $mode): Collection
    {
        return Room::query()
            ->with('roomType')
            ->whereIn('room_type_id', $typeIds)
            ->where('status', '!=', RoomStatus::HorsService)
            ->whereHas('roomType', fn ($type) => $type->where('is_active', true))
            ->get()
            ->filter(fn (Room $room) => $mode->rateFor($room->roomType) !== null)
            ->sortBy('number', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * @param  list<array{room_type_id: int, quantity: int, arrival: Carbon, duration: int}>  $lines
     * @return list<array{type: RoomType, quantity: int, start: Carbon, end: Carbon, duration: int, stay_until: ?string, rate: string, rooms: Collection<int, Room>}>
     */
    public static function plan(PricingMode $mode, array $lines): array
    {
        $candidates = self::candidates(array_values(array_unique(array_map(fn ($l) => (int) $l['room_type_id'], $lines))), $mode);
        $types = RoomType::query()->whereKey(array_column($lines, 'room_type_id'))->get()->keyBy('id');
        $claimed = []; // [room id, start, end] already given to an earlier line of this plan
        $buffer = (int) config('hotel.cleaning_buffer_minutes', 0);
        $plan = [];

        foreach ($lines as $line) {
            $type = $types->get((int) $line['room_type_id']);
            if (! $type) {
                continue;
            }
            $stayUntil = $mode === PricingMode::Sejour ? PricingMode::stayUntilFor($type) : null;
            [$start, $end, $duration] = $mode->resolve($line['arrival'], (int) $line['duration'], null, $stayUntil);

            $ofType = $candidates->where('room_type_id', $type->id);
            $free = $ofType->isEmpty() ? [] : Room::query()->whereKey($ofType->modelKeys())
                ->availableBetween($start, $end, null, null, bookingsBlock: true)->pluck('id')->all();

            $rooms = $ofType
                ->filter(fn (Room $room) => in_array($room->id, $free))
                ->reject(fn (Room $room) => collect($claimed)->contains(fn (array $c) => $c[0] === $room->id
                    && $c[1]->lt($end->copy()->addMinutes($buffer)) && $c[2]->gt($start->copy()->subMinutes($buffer))))
                ->take((int) $line['quantity'])
                ->values();

            foreach ($rooms as $room) {
                $claimed[] = [$room->id, $start, $end];
            }

            $plan[] = [
                'type' => $type,
                'quantity' => (int) $line['quantity'],
                'start' => $start,
                'end' => $end,
                'duration' => $duration,
                'stay_until' => $stayUntil,
                'rate' => (string) ($mode->rateFor($type) ?? '0'),
                'rooms' => $rooms,
            ];
        }

        return $plan;
    }

    /**
     * Lines of a plan that got fewer rooms than asked: « Standard (arrivée le 15/12/2026 à 14h00) :
     * 12 chambres libres sur 15 demandées. »
     *
     * @return list<string>
     */
    public static function shortages(array $plan): array
    {
        $messages = [];
        foreach ($plan as $line) {
            $got = $line['rooms']->count();
            if ($got < $line['quantity']) {
                $messages[] = $line['type']->name.' (arrivée le '.$line['start']->format('d/m/Y à H\hi').') : '
                    .($got === 0 ? 'aucune chambre libre' : $got.' chambre'.($got > 1 ? 's' : '').' libre'.($got > 1 ? 's' : ''))
                    .' sur '.$line['quantity'].' demandée'.($line['quantity'] > 1 ? 's' : '').'.';
            }
        }

        return $messages;
    }

    /** Rooms a plan gives. */
    public static function roomCount(array $plan): int
    {
        return (int) array_sum(array_map(fn (array $line) => $line['rooms']->count(), $plan));
    }

    /** Amount of a plan before discount (rate × duration for every room given). */
    public static function subtotal(array $plan): string
    {
        return array_reduce($plan, fn (string $sum, array $line) => bcadd($sum,
            bcmul(bcmul($line['rate'], (string) $line['duration'], 2), (string) $line['rooms']->count(), 2), 2), '0');
    }

    /**
     * Amount after a percentage discount — the same rule as Reservation::discountFor(), room by
     * room — plus each room's taxes in force for the formula (client request, 2026-12-16), with
     * the people spread over the rooms in the same order as book().
     */
    public static function total(array $plan, ?string $discountPercent, ?PricingMode $mode = null, int $people = 0): string
    {
        $rules = $mode ? Tax::rulesFor(Department::Hebergement, $mode) : [];
        $adults = self::spreadPeople($people, self::roomCount($plan));
        $i = 0;
        $sum = '0';
        foreach ($plan as $line) {
            $room = bcmul($line['rate'], (string) $line['duration'], 2);
            $net = bcsub($room, Reservation::discountFor($room, $discountPercent ? Reservation::DISCOUNT_PERCENT : null, (string) ($discountPercent ?? '0')), 2);
            foreach ($line['rooms'] as $unused) {
                $units = $mode?->isNegotiated() ? 1 : (int) $line['duration'];
                $sum = bcadd($sum, bcadd($net, Taxes::amount($rules, $net, $units, $adults[$i++] ?? 1), 2), 2);
            }
        }

        return $sum;
    }

    /** Adults the rooms given can host (capacity of each room's type). */
    public static function capacity(array $plan): int
    {
        return (int) array_sum(array_map(fn (array $line) => (int) $line['type']->capacity_adults * $line['rooms']->count(), $plan));
    }

    /**
     * Warnings that never block (client decision, 2026-12-14): more people than the rooms can host.
     *
     * @return list<string>
     */
    public static function warnings(array $plan, int $people): array
    {
        $capacity = self::capacity($plan);
        $rooms = self::roomCount($plan);
        $warnings = [];
        if ($rooms > 0 && $capacity > 0 && $people > $capacity) {
            $warnings[] = "{$people} personnes attendues pour une capacité de {$capacity} adultes dans les {$rooms} chambres réservées.";
        }

        return $warnings;
    }

    /**
     * Books the group. $data: guest_id, expected_people, status, notes, discount_percent,
     * discount_reason, accept_partial; $payments: deposit lines (already validated), spread over
     * the rooms' invoices in order. Throws a ValidationException (nothing saved) when rooms are
     * missing and partial booking wasn't accepted, when none is free, or when the deposit exceeds
     * what was finally booked.
     *
     * @param  list<array{room_type_id: int, quantity: int, arrival: Carbon, duration: int}>  $lines
     * @param  list<array{method: string, amount: string, received: ?string}>  $payments
     * @return array{group: ReservationGroup, shortages: list<string>, warnings: list<string>}
     */
    public static function book(PricingMode $mode, array $lines, array $data, array $payments = []): array
    {
        return DB::transaction(function () use ($mode, $lines, $data, $payments) {
            // Lock every room the group could get, in id order: a concurrent booking of one of
            // them waits for this transaction, and two groups lock in the same order.
            $typeIds = array_values(array_unique(array_map(fn ($l) => (int) $l['room_type_id'], $lines)));
            Room::query()->whereIn('room_type_id', $typeIds)->orderBy('id')->lockForUpdate()->pluck('id');

            $plan = self::plan($mode, $lines);
            $shortages = self::shortages($plan);

            if (self::roomCount($plan) === 0) {
                throw ValidationException::withMessages(['lines' => 'Aucune chambre libre pour cette demande. '.implode(' ', $shortages)]);
            }
            if ($shortages !== [] && empty($data['accept_partial'])) {
                throw ValidationException::withMessages(['lines' => 'Il n\'y a pas assez de chambres libres : '.implode(' ', $shortages)
                    .' Cochez « Réserver seulement les chambres disponibles » pour continuer.']);
            }

            $group = new ReservationGroup;
            $group->forceFill([
                'guest_id' => (int) $data['guest_id'],
                'expected_people' => (int) $data['expected_people'],
                'pricing_mode' => $mode,
                'requested_lines' => array_map(fn (array $line) => [
                    'room_type_id' => $line['type']->id,
                    'room_type' => $line['type']->name,
                    'quantity' => $line['quantity'],
                    'booked' => $line['rooms']->count(),
                    'arrival' => $line['start']->format('Y-m-d H:i'),
                    'duration' => $line['duration'],
                ], $plan),
                'notes' => $data['notes'] ?? null,
            ])->save();

            $adults = self::spreadPeople((int) $data['expected_people'], self::roomCount($plan));
            $discount = filled($data['discount_percent'] ?? null) && bccomp((string) $data['discount_percent'], '0', 2) > 0;
            $reservations = collect();
            $i = 0;

            foreach ($plan as $line) {
                foreach ($line['rooms'] as $room) {
                    // Re-checked on the locked row, right before writing (same rule as a single réservation).
                    Room::lockAvailable($room->id, $line['start'], $line['end'], null, 'lines', null, bookingsBlock: true);

                    $reservation = new Reservation([
                        'guest_id' => $group->guest_id,
                        'room_id' => $room->id,
                        'check_in' => $line['start'],
                        'duration' => $line['duration'],
                        'pricing_mode' => $mode,
                        'unit_rate' => $line['rate'],
                        'adults' => $adults[$i++],
                        'children' => 0,
                        'status' => ReservationStatus::from((string) $data['status']),
                        'origin' => Reservation::ORIGIN_RESERVATION,
                        'discount_type' => $discount ? Reservation::DISCOUNT_PERCENT : null,
                        'discount_value' => $discount ? (string) $data['discount_percent'] : 0,
                        'discount_reason' => $discount ? ($data['discount_reason'] ?? null) : null,
                    ]);
                    $reservation->reservation_group_id = $group->id;
                    $reservation->save();
                    $reservations->push($reservation);
                }
            }

            if ($payments !== []) {
                self::spreadDeposit($group, $reservations, $payments);
            }

            Audit::record('reservation_group.booked', 'dossier', 'Réservation de groupe '.$group->reference().' : '
                .$reservations->count().' chambre'.($reservations->count() > 1 ? 's' : '').' ('
                .$reservations->map(fn (Reservation $r) => 'N°'.$r->room?->number)->implode(', ').')'
                .($shortages !== [] ? ' — réservation partielle' : ''),
                'reservation_group', (int) $group->id, $group->reference());

            return ['group' => $group, 'shortages' => $shortages, 'warnings' => self::warnings($plan, (int) $data['expected_people'])];
        });
    }

    /**
     * Adults per room: the people spread evenly, at least one per room.
     *
     * @return list<int>
     */
    public static function spreadPeople(int $people, int $rooms): array
    {
        if ($rooms <= 0) {
            return [];
        }
        $base = intdiv($people, $rooms);
        $rest = $people % $rooms;

        return array_map(fn (int $i) => max(1, $base + ($i < $rest ? 1 : 0)), range(0, $rooms - 1));
    }

    /**
     * The group's deposit spread over the rooms' invoices in order (client decision A: one invoice
     * per room), each part through Invoice::settle() (never above an invoice's due). For cash,
     * what the company handed over is kept on the last cash part, so the change stays right.
     *
     * @param  Collection<int, Reservation>  $reservations
     * @param  list<array{method: string, amount: string, received: ?string}>  $payments
     */
    private static function spreadDeposit(ReservationGroup $group, Collection $reservations, array $payments): void
    {
        $left = array_map(fn (array $line) => (string) $line['amount'], $payments);
        $total = array_reduce($left, fn (string $s, string $a) => bcadd($s, $a, 2), '0');
        $due = $reservations->reduce(fn (string $s, Reservation $r) => bcadd($s, $r->invoice->remainingAmount(), 2), '0');

        if (bccomp($total, $due, 2) > 0) {
            throw ValidationException::withMessages(['payments' => 'L\'acompte ('.number_format((float) $total, 0, ',', ' ')
                .' FCFA) dépasse le montant des chambres réservées ('.number_format((float) $due, 0, ',', ' ').' FCFA).']);
        }

        // Parts per invoice: [reservation index => list of [line index, amount]].
        $parts = [];
        foreach ($reservations as $r => $reservation) {
            $owed = $reservation->invoice->remainingAmount();
            foreach ($left as $l => $amount) {
                if (bccomp($owed, '0', 2) <= 0) {
                    break;
                }
                if (bccomp($amount, '0', 2) <= 0) {
                    continue;
                }
                $take = bccomp($amount, $owed, 2) <= 0 ? $amount : $owed;
                $parts[$r][] = [$l, $take];
                $left[$l] = bcsub($amount, $take, 2);
                $owed = bcsub($owed, $take, 2);
            }
        }

        // The change of a cash line goes with its last part.
        $lastCashPart = [];
        foreach ($parts as $r => $lines) {
            foreach ($lines as $p => [$l]) {
                $lastCashPart[$l] = [$r, $p];
            }
        }

        foreach ($parts as $r => $lines) {
            $settle = [];
            foreach ($lines as $p => [$l, $amount]) {
                $isCash = $payments[$l]['method'] === PaymentMethod::Especes->value;
                $received = null;
                if ($isCash) {
                    $change = filled($payments[$l]['received'] ?? null) ? bcsub((string) $payments[$l]['received'], (string) $payments[$l]['amount'], 2) : '0';
                    $received = ($lastCashPart[$l] ?? null) === [$r, $p] && bccomp($change, '0', 2) > 0 ? bcadd($amount, $change, 2) : $amount;
                }
                $settle[] = ['method' => $payments[$l]['method'], 'amount' => $amount, 'received' => $received];
            }
            $reservations[$r]->invoice->settle($settle, now(), 'Acompte réservation de groupe '.$group->reference());
        }
    }

    /**
     * Step 2 (client request, 2026-12-15): why this room of a group can't be attributed to an
     * employee now, or null. Same rule as a réservation's arrival (« Affecter »): not attributed
     * nor cancelled yet, planned arrival by the end of the business day (an employee coming earlier
     * than planned is refused), period not over, room physically free.
     */
    public static function attributionError(Reservation $reservation): ?string
    {
        $room = 'N°'.$reservation->room?->number;

        return match (true) {
            $reservation->status === ReservationStatus::Annulee => "La chambre {$room} a été annulée dans ce groupe.",
            ! $reservation->isPendingBooking() => "La chambre {$room} est déjà attribuée"
                .($reservation->occupant ? ' à '.$reservation->occupant->fullName() : '').'.',
            $reservation->check_in->greaterThanOrEqualTo(BusinessDay::current()[1]) => "La chambre {$room} est prévue à partir du "
                .$reservation->check_in->format('d/m/Y à H\hi').' : le salarié ne peut pas encore y être installé.',
            $reservation->check_out->lessThanOrEqualTo(now()) => "La période réservée pour la chambre {$room} est terminée : reportez cette réservation avant d'y installer un salarié.",
            $reservation->room?->status !== RoomStatus::Disponible => "La chambre {$room} est « {$reservation->room?->status?->getLabel()} » : elle doit être disponible pour accueillir le salarié.",
            default => null,
        };
    }

    /**
     * Attributes one room of the group to an arriving employee: the employee is recorded as the
     * room's occupant (the company stays its client and payer) and the réservation is checked in
     * — it becomes an affectation, the room « occupée » — exactly like a réservation's arrival.
     * Nothing is cashed (the company settles its invoices). Locked: a room is attributed once.
     *
     * @param  array{last_name: string, first_name: ?string, phone: string}  $person
     *
     * @throws ValidationException
     */
    public static function attribute(ReservationGroup $group, int $reservationId, array $person): Reservation
    {
        return DB::transaction(function () use ($group, $reservationId, $person) {
            /** @var Reservation $reservation */
            $reservation = $group->reservations()->whereKey($reservationId)->lockForUpdate()->firstOrFail();
            $reservation->load(['room', 'occupant']);

            if ($error = self::attributionError($reservation)) {
                throw ValidationException::withMessages(['reservation_id' => $error]);
            }

            // Same re-check as any arrival, on the locked room row.
            $room = Room::lockAvailable($reservation->room_id, $reservation->check_in, $reservation->check_out, $reservation->id, 'reservation_id');
            if ($room->status !== RoomStatus::Disponible) {
                throw ValidationException::withMessages(['reservation_id' => "La chambre N°{$room->number} n'est plus disponible."]);
            }

            $occupant = self::occupantFor($person);
            $reservation->occupant_guest_id = $occupant->id;
            $reservation->status = ReservationStatus::Enregistree;
            $reservation->save();
            $reservation->setRelation('occupant', $occupant);

            Audit::record('reservation_group.attributed', 'dossier', 'Attribution : chambre N°'.$room->number.' à '.$occupant->fullName()
                .' (groupe '.$group->reference().', '.$reservation->reference().')', 'reservation_group', (int) $group->id, $group->reference());

            return $reservation;
        });
    }

    /**
     * The employee's client record: an existing natural person with the same phone and last name
     * (never someone else who merely shares the number), else a new one.
     *
     * @param  array{last_name: string, first_name: ?string, phone: string}  $person
     */
    private static function occupantFor(array $person): Guest
    {
        $lastName = trim($person['last_name']);
        $firstName = trim((string) ($person['first_name'] ?? ''));
        $phone = trim($person['phone']);
        $digits = StayRequest::normalizePhone($phone);

        $existing = $digits === '' ? null : Guest::query()
            ->where('type', Guest::TYPE_PERSON)
            ->whereRaw("replace(replace(replace(replace(phone, ' ', ''), '.', ''), '-', ''), '/', '') = ?", [$digits])
            ->whereRaw('lower(last_name) = ?', [mb_strtolower($lastName)])
            ->orderByDesc('id')
            ->first();

        return $existing ?? Guest::create([
            'type' => Guest::TYPE_PERSON,
            'last_name' => $lastName,
            'first_name' => $firstName,
            'phone' => $phone,
        ]);
    }
}
