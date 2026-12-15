<?php

namespace Tests\Feature\Admin;

use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Models\Guest;
use App\Models\Reservation;
use App\Models\ReservationGroup;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\GroupArrivalAlerts;
use App\Support\GroupBooking;
use App\Support\HotelSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Group bookings, step 3 (client request, 2026-12-16): a silent alert when employees of a group
 * booking haven't arrived `hotel.group_arrival_grace_minutes` (60) after their planned arrival.
 * Réception and Gérant (`alerts.group_arrivals`); visual only; a period over without anyone shows
 * « Non venu » on the group page and leaves the alert.
 */
class GroupArrivalAlertTest extends TestCase
{
    use RefreshDatabase;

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
        $company = Guest::factory()->create(['type' => Guest::TYPE_COMPANY, 'company_name' => 'Orange CI', 'first_name' => '', 'last_name' => '', 'phone' => '0102030405']);

        // 101 + 102 expected on the 20th at 22:00 (2 nights), 103 on the 21st at 22:00 (1 night).
        $this->group = GroupBooking::book(PricingMode::Nuitee, [
            ['room_type_id' => $type->id, 'quantity' => 2, 'arrival' => Carbon::parse('2026-12-20 22:00'), 'duration' => 2],
            ['room_type_id' => $type->id, 'quantity' => 1, 'arrival' => Carbon::parse('2026-12-21 22:00'), 'duration' => 1],
        ], ['guest_id' => $company->id, 'expected_people' => 3, 'status' => 'confirmee'])['group'];
    }

    private function room(string $number): Reservation
    {
        return $this->group->reservations()->whereHas('room', fn ($q) => $q->where('number', $number))->sole();
    }

    private function feed(?User $user = null)
    {
        return $this->actingAs($user ?? $this->staff)->getJson(route('admin.alerts.group-arrivals'));
    }

    public function test_late_only_after_the_tolerance(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 22:59'));
        $this->feed()->assertOk()->assertExactJson([]);
        $this->assertFalse($this->room('101')->isLateGroupArrival());

        $this->travelTo(Carbon::parse('2026-12-20 23:00'));
        $this->assertTrue($this->room('101')->isLateGroupArrival());
        $this->assertFalse($this->room('103')->isLateGroupArrival(), 'Expected later.');
        $this->assertSame(2, GroupArrivalAlerts::count());

        $ids = [$this->room('101')->id, $this->room('102')->id];
        sort($ids);
        $this->feed()->assertOk()->assertExactJson([[
            'id' => $this->group->id,
            'reference' => $this->group->reference(),
            'company' => 'Orange CI',
            'late' => 2,
            'since' => '20/12 à 22h00',
            'rooms' => $ids,
            'url' => route('admin.reservation-groups.show', $this->group).'#attribuer',
        ]]);

        // The later line joins once its own tolerance is over.
        $this->travelTo(Carbon::parse('2026-12-21 23:00'));
        $this->assertSame(3, $this->feed()->json('0.late'));
    }

    public function test_the_feed_never_carries_amounts_nor_names_of_employees(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:30'));
        $entry = $this->feed()->json('0');
        $this->assertSame(['id', 'reference', 'company', 'late', 'since', 'rooms', 'url'], array_keys($entry));
        $this->feed()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_attribution_cancellation_and_end_of_period_stop_the_alert(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:30'));
        $this->post(route('admin.reservation-groups.attribute', $this->group), [
            'reservation_id' => $this->room('101')->id, 'last_name' => 'Koné', 'phone' => '0708091011',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->feed()->json('0.late'));

        $this->room('102')->update(['status' => ReservationStatus::Annulee]);
        $this->feed()->assertExactJson([]);

        // 103: its period ends on the 22nd at 12:00 without anyone → « Non venu », no alert.
        $this->travelTo(Carbon::parse('2026-12-22 12:00'));
        $this->assertTrue($this->room('103')->isGroupNoShow());
        $this->assertFalse($this->room('103')->isLateGroupArrival());
        $this->feed()->assertExactJson([]);
        $this->get(route('admin.reservation-groups.show', $this->group))->assertOk()
            ->assertSee('Non venu')->assertSee('1 chambre non venue');
    }

    public function test_the_tolerance_is_a_setting(): void
    {
        $this->get(route('admin.settings.edit'))->assertOk()->assertSee('name="group_arrival_grace_minutes"', false);

        $settings = HotelSettings::all();
        $this->put(route('admin.settings.update'), ['group_arrival_grace_minutes' => '-1'] + $settings)->assertSessionHasErrors('group_arrival_grace_minutes');
        $this->put(route('admin.settings.update'), ['group_arrival_grace_minutes' => '2000'] + $settings)->assertSessionHasErrors('group_arrival_grace_minutes');
        $this->put(route('admin.settings.update'), ['group_arrival_grace_minutes' => '15'] + $settings)->assertSessionHasNoErrors();
        $this->assertSame(15, config('hotel.group_arrival_grace_minutes'));

        $this->travelTo(Carbon::parse('2026-12-20 22:15'));
        $this->assertSame(2, GroupArrivalAlerts::count());
    }

    public function test_group_page_list_home_and_dashboard_show_it(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 00:20'));

        $this->get(route('admin.reservation-groups.show', $this->group))->assertOk()
            ->assertSee('2 salariés attendus ne sont pas encore arrivés')
            ->assertSee('En retard depuis 2 h 20');
        $this->get(route('admin.reservation-groups.index'))->assertOk()->assertSee('2 en retard');
        $this->get(route('admin.stats'))->assertOk()->assertSee('Salariés non arrivés : 2');

        $simple = User::factory()->simpleUi()->create();
        $this->actingAs($simple)->get(route('admin.dashboard'))->assertOk()->assertSee('Salariés non arrivés')->assertSee('2 salariés attendus');

        // Nothing late → nothing shown.
        $this->travelTo(Carbon::parse('2026-12-20 12:00'));
        $this->actingAs($this->staff)->get(route('admin.stats'))->assertOk()->assertDontSee('Salariés non arrivés');
        $this->get(route('admin.reservation-groups.index'))->assertOk()->assertDontSee('en retard');
    }

    public function test_reception_and_manager_receive_it_other_roles_do_not(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 23:30'));

        $reception = User::factory()->reception()->create();
        $this->assertTrue($reception->can('alerts.group_arrivals'), 'Granted by the migration.');
        $this->feed($reception)->assertOk()->assertJsonCount(1);
        $this->actingAs($reception)->get(route('admin.reservations.index'))->assertSee('id="groupArrivalAlerts"', false);

        $this->feed($this->staff)->assertOk(); // Gérant: implicitly.
        $this->actingAs($this->staff)->get(route('admin.reservations.index'))->assertSee('id="groupArrivalAlerts"', false);

        $role = Role::create(['name' => 'Gouvernante']);
        $role->syncPermissions(['rooms.view', 'reservations.view']);
        $other = User::factory()->create(['role_id' => $role->id]);
        $this->feed($other)->assertForbidden();
        $this->actingAs($other)->get(route('admin.reservations.index'))->assertOk()->assertDontSee('id="groupArrivalAlerts"', false);
        $this->actingAs($other)->get(route('admin.reservation-groups.index'))->assertOk();
    }

    public function test_company_name_is_escaped(): void
    {
        $this->group->guest->update(['company_name' => '<img src=x onerror=alert(1)>']);
        $this->travelTo(Carbon::parse('2026-12-20 23:30'));

        $this->assertSame('<img src=x onerror=alert(1)>', $this->feed()->json('0.company'), 'Rendered with textContent by admin.js.');
        $this->get(route('admin.reservation-groups.index'))->assertOk()->assertDontSee('<img src=x', false);
    }
}
