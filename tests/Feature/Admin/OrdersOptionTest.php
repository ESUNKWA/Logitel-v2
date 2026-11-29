<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\OrderTab;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * « Commandes » is an option each hotel ticks (client request, 2026-11-29): off by default; on,
 * it needs the restaurant or the bar; never switched off while notes are open; off, its menus are
 * hidden, its actions blocked, the waitress role not offered and a waitress told why.
 */
class OrdersOptionTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hotel.services' => 'restauration,bar']);
        $this->manager = User::factory()->create();
    }

    private function hotelInfo(array $services, bool $orders): array
    {
        return ['hotel_name' => 'Hôtel Evasion', 'hotel_phone' => '+225 07 11 22 33 44', 'services' => $services, 'orders' => $orders ? '1' : '0'];
    }

    private function waiter(): User
    {
        return User::factory()->create(['role_id' => Role::query()->where('slug', 'serveur')->value('id')]);
    }

    public function test_it_is_off_by_default_and_then_hidden_and_blocked(): void
    {
        $this->assertFalse(OrderTab::enabled());
        $tab = OrderTab::open('Table 1', $this->manager);

        $this->actingAs(User::factory()->reception()->simpleUi()->create())->get('/admin')->assertOk()
            ->assertDontSee(route('admin.orders.index'), false); // no « Commandes » in the menus
        $this->get(route('admin.orders.index'))->assertOk()->assertSee("La prise de commandes n'est pas activée pour cet hôtel", false);
        $this->get(route('admin.orders.show', $tab))->assertNotFound();
        $this->post(route('admin.orders.store'), ['label' => 'Table 2'])->assertNotFound();
        $this->post(route('admin.orders.close', $tab))->assertNotFound();

        // A waitress logging in is told why.
        $this->actingAs($this->waiter())->get('/admin')->assertRedirect(route('admin.orders.index'));
        $this->get(route('admin.orders.index'))->assertOk()->assertSee('adressez-vous au gérant');

        // The manager is shown where to switch it on; the waitress role isn't offered.
        $this->actingAs($this->manager)->get(route('admin.orders.index'))->assertSee(route('admin.hotel.edit').'#services', false);
        $this->get(route('admin.users.create'))->assertOk()->assertDontSee('Serveur / Serveuse');
        $this->get(route('admin.hotel.edit'))->assertOk()->assertSee('Prise de commandes au restaurant et au bar')
            ->assertDontSee('id="option-orders" checked', false);
    }

    public function test_the_manager_switches_it_on(): void
    {
        $this->actingAs($this->manager)->put(route('admin.hotel.update'), $this->hotelInfo(['restauration', 'bar'], true))->assertSessionHasNoErrors();

        $this->assertSame('1', DB::table('settings')->where('key', 'hotel_orders')->value('value'));
        $this->assertTrue(OrderTab::enabled());
        $this->assertTrue(ActivityLog::query()->where('action', 'settings.hotel')->where('changes', 'like', '%Prise de commandes%')->exists());
        $this->get(route('admin.hotel.edit'))->assertSee('id="option-orders" checked', false);
        $this->get(route('admin.users.create'))->assertSee('Serveur / Serveuse');
        $this->get(route('admin.orders.index'))->assertOk()->assertSee('Nouvelle note');
        $this->get('/admin')->assertSee(route('admin.orders.index'), false);
    }

    public function test_it_needs_the_restaurant_or_the_bar(): void
    {
        $this->actingAs($this->manager)->put(route('admin.hotel.update'), $this->hotelInfo(['plage_piscine'], true))->assertSessionHasErrors('orders');
        $this->assertNull(DB::table('settings')->where('key', 'hotel_orders')->value('value'));

        // The bar alone is enough.
        $this->put(route('admin.hotel.update'), $this->hotelInfo(['bar'], true))->assertSessionHasNoErrors();
        $this->assertTrue(OrderTab::enabled());
    }

    public function test_it_is_not_switched_off_while_notes_are_open(): void
    {
        $this->actingAs($this->manager)->put(route('admin.hotel.update'), $this->hotelInfo(['restauration', 'bar'], true));
        $tab = OrderTab::open('Table 4', $this->manager);

        $this->put(route('admin.hotel.update'), $this->hotelInfo(['restauration', 'bar'], false))
            ->assertSessionHasErrors(['orders' => '1 note est encore ouverte dans « Commandes » : fermez-la avant de désactiver la prise de commandes.']);
        // Unticking the restaurant and the bar would switch it off too.
        $this->put(route('admin.hotel.update'), $this->hotelInfo(['plage_piscine'], true))->assertSessionHasErrors('orders');
        $this->assertTrue(OrderTab::enabled());

        $tab->close($this->manager);
        $this->put(route('admin.hotel.update'), $this->hotelInfo(['restauration', 'bar'], false))->assertSessionHasNoErrors();
        $this->assertFalse(OrderTab::enabled());
        // Nothing deleted: the note is still there.
        $this->assertSame(1, OrderTab::count());
    }

    public function test_a_waitress_keeps_her_role_while_it_is_off(): void
    {
        $waiter = $this->waiter();

        $this->actingAs($this->manager)->get(route('admin.users.edit', $waiter))->assertOk()->assertSee('Serveur / Serveuse');
    }
}
