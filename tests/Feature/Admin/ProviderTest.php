<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * « Prestataire » (client request, 2026-11-30): the software provider's account. Every right of the
 * Gérant, plus the hotel's modules (Configuration → Modules), which only it switches. Given from the
 * server only (php artisan hotel:create-provider); the Gérant sees the account, read-only.
 */
class ProviderTest extends TestCase
{
    use RefreshDatabase;

    private User $provider;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = User::factory()->provider()->create(['name' => 'Ekwatech']);
        $this->manager = User::factory()->create(['name' => 'Le Gérant']);
    }

    public function test_it_holds_the_managers_rights_and_the_modules(): void
    {
        $role = Role::query()->where('slug', Role::PROVIDER)->firstOrFail();
        $this->assertTrue($role->isProvider());
        $this->assertTrue($role->is_system);

        foreach (['affectations.delete', 'settings.manage', 'users.manage', 'dashboard.revenue', 'modules.manage'] as $permission) {
            $this->assertTrue($this->provider->can($permission), $permission);
        }
        $this->assertTrue($this->manager->can('affectations.delete'));
        $this->assertFalse($this->manager->can('modules.manage'));
        $this->assertNotContains('modules.manage', Role::query()->where('slug', 'gerant')->first()->permissionValues());

        // The menu link is the provider's only.
        $this->actingAs($this->provider)->get('/admin/rooms/board')->assertOk()->assertSee(route('admin.modules.edit'), false);
        $this->actingAs($this->manager)->get('/admin/rooms/board')->assertOk()->assertDontSee(route('admin.modules.edit'), false);
        $this->actingAs(User::factory()->simpleUi()->provider()->create())->get('/admin/rooms/board')->assertOk()->assertSee(route('admin.modules.edit'), false);
    }

    public function test_the_manager_sees_its_account_read_only(): void
    {
        $this->actingAs($this->manager)->get(route('admin.users.index'))->assertOk()
            ->assertSee('Ekwatech')->assertSee('Lecture seule')
            ->assertDontSee(route('admin.users.edit', $this->provider), false);
        $this->get(route('admin.users.edit', $this->provider))->assertForbidden();
        $this->put(route('admin.users.update', $this->provider), ['name' => 'X', 'email' => 'x@example.com', 'role_id' => $this->manager->role_id, 'is_active' => '0'])
            ->assertForbidden();
        $this->assertTrue($this->provider->fresh()->is_active);

        // Not grantable from the application — not even by the provider itself.
        $providerRole = Role::query()->where('slug', Role::PROVIDER)->value('id');
        $this->get(route('admin.users.create'))->assertDontSee('value="'.$providerRole.'"', false);
        $this->actingAs($this->provider)->get(route('admin.users.create'))->assertOk()->assertDontSee('value="'.$providerRole.'"', false);
        $this->post(route('admin.users.store'), [
            'name' => 'Intrus', 'email' => 'intrus@example.com', 'role_id' => $providerRole, 'password' => 'secret1', 'password_confirmation' => 'secret1',
        ])->assertSessionHasErrors('role_id');
        $this->assertFalse(User::query()->where('email', 'intrus@example.com')->exists());

        // The provider manages the manager like any account.
        $this->get(route('admin.users.edit', $this->manager))->assertOk();
    }

    public function test_the_role_form_never_offers_the_modules_permission(): void
    {
        $role = Role::create(['name' => 'Adjoint', 'slug' => 'adjoint']);
        $this->actingAs($this->provider)->get(route('admin.roles.edit', $role))->assertOk()
            ->assertDontSee('perm-modules.manage', false);
        $this->put(route('admin.roles.update', $role), ['name' => 'Adjoint', 'permissions' => ['modules.manage']])->assertSessionHasErrors();
        $this->get(route('admin.roles.index'))->assertOk()->assertSee('Prestataire');
    }

    public function test_it_switches_the_website_without_a_restart(): void
    {
        $this->assertTrue(Modules::website());

        $this->actingAs($this->provider)->put(route('admin.modules.update'), ['website' => '0'])->assertSessionHasNoErrors();
        $this->assertSame('0', DB::table('settings')->where('key', 'module_website')->value('value'));
        $this->assertFalse(Modules::website());
        $this->assertTrue(ActivityLog::query()->where('action', 'settings.modules')->where('changes', 'like', '%Site web public%')->exists());
        $this->get('/')->assertRedirect(route('admin.dashboard'));
        $this->get('/galerie')->assertNotFound();

        // The manager sees it in Configuration → Hôtel, without a switch.
        $this->actingAs($this->manager)->get(route('admin.hotel.edit'))->assertOk()
            ->assertSee('Modules de l\'hôtel', false)->assertSee('contactez-le')->assertDontSee('name="website"', false);

        $this->actingAs($this->provider)->put(route('admin.modules.update'), ['website' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(Modules::website());
        $this->get('/')->assertOk();
    }

    public function test_the_command_creates_or_resets_the_account_with_a_strong_password(): void
    {
        $this->artisan('hotel:create-provider', ['email' => 'support@ekwatech.test', '--name' => 'Ekwatech', '--password' => 'court'])
            ->assertFailed();
        $this->assertFalse(User::query()->where('email', 'support@ekwatech.test')->exists());

        $this->artisan('hotel:create-provider', ['email' => 'support@ekwatech.test', '--name' => 'Ekwatech', '--password' => 'Ekwatech2026Fort'])
            ->expectsOutputToContain('Compte créé')->assertSuccessful();
        $user = User::query()->where('email', 'support@ekwatech.test')->firstOrFail();
        $this->assertTrue($user->role->isProvider());
        $this->assertTrue($user->can('modules.manage'));

        // Run again: same account, new password.
        $this->artisan('hotel:create-provider', ['email' => 'support@ekwatech.test', '--name' => 'Ekwatech', '--password' => 'Nouveau2026Secret']) // gitleaks:allow (mot de passe de test)
            ->expectsOutputToContain('Compte réinitialisé')->assertSuccessful();
        $this->assertTrue(Hash::check('Nouveau2026Secret', $user->fresh()->password));
        $this->assertSame(1, User::query()->where('email', 'support@ekwatech.test')->count());
    }
}
