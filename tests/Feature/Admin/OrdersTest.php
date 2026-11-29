<?php

namespace Tests\Feature\Admin;

use App\Enums\Department;
use App\Enums\InvoiceStatus;
use App\Enums\ReservationStatus;
use App\Enums\RoomStatus;
use App\Models\CatalogItem;
use App\Models\DutyShift;
use App\Models\OrderTab;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Sale;
use App\Models\TabOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Customers' orders at the restaurant and the bar (client request, 2026-11-28): a waitress opens a
 * note (free name), adds rounds (food and drinks), marks them served, cashes before or after, the
 * customer may order again after paying; closed once served and settled.
 */
class OrdersTest extends TestCase
{
    use RefreshDatabase;

    private User $waiter;

    private CatalogItem $dish;

    private CatalogItem $beer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hotel.services' => 'restauration,bar', 'hotel.orders' => '1']); // the option is on (OrdersOptionTest)
        $this->travelTo('2026-11-28 20:00:00');
        $this->waiter = User::factory()->create(['name' => 'Mariam Serveuse', 'role_id' => Role::query()->where('slug', 'serveur')->value('id')]);
        $this->dish = $this->item(Department::Restauration, 'Poulet braisé', 6000);
        $this->beer = $this->item(Department::Bar, 'Bière Flag', 1500);
    }

    private function item(Department $department, string $name, int $price): CatalogItem
    {
        $item = new CatalogItem(['name' => $name, 'price' => $price, 'is_active' => true]);
        $item->forceFill(['department' => $department])->save();

        return $item;
    }

    private function openTab(string $label = 'Table 4', array $extra = []): OrderTab
    {
        $this->actingAs($this->waiter)->post(route('admin.orders.store'), ['label' => $label, ...$extra])->assertSessionHasNoErrors();

        return OrderTab::query()->latest('id')->firstOrFail();
    }

    private function order(OrderTab $tab, array $items)
    {
        return $this->actingAs($this->waiter)->post(route('admin.orders.add', $tab), ['items' => $items]);
    }

    public function test_the_waitress_lands_on_her_orders(): void
    {
        $this->actingAs($this->waiter)->get('/admin')->assertRedirect(route('admin.orders.index'));
        $this->get(route('admin.orders.index'))->assertOk()
            ->assertSee('Nouvelle note')->assertSee('Aucune note en cours')
            ->assertSee(route('admin.orders.index'), false); // « Commandes » in the navigation
        // Only her screens: no rooms, no sales lists.
        $this->get(route('admin.rooms.board'))->assertForbidden();
        $this->get(route('admin.sales.index', 'restauration'))->assertForbidden();
    }

    public function test_a_note_with_food_and_drinks_makes_one_sale_per_service(): void
    {
        $tab = $this->openTab('Table 4');
        $this->order($tab, [$this->dish->id => 2, $this->beer->id => 3])->assertSessionHasNoErrors()->assertRedirect(route('admin.orders.show', $tab));

        $sales = Sale::query()->orderBy('department')->get();
        $this->assertSame(['bar', 'restauration'], $sales->map(fn ($s) => $s->department->value)->all());
        $this->assertSame(['4500.00', '12000.00'], $sales->map(fn ($s) => (string) $s->total_amount)->all());
        $this->assertSame(['Table 4', 'Table 4'], $sales->pluck('label')->all());
        $this->assertSame(['total' => 16500.0, 'paid' => 0.0, 'charged' => 0.0, 'remaining' => 16500.0, 'toServe' => 1], $tab->figures());

        $this->get(route('admin.orders.show', $tab))->assertOk()
            ->assertSeeInOrder(['Commande 1', 'À servir', '2 ×', 'Poulet braisé', '3 ×', 'Bière Flag', 'Servie'], false);
        $this->get(route('admin.orders.index'))->assertSeeInOrder(['Table 4', '16 500 F', '1 à servir', 'Reste 16 500 F']);
    }

    public function test_cashing_before_and_after_serving_and_ordering_again(): void
    {
        $reception = User::factory()->reception()->create();
        DutyShift::create(['user_id' => $reception->id, 'started_at' => now()->subHours(3), 'ended_at' => null]);
        $tab = $this->openTab();
        $this->order($tab, [$this->dish->id => 2, $this->beer->id => 3]); // 12 000 + 4 500

        // Paid before being served, in two times; the change comes back once.
        $this->post(route('admin.orders.settle', $tab), ['payments' => [['method' => 'especes', 'amount' => '10 000', 'received' => '10 000']]])
            ->assertSessionHasNoErrors();
        $this->post(route('admin.orders.settle', $tab), ['payments' => [['method' => 'especes', 'amount' => 2000, 'received' => 5000], ['method' => 'wave', 'amount' => 4500]]])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Encaissé : 6 500 FCFA. Monnaie à rendre : 3 000 FCFA.');
        $this->assertSame(0.0, $tab->figures()['remaining']);
        $this->assertTrue(Sale::query()->get()->every(fn ($s) => $s->invoice->fresh()->status === InvoiceStatus::Payee));
        $this->assertEquals(3000.0, (float) Payment::query()->sum('change_given')); // the change given back once
        // The waitress keeps her own till (not the receptionist on duty's).
        $this->assertSame([$this->waiter->id], Payment::query()->distinct()->pluck('attributed_to')->all());

        // Served, then the customer orders again: the note owes the new round.
        $first = TabOrder::query()->sole();
        $this->post(route('admin.orders.serve', [$tab, $first]))->assertSessionHasNoErrors();
        $this->order($tab, [$this->beer->id => 2])->assertSessionHasNoErrors();
        $this->assertSame(['total' => 19500.0, 'paid' => 16500.0, 'charged' => 0.0, 'remaining' => 3000.0, 'toServe' => 1], $tab->figures());

        // Not closed while a round is to serve or something is due.
        $this->post(route('admin.orders.close', $tab))->assertSessionHasErrors('tab');
        $this->post(route('admin.orders.serve', [$tab, TabOrder::query()->latest('id')->first()]));
        $this->post(route('admin.orders.close', $tab))->assertSessionHasErrors('tab');
        $this->post(route('admin.orders.settle', $tab), ['payments' => [['method' => 'orange_money', 'amount' => 3000]]])->assertSessionHasNoErrors();
        $this->post(route('admin.orders.close', $tab))->assertSessionHasNoErrors()->assertRedirect(route('admin.orders.index'));
        $this->assertSame(OrderTab::STATUS_CLOSED, $tab->fresh()->status);
        $this->order($tab, [$this->beer->id => 1])->assertSessionHasErrors('items'); // closed

        $this->get(route('admin.orders.index', ['onglet' => 'fermees']))->assertSee('Table 4')->assertSee('Réglée');
    }

    public function test_never_more_than_what_is_due(): void
    {
        $tab = $this->openTab();
        $this->order($tab, [$this->beer->id => 2]); // 3 000

        $this->post(route('admin.orders.settle', $tab), ['payments' => [['method' => 'wave', 'amount' => 5000]]])->assertSessionHasErrors('payments');
        $this->assertSame(0, Payment::count());
    }

    public function test_a_round_not_served_can_be_cancelled(): void
    {
        $tab = $this->openTab();
        $this->order($tab, [$this->dish->id => 1, $this->beer->id => 1]);
        $round = TabOrder::query()->sole();

        $this->post(route('admin.orders.cancel', [$tab, $round]))->assertSessionHasNoErrors();
        $this->assertSame(TabOrder::STATUS_CANCELLED, $round->fresh()->status);
        $this->assertTrue(Sale::query()->get()->every(fn ($s) => $s->isCancelled()));
        $this->assertSame(['total' => 0.0, 'paid' => 0.0, 'charged' => 0.0, 'remaining' => 0.0, 'toServe' => 0], $tab->figures());

        // A served round can't be cancelled.
        $this->order($tab, [$this->beer->id => 1]);
        $served = TabOrder::query()->latest('id')->first();
        $this->post(route('admin.orders.serve', [$tab, $served]));
        $this->post(route('admin.orders.cancel', [$tab, $served]))->assertSessionHasErrors('order');
    }

    public function test_a_hotel_guests_note_goes_on_the_room(): void
    {
        $room = Room::factory()->create(['number' => '102', 'room_type_id' => RoomType::factory()->create()->id, 'status' => RoomStatus::Disponible]);
        $stay = Reservation::factory()->create(['room_id' => $room->id, 'pricing_mode' => 'heure', 'unit_rate' => 5000,
            'check_in' => now()->subHour(), 'duration' => 3, 'status' => 'confirmee', 'origin' => Reservation::ORIGIN_AFFECTATION]);
        $stay->update(['status' => ReservationStatus::Enregistree]);

        $tab = $this->openTab('Mme Bamba');
        $this->order($tab, [$this->dish->id => 1]);
        $this->post(route('admin.orders.room', $tab), ['reservation_id' => $stay->id])->assertSessionHasNoErrors();
        $this->order($tab, [$this->beer->id => 2]); // later rounds follow the note

        $this->assertSame([$stay->id, $stay->id], Sale::query()->pluck('reservation_id')->all());
        $this->assertSame(['total' => 9000.0, 'paid' => 0.0, 'charged' => 9000.0, 'remaining' => 0.0, 'toServe' => 2], $tab->figures());
        $this->assertSame(9000.0, Sale::dueOnStay($stay));
        foreach (TabOrder::all() as $round) {
            $this->post(route('admin.orders.serve', [$tab, $round]));
        }
        $this->post(route('admin.orders.close', $tab))->assertSessionHasNoErrors(); // settled with the stay
    }

    public function test_who_may_use_the_orders(): void
    {
        $this->actingAs(User::factory()->reception()->create())->get(route('admin.orders.index'))->assertOk(); // the réception too
        $this->actingAs(User::factory()->withoutRole()->create())->get(route('admin.orders.index'))->assertForbidden();

        // Without restaurant nor bar offered, no note can be opened.
        config(['hotel.services' => 'plage_piscine']);
        $this->actingAs($this->waiter)->get(route('admin.orders.index'))->assertOk()->assertSee("La prise de commandes n'est pas activée pour cet hôtel", false);
        $this->post(route('admin.orders.store'), ['label' => 'Table 1'])->assertNotFound();
    }
}
