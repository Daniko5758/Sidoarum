<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title ?? 'Sidoarum Mart' }}</title>
    @include('partials.theme-init')
    @include('partials.favicon')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="app-shell is-booting">
    @php($pengguna = auth()->user())
    @php($sekarang = now('Asia/Jakarta'))
    @php($navGroups = [
        ['key' => 'operasional', 'label' => 'Operasional', 'items' => [
            ['route' => 'dashboard', 'active' => 'dashboard', 'label' => 'Dashboard', 'ph' => 'squares-four'],
            ['route' => 'transaksi.create', 'active' => 'transaksi.*', 'label' => 'Point of Sale', 'ph' => 'cash-register'],
            ['route' => 'drs.index', 'active' => 'drs.*', 'label' => 'Transaksi DRS', 'ph' => 'drop'],
        ]],
        ['key' => 'inventori', 'label' => 'Inventori', 'items' => [
            ['route' => 'barang.index', 'active' => 'barang.*', 'label' => 'Produk', 'ph' => 'package'],
            ['route' => 'restock.create', 'active' => 'restock.*', 'label' => 'Restock', 'ph' => 'arrow-line-down'],
        ]],
        ['key' => 'laporan', 'label' => 'Laporan', 'items' => $pengguna->role === 'PEMILIK' ? [
            ['route' => 'laporan.penjualan', 'active' => 'laporan.penjualan', 'label' => 'Laporan Penjualan', 'ph' => 'chart-line-up'],
            ['route' => 'laporan.drs', 'active' => 'laporan.drs', 'label' => 'Laporan DRS', 'ph' => 'file-text'],
        ] : []],
        ['key' => 'data', 'label' => 'Data', 'items' => array_values(array_filter([
            ['route' => 'pelanggan.index', 'active' => 'pelanggan.*', 'label' => 'Pelanggan', 'ph' => 'users'],
            $pengguna->role === 'PEMILIK' ? ['route' => 'pengguna.index', 'active' => 'pengguna.index', 'label' => 'Pengguna', 'ph' => 'user-gear'] : null,
            $pengguna->role === 'PEMILIK' ? ['route' => 'vr.foto-training.index', 'active' => 'vr.foto-training.*', 'label' => 'Foto Training PV', 'ph' => 'camera'] : null,
            $pengguna->role === 'PEMILIK' ? ['route' => 'vr.review.index', 'active' => 'vr.review.*', 'label' => 'Review PV', 'ph' => 'seal-check'] : null,
            $pengguna->role === 'PEMILIK' ? ['route' => 'vr.model.index', 'active' => 'vr.model.*', 'label' => 'Model PV', 'ph' => 'cpu'] : null,
        ]))],
    ])
    <div class="status-strip">
        <div class="status-strip-left">
            <button class="mobile-menu-toggle" type="button" aria-label="Buka navigasi" title="Buka navigasi" aria-controls="primary-navigation" aria-expanded="false" data-mobile-sidebar-toggle>
                @include('partials.ph', ['name' => 'list', 'weight' => 'bold'])
            </button>
            <span class="hide-sm" data-live-date>{{ $sekarang->translatedFormat('l, d F Y') }}</span>
            <span class="status-sep hide-sm" aria-hidden="true">/</span>
            <span><time data-live-clock>{{ $sekarang->format('H:i:s') }}</time> WIB</span>
        </div>
        <div class="status-strip-right">
            @include('partials.theme-toggle')
            <div class="account-menu">
                <button class="strip-pill account-trigger" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="account-dropdown" data-account-toggle>
                    <span class="strip-avatar" aria-hidden="true">{{ strtoupper(substr($pengguna->nama, 0, 1)) }}</span>
                    <span class="account-trigger-copy">{{ $pengguna->nama }} · {{ $pengguna->role }}</span>
                    @include('partials.ph', ['name' => 'caret-down', 'weight' => 'bold'])
                </button>
                <div id="account-dropdown" class="account-dropdown" role="menu" hidden>
                    <div class="account-card" role="presentation">
                        <span class="account-card-avatar" aria-hidden="true">{{ strtoupper(substr($pengguna->nama, 0, 1)) }}</span>
                        <div class="account-card-copy">
                            <strong>{{ $pengguna->nama }}</strong>
                            <small>{{ '@'.$pengguna->username }}</small>
                        </div>
                        <span class="account-role">{{ ucfirst(strtolower($pengguna->role)) }}</span>
                    </div>
                    <form method="POST" action="{{ route('logout') }}">@csrf<button class="account-logout" type="submit" role="menuitem">
                        <span class="account-logout-icon" aria-hidden="true">@include('partials.ph', ['name' => 'sign-out', 'weight' => 'bold'])</span>
                        <span class="account-logout-copy"><b>Keluar</b><small>Akhiri sesi di perangkat ini</small></span>
                    </button></form>
                </div>
            </div>
        </div>
    </div>

    <div class="app-frame">
        <div class="sidebar-backdrop" data-sidebar-close aria-hidden="true"></div>
        <aside class="sidebar">
            <div class="sidebar-head">
                <a class="brand" href="{{ route('dashboard') }}" aria-label="Sidoarum Mart, ke dashboard">
                    @include('partials.brand-mark')
                    <span class="brand-copy"><strong>sidoarum</strong></span>
                </a>
                <button class="sidebar-toggle" type="button" aria-label="Tutup sidebar" title="Ciutkan sidebar" aria-controls="primary-navigation" aria-expanded="true" data-sidebar-toggle>
                    @include('partials.ph', ['name' => 'sidebar-simple', 'weight' => 'bold'])
                </button>
            </div>

            <nav id="primary-navigation" class="main-nav" aria-label="Navigasi utama">
                @foreach(array_filter($navGroups, fn ($g) => count($g['items']) > 0) as $group)
                    @php($groupActive = collect($group['items'])->contains(fn ($item) => request()->routeIs($item['active'])))
                    <div class="nav-group {{ $groupActive ? 'has-active' : '' }}" data-nav-group="{{ $group['key'] }}">
                        <button class="nav-label" type="button" aria-expanded="true" aria-controls="nav-group-{{ $group['key'] }}" data-nav-group-toggle>
                            <span>{{ $group['label'] }}</span>
                            @include('partials.ph', ['name' => 'caret-down', 'weight' => 'bold'])
                        </button>
                        <div class="nav-group-items" id="nav-group-{{ $group['key'] }}">
                            <div class="nav-group-inner">
                                @foreach($group['items'] as $item)
                                    @php($itemActive = request()->routeIs($item['active']))
                                    <a class="nav-item {{ $itemActive ? 'active' : '' }}" href="{{ route($item['route']) }}" title="{{ $item['label'] }}" @if($itemActive) aria-current="page" @endif>
                                        @if($itemActive)<span class="nav-pill" aria-hidden="true"></span>@endif
                                        @include('partials.ph', ['name' => $item['ph'], 'weight' => $itemActive ? 'fill' : 'regular'])
                                        <span class="nav-text">{{ $item['label'] }}</span>
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endforeach
            </nav>
            <script>
                // Pulihkan kelompok sidebar yang ditutup sebelum halaman tampil (tanpa kedip).
                (() => {
                    let closed = [];
                    try { closed = JSON.parse(localStorage.getItem('sidoarum-nav-closed') || '[]'); } catch {}
                    document.querySelectorAll('[data-nav-group]').forEach((group) => {
                        const isClosed = closed.includes(group.dataset.navGroup) && !group.classList.contains('has-active');
                        group.classList.toggle('is-collapsed', isClosed);
                        group.querySelector('[data-nav-group-toggle]').setAttribute('aria-expanded', String(!isClosed));
                    });

                    // Kunci posisi gulir sidebar: dipulihkan sebelum halaman tampil, disimpan saat digulir dan sebelum pindah halaman.
                    const sidebarEl = document.querySelector('.sidebar');
                    if (!sidebarEl) return;
                    const key = 'sidoarum-sidebar-scroll';
                    let saved = 0;
                    try { saved = Number(sessionStorage.getItem(key)) || 0; } catch {}
                    const restore = () => { if (saved > 0) sidebarEl.scrollTop = saved; };
                    restore();
                    requestAnimationFrame(restore);
                    window.addEventListener('load', restore, { once: true });
                    const save = () => { try { sessionStorage.setItem(key, String(sidebarEl.scrollTop)); } catch {} };
                    let waiting = false;
                    sidebarEl.addEventListener('scroll', () => {
                        saved = sidebarEl.scrollTop;
                        if (waiting) return;
                        waiting = true;
                        requestAnimationFrame(() => { waiting = false; save(); });
                    }, { passive: true });
                    window.addEventListener('pagehide', save);
                })();
            </script>

        </aside>

        <main class="main-content">
            @yield('content')
        </main>
    </div>

    {{-- Notifikasi dan konfirmasi dibuat oleh resources/js/ui.js (window.notify, window.openConfirmModal). --}}
    @include('partials.ui-flash')
    @stack('scripts')
    <script>
        // Animasi masuk halaman (Docs/DESIGN.md 36): blok utama muncul berurutan.
        (() => {
            const main = document.querySelector('.main-content');
            if (!main) return;
            const blocks = [...main.querySelectorAll('.page-heading, .report-filter, .kpi-card, .drs-option, .drs-back-button, .panel-card')]
                .filter((element) => !element.closest('.pos-modal') && !element.parentElement.closest('.panel-card'));
            let index = 0;
            blocks.forEach((element) => {
                if (element.hidden) return;
                element.style.setProperty('--i', Math.min(index, 8));
                element.classList.add('reveal');
                const rows = [...element.querySelectorAll('tbody tr, .stock-alert-item')].slice(0, 10);
                rows.forEach((row, rowIndex) => {
                    row.style.setProperty('--i', Math.min(index, 8) + 2 + rowIndex * 0.8);
                    row.classList.add('reveal', 'reveal-row');
                });
                index += 1;
            });
            requestAnimationFrame(() => requestAnimationFrame(() => document.body.classList.remove('is-booting')));
        })();
    </script>
    <script>
        // Sembunyikan elemen dengan animasi keluar dulu (kelas .is-leaving di CSS).
        window.uiHide = (element, after) => {
            if (!element || element.hidden) return;
            const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            const done = () => {
                element.classList.remove('is-leaving');
                element.hidden = true;
                after?.();
            };
            if (reduce) { done(); return; }
            element.classList.add('is-leaving');
            let finished = false;
            const finish = () => { if (finished) return; finished = true; done(); };
            element.addEventListener('animationend', finish, { once: true });
            setTimeout(finish, 260);
        };

        const sidebar = document.querySelector('.sidebar');
        const sidebarToggle = document.querySelector('[data-sidebar-toggle]');
        const mobileSidebarToggle = document.querySelector('[data-mobile-sidebar-toggle]');
        const sidebarClose = document.querySelector('[data-sidebar-close]');
        const isMobileSidebar = () => window.matchMedia('(max-width: 680px)').matches;
        const navGroups = [...document.querySelectorAll('[data-nav-group]')];

        // Kelompok yang tertutup tidak bisa difokus, kecuali saat sidebar diciutkan (semua ikon tampil).
        const syncNavInert = () => {
            const collapsedSidebar = document.body.classList.contains('sidebar-collapsed');
            navGroups.forEach((group) => {
                group.querySelector('.nav-group-items').inert = group.classList.contains('is-collapsed') && !collapsedSidebar;
            });
        };

        navGroups.forEach((group) => {
            const toggle = group.querySelector('[data-nav-group-toggle]');
            toggle.addEventListener('click', () => {
                if (document.body.classList.contains('sidebar-collapsed')) return;
                const collapsed = !group.classList.contains('is-collapsed');
                group.classList.toggle('is-collapsed', collapsed);
                toggle.setAttribute('aria-expanded', String(!collapsed));
                syncNavInert();
                try {
                    const closed = navGroups.filter((item) => item.classList.contains('is-collapsed')).map((item) => item.dataset.navGroup);
                    localStorage.setItem('sidoarum-nav-closed', JSON.stringify(closed));
                } catch {}
            });
        });

        // Laci navigasi HP yang tertutup ada di luar layar: jangan bisa difokus lewat Tab dan jangan dibaca pembaca layar.
        const syncSidebarInert = () => {
            if (sidebar) sidebar.inert = isMobileSidebar() && !document.body.classList.contains('sidebar-open');
        };

        const setSidebarState = (open) => {
            document.body.classList.toggle('sidebar-open', open);
            sidebarToggle?.setAttribute('aria-expanded', String(open));
            mobileSidebarToggle?.setAttribute('aria-expanded', String(open));
            sidebarToggle?.setAttribute('aria-label', open ? 'Tutup navigasi' : 'Buka navigasi');
            mobileSidebarToggle?.setAttribute('aria-label', open ? 'Tutup navigasi' : 'Buka navigasi');
            syncSidebarInert();
        };

        // Menutup laci HP hanya bila memang terbuka (di desktop tidak boleh mengubah status tombol ciut sidebar).
        const closeMobileSidebar = () => {
            if (!document.body.classList.contains('sidebar-open')) return;
            const focusInside = sidebar?.contains(document.activeElement);
            setSidebarState(false);
            if (focusInside) mobileSidebarToggle?.focus();
        };

        const setCollapsedSidebar = (collapsed) => {
            document.body.classList.toggle('sidebar-collapsed', collapsed);
            try { localStorage.setItem('sidoarum-sidebar-collapsed', String(collapsed)); } catch {}
            sidebarToggle?.setAttribute('aria-expanded', String(!collapsed));
            sidebarToggle?.setAttribute('aria-label', collapsed ? 'Buka sidebar' : 'Tutup sidebar');
            sidebarToggle?.setAttribute('title', collapsed ? 'Lebarkan sidebar' : 'Ciutkan sidebar');
            syncNavInert();
        };

        const storedCollapsed = () => { try { return localStorage.getItem('sidoarum-sidebar-collapsed') === 'true'; } catch { return false; } };

        if (!isMobileSidebar()) setCollapsedSidebar(storedCollapsed());
        syncNavInert();
        syncSidebarInert();
        const handleSidebarToggle = () => {
            if (isMobileSidebar()) {
                setSidebarState(!document.body.classList.contains('sidebar-open'));
                return;
            }
            setCollapsedSidebar(!document.body.classList.contains('sidebar-collapsed'));
        };
        sidebarToggle?.addEventListener('click', handleSidebarToggle);
        mobileSidebarToggle?.addEventListener('click', handleSidebarToggle);
        // Hanya perubahan lebar yang dihitung: di HP, bilah alamat yang menyusut saat menggulir juga memicu "resize" (tinggi saja) dan tidak boleh menutup laci.
        let lastViewportWidth = window.innerWidth;
        window.addEventListener('resize', () => {
            if (window.innerWidth === lastViewportWidth) return;
            lastViewportWidth = window.innerWidth;
            if (isMobileSidebar()) {
                document.body.classList.remove('sidebar-collapsed');
                setSidebarState(false);
                syncNavInert();
            } else {
                setSidebarState(false);
                setCollapsedSidebar(storedCollapsed());
            }
        });
        sidebarClose?.addEventListener('click', closeMobileSidebar);
        sidebar?.querySelectorAll('a').forEach((link) => link.addEventListener('click', closeMobileSidebar));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') closeMobileSidebar();
        });

        const liveClock = document.querySelector('[data-live-clock]');
        const liveDate = document.querySelector('[data-live-date]');
        const tickClock = () => {
            const now = new Date();
            if (liveClock) liveClock.textContent = now.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false, timeZone: 'Asia/Jakarta' }).replace(/\./g, ':');
            if (liveDate) liveDate.textContent = now.toLocaleDateString('id-ID', { weekday: 'long', day: '2-digit', month: 'long', year: 'numeric', timeZone: 'Asia/Jakarta' });
        };
        tickClock();
        setInterval(tickClock, 1000);

        const accountToggle = document.querySelector('[data-account-toggle]');
        const accountDropdown = document.querySelector('#account-dropdown');
        const setAccountState = (open) => {
            if (!accountDropdown) return;
            accountToggle?.setAttribute('aria-expanded', String(open));
            if (open) {
                accountDropdown.classList.remove('is-leaving');
                accountDropdown.hidden = false;
            } else {
                window.uiHide(accountDropdown);
            }
        };

        accountToggle?.addEventListener('click', () => setAccountState(accountDropdown?.hidden ?? true));
        document.addEventListener('click', (event) => {
            if (!event.target.closest('.account-menu') && accountDropdown && !accountDropdown.hidden) setAccountState(false);
        });
        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape' || !accountDropdown || accountDropdown.hidden) return;
            const focusInside = accountDropdown.contains(document.activeElement);
            setAccountState(false);
            if (focusInside) accountToggle?.focus();
        });
    </script>
</body>
</html>
