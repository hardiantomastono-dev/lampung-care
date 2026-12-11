{{-- Langkah kode masuk WARGA (ZIP #104; ZIP #106 kode khusus
     warga): halaman tersendiri gaya Masuk Admin, selaras dengan
     halaman Masuk/Daftar. Kode 6 digit dikirim ke email sesudah
     kata sandi benar; sesi login penuh baru diberikan sesudah
     kode benar. --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kode Masuk — Lampung Care</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
    @include('partials.meta-seo', ['metaJudul' => 'Kode Masuk — Lampung Care', 'metaDeskripsi' => 'Masukkan kode verifikasi 6 digit untuk menyelesaikan proses masuk ke akun Lampung Care Anda.', 'metaNoindex' => true])
    <link rel="preload" href="{{ asset('fonts/plus-jakarta-sans.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body class="lc-lock">
    <img class="lc-lock-mascot" src="{{ asset('images/maskot-gajah-melambai.webp') }}" alt="Maskot badak Lampung Care melambai" width="128" height="128" fetchpriority="high" decoding="async">
    @include('partials.siger-atas')
    <p class="lc-lock-name">Lampung <span>Care</span></p>
    <p class="lc-lock-sub">VERIFIKASI MASUK</p>

    <main class="lc-lock-card lc-lock-card--wide @if ($errors->any() || session('error')) lc-shake @endif">
        <h1>Kode Masuk</h1>
        <p class="lc-lock-hint">Satu langkah lagi — demi keamanan akun Anda, masuk wajib dikonfirmasi dengan kode verifikasi yang dikirim ke email Anda.</p>

        <form class="lc-lock-form" id="loginCodeForm" method="POST" action="{{ route('auth.login.code.submit') }}" novalidate>
            @csrf
            <input type="hidden" name="guard" value="web">
            @if (session('status'))
                <p class="lc-lock-ok" role="status">{{ session('status') }}</p>
            @endif
            @if (session('error'))
                <p class="lc-lock-error" role="alert">{{ session('error') }}</p>
            @endif

            {{-- Hunt 21 r05: email tujuan tampil tersamar. --}}
            {{-- Hunt 22 r22: catatan dilunakkan — tidak mengklaim kode
                 masih berlaku sesudah kedaluwarsa/countdown habis. --}}
            <p class="lc-lock-note">Kode verifikasi {{ max(4, (int) config('otp.length', 6)) }} digit yang dikirim ke email Anda ({{ $emailTersamar ?? 'email Anda' }}) berlaku {{ (int) config('otp.expires_minutes', 10) }} menit sejak kode dibuat (sebelum email terkirim). Masukkan kode itu untuk menyelesaikan proses masuk; bila sudah kedaluwarsa, minta kode baru lewat tombol kirim ulang di bawah. <span data-kode-kedaluwarsa="{{ $kedaluwarsaKode ?? '' }}" data-server-now="{{ now()->timestamp }}" role="timer"></span></p>

            <label for="loginKode">Kode Verifikasi</label>
            <div class="lc-lock-field lc-lock-code @error('kode') is-invalid @enderror">
                <input type="text" id="loginKode" name="kode" value="{{ old('kode') }}" required inputmode="numeric" pattern="[0-9]{{ '{' . max(4, (int) config('otp.length', 6)) . '}' }}" maxlength="{{ max(4, (int) config('otp.length', 6)) }}" autocomplete="one-time-code" autofocus placeholder="{{ str_repeat('•', max(4, (int) config('otp.length', 6))) }}">
            </div>
            @error('kode')
                <span class="field-error">{{ $message }}</span>
            @enderror

            <button class="lc-lock-submit" type="submit">Verifikasi &amp; Masuk</button>
        </form>

        <form method="POST" action="{{ route('auth.login.code.resend') }}" class="lc-lock-switch">
            @csrf
            <input type="hidden" name="guard" value="web">
            <span>Kode tidak sampai?</span>
            <button type="submit" class="lc-lock-linkbtn">Kirim ulang kode</button>
        </form>
        {{-- Hunt 21 r05: batal benar-benar membuang pending,
             bukan sekadar kembali ke halaman Masuk. --}}
        <form method="POST" action="{{ route('auth.login.code.cancel') }}" class="lc-lock-switch">
            @csrf
            <input type="hidden" name="guard" value="web">
            <span>Bukan Anda, atau salah email?</span>
            <button type="submit" class="lc-lock-linkbtn">Batalkan proses masuk</button>
        </form>
    </main>

    @include('partials.auth-tautan-tamu')

    <p class="lc-lock-copy">&copy; 2026 Lampung Care. Hak Cipta Dilindungi Undang-Undang.</p>

    <script src="{{ asset('js/auth-panel.js') }}?v={{ filemtime(public_path('js/auth-panel.js')) }}" defer></script>
</body>
</html>
