<?php

namespace Tests\Feature\Admin;

use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Enums\RoomStatus;
use App\Exceptions\DeletionBlocked;
use App\Http\Requests\Admin\GroupAttributionRequest;
use App\Models\ActivityLog;
use App\Models\Guest;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationGroup;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\GroupBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Group bookings, step 2 (client request, 2026-12-15): the company's employees arrive one by one;
 * each gets one of the group's rooms (name + phone typed at the desk). The company stays the
 * client and payer, the employee is the room's occupant; the room is checked in (affectation),
 * nothing is cashed; a room is attributed once; early arrivals are refused.
 */
class GroupAttributionTest extends TestCase
{
    use RefreshDatabase;

    private Guest $company;

    private ReservationGroup $group;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-14 10:00'));
        $this->staff = User::factory()->create();
        $this->actingAs($this->staff);

        $type = RoomType::factory()->create(['name' => 'Standard', 'capacity_adults' => 2]);
        foreach (['101', '102', '103'] as $number) {
            Room::factory()->create(['room_type_id' => $type->id, 'number' => $number]);
        }
        $this->company = Guest::factory()->create(['type' => Guest::TYPE_COMPANY, 'company_name' => 'Orange CI', 'first_name' => '', 'last_name' => '', 'phone' => '0102030405']);

        $this->group = GroupBooking::book(PricingMode::Nuitee, [
            ['room_type_id' => $type->id, 'quantity' => 2, 'arrival' => Carbon::parse('2026-12-20 22:00'), 'duration' => 2],
            ['room_type_id' => $type->id, 'quantity' => 1, 'arrival' => Carbon::parse('2026-12-21 22:00'), 'duration' => 1],
        ], ['guest_id' => $this->company->id, 'expected_people' => 3, 'status' => 'confirmee'])['group'];
    }

    private function room(string $number): Reservation
    {
        return $this->group->reservations()->whereHas('room', fn ($q) => $q->where('number', $number))->sole();
    }

    private function attribute(Reservation $reservation, array $overrides = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->staff)->post(route('admin.reservation-groups.attribute', $this->group), [
            'reservation_id' => $reservation->id, 'last_name' => 'Koné', 'first_name' => 'Awa', 'phone' => '07 08 09 10 11', ...$overrides,
        ]);
    }

    public function test_an_arriving_employee_is_installed_in_a_room_of_the_group(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $reservation = $this->room('101');

        $this->attribute($reservation)
            ->assertRedirect(route('admin.reservation-groups.show', $this->group))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $reservation->refresh();
        $this->assertSame(ReservationStatus::Enregistree, $reservation->status, 'Checked in: the file is an affectation now.');
        $this->assertSame($this->company->id, $reservation->guest_id, 'The company stays the client.');
        $this->assertSame($this->group->id, $reservation->reservation_group_id);
        $occupant = $reservation->occupant;
        $this->assertSame(Guest::TYPE_PERSON, $occupant->type);
        $this->assertSame('Koné', $occupant->last_name);
        $this->assertSame('Awa', $occupant->first_name);
        $this->assertSame('07 08 09 10 11', $occupant->phone);
        $this->assertSame(RoomStatus::Occupee, $reservation->room->fresh()->status);
        $this->assertSame($this->staff->id, $reservation->checked_in_by);
        $this->assertSame(0, Payment::count(), 'Nothing is cashed.');
        $this->assertSame(3, Reservation::count(), 'No new réservation.');
        $this->assertTrue(ActivityLog::query()->where('action', 'reservation_group.attributed')->exists());

        $this->get(route('admin.reservation-groups.show', $this->group))->assertOk()
            ->assertSee('Attribuées (1)')->assertSee('Awa Koné')->assertSee('À attribuer (2)');
    }

    public function test_a_room_is_attributed_only_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $reservation = $this->room('101');
        $this->attribute($reservation)->assertSessionHasNoErrors();

        $this->attribute($reservation, ['last_name' => 'Bamba', 'phone' => '0500000000'])->assertSessionHasErrors('reservation_id');
        $this->assertSame('Koné', $reservation->fresh()->occupant->last_name);
        $this->assertSame(0, Guest::query()->where('last_name', 'Bamba')->count());

        // The window only offers the rooms still to attribute.
        $this->get(route('admin.reservation-groups.show', $this->group))->assertOk()
            ->assertDontSee('<option value="'.$reservation->id.'"', false)
            ->assertSee('<option value="'.$this->room('102')->id.'"', false);
    }

    public function test_a_room_attributed_meanwhile_by_a_colleague_is_refused_under_lock(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $reservation = $this->room('101');
        $this->app->afterResolving(GroupAttributionRequest::class, function () use ($reservation) {
            GroupBooking::attribute($this->group, $reservation->id, ['last_name' => 'Traoré', 'first_name' => null, 'phone' => '0600000000']);
        });

        $this->attribute($reservation)->assertSessionHasErrors('reservation_id');
        $this->assertSame('Traoré', $reservation->fresh()->occupant->last_name);
        $this->assertSame(0, Guest::query()->where('last_name', 'Koné')->count());
    }

    public function test_only_rooms_of_this_group_can_be_attributed(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $other = Reservation::factory()->create([
            'room_id' => Room::factory()->create()->id, 'status' => ReservationStatus::Confirmee,
            'pricing_mode' => PricingMode::Nuitee, 'check_in' => '2026-12-20 22:00', 'duration' => 1,
        ]);

        $this->attribute($other)->assertNotFound();
        $this->assertSame(ReservationStatus::Confirmee, $other->fresh()->status);
    }

    public function test_an_employee_coming_before_the_planned_arrival_is_refused(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 20:00'));

        $this->attribute($this->room('101'))->assertSessionHasErrors('reservation_id');
        $this->assertSame(ReservationStatus::Confirmee, $this->room('101')->status);

        // On the arrival day, the later line (21/12) still waits.
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $this->attribute($this->room('103'))->assertSessionHasErrors('reservation_id');
        $this->get(route('admin.reservation-groups.show', $this->group))->assertSee('prévue à partir du 21/12/2026');
    }

    public function test_a_room_not_ready_is_refused(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        Room::query()->where('number', '101')->update(['status' => RoomStatus::Nettoyage]);

        $this->attribute($this->room('101'))->assertSessionHasErrors('reservation_id');
        $this->assertSame(ReservationStatus::Confirmee, $this->room('101')->status);
    }

    public function test_the_employee_details_are_validated(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $reservation = $this->room('101');

        $this->attribute($reservation, ['last_name' => ''])->assertSessionHasErrors('last_name');
        $this->attribute($reservation, ['phone' => ''])->assertSessionHasErrors('phone');
        $this->attribute($reservation, ['phone' => '<script>'])->assertSessionHasErrors('phone');
        $this->attribute($reservation, ['last_name' => str_repeat('a', 256)])->assertSessionHasErrors('last_name');
        $this->attribute($reservation, ['reservation_id' => 'x'])->assertSessionHasErrors('reservation_id');
        $this->assertSame(ReservationStatus::Confirmee, $reservation->fresh()->status);

        $this->attribute($reservation, ['first_name' => ''])->assertSessionHasNoErrors();
        $this->assertSame('', $reservation->fresh()->occupant->first_name);
    }

    public function test_an_existing_client_is_reused_only_with_the_same_phone_and_last_name(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $known = Guest::factory()->create(['type' => Guest::TYPE_PERSON, 'first_name' => 'Awa', 'last_name' => 'Koné', 'phone' => '0708091011']);

        $this->attribute($this->room('101'))->assertSessionHasNoErrors();
        $this->assertSame($known->id, $this->room('101')->occupant_guest_id);

        $this->attribute($this->room('102'), ['last_name' => 'Yao'])->assertSessionHasNoErrors();
        $this->assertNotSame($known->id, $this->room('102')->occupant_guest_id, 'Sharing a number is not enough.');
    }

    public function test_the_usual_arrival_of_a_group_room_goes_through_the_attribution(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $reservation = $this->room('101');
        $url = $reservation->attributionUrl();
        $this->assertNotNull($url);

        $this->post(route('admin.reservations.check-in', $reservation))->assertRedirect($url)->assertSessionHasErrors('reservation_id');
        $this->get(route('admin.reservations.arrival', $reservation))->assertRedirect($url);
        $this->assertSame(ReservationStatus::Confirmee, $reservation->fresh()->status);

        $this->get(route('admin.reservations.index'))->assertSee($url, false);
        $this->get(route('admin.reservations.edit', $reservation))->assertSee('Attribuer à un salarié');
        $this->get(route('admin.front-desk.arrivals'))->assertSee('Attribuer à un salarié');
        $this->get($url)->assertOk()->assertSee('data-reopen="'.$reservation->id.'"', false);
    }

    public function test_the_occupant_shows_on_the_stay_screens_and_is_searchable(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $reservation = $this->room('101');
        $this->attribute($reservation)->assertSessionHasNoErrors();

        $this->get(route('admin.affectations.show', $reservation))->assertOk()
            ->assertSee('Occupant')->assertSee('Awa Koné')->assertSee('Orange CI')->assertSee($this->group->reference());
        $this->get(route('admin.affectations.index', ['q' => 'koné']))->assertOk()->assertSee('N°101');
        $this->get(route('admin.affectations.index', ['q' => 'introuvable']))->assertOk()->assertDontSee('<strong>N°101</strong>', false);

        // Departure day: Sorties and the checkout alarm give the employee's number.
        $this->travelTo(Carbon::parse('2026-12-22 12:30'));
        $this->get(route('admin.front-desk.departures'))->assertOk()->assertSee('occupant : Awa Koné');
        $alert = collect($this->getJson('/admin/alertes/departs')->json())->firstWhere('id', $reservation->id);
        $this->assertSame('07 08 09 10 11', $alert['phone'] ?? null);
        $this->assertStringContainsString('Awa Koné', $alert['guest'] ?? '');
    }

    public function test_an_occupant_client_cannot_be_deleted(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $this->attribute($this->room('101'))->assertSessionHasNoErrors();

        $this->expectException(DeletionBlocked::class);
        $this->room('101')->occupant->delete();
    }

    public function test_attributing_requires_the_reservations_permission(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $role = Role::create(['name' => 'Lecture']);
        $role->syncPermissions(['reservations.view']);

        $this->attribute($this->room('101'), [], User::factory()->create(['role_id' => $role->id]))->assertForbidden();
        $this->assertSame(ReservationStatus::Confirmee, $this->room('101')->status);
    }

    public function test_texts_are_escaped(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $this->attribute($this->room('101'), ['last_name' => '<img src=x onerror=alert(1)>'])->assertSessionHasNoErrors();

        // The flash message (SweetAlert JSON) can't break out of its <script> block either.
        $this->get(route('admin.reservation-groups.show', $this->group))->assertOk()
            ->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertSee('\u003Cimg src=x onerror=alert(1)\u003E', false);

        $this->get(route('admin.reservation-groups.show', $this->group))->assertOk()->assertDontSee('<img src=x onerror=alert(1)>', false);
        $this->get(route('admin.affectations.show', $this->room('101')))->assertOk()->assertDontSee('<img src=x onerror=alert(1)>', false);
    }

    public function test_the_attendance_list_prints_who_actually_came(): void
    {
        // Nobody yet: no button, an empty list.
        $this->get(route('admin.reservation-groups.show', $this->group))->assertOk()->assertDontSee('Liste de présence');
        $this->get(route('admin.reservation-groups.presence', $this->group))->assertOk()->assertSee("Aucun salarié n'est encore arrivé.", false);

        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $this->attribute($this->room('101'))->assertSessionHasNoErrors();
        $this->attribute($this->room('102'), ['last_name' => 'Bamba', 'first_name' => 'Ali', 'phone' => '0506070809'])->assertSessionHasNoErrors();
        $this->travelTo(Carbon::parse('2026-12-21 10:00'));
        $this->post(route('admin.affectations.check-out', $this->room('102')))->assertSessionHasNoErrors();

        $this->get(route('admin.reservation-groups.show', $this->group))->assertOk()
            ->assertSee(route('admin.reservation-groups.presence', $this->group))
            ->assertSee('phone-hidden"><i class="fas fa-print"></i> Liste de présence', false);

        $page = $this->get(route('admin.reservation-groups.presence', $this->group))->assertOk()
            ->assertSee('LISTE DE PRÉSENCE')->assertSee('Orange CI')->assertSee($this->group->reference())
            ->assertSeeInOrder(['Awa Koné', '07 08 09 10 11', 'N°101', '20/12/2026 23h00', 'encore présent', 'Ali Bamba', '05 06 07 08 09', 'N°102', '21/12/2026 10h00'])
            ->assertSee('Présents :</strong> 2 sur 3', false)
            ->assertDontSee('N°103')
            ->assertDontSee('FCFA');
        $this->assertTrue(ActivityLog::query()->where('action', 'export.group_presence')->where('subject_id', $this->group->id)->exists());

        // A cancelled room never shows up.
        $this->room('103')->update(['status' => ReservationStatus::Annulee]);
        $this->get(route('admin.reservation-groups.presence', $this->group))->assertSee('2 sur 2', false);
    }

    public function test_the_attendance_list_needs_the_reservations_permission_and_escapes_names(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $this->attribute($this->room('101'), ['last_name' => '<img src=x onerror=alert(1)>'])->assertSessionHasNoErrors();
        $this->get(route('admin.reservation-groups.presence', $this->group))->assertOk()->assertDontSee('<img src=x', false);

        $this->get(route('admin.reservation-groups.presence', $this->group->id + 99))->assertNotFound();

        $role = Role::create(['name' => 'Ménage']);
        $role->syncPermissions(['rooms.view']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]))
            ->get(route('admin.reservation-groups.presence', $this->group))->assertForbidden();
    }
}
