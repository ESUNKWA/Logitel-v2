<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Models\BookingRequest;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\SiteVisit;
use App\Models\User;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The website is a module sold separately (client request, 2026-11-30): offer « Gestion + Site »
 * or « Gestion » only, set by Ekwatech in the environment (HOTEL_WEBSITE, config/modules.php).
 * Without it: the site's pages are not found, "/" opens the application, the « Site web » and
 * online booking menus are gone — but the guests' /demande page stays, and nothing is deleted.
 */
class WebsiteModuleTest extends TestCase
{
    use RefreshDatabase;

    private function withoutWebsite(): void
    {
        config(['modules.website' => false]);
    }

    public function test_installations_keep_their_website_by_default(): void
    {
        $this->assertTrue(Modules::website());
        $this->get('/')->assertOk();
        $this->actingAs(User::factory()->create())->get('/admin/rooms/board')->assertOk()
            ->assertSee(route('admin.site.home.edit'), false)
            ->assertSee(route('admin.booking-requests.index'), false);
    }

    public function test_without_it_the_public_pages_are_not_found_and_the_root_opens_the_application(): void
    {
        $this->withoutWebsite();
        $room = Room::factory()->create(['is_published' => true]);

        $this->get('/')->assertRedirect(route('admin.dashboard'));
        $this->followingRedirects()->get('/')->assertOk()->assertSee('Mot de passe');

        foreach (['/chambres', '/chambres/'.$room->id, '/services', '/galerie', '/evenements', '/contact', '/reservation'] as $page) {
            $this->get($page)->assertNotFound();
        }
        $this->post('/reservation', ['first_name' => 'Awa'])->assertNotFound();
        $this->assertSame(0, BookingRequest::count());

        // The 404 page is a bare one leading to the application, not the website's.
        $this->get('/galerie')->assertSee("Ouvrir l'application", false)->assertSee(route('admin.dashboard'), false)
            ->assertDontSee('Retour à l\'accueil', false);
    }

    public function test_the_guests_room_request_page_stays_and_counts_no_visit(): void
    {
        $this->withoutWebsite();
        Room::factory()->create();

        $this->get('/demande')->assertOk();
        $this->assertSame(0, SiteVisit::count());
    }

    public function test_the_application_hides_and_blocks_the_website_side(): void
    {
        $this->withoutWebsite();
        $type = RoomType::factory()->create();
        BookingRequest::create([
            'room_type_id' => $type->id, 'pricing_mode' => 'nuitee', 'check_in' => now()->addDays(2)->format('Y-m-d').' 22:00', 'duration' => 1,
            'adults' => 1, 'children' => 0, 'unit_rate' => 50000, 'first_name' => 'Awa', 'last_name' => 'Koné', 'phone' => '0701020304',
        ]);
        $manager = User::factory()->create();

        foreach ([User::factory()->create(), User::factory()->simpleUi()->create()] as $user) {
            $this->actingAs($user)->get(route('admin.reservations.index'))->assertOk()
                ->assertDontSee(route('admin.booking-requests.index'), false)
                ->assertDontSee('de réservation en ligne')
                ->assertDontSee(route('admin.site.stats'), false)
                ->assertDontSee(route('admin.site.home.edit'), false);
        }

        $this->actingAs($manager);
        $this->assertFalse($manager->can('site.manage'));
        $this->assertFalse($manager->can('site.stats'));
        foreach ([route('admin.booking-requests.index'), route('admin.site.stats'), route('admin.site.home.edit'), route('admin.site.gallery.index'), route('admin.site.events.index'), route('admin.site.services.index')] as $page) {
            $this->get($page)->assertNotFound();
        }
    }

    public function test_the_role_form_hides_the_website_permissions_and_a_role_keeps_them(): void
    {
        $role = Role::create(['name' => 'Communication', 'slug' => 'communication']);
        $role->syncPermissions(['site.manage', 'site.stats', 'rooms.view']);
        $this->withoutWebsite();
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.roles.edit', $role))->assertOk()
            ->assertDontSee('perm-site.manage', false)
            ->assertSee('perm-rooms.view', false);

        $this->put(route('admin.roles.update', $role), ['name' => 'Communication', 'permissions' => ['rooms.view', 'guests.list']])
            ->assertSessionHasNoErrors();

        $kept = DB::table('permission_role')->where('role_id', $role->id)->pluck('permission')->sort()->values()->all();
        $this->assertSame(['guests.list', 'rooms.view', 'site.manage', 'site.stats'], $kept);
        $this->assertSame(['site.manage', 'site.stats'], Permission::websiteValues());
    }

    public function test_room_and_hotel_forms_hide_the_website_fields_and_keep_their_values(): void
    {
        $this->withoutWebsite();
        $room = Room::factory()->create(['is_published' => true, 'tagline' => 'Vue sur la lagune']);
        DB::table('settings')->insert(['key' => 'hotel_facebook', 'value' => 'https://facebook.com/hotel']);
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.rooms.edit', $room))->assertOk()
            ->assertDontSee('Présentation sur le site web')
            ->assertDontSee('Voir sur le site');
        $this->get(route('admin.rooms.index'))->assertOk()->assertDontSee('Publiée');

        $this->put(route('admin.rooms.update', $room), [
            'room_type_id' => $room->room_type_id, 'number' => $room->number, 'floor' => '2', 'status' => $room->status,
        ])->assertSessionHasNoErrors();
        $this->assertSame('Vue sur la lagune', $room->fresh()->tagline);
        $this->assertTrue($room->fresh()->is_published);

        $this->get(route('admin.hotel.edit'))->assertOk()->assertDontSee('Réseaux sociaux')->assertDontSee('coordonnées du site web');
        $this->put(route('admin.hotel.update'), ['hotel_name' => 'Hôtel Evasion', 'hotel_phone' => '0707070707'])->assertSessionHasNoErrors();
        $this->assertSame('https://facebook.com/hotel', DB::table('settings')->where('key', 'hotel_facebook')->value('value'));
    }

    public function test_alone_on_its_own_sub_domain_the_application_answers_at_the_root(): void
    {
        // ADMIN_DOMAIN without SITE_DOMAIN: the site's pages, open to every host, would shadow the
        // application's root — they aren't registered (routes/site.php). Routes reloaded as at start-up.
        config(['modules.website' => false, 'routing.admin_domain' => 'gestion.hotel.test', 'routing.admin_prefix' => '']);
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/site.php'));
        Route::middleware('web')->group(base_path('routes/admin.php'));
        Route::getRoutes()->refreshNameLookups();

        $this->assertFalse(Route::has('home'));
        $this->assertFalse(Route::has('rooms.index'));
        $this->assertTrue(Route::has('stay-request.index'));

        $this->get('http://gestion.hotel.test/')->assertRedirect('http://gestion.hotel.test/login');
        $this->get('http://gestion.hotel.test/login')->assertOk();
        $this->get('http://gestion.hotel.test/chambres')->assertNotFound()->assertSee("Ouvrir l'application", false);
        Room::factory()->create();
        $this->get('http://gestion.hotel.test/demande')->assertOk();
    }
}
