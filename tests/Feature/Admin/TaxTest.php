<?php

namespace Tests\Feature\Admin;

use App\Enums\InvoiceStatus;
use App\Enums\PricingMode;
use App\Enums\RoomStatus;
use App\Models\ActivityLog;
use App\Models\Guest;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tax;
use App\Models\User;
use App\Support\GroupBooking;
use App\Support\Taxes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Taxes and fees (client request, 2026-12-16), step 1 — accommodation: configured by the manager,
 * added on top of the price (percentage after discount, fixed amount per invoice / per unit / per
 * person and per unit), snapshotted per file so an invoice never changes afterwards.
 */
class TaxTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-16 10:00:00');
        // Fixed rates: 5 000 / hour, 25 000 / night.
        $type = RoomType::factory()->create(['name' => 'Confort', 'hourly_rate' => 5000, 'night_rate' => 25000]);
        $this->room = Room::factory()->create(['number' => '101', 'room_type_id' => $type->id, 'status' => RoomStatus::Disponible]);
        $this->staff = User::factory()->create();
        $this->actingAs($this->staff);
    }

    private function tax(array $attributes): Tax
    {
        return Tax::create([
            'calculation' => Tax::PERCENT, 'base' => null, 'departments' => ['hebergement'], 'modes' => null, 'is_active' => true, 'position' => 0,
            ...$attributes,
        ]);
    }

    /** TVA 18 % (every formula), taxe de séjour 500 per person and per night (nuitée only), timbre 100 per invoice. */
    private function usualTaxes(): void
    {
        $this->tax(['name' => 'TVA', 'value' => 18, 'position' => 1]);
        $this->tax(['name' => 'Taxe de séjour', 'calculation' => Tax::FIXED, 'base' => Tax::PER_PERSON_UNIT, 'value' => 500, 'modes' => ['nuitee'], 'position' => 2]);
        $this->tax(['name' => 'Timbre', 'calculation' => Tax::FIXED, 'base' => Tax::PER_INVOICE, 'value' => 100, 'position' => 3]);
    }

    private function assign(array $data)
    {
        return $this->post("/admin/rooms/{$this->room->id}/assign", [
            'pricing_mode' => 'heure', 'duration' => 3, 'adults' => 2, 'children' => 0, ...$data,
        ]);
    }

    public function test_the_engine_computes_every_base(): void
    {
        $rules = [
            ['id' => 1, 'name' => 'TVA', 'calculation' => Tax::PERCENT, 'value' => '18.00', 'base' => null],
            ['id' => 2, 'name' => 'Séjour', 'calculation' => Tax::FIXED, 'value' => '500.00', 'base' => Tax::PER_PERSON_UNIT],
            ['id' => 3, 'name' => 'Nuit', 'calculation' => Tax::FIXED, 'value' => '200.00', 'base' => Tax::PER_UNIT],
            ['id' => 4, 'name' => 'Timbre', 'calculation' => Tax::FIXED, 'value' => '100.00', 'base' => Tax::PER_INVOICE],
            ['id' => 5, 'name' => 'Arrondi', 'calculation' => Tax::PERCENT, 'value' => '2.5', 'base' => null],
        ];
        $lines = Taxes::lines($rules, '10001', 2, 3);

        $this->assertSame(['1800.00', '3000.00', '400.00', '100.00', '250.00'], array_column($lines, 'amount')); // 18 % of 10 001 = 1 800.18 → 1 800 ; 2.5 % = 250.03 → 250
        $this->assertSame('5550.00', Taxes::total($lines));
        $this->assertSame('Séjour (500 × 6)', Taxes::lineLabel($lines[1]));
        $this->assertSame('TVA (18 %)', Taxes::lineLabel($lines[0]));
        $this->assertSame('0.00', Taxes::amount(null, '10000'));
    }

    public function test_an_affectation_pays_its_taxes_in_full_and_shows_them(): void
    {
        $this->usualTaxes();

        // 3 h × 5 000 = 15 000 ; TVA 2 700 ; timbre 100 ; no taxe de séjour (passage) → 17 800.
        $this->assign(['payments' => [['method' => 'wave', 'amount' => 15000]]])->assertSessionHasErrors('payments');
        $this->assertSame(0, Reservation::count());

        $this->assign(['payments' => [['method' => 'wave', 'amount' => 17800]]])->assertSessionHasNoErrors();
        $stay = Reservation::sole();
        $this->assertSame('2800.00', (string) $stay->tax_amount);
        $this->assertSame('17800.00', (string) $stay->total_amount);
        $this->assertSame('15000.00', $stay->netAmount());
        $this->assertSame('17800.00', (string) $stay->invoice->amount);
        $this->assertSame('2800.00', (string) $stay->invoice->tax_amount);
        $this->assertSame(['TVA', 'Timbre'], array_column($stay->invoice->tax_lines, 'name'));
        $this->assertSame(InvoiceStatus::Payee, $stay->invoice->status);

        $this->get(route('admin.receipts.show', $stay))->assertOk()
            ->assertSeeInOrder(['Montant hors taxes', '15 000', 'TVA (18 %)', '2 700', 'Timbre', '100', 'TOTAL', '17 800']);
        $this->get(route('admin.invoices.show', $stay->invoice))->assertOk()->assertSee('TVA (18 %)')->assertSee('+ 2 700 FCFA');
        $this->get(route('admin.affectations.show', $stay))->assertOk()->assertSee('dont taxes 2 800 FCFA');
    }

    public function test_percentages_apply_after_the_discount_and_fixed_amounts_never_shrink(): void
    {
        $this->usualTaxes();
        // 15 000 − 10 % = 13 500 ; TVA 2 430 ; timbre 100 → 16 030.
        $this->assign(['discount_type' => 'pourcentage', 'discount_value' => 10, 'payments' => [['method' => 'wave', 'amount' => 16030]]])->assertSessionHasNoErrors();
        $this->assertSame('16030.00', (string) Reservation::sole()->total_amount);
    }

    public function test_a_nuitee_booking_counts_people_and_nights_and_caps_the_deposit(): void
    {
        $this->usualTaxes();
        $book = fn (array $data) => $this->post('/admin/reservations', [
            'guest_id' => Guest::factory()->create()->id, 'room_id' => $this->room->id, 'pricing_mode' => 'nuitee',
            'check_in' => '2026-12-20', 'duration' => 2, 'adults' => 2, 'children' => 1, 'status' => 'confirmee', ...$data,
        ]);

        // 2 × 25 000 = 50 000 ; TVA 9 000 ; séjour 500 × 2 nights × 3 people = 3 000 ; timbre 100 → 62 100.
        $book(['payments' => [['method' => 'wave', 'amount' => 62101]]])->assertSessionHasErrors('payments');
        $book(['payments' => [['method' => 'wave', 'amount' => 62100]]])->assertSessionHasNoErrors();

        $booking = Reservation::sole();
        $this->assertSame('62100.00', (string) $booking->total_amount);
        $this->assertSame('12100.00', (string) $booking->tax_amount);
        $this->assertTrue($booking->is_guaranteed, 'Paid in full, taxes included.');
        $this->assertSame('Taxe de séjour (500 × 6)', Taxes::lineLabel($booking->invoice->tax_lines[1]));
    }

    public function test_an_invoice_never_changes_when_a_tax_is_changed_and_an_extension_keeps_the_files_taxes(): void
    {
        $this->usualTaxes();
        $this->assign(['payments' => [['method' => 'wave', 'amount' => 17800]]])->assertSessionHasNoErrors();
        $stay = Reservation::sole();

        Tax::where('name', 'TVA')->first()->update(['value' => 20]);
        Tax::where('name', 'Timbre')->first()->update(['is_active' => false]);
        $this->assertSame('17800.00', (string) $stay->invoice->fresh()->amount);

        // + 1 hour: 20 000 with the stay's own taxes (TVA 18 %, timbre) → 23 700.
        $this->post(route('admin.affectations.extend', $stay), ['extra' => 1])->assertSessionHasNoErrors();
        $stay->refresh();
        $this->assertSame('23700.00', (string) $stay->total_amount);
        $this->assertSame('23700.00', (string) $stay->invoice->amount);
        $this->assertSame('3700.00', (string) $stay->invoice->tax_amount);

        // A new file takes the taxes in force: TVA 20 %, no timbre (inactive) → 18 000.
        $other = Room::factory()->create(['number' => '102', 'room_type_id' => $this->room->room_type_id]);
        $this->post("/admin/rooms/{$other->id}/assign", ['pricing_mode' => 'heure', 'duration' => 3, 'adults' => 1, 'children' => 0,
            'payments' => [['method' => 'wave', 'amount' => 18000]]])->assertSessionHasNoErrors();
        $this->assertSame('18000.00', (string) Reservation::where('room_id', $other->id)->sole()->total_amount);
    }

    public function test_a_booking_keeps_its_taxes_unless_its_formula_changes(): void
    {
        $this->tax(['name' => 'TVA', 'value' => 18]);
        $booking = Reservation::factory()->create(['room_id' => $this->room->id, 'pricing_mode' => PricingMode::Nuitee, 'check_in' => Carbon::parse('2026-12-20'), 'duration' => 1, 'unit_rate' => 25000, 'status' => 'confirmee', 'adults' => 1, 'children' => 0]);
        $this->assertSame('29500.00', (string) $booking->total_amount);

        Tax::query()->update(['value' => 10]);
        $booking->update(['duration' => 2]);
        $this->assertSame('59000.00', (string) $booking->fresh()->total_amount, 'Same formula: its own 18 %.');

        $booking->update(['pricing_mode' => PricingMode::Heure, 'duration' => 2, 'unit_rate' => 5000]);
        $this->assertSame('11000.00', (string) $booking->fresh()->total_amount, 'Formula changed before arrival: taxes in force (10 %).');
    }

    public function test_inactive_taxes_and_other_formulas_are_ignored(): void
    {
        $this->tax(['name' => 'TVA', 'value' => 18, 'is_active' => false]);
        $this->tax(['name' => 'Nuitée seulement', 'calculation' => Tax::FIXED, 'base' => Tax::PER_UNIT, 'value' => 1000, 'modes' => ['nuitee']]);

        $this->assign(['payments' => [['method' => 'wave', 'amount' => 15000]]])->assertSessionHasNoErrors();
        $stay = Reservation::sole();
        $this->assertSame('0.00', (string) $stay->tax_amount);
        $this->assertNull($stay->invoice->tax_lines);
    }

    public function test_a_group_total_includes_each_rooms_taxes(): void
    {
        $this->usualTaxes();
        Room::factory()->create(['number' => '102', 'room_type_id' => $this->room->room_type_id]);
        $company = Guest::factory()->create(['type' => Guest::TYPE_COMPANY, 'company_name' => 'Orange CI', 'first_name' => '', 'last_name' => '']);
        $lines = [['room_type_id' => $this->room->room_type_id, 'quantity' => 2, 'arrival' => Carbon::parse('2026-12-20 22:00'), 'duration' => 1]];

        $plan = GroupBooking::plan(PricingMode::Nuitee, $lines);
        $expected = GroupBooking::total($plan, null, PricingMode::Nuitee, 3);
        $group = GroupBooking::book(PricingMode::Nuitee, $lines, ['guest_id' => $company->id, 'expected_people' => 3, 'status' => 'confirmee'])['group'];

        // Room 1: 2 people → 25 000 + 4 500 + 1 000 + 100 ; room 2: 1 person → 25 000 + 4 500 + 500 + 100.
        $this->assertSame('60700.00', $expected);
        $this->assertSame(60700.0, (float) $group->reservations()->sum('total_amount'));
    }

    public function test_the_manager_configures_taxes(): void
    {
        $this->get(route('admin.taxes.index'))->assertOk()->assertSee('Aucune taxe');
        $this->get(route('admin.taxes.create'))->assertOk()->assertSee('name="calculation"', false);

        $this->post(route('admin.taxes.store'), [
            'name' => 'Taxe de séjour', 'description' => 'Reversée à la mairie', 'calculation' => 'montant', 'value' => '1 000', 'base' => 'personne_unite',
            'departments' => ['hebergement'], 'modes' => ['nuitee', 'sejour'], 'position' => 1, 'is_active' => 1,
        ])->assertRedirect(route('admin.taxes.index'))->assertSessionHasNoErrors();
        $tax = Tax::sole();
        $this->assertSame('1000.00', (string) $tax->value);
        $this->assertSame(['nuitee', 'sejour'], $tax->modes);
        $this->assertTrue(ActivityLog::query()->where('category', 'configuration')->where('description', 'like', '%Taxe de séjour%')->exists());

        $this->get(route('admin.taxes.index'))->assertOk()->assertSee('Taxe de séjour')->assertSee('1 000 FCFA par personne et par unité');

        // Every formula ticked = every formula; a percentage has no base.
        $all = array_map(fn ($m) => $m->value, PricingMode::cases());
        $this->put(route('admin.taxes.update', $tax), [
            'name' => 'TVA', 'calculation' => 'pourcentage', 'value' => '18,5', 'base' => 'facture', 'departments' => ['hebergement'], 'modes' => $all, 'is_active' => 0,
        ])->assertSessionHasNoErrors();
        $tax->refresh();
        $this->assertNull($tax->modes);
        $this->assertNull($tax->base);
        $this->assertSame('18.50', (string) $tax->value);
        $this->assertFalse($tax->is_active);
    }

    public function test_tax_validation(): void
    {
        $base = ['name' => 'X', 'calculation' => 'pourcentage', 'value' => 10, 'departments' => ['hebergement'], 'is_active' => 1];
        $this->post(route('admin.taxes.store'), ['value' => 101] + $base)->assertSessionHasErrors('value');
        $this->post(route('admin.taxes.store'), ['value' => 0] + $base)->assertSessionHasErrors('value');
        $this->post(route('admin.taxes.store'), ['value' => 'abc'] + $base)->assertSessionHasErrors('value');
        $this->post(route('admin.taxes.store'), ['calculation' => 'montant'] + $base)->assertSessionHasErrors('base');
        $this->post(route('admin.taxes.store'), ['calculation' => 'autre'] + $base)->assertSessionHasErrors('calculation');
        $this->post(route('admin.taxes.store'), ['departments' => ['restauration']] + $base)->assertSessionHasErrors('departments.0');
        $this->post(route('admin.taxes.store'), ['departments' => []] + $base)->assertSessionHasErrors('departments');
        $this->post(route('admin.taxes.store'), ['modes' => ['inconnu']] + $base)->assertSessionHasErrors('modes.0');
        $this->post(route('admin.taxes.store'), ['name' => str_repeat('a', 101)] + $base)->assertSessionHasErrors('name');
        $this->assertSame(0, Tax::count());

        $this->post(route('admin.taxes.store'), $base)->assertSessionHasNoErrors();
        $this->post(route('admin.taxes.store'), $base)->assertSessionHasErrors('name');
    }

    public function test_a_billed_tax_is_deactivated_never_deleted(): void
    {
        $used = $this->tax(['name' => 'TVA', 'value' => 18]);
        $unused = $this->tax(['name' => 'Ancienne', 'value' => 5, 'modes' => ['sejour']]);
        $this->assign(['payments' => [['method' => 'wave', 'amount' => 17700]]])->assertSessionHasNoErrors();

        $this->delete(route('admin.taxes.destroy', $used))->assertSessionHasErrors('tax');
        $this->assertNotNull($used->fresh());
        $this->delete(route('admin.taxes.destroy', $unused))->assertSessionHasNoErrors();
        $this->assertNull($unused->fresh());
    }

    public function test_only_the_permission_opens_the_configuration(): void
    {
        $reception = User::factory()->reception()->create();
        $this->actingAs($reception)->get(route('admin.taxes.index'))->assertForbidden();
        $this->actingAs($reception)->post(route('admin.taxes.store'), ['name' => 'X', 'calculation' => 'pourcentage', 'value' => 5, 'departments' => ['hebergement']])->assertForbidden();
        $this->assertSame(0, Tax::count());
        $this->actingAs($reception)->get(route('admin.dashboard'))->assertDontSee(route('admin.taxes.index'));
        $this->actingAs($this->staff)->get(route('admin.room-types.index'))->assertSee(route('admin.taxes.index'));
    }

    public function test_tax_names_are_escaped(): void
    {
        $this->tax(['name' => '<img src=x onerror=alert(1)>', 'value' => 10]);
        $this->assign(['payments' => [['method' => 'wave', 'amount' => 16500]]])->assertSessionHasNoErrors();
        $stay = Reservation::sole();

        $this->get(route('admin.taxes.index'))->assertOk()->assertDontSee('<img src=x', false);
        $this->get(route('admin.receipts.show', $stay))->assertOk()->assertDontSee('<img src=x', false);
        $this->get(route('admin.invoices.show', $stay->invoice))->assertOk()->assertDontSee('<img src=x', false);
        $this->get(route('admin.rooms.board'))->assertOk()->assertDontSee('<img src=x', false);
    }

    public function test_the_website_says_hors_taxes_only_when_accommodation_taxes_are_active(): void
    {
        // The booking form needs a published room whose type has a séjour rate.
        $this->room->roomType->update(['stay_rate' => 90000]);
        $this->room->forceFill(['is_published' => true])->save();
        $this->get('/reservation')->assertOk()->assertSee('Montant estimé')->assertDontSee('hors taxes');
        $this->tax(['name' => 'TVA', 'value' => 18]);
        $this->get('/reservation')->assertOk()->assertSee('hors taxes');
        $this->get('/demande/chambre/'.$this->room->id)->assertOk()->assertSee('hors taxes');
    }
}
