{{--
    "Mode simple" top navigation: brand, the daily screens and a
    "Plus" menu (invoices, figures, configuration). On phones the daily screens move to the
    bottom tab bar (_simple-tabbar) and only the brand and "Plus" stay here. The top « Demandes clients » 📱 counter was removed (client
    request, 2026-11-10): new requests still pop up as alerts and open from « Plus ».
--}}
@php
    $isActive = fn (string ...$patterns) => request()->routeIs(...$patterns) ? 'active' : '';
    // Online booking requests come from the website: none without it (config/modules.php).
    $hasWebsite = \App\Support\Modules::website();
    $pendingBookings = $hasWebsite && auth()->user()->can('reservations.view') ? \App\Models\BookingRequest::query()->pending()->count() : 0;
    $canConfigure = auth()->user()->canAny(['rooms.manage', 'settings.manage', 'catalog.manage', 'taxes.manage']);
    $canManageStaff = auth()->user()->canAny(\App\Support\NavGroups::STAFF_PERMISSIONS);
    // The manager's « Plus » menu is long: on phones it drops the desk screens (client request,
    // 2026-10-17) — they stay on wider screens and by their address; the Réception keeps them.
    $deskOnWideScreens = auth()->user()->can('dashboard.revenue') ? 'simple-nav__wide-only' : '';
    // « Site web » and « Configuration » are folding groups, one open at a time (admin.js
    // [data-nav-group]); the group of the current page starts open (client request, 2026-11-24).
    $siteOpen = request()->routeIs(...\App\Support\NavGroups::SITE);
    $configOpen = request()->routeIs(...\App\Support\NavGroups::CONFIGURATION);
    $staffOpen = request()->routeIs(...\App\Support\NavGroups::STAFF);
@endphp

<a href="{{ route('admin.dashboard') }}" class="simple-nav__brand" data-initials="{{ $hotelInfo->initials() }}">
    <span class="simple-nav__brand-name">{{ $hotelInfo->name() }}</span>
</a>

<nav class="simple-nav" aria-label="Navigation principale">
    @unless (auth()->user()->can('orders.manage') && auth()->user()->cannot('rooms.view') && auth()->user()->cannot('dashboard.revenue'))
        <a href="{{ route('admin.dashboard') }}" class="{{ $isActive('admin.dashboard', 'admin.front-desk.*') }}"><i class="far fa-home"></i> Accueil</a>
    @endunless
    @can('rooms.view')
        <a href="{{ route('admin.rooms.board') }}" class="{{ $isActive('admin.rooms.*') }}"><i class="far fa-hotel"></i> Chambres</a>
    @endcan
    @can('affectations.view')
        <a href="{{ route('admin.affectations.index') }}" class="{{ $isActive('admin.affectations.*') }}"><i class="far fa-key"></i> Affectations</a>
    @endcan
    @can('reservations.view')
        <a href="{{ route('admin.reservations.index') }}" class="{{ $isActive('admin.reservations.*', 'admin.booking-requests.*') }}"><i class="far fa-calendar-alt"></i> Réservations
            @if ($pendingBookings)
                <span class="badge rounded-pill bg-warning text-dark" title="Demandes en ligne en attente">{{ $pendingBookings }}</span>
            @endif
        </a>
    @endcan
    @can('orders.manage')
        @if (\App\Models\OrderTab::enabled())
            {{-- Customers' notes at the restaurant and the bar (client request, 2026-11-28). --}}
            <a href="{{ route('admin.orders.index') }}" class="{{ $isActive('admin.orders.*') }}"><i class="far fa-concierge-bell"></i> Commandes</a>
        @endif
    @endcan
    @can('payments.create')
        {{-- Top link (client request, 2026-11-09); phones reach it through « Plus ». --}}
        <a href="{{ route('admin.revenue.index') }}" class="{{ $isActive('admin.revenue.*') }}"><i class="far fa-cash-register"></i> Recettes</a>
    @endcan
</nav>

<div class="dropdown">
    <button class="simple-nav__icon" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Plus">
        <i class="far fa-ellipsis-h"></i><span class="simple-nav__more-label"> Plus</span>
    </button>
    <ul class="dropdown-menu dropdown-menu-end simple-nav__menu">
        @if ($deskOnWideScreens === '')
            @can('guests.list')
                {{-- Phones only (the top links are hidden there and the tab bar has no « Clients »). --}}
                <li class="simple-nav__phone-only"><a class="dropdown-item" href="{{ route('admin.guests.index') }}"><i class="far fa-users"></i> Clients</a></li>
            @endcan
        @endif
        @can('affectations.view')
            {{-- Phones only: the tab bar shows « Recettes » instead (client request, 2026-11-09). --}}
            <li class="simple-nav__phone-only"><a class="dropdown-item" href="{{ route('admin.affectations.index') }}"><i class="far fa-key"></i> Affectations</a></li>
            <li class="{{ $deskOnWideScreens }}"><a class="dropdown-item" href="{{ route('admin.stay-requests.index') }}"><i class="far fa-mobile-alt"></i> Demandes clients</a></li>
            <li><a class="dropdown-item" href="{{ route('admin.stay-requests.qr') }}"><i class="far fa-qrcode"></i> QR code client</a></li>
        @endcan
        @can('planning.view')
            <li><a class="dropdown-item" href="{{ route('admin.planning.index') }}"><i class="far fa-calendar-week"></i> Planning</a></li>
        @endcan
        @if ($hasWebsite)
            @can('reservations.view')
                <li><a class="dropdown-item" href="{{ route('admin.booking-requests.index') }}"><i class="far fa-globe"></i> Demandes en ligne @if ($pendingBookings)<span class="badge bg-warning text-dark">{{ $pendingBookings }}</span>@endif</a></li>
            @endcan
        @endif
        @can('invoices.view')
            <li class="{{ $deskOnWideScreens }}"><a class="dropdown-item" href="{{ route('admin.invoices.index') }}"><i class="far fa-file-invoice-dollar"></i> Factures</a></li>
            <li class="{{ $deskOnWideScreens }}"><a class="dropdown-item" href="{{ route('admin.front-desk.collect') }}"><i class="far fa-coins"></i> À encaisser</a></li>
        @endcan
        @can('payments.create')
            {{-- Not on phones: the tab bar has it (client request, 2026-11-09). --}}
            <li class="simple-nav__wide-only"><a class="dropdown-item" href="{{ route('admin.revenue.index') }}"><i class="far fa-cash-register"></i> Recettes</a></li>
        @endcan
        @foreach (\App\Support\NavGroups::saleServices(auth()->user()) as $saleService)
            <li><a class="dropdown-item" href="{{ route('admin.sales.index', $saleService->slug()) }}"><i class="far {{ $saleService->icon() }}"></i> {{ $saleService->getLabel() }}</a></li>
        @endforeach
        @if (\App\Enums\Department::Evenements->isOffered())
            @can('events.manage')
                <li><a class="dropdown-item" href="{{ route('admin.events.index') }}"><i class="far fa-briefcase"></i> Réunions et événements</a></li>
            @endcan
        @endif
        @can('dashboard.revenue')
            <li><a class="dropdown-item" href="{{ route('admin.pilotage.index') }}"><i class="far fa-chart-line"></i> Pilotage</a></li>
        @endcan
        @can('taxes.report')
            <li><a class="dropdown-item" href="{{ route('admin.tax-report.index') }}"><i class="far fa-percent"></i> Taxes collectées</a></li>
        @endcan
        @can('expenses.access')
            @php($pendingExpenses = auth()->user()->can('expenses.validate') ? \App\Models\Expense::query()->pending()->count() : 0)
            <li><a class="dropdown-item" href="{{ route('admin.expenses.index') }}"><i class="far fa-receipt"></i> Dépenses @if ($pendingExpenses)<span class="badge bg-warning text-dark" title="Dépenses à valider">{{ $pendingExpenses }}</span>@endif</a></li>
        @endcan
        @can('duty.manage')
            <li><a class="dropdown-item" href="{{ route('admin.duty.index') }}"><i class="far fa-user-clock"></i> Prises de service</a></li>
        @endcan
        @can('affectations.delete')
            <li><a class="dropdown-item" href="{{ route('admin.trash.index') }}"><i class="far fa-trash-alt"></i> Corbeille des affectations</a></li>
        @endcan
        <li><a class="dropdown-item" href="{{ route('admin.stats') }}"><i class="far fa-chart-bar"></i> Tableau de bord chiffré</a></li>
        @if (! \App\Models\User::onPhone() && ($trainingUrl = $hotelInfo->trainingUrl(request()->getHost())))
            {{-- Training (UAT) environment, set in Paramètres; opens in a new tab. Computers only
                 (client request, 2026-11-15): not rendered for phones, and hidden under 860 px. --}}
            <li class="simple-nav__wide-only"><a class="dropdown-item" href="{{ $trainingUrl }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer" data-training-link><i class="far fa-graduation-cap"></i> Formation <i class="far fa-external-link-alt small text-muted" aria-hidden="true"></i></a></li>
        @endif
        @canany(['site.manage', 'site.stats'])
            <li><hr class="dropdown-divider"></li>
            <li class="nav-group" data-nav-group>
                <button type="button" class="dropdown-item nav-group__toggle" data-nav-group-toggle aria-expanded="{{ $siteOpen ? 'true' : 'false' }}" aria-controls="plus-group-site">
                    <i class="far fa-globe"></i> Site web <i class="far fa-chevron-down nav-group__chevron" aria-hidden="true"></i>
                </button>
                <ul class="nav-group__items list-unstyled" id="plus-group-site" @unless ($siteOpen) hidden @endunless>
                    @can('site.stats')
                        <li><a class="dropdown-item" href="{{ route('admin.site.stats') }}"><i class="far fa-chart-bar"></i> Statistiques du site</a></li>
                    @endcan
                    @can('site.manage')
                        <li><a class="dropdown-item" href="{{ route('admin.site.home.edit') }}"><i class="far fa-home"></i> Accueil du site</a></li>
                        <li><a class="dropdown-item" href="{{ route('admin.site.services.index') }}"><i class="far fa-concierge-bell"></i> Services</a></li>
                        <li><a class="dropdown-item" href="{{ route('admin.site.events.index') }}"><i class="far fa-calendar-star"></i> Événements</a></li>
                        <li><a class="dropdown-item" href="{{ route('admin.site.gallery.index') }}"><i class="far fa-images"></i> Galerie</a></li>
                    @endcan
                </ul>
            </li>
        @endcanany
        @if ($canConfigure)
            <li><hr class="dropdown-divider"></li>
            <li class="nav-group" data-nav-group>
                <button type="button" class="dropdown-item nav-group__toggle" data-nav-group-toggle aria-expanded="{{ $configOpen ? 'true' : 'false' }}" aria-controls="plus-group-config">
                    <i class="far fa-cog"></i> Configuration <i class="far fa-chevron-down nav-group__chevron" aria-hidden="true"></i>
                </button>
                <ul class="nav-group__items list-unstyled" id="plus-group-config" @unless ($configOpen) hidden @endunless>
                    @can('settings.manage')
                        <li><a class="dropdown-item" href="{{ route('admin.hotel.edit') }}"><i class="far fa-building"></i> Hôtel</a></li>
                    @endcan
                    @can('modules.manage')
                        {{-- The Prestataire only (client request, 2026-11-30). --}}
                        <li><a class="dropdown-item" href="{{ route('admin.modules.edit') }}"><i class="far fa-puzzle-piece"></i> Modules</a></li>
                    @endcan
                    @can('catalog.manage')
                        @if (\App\Enums\Department::offeredSalesServices() !== [])
                            <li><a class="dropdown-item" href="{{ route('admin.catalog.index') }}"><i class="far fa-list"></i> Catalogue des prestations</a></li>
                        @endif
                        @if (\App\Enums\Department::Evenements->isOffered())
                            <li><a class="dropdown-item" href="{{ route('admin.venues.index') }}"><i class="far fa-door-open"></i> Salles</a></li>
                        @endif
                    @endcan
                    @can('rooms.manage')
                        <li><a class="dropdown-item" href="{{ route('admin.room-types.index') }}"><i class="far fa-layer-group"></i> Types de chambre</a></li>
                        <li><a class="dropdown-item" href="{{ route('admin.special-rates.index') }}"><i class="far fa-tags"></i> Tarifs spéciaux</a></li>
                        <li><a class="dropdown-item" href="{{ route('admin.perks.index') }}"><i class="far fa-gift"></i> Avantages inclus</a></li>
                    @endcan
                    @can('taxes.manage')
                        <li><a class="dropdown-item" href="{{ route('admin.taxes.index') }}"><i class="far fa-percent"></i> Taxes et frais</a></li>
                    @endcan
                    @can('settings.manage')
                        <li><a class="dropdown-item" href="{{ route('admin.settings.edit') }}"><i class="far fa-sliders-h"></i> Paramètres</a></li>
                    @endcan
                </ul>
            </li>
        @endif
        @if ($canManageStaff)
            <li><hr class="dropdown-divider"></li>
            <li class="nav-group" data-nav-group>
                <button type="button" class="dropdown-item nav-group__toggle" data-nav-group-toggle aria-expanded="{{ $staffOpen ? 'true' : 'false' }}" aria-controls="plus-group-staff">
                    <i class="far fa-users"></i> Personnel <i class="far fa-chevron-down nav-group__chevron" aria-hidden="true"></i>
                </button>
                <ul class="nav-group__items list-unstyled" id="plus-group-staff" @unless ($staffOpen) hidden @endunless>
                    @can('users.manage')
                        <li><a class="dropdown-item" href="{{ route('admin.users.index') }}"><i class="far fa-user-tie"></i> Comptes</a></li>
                    @endcan
                    @can('roles.manage')
                        <li><a class="dropdown-item" href="{{ route('admin.roles.index') }}"><i class="far fa-user-shield"></i> Rôles</a></li>
                    @endcan
                    @can('activity.view')
                        <li><a class="dropdown-item" href="{{ route('admin.activity.index') }}"><i class="far fa-history"></i> Journal d'activité</a></li>
                    @endcan
                </ul>
            </li>
        @endif
    </ul>
</div>
