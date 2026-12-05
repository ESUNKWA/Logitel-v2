<?php

namespace Tests\Feature\Admin;

use App\Enums\InvoiceStatus;
use App\Enums\PricingMode;
use App\Enums\ReservationStatus;
use App\Enums\RoomStatus;
use App\Models\Perk;
use App\Models\Reservation;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * « Tarif négocié » (client request, 2026-12-05): for some guests the réception agrees the price
 * and the departure time. A fifth formula at the assignment, with an optional reason, behind its
 * own permission (given to the Réception) — the four rated formulas are untouched.
 */
class NegotiatedPricingTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private User $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-05 14:00:00');
        $type = RoomType::factory()->create(['name' => 'Confort', 'hourly_rate' => 5000, 'night_rate' => 25000]);
        $this->room = Room::factory()->create(['number' => '12', 'room_type_id' => $type->id, 'status' => RoomStatus::Disponible]);
        $this->desk = User::factory()->reception()->create(['name' => 'Awa']);
    }

    private function negotiate(array $data = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->desk)->post("/admin/rooms/{$this->room->id}/assign", [
            'pricing_mode' => 'negocie', 'adults' => 2, 'children' => 0,
            'negotiated_price' => '18 000', 'negotiated_check_out' => '2026-12-06T10:30', 'negotiated_reason' => 'Client fidèle, accord du gérant',
            'payments' => [['method' => 'wave', 'amount' => 18000]], ...$data,
        ]);
    }

    public function test_the_reception_agrees_the_price_and_the_departure(): void
    {
        // A perk for every formula is not promised on a negotiated stay.
        Perk::create(['label' => 'Petit-déjeuner', 'all_room_types' => true, 'modes' => null, 'is_active' => true]);

        $this->negotiate()->assertSessionHasNoErrors();

        $stay = Reservation::sole();
        $this->assertSame(PricingMode::Negocie, $stay->pricing_mode);
        $this->assertSame('2026-12-05 14:00', $stay->check_in->format('Y-m-d H:i'));
        $this->assertSame('2026-12-06 10:30', $stay->check_out->format('Y-m-d H:i'));
        $this->assertSame(1, $stay->duration);
        $this->assertSame('18000.00', (string) $stay->unit_rate);
        $this->assertSame('18000.00', (string) $stay->total_amount);
        $this->assertNull($stay->special_rate_id);
        $this->assertSame([], $stay->perkLabels());
        $this->assertSame('Client fidèle, accord du gérant', $stay->negotiated_reason);
        $this->assertSame(ReservationStatus::Enregistree, $stay->status);
        $this->assertSame(RoomStatus::Occupee, $this->room->fresh()->status);
        $this->assertSame(InvoiceStatus::Payee, $stay->invoice->status);
        $this->assertSame('18000.00', (string) $stay->invoice->amount);

        // Shown as such on the stay, the receipt and in the lists.
        $this->get(route('admin.affectations.show', $stay))->assertOk()
            ->assertSee('Tarif négocié : 18 000 FCFA, sortie le 06/12/2026 à 10h30')
            ->assertSee('Client fidèle, accord du gérant')
            ->assertSee('Nouvelle sortie convenue');
        $this->get(route('admin.receipts.show', $stay))->assertOk()->assertSee('Tarif négocié');
        $this->get(route('admin.affectations.index'))->assertOk()->assertSee('mode--negocie', false);

        // The figures count it under its own formula.
        $manager = User::factory()->create();
        foreach ([route('admin.stats'), route('admin.pilotage.index'), route('admin.revenue.index'), route('admin.dashboard'), route('admin.revenue.index', ['formule' => 'negocie'])] as $page) {
            $this->actingAs($manager)->get($page)->assertOk();
        }
        $this->get(route('admin.stats'))->assertSee('Tarif négocié');
        $this->actingAs($this->desk);

        // Still occupied until the agreed time: the room can't be taken before.
        $this->travelTo('2026-12-06 10:00:00');
        $this->assertFalse($this->room->fresh()->isAvailableNow());
    }

    public function test_the_reason_is_optional(): void
    {
        $this->negotiate(['negotiated_reason' => ''])->assertSessionHasNoErrors();

        $stay = Reservation::sole();
        $this->assertNull($stay->negotiated_reason);
        $this->assertSame('18000.00', (string) $stay->total_amount);
        $this->get(route('admin.affectations.show', $stay))->assertOk()->assertDontSee('Motif du tarif');
        $this->actingAs($this->desk)->get('/admin/rooms/board')->assertOk()->assertSee('Motif <span class="text-muted fw-normal">(facultatif)</span>', false);
    }

    public function test_a_discount_still_applies(): void
    {
        $this->negotiate(['discount_type' => 'montant', 'discount_value' => '3 000', 'discount_reason' => 'Geste', 'payments' => [['method' => 'wave', 'amount' => 15000]]])
            ->assertSessionHasNoErrors();
        $this->assertSame('15000.00', (string) Reservation::sole()->total_amount);
    }

    public function test_the_agreement_is_complete_and_coherent(): void
    {
        $this->negotiate(['negotiated_price' => ''])->assertSessionHasErrors('negotiated_price');
        $this->negotiate(['negotiated_check_out' => ''])->assertSessionHasErrors('negotiated_check_out');
        $this->negotiate(['negotiated_check_out' => '2026-12-05T13:00'])->assertSessionHasErrors('negotiated_check_out');
        $this->negotiate(['negotiated_check_out' => '2028-01-01T12:00'])->assertSessionHasErrors('negotiated_check_out');
        // Paid in full, like every affectation.
        $this->negotiate(['payments' => [['method' => 'wave', 'amount' => 10000]]])->assertSessionHasErrors('payments');
        $this->assertSame(0, Reservation::count());

        // The agreed departure must not run into the next (guaranteed) booking.
        $booking = Reservation::factory()->create(['room_id' => $this->room->id, 'pricing_mode' => PricingMode::Nuitee, 'check_in' => '2026-12-06 22:00', 'duration' => 1, 'unit_rate' => 25000, 'status' => ReservationStatus::Confirmee]);
        $booking->forceFill(['is_guaranteed' => true])->save();
        $this->negotiate(['negotiated_check_out' => '2026-12-07T09:00'])->assertSessionHasErrors();
        $this->assertSame(1, Reservation::count());
    }

    public function test_only_roles_with_the_permission_negotiate(): void
    {
        $this->assertTrue($this->desk->can('affectations.negotiate'));
        $this->actingAs($this->desk)->get('/admin/rooms/board')->assertOk()->assertSee('id="mode-negocie"', false);

        $role = Role::create(['name' => 'Accueil simple', 'slug' => 'accueil-simple']);
        $role->syncPermissions(['rooms.view', 'affectations.view', 'affectations.manage', 'payments.create', 'invoices.view']);
        $other = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($other)->get('/admin/rooms/board')->assertOk()->assertDontSee('id="mode-negocie"', false);
        $this->negotiate([], $other)->assertSessionHasErrors('pricing_mode');
        $this->assertSame(0, Reservation::count());
    }

    public function test_a_negotiated_stay_is_extended_with_a_new_agreement(): void
    {
        $this->negotiate()->assertSessionHasNoErrors();
        $stay = Reservation::sole();

        $this->post(route('admin.affectations.extend', $stay), ['new_check_out' => '2026-12-06T09:00', 'supplement' => '5 000'])
            ->assertSessionHasErrors('new_check_out');

        $this->post(route('admin.affectations.extend', $stay), ['new_check_out' => '2026-12-06T16:00', 'supplement' => '5 000'])
            ->assertSessionHasNoErrors();
        $stay->refresh();
        $this->assertSame('2026-12-06 16:00', $stay->check_out->format('Y-m-d H:i'));
        $this->assertSame('23000.00', (string) $stay->total_amount);
        $this->assertSame('23000.00', (string) $stay->invoice->fresh()->amount);
        $this->assertSame('5000.00', (string) $stay->invoice->fresh()->remainingAmount());
        $this->assertSame(1, $stay->duration);
        $this->assertSame('Client fidèle, accord du gérant', $stay->negotiated_reason);
    }

    public function test_it_stays_out_of_the_price_grid_forms(): void
    {
        $manager = User::factory()->create();
        $this->assertNull(PricingMode::Negocie->rateFor($this->room->roomType));
        $this->assertNotContains(PricingMode::Negocie, PricingMode::rated());

        $this->actingAs($manager)->get(route('admin.reservations.create'))->assertOk()->assertDontSee('value="negocie"', false);
        $this->post(route('admin.reservations.store'), ['pricing_mode' => 'negocie'])->assertSessionHasErrors('pricing_mode');
        $this->get(route('admin.special-rates.create'))->assertOk()->assertDontSee('value="negocie"', false);
        $this->get(route('admin.perks.create'))->assertOk()->assertDontSee('value="negocie"', false);

        // The four rated formulas are unchanged.
        $this->post("/admin/rooms/{$this->room->id}/assign", ['pricing_mode' => 'heure', 'duration' => 2, 'adults' => 1, 'children' => 0,
            'payments' => [['method' => 'wave', 'amount' => 10000]]])->assertSessionHasNoErrors();
        $stay = Reservation::sole();
        $this->assertSame('2026-12-05 16:00', $stay->check_out->format('Y-m-d H:i'));
        $this->assertSame('10000.00', (string) $stay->total_amount);
        $this->assertNull($stay->negotiated_reason);
    }
}
