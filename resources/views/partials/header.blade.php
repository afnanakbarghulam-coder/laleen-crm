<nav class="layout-navbar container-xxl navbar navbar-expand-xl navbar-detached align-items-center bg-navbar-theme"
    id="layout-navbar">

    @php
        $rawMobileTitle = trim((string) $__env->yieldContent('title', 'Laleen Ops'));
        $mobilePageTitle = trim((string) preg_replace('/\s*[—–-]\s*(Laleen Ops|@Laleen_bot|Laleen CRM).*$/iu', '', $rawMobileTitle)) ?: 'Laleen Ops';
    @endphp

    <!-- Mobile-Only Hamburger + Brand/Title (< 1024px) -->
    <div class="laleen-mobile-header-left laleen-mobile-only">
        <button type="button"
                id="mobileMenuOpenBtn"
                class="laleen-mobile-hamburger"
                aria-label="Open navigation menu"
                aria-controls="layout-menu"
                aria-expanded="false">
            <i class="bx bx-menu"></i>
        </button>

        <a href="{{ auth()->user()?->defaultLandingUrl() ?? route('dashboard') }}"
           id="mobileHeaderBrand"
           class="laleen-mobile-brand"
           title="{{ $mobilePageTitle }}">
            <img src="{{ asset('images/laleen logo1.PNG') }}" alt="Laleen Ops" class="laleen-mobile-brand-logo">
            <span class="laleen-mobile-brand-title">{{ $mobilePageTitle }}</span>
        </a>
    </div>

    <!-- Tablet-Only Sneat Menu Toggle (1024px–1199px; hidden on desktop >=1200px and mobile <1024px) -->
    <div class="layout-menu-toggle navbar-nav align-items-xl-center me-3 me-xl-0 d-none d-lg-flex d-xl-none">
        <a class="nav-item nav-link px-0 me-xl-4" href="#">
            <i class="bx bx-menu bx-sm"></i>
        </a>
    </div>

    @php
        // Back button steps back one level at a time within the current module,
        // and is hidden entirely once you're on that module's first/landing page
        // (e.g. the KPI hub, Operations hub, or Products' index). Computed as an explicit target
        // per route (not history.back()) so it's independent of navigation path.
        $routeName = request()->route() ? request()->route()->getName() : '';
        $backTarget = null;

        if (str_starts_with($routeName, 'kpi.')) {
            $seg = explode('.', $routeName)[1] ?? 'hub';
            if ($seg === 'content-calendar') {
                $backTarget = route('kpi.social-media.index');
            } elseif ($seg === 'social-media-management') {
                $backTarget = (auth()->user()?->canView('operations') || auth()->user()?->canView('kpis')) ? route('kpi.marketing.index') : null;
            } elseif ($seg === 'social-media') {
                $smBackParams = array_filter(request()->only(['month', 'specialist']), fn ($v) => $v !== null && $v !== '');
                if ($routeName === 'kpi.social-media.index') {
                    $backTarget = (auth()->user()?->canView('operations') || auth()->user()?->canView('kpis')) ? route('kpi.marketing.index') : null;
                } elseif (in_array($routeName, ['kpi.social-media.dm-management', 'kpi.social-media.inbound-queries'], true)) {
                    $backTarget = route('marketing.social-media-management.index', $smBackParams);
                } else {
                    $backTarget = route('kpi.social-media.index', $smBackParams);
                }
            } elseif ($seg !== 'hub' && $seg !== 'operations') {
                $rootUrl = \Illuminate\Support\Facades\Route::has("kpi.$seg.index")
                    ? route("kpi.$seg.index")
                    : route('kpi.operations');
                $backTarget = $routeName === "kpi.$seg.index" ? route('kpi.operations') : $rootUrl;
            }
        } elseif ($routeName === 'marketing.social-media-management.index' || $routeName === 'marketing.content.index' || $routeName === 'marketing.ads.index') {
            $backTarget = (auth()->user()?->canView('operations') || auth()->user()?->canView('kpis')) ? route('kpi.marketing.index') : null;
        } elseif (str_starts_with($routeName, 'appointments.revenue')) {
            $backTarget = $routeName === 'appointments.revenue.index' ? null : route('appointments.revenue.index');
        } elseif ($routeName === 'appointments.calendar') {
            $backTarget = null;
        } elseif ($routeName === 'sales.create') {
            // The walk-in "New Sale" quick-sale form is only ever reached
            // from the Enhanced Calendar's "Add" menu, not the Bookings
            // list, so it should return there instead of the generic
            // Bookings index the branch below falls back to.
            $backTarget = route('appointments.calendar');
        } elseif (str_starts_with($routeName, 'appointments') || str_starts_with($routeName, 'sales') || str_starts_with($routeName, 'staff-blocks')) {
            $backTarget = $routeName === 'appointments.index' ? null : route('appointments.index');
        } elseif (str_starts_with($routeName, 'leads')) {
            $backTarget = $routeName === 'leads.index' ? null : route('leads.index');
        } elseif (str_starts_with($routeName, 'customers')) {
            $backTarget = $routeName === 'customers.index' ? null : route('customers.index');
        } elseif (str_starts_with($routeName, 'users')) {
            $backTarget = $routeName === 'users.index' ? null : route('users.index');
        } elseif ($routeName === 'portal.admin-preview') {
            $backTarget = route('users.index');
        } elseif (str_starts_with($routeName, 'staffs') || str_starts_with($routeName, 'shifts')) {
            $backTarget = $routeName === 'staffs.index' ? null : route('staffs.index');
        } elseif (str_starts_with($routeName, 'services') || str_starts_with($routeName, 'service-categories')) {
            $backTarget = $routeName === 'services.index' ? null : route('services.index');
        } elseif (str_starts_with($routeName, 'products')) {
            $backTarget = $routeName === 'products.index' ? null : route('products.index');
        } elseif (str_starts_with($routeName, 'guide.')) {
            $prevUrl = url()->previous();
            $currentUrl = url()->current();
            $backTarget = ($prevUrl && $prevUrl !== $currentUrl && str_starts_with($prevUrl, url('/')))
                ? $prevUrl
                : (auth()->user()?->defaultLandingUrl() ?? route('dashboard'));
        }
    @endphp

    <div class="navbar-nav-right d-flex align-items-center" id="navbar-collapse">

        @if ($backTarget)
            <!-- Back (hidden on each module's own root/index page) -->
            <a href="{{ $backTarget }}" class="navbar-back-btn me-3" title="Go back">
                <i class="bx bx-arrow-back"></i>
            </a>
        @endif

        <div class="navbar-nav align-items-center">
        </div>

        <ul class="navbar-nav flex-row align-items-center ms-auto">

            {{-- If user NOT logged in --}}
            @guest
                <li class="nav-item">
                    <a href="{{ route('login') }}" class="nav-link fw-bold">
                        <i class="bx bx-log-in-circle me-1"></i> Login
                    </a>
                </li>

                <li class="nav-item ms-3">
                    <a href="{{ route('register') }}" class="nav-link fw-bold">
                        <i class="bx bx-user-plus me-1"></i> Register
                    </a>
                </li>
            @endguest

            {{-- If user IS logged in --}}
            @auth
                @moduleView('guide')
                    <li class="nav-item me-2">
                        <a href="{{ route('guide.index') }}"
                            class="btn btn-sm d-inline-flex align-items-center gap-1 px-2.5 py-1 laleen-header-guide-btn {{ request()->routeIs('guide.*') ? 'active' : '' }}"
                            style="border-radius: 999px; font-size: 12.5px; font-weight: 600; border: 1px solid rgba(217, 143, 131, 0.32); background: {{ request()->routeIs('guide.*') ? 'rgba(217, 143, 131, 0.22)' : 'rgba(36, 30, 28, 0.65)' }}; color: #f3d9d2;"
                            title="Open CRM Guide &amp; Role SOPs">
                            <i class="bx bx-help-circle"></i>
                            <span class="laleen-header-guide-label">Guide</span>
                        </a>
                    </li>
                @endmoduleView
                <li class="nav-item navbar-dropdown dropdown-user dropdown">
                   <a class="nav-link dropdown-toggle hide-arrow d-flex align-items-center laleen-header-user-trigger" data-bs-toggle="dropdown">
                        {{-- User Name --}}
                        <span class="me-2 fw-semibold laleen-header-username"> {{ auth()->user()->name }}</span>

                        <div class="avatar avatar-online">
                            @include('partials.avatar', [
                                'src' => auth()->user()->profile_photo,
                                'name' => auth()->user()->name,
                                'size' => 38,
                            ])
                        </div>
                    </a>

                    <ul class="dropdown-menu dropdown-menu-end">
                        @php
                            $hdrUser = auth()->user();
                            $showMyProfileLink = $hdrUser && (
                                $hdrUser->isSalonStaff()
                                || in_array(strtolower((string) $hdrUser->role), ['agent', 'manager', 'admin', 'owner', 'super_admin', 'staff', 'marketing_specialist', 'social_media_editor', 'social_media_agent', 'social_media_specialist'], true)
                                || ($hdrUser->relationLoaded('staff') ? $hdrUser->staff !== null : $hdrUser->staff()->exists())
                            );
                        @endphp
                        @if ($showMyProfileLink && \Illuminate\Support\Facades\Route::has('portal.profile'))
                            <li>
                                <a class="dropdown-item" href="{{ route('portal.profile') }}">
                                    <i class="bx bx-id-card me-2"></i> My Profile
                                </a>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                        @endif
                        <li>
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button class="dropdown-item text-danger">
                                    <i class="bx bx-log-out me-2"></i> Logout
                                </button>
                            </form>
                        </li>
                    </ul>
                </li>
            @endauth

        </ul>

    </div>

</nav>
