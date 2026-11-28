<?php

namespace Tests\Feature\Admin;

use App\Enums\Department;
use App\Enums\ReservationStatus;
use App\Enums\RoomStatus;
use App\Models\CatalogItem;
use App\Models\Guest;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Sale;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Free-text search on each service (client request, 2026-11-28): the sales of the restaurant, the
 * bar, the beach & pool (over every day), the venue bookings (within the tab), and the instant
 * filter of the catalogue on « Nouvelle vente ».
 */
class ServiceSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $reception;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hotel.services' => 'restauration,bar,plage_piscine,evenements']);
        $this->travelTo('2026-11-28 12:00:00');
        $this->reception = User::factory()->reception()->create(['name' => 'Aïcha Koné']);
    }

    private function item(Department $department, string $name, int $price): CatalogItem
    {
        $item = new CatalogItem(['name' => $name, 'price' => $price, 'is_active' => true]);
        $item->forceFill(['department' => $department])->save();

        return $item;
    }

    /** @return list<string> the labels of the sales listed */
    private function found(string $service, string $q, array $extra = []): array
    {
        return $this->actingAs($this->reception)->get(route('admin.sales.index', [$service, 'q' => $q, ...$extra]))->assertOk()
            ->viewData('sales')->getCollection()->pluck('label')->all();
    }

    public function test_a_services_sales_are_searched_over_every_day(): void
    {
        $dish = $this->item(Department::Restauration, 'Poulet braisé', 6000);
        $kedjenou = $this->item(Department::Restauration, 'Kedjenou de poulet', 6500);
        $beer = $this->item(Department::Bar, 'Bière Flag', 1500);
        $guest = Guest::factory()->create(['first_name' => 'Fatou', 'last_name' => 'Bamba']);
        $room = Room::factory()->create(['number' => '102', 'room_type_id' => RoomType::factory()->create()->id, 'status' => RoomStatus::Disponible]);
        $stay = Reservation::factory()->create(['room_id' => $room->id, 'guest_id' => $guest->id, 'pricing_mode' => 'heure', 'unit_rate' => 5000,
            'check_in' => now()->subHour(), 'duration' => 3, 'status' => 'confirmee', 'origin' => Reservation::ORIGIN_AFFECTATION]);
        $stay->update(['status' => ReservationStatus::Enregistree]);

        $this->actingAs($this->reception);
        $this->travelTo('2026-11-20 13:00:00');
        $table4 = Sale::record(Department::Restauration, [$dish->id => 2], 'Table 4'); // another day
        $this->travelTo('2026-11-28 12:00:00');
        Sale::record(Department::Restauration, [$kedjenou->id => 1], 'Emporter M. Bakayoko');
        Sale::record(Department::Restauration, [$dish->id => 1], 'Chambre', $stay);
        Sale::record(Department::Bar, [$beer->id => 2], 'Table 4 bar');
        Sale::record(Department::Restauration, [$dish->id => 1], 'Table 9')->cancel(User::factory()->create(), 'Erreur');

        $this->assertSame(['Table 4'], $this->found('restauration', 'table 4')); // another day, and not the bar's
        $this->assertSame(['Table 4'], $this->found('restauration', $table4->invoice->number));
        $this->assertSame(['Emporter M. Bakayoko'], $this->found('restauration', 'kedjenou')); // an item sold
        $this->assertSame(['Chambre'], $this->found('restauration', '102')); // the room charged
        $this->assertSame(['Chambre'], $this->found('restauration', 'BAMBA')); // its guest
        $this->assertCount(3, $this->found('restauration', 'aïcha')); // who typed it (valid ones)
        $this->assertSame(['Table 4 bar'], $this->found('bar', 'table 4'));
        $this->assertSame([], $this->found('restauration', 'table 9')); // cancelled: not in « Validées »
        $this->assertSame(['Table 9'], $this->found('restauration', 'table 9', ['statut' => 'annulee']));

        $this->get(route('admin.sales.index', ['restauration', 'q' => 'introuvable']))
            ->assertSee('Aucune vente ne correspond à « introuvable »', false)
            ->assertSee('toutes journées confondues');
    }

    public function test_the_venue_bookings_are_searched_within_the_tab(): void
    {
        $hall = Venue::create(['name' => 'Salle Baobab', 'capacity' => 80, 'half_day_rate' => 100000, 'day_rate' => 180000]);
        $small = Venue::create(['name' => 'Salle Kapok', 'capacity' => 20, 'half_day_rate' => 35000, 'day_rate' => 60000]);
        $book = fn (Venue $venue, string $day, string $client, ?string $org, string $phone) => VenueBooking::book(['venue_id' => $venue->id,
            'start_at' => Carbon::parse($day.' 08:00'), 'end_at' => Carbon::parse($day.' 13:00'), 'formula' => VenueBooking::FORMULA_HALF,
            'participants' => 10, 'client_name' => $client, 'client_phone' => $phone, 'organization' => $org, 'title' => 'Séminaire',
            'status' => VenueBooking::STATUS_CONFIRMED, 'quantities' => [], 'discount' => '0'], $this->reception);
        $book($hall, '2026-12-02', 'Mme Yao', 'Orange CI', '07 48 22 19 03');
        $book($small, '2026-12-05', 'M. Traoré', null, '0505050505');
        $this->travelTo('2026-11-10 12:00:00');
        $book($hall, '2026-11-15', 'Mme Yao', 'Orange CI', '0748221903'); // will be past
        $this->travelTo('2026-11-28 12:00:00');

        $this->actingAs($this->reception);
        $clients = fn (array $query) => $this->get(route('admin.events.index', $query))->assertOk()->viewData('bookings')->getCollection()->pluck('client_name')->all();

        $this->assertSame(['Mme Yao'], $clients(['q' => 'orange'])); // upcoming tab only
        $this->assertSame(['Mme Yao'], $clients(['q' => '0748221903'])); // phone typed without spaces
        $this->assertSame(['M. Traoré'], $clients(['q' => 'kapok']));
        $this->assertSame(['Mme Yao'], $clients(['q' => 'yao', 'onglet' => 'passees']));
        $this->get(route('admin.events.index', ['q' => 'introuvable']))->assertSee('Aucune réservation ne correspond à « introuvable » dans cet onglet.', false);
    }

    public function test_the_sale_form_has_an_instant_filter_of_the_catalogue(): void
    {
        $this->item(Department::Bar, 'Jus de bissap', 1000);

        $this->actingAs($this->reception)->get(route('admin.sales.create', 'bar'))->assertOk()
            ->assertSee('data-sale-filter-input', false)
            ->assertSee('data-sale-filter-empty', false);
        $this->assertStringContainsString("document.querySelectorAll('[data-sale-filter-input]')", file_get_contents(public_path('app/js/admin.js')));
    }
}
