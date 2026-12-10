<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserRequest;
use App\Models\OrderTab;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        $users = User::query()
            ->with('role')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->paginate(15);

        return view('admin.users.index', [
            'users' => $users,
            'currentUser' => $request->user(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.users.create', [
            'user' => new User,
            'roles' => $this->grantableRoles($request->user()),
        ]);
    }

    public function store(UserRequest $request): RedirectResponse
    {
        $user = new User($request->safe()->only(['name', 'email', 'phone']));
        $user->password = User::DEFAULT_PASSWORD; // hashed by the model cast
        $user->role_id = $request->validated('role_id');
        $user->is_active = true;
        $user->must_change_password = true; // known password: confined to « Mon profil » until changed
        $user->save();

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'Compte créé avec le mot de passe par défaut « '.User::DEFAULT_PASSWORD.' » : la personne devra le changer à sa première connexion.');
    }

    public function edit(Request $request, User $user): View
    {
        abort_unless($request->user()->canManageUser($user), 403);

        return view('admin.users.edit', [
            'user' => $user,
            'roles' => $this->grantableRoles($request->user(), $user),
        ]);
    }

    public function update(UserRequest $request, User $user): RedirectResponse
    {
        // A field the form didn't send (e.g. no « phone ») is left untouched.
        $user->fill($request->safe()->only(['name', 'email', 'phone']));
        $user->role_id = $request->validated('role_id');
        $user->is_active = $request->boolean('is_active');

        if ($request->filled('password')) {
            $user->password = $request->validated('password');
            $user->must_change_password = true;
        }

        $mustReauthenticate = $user->isDirty(['role_id', 'is_active', 'password', 'email', 'phone']);
        $user->save();

        if ($mustReauthenticate) {
            $user->logoutEverywhere();
        }

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'Compte mis à jour.');
    }

    /**
     * Only roles whose permissions the acting user fully holds can be handed out.
     *
     * @return Collection<int, Role>
     */
    private function grantableRoles(User $actor, ?User $editing = null): Collection
    {
        return Role::query()
            ->orderBy('name')
            ->get()
            ->filter(fn (Role $role) => $actor->canGrantRole($role))
            // « Prestataire » is given from the server only (php artisan hotel:create-provider).
            ->filter(fn (Role $role) => ! $role->isProvider() || $editing?->role_id === $role->id)
            // « Serveur / Serveuse » only when the hotel takes orders (Configuration → Hôtel, 2026-11-29).
            ->filter(fn (Role $role) => $role->slug !== 'serveur' || OrderTab::enabled() || $editing?->role_id === $role->id)
            ->values();
    }
}
