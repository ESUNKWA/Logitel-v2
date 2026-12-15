<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GroupAttributionRequest;
use App\Http\Requests\Admin\GroupReservationRequest;
use App\Models\Guest;
use App\Models\Reservation;
use App\Models\ReservationGroup;
use App\Models\RoomType;
use App\Support\Audit;
use App\Support\GroupBooking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Group bookings (client request, 2026-12-14): a company books several rooms in one operation,
 * the rooms being picked automatically by type (App\Support\GroupBooking). Each room is an
 * ordinary réservation with its own invoice (client decision A), so arrivals, edits, payments and
 * cancellations room by room go through ReservationController as usual.
 */
class GroupReservationController extends Controller
{
    public function index(): View
    {
        $groups = ReservationGroup::query()
            ->with(['guest', 'creator'])
            ->withCount([
                'reservations',
                'reservations as active_count' => fn ($q) => $q->where('status', '!=', ReservationStatus::Annulee),
                'reservations as arrived_count' => fn ($q) => $q->whereIn('status', [ReservationStatus::Enregistree, ReservationStatus::Terminee]),
                // Step 3: employees expected past the tolerance and not arrived yet.
                'reservations as late_count' => fn ($q) => $q->lateGroupArrivals(),
            ])
            ->withSum(['reservations as total' => fn ($q) => $q->where('status', '!=', ReservationStatus::Annulee)], 'total_amount')
            ->withMin('reservations as first_arrival', 'check_in')
            ->latest('id')
            ->paginate(20);

        return view('admin.reservation-groups.index', ['groups' => $groups]);
    }

    public function create(): View
    {
        return view('admin.reservation-groups.create', [
            'companies' => Guest::query()->where('type', Guest::TYPE_COMPANY)->orderBy('company_name')->get(['id', 'company_name', 'first_name', 'last_name', 'phone', 'type']),
            'roomTypes' => $this->roomTypes(),
        ]);
    }

    /**
     * Live check of the form (read only, nothing held): for each line the rooms that would be
     * given, the shortages, the estimated total and the capacity warning. The booking itself
     * re-does all of it under lock.
     */
    public function availability(Request $request): JsonResponse
    {
        $input = $request->only(['pricing_mode', 'expected_people', 'lines', 'discount_percent']);
        $input['lines'] = GroupReservationRequest::cleanLines($input['lines'] ?? null);

        $validator = Validator::make($input, GroupReservationRequest::shapeRules());
        $validator->after(function ($validator) use ($input) {
            if (! GroupReservationRequest::shapeFailed($validator)) {
                GroupReservationRequest::checkLines($validator, PricingMode::from((string) $input['pricing_mode']), (array) $input['lines']);
            }
        });

        if ($validator->fails()) {
            return response()->json(['errors' => array_values(array_unique($validator->errors()->all()))], 422);
        }

        $mode = PricingMode::from((string) $input['pricing_mode']);
        $plan = GroupBooking::plan($mode, GroupReservationRequest::toBookingLines($input['lines']));
        $discount = is_numeric($input['discount_percent'] ?? null) && (float) $input['discount_percent'] > 0 ? (string) $input['discount_percent'] : null;

        return response()->json([
            'lines' => array_map(fn (array $line) => [
                'type' => $line['type']->name,
                'requested' => $line['quantity'],
                'booked' => $line['rooms']->count(),
                'rooms' => $line['rooms']->map(fn ($room) => 'N°'.$room->number)->values(),
                'arrival' => $line['start']->format('d/m/Y à H\hi'),
                'departure' => $line['end']->format('d/m/Y à H\hi'),
                'duration' => $mode->durationLabel($line['duration'], $line['stay_until']),
                'rate' => (float) $line['rate'],
                'amount' => (float) bcmul(bcmul($line['rate'], (string) $line['duration'], 2), (string) $line['rooms']->count(), 2),
            ], $plan),
            'rooms' => GroupBooking::roomCount($plan),
            'requested' => array_sum(array_map(fn (array $l) => $l['quantity'], $plan)),
            'subtotal' => (float) GroupBooking::subtotal($plan),
            'total' => (float) GroupBooking::total($plan, $discount, $mode, (int) $input['expected_people']),
            'taxes' => (float) bcsub(GroupBooking::total($plan, $discount, $mode, (int) $input['expected_people']), GroupBooking::total($plan, $discount), 2),
            'capacity' => GroupBooking::capacity($plan),
            'shortages' => GroupBooking::shortages($plan),
            'warnings' => GroupBooking::warnings($plan, (int) $input['expected_people']),
        ]);
    }

    public function store(GroupReservationRequest $request): RedirectResponse
    {
        // Taking a deposit needs the payment permission too.
        abort_if($request->paymentLines() !== [] && $request->user()->cannot('payments.create'), 403);

        $result = DB::transaction(fn () => GroupBooking::book(
            $request->pricingMode(),
            $request->lines(),
            $request->bookingData($request->resolveCompanyId()),
            $request->paymentLines(),
        ));

        /** @var ReservationGroup $group */
        $group = $result['group'];
        $count = $group->reservations()->count();
        $paid = (float) $group->reservations()->with('invoice.payments')->get()->sum(fn (Reservation $r) => (float) $r->invoice?->amountPaid());

        $message = 'Réservation de groupe '.$group->reference().' créée : '.$count.' chambre'.($count > 1 ? 's' : '').' réservée'.($count > 1 ? 's' : '').'.'
            .($paid > 0 ? ' Acompte encaissé : '.number_format($paid, 0, ',', ' ').' FCFA.' : '');

        $redirect = redirect()->route('admin.reservation-groups.show', $group)->with('status', $message);
        $notes = [...$result['shortages'] !== [] ? ['Réservation partielle — '.implode(' ', $result['shortages'])] : [], ...$result['warnings']];

        return $notes !== [] ? $redirect->with('group_notes', $notes) : $redirect;
    }

    public function show(ReservationGroup $reservationGroup): View
    {
        $reservationGroup->load(['guest', 'creator', 'cancelledBy']);
        $reservations = $reservationGroup->reservations()
            ->with(['room.roomType', 'invoice.payments', 'occupant', 'checkedInBy'])
            ->orderBy('check_in')
            ->orderBy('id')
            ->get()
            ->sortBy([
                fn (Reservation $a, Reservation $b) => $a->check_in <=> $b->check_in,
                fn (Reservation $a, Reservation $b) => strnatcasecmp((string) $a->room?->number, (string) $b->room?->number),
            ])
            ->values();

        $live = $reservations->reject(fn (Reservation $r) => $r->status === ReservationStatus::Annulee);

        return view('admin.reservation-groups.show', [
            'group' => $reservationGroup,
            'reservations' => $reservations,
            'totals' => [
                'amount' => (float) $live->sum(fn (Reservation $r) => (float) $r->total_amount),
                'paid' => (float) $live->sum(fn (Reservation $r) => (float) $r->invoice?->amountPaid()),
                'due' => (float) $live->sum(fn (Reservation $r) => (float) $r->invoice?->remainingAmount()),
                // Every deposit, cancelled rooms included (it stays on their invoice).
                'paidAll' => (float) $reservations->sum(fn (Reservation $r) => (float) $r->invoice?->amountPaid()),
            ],
            'pendingCount' => $reservations->filter(fn (Reservation $r) => $r->isPendingBooking())->count(),
            // Step 2: rooms waiting for their employee (with why they can't be attributed yet),
            // rooms attributed (the employee arrived) and cancelled ones.
            'pending' => $pending = $reservations->filter(fn (Reservation $r) => $r->isPendingBooking())->values(),
            'reasons' => $pending->mapWithKeys(fn (Reservation $r) => [$r->id => GroupBooking::attributionError($r)]),
            'attributed' => $reservations->filter(fn (Reservation $r) => $r->hasStarted())->values(),
            'cancelled' => $reservations->filter(fn (Reservation $r) => $r->status === ReservationStatus::Annulee)->values(),
        ]);
    }

    /**
     * Printable attendance list (client request, 2026-12-15): the group's employees who actually
     * came — rooms checked in (in progress or left), never cancelled ones nor rooms still waiting.
     * Names, phones, rooms and real arrival / departure times; no amount. Logged in the journal.
     */
    public function presence(ReservationGroup $reservationGroup): View
    {
        $reservationGroup->load('guest');
        $present = $reservationGroup->reservations()
            ->whereIn('status', [ReservationStatus::Enregistree, ReservationStatus::Terminee])
            ->with(['room.roomType', 'occupant'])
            ->get()
            ->sortBy([
                fn (Reservation $a, Reservation $b) => ($a->checked_in_at ?? $a->check_in) <=> ($b->checked_in_at ?? $b->check_in),
                fn (Reservation $a, Reservation $b) => strnatcasecmp((string) $a->room?->number, (string) $b->room?->number),
            ])
            ->values();

        Audit::record(
            'export.group_presence', 'export',
            'Impression de la liste de présence du groupe '.$reservationGroup->reference().' ('.$present->count().' personne'.($present->count() > 1 ? 's' : '').')',
            'reservation_group', $reservationGroup->id, $reservationGroup->reference(),
        );

        return view('admin.reservation-groups.presence', [
            'group' => $reservationGroup,
            'present' => $present,
            'expected' => $reservationGroup->reservations()->where('status', '!=', ReservationStatus::Annulee)->count(),
        ]);
    }

    /**
     * An employee arrives (step 2, client request 2026-12-15): one of the group's rooms is
     * attributed to him or her and checked in. Nothing is cashed: the company settles its invoices.
     */
    public function attribute(GroupAttributionRequest $request, ReservationGroup $reservationGroup): RedirectResponse
    {
        $stay = GroupBooking::attribute($reservationGroup, (int) $request->validated('reservation_id'), $request->person());

        return redirect()->route('admin.reservation-groups.show', $reservationGroup)
            ->with('status', 'Chambre N°'.$stay->room->number.' attribuée à '.$stay->occupant->fullName().' : le salarié est installé ('.$stay->reference().').');
    }

    public function cancel(ReservationGroup $reservationGroup): RedirectResponse
    {
        $count = $reservationGroup->cancelPending();

        return redirect()->route('admin.reservation-groups.show', $reservationGroup)->with('status', $count > 0
            ? $count.' chambre'.($count > 1 ? 's' : '').' du groupe '.$reservationGroup->reference().' annulée'.($count > 1 ? 's' : '').'. Les acomptes déjà encaissés restent sur les factures.'
            : 'Aucune chambre en attente d\'arrivée à annuler dans ce groupe.');
    }

    /**
     * Active room types offering at least one formula, natural name order, with their rates.
     *
     * @return Collection<int, RoomType>
     */
    private function roomTypes(): Collection
    {
        return RoomType::query()
            ->where('is_active', true)
            ->get()
            ->filter(fn (RoomType $type) => collect(PricingMode::rated())->contains(fn (PricingMode $mode) => $mode->rateFor($type) !== null))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }
}
