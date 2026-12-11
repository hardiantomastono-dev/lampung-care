{{-- PENANDA ZIP #126 — MASUK ADMIN (halaman tersendiri, tanpa sidebar).
     Teks diubah DI SINI; logika di AdminAuthController. Admin masuk tanpa
     kode email (kode khusus warga). Maskot: public/images/
     maskot-gajah-melambai.webp (gambarnya badak). Peta: PANDUAN-LENGKAP.md. --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Masuk Admin — Lampung Care</title>
    {{-- Favicon (R11-05, hunt putaran 11): halaman ini standalone,
         tidak memakai layouts/admin. --}}
    <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
    @include('partials.meta-seo', ['metaJudul' => 'Masuk Admin — Lampung Care', 'metaDeskripsi' => 'Halaman masuk khusus admin Lampung Care.', 'metaNoindex' => true])
    <link rel="preload" href="{{ asset('fonts/plus-jakarta-sans.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
{{-- Layar kunci gaya preview — tampilannya saja yang meniru preview.
     Login tetap server-side Laravel (POST + CSRF + throttle + lockout);
     tidak ada kata sandi atau logika buka-kunci di sisi klien. --}}
<body class="lc-lock lc-lock-admin">
    {{-- ZIP #130: tampilan Masuk Admin ZIP #110 dipakai lagi —
         latar gelap, maskot badak atas tengah, nama besar, kartu
         gelap. Tanpa sidebar menu. --}}
    <img class="lc-lock-mascot" src="{{ asset('images/maskot-gajah-melambai.webp') }}" alt="Maskot badak Lampung Care melambai" width="128" height="128" fetchpriority="high" decoding="async">
    <p class="lc-lock-name">Lampung <span>Care</span></p>
    <p class="lc-lock-sub">DASHBOARD ADMIN</p>

    <div class="lc-lock-card @if ($errors->any() || session('error')) lc-shake @endif">
        <h1>Masuk Admin</h1>
        <p class="lc-lock-hint">Masukkan email dan kata sandi admin untuk membuka Dashboard Lampung Timur.</p>

        {{-- Validasi klien saat submit (hunt putaran 8 #28):
             js/admin-login-validate.js — cegah submit, tandai field
             kosong (termasuk captcha) di tempat + fokus field pertama.
             Form memakai novalidate supaya tooltip bawaan browser
             tidak muncul duluan. --}}
        <form class="lc-lock-form" id="lcLockForm" method="POST" action="{{ route('admin.login.post') }}" autocomplete="off" novalidate>
            @csrf

            {{-- Error tampil PER FIELD di bawah field-nya (hunt putaran 8
                 #27 — pola yang sama dengan lupa kata sandi): banner
                 $errors->first() DIHAPUS — hanya menampilkan satu
                 error pertama, dan error captcha tampil GANDA (banner
                 + @error di partial captcha). Banner session('error')
                 dipertahankan: itu pesan alur (mis. admin masuk lewat
                 /masuk), bukan error field. --}}

            {{-- Pesan session('error') — mis. admin yang masuk lewat
                 /masuk diarahkan ke sini (AuthController::login):
                 gaya mengikuti pesan error yang sudah ada di atas. --}}
            @if (session('error'))
                <p class="lc-lock-error" role="alert">{{ session('error') }}</p>
            @endif

            {{-- Hunt 21 r05: pesan status (mis. berhasil keluar /
                 proses masuk dibatalkan) tampil apa adanya. --}}
            @if (session('status'))
                <p class="lc-lock-ok" role="status">{{ session('status') }}</p>
            @endif

            <label for="email">Email</label>
            <div class="lc-lock-field @error('email') is-invalid @enderror">
                <input type="email" id="email" name="email" value="{{ old('email') }}" required autocomplete="off" autofocus placeholder="admin@lampungcare.local">
            </div>
            @error('email')
                <span class="field-error">{{ $message }}</span>
            @enderror

            <label for="password">Kata Sandi</label>
            <div class="lc-lock-field @error('password') is-invalid @enderror">
                <input type="password" id="password" name="password" required autocomplete="new-password" placeholder="••••••••">
                <button class="lc-lock-eye" type="button" id="lc-lock-eye" aria-label="Tampilkan kata sandi admin" aria-pressed="false">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                </button>
            </div>
            @error('password')
                <span class="field-error">{{ $message }}</span>
            @enderror

            {{-- Ingat saya (permintaan user 10 Des 17:50, gaya lama):
                 dicentang = sesi admin diingat browser. --}}
            <label class="lc-lock-remember" for="remember">
                <input type="checkbox" id="remember" name="remember" value="1">
                Ingat saya
            </label>

            {{-- CAPTCHA hitung-hitungan (2026-12-06, disetujui user "pasang
                 captcha"): partial yang sama dengan form warga, kunci
                 session 'admin-masuk'. --}}
            @include('partials.captcha', ['captchaQuestion' => $captchaQuestion, 'captchaKey' => 'admin-masuk'])


            <button class="lc-lock-submit" type="submit">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                Masuk
            </button>
        </form>
    </div>


    <p class="lc-lock-copy">&copy; 2026 Lampung Care. Hak Cipta Dilindungi Undang-Undang.</p>

    <script src="{{ asset('js/admin.js') }}?v={{ filemtime(public_path('js/admin.js')) }}" defer></script>
    <script src="{{ asset('js/admin-login-validate.js') }}?v={{ filemtime(public_path('js/admin-login-validate.js')) }}" defer></script>
</body>
</html>
