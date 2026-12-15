<?php

namespace Tests\Feature\Admin;

use App\Enums\Department;
use App\Enums\RoomStatus;
use App\Models\ActivityLog;
use App\Models\CatalogItem;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Sale;
use App\Models\Tax;
use App\Models\User;
use App\Support\TaxReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Taxes step 3 (client request, 2026-12-16): « Taxes collectées » — taxes billed (invoices issued
 * over the period, cancelled ones left out) and collected (share of the cash received, pro rata of
 * each invoice), per tax and per service, the taxed invoices and their CSV export. Read only.
 */
class TaxReportTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Room $room;

    private CatalogItem $dish;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hotel.services' => 'restauration']);
        $this->travelTo('2026-12-16 10:00:00');
        $type = RoomType::factory()->create(['name' => 'Confort', 'hourly_rate' => 5000]);
        $this->room = Room::factory()->create(['number' => '101', 'room_type_id' => $type->id, 'status' => RoomStatus::Disponible]);
        $this->manager = User::factory()->create();
        $this->actingAs($this->manager);
        $this->dish = new CatalogItem(['name' => 'Poulet braisé', 'price' => 5000, 'is_active' => true]);
        $this->dish->forceFill(['department' => Department::Restauration])->save();

        Tax::create(['name' => 'TVA', 'calculation' => Tax::PERCENT, 'value' => 18, 'base' => null, 'departments' => ['hebergement', 'restauration'], 'is_active' => true, 'position' => 1]);
        Tax::create(['name' => 'Timbre', 'calculation' => Tax::FIXED, 'value' => 100, 'base' => Tax::PER_INVOICE, 'departments' => ['hebergement', 'restauration'], 'is_active' => true, 'position' => 2]);
    }

    /**
     * Affectation 3 h × 5 000 = 15 000 + TVA 2 700 + timbre 100 = 17 800, paid in full.
     * Restaurant 2 × 5 000 = 10 000 + 1 800 + 100 = 11 900, 5 950 paid (half).
     * A cancelled restaurant sale (left out of the billed taxes).
     */
    private function activity(): Sale
    {
        $this->post("/admin/rooms/{$this->room->id}/assign", ['pricing_mode' => 'heure', 'duration' => 3, 'adults' => 1, 'children' => 0,
            'payments' => [['method' => 'wave', 'amount' => 17800]]])->assertSessionHasNoErrors();

        $sale = Sale::record(Department::Restauration, [$this->dish->id => 2], 'Table 4');
        $sale->invoice->settle([['method' => 'wave', 'amount' => 5950]], now());

        $cancelled = Sale::record(Department::Restauration, [$this->dish->id => 1], 'Erreur');
        $cancelled->cancel($this->manager, 'Saisie en double');

        return $sale;
    }

    public function test_billed_and_collected_taxes_per_tax_and_per_service(): void
    {
        $this->activity();

        $report = TaxReport::summary(now()->startOfMonth(), now());
        $this->assertSame(2, $report['invoices']);
        $this->assertSame(4700.0, $report['billed']);
        // Collected: 2 800 (paid in full) + half of 1 900.
        $this->assertEqualsWithDelta(3750.0, $report['collected'], 0.01);
        $this->assertSame(23750.0, $report['cash']);

        $taxes = collect($report['taxes'])->keyBy('label');
        $this->assertSame(['Timbre (100 F par facture)', 'TVA (18 %)'], $taxes->keys()->all());
        $this->assertSame([4500.0, 25000.0, 2], [$taxes['TVA (18 %)']['billed'], $taxes['TVA (18 %)']['base'], $taxes['TVA (18 %)']['invoices']]);
        $this->assertEqualsWithDelta(3600.0, $taxes['TVA (18 %)']['collected'], 0.01);
        $this->assertEqualsWithDelta(150.0, $taxes['Timbre (100 F par facture)']['collected'], 0.01);

        $this->assertSame(['hebergement', 'restauration'], array_keys($report['services']));
        $this->assertEqualsWithDelta(950.0, $report['services']['restauration']['collected'], 0.01);
        $this->assertSame(1900.0, $report['services']['restauration']['billed']);

        $this->get(route('admin.tax-report.index'))->assertOk()
            ->assertSee('Taxes encaissées')->assertSee('3 750')
            ->assertSee('Taxes facturées')->assertSee('4 700')
            ->assertSee('Encaissé hors taxes')->assertSee('20 000')
            ->assertSeeInOrder(['TVA (18 %)', '25 000 F', '4 500 F', '3 600 F'])
            ->assertSee('Table 4')->assertDontSee('Erreur');
    }

    public function test_periods_and_rate_changes(): void
    {
        $this->activity();
        // Nothing yesterday.
        $this->get(route('admin.tax-report.index', ['periode' => 'hier']))->assertOk()->assertSee('Aucune taxe facturée ni encaissée');

        // Next day the TVA becomes 20 %: a separate line of the report.
        $this->travelTo('2026-12-17 10:00:00');
        Tax::query()->where('name', 'TVA')->update(['value' => 20]);
        Sale::record(Department::Restauration, [$this->dish->id => 1], 'Table 2');

        $labels = array_column(TaxReport::summary(now()->startOfMonth(), now())['taxes'], 'label');
        $this->assertSame(['Timbre (100 F par facture)', 'TVA (18 %)', 'TVA (20 %)'], $labels);
        $this->get(route('admin.tax-report.index', ['jour' => '2026-12-17']))->assertOk()->assertSee('TVA (20 %)')->assertDontSee('TVA (18 %)');
        // Forged values fall back to this month.
        $this->get(route('admin.tax-report.index', ['periode' => ['x'], 'du' => 'abc']))->assertOk();
    }

    public function test_the_export_lists_each_taxed_invoice_and_is_logged(): void
    {
        $this->activity();
        Sale::record(Department::Restauration, [$this->dish->id => 1], '=HYPERLINK("x")');

        $csv = $this->get(route('admin.tax-report.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Date;Facture;Service;Objet;"Montant HT";"Timbre (100 F par facture)";"TVA (18 %)";"Total taxes";"Montant TTC";"Encaissé à ce jour"', $csv);
        $this->assertStringContainsString(';Restauration;"Table 4";10000;100;1800;1900;11900;5950', $csv);
        $this->assertStringContainsString(';Hébergement;', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv); // never a formula
        $this->assertStringNotContainsString('Erreur', $csv);
        $this->assertTrue(ActivityLog::query()->where('action', 'export.tax_report')->exists());
    }

    public function test_a_sale_after_midnight_belongs_to_the_previous_business_day(): void
    {
        $this->travelTo('2026-12-17 02:00:00');
        $sale = Sale::record(Department::Restauration, [$this->dish->id => 1], 'Table de nuit');

        $this->assertSame('2026-12-16', $sale->invoice->issued_at->toDateString());
        $this->get(route('admin.tax-report.index', ['periode' => 'aujourdhui']))->assertOk()->assertSee('Table de nuit');
    }

    public function test_access_menu_and_escaping(): void
    {
        Sale::record(Department::Restauration, [$this->dish->id => 1], '<script>alert(1)</script>');
        $this->get(route('admin.tax-report.index'))->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
        $this->get(route('admin.stats'))->assertSee(route('admin.tax-report.index'), false);

        $reception = User::factory()->reception()->create();
        $this->actingAs($reception)->get(route('admin.tax-report.index'))->assertForbidden();
        $this->actingAs($reception)->get(route('admin.tax-report.export'))->assertForbidden();
        $this->actingAs($reception)->get(route('admin.stats'))->assertDontSee(route('admin.tax-report.index'), false);
    }
}
