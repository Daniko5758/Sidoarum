<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk | Sidoarum Mart</title>
    @include('partials.theme-init')
    @include('partials.favicon')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <noscript><style>.login-scene { display: none !important; } .login-stage { visibility: visible !important; pointer-events: auto !important; } .login-card { opacity: 1 !important; transform: none !important; filter: none !important; }</style></noscript>
</head>
@php($bukaForm = isset($errors) && $errors->any() || old('username'))
<body class="login-shell" data-login-state="{{ $bukaForm ? 'form' : 'intro' }}">
    {{-- Lapisan kanvas: titik latar yang bereaksi pada kursor (belakang) dan titik transisi (depan). Lihat resources/js/login.js. --}}
    <canvas class="login-dots" data-login-field aria-hidden="true"></canvas>

    {{-- Adegan awal: semua yang ada di sini melebur menjadi titik-titik saat tombol Login ditekan, lalu titik-titik menyatu menjadi form. --}}
    <div class="login-scene" data-login-scene @if($bukaForm) hidden @endif>

        <header class="login-header">
            <span aria-hidden="true"></span>
            <a class="brand" href="{{ route('login') }}" aria-label="Sidoarum Mart">
                @include('partials.brand-mark')
                <span class="brand-copy"><strong>sidoarum</strong></span>
            </a>
            <div class="login-header-right">
                <p class="login-clock"><time data-live-clock>{{ now('Asia/Jakarta')->format('H:i') }}</time></p>
                @include('partials.theme-toggle')
            </div>
        </header>

        <main class="login-main">
            <section class="login-intro" aria-labelledby="login-title">
                <h1 id="login-title">
                    <span class="w" data-intro style="--i: 1">Kasir</span>
                    <span class="w" data-intro style="--i: 2">yang</span>
                    <span class="w" data-intro style="--i: 3">tenang,</span>
                    <em><span class="w" data-intro style="--i: 4">stok</span> <span class="w" data-intro style="--i: 5">yang</span> <span class="w" data-intro style="--i: 6">tertata.</span></em>
                </h1>
                <p class="login-lead" data-intro style="--i: 7">Masuk untuk melayani transaksi, mencatat restock, dan memantau deposit DRS dari satu tempat.</p>

                <div class="login-cta-row">
                    <button class="login-cta" type="button" data-login-open aria-label="Login: buka form masuk" data-intro style="--i: 8">
                        <span class="login-cta-body">
                            <span class="login-cta-label">Login</span>
                            <span class="login-cta-disk" aria-hidden="true">
                                <svg class="is-a" viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                                <svg class="is-b" viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                            </span>
                        </span>
                    </button>
                    <span class="login-cta-hint" data-intro style="--i: 9"><kbd>Enter</kbd> untuk masuk</span>
                </div>
            </section>
        </main>

        <footer class="login-footer">
            <span>© {{ now('Asia/Jakarta')->year }} Sidoarum Mart</span>
            <span>Akun dikelola pemilik toko</span>
        </footer>
    </div>

    {{-- Panggung form: tampil memudar saat titik-titik selesai menyatu. Tersembunyi sampai tombol Login ditekan. --}}
    <div class="login-stage @if($bukaForm) is-active @endif" data-login-stage>
        <div class="login-spot" aria-hidden="true"></div>

        <section class="login-card" data-login-card aria-label="Form masuk">
            <div class="login-card-top">
                <button class="login-back" type="button" data-login-back>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14.5 6-6 6 6 6"/></svg>
                    <span>Kembali</span>
                </button>
                @include('partials.theme-toggle')
            </div>

            <form class="login-form" method="POST" action="{{ route('login.store') }}" novalidate>
                @csrf
                <div class="login-field">
                    <label for="username">Username</label>
                    <div class="input-wrap login-input-wrap">
                        @include('partials.ph', ['name' => 'user', 'weight' => 'regular'])
                        <input id="username" name="username" type="text" value="{{ old('username') }}" placeholder="Masukkan username" autocomplete="username" required>
                    </div>
                </div>
                <div class="login-field">
                    <label for="password">Password</label>
                    <div class="input-wrap login-input-wrap">
                        @include('partials.ph', ['name' => 'lock-simple', 'weight' => 'regular'])
                        <input id="password" name="password" type="password" placeholder="Masukkan password" autocomplete="current-password" required>
                        <button class="password-toggle" type="button" aria-label="Tampilkan password" title="Tampilkan password" aria-pressed="false" data-password-toggle><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12s3.4-6 9.5-6 9.5 6 9.5 6-3.4 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.7"/></svg></button>
                    </div>
                </div>
                <div class="login-options">
                    <a href="#account-help" class="login-link" data-login-help>Lupa password?</a>
                </div>
                <button class="primary-button large-button with-arrow login-submit" type="submit"><span class="login-submit-label">Masuk</span><span class="login-submit-loading">Memproses…</span></button>
            </form>
            <p id="account-help" class="login-help" tabindex="-1">Akun pengguna dikelola oleh pemilik toko. Hubungi pemilik untuk membuat akun atau mengganti password.</p>
        </section>
    </div>

    <canvas class="login-dust" data-login-dust aria-hidden="true"></canvas>

    <script>
        (() => {
            const form = document.querySelector('.login-form');
            const password = document.getElementById('password');
            const toggle = document.querySelector('[data-password-toggle]');
            const submit = document.querySelector('.login-submit');
            const clock = document.querySelector('[data-live-clock]');

            const tick = () => {
                if (clock) clock.textContent = new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'Asia/Jakarta' }).replace(/\./g, ':');
            };
            tick();
            setInterval(tick, 15000);

            toggle?.addEventListener('click', () => {
                const isVisible = password.type === 'text';
                password.type = isVisible ? 'password' : 'text';
                toggle.setAttribute('aria-pressed', String(!isVisible));
                toggle.setAttribute('aria-label', isVisible ? 'Tampilkan password' : 'Sembunyikan password');
                toggle.setAttribute('title', isVisible ? 'Tampilkan password' : 'Sembunyikan password');
            });

            form?.addEventListener('submit', (event) => {
                // Validasi tanpa gelembung browser (resources/js/ui.js, Docs/DESIGN.md 18).
                if (window.validateForm && !window.validateForm(form)) {
                    event.preventDefault();
                    return;
                }
                submit.disabled = true;
                submit.classList.add('is-loading');
                submit.setAttribute('aria-busy', 'true');
            });
        })();
    </script>
    @include('partials.ui-flash')
</body>
</html>
