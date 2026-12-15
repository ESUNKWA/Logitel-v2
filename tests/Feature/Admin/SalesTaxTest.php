<?php

namespace Tests\Feature\Admin;

use App\Enums\Department;
use App\Enums\InvoiceStatus;
use App\Models\CatalogItem;
use App\Models\OrderTab;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Tax;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Taxes and fees, step 2 (client request, 2026-12-16): sales (restaurant, bar, beach & pool) and
 * meeting-room bookings. Taxes are added on top of the price, computed by the server only, kept by
 * the sale (a later change never moves an invoice), one « per invoice » amount per sale.
 */
class SalesTaxTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private CatalogItem $dish;

    private CatalogItem $beer;

    private CatalogItem $coffee;

    private Venue $hall;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hotel.services' => 'restauration,bar,plage_piscine,evenements', 'hotel.orders' => '1']);
        $this->travelTo('2026-12-16 10:00:00');
        $this->staff = User::factory()->create();
        $this->actingAs($this->staff);
        $this->dish = $this->item(Department::Restauration, 'Poulet braisé', 5000);
        $this->beer = $this->item(Department::Bar, 'Bière Flag', 1500);
        $this->coffee = $this->item(Department::Evenements, 'Pause-café', 2000);
        $this->hall = Venue::create(['name' => 'Salle Baobab', 'capacity' => 50, 'half_day_rate' => 100000, 'day_rate' => 180000]);
    }

    private function item(Department $department, string $name, int $price): CatalogItem
    {
        $item = new CatalogItem(['name' => $name, 'price' => $price, 'is_active' => true]);
        $item->forceFill(['department' => $department])->save();

        return $item;
    }

    private function tax(array $attributes): Tax
    {
        return Tax::create([
            'calculation' => Tax::PERCENT, 'base' => null, 'modes' => null, 'is_active' => true, 'position' => 0,
            ...$attributes,
        ]);
    }

    /** TVA 18 % on the restaurant and the bar, timbre 100 per invoice on the restaurant and the rooms. */
    private function usualTaxes(): void
    {
        $this->tax(['name' => 'TVA', 'value' => 18, 'departments' => ['restauration', 'bar', 'evenements'], 'position' => 1]);
        $this->tax(['name' => 'Timbre', 'calculation' => Tax::FIXED, 'base' => Tax::PER_INVOICE, 'value' => 100, 'departments' => ['restauration', 'evenements'], 'position' => 2]);
    }

    private function eventPayload(array $extra = []): array
    {
        return [
            'venue_id' => $this->hall->id, 'event_date' => '2026-12-22', 'start_time' => '08:00', 'end_time' => '13:00', 'formula' => 'demi_journee',
            'participants' => 30, 'client_name' => 'Kouamé Yao', 'client_phone' => '0707070707', 'organization' => 'ONG Espoir', 'title' => 'Séminaire',
            'status' => 'option', 'items' => [$this->coffee->id => 30],
            ...$extra,
        ];
    }

    public function test_a_restaurant_sale_adds_its_taxes_and_shows_them(): void
    {
        $this->usualTaxes();

        // 2 × 5 000 = 10 000 − 1 000 discount = 9 000 ; TVA 1 620 ; timbre 100 → 10 720.
        $sell = fn (int $amount) => $this->post(route('admin.sales.store', 'restauration'), [
            'items' => [$this->dish->id => 2], 'discount_amount' => '1 000', 'payments' => [['method' => 'wave', 'amount' => $amount]],
        ]);
        $sell(10721)->assertSessionHasErrors('payments');
        $this->assertSame(0, Sale::count());
        $sell(10720)->assertSessionHasNoErrors();

        $sale = Sale::sole();
        $this->assertSame(['10000.00', '1000.00', '1720.00', '10720.00'], [(string) $sale->subtotal, (string) $sale->discount_amount, (string) $sale->tax_amount, (string) $sale->total_amount]);
        $this->assertSame('9000.00', $sale->netAmount());
        $this->assertSame(['TVA', 'Timbre'], array_column($sale->tax_rules, 'name'));
        $invoice = $sale->invoice;
        $this->assertSame(['10720.00', '1720.00'], [(string) $invoice->amount, (string) $invoice->tax_amount]);
        $this->assertSame(['1620.00', '100.00'], array_column($invoice->tax_lines, 'amount'));
        $this->assertSame(InvoiceStatus::Payee, $invoice->status);

        $this->get(route('admin.sales.show', ['restauration', $sale]))->assertOk()
            ->assertSeeInOrder(['Remise', 'TVA (18 %)', '+ 1 620 F', 'Timbre', '+ 100 F', 'Total', '10 720 F']);
        $this->get(route('admin.sales.receipt', ['restauration', $sale]))->assertOk()
            ->assertSeeInOrder(['Montant hors taxes', '9 000', 'TVA (18 %)', '1 620', 'TOTAL', '10 720']);
        $this->get(route('admin.invoices.show', $invoice))->assertOk()->assertSee('TVA (18 %)');
        $this->get(route('admin.sales.create', 'restauration'))->assertOk()->assertSee('data-tax-rules=', false)->assertSee('data-department="restauration"', false);
    }

    public function test_each_service_takes_its_own_taxes_and_a_free_sale_none(): void
    {
        $this->usualTaxes();
        $pool = $this->item(Department::PlagePiscine, 'Entrée enfant', 0);

        // Pool: no tax configured → unchanged.
        $this->post(route('admin.sales.store', 'plage-piscine'), ['items' => [$pool->id => 2]])->assertSessionHasNoErrors();
        $sale = Sale::sole();
        $this->assertSame(['0.00', '0.00'], [(string) $sale->total_amount, (string) $sale->tax_amount]);
        $this->assertNull($sale->invoice->tax_lines);

        // A 0 F restaurant sale: no timbre either.
        $free = $this->item(Department::Restauration, 'Eau offerte', 0);
        $this->post(route('admin.sales.store', 'restauration'), ['items' => [$free->id => 1]])->assertSessionHasNoErrors();
        $this->assertSame('0.00', (string) Sale::query()->latest('id')->first()->total_amount);
    }

    public function test_an_order_round_makes_one_taxed_sale_per_service(): void
    {
        $this->usualTaxes();
        $waiter = User::factory()->create(['role_id' => Role::query()->where('slug', 'serveur')->value('id')]);
        $this->actingAs($waiter)->post(route('admin.orders.store'), ['label' => 'Table 4'])->assertSessionHasNoErrors();
        $tab = OrderTab::query()->sole();

        $this->post(route('admin.orders.add', $tab), ['items' => [$this->dish->id => 1, $this->beer->id => 2]])->assertSessionHasNoErrors();

        // Restaurant 5 000 + 900 + 100 = 6 000 ; bar 3 000 + 540 (no timbre) = 3 540.
        $sales = Sale::query()->orderBy('department')->get()->keyBy(fn ($s) => $s->department->value);
        $this->assertSame('3540.00', (string) $sales['bar']->total_amount);
        $this->assertSame('6000.00', (string) $sales['restauration']->total_amount);
        $this->assertSame(9540.0, $tab->figures()['total']);
    }

    public function test_a_room_booking_is_taxed_and_keeps_its_taxes_when_changed(): void
    {
        $this->usualTaxes();

        // 100 000 + 30 × 2 000 = 160 000 ; TVA 28 800 ; timbre 100 → 188 900. Deposit above: refused.
        $this->post(route('admin.events.store'), $this->eventPayload(['payments' => [['method' => 'wave', 'amount' => 188901]]]))
            ->assertSessionHasErrors('payments');
        $this->post(route('admin.events.store'), $this->eventPayload(['payments' => [['method' => 'wave', 'amount' => 50000]]]))
            ->assertSessionHasNoErrors();
        $booking = VenueBooking::sole();
        $this->assertSame(['28900.00', '188900.00'], [(string) $booking->sale->tax_amount, (string) $booking->sale->total_amount]);

        $this->get(route('admin.events.show', $booking))->assertOk()->assertSeeInOrder(['TVA (18 %)', '+ 28 800 F', 'Total', '188 900 F']);
        $this->get(route('admin.events.document', $booking))->assertOk()->assertSeeInOrder(['Montant hors taxes', '160 000', 'TVA (18 %)', '28 800', 'TOTAL']);

        // The TVA becomes 20 %: the booking changed afterwards keeps its 18 %.
        Tax::query()->where('name', 'TVA')->update(['value' => 20]);
        $this->put(route('admin.events.update', $booking), $this->eventPayload(['participants' => 40, 'items' => [$this->coffee->id => 40]]))->assertSessionHasNoErrors();
        // 100 000 + 80 000 = 180 000 ; 18 % = 32 400 ; timbre 100 → 212 500.
        $sale = $booking->sale->fresh();
        $this->assertSame(['32500.00', '212500.00'], [(string) $sale->tax_amount, (string) $sale->total_amount]);
        $this->assertSame(['212500.00', '32500.00'], [(string) $sale->invoice->amount, (string) $sale->invoice->tax_amount]);
        $this->assertSame('32400.00', $sale->invoice->tax_lines[0]['amount']);
    }

    public function test_sales_taxes_are_configured_for_offered_services_only(): void
    {
        $base = ['name' => 'TVA resto', 'calculation' => 'pourcentage', 'value' => 18, 'is_active' => 1];
        $this->post(route('admin.taxes.store'), $base + ['departments' => ['restauration', 'bar']])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame(['restauration', 'bar'], Tax::sole()->departments);

        // A unit base only makes sense for accommodation.
        $this->post(route('admin.taxes.store'), ['name' => 'Par unité', 'calculation' => 'montant', 'base' => 'unite', 'value' => 100, 'departments' => ['restauration'], 'is_active' => 1])
            ->assertSessionHasErrors('base');
        // A service the hotel doesn't offer is refused.
        config(['hotel.services' => 'restauration']);
        $this->post(route('admin.taxes.store'), $base + ['name' => 'Piscine', 'departments' => ['plage_piscine']])->assertSessionHasErrors('departments.0');
        $this->assertSame(1, Tax::count());
    }

    public function test_a_tax_billed_on_a_sale_is_never_deleted(): void
    {
        $tax = $this->tax(['name' => 'TVA', 'value' => 18, 'departments' => ['restauration']]);
        $this->post(route('admin.sales.store', 'restauration'), ['items' => [$this->dish->id => 1]])->assertSessionHasNoErrors();

        $this->delete(route('admin.taxes.destroy', $tax))->assertSessionHasErrors('tax');
        $this->assertNotNull($tax->fresh());
    }

    public function test_without_taxes_sales_are_unchanged(): void
    {
        $this->post(route('admin.sales.store', 'restauration'), ['items' => [$this->dish->id => 2], 'payments' => [['method' => 'wave', 'amount' => 10000]]])
            ->assertSessionHasNoErrors();
        $sale = Sale::sole();
        $this->assertSame(['10000.00', '0.00'], [(string) $sale->total_amount, (string) $sale->tax_amount]);
        $this->assertNull($sale->tax_rules);
        $this->get(route('admin.sales.receipt', ['restauration', $sale]))->assertOk()->assertDontSee('Montant hors taxes');
    }
}
