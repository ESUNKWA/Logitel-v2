<?php

namespace Tests\Feature\Admin;

use App\Enums\RoomStatus;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Réservation form: the rooms listed at once — since 2026-12-10 every room whose type offers the
 * checked mode, with its rates, the type following from the room (before: the type first) — then
 * only the free ones once the arrival is typed, where every pending booking counts, paid or not
 * (decision A), while affectations keep the old rule.
 */
class ReservationRoomListTest extends TestCase
{
    use RefreshDatabase;

    private RoomType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-11 10:00:00');
        $this->type = RoomType::factory()->create(['name' => 'Deluxe']);
        $this->actingAs(User::factory()->create());
    }

    private function room(string $number, RoomStatus $status = RoomStatus::Disponible, ?RoomType $type = null): Room
    {
        return Room::factory()->create(['number' => $number, 'room_type_id' => ($type ?? $this->type)->id, 'status' => $status]);
    }

    public function test_choosing_the_type_lists_its_rooms_before_the_arrival(): void
    {
        $this->room('10');
        $this->room('9');
        $this->room('11', RoomStatus::Occupee);          // occupied now, maybe free later: listed
        $this->room('12', RoomStatus::HorsService);      // never bookable
        $this->room('20', RoomStatus::Disponible, RoomType::factory()->create());

        $rooms = $this->getJson(route('admin.rooms.available', ['room_type_id' => $this->type->id, 'pricing_mode' => 'nuitee']))
            ->assertOk()->json();

        $this->assertSame(['N°9 — Deluxe', 'N°10 — Deluxe', 'N°11 — Deluxe'], array_column($rooms, 'label')); // natural order
        $this->assertSame([false, false, false], array_column($rooms, 'checked'));
        $this->assertEquals(75000, $rooms[0]['rate']);

        $this->getJson(route('admin.rooms.available', ['room_type_id' => 'x']))->assertUnprocessable();
    }

    public function test_every_room_is_listed_with_its_type_and_rates_without_choosing_a_type(): void
    {
        $suite = RoomType::factory()->create(['name' => 'Suite', 'hourly_rate' => null, 'day_rate' => 30000, 'night_rate' => 90000, 'stay_rate' => null]);
        $closed = RoomType::factory()->create(['name' => 'Fermée', 'is_active' => false]);
        $this->room('2');
        $this->room('1', RoomStatus::Disponible, $suite);
        $this->room('3', RoomStatus::Disponible, $closed);   // type deactivated: not bookable
        $this->room('4', RoomStatus::HorsService);           // never bookable

        $rooms = $this->getJson(route('admin.rooms.available', ['pricing_mode' => 'nuitee']))->assertOk()->json();

        $this->assertSame(['N°1 — Suite', 'N°2 — Deluxe'], array_column($rooms, 'label'));
        $this->assertSame([$suite->id, $this->type->id], array_column($rooms, 'room_type_id'));
        $this->assertSame(['Suite', 'Deluxe'], array_column($rooms, 'room_type'));
        $this->assertSame(['Journée 30 000 · Nuitée 90 000', 'Passage 5 000 · Journée 20 000 · Nuitée 75 000 · Séjour 90 000'], array_column($rooms, 'rates'));
        $this->assertSame([['journee', 'nuitee'], ['heure', 'journee', 'nuitee', 'sejour']], array_column($rooms, 'modes'));
        $this->assertEquals([90000, 75000], array_column($rooms, 'rate')); // the checked mode's rate

        // Only the rooms whose type offers the mode: the Suite has no hourly rate.
        $this->assertSame(['N°2 — Deluxe'], array_column($this->getJson(route('admin.rooms.available', ['pricing_mode' => 'heure']))->json(), 'label'));
        // No mode asked: every bookable room.
        $this->assertCount(2, $this->getJson(route('admin.rooms.available'))->assertOk()->json());
    }

    public function test_the_booking_being_edited_keeps_its_room_of_a_deactivated_type(): void
    {
        $closed = RoomType::factory()->create(['name' => 'Ancienne']);
        $room = $this->room('7', RoomStatus::Disponible, $closed);
        $booking = Reservation::factory()->create(['room_id' => $room->id, 'pricing_mode' => 'nuitee', 'unit_rate' => 75000,
            'check_in' => '2026-11-20 22:00', 'duration' => 1, 'status' => 'confirmee', 'origin' => Reservation::ORIGIN_RESERVATION]);
        $closed->update(['is_active' => false]);

        $this->assertNotContains($room->id, array_column($this->getJson(route('admin.rooms.available', ['pricing_mode' => 'nuitee']))->json(), 'id'));
        $this->assertContains($room->id, array_column($this->getJson(route('admin.rooms.available', ['pricing_mode' => 'nuitee', 'exclude_reservation_id' => $booking->id]))->json(), 'id'));
    }

    public function test_the_room_type_sent_by_a_forged_form_must_match_the_room(): void
    {
        // The form no longer sends the type; one sent anyway can't swap the room's rates.
        $room = $this->room('1');
        $other = RoomType::factory()->create(['night_rate' => 1000]);

        $this->post(route('admin.reservations.store'), [
            'new_phone' => '0711223344', 'room_type_id' => $other->id, 'room_id' => $room->id, 'pricing_mode' => 'nuitee', 'duration' => 1,
            'adults' => 1, 'children' => 0, 'status' => 'confirmee', 'arrival_date' => '2026-11-20', 'arrival_time' => '22:00',
        ])->assertSessionHasErrors('room_id');
        $this->assertSame(0, Reservation::count());

        // Without it: the room's own type and rate.
        $this->post(route('admin.reservations.store'), [
            'new_phone' => '0711223344', 'room_id' => $room->id, 'pricing_mode' => 'nuitee', 'duration' => 1,
            'adults' => 1, 'children' => 0, 'status' => 'confirmee', 'arrival_date' => '2026-11-20', 'arrival_time' => '22:00',
        ])->assertSessionHasNoErrors();
        $this->assertSame('75000.00', (string) Reservation::sole()->unit_rate);
    }

    public function test_with_the_arrival_only_free_rooms_remain_and_an_unpaid_booking_counts(): void
    {
        $free = $this->room('1');
        $booked = $this->room('2');
        Reservation::factory()->create(['room_id' => $booked->id, 'pricing_mode' => 'heure', 'unit_rate' => 5000,
            'check_in' => '2026-11-20 14:00', 'duration' => 3, 'status' => 'en_attente', 'origin' => Reservation::ORIGIN_RESERVATION]);

        $query = ['room_type_id' => $this->type->id, 'pricing_mode' => 'heure', 'check_in' => '2026-11-20T15:00', 'duration' => 1];
        $rooms = $this->getJson(route('admin.rooms.available', $query))->assertOk()->json();
        $this->assertSame([$free->id], array_column($rooms, 'id'));
        $this->assertSame([true], array_column($rooms, 'checked'));

        // Another time of the day (after 17:00 + cleaning): both free.
        $later = $this->getJson(route('admin.rooms.available', ['check_in' => '2026-11-20T17:30'] + $query))->json();
        $this->assertSame([$free->id, $booked->id], array_column($later, 'id'));

        // The booking being edited doesn't hide its own room.
        $own = Reservation::query()->firstOrFail();
        $edit = $this->getJson(route('admin.rooms.available', ['exclude_reservation_id' => $own->id] + $query))->json();
        $this->assertContains($booked->id, array_column($edit, 'id'));
    }

    public function test_the_desk_can_still_assign_a_room_over_an_unpaid_booking(): void
    {
        $room = $this->room('5');
        $booking = Reservation::factory()->create(['room_id' => $room->id, 'pricing_mode' => 'heure', 'unit_rate' => 5000,
            'check_in' => '2026-11-11 11:00', 'duration' => 3, 'status' => 'confirmee', 'origin' => Reservation::ORIGIN_RESERVATION]);

        $this->post(route('admin.rooms.assign', $room), [
            'pricing_mode' => 'heure', 'duration' => 2, 'adults' => 1, 'children' => 0,
            'payments' => [['method' => 'wave', 'amount' => 10000]],
        ])->assertSessionHasNoErrors();

        $this->assertNotNull($booking->fresh()->takenBy());
    }

    public function test_an_unavailable_room_is_announced_in_a_pop_up(): void
    {
        $this->room('1');

        // Both booking forms load SweetAlert, which admin.js uses for the room warnings (2026-12-10).
        $this->get(route('admin.reservations.create'))->assertOk()
            ->assertSee('vendor/sweetalert2/sweetalert2.all.min.js', false)
            ->assertSee('data-room-hint', false);
        $booking = Reservation::factory()->create(['room_id' => Room::first()->id]);
        $this->get(route('admin.reservations.edit', $booking))->assertOk()
            ->assertSee('vendor/sweetalert2/sweetalert2.all.min.js', false);

        $js = file_get_contents(public_path('app/js/admin.js'));
        $this->assertStringContainsString("n\\'est pas libre pour cette arrivée", $js);
        $this->assertStringContainsString("title: title || 'Chambre indisponible'", $js);
        $this->assertStringContainsString('text: text, // plain text, never HTML', $js); // no HTML injection
        $this->assertStringContainsString('if (text === lastAlert', $js);                // not twice in a row
    }

    public function test_the_form_puts_room_and_type_on_the_same_row_from_tablets_up(): void
    {
        $this->room('1');

        // The mode first; then side by side from 576 px (col-sm-6), stacked on phones (client request, 2026-11-28).
        $this->get(route('admin.reservations.create'))->assertOk()
            ->assertSeeInOrder(['Mode', '<div class="col-12 col-sm-6">', 'for="room_id">Chambre<', 'data-room-hint', '<div class="col-12 col-sm-6">', 'for="booking_room_type_name">Type de chambre<'], false);
    }

    public function test_a_form_sent_back_keeps_the_chosen_room(): void
    {
        $room = $this->room('1');

        $this->from(route('admin.reservations.create'))->post(route('admin.reservations.store'), [
            'room_id' => $room->id, 'pricing_mode' => 'nuitee', 'duration' => 1, 'adults' => 1, 'children' => 0,
            'status' => 'confirmee', 'arrival_date' => '2026-11-20', 'arrival_time' => '22:00',
        ])->assertSessionHasErrors('new_phone');

        $this->get(route('admin.reservations.create'))->assertOk()->assertSee('data-old-room="'.$room->id.'"', false);
    }
}
