{{-- PENANDA ZIP #126 — MASUK / DAFTAR WARGA (satu form per halaman).
     Teks halaman diubah DI SINI; logika masuk + kode email di AuthController.
     Maskot: public/images/maskot-gajah-melambai.webp (gambarnya badak).
     Gaya: public/css/app/13-admin.css. Peta lengkap: PANDUAN-LENGKAP.md. --}}
{{-- Masuk / Daftar warga (ZIP #106): halaman TERSENDIRI gaya
     Masuk Admin (latar hijau tua, judul Lampung Care di atas,
     kartu tengah) — menggantikan kartu dua panel diagonal lama
     yang rusak (judul terpotong, panel miring menimpa form, teks
     pudar). Satu form per halaman: /masuk hanya Masuk (tautan
     "Belum punya akun? Daftar"), /daftar hanya Daftar (tautan
     balik ke Masuk). Form POST sungguhan + @csrf + old() +
     @error; CSS .lc-lock* di public/css/app/13-admin.css
     (bundle app.css, sama seperti admin/login). --}}
@php($mode = $mode ?? 'login')
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $mode === 'register' ? 'Daftar — Lampung Care' : 'Masuk — Lampung Care' }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
    @include('partials.meta-seo', ['metaDeskripsi' => 'Masuk atau daftar akun Lampung Care untuk melaporkan permasalahan lingkungan di Lampung Timur dan melacak tindak lanjutnya.'])
    <link rel="preload" href="{{ asset('fonts/plus-jakarta-sans.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body class="lc-lock">
    @include('partials.siger-atas')
    <p class="lc-lock-name">Lampung <span>Care</span></p>
    <p class="lc-lock-sub">AKUN PENGGUNA</p>

    <main class="lc-lock-card lc-lock-card--wide @if ($errors->any() || session('error')) lc-shake @endif">
        @if ($mode === 'register')
            <h1>Daftar</h1>
            <p class="lc-lock-hint">Buat akun untuk melapor dan melihat laporan Anda di Riwayat Saya — verifikasi email Anda dengan kode yang kami kirim, lalu masuk dengan kode verifikasi di setiap login. Nomor WhatsApp dipakai untuk pemulihan akun bila lupa kata sandi.</p>

            <form class="lc-lock-form" id="registerForm" method="POST" action="{{ route('auth.register.post') }}" novalidate>
                @csrf
                @if (session('status'))
                    <p class="lc-lock-ok" role="status">{{ session('status') }}</p>
                @endif
                @if (session('error'))
                    <p class="lc-lock-error" role="alert">{{ session('error') }}</p>
                @endif

                <label for="regName">Nama Lengkap</label>
                <div class="lc-lock-field @error('name') is-invalid @enderror">
                    <input type="text" id="regName" name="name" value="{{ old('name') }}" required maxlength="100" autocomplete="name" autofocus placeholder="Nama lengkap Anda">
                </div>
                @error('name')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                <label for="regEmail">Email</label>
                <div class="lc-lock-field @error('email') is-invalid @enderror">
                    <input type="email" id="regEmail" name="email" value="{{ old('email') }}" required autocomplete="email" placeholder="nama@email.com">
                </div>
                {{-- Hunt 21 M6: konfirmasi ejaan email — kode
                     verifikasi + kode masuk dikirim ke alamat ini;
                     salah ketik = terkunci. --}}
                <span class="hint lc-lock-hint-bawah">Periksa ejaan email Anda — kode verifikasi dikirim ke alamat ini, dan alamat yang sama dipakai setiap kali masuk.</span>
                @error('email')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                <label for="regWhatsapp">Nomor WhatsApp</label>
                <div class="lc-lock-field @error('whatsapp') is-invalid @enderror">
                    <input type="tel" id="regWhatsapp" name="whatsapp" value="{{ old('whatsapp') }}" required inputmode="numeric" autocomplete="tel" pattern="^\+?(08[0-9]{8,13}|62[0-9]{8,13})$" title="Nomor WhatsApp diawali 08, 62, atau +62" placeholder="08xxxxxxxxxx">
                </div>
                @error('whatsapp')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                <label for="regPassword">Kata Sandi (min. 12 karakter, huruf besar-kecil, angka, dan simbol)</label>
                <div class="lc-lock-field @error('password') is-invalid @enderror">
                    <input type="password" id="regPassword" name="password" required minlength="12" autocomplete="new-password" placeholder="••••••••••••">
                    <button class="lc-lock-eye toggle-pw" type="button" data-target="regPassword" aria-label="Tampilkan kata sandi daftar" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
                @error('password')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                <label for="regPasswordConfirmation">Ulangi Kata Sandi</label>
                <div class="lc-lock-field">
                    <input type="password" id="regPasswordConfirmation" name="password_confirmation" required autocomplete="new-password" placeholder="••••••••••••">
                    <button class="lc-lock-eye toggle-pw" type="button" data-target="regPasswordConfirmation" aria-label="Tampilkan konfirmasi kata sandi daftar" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>

                @include('partials.captcha', ['captchaQuestion' => $captchaQuestionDaftar, 'captchaId' => 'captchaAnswerDaftar', 'captchaKey' => 'daftar'])

                <button class="lc-lock-submit" type="submit">Daftar</button>

                <p class="lc-lock-switch">Sudah punya akun? <a href="{{ route('auth.login') }}">Masuk</a></p>
            </form>
        @else
            <h1>Masuk</h1>
            <p class="lc-lock-hint">Masuk dengan akun Anda untuk melapor dan melihat laporan yang Anda kirim dari akun ini di Riwayat Saya. Setiap kali masuk, kode verifikasi dikirim ke email Anda.</p>

            <form class="lc-lock-form" id="loginForm" method="POST" action="{{ route('auth.login.post') }}" autocomplete="off" novalidate>
                @csrf
                @if (session('status'))
                    <p class="lc-lock-ok" role="status">{{ session('status') }}</p>
                @endif
                @if (session('error'))
                    <p class="lc-lock-error" role="alert">{{ session('error') }}</p>
                @endif

                <label for="loginEmail">Email</label>
                <div class="lc-lock-field @error('email') is-invalid @enderror">
                    <input type="email" id="loginEmail" name="email" value="{{ old('email') }}" required autocomplete="off" autofocus placeholder="nama@email.com">
                </div>
                @error('email')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                <label for="loginPassword">Kata Sandi</label>
                <div class="lc-lock-field @error('password') is-invalid @enderror">
                    <input type="password" id="loginPassword" name="password" required autocomplete="new-password" placeholder="••••••••">
                    <button class="lc-lock-eye toggle-pw" type="button" data-target="loginPassword" aria-label="Tampilkan kata sandi masuk" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
                @error('password')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                <p class="lc-lock-forgot"><a href="{{ route('password.request') }}">Lupa kata sandi?</a></p>

                @include('partials.captcha', ['captchaQuestion' => $captchaQuestion, 'captchaId' => 'captchaAnswer', 'captchaKey' => 'masuk'])

                <button class="lc-lock-submit" type="submit">Masuk</button>

                <p class="lc-lock-switch">Belum punya akun? <a href="{{ route('auth.register') }}">Daftar</a></p>
            </form>

            {{-- Kirim ulang kode verifikasi: warga yang sedang masuk
                 dan belum terverifikasi bisa meminta kode baru. --}}
            @auth
                @if (! auth()->user()->hasVerifiedEmail())
                    <form method="POST" action="{{ route('verification.send') }}" class="lc-lock-switch">
                        @csrf
                        <button type="submit" class="lc-lock-linkbtn">Kirim ulang kode verifikasi</button>
                    </form>
                @endif
            @endauth
        @endif
    </main>

    {{-- ZIP #139 (koreksi user 11 Des 20:03 WIB): di halaman Masuk
         maupun Daftar, tautan Bantuan mengarah ke bantuan khusus
         buat akun — orang yang butuh bantuan di situ adalah orang
         yang belum punya akun. Partial auth-tautan-tamu sengaja
         tidak diubah: Lupa Kata Sandi, Kode Masuk, dan Verifikasi
         Email tetap ke Bantuan umum. --}}
    <p class="lc-lock-switch">Butuh panduan? <a href="{{ route('bantuan.buat-akun') }}">Bantuan</a></p>

    <p class="lc-lock-copy">&copy; 2026 Lampung Care. Hak Cipta Dilindungi Undang-Undang.</p>

    <script src="{{ asset('js/auth-panel.js') }}?v={{ filemtime(public_path('js/auth-panel.js')) }}" defer></script>
</body>
</html>
