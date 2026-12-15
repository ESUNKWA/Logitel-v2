<!DOCTYPE html>
@php($simpleUi = (bool) auth()->user()?->usesSimpleUi())
@php($uiForced = $simpleUi && auth()->user() && ! auth()->user()->prefersSimpleUi())
<html lang="fr" data-ui="{{ $simpleUi ? 'simple' : 'complet' }}" data-ui-forced="{{ $uiForced ? '1' : '0' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- Phones always get the simple layout (client request): tell the server the device is a
             phone with a cookie, and reload once if this page was rendered for the other size.
             No reload when cookies are blocked (no loop). Must stay after the viewport meta: before
             it, mobile browsers measure a 980 px layout and the phone wouldn't be recognised. --}}
        <script data-phone-ui>
            (function () {
                var root = document.documentElement, name = '{{ \App\Models\User::PHONE_COOKIE }}';
                var has = function () { return document.cookie.split('; ').indexOf(name + '=1') !== -1; };
                var phone = !!(window.matchMedia && window.matchMedia('(max-width: 860px)').matches);
                if (phone === has()) { return; }
                document.cookie = name + (phone ? '=1; max-age=31536000' : '=; max-age=0') + '; path=/; SameSite=Lax';
                if (has() !== phone) { return; }
                if ((phone && root.dataset.ui !== 'simple') || (!phone && root.dataset.uiForced === '1')) {
                    window.location.reload();
                }
            })();
        </script>
        <meta name="robots" content="noindex, nofollow">
        <title>@yield('title', 'Tableau de bord') — {{ $hotelInfo->name() }}</title>
        <link rel="shortcut icon" href="{{ asset('app/images/favicon.png') }}" type="image/png">
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Gilda+Display&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
        <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/all.min.css') }}">
        <link rel="stylesheet" href="{{ asset('vendor/bootstrap/bootstrap.min.css') }}">
        <link rel="stylesheet" href="{{ asset('vendor/datatables/dataTables.bootstrap5.min.css') }}">
        <link rel="stylesheet" href="{{ asset('vendor/datatables/rowGroup.bootstrap5.min.css') }}">
        <link rel="stylesheet" href="{{ asset('vendor/tom-select/tom-select.bootstrap5.min.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\Asset::url('app/css/admin.css') }}">
        @include('admin.pwa._head')
        @stack('styles')
    </head>
    <body class="{{ $simpleUi ? 'ui-simple' : '' }}">
        <div class="admin-wrapper">
            {{-- "Mode complet": sidebar. "Mode simple": short top navigation + phone tab bar (_simple-nav). --}}
            @unless ($simpleUi)
            <aside class="admin-sidebar">
                <div class="admin-sidebar__brand">
                    <a href="{{ route('admin.dashboard') }}" data-initials="{{ $hotelInfo->initials() }}">{{ $hotelInfo->name() }}</a>
                    <span>Gestion hôtelière</span>
                </div>
                <nav class="admin-sidebar__nav">
                    <a href="{{ route('admin.dashboard') }}" class="{{ request()->routeIs('admin.dashboard', 'admin.stats') ? 'active' : '' }}">
                        <i class="far fa-tachometer-alt"></i> Tableau de bord
                    </a>
                    @can('rooms.view')
                        <a href="{{ route('admin.rooms.board') }}" class="{{ request()->routeIs('admin.rooms.board') ? 'active' : '' }}">
                            <i class="far fa-hotel"></i> Chambres
                        </a>
                    @endcan
                    @can('affectations.view')
                        <a href="{{ route('admin.stay-requests.index') }}" class="{{ request()->routeIs('admin.stay-requests.*') ? 'active' : '' }}">
                            <i class="far fa-mobile-alt"></i> Demandes clients
                            @php($pendingRequests = \App\Models\StayRequest::query()->holding()->count())
                            <span class="badge rounded-pill bg-warning text-dark ms-auto" data-request-count @if (! $pendingRequests) hidden @endif>{{ $pendingRequests }}</span>
                        </a>
                    @endcan
                    @can('affectations.view')
                        <a href="{{ route('admin.affectations.index') }}" class="{{ request()->routeIs('admin.affectations.*') ? 'active' : '' }}">
                            <i class="far fa-key"></i> Affectations
                        </a>
                    @endcan
                    @can('affectations.delete')
                        <a href="{{ route('admin.trash.index') }}" class="{{ request()->routeIs('admin.trash.*') ? 'active' : '' }}">
                            <i class="far fa-trash-alt"></i> Corbeille
                        </a>
                    @endcan
                    @can('reservations.view')
                        <a href="{{ route('admin.reservations.index') }}" class="{{ request()->routeIs('admin.reservations.*') ? 'active' : '' }}">
                            <i class="far fa-calendar-alt"></i> Réservations
                        </a>
                        @if (\App\Support\Modules::website())
                            {{-- From the website's « Réserver »: none without the website (config/modules.php). --}}
                            <a href="{{ route('admin.booking-requests.index') }}" class="{{ request()->routeIs('admin.booking-requests.*') ? 'active' : '' }}">
                                <i class="far fa-globe"></i> Demandes en ligne
                                @php($pendingBookings = \App\Models\BookingRequest::query()->pending()->count())
                                @if ($pendingBookings)
                                    <span class="badge rounded-pill bg-warning text-dark ms-auto">{{ $pendingBookings }}</span>
                                @endif
                            </a>
                        @endif
                    @endcan
                    @can('planning.view')
                        <a href="{{ route('admin.planning.index') }}" class="{{ request()->routeIs('admin.planning.*') ? 'active' : '' }}">
                            <i class="far fa-calendar-week"></i> Planning
                        </a>
                    @endcan
                    @can('invoices.view')
                        <a href="{{ route('admin.invoices.index') }}" class="{{ request()->routeIs('admin.invoices.*') ? 'active' : '' }}">
                            <i class="far fa-file-invoice-dollar"></i> Factures
                        </a>
                    @endcan
                    @can('payments.create')
                        <a href="{{ route('admin.revenue.index') }}" class="{{ request()->routeIs('admin.revenue.*') ? 'active' : '' }}">
                            <i class="far fa-cash-register"></i> Recettes
                        </a>
                    @endcan
                    {{-- Other services (restaurant, beach & pool): shown once the service has a catalogue. --}}
                    @foreach (\App\Support\NavGroups::saleServices(auth()->user()) as $saleService)
                        <a href="{{ route('admin.sales.index', $saleService->slug()) }}" class="{{ request()->routeIs('admin.sales.*') && request()->route('department') === $saleService->slug() ? 'active' : '' }}">
                            <i class="far {{ $saleService->icon() }}"></i> {{ $saleService->getLabel() }}
                        </a>
                    @endforeach
                    @can('orders.manage')
                        @if (\App\Models\OrderTab::enabled())
                            <a href="{{ route('admin.orders.index') }}" class="{{ request()->routeIs('admin.orders.*') ? 'active' : '' }}">
                                <i class="far fa-concierge-bell"></i> Commandes
                            </a>
                        @endif
                    @endcan
                    @if (\App\Enums\Department::Evenements->isOffered())
                        @can('events.manage')
                            <a href="{{ route('admin.events.index') }}" class="{{ request()->routeIs('admin.events.*') ? 'active' : '' }}">
                                <i class="far fa-briefcase"></i> Réunions et événements
                            </a>
                        @endcan
                    @endif
                    @can('dashboard.revenue')
                        <a href="{{ route('admin.pilotage.index') }}" class="{{ request()->routeIs('admin.pilotage.*') ? 'active' : '' }}">
                            <i class="far fa-chart-line"></i> Pilotage
                        </a>
                    @endcan
                    @can('taxes.report')
                        <a href="{{ route('admin.tax-report.index') }}" class="{{ request()->routeIs('admin.tax-report.*') ? 'active' : '' }}">
                            <i class="far fa-percent"></i> Taxes collectées
                        </a>
                    @endcan
                    @can('expenses.access')
                        <a href="{{ route('admin.expenses.index') }}" class="{{ request()->routeIs('admin.expenses.*', 'admin.expense-categories.*') ? 'active' : '' }}">
                            <i class="far fa-receipt"></i> Dépenses
                            @can('expenses.validate')
                                @php($pendingExpenses = \App\Models\Expense::query()->pending()->count())
                                @if ($pendingExpenses)
                                    <span class="badge rounded-pill bg-warning text-dark ms-auto" title="Dépenses à valider">{{ $pendingExpenses }}</span>
                                @endif
                            @endcan
                        </a>
                    @endcan
                    @can('duty.manage')
                        <a href="{{ route('admin.duty.index') }}" class="{{ request()->routeIs('admin.duty.*') ? 'active' : '' }}">
                            <i class="far fa-user-clock"></i> Prises de service
                        </a>
                    @endcan
                    @if ($trainingUrl = $hotelInfo->trainingUrl(request()->getHost()))
                        {{-- Training (UAT) environment, set in Paramètres; opens in a new tab. --}}
                        <a href="{{ $trainingUrl }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer" data-training-link>
                            <i class="far fa-graduation-cap"></i> Formation <i class="far fa-external-link-alt ms-auto small" aria-hidden="true"></i>
                        </a>
                    @endif
                    {{-- « Site web » and « Configuration »: folding groups, one open at a time (admin.js
                         [data-nav-group]); the group of the current page starts open (client request, 2026-11-24). --}}
                    @php($siteOpen = request()->routeIs(...\App\Support\NavGroups::SITE))
                    @php($configOpen = request()->routeIs(...\App\Support\NavGroups::CONFIGURATION))
                    @php($staffOpen = request()->routeIs(...\App\Support\NavGroups::STAFF))
                    @canany(['site.manage', 'site.stats'])
                        <div class="admin-sidebar__group" data-nav-group>
                            <button type="button" class="admin-sidebar__section admin-sidebar__group-toggle" data-nav-group-toggle aria-expanded="{{ $siteOpen ? 'true' : 'false' }}" aria-controls="sidebar-group-site">
                                Site web <i class="far fa-chevron-down nav-group__chevron" aria-hidden="true"></i>
                            </button>
                            <div class="admin-sidebar__group-items" id="sidebar-group-site" @unless ($siteOpen) hidden @endunless>
                                @can('site.stats')
                                    <a href="{{ route('admin.site.stats') }}" class="{{ request()->routeIs('admin.site.stats') ? 'active' : '' }}">
                                        <i class="far fa-chart-bar"></i> Statistiques
                                    </a>
                                @endcan
                                @can('site.manage')
                                    <a href="{{ route('admin.site.home.edit') }}" class="{{ request()->routeIs('admin.site.home.*') ? 'active' : '' }}">
                                        <i class="far fa-globe"></i> Accueil du site
                                    </a>
                                    <a href="{{ route('admin.site.services.index') }}" class="{{ request()->routeIs('admin.site.services.*') ? 'active' : '' }}">
                                        <i class="far fa-concierge-bell"></i> Services
                                    </a>
                                    <a href="{{ route('admin.site.events.index') }}" class="{{ request()->routeIs('admin.site.events.*') ? 'active' : '' }}">
                                        <i class="far fa-calendar-star"></i> Événements
                                    </a>
                                    <a href="{{ route('admin.site.gallery.index') }}" class="{{ request()->routeIs('admin.site.gallery.*') ? 'active' : '' }}">
                                        <i class="far fa-images"></i> Galerie
                                    </a>
                                @endcan
                            </div>
                        </div>
                    @endcanany
                    @canany(['rooms.manage', 'settings.manage', 'catalog.manage', 'taxes.manage'])
                        <div class="admin-sidebar__group" data-nav-group>
                            <button type="button" class="admin-sidebar__section admin-sidebar__group-toggle" data-nav-group-toggle aria-expanded="{{ $configOpen ? 'true' : 'false' }}" aria-controls="sidebar-group-config">
                                Configuration <i class="far fa-chevron-down nav-group__chevron" aria-hidden="true"></i>
                            </button>
                            <div class="admin-sidebar__group-items" id="sidebar-group-config" @unless ($configOpen) hidden @endunless>
                                @can('catalog.manage')
                                    {{-- Only for the services the hotel offers (Configuration → Modules). --}}
                                    @if (\App\Enums\Department::offeredSalesServices() !== [])
                                        <a href="{{ route('admin.catalog.index') }}" class="{{ request()->routeIs('admin.catalog.*') ? 'active' : '' }}">
                                            <i class="far fa-list"></i> Catalogue des prestations
                                        </a>
                                    @endif
                                    @if (\App\Enums\Department::Evenements->isOffered())
                                        <a href="{{ route('admin.venues.index') }}" class="{{ request()->routeIs('admin.venues.*') ? 'active' : '' }}">
                                            <i class="far fa-door-open"></i> Salles
                                        </a>
                                    @endif
                                @endcan
                                @can('rooms.manage')
                                    <a href="{{ route('admin.room-types.index') }}" class="{{ request()->routeIs('admin.room-types.*') ? 'active' : '' }}">
                                        <i class="far fa-layer-group"></i> Types de chambre
                                    </a>
                                    <a href="{{ route('admin.special-rates.index') }}" class="{{ request()->routeIs('admin.special-rates.*') ? 'active' : '' }}">
                                        <i class="far fa-tags"></i> Tarifs spéciaux
                                    </a>
                                    <a href="{{ route('admin.perks.index') }}" class="{{ request()->routeIs('admin.perks.*') ? 'active' : '' }}">
                                        <i class="far fa-gift"></i> Avantages inclus
                                    </a>
                                @endcan
                                @can('taxes.manage')
                                    <a href="{{ route('admin.taxes.index') }}" class="{{ request()->routeIs('admin.taxes.*') ? 'active' : '' }}">
                                        <i class="far fa-percent"></i> Taxes et frais
                                    </a>
                                @endcan
                                @can('settings.manage')
                                    <a href="{{ route('admin.hotel.edit') }}" class="{{ request()->routeIs('admin.hotel.*') ? 'active' : '' }}">
                                        <i class="far fa-building"></i> Hôtel
                                    </a>
                                @endcan
                                @can('modules.manage')
                                    {{-- The Prestataire only (client request, 2026-11-30). --}}
                                    <a href="{{ route('admin.modules.edit') }}" class="{{ request()->routeIs('admin.modules.*') ? 'active' : '' }}">
                                        <i class="far fa-puzzle-piece"></i> Modules
                                    </a>
                                @endcan
                                @can('settings.manage')
                                    <a href="{{ route('admin.settings.edit') }}" class="{{ request()->routeIs('admin.settings.*') ? 'active' : '' }}">
                                        <i class="far fa-sliders-h"></i> Paramètres
                                    </a>
                                @endcan
                            </div>
                        </div>
                    @endcanany
                    @canany(\App\Support\NavGroups::STAFF_PERMISSIONS)
                        <div class="admin-sidebar__group" data-nav-group>
                            <button type="button" class="admin-sidebar__section admin-sidebar__group-toggle" data-nav-group-toggle aria-expanded="{{ $staffOpen ? 'true' : 'false' }}" aria-controls="sidebar-group-staff">
                                Personnel <i class="far fa-chevron-down nav-group__chevron" aria-hidden="true"></i>
                            </button>
                            <div class="admin-sidebar__group-items" id="sidebar-group-staff" @unless ($staffOpen) hidden @endunless>
                                @can('users.manage')
                                    <a href="{{ route('admin.users.index') }}" class="{{ request()->routeIs('admin.users.*') ? 'active' : '' }}">
                                        <i class="far fa-user-tie"></i> Comptes
                                    </a>
                                @endcan
                                @can('roles.manage')
                                    <a href="{{ route('admin.roles.index') }}" class="{{ request()->routeIs('admin.roles.*') ? 'active' : '' }}">
                                        <i class="far fa-user-shield"></i> Rôles
                                    </a>
                                @endcan
                                @can('activity.view')
                                    <a href="{{ route('admin.activity.index') }}" class="{{ request()->routeIs('admin.activity.*') ? 'active' : '' }}">
                                        <i class="far fa-history"></i> Journal d'activité
                                    </a>
                                @endcan
                            </div>
                        </div>
                    @endcanany
                </nav>
            </aside>
            @endunless

            <div class="admin-main">
                <header class="admin-topbar">
                    @if ($simpleUi)
                        @include('admin.layouts._simple-nav')
                    @else
                        <button type="button" class="admin-topbar__toggle" id="sidebarToggle" aria-label="Afficher/masquer le menu">
                            <i class="far fa-bars"></i>
                        </button>
                    @endif
                    <div class="admin-topbar__spacer"></div>
                    {{-- Receptionist on duty now (« prise de service »): her till gets every sale of the day. --}}
                    @php($dutyNow = auth()->user()?->canAny(['duty.take', 'duty.manage']) ? \App\Models\DutyShift::current() : null)
                    @php($onDutyMe = $dutyNow !== null && $dutyNow->user_id === auth()->id())
                    @canany(['duty.take', 'duty.manage'])
                        @php($dutyLink = auth()->user()->takesDuty() ? route('admin.duty.show') : route('admin.duty.index'))
                        @if ($dutyNow)
                            <a href="{{ $dutyLink }}" class="duty-pill" title="{{ $onDutyMe ? 'Vous êtes de service : vos encaissements vous sont attribués. Cliquez pour terminer votre service.' : 'Réceptionniste de service : les encaissements lui sont attribués' }}"><i class="far fa-user-clock"></i><span class="duty-pill__text"><span class="duty-pill__label">De service : </span>{{ $dutyNow->user?->name }}<span class="duty-pill__label"> depuis {{ $dutyNow->started_at->format('H\hi') }}</span></span></a>
                        @elseif (auth()->user()->takesDuty())
                            <a href="{{ route('admin.duty.show') }}" class="duty-pill duty-pill--none"><i class="far fa-user-clock"></i><span class="duty-pill__text">Prendre mon service</span></a>
                        @else
                            <a href="{{ route('admin.duty.index') }}" class="duty-pill duty-pill--none" title="Personne n'est de service : chaque vente reste attribuée à qui la saisit"><i class="far fa-user-clock"></i><span class="duty-pill__text">Personne de service</span></a>
                        @endif
                    @endcanany
                    <form method="POST" action="{{ route('admin.ui-mode.update') }}" class="ui-mode-switch">
                        @csrf
                        <input type="hidden" name="mode" value="{{ $simpleUi ? 'complet' : 'simple' }}">
                        <button type="submit" class="btn btn-sm btn-outline-primary" title="{{ $simpleUi ? 'Passer au mode complet (menu détaillé, tableau de bord chiffré)' : 'Passer au mode simple (accueil réception, navigation rapide)' }}">
                            <i class="far {{ $simpleUi ? 'fa-th-list' : 'fa-th-large' }}"></i><span class="ui-mode-switch__label"> {{ $simpleUi ? 'Mode complet' : 'Mode simple' }}</span>
                        </button>
                    </form>
                    <div class="admin-topbar__user">
                        <a href="{{ route('admin.profile.edit') }}" class="text-reset text-decoration-none" title="Mon profil">
                            <i class="far fa-user-circle"></i><span class="admin-topbar__username"> {{ auth()->user()?->name }}</span>
                        </a>
                        {{-- The receptionist on duty is asked whether she also ends her service (admin.js [data-logout-duty]). --}}
                        <form method="POST" action="{{ route('admin.logout') }}" @if ($onDutyMe) data-logout-duty @endif>
                            @csrf
                            @if ($onDutyMe)
                                <input type="hidden" name="end_duty" value="0" data-end-duty>
                            @endif
                            <button type="submit" class="btn btn-sm btn-outline-secondary" title="Déconnexion" aria-label="Déconnexion"><i class="far fa-sign-out-alt"></i><span class="admin-topbar__logout-label"> Déconnexion</span></button>
                        </form>
                    </div>
                </header>

                <main class="admin-content" data-live-url="{{ route('admin.live-figures') }}">
                    {{-- A page defining section "sweetalert" gets its messages and errors as SweetAlert pop-ups
                         (admin.js, #swalFlash) instead of the alert boxes below. --}}
                    @php($useSweetAlert = \Illuminate\Support\Facades\View::hasSection('sweetalert'))
                    @if ($useSweetAlert)
                        {{-- Through a variable: @json splits its argument on commas, so an inline array
                             would lose the JSON_HEX_* options (« </script> » in a message could break out). --}}
                        @php($swalFlash = ['status' => session('status'), 'errors' => $errors->all()])
                        <script type="application/json" id="swalFlash">@json($swalFlash)</script>
                    @endif
                    @if (session('status') && ! $useSweetAlert)
                        <div class="alert alert-success">{{ session('status') }}</div>
                    @endif
                    {{-- A view showing its errors inline (e.g. the assignment modal) defines section "inline-errors". --}}
                    @if ($errors->any() && ! $useSweetAlert && ! \Illuminate\Support\Facades\View::hasSection('inline-errors'))
                        <div class="alert alert-danger" data-page-errors>
                            <ul class="mb-0">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @yield('content')

                    @include('admin.layouts._vendor-footer')
                </main>

                @if ($simpleUi)
                    @include('admin.layouts._simple-tabbar')
                @endif
            </div>
        </div>

        @if (auth()->user()?->receivesCheckoutAlarm())
            {{-- End-of-stay alarm, filled by public/js/admin.js: rings continuously until check-out or
                 extension (Réception only — never the Gérant). --}}
            <div
                class="checkout-alerts"
                id="checkoutAlerts"
                data-feed-url="{{ route('admin.alerts.checkouts') }}"
                data-csrf="{{ csrf_token() }}"
                aria-live="assertive"
            ></div>
        @endif

        @if (session('receipt') && auth()->user()->can('invoices.view'))
            {{-- Right after an affectation / a réservation: receipt preview, printed from the frame (public/js/admin.js). --}}
            <div class="modal fade" id="receiptModal" tabindex="-1" aria-labelledby="receiptModalTitle" aria-hidden="true" data-auto-open>
                <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable receipt-modal">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="receiptModalTitle"><i class="far fa-receipt me-2"></i>Reçu du client — aperçu</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                        </div>
                        <div class="modal-body p-0">
                            <iframe src="{{ route('admin.receipts.show', ['reservation' => session('receipt'), 'apercu' => 1]) }}" title="Aperçu du reçu" class="receipt-frame" data-receipt-frame></iframe>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fermer</button>
                            <button type="button" class="btn btn-primary phone-hidden" data-receipt-print><i class="fas fa-print"></i> Imprimer le reçu</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        @can('affectations.manage')
            {{-- New guest requests (sent from their phone), filled by public/js/admin.js (polls every 15 s). --}}
            <div class="request-alerts" id="requestAlerts" data-feed-url="{{ route('admin.stay-requests.feed') }}" aria-live="polite"></div>
        @endcan

        @can('alerts.group_arrivals')
            {{-- Group bookings: employees expected but not arrived yet (silent, public/js/admin.js polls every 60 s). --}}
            <div class="group-arrival-alerts" id="groupArrivalAlerts" data-feed-url="{{ route('admin.alerts.group-arrivals') }}" data-groups-url="{{ auth()->user()->can('reservations.view') ? route('admin.reservation-groups.index') : '' }}" aria-live="polite"></div>
        @endcan

        <script src="{{ asset('vendor/bootstrap/popper.min.js') }}"></script>
        <script src="{{ asset('vendor/bootstrap/bootstrap.min.js') }}"></script>
        {{-- DataTables on the list tables (admin.js), vendored like the rest — no CDN at runtime. --}}
        <script src="{{ asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
        <script src="{{ asset('vendor/datatables/dataTables.min.js') }}"></script>
        <script src="{{ asset('vendor/datatables/dataTables.bootstrap5.min.js') }}"></script>
        <script src="{{ asset('vendor/datatables/dataTables.rowGroup.min.js') }}"></script>
        {{-- Section "sweetalert-confirm" loads SweetAlert for the data-confirm forms only (messages keep their boxes). --}}
        {{-- …and so does the end-of-stay alarm, whose « Valider la sortie » confirms through it. --}}
        @if (($useSweetAlert ?? false) || \Illuminate\Support\Facades\View::hasSection('sweetalert-confirm') || auth()->user()?->receivesCheckoutAlarm())
            <script src="{{ asset('vendor/sweetalert2/sweetalert2.all.min.js') }}"></script>
        @endif
        {{-- Searchable selects (Tom Select, vendored): before admin.js so its changes to the selects are mirrored. --}}
        <script src="{{ asset('vendor/tom-select/tom-select.complete.min.js') }}"></script>
        <script src="{{ \App\Support\Asset::url('app/js/select-search.js') }}"></script>
        <script src="{{ \App\Support\Asset::url('app/js/admin.js') }}"></script>
        <script src="{{ \App\Support\Asset::url('app/js/pwa.js') }}"></script>
        @stack('scripts')
    </body>
</html>
