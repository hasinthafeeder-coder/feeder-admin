<!doctype html>
<html lang="zxx">

<head>
    <!-- Required meta tags -->
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no" />

    <!-- Links Of CSS File -->
    <link rel="stylesheet" href="{{ asset('assets/css/sidebar-menu.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/simplebar.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/prism.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/quill.snow.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/remixicon.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/swiper-bundle.min.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/jsvectormap.min.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/style.css') }}" />

    <!-- DataTables CSS -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" />

    @include('feeder::branding.head', ['portalName' => \Feeder\Core\Support\Branding\PortalBrand::ADMIN])
    @stack('styles')
    <style>
        #layout-menu .menu-item>.menu-toggle::after {
            transform: translateY(-50%) rotate(45deg);
        }

        #layout-menu .menu-item.open>.menu-toggle::after {
            transform: translateY(-50%) rotate(135deg);
        }

        #layout-menu .menu-link.active,
        #layout-menu .menu-link.active .title,
        #layout-menu .menu-sub .menu-link.active {
            color: #EF4923;
            font-weight: 600;
        }

        #layout-menu .menu-link.active .menu-icon {
            color: #EF4923;
        }
    </style>
    <link rel="stylesheet" href="{{ asset('assets/css/feeder-theme.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/feeder-branding.css') }}" />
</head>

<body class="bg-body-bg">
    @include('feeder::branding.theme-boot')
    @include('feeder::branding.preloader')

    <!-- Start Sidebar Area -->
    <div class="sidebar-area" id="sidebar-area">
        <div class="logo position-relative d-flex align-items-center justify-content-between">
            @php
                $logoHref = auth()->check()
                    ? app(\App\Services\Auth\LoginRedirectService::class)->resolveDestination(auth()->user())
                    : route('dashboard');
            @endphp
            <a href="{{ $logoHref }}" class="d-block text-decoration-none position-relative">
                <img src="{{ asset('assets/images/logo-icon.png') }}" alt="logo-icon" />
            </a>
            <button
                class="sidebar-burger-menu-close bg-transparent py-3 border-0 opacity-0 z-n1 position-absolute top-50 end-0 translate-middle-y"
                id="sidebar-burger-menu-close">
                <span class="border-1 d-block for-dark-burger"
                    style="
              border-bottom: 1px solid #475569;
              height: 1px;
              width: 25px;
              transform: rotate(45deg);
            "></span>
                <span class="border-1 d-block for-dark-burger"
                    style="
              border-bottom: 1px solid #475569;
              height: 1px;
              width: 25px;
              transform: rotate(-45deg);
            "></span>
            </button>
            <button class="sidebar-burger-menu bg-transparent p-0 border-0" id="sidebar-burger-menu">
                <span class="border-1 d-block for-dark-burger"
                    style="border-bottom: 1px solid #475569; height: 1px; width: 25px"></span>
                <span class="border-1 d-block for-dark-burger"
                    style="
              border-bottom: 1px solid #475569;
              height: 1px;
              width: 25px;
              margin: 6px 0;
            "></span>
                <span class="border-1 d-block for-dark-burger"
                    style="border-bottom: 1px solid #475569; height: 1px; width: 25px"></span>
            </button>
        </div>

        <aside id="layout-menu" class="layout-menu menu-vertical menu active" data-simplebar>
            @php
                $menu =
                    $menu ??
                    (auth()->check()
                        ? app(\Feeder\Core\Authorization\Services\MenuService::class)->getForUser(auth()->user())
                        : new \Feeder\Core\Authorization\Menu\Menu());
            @endphp
            <ul class="menu-inner">
                @foreach ($menu->getSections() as $section)
                    <li class="menu-title small text-uppercase">
                        <span class="menu-title-text">{{ $section->getTitle() }}</span>
                    </li>

                    @foreach ($section->getItems() as $item)
                        @php
                            $isOpen = false;
                            $isActive = false;

                            if ($item->hasChildren()) {
                                foreach ($item->getChildren() as $child) {
                                    if (
                                        $child->getRoute() &&
                                        Route::has($child->getRoute()) &&
                                        request()->routeIs($child->getRoute())
                                    ) {
                                        $isOpen = true;
                                    }
                                }

                                if (
                                    !$isOpen &&
                                    $item->getRoute() &&
                                    Route::has($item->getRoute()) &&
                                    request()->routeIs($item->getRoute())
                                ) {
                                    $isOpen = true;
                                }
                            } elseif ($item->getRoute() && Route::has($item->getRoute())) {
                                $isActive = request()->routeIs($item->getRoute());
                            }

                            $badge = $item->getBadge(auth()->user());
                        @endphp

                        @if ($item->hasChildren())
                            <li class="menu-item {{ $isOpen ? 'open' : '' }}">
                                <a href="javascript:void(0);" class="menu-link menu-toggle">
                                    @if ($item->getIcon())
                                        <span class="material-symbols-outlined menu-icon">{{ $item->getIcon() }}</span>
                                    @endif

                                    <span class="title">{{ $item->getTitle() }}</span>

                                    @if ($badge !== null)
                                        <span class="count">{{ $badge }}</span>
                                    @endif
                                </a>

                                <ul class="menu-sub">
                                    @foreach ($item->getChildren() as $child)
                                        @if ($child->getRoute() && Route::has($child->getRoute()))
                                            @php
                                                $childActive = request()->routeIs($child->getRoute());
                                            @endphp
                                            <li class="menu-item {{ $childActive ? 'active' : '' }}">
                                                <a href="{{ route($child->getRoute()) }}"
                                                    class="menu-link {{ $childActive ? 'active' : '' }}">
                                                    {{ $child->getTitle() }}
                                                </a>
                                            </li>
                                        @elseif(!$child->getRoute())
                                            <li class="menu-item">
                                                <span class="menu-link">
                                                    {{ $child->getTitle() }}
                                                </span>
                                            </li>
                                        @endif
                                    @endforeach
                                </ul>
                            </li>
                        @elseif ($item->getRoute() && Route::has($item->getRoute()))
                            <li class="menu-item {{ $isActive ? 'active' : '' }}">
                                <a href="{{ route($item->getRoute()) }}"
                                    class="menu-link {{ $isActive ? 'active' : '' }}">
                                    @if ($item->getIcon())
                                        <span class="material-symbols-outlined menu-icon">{{ $item->getIcon() }}</span>
                                    @endif

                                    <span class="title">{{ $item->getTitle() }}</span>

                                    @if ($badge !== null)
                                        <span class="count">{{ $badge }}</span>
                                    @endif
                                </a>
                            </li>
                        @endif
                    @endforeach

                    {{-- Temporary: Dashboard Test prototype, Super Admin only --}}
                    @if ($loop->first)
                        @can('dashboard-test.preview')
                            <li class="menu-item {{ request()->routeIs('dashboard-test') ? 'active' : '' }}">
                                <a href="{{ route('dashboard-test') }}"
                                    class="menu-link {{ request()->routeIs('dashboard-test') ? 'active' : '' }}">
                                    <span class="material-symbols-outlined menu-icon">science</span>
                                    <span class="title">Dashboard Test</span>
                                </a>
                            </li>
                        @endcan
                    @endif
                @endforeach

                {{-- Logout Button --}}
                <li class="menu-item">
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <a href="{{ route('logout') }}" class="menu-link"
                            onclick="event.preventDefault(); this.closest('form').submit();">
                            <span class="material-symbols-outlined menu-icon">logout</span>
                            <span class="title">Logout</span>
                        </a>
                    </form>
                </li>
            </ul>
        </aside>
    </div>
    <!-- End Sidebar Area -->

    <style>
        @media (max-width: 767.98px) {

            .top-selling-filter-card,
            .top-selling-filter-row {
                width: 100%;
            }

            .top-selling-filter-hint {
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            .top-selling-filter-form {
                width: 100%;
                flex-wrap: wrap !important;
                gap: 0.75rem !important;
            }

            .top-selling-date-field {
                width: 100%;
            }

            .top-selling-date-control,
            .top-selling-filter-input {
                width: 100%;
            }

            .top-selling-filter-actions {
                width: 100%;
                flex-wrap: nowrap !important;
            }

            .top-selling-filter-actions .btn {
                flex: 1 1 50%;
                width: 50%;
                min-width: 0;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                white-space: nowrap;
            }
        }
    </style>

    <div class="container-fluid">
        <div class="main-content d-flex flex-column">
            <!-- Start Header Area -->
            <header class="header-area bg-white mb-4 rounded-10 border border-white" id="header-area">
                <div class="row align-items-center">
                    <div class="col-md-6">
                        <div class="left-header-content">
                            <ul
                                class="d-flex align-items-center ps-0 mb-0 list-unstyled justify-content-center justify-content-md-start">
                                <li class="d-xl-none">
                                    <button
                                        class="header-burger-menu bg-transparent p-0 border-0 position-relative top-3"
                                        id="header-burger-menu">
                                        <span class="border-1 d-block for-dark-burger"
                                            style="
                          border-bottom: 1px solid #475569;
                          height: 1px;
                          width: 25px;
                        "></span>
                                        <span class="border-1 d-block for-dark-burger"
                                            style="
                          border-bottom: 1px solid #475569;
                          height: 1px;
                          width: 25px;
                          margin: 6px 0;
                        "></span>
                                        <span class="border-1 d-block for-dark-burger"
                                            style="
                          border-bottom: 1px solid #475569;
                          height: 1px;
                          width: 25px;
                        "></span>
                                    </button>
                                </li>
                                <li>
                                    <form class="src-form position-relative">
                                        <input type="text" class="form-control" placeholder="Search here..." />
                                        <div
                                            class="src-btn position-absolute top-50 start-0 translate-middle-y bg-transparent p-0 border-0">
                                            <span class="material-symbols-outlined">search</span>
                                        </div>
                                    </form>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <div class="right-header-content mt-3 mt-md-0">
                            <ul
                                class="d-flex align-items-center justify-content-center justify-content-md-end ps-0 mb-0 list-unstyled">
                                <li class="header-right-item light-dark-item">
                                    <div class="light-dark">
                                        <button class="switch-toggle dark-btn p-0 bg-transparent lh-0 border-0"
                                            id="switch-toggle">
                                            <span class="dark"><i
                                                    class="material-symbols-outlined">dark_mode</i></span>
                                            <span class="light"><i
                                                    class="material-symbols-outlined">light_mode</i></span>
                                        </button>
                                    </div>
                                </li>
                                <li class="header-right-item">
                                    <div class="dropdown notifications noti">
                                        <button class="btn btn-secondary border-0 p-0 position-relative"
                                            type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                            <span class="material-symbols-outlined">notifications</span>
                                            <span class="count">3</span>
                                        </button>
                                        <div class="dropdown-menu dropdown-lg p-0 border-0 p-0 dropdown-menu-end">
                                            <div class="d-flex justify-content-between align-items-center title">
                                                <span class="fw-medium fs-16 text-secondary">Notifications
                                                    <span class="fw-normal text-body fs-16">(03)</span></span>
                                                <button
                                                    class="p-0 m-0 bg-transparent border-0 fs-15 text-primary fw-medium">
                                                    Clear All
                                                </button>
                                            </div>

                                            <div style="max-height: 300px" data-simplebar>
                                                <div class="notification-menu unseen">
                                                    <a href="notifications.html" class="dropdown-item">
                                                        <div class="d-flex align-items-center">
                                                            <div class="flex-shrink-0">
                                                                <i
                                                                    class="material-symbols-outlined text-primary">sms</i>
                                                            </div>
                                                            <div class="flex-grow-1 ms-3">
                                                                <p class="fs-16 fw-medium text-secondary">
                                                                    You have requested to withdrawal
                                                                </p>
                                                                <span class="fs-14 fw-medium">2 hrs ago</span>
                                                            </div>
                                                        </div>
                                                    </a>
                                                </div>
                                                <div class="notification-menu unseen">
                                                    <a href="notifications.html" class="dropdown-item">
                                                        <div class="d-flex align-items-center">
                                                            <div class="flex-shrink-0">
                                                                <i
                                                                    class="material-symbols-outlined text-info">person</i>
                                                            </div>
                                                            <div class="flex-grow-1 ms-3">
                                                                <p class="fs-16 fw-medium text-secondary">
                                                                    A new user was added in Feeder
                                                                </p>
                                                                <span class="fs-14 fw-medium">3 hrs ago</span>
                                                            </div>
                                                        </div>
                                                    </a>
                                                </div>
                                                <div class="notification-menu">
                                                    <a href="notifications.html" class="dropdown-item">
                                                        <div class="d-flex align-items-center">
                                                            <div class="flex-shrink-0">
                                                                <i
                                                                    class="material-symbols-outlined text-success">mark_email_unread</i>
                                                            </div>
                                                            <div class="flex-grow-1 ms-3">
                                                                <p class="fs-16 fw-medium text-secondary">
                                                                    You have requested to withdrawal
                                                                </p>
                                                                <span class="fs-14 fw-medium">1 day ago</span>
                                                            </div>
                                                        </div>
                                                    </a>
                                                </div>
                                            </div>

                                            <a href="notifications.html"
                                                class="dropdown-item text-center text-primary d-block view-all fw-medium rounded-bottom-3">
                                                <span>See All Notifications </span>
                                            </a>
                                        </div>
                                    </div>
                                </li>
                                @include('partials.header-profile')
                            </ul>
                        </div>
                    </div>
                </div>
            </header>
            <!-- End Header Area -->
            <!-- Start Main Content Area -->
            <main>
                @yield('content')
            </main>
            <!-- Start Main Content Area -->
            <!-- Start Footer Area -->
            <footer class="footer-area bg-white text-center rounded-10 rounded-bottom-0">
                <p class="fs-16 text-body">
                    © 2026 <span class="text-secondary">Feeder Global</span>. All rights reserved.
                </p>
            </footer>
            <!-- End Footer Area -->
        </div>
    </div>

    <!-- Link Of JS File -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script src="{{ asset('assets/js/bootstrap.bundle.min.js') }}"></script>
    <script src="{{ asset('assets/js/sidebar-menu.js') }}"></script>
    <script src="{{ asset('assets/js/quill.min.js') }}"></script>
    <script src="{{ asset('assets/js/data-table.js') }}"></script>
    <script src="{{ asset('assets/js/prism.js') }}"></script>
    <script src="{{ asset('assets/js/clipboard.min.js') }}"></script>
    <script src="{{ asset('assets/js/simplebar.min.js') }}"></script>
    <script src="{{ asset('assets/js/apexcharts.min.js') }}"></script>
    <script src="{{ asset('assets/js/echarts.min.js') }}"></script>
    <script src="{{ asset('assets/js/swiper-bundle.min.js') }}"></script>
    <script src="{{ asset('assets/js/fullcalendar.main.js') }}"></script>
    <script src="{{ asset('assets/js/jsvectormap.min.js') }}"></script>
    <script src="{{ asset('assets/js/world-merc.js') }}"></script>
    <script src="{{ asset('assets/js/custom/apexcharts.js') }}"></script>
    <script src="{{ asset('assets/js/custom/echarts.js') }}"></script>
    <script src="{{ asset('assets/js/custom/maps.js') }}"></script>
    <script src="{{ asset('assets/js/custom/custom.js') }}"></script>
    @include('feeder::branding.scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            var menuRoot = document.querySelector('#layout-menu .menu-inner');

            if (!menuRoot) {
                return;
            }

            function setSingleActive(currentToggleLink) {
                var toggleLinks = menuRoot.querySelectorAll('.menu-item > .menu-link.menu-toggle');
                toggleLinks.forEach(function(link) {
                    link.classList.remove('active');
                });

                if (currentToggleLink) {
                    currentToggleLink.classList.add('active');
                }
            }

            function closeOtherOpenItems(currentItem) {
                var openItems = menuRoot.querySelectorAll('.menu-item.open');

                openItems.forEach(function(item) {
                    if (item === currentItem) {
                        return;
                    }

                    var submenu = item.querySelector('.menu-sub');
                    item.classList.remove('open');

                    if (submenu) {
                        submenu.style.display = 'none';
                        submenu.style.height = '';
                    }
                });
            }

            menuRoot.addEventListener('click', function(event) {
                var clickedToggle = event.target.closest('.menu-item > .menu-link.menu-toggle');

                if (!clickedToggle || !menuRoot.contains(clickedToggle)) {
                    return;
                }

                var clickedItem = clickedToggle.parentElement;

                // Let the template menu script finish its own toggle first.
                requestAnimationFrame(function() {
                    closeOtherOpenItems(clickedItem);

                    if (clickedItem.classList.contains('open')) {
                        setSingleActive(clickedToggle);
                    } else {
                        setSingleActive(null);
                    }
                });
            });
        });
    </script>
    @stack('scripts')
</body>

</html>
