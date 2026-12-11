{{-- Verifikasi email registrasi dengan KODE 6 DIGIT (ZIP #84;
     ZIP #106 gaya diselaraskan halaman tersendiri Masuk Admin).
     Warga memasukkan email + kode yang dikirim ke inbox-nya;
     kode berlaku 10 menit, maks. 5 tebakan salah. Halaman ini
     bisa dibuka TAMU (tanpa login). Kode polos TIDAK PERNAH
     ditampilkan di layar ini. --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verifikasi Email — Lampung Care</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
    @include('partials.meta-seo', ['metaJudul' => 'Verifikasi Email — Lampung Care', 'metaDeskripsi' => 'Verifikasi alamat email akun Lampung Care Anda dengan kode 6 digit yang kami kirim.', 'metaNoindex' => true])
    <link rel="preload" href="{{ asset('fonts/plus-jakarta-sans.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body class="lc-lock">
    <img class="lc-lock-mascot" src="{{ asset('images/maskot-gajah-melambai.webp') }}" alt="Maskot badak Lampung Care melambai" width="128" height="128" fetchpriority="high" decoding="async">
    @include('partials.siger-atas')
    <p class="lc-lock-name">Lampung <span>Care</span></p>
    <p class="lc-lock-sub">VERIFIKASI EMAIL</p>

    <main class="lc-lock-card lc-lock-card--wide @if ($errors->any() || session('error')) lc-shake @endif">
        <h1>Verifikasi Email</h1>
        {{-- Hunt 24 C-r03: urutan dua kode hanya untuk yang belum masuk;
             sesi akun yang sama langsung diarahkan tanpa kode kedua,
             sesi akun lain diminta keluar dulu (AuthController). --}}
        <p class="lc-lock-hint">Masukkan kode verifikasi {{ max(4, (int) config('otp.length', 6)) }} digit yang dikirim ke alamat email Anda. Kode yang dikirim berlaku {{ (int) config('otp.expires_minutes', 10) }} menit sejak kode dibuat (sebelum email terkirim). @if (auth('web')->check() || auth('admin')->check()) Bila Anda sudah masuk dengan akun yang sama, sesudah email terverifikasi Anda langsung diarahkan ke halaman Anda tanpa kode kedua; bila Anda masuk dengan akun lain, Anda diminta keluar dulu, lalu masuk lagi dengan akun yang baru terverifikasi. @else Bila Anda belum masuk, ini kode <b>pertama</b> dari dua kode berurutan: sesudah email terverifikasi, Anda diarahkan ke halaman Masuk; isi email + kata sandi di sana, lalu kode <b>kedua</b> (kode masuk) dikirim ke email yang sama untuk menyelesaikan proses masuk. @endif</p>
        {{-- Hunt 30 S1: penanda dipasang di semua cabang daftar/
             kirim-ulang tamu (anti-enumerasi); cabang itu berredaksi
             kondisional (data-kode-kondisional=1) supaya hitung
             mundur tidak mengklaim kode baru pasti terkirim. Hanya
             kirim-ulang login terkonfirmasi yang redaksinya pasti. --}}
        @if (! empty($kedaluwarsaKode))
            <p class="lc-lock-note" data-kode-kedaluwarsa="{{ $kedaluwarsaKode }}" data-kode-kondisional="{{ ($kedaluwarsaKondisional ?? true) ? '1' : '0' }}" data-server-now="{{ now()->timestamp }}" role="timer"></p>
        @endif

        {{-- Hunt 21 M6: tampilkan email tujuan + jalan koreksi
             sebelum verifikasi. Alamat ini yang diisi pengguna
             sendiri saat daftar/kirim ulang, jadi menampilkannya
             tidak membocorkan apakah email terdaftar. --}}
        @if (! empty($email))
            <p class="lc-lock-note">Kode dikirim ke alamat yang Anda isi: <strong>{{ $email }}</strong>. Periksa ejaannya — kode hanya sampai bila ejaannya persis sama. Bila salah ketik, <a href="{{ route('auth.register') }}">daftar ulang dengan email yang benar</a>.</p>
        @else
            <p class="lc-lock-note">Periksa ejaan alamat email yang Anda isi — kode hanya sampai bila ejaannya persis sama. Bila salah ketik saat daftar, <a href="{{ route('auth.register') }}">daftar ulang dengan email yang benar</a>.</p>
        @endif

        @if (session('status'))
            <p class="lc-lock-ok" role="status">{{ session('status') }}</p>
        @endif
        @if (session('error'))
            <p class="lc-lock-error" role="alert">{{ session('error') }}</p>
        @endif

        <form class="lc-lock-form" id="verifyEmailForm" method="POST" action="{{ route('verification.code.submit') }}" novalidate>
            @csrf
            <label for="verifyEmail">Email</label>
            <div class="lc-lock-field @error('email') is-invalid @enderror">
                <input type="email" id="verifyEmail" name="email" value="{{ old('email', $email ?? '') }}" required autocomplete="email" placeholder="nama@email.com">
            </div>
            @error('email')
                <span class="field-error">{{ $message }}</span>
            @enderror

            <label for="verifyKode">Kode Verifikasi</label>
            <div class="lc-lock-field lc-lock-code @error('kode') is-invalid @enderror">
                <input type="text" id="verifyKode" name="kode" value="{{ old('kode') }}" required inputmode="numeric" pattern="[0-9]{{ '{' . max(4, (int) config('otp.length', 6)) . '}' }}" maxlength="{{ max(4, (int) config('otp.length', 6)) }}" autocomplete="one-time-code" placeholder="{{ max(4, (int) config('otp.length', 6)) }} digit angka">
            </div>
            <span class="hint lc-lock-hint-bawah">Kode {{ max(4, (int) config('otp.length', 6)) }} digit yang dikirim ke email Anda berlaku {{ (int) config('otp.expires_minutes', 10) }} menit sejak kode dibuat (sebelum email terkirim), maks. {{ (int) config('otp.max_attempts', 5) }} kali percobaan salah.</span>
            @error('kode')
                <span class="field-error">{{ $message }}</span>
            @enderror

            <button class="lc-lock-submit" type="submit">Verifikasi Email</button>

            <p class="lc-lock-switch"><a href="{{ route('auth.login') }}">Kembali ke Masuk</a></p>
        </form>

        {{-- H19-M4: pintu kirim-ulang di halaman kode ini. Kode
             kedaluwarsa/hilang tidak jalan buntu: minta kode baru
             di sini tanpa login. Batas per-email tetap di server. --}}
        <form class="lc-lock-form lc-lock-form--pisah" id="resendVerifyForm" method="POST" action="{{ route('verification.send.guest') }}" novalidate>
            @csrf
            <p class="lc-lock-note">Kode kedaluwarsa atau tidak sampai? Minta kode baru:</p>
            <label for="resendEmail">Email</label>
            <div class="lc-lock-field">
                <input type="email" id="resendEmail" name="email" value="{{ old('email', $email ?? '') }}" required autocomplete="email" placeholder="nama@email.com">
            </div>
            <button class="lc-lock-submit lc-lock-submit--kedua" type="submit">Kirim Ulang Kode Verifikasi</button>
        </form>
    </main>

    @include('partials.auth-tautan-tamu')

    <p class="lc-lock-copy">&copy; 2026 Lampung Care. Hak Cipta Dilindungi Undang-Undang.</p>

    <script src="{{ asset('js/auth-panel.js') }}?v={{ filemtime(public_path('js/auth-panel.js')) }}" defer></script>
</body>
</html>
