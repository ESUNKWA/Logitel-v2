<?php

namespace Tests\Feature\Admin;

use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Enums\RoomStatus;
use App\Http\Requests\Admin\GroupReservationRequest;
use App\Models\ActivityLog;
use App\Models\Guest;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationGroup;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Group bookings (client request, 2026-12-14): a company books several rooms in one operation,
 * the rooms being picked automatically among the free ones of each type; one ordinary réservation
 * (and invoice) per room; partial booking only when accepted; capacity only warned about; the
 * rooms and prices never taken from input; no double booking, even under concurrency.
 */
class GroupReservationTest extends TestCase
{
    use RefreshDatabase;

    private RoomType $standard;

    private RoomType $suite;

    private Guest $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-14 10:00'));

        $this->standard = RoomType::factory()->create(['name' => 'Standard', 'capacity_adults' => 2]);
        $this->suite = RoomType::factory()->create(['name' => 'Suite', 'capacity_adults' => 2]);
        foreach (['101', '102', '103', '110'] as $number) {
            Room::factory()->create(['room_type_id' => $this->standard->id, 'number' => $number]);
        }
        foreach (['201', '202'] as $number) {
            Room::factory()->create(['room_type_id' => $this->suite->id, 'number' => $number]);
        }
        $this->company = Guest::factory()->create(['type' => Guest::TYPE_COMPANY, 'company_name' => 'Orange CI', 'first_name' => '', 'last_name' => '']);
    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return [
            'guest_id' => $this->company->id,
            'expected_people' => 3,
            'pricing_mode' => 'nuitee',
            'status' => 'confirmee',
            'lines' => [
                ['room_type_id' => $this->standard->id, 'quantity' => 3, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 2],
            ],
            ...$overrides,
        ];
    }

    private function book(array $overrides = [], ?User $user = null)
    {
        return $this->actingAs($user ?? User::factory()->create())->post('/admin/reservations/groupes', $this->payload($overrides));
    }

    private function numbers(ReservationGroup $group): array
    {
        return $group->reservations()->with('room')->get()->map(fn (Reservation $r) => $r->room->number)->sort(SORT_NATURAL)->values()->all();
    }

    public function test_rooms_of_the_type_are_picked_automatically_one_reservation_and_invoice_each(): void
    {
        $response = $this->book();

        $group = ReservationGroup::sole();
        $response->assertRedirect(route('admin.reservation-groups.show', $group))->assertSessionHasNoErrors();
        $this->assertSame(['101', '102', '103'], $this->numbers($group), 'Free rooms in natural number order.');
        $this->assertSame(3, Reservation::count());
        $this->assertSame(3, Invoice::count());

        foreach ($group->reservations as $reservation) {
            $this->assertSame($this->company->id, $reservation->guest_id);
            $this->assertSame(Reservation::ORIGIN_RESERVATION, $reservation->origin);
            $this->assertSame(ReservationStatus::Confirmee, $reservation->status);
            $this->assertSame(PricingMode::Nuitee, $reservation->pricing_mode);
            $this->assertSame('2026-12-20 22:00', $reservation->check_in->format('Y-m-d H:i'));
            $this->assertSame('2026-12-22 12:00', $reservation->check_out->format('Y-m-d H:i'));
            $this->assertEquals(150000, (float) $reservation->total_amount, 'Rate of the type × duration.');
            $this->assertEquals(150000, (float) $reservation->invoice->amount);
            $this->assertSame(1, $reservation->adults);
        }
        $this->assertSame(3, $group->expected_people);
        $this->assertSame(3, $group->requested_lines[0]['booked']);
        $this->assertTrue(ActivityLog::query()->where('action', 'reservation_group.booked')->exists());
    }

    public function test_unavailable_rooms_are_skipped(): void
    {
        Room::query()->where('number', '101')->update(['status' => RoomStatus::HorsService]);
        // An unpaid booking also blocks other réservations (client decision A, 2026-11-11).
        Reservation::factory()->create([
            'room_id' => Room::query()->where('number', '102')->value('id'), 'status' => ReservationStatus::Confirmee,
            'pricing_mode' => PricingMode::Nuitee, 'check_in' => '2026-12-21 22:00', 'duration' => 1, 'origin' => Reservation::ORIGIN_RESERVATION,
        ]);

        $this->book(['lines' => [['room_type_id' => $this->standard->id, 'quantity' => 2, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 2]]])
            ->assertSessionHasNoErrors();

        $this->assertSame(['103', '110'], $this->numbers(ReservationGroup::sole()));
    }

    public function test_several_types_and_later_arrivals_in_one_operation(): void
    {
        $this->book(['expected_people' => 4, 'lines' => [
            ['room_type_id' => $this->standard->id, 'quantity' => 2, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 3],
            ['room_type_id' => $this->suite->id, 'quantity' => 1, 'arrival_date' => '2026-12-21', 'arrival_time' => '22:00', 'duration' => 2],
            ['room_type_id' => $this->standard->id, 'quantity' => 1, 'arrival_date' => '2026-12-22', 'arrival_time' => '22:00', 'duration' => 1],
        ]])->assertSessionHasNoErrors();

        $group = ReservationGroup::sole();
        $this->assertSame(['101', '102', '103', '201'], $this->numbers($group), 'Two lines of the same type never share a room over the same nights.');
        $suite = $group->reservations()->whereHas('room', fn ($q) => $q->where('number', '201'))->sole();
        $this->assertSame('2026-12-21 22:00', $suite->check_in->format('Y-m-d H:i'));
        $later = $group->reservations()->whereHas('room', fn ($q) => $q->where('number', '103'))->sole();
        $this->assertSame('2026-12-22 22:00', $later->check_in->format('Y-m-d H:i'));
        $this->assertSame(4, $group->reservations()->sum('adults'));
    }

    public function test_a_room_can_serve_two_lines_whose_periods_do_not_overlap(): void
    {
        Room::query()->where('room_type_id', $this->standard->id)->where('number', '!=', '101')->update(['status' => RoomStatus::HorsService]);

        $this->book(['expected_people' => 2, 'lines' => [
            ['room_type_id' => $this->standard->id, 'quantity' => 1, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 1],
            ['room_type_id' => $this->standard->id, 'quantity' => 1, 'arrival_date' => '2026-12-24', 'arrival_time' => '22:00', 'duration' => 1],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(['101', '101'], $this->numbers(ReservationGroup::sole()));
    }

    public function test_a_shortage_is_refused_unless_partial_booking_is_accepted(): void
    {
        $lines = [['room_type_id' => $this->suite->id, 'quantity' => 5, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 1]];

        $this->book(['lines' => $lines, 'guest_id' => null, 'new_company_name' => 'MTN', 'new_phone' => '0700000000'])
            ->assertSessionHasErrors('lines');
        $this->assertSame(0, Reservation::count());
        $this->assertSame(0, ReservationGroup::count());
        $this->assertSame(0, Guest::query()->where('company_name', 'MTN')->count(), 'Nothing is created.');

        $this->book(['lines' => $lines, 'accept_partial' => '1'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('group_notes');

        $group = ReservationGroup::sole();
        $this->assertSame(['201', '202'], $this->numbers($group));
        $this->assertSame(5, $group->requested_lines[0]['quantity']);
        $this->assertSame(2, $group->requested_lines[0]['booked']);
    }

    public function test_nothing_free_is_refused_even_with_partial_booking(): void
    {
        Room::query()->where('room_type_id', $this->suite->id)->update(['status' => RoomStatus::HorsService]);

        $this->book(['accept_partial' => '1', 'lines' => [['room_type_id' => $this->suite->id, 'quantity' => 1, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 1]]])
            ->assertSessionHasErrors('lines');
        $this->assertSame(0, ReservationGroup::count());
    }

    public function test_capacity_is_only_warned_about(): void
    {
        $this->book(['expected_people' => 20])->assertSessionHasNoErrors()->assertSessionHas('group_notes');

        $group = ReservationGroup::sole();
        $this->assertSame(3, $group->reservations()->count());
        $this->assertSame(20, (int) $group->reservations()->sum('adults'), 'The people are spread over the rooms.');
        $this->get(route('admin.reservation-groups.show', $group))->assertOk()->assertSee('capacité de 6 adultes');
    }

    public function test_rooms_prices_and_totals_are_never_taken_from_input(): void
    {
        $this->book(['lines' => [[
            'room_type_id' => $this->standard->id, 'quantity' => 1, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 1,
            'room_id' => Room::query()->where('number', '110')->value('id'), 'unit_rate' => 1,
        ]]])->assertSessionHasErrors('lines.0');
        $this->assertSame(0, Reservation::count());

        $this->book(['unit_rate' => 1, 'total_amount' => 1, 'room_id' => 999])->assertSessionHasNoErrors();
        $this->assertSame(450000.0, (float) Reservation::sum('total_amount'));
    }

    public function test_invalid_requests_are_refused(): void
    {
        $person = Guest::factory()->create(['type' => Guest::TYPE_PERSON]);
        $line = fn (array $l = []) => [[...['room_type_id' => $this->standard->id, 'quantity' => 1, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 1], ...$l]];

        $this->book(['guest_id' => $person->id])->assertSessionHasErrors('guest_id');
        $this->book(['lines' => $line(['arrival_date' => '2026-12-13'])])->assertSessionHasErrors('lines.0.arrival_date');
        $this->book(['lines' => []])->assertSessionHasErrors('lines');
        $this->book(['lines' => 'x'])->assertSessionHasErrors('lines');
        $this->book(['lines' => $line(['quantity' => 0])])->assertSessionHasErrors('lines.0.quantity');
        $this->book(['lines' => $line(['quantity' => 999])])->assertSessionHasErrors('lines.0.quantity');
        $this->book(['pricing_mode' => 'negocie'])->assertSessionHasErrors('pricing_mode');
        $this->book(['status' => 'enregistree'])->assertSessionHasErrors('status');
        $this->book(['expected_people' => 0])->assertSessionHasErrors('expected_people');

        $this->suite->update(['hourly_rate' => null]);
        $this->book(['pricing_mode' => 'heure', 'lines' => $line(['room_type_id' => $this->suite->id, 'arrival_time' => '15:00'])])->assertSessionHasErrors('lines.0.room_type_id');

        $this->suite->update(['is_active' => false]);
        $this->book(['lines' => $line(['room_type_id' => $this->suite->id])])->assertSessionHasErrors('lines.0.room_type_id');

        $this->assertSame(0, Reservation::count());
    }

    public function test_a_new_company_is_created_as_a_legal_entity(): void
    {
        $this->book(['guest_id' => '', 'new_company_name' => 'MTN CI', 'new_phone' => '0700000000', 'new_tax_id' => 'CI-ABJ-1'])->assertSessionHasNoErrors();

        $company = Guest::query()->where('company_name', 'MTN CI')->sole();
        $this->assertSame(Guest::TYPE_COMPANY, $company->type);
        $this->assertSame('CI-ABJ-1', $company->tax_id);
        $this->assertSame($company->id, ReservationGroup::sole()->guest_id);

        $this->book(['guest_id' => '', 'new_company_name' => '', 'new_phone' => ''])->assertSessionHasErrors(['new_company_name', 'new_phone']);
    }

    public function test_a_percentage_discount_applies_to_every_room(): void
    {
        $this->book(['discount_percent' => '10', 'discount_reason' => 'Contrat entreprise'])->assertSessionHasNoErrors();

        foreach (Reservation::all() as $reservation) {
            $this->assertEquals(135000, (float) $reservation->total_amount);
            $this->assertSame(Reservation::DISCOUNT_PERCENT, $reservation->discount_type);
            $this->assertSame('Contrat entreprise', $reservation->discount_reason);
        }
        $this->book(['discount_percent' => '150'])->assertSessionHasErrors('discount_percent');
    }

    public function test_the_deposit_is_spread_over_the_rooms_invoices_in_order(): void
    {
        // Above what is booked (3 × 150 000): refused, nothing created.
        $this->book(['payments' => [['method' => 'wave', 'amount' => 500000]]])->assertSessionHasErrors('payments');
        $this->assertSame(0, ReservationGroup::count());

        $this->book(['payments' => [
            ['method' => 'especes', 'amount' => '200 000', 'received' => '210 000'],
            ['method' => 'wave', 'amount' => '120000'],
        ]])->assertSessionHasNoErrors();

        $invoices = Reservation::query()->orderBy('id')->get()->map->invoice;
        $this->assertEquals([150000, 150000, 20000], $invoices->map(fn (Invoice $i) => (float) $i->amountPaid())->all());
        $this->assertEquals(320000, (float) Payment::sum('amount'));
        $this->assertEquals(10000, (float) Payment::sum('change_given'), 'The change is kept once.');
        $this->assertTrue((bool) Reservation::query()->orderBy('id')->first()->is_guaranteed);
        $this->assertFalse((bool) Reservation::query()->orderByDesc('id')->first()->is_guaranteed);
    }

    public function test_a_deposit_requires_the_payment_permission(): void
    {
        $role = Role::create(['name' => 'Standardiste']);
        $role->syncPermissions(['reservations.view', 'reservations.manage', 'rooms.view']);

        $this->book(['payments' => [['method' => 'wave', 'amount' => 1000]]], User::factory()->create(['role_id' => $role->id]))->assertForbidden();
        $this->assertSame(0, Reservation::count());
    }

    public function test_a_room_taken_after_validation_is_caught_by_the_lock(): void
    {
        // Another cashier books room 101 between the validation and the save.
        $this->app->afterResolving(GroupReservationRequest::class, function () {
            Reservation::factory()->create([
                'room_id' => Room::query()->where('number', '101')->value('id'), 'status' => ReservationStatus::Confirmee,
                'pricing_mode' => PricingMode::Nuitee, 'check_in' => '2026-12-20 22:00', 'duration' => 1, 'origin' => Reservation::ORIGIN_RESERVATION,
            ]);
        });

        $this->book(['lines' => [['room_type_id' => $this->standard->id, 'quantity' => 4, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 1]]])
            ->assertSessionHasErrors('lines');
        $this->assertSame(1, Reservation::count(), 'Only the other booking — no double booking, nothing half-done.');
        $this->assertSame(0, ReservationGroup::count());
    }

    public function test_the_live_check_lists_the_rooms_and_the_shortages(): void
    {
        $user = User::factory()->create();
        $query = http_build_query(['pricing_mode' => 'nuitee', 'expected_people' => 9, 'discount_percent' => 10, 'lines' => [
            ['room_type_id' => $this->suite->id, 'quantity' => 3, 'arrival_date' => '2026-12-20', 'arrival_time' => '22:00', 'duration' => 1],
        ]]);

        $this->actingAs($user)->getJson('/admin/reservations/groupes/disponibilites?'.$query)
            ->assertOk()
            ->assertJsonPath('rooms', 2)
            ->assertJsonPath('requested', 3)
            ->assertJsonPath('lines.0.rooms', ['N°201', 'N°202'])
            ->assertJsonPath('total', 135000)
            ->assertJsonCount(1, 'shortages')
            ->assertJsonCount(1, 'warnings');
        $this->assertSame(0, Reservation::count(), 'Read only.');

        $this->actingAs($user)->getJson('/admin/reservations/groupes/disponibilites?pricing_mode=x&lines=y')->assertStatus(422);
        $this->actingAs($user)->getJson('/admin/reservations/groupes/disponibilites?'.http_build_query(['pricing_mode' => 'nuitee', 'expected_people' => 1,
            'lines' => [['room_type_id' => $this->suite->id, 'quantity' => 1, 'arrival_date' => '2026-12-01', 'arrival_time' => '22:00', 'duration' => 1]]]))
            ->assertStatus(422);
    }

    public function test_cancelling_the_group_cancels_only_rooms_not_arrived(): void
    {
        $this->book()->assertSessionHasNoErrors();
        $group = ReservationGroup::sole();
        $arrived = $group->reservations()->orderBy('id')->first();
        $arrived->update(['status' => ReservationStatus::Enregistree]);

        $this->post(route('admin.reservation-groups.cancel', $group))->assertRedirect();

        $this->assertSame(ReservationStatus::Enregistree, $arrived->fresh()->status);
        $this->assertSame(2, $group->reservations()->where('status', ReservationStatus::Annulee)->count());
        $this->assertNull($group->fresh()->cancelled_at, 'A room is still in use.');
    }

    public function test_permissions(): void
    {
        $this->book()->assertSessionHasNoErrors();
        $group = ReservationGroup::sole();

        $viewer = Role::create(['name' => 'Lecture']);
        $viewer->syncPermissions(['reservations.view']);
        $user = User::factory()->create(['role_id' => $viewer->id]);
        $this->actingAs($user)->get(route('admin.reservation-groups.index'))->assertOk();
        $this->actingAs($user)->get(route('admin.reservation-groups.show', $group))->assertOk();
        $this->actingAs($user)->get(route('admin.reservation-groups.create'))->assertForbidden();
        $this->actingAs($user)->getJson('/admin/reservations/groupes/disponibilites')->assertForbidden();
        $this->actingAs($user)->post('/admin/reservations/groupes', $this->payload())->assertForbidden();
        $this->actingAs($user)->post(route('admin.reservation-groups.cancel', $group))->assertForbidden();
        $this->assertSame(0, $group->reservations()->where('status', ReservationStatus::Annulee)->count());

        $nobody = User::factory()->withoutRole()->create();
        $this->actingAs($nobody)->get(route('admin.reservation-groups.show', $group))->assertForbidden();
    }

    public function test_pages_show_the_group_and_escape_texts(): void
    {
        $this->company->update(['company_name' => '<script>alert(1)</script>']);
        $this->book(['notes' => '<b>VIP</b>'])->assertSessionHasNoErrors();
        $group = ReservationGroup::sole();
        $reservation = $group->reservations()->first();

        $this->get(route('admin.reservation-groups.create'))->assertOk()->assertSee('Réserver les chambres');
        $this->get(route('admin.reservation-groups.index'))->assertOk()->assertSee($group->reference())->assertDontSee('<script>alert(1)</script>', false);
        $this->get(route('admin.reservation-groups.show', $group))->assertOk()
            ->assertSee('N°101')->assertSee('&lt;b&gt;VIP&lt;/b&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->get(route('admin.reservations.index'))->assertOk()->assertSee('Groupe '.$group->reference());
        $this->get(route('admin.reservations.edit', $reservation))->assertOk()->assertSee('réservation de groupe '.$group->reference());
        $this->get('/admin/reservations/groupes/abc')->assertNotFound();
    }
}
