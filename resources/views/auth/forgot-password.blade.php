{{-- Lupa kata sandi — halaman tersendiri gaya Masuk (ZIP #128):
     latar gelap, kartu, siger di atas tulisan Lampung Care, tanpa
     header publik. Alur DUA LANGKAH dengan OTP tidak berubah:
     langkah 1 email + WhatsApp, kode OTP dikirim ke email;
     langkah 2 kode OTP + kata sandi baru. OTP polos tidak pernah
     ditampilkan. Kanal email, bukan WA. --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lupa Kata Sandi — Lampung Care</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
    @include('partials.meta-seo', ['metaJudul' => 'Lupa Kata Sandi — Lampung Care', 'metaDeskripsi' => 'Atur ulang kata sandi akun Lampung Care Anda dengan kode OTP yang dikirim ke email.', 'metaNoindex' => true])
    <link rel="preload" href="{{ asset('fonts/plus-jakarta-sans.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body class="lc-lock">
    <img class="lc-lock-mascot" src="{{ asset('images/maskot-gajah-melambai.webp') }}" alt="Maskot badak Lampung Care melambai" width="128" height="128" fetchpriority="high" decoding="async">
    @include('partials.siger-atas')
    <p class="lc-lock-name">Lampung <span>Care</span></p>
    <p class="lc-lock-sub">LUPA KATA SANDI</p>

    <main class="lc-lock-card lc-lock-card--wide @if ($errors->any() || session('error')) lc-shake @endif">
        <h1>Lupa Kata Sandi</h1>
        @if ($step === 2)
            <p class="lc-lock-hint">Bila data yang Anda masukkan cocok, kode OTP {{ max(4, (int) config('otp.length', 6)) }} digit dikirim ke alamat email {{ $emailTersamar }} — masukkan kode itu di sini, lalu buat kata sandi baru. Kode berlaku {{ (int) config('otp.expires_minutes', 10) }} menit sejak kode dibuat (sebelum email terkirim). Bila kode tidak sampai, periksa lagi email dan nomor WhatsApp yang Anda masukkan.</p>
        @else
            <p class="lc-lock-hint">Masukkan email dan nomor WhatsApp yang Anda pakai saat mendaftar. Bila email dan nomor WhatsApp cocok dengan akun Anda, kami mengirim kode OTP ke alamat email itu.</p>
        @endif

        @if (session('status'))
            <p class="lc-lock-ok" role="status">{{ session('status') }}</p>
        @endif
        @if (session('error'))
            <p class="lc-lock-error" role="alert">{{ session('error') }}</p>
        @endif

        @if ($step === 2)
            <form class="lc-lock-form" method="POST" action="{{ route('password.reset.post') }}" novalidate>
                @csrf
                <label for="fpOtp">Kode OTP</label>
                <div class="lc-lock-field lc-lock-code @error('otp') is-invalid @enderror">
                    <input type="text" id="fpOtp" name="otp" value="{{ old('otp') }}" required inputmode="numeric" pattern="[0-9]{{ '{' . max(4, (int) config('otp.length', 6)) . '}' }}" maxlength="{{ max(4, (int) config('otp.length', 6)) }}" autocomplete="one-time-code" autofocus placeholder="{{ max(4, (int) config('otp.length', 6)) }} digit angka">
                </div>
                <span class="hint lc-lock-hint-bawah">Bila data Anda cocok, kode {{ max(4, (int) config('otp.length', 6)) }} digit dikirim ke email Anda dan berlaku {{ (int) config('otp.expires_minutes', 10) }} menit sejak kode dibuat (sebelum email terkirim).</span>
                @error('otp')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                <label for="fpPassword">Kata Sandi Baru</label>
                <div class="lc-lock-field @error('password') is-invalid @enderror">
                    <input type="password" id="fpPassword" name="password" required minlength="12" autocomplete="new-password" placeholder="Masukkan kata sandi baru">
                    <button class="lc-lock-eye toggle-pw" type="button" data-target="fpPassword" aria-label="Tampilkan kata sandi baru" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
                <span class="hint lc-lock-hint-bawah">Minimal 12 karakter, huruf besar-kecil, angka, dan simbol.</span>
                @error('password')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                <label for="fpPasswordConfirmation">Ulangi Kata Sandi Baru</label>
                <div class="lc-lock-field @error('password') is-invalid @enderror">
                    <input type="password" id="fpPasswordConfirmation" name="password_confirmation" required minlength="12" autocomplete="new-password" placeholder="Ketik ulang kata sandi baru">
                    <button class="lc-lock-eye toggle-pw" type="button" data-target="fpPasswordConfirmation" aria-label="Tampilkan konfirmasi kata sandi baru" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>

                <button class="lc-lock-submit" type="submit">Reset Kata Sandi</button>
                <p class="lc-lock-switch"><a href="{{ route('auth.login') }}">Kembali ke Masuk</a></p>
                <p class="lc-lock-switch">Tidak menerima kode? <a href="{{ route('password.request', ['ulang' => 1]) }}">Kirim ulang kode</a> (masukkan lagi email dan nomor WhatsApp Anda).</p>
            </form>
        @else
            <form class="lc-lock-form" method="POST" action="{{ route('password.otp.request') }}" novalidate>
                @csrf
                <label for="fpEmail">Email</label>
                <div class="lc-lock-field @error('email') is-invalid @enderror">
                    <input type="email" id="fpEmail" name="email" value="{{ old('email') }}" required autocomplete="email" autofocus placeholder="nama@email.com">
                </div>
                @error('email')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                <label for="fpWhatsapp">Nomor WhatsApp</label>
                <div class="lc-lock-field @error('whatsapp') is-invalid @enderror">
                    <input type="tel" id="fpWhatsapp" name="whatsapp" value="{{ old('whatsapp') }}" required inputmode="numeric" autocomplete="tel" pattern="^\+?(08[0-9]{8,13}|62[0-9]{8,13})$" placeholder="08xxxxxxxxxx">
                </div>
                <span class="hint lc-lock-hint-bawah">Nomor yang sama dengan yang Anda pakai saat mendaftar.</span>
                @error('whatsapp')
                    <span class="field-error">{{ $message }}</span>
                @enderror

                @include('partials.captcha', ['captchaQuestion' => $captchaQuestion, 'captchaKey' => 'otp'])

                <button class="lc-lock-submit" type="submit">Kirim Kode OTP</button>
                <p class="lc-lock-switch"><a href="{{ route('auth.login') }}">Kembali ke Masuk</a></p>
            </form>
        @endif
    </main>

    @include('partials.auth-tautan-tamu')

    <p class="lc-lock-copy">&copy; 2026 Lampung Care. Hak Cipta Dilindungi Undang-Undang.</p>

    <script src="{{ asset('js/auth-panel.js') }}?v={{ filemtime(public_path('js/auth-panel.js')) }}" defer></script>
    <script src="{{ asset('js/forgot-password-validate.js') }}?v={{ filemtime(public_path('js/forgot-password-validate.js')) }}" defer></script>
</body>
</html>
