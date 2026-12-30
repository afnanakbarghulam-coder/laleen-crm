 {{-- <aside id="layout-menu" class="layout-menu menu-vertical menu bg-menu-theme">
     <div class="app-brand demo">
         <a href="{{ route('dashboard') }}" class="app-brand-link">
             <span class="app-brand-logo demo mx-1">
                 <img src="{{ asset('images/laleen logo1.PNG') }}" alt="Logo" style="width: 56px; height: 56px">
             </span>
             <span class="app-brand-text demo menu-text">Laleen Ops</span>
         </a>

         <a href="javascript:void(0);" class="layout-menu-toggle menu-link text-large ms-auto">
             <i class="bx bx-chevron-left d-block d-xl-none align-middle"></i>
         </a>
     </div>

     <div class="menu-divider mt-0"></div>

     <ul class="menu-inner py-1">
         <!-- Dashboard -->
         <li class="menu-item {{ request()->routeIs('dashboard') ? 'active' : '' }}">
             <a href="{{ route('dashboard') }}" class="menu-link">
                 <i class="menu-icon tf-icons bx bx-home-smile"></i>
                 <div class="text-truncate" data-i18n="Dashboard">Dashboard</div>
             </a>
         </li>

         <!-- Leads -->
         <li class="menu-header small text-uppercase">
             <span class="menu-header-text">Leads</span>
         </li>

         <li class="menu-item {{ request()->routeIs('leads.index') ? 'active' : '' }}">
             <a href="{{ route('leads.index') }}" class="menu-link">
                 <i class="menu-icon tf-icons bx bx-user-plus"></i>
                 <div class="text-truncate">Leads</div>
             </a>
         </li>

         <li class="menu-header small text-uppercase">
             <span class="menu-header-text">Bookings</span>
         </li>

         <li class="menu-item {{ request()->routeIs('appointments.index') ? 'active' : '' }}">
             <a href="{{ route('appointments.index') }}" class="menu-link">
                 <i class="menu-icon tf-icons bx bx-calendar"></i>
                 <div class="text-truncate" data-i18n="Tables">Bookings</div>
             </a>
         </li>

         <li class="menu-item {{ request()->routeIs('appointments.revenue.*') ? 'active' : '' }}">
             <a href="{{ route('appointments.revenue.index') }}" class="menu-link">
                 <i class="menu-icon tf-icons bx bx-money"></i>
                 <div class="text-truncate" data-i18n="Tables">Finance</div>
             </a>
         </li>

         <li class="menu-item {{ request()->routeIs('users.index') ? 'active' : '' }}">
             <a href="{{ route('users.index') }}" class="menu-link">
                 <i class="menu-icon tf-icons bx bx-group"></i>
                 <div class="text-truncate" data-i18n="Tables">Users</div>
             </a>
         </li>

         <li class="menu-item {{ request()->routeIs('staffs.index') ? 'active' : '' }}">
             <a href="{{ route('staffs.index') }}" class="menu-link">
                 <i class="menu-icon tf-icons bx bx-group"></i>
                 <div class="text-truncate" data-i18n="Tables">Staff Management</div>
             </a>
         </li>

         <li class="menu-item {{ request()->routeIs('appointments.calendar') ? 'active' : '' }}">
             <a href="{{ route('appointments.calendar') }}" class="menu-link">
                 <i class="menu-icon tf-icons bx bx-calendar-check"></i>
                 <div class="text-truncate" data-i18n="Tables">Enhanced Calendar</div>
             </a>
         </li>

         <li class="menu-item {{ request()->routeIs('services.index') ? 'active' : '' }}">
             <a href="{{ route('services.index') }}" class="menu-link">
                 <i class="menu-icon tf-icons bx bx-calendar-check"></i>
                 <div class="text-truncate" data-i18n="Tables">Services</div>
             </a>
         </li>

     </ul>
 </aside> --}}








 <aside id="layout-menu" class="layout-menu menu-vertical">

     <style>
         /* ===== SIDEBAR MODERN DESIGN ===== */

         #layout-menu {
             background: #1a1512;
             color: #cbb8b0;
             width: 260px;
             border-right: 1px solid rgba(217, 143, 131, 0.14);
         }

         #layout-menu .app-brand {
             padding: 20px 18px;
             border-bottom: 1px solid rgba(217, 143, 131, 0.14);
         }

         #layout-menu .app-brand-text {
             color: #e79a91;
             font-family: 'Playfair Display', serif;
             font-weight: 700;
             font-size: 18px;
         }

         #layout-menu .menu-inner {
             padding: 15px 10px;
         }

         #layout-menu .menu-header-text {
             color: #8a7d76;
             font-size: 11px;
             letter-spacing: 1px;
         }

         #layout-menu .menu-link {
             border-radius: 10px;
             margin: 3px 0;
             padding: 10px 14px;
             transition: all 0.25s ease;
             color: #cbb8b0;
         }

         #layout-menu .menu-link i {
             font-size: 18px;
         }

         #layout-menu .menu-link:hover {
             background: rgba(217, 143, 131, 0.08);
             color: #e79a91;
             transform: translateX(4px);
         }

         /* ACTIVE ITEM */
         #layout-menu .menu-item.active>.menu-link {
             background: linear-gradient(135deg, #d98f83, #c19a8c);
             color: #241a16;
             box-shadow: 0 6px 18px rgba(217, 143, 131, 0.25);
         }

         #layout-menu .menu-item.active i {
             color: #241a16;
         }

         .menu-divider {
             border-top: 1px solid rgba(217, 143, 131, 0.14);
         }

         #layout-menu .menu-inner-shadow,
         .menu-inner-shadow {
             display: none !important;
             background: none !important;
         }

         /* Minimal sidebar collapse toggle */
         .sidebar-toggle-btn {
             width: 30px;
             height: 30px;
             border-radius: 8px;
             display: inline-flex;
             align-items: center;
             justify-content: center;
             background: rgba(217, 143, 131, 0.1);
             color: #e79a91;
             border: none;
             flex-shrink: 0;
             transition: all .2s ease;
             cursor: pointer;
         }

         .sidebar-toggle-btn:hover {
             background: rgba(217, 143, 131, 0.18);
         }

         .sidebar-toggle-btn i {
             font-size: 16px;
             transition: transform .3s ease;
         }

         html.sidebar-collapsed .sidebar-toggle-btn i {
             transform: rotate(180deg);
         }

         /* Collapsed sidebar state */
         html.sidebar-collapsed #layout-menu {
             width: 78px;
             overflow: hidden;
         }

         html.sidebar-collapsed #layout-menu .app-brand-link,
         html.sidebar-collapsed #layout-menu .menu-link > div,
         html.sidebar-collapsed #layout-menu .menu-header-text {
             display: none !important;
         }

         html.sidebar-collapsed #layout-menu .app-brand {
             justify-content: center;
             padding: 16px 0;
         }

         html.sidebar-collapsed #layout-menu .app-brand .sidebar-toggle-btn {
             margin-left: 0 !important;
         }

         html.sidebar-collapsed #layout-menu .menu-link {
             justify-content: center;
             padding: 10px 0;
         }

         html.sidebar-collapsed #layout-menu .menu-link i {
             margin-right: 0 !important;
             font-size: 20px;
         }

         html.sidebar-collapsed.layout-menu-fixed .layout-page {
             padding-inline-start: 78px !important;
         }
     </style>

     <div class="app-brand d-flex align-items-center">
         <a href="{{ auth()->user()?->defaultLandingUrl() ?? route('dashboard') }}" class="app-brand-link d-flex align-items-center text-decoration-none">
             <img src="{{ asset('images/laleen logo1.PNG') }}" alt="Logo"
                 style="width: 46px; height: 46px; border-radius: 8px;">
             <span class="app-brand-text ms-2">Laleen Ops</span>
         </a>

         <button type="button" id="sidebarToggleBtn" class="sidebar-toggle-btn ms-auto" title="Collapse sidebar">
             <i class="bx bx-chevron-left"></i>
         </button>

         <button type="button"
                 id="mobileSidebarCloseBtn"
                 class="laleen-mobile-close-btn laleen-mobile-only ms-auto"
                 aria-label="Close navigation menu"
                 title="Close menu">
             <i class="bx bx-x"></i>
         </button>
     </div>

     <div class="menu-divider mt-0"></div>

     <ul class="menu-inner py-1">

         <!-- 1. Dashboard -->
         @moduleView('dashboard')
             <li class="menu-item {{ request()->routeIs('dashboard') ? 'active' : '' }}">
                 <a href="{{ route('dashboard') }}" class="menu-link">
                     <i class="bx bx-home-smile me-2"></i>
                     <div>Dashboard</div>
                 </a>
             </li>
         @endmoduleView

         {{-- 2. AI Chief of Staff (Command Center + @Laleen_bot) — Strictly Admin-Only --}}
         @if (auth()->user()?->isAdmin())
             <li class="menu-item {{ request()->routeIs('command-center.*') || request()->routeIs('admin.ai-ea.*') ? 'active' : '' }}">
                 <a href="{{ route('command-center.index') }}" class="menu-link">
                     <i class="bx bx-radar me-2"></i>
                     <div class="d-flex align-items-center justify-content-between w-100">
                         <span>AI Chief of Staff</span>
                         @if (($sidebarEaEscalatedCount ?? 0) > 0)
                             <span style="font-size: 10px; font-weight: 700; line-height: 1; padding: 3px 7px; border-radius: 999px; background: rgba(244, 63, 94, 0.2); color: #fda4af; border: 1px solid rgba(244, 63, 94, 0.42);">
                                 {{ $sidebarEaEscalatedCount }}
                             </span>
                         @else
                             <span style="font-size: 9px; font-weight: 700; letter-spacing: 0.06em; padding: 2px 6px; border-radius: 999px; background: rgba(217, 143, 131, 0.18); color: #e79a91; border: 1px solid rgba(201, 166, 107, 0.45);">AI</span>
                         @endif
                     </div>
                 </a>
             </li>
         @endif

         {{-- 2B. EA Management Accountability Inbox (Routes directly to Staff Profile EA Inbox tab) --}}
         @if (auth()->check() && ! auth()->user()->isAdmin())
             @php
                 $isProfileEaInboxActive = request()->routeIs('ea-management.*')
                     || (request()->routeIs('portal.profile') && request()->query('tab') === 'ea_inbox');
             @endphp
             <li class="menu-item {{ $isProfileEaInboxActive ? 'active' : '' }}">
                 <a href="{{ \Illuminate\Support\Facades\Route::has('portal.profile') ? route('portal.profile', ['tab' => 'ea_inbox']) : route('ea-management.index') }}" class="menu-link">
                     <i class="bx bx-shield-quarter me-2"></i>
                     <div class="d-flex align-items-center justify-content-between w-100">
                         <span>EA Inbox</span>
                         @if (($sidebarEaActionRequiredCount ?? 0) > 0)
                             <span id="sidebarEaActionBadge"
                                 style="font-size: 10.5px; font-weight: 700; line-height: 1; padding: 3px 7px; border-radius: 999px; background: rgba(244, 63, 94, 0.22); color: #fda4af; border: 1px solid rgba(244, 63, 94, 0.42);">
                                 {{ $sidebarEaActionRequiredCount }}
                             </span>
                         @endif
                     </div>
                 </a>
             </li>
         @endif

         <!-- 3. Leads -->
         @moduleView('leads')
             <li class="menu-item {{ request()->routeIs('leads.*') ? 'active' : '' }}">
                 <a href="{{ route('leads.index') }}" class="menu-link">
                     <i class="bx bx-user-plus me-2"></i>
                     <div class="d-flex align-items-center justify-content-between w-100">
                         <span>Leads</span>
                         @if (($sidebarPendingFollowupsCount ?? 0) > 0)
                             <span id="sidebarLeadsFollowupBadge"
                                 style="font-size: 10.5px; font-weight: 700; line-height: 1; padding: 3px 7px; border-radius: 999px; background: rgba(212, 163, 115, 0.16); color: #f3d9a4; border: 1px solid rgba(212, 163, 115, 0.36);">
                                 {{ $sidebarPendingFollowupsCount }}
                             </span>
                         @endif
                     </div>
                 </a>
             </li>
         @endmoduleView

         <!-- 4. Bookings -->
         @moduleView('bookings')
             <li class="menu-item {{ request()->routeIs('appointments.index') ? 'active' : '' }}">
                 <a href="{{ route('appointments.index') }}" class="menu-link">
                     <i class="bx bx-calendar me-2"></i>
                     <div>Bookings</div>
                 </a>
             </li>
         @endmoduleView

         <!-- 5. Enhanced Calendar -->
         @moduleView('calendar')
             <li class="menu-item {{ request()->routeIs('appointments.calendar') ? 'active' : '' }}">
                 <a href="{{ route('appointments.calendar') }}" class="menu-link">
                     <i class="bx bx-calendar-check me-2"></i>
                     <div>Enhanced Calendar</div>
                 </a>
             </li>
         @endmoduleView

         <!-- 6. Finance -->
         @if (auth()->user()?->canView('finance') || auth()->user()?->isSalonManager())
             <li class="menu-item {{ request()->routeIs('appointments.revenue.*') || request()->routeIs('finance.eod-close.*') ? 'active' : '' }}">
                 <a href="{{ route('appointments.revenue.index', auth()->user()?->isSalonManager() && !auth()->user()?->canView('finance') ? ['tab' => 'sales-ledger'] : []) }}" class="menu-link">
                     <i class="bx bx-money me-2"></i>
                     <div>Finance</div>
                 </a>
             </li>
         @endif

         <!-- 7. Clients -->
         @moduleView('clients')
             <li class="menu-item {{ request()->routeIs('customers.*') ? 'active' : '' }}">
                 <a href="{{ route('customers.index') }}" class="menu-link">
                     <i class="bx bx-id-card me-2"></i>
                     <div>Clients</div>
                 </a>
             </li>
         @endmoduleView

         <!-- 8. Staff Management -->
         @moduleView('staff')
             <li class="menu-item {{ request()->routeIs('staffs.*') || request()->routeIs('shifts.*') || request()->routeIs('users.*') || request()->routeIs('portal.admin-preview') || request()->routeIs('portal.admin-preview-user') ? 'active' : '' }}">
                 <a href="{{ route('staffs.index') }}" class="menu-link">
                     <i class="bx bx-user me-2"></i>
                     <div>Staff Management</div>
                 </a>
             </li>
         @endmoduleView

         <!-- 9. Services (or Monthly Offers fallback for operational users without full Services catalog access) -->
         @if (auth()->user()?->canView('services'))
             <li class="menu-item {{ request()->routeIs('services.*') || request()->routeIs('combos.*') || request()->routeIs('offers.*') ? 'active' : '' }}">
                 <a href="{{ route('services.index') }}" class="menu-link">
                     <i class="bx bx-briefcase me-2"></i>
                     <div>Services</div>
                 </a>
             </li>
         @elseif (auth()->user()?->canViewMonthlyOffers() && !auth()->user()?->isSalonStaff())
             <li class="menu-item {{ request()->routeIs('offers.*') ? 'active' : '' }}">
                 <a href="{{ route('offers.index') }}" class="menu-link">
                     <i class="bx bx-purchase-tag-alt me-2"></i>
                     <div>Monthly Offers</div>
                 </a>
             </li>
         @endif

         <!-- 10. Products -->
         @moduleView('products')
             <li class="menu-item {{ request()->routeIs('products.*') ? 'active' : '' }}">
                 <a href="{{ route('products.index') }}" class="menu-link">
                     <i class="bx bx-package me-2"></i>
                     <div>Products</div>
                 </a>
             </li>
         @endmoduleView

         <!-- 11. Stock -->
         @moduleView('stock')
             <li class="menu-item {{ request()->routeIs('stock.*') ? 'active' : '' }}">
                 <a href="{{ route('stock.index') }}" class="menu-link">
                     <i class="bx bx-box me-2"></i>
                     <div>Stock</div>
                 </a>
             </li>
         @endmoduleView

         <!-- 11. KPIs -->
         @moduleView('kpis')
             <li class="menu-item {{ request()->routeIs('kpi.hub') || request()->routeIs('kpi.staff-sales.*') ? 'active' : '' }}">
                 <a href="{{ route('kpi.hub') }}" class="menu-link">
                     <i class="bx bx-line-chart me-2"></i>
                     <div>KPIs</div>
                 </a>
             </li>
         @endmoduleView

         <!-- 12. Operations (or direct Marketing Content workspace for authenticated roles without Operations access) -->
         @moduleView('operations')
             <li class="menu-item {{ request()->routeIs('operations.*') || request()->routeIs('kpi.operations') || request()->routeIs('kpis.operations') || request()->routeIs('kpi.marketing.*') || request()->routeIs('marketing.*') || request()->routeIs('kpi.social-media.*') || request()->routeIs('kpi.social-media-management.*') || request()->routeIs('kpi.customer-service.*') || request()->routeIs('kpi.salon-staff.*') || request()->routeIs('kpi.ads.*') || request()->routeIs('kpi.ads-plan.*') || request()->routeIs('kpi.agents.*') || request()->routeIs('kpi.chat-eval.*') || request()->routeIs('kpi.content.*') || request()->routeIs('kpi.content-calendar.*') || request()->routeIs('kpi.evaluations.*') || request()->routeIs('kpi.branch-evaluation.*') ? 'active' : '' }}">
                 <a href="{{ route('operations.index') }}" class="menu-link">
                     <i class="bx bx-cog me-2"></i>
                     <div>Operations</div>
                 </a>
             </li>
         @else
             @auth
                 <li class="menu-item {{ request()->routeIs('kpi.social-media.*') || request()->routeIs('kpi.social-media-management.*') || request()->routeIs('marketing.content.*') || request()->routeIs('marketing.social-media-management.*') || request()->routeIs('kpi.content-calendar.*') || request()->routeIs('kpi.content.*') ? 'active' : '' }}">
                     <a href="{{ route('marketing.content.index') }}" class="menu-link">
                         <i class="bx bx-palette me-2"></i>
                         <div>Marketing Content</div>
                     </a>
                 </li>
             @endauth
         @endmoduleView

         <!-- 12. Ecommerce -->
         @moduleView('ecommerce')
             <li class="menu-item {{ request()->routeIs('ecommerce.*') ? 'active' : '' }}">
                 <a href="{{ route('ecommerce.index') }}" class="menu-link">
                     <i class="bx bx-store-alt me-2"></i>
                     <div>Ecommerce</div>
                 </a>
             </li>
         @endmoduleView

         <!-- 13. Legal Tasks -->
         @moduleView('legal_tasks')
             <li class="menu-item {{ request()->routeIs('legal.*') ? 'active' : '' }}">
                 <a href="{{ route('legal.tasks.index') }}" class="menu-link">
                     <i class="bx bx-check-shield me-2"></i>
                     <div>Legal Tasks</div>
                 </a>
             </li>
         @endmoduleView

         <!-- 14. CRM Guide & SOPs -->
         @moduleView('guide')
             <li class="menu-item {{ request()->routeIs('guide.*') ? 'active' : '' }}">
                 <a href="{{ route('guide.index') }}" class="menu-link">
                     <i class="bx bx-book-open me-2"></i>
                     <div>CRM Guide &amp; SOPs</div>
                 </a>
             </li>
         @endmoduleView

         @php
             $sbUser = auth()->user();
             $showSidebarMyProfile = $sbUser && (
                 $sbUser->isSalonStaff()
                 || in_array(strtolower((string) $sbUser->role), ['agent', 'manager', 'salon_manager', 'sales_coordinator', 'marketing_specialist', 'social_media_editor', 'social_media_agent', 'legal_team', 'admin', 'owner', 'super_admin', 'staff'], true)
                 || ($sbUser->relationLoaded('staff') ? $sbUser->staff !== null : $sbUser->staff()->exists())
             );
             $isSidebarMyProfileActive = request()->routeIs('portal.*') && request()->query('tab') !== 'ea_inbox';
         @endphp
         @if ($showSidebarMyProfile && \Illuminate\Support\Facades\Route::has('portal.profile'))
             <li class="menu-divider my-2"></li>
             <li class="menu-item {{ $isSidebarMyProfileActive ? 'active' : '' }}">
                 <a href="{{ route('portal.profile') }}" class="menu-link">
                     <i class="bx bx-user-circle me-2"></i>
                     <div>My Profile</div>
                 </a>
             </li>
         @endif

     </ul>
 </aside>

 <script>
     (function () {
         var btn = document.getElementById('sidebarToggleBtn');
         if (!btn) return;
         btn.addEventListener('click', function () {
             var collapsed = document.documentElement.classList.toggle('sidebar-collapsed');
             try { localStorage.setItem('sidebarCollapsed', collapsed ? '1' : '0'); } catch (e) {}
         });
     })();
 </script>
