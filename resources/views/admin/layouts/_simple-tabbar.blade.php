{{-- "Mode simple" on phones: the daily screens as a bottom tab bar (hidden on wider screens).
     « Clients » isn't here (client request, 2026-10-17): on phones it's in the « Plus » menu.
     « Recettes » replaced « Affect. » (client request, 2026-11-09); affectations: « Plus » on phones. --}}
<nav class="simple-tabbar" aria-label="Navigation rapide">
    {{-- Waiters: their home is « Commandes » (DashboardController::home), no separate « Accueil » tab. --}}
    @unless (auth()->user()->can('orders.manage') && auth()->user()->cannot('rooms.view') && auth()->user()->cannot('dashboard.revenue'))
        <a href="{{ route('admin.dashboard') }}" class="{{ request()->routeIs('admin.dashboard', 'admin.front-desk.*') ? 'active' : '' }}"><i class="far fa-home"></i><span>Accueil</span></a>
    @endunless
    @can('rooms.view')
        <a href="{{ route('admin.rooms.board') }}" class="{{ request()->routeIs('admin.rooms.*') ? 'active' : '' }}"><i class="far fa-hotel"></i><span>Chambres</span></a>
    @endcan
    @can('reservations.view')
        <a href="{{ route('admin.reservations.index') }}" class="{{ request()->routeIs('admin.reservations.*') ? 'active' : '' }}"><i class="far fa-calendar-alt"></i><span>Réserv.</span></a>
    @endcan
    @can('orders.manage')
        @if (\App\Models\OrderTab::enabled())
            <a href="{{ route('admin.orders.index') }}" class="{{ request()->routeIs('admin.orders.*') ? 'active' : '' }}"><i class="far fa-concierge-bell"></i><span>Commandes</span></a>
        @endif
    @endcan
    @can('payments.create')
        <a href="{{ route('admin.revenue.index') }}" class="{{ request()->routeIs('admin.revenue.*') ? 'active' : '' }}"><i class="far fa-cash-register"></i><span>Recettes</span></a>
    @endcan
</nav>
