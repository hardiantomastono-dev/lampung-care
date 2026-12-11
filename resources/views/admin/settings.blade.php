@extends('layouts.admin')

@section('title', 'Pengaturan — Dashboard Admin Lampung Care')
@section('page-title', 'Pengaturan')

@section('content')
    {{-- H20-r17: saat wajib-ganti kata sandi, form lain tidak
         dirender (middleware hanya mengizinkan ganti kata sandi) —
         banner mengarahkan langsung ke form kata sandi. --}}
    @php $wajibGantiSandi = (bool) $admin->must_change_password; @endphp
    @if ($wajibGantiSandi)
        <div class="flash flash-rejected" role="alert" style="margin-bottom:18px">
            Kata sandi Anda masih kata sandi awal — silakan <a href="#ubah-kata-sandi">ganti kata sandi</a> terlebih dahulu sebelum memakai dashboard. Form lain disembunyikan sampai kata sandi diganti.
        </div>
    @endif
    <section class="lc-panel lc-rise" style="--d:0ms" aria-label="Profil admin">
        <h2>Profil Admin</h2>
        <dl class="lc-detail-facts">
            <div>
                <dt>Nama</dt>
                <dd>{{ $admin->name }}</dd>
            </div>
            <div>
                <dt>Email</dt>
                <dd>{{ $admin->email }}</dd>
            </div>
            <div>
                <dt>Peran</dt>
                {{-- H19-r12: label peran dinamis seperti sidebar;
                     ZIP #94: peran staf dari labelPeran(). --}}
                <dd>{{ $admin->labelPeran() }}</dd>
            </div>
        </dl>
        @if (! $wajibGantiSandi)
        {{-- ZIP #101: foto profil admin (laporan user 9 Des: "ko
             gada foto admin utamanya"). Ada foto = tampil; belum
             ada = placeholder inisial yang terlihat disengaja.
             Unggah/ganti lewat form di bawahnya; foto lama
             dibersihkan server sesudah foto baru tersimpan. --}}
        @php
            $kataProfil = preg_split('/\s+/', trim($admin->name));
            $inisialProfil = strtoupper(mb_substr($kataProfil[0] ?? 'A', 0, 1) . mb_substr($kataProfil[1] ?? '', 0, 1));
        @endphp
        <div class="lc-profile-photo">
            @if ($admin->punyaFotoProfil())
                <img class="lc-profile-photo-img" src="{{ route('admin.settings.photo.show') }}" alt="Foto profil {{ $admin->name }}" width="96" height="96" loading="lazy" decoding="async">
            @else
                <span class="lc-profile-photo-placeholder" aria-label="Belum ada foto profil">{{ $inisialProfil }}</span>
            @endif
            <form class="lc-profile-photo-form" method="POST" action="{{ route('admin.settings.photo') }}" enctype="multipart/form-data">
                @csrf
                <div class="form-field">
                    <label for="profile_photo">{{ $admin->punyaFotoProfil() ? 'Ganti Foto Profil' : 'Unggah Foto Profil' }}</label>
                    <input type="file" id="profile_photo" name="photo" accept="image/jpeg,image/png,image/webp" required>
                    <p class="hint">JPG, PNG, atau WebP, maksimal 5 MB. Foto tampil di Profil Admin, sidebar Dashboard, dan daftar Kelola Admin (khusus Admin Utama). Selama kata sandi awal belum diganti, sidebar menampilkan avatar bawaan dan form foto disembunyikan.</p>
                    @error('photo')
                        <p class="lc-field-error">{{ $message }}</p>
                    @enderror
                </div>
                <p><button class="btn btn-primary" type="submit">{{ $admin->punyaFotoProfil() ? 'Ganti Foto' : 'Unggah Foto' }}</button></p>
            </form>
            @if ($admin->punyaFotoProfil())
                <form method="POST" action="{{ route('admin.settings.photo.destroy') }}">
                    @csrf
                    @method('DELETE')
                    <p><button class="btn btn-secondary" type="submit" data-confirm="Hapus foto profil? Tampilan kembali ke placeholder inisial/avatar bawaan.">Hapus Foto Profil</button></p>
                </form>
            @endif
        </div>
        {{-- ZIP #88: ubah nama tampil admin sendiri — nama ini tampil
             di profil sidebar + sapaan "Halo, ..." dashboard. --}}
        <form class="lc-form-narrow" method="POST" action="{{ route('admin.settings.name') }}">
            @csrf
            <div class="form-field">
                <label for="admin_name">Ubah Nama</label>
                <div class="clear-wrap">
                    <input type="text" id="admin_name" name="name" value="{{ old('name', $admin->name) }}" required minlength="2" maxlength="100" autocomplete="name" placeholder="Nama tampil admin">
                    <button type="button" class="clear-input" data-clear-target="admin_name" aria-label="Kosongkan kolom nama" title="Kosongkan" @if (trim((string) old('name', $admin->name)) === '') hidden @endif>&times;</button>
                </div>
                @error('name')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
            </div>
            <p><button class="btn btn-primary" type="submit">Simpan Nama</button></p>
        </form>
        @if ($admin->boleh('cerita.lihat'))
            {{-- H20-M12/r17: label mengikuti kemampuan (Pengamat
                 hanya melihat, bukan mengelola). --}}
            <p><a class="btn btn-secondary" href="{{ route('admin.stories.index') }}">{{ $admin->boleh('cerita.kelola') ? 'Kelola Cerita Lampung Care' : ($admin->boleh('cerita.terbit') ? 'Cerita Lampung Care (Terbitkan/Tarik)' : 'Lihat Cerita Lampung Care') }}</a></p>
        @endif
        @endif
    </section>

    @if (! $wajibGantiSandi)
    <section class="lc-panel lc-rise" style="--d:30ms" aria-label="Ubah email">
        <h2>Ubah Email</h2>
        <p class="lc-panel-sub">Email saat ini: <strong>{{ $admin->email }}</strong>. Email dipakai untuk masuk Dashboard bersama kata sandi Anda (admin masuk tanpa kode verifikasi). Wajib kata sandi saat ini; email baru aktif sesudah tautan konfirmasi yang dikirim ke email baru itu diklik (berlaku {{ $gantiEmailMenit }} menit sejak tautan dibuat, sebelum email terkirim) — tautan hanya bekerja di browser yang sedang masuk sebagai admin ini; bila belum masuk, masuk dulu lalu klik tautannya lagi. Pemberitahuan juga dikirim ke email lama. Kuota permintaan ubah email: maksimal {{ $gantiEmailKuotaMaks }} permintaan per {{ $gantiEmailKuotaJendela }} per akun — percobaan yang gagal terkirim pun ikut terhitung kuota itu.</p>

        <form class="lc-form-narrow" method="POST" action="{{ route('admin.settings.email') }}">
            @csrf
            <div class="form-field">
                <label for="email_baru">Email baru</label>
                <div class="clear-wrap">
                    <input type="email" id="email_baru" name="email" value="{{ old('email') }}" required autocomplete="email" placeholder="nama@contoh.id">
                    <button type="button" class="clear-input" data-clear-target="email_baru" aria-label="Kosongkan kolom email baru" title="Kosongkan" @if (trim((string) old('email')) === '') hidden @endif>&times;</button>
                </div>
                @error('email')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-field">
                <label for="email_current_password">Kata sandi saat ini</label>
                <div class="pw-wrap">
                    <input type="password" id="email_current_password" name="current_password" required autocomplete="new-password">
                    <button type="button" class="toggle-pw" data-target="email_current_password" aria-label="Tampilkan kata sandi saat ini untuk ubah email" aria-pressed="false">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
                @error('current_password')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
            </div>
            <p><button class="btn btn-primary" type="submit">Kirim Tautan Konfirmasi</button></p>
        </form>
    </section>
    @endif

    <section class="lc-panel lc-rise" style="--d:60ms" aria-label="Ubah kata sandi" id="ubah-kata-sandi">
        <h2>Ubah Kata Sandi</h2>

        {{-- H20-r17: daftar $errors global DIHAPUS — error tampil
             sekali di bawah field masing-masing (sebelumnya error
             nama/email muncul di seksi kata sandi + dobel di field). --}}

        <form class="lc-form-narrow" method="POST" action="{{ route('admin.settings.password') }}">
            @csrf
            <div class="form-field">
                <label for="current_password">Kata sandi lama</label>
                <div class="pw-wrap">
                    <input type="password" id="current_password" name="current_password" required autocomplete="new-password">
                    <button type="button" class="toggle-pw" data-target="current_password" aria-label="Tampilkan kata sandi lama" aria-pressed="false">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
                @error('current_password')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-field">
                <label for="password">Kata sandi baru</label>
                <div class="pw-wrap">
                    <input type="password" id="password" name="password" required minlength="12" autocomplete="new-password">
                    <button type="button" class="toggle-pw" data-target="password" aria-label="Tampilkan kata sandi baru" aria-pressed="false">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
                <p class="hint">Minimal 12 karakter, harus mengandung huruf besar, huruf kecil, angka, dan simbol.</p>
                @error('password')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-field">
                <label for="password_confirmation">Konfirmasi kata sandi baru</label>
                <div class="pw-wrap">
                    <input type="password" id="password_confirmation" name="password_confirmation" required minlength="12" autocomplete="new-password">
                    <button type="button" class="toggle-pw" data-target="password_confirmation" aria-label="Tampilkan konfirmasi kata sandi baru" aria-pressed="false">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
                @error('password_confirmation')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
            </div>
            <button class="btn btn-primary" type="submit">Simpan Kata Sandi</button>
        </form>
    </section>

    @if (! $wajibGantiSandi)
    {{-- ZIP #94: Agen AI + tampilan situs = pengaturan situs
         global, hanya peran pengaturan.situs (admin). Profil
         sendiri di atas tetap bisa diubah semua peran. --}}
    @if ($admin->boleh('pengaturan.situs'))
    <section class="lc-panel lc-rise" style="--d:120ms" aria-label="Pengaturan Agen AI">
        <h2>Agen AI</h2>
        {{-- ZIP #136: hanya status yang tampil — teks panjang penjelasan
             kunci Gemini dibuang. Kunci tidak pernah ditampilkan. --}}
        @if ($adaKunciGemini ?? false)
            <p><span class="lc-ai-mode lc-ai-mode--gemini" role="status"><img class="lc-ai-mode__badak" src="{{ asset('images/badak-senang-avatar.webp') }}" alt="" width="32" height="32">Mode Gemini</span></p>
        @else
            <p><span class="lc-ai-mode lc-ai-mode--aturan" role="status"><img class="lc-ai-mode__badak" src="{{ asset('images/badak-marah-avatar.webp') }}" alt="" width="32" height="32">Mode Aturan</span></p>
        @endif
    </section>
    @endif

    {{-- ZIP #123: ambang peringatan pola dashboard — hanya peran
         pengaturan.situs (sama seperti warna aksen/glass frost). --}}
    @if ($admin->boleh('pengaturan.situs'))
    <section class="lc-panel lc-rise" style="--d:120ms" aria-label="Pengaturan peringatan pola">
        <h2>Peringatan Pola Laporan</h2>
        <p class="lc-panel-note">Dashboard menampilkan peringatan bila kategori dan wilayah yang sama muncul berulang. Atur di sini seberapa banyak dan seberapa cepat pola itu dianggap perlu diperhatikan. Peringatan tidak mengubah status laporan apa pun.</p>
        <form method="POST" action="{{ route('admin.settings.peringatan-pola') }}">
            @csrf
            <div class="lc-set-row">
                <label for="pola_ambang">Minimal jumlah laporan</label>
                <input type="number" id="pola_ambang" name="pola_ambang" min="{{ \App\Services\PeringatanPola::AMBANG_MIN }}" max="{{ \App\Services\PeringatanPola::AMBANG_MAKS }}" step="1" value="{{ old('pola_ambang', $polaAmbang) }}" required>
                @error('pola_ambang')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="lc-set-row">
                <label for="pola_hari">Dalam rentang hari terakhir</label>
                <input type="number" id="pola_hari" name="pola_hari" min="{{ \App\Services\PeringatanPola::HARI_MIN }}" max="{{ \App\Services\PeringatanPola::HARI_MAKS }}" step="1" value="{{ old('pola_hari', $polaHari) }}" required>
                @error('pola_hari')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
            </div>
            <p style="margin-top:12px"><button class="btn btn-primary" type="submit">Simpan Ambang Peringatan Pola</button></p>
        </form>
    </section>
    @endif

    <section class="lc-panel lc-rise" style="--d:180ms" aria-label="Pengaturan tampilan">
        <h2>Tampilan</h2>
        @if ($admin->boleh('pengaturan.situs'))
        <p class="lc-panel-note" style="margin-top:4px">Warna dan kaca</p>

        <div class="lc-set-row">
            <h3>Warna aksen</h3>
            <p>Dipakai untuk sidebar, kartu hero, sorotan, dan logo. Ketuk satu warna contoh — seluruh dashboard berubah seketika dan warna itu tersimpan otomatis. Warna bebas di bawah baru tersimpan sesudah tombol Simpan Warna Aksen ditekan.</p>
            <form id="lc-accent-form" method="POST" action="{{ route('admin.settings.accent') }}">
                @csrf
                {{-- Hunt 30 B-r10/C-r01 + Hunt 31 B-r03: sesi halaman +
                     nomor urut klik + basis generasi global saat
                     halaman dibuka ("-g<N>") supaya server menolak
                     request klik lama yang commit belakangan,
                     termasuk fetch basi lintas tab/muat-ulang. --}}
                <input type="hidden" name="sesi_aksen" id="lc-accent-sesi" value="{{ \Illuminate\Support\Str::random(24) }}-g{{ \App\Models\Setting::generasiAksen() }}">
                <input type="hidden" name="urutan_aksen" id="lc-accent-urutan" value="0">
                <div class="lc-accent-swatches" role="group" aria-label="Pilihan warna aksen">
                    @foreach ($accentPresets as $preset)
                        <button class="lc-accent-swatch {{ $preset['kelas'] }} @if (strtoupper($preset['value']) === strtoupper($accentColor)) is-active @endif" type="button" data-color="{{ $preset['value'] }}" aria-pressed="{{ strtoupper($preset['value']) === strtoupper($accentColor) ? 'true' : 'false' }}" aria-label="{{ $preset['label'] }} ({{ $preset['value'] }})" title="{{ $preset['label'] }} — {{ $preset['value'] }}"></button>
                    @endforeach
                </div>
                <div class="lc-accent-custom">
                    <label for="accent_color">Warna bebas</label>
                    <input type="color" id="accent_color" name="accent_color" value="{{ $accentColor }}">
                    <code id="lc-accent-hex">{{ $accentColor }}</code>
                    <span class="lc-accent-saved" id="lc-accent-saved" role="status" aria-live="polite"></span>
                </div>
                @error('accent_color')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
                <p style="margin-top:12px"><button class="btn btn-primary" type="submit">Simpan Warna Aksen</button></p>
            </form>
        </div>

        <div class="lc-set-row">
            <h3>Glass frost</h3>
            <form method="POST" action="{{ route('admin.settings.glass-frost') }}">
                @csrf
                <label class="lc-frost-label" for="glass_frost">Seberapa buram latar di balik panel kaca — <output id="lc-frost-value" for="glass_frost">{{ $glassFrost }}%</output></label>
                <input class="lc-frost-range" type="range" id="glass_frost" name="glass_frost" min="0" max="100" step="1" value="{{ $glassFrost }}">
                @error('glass_frost')
                    <p class="lc-field-error">{{ $message }}</p>
                @enderror
                <p style="margin-top:12px"><button class="btn btn-primary" type="submit">Simpan Glass Frost</button></p>
            </form>
            {{-- Contoh pratinjau glass frost (2026-12-07): latar dashboard
                 adalah gradien pucat yang halus, jadi beda blur 0–18px
                 hampir tidak terlihat pada panel biasa. Contoh ini
                 memakai pola warna kontras di balik panel kaca yang
                 sama (--lc-glass-blur), sehingga efek slider langsung
                 kentara — saat digeser (live, via admin-settings.js)
                 maupun sesudah Simpan + reload (nilai tersimpan). --}}
            <div class="lc-frost-preview" aria-label="Contoh panel kaca">
                <div class="lc-frost-preview-stripes" aria-hidden="true"></div>
                <div class="lc-frost-preview-glass">
                    <strong>Contoh panel kaca</strong>
                    <span>Geser slider di atas — contoh ini ikut berubah.</span>
                </div>
            </div>
        </div>

        @endif
        <div class="lc-set-row">
            <h3>Gerakan</h3>
            <p>Animasi dan kedalaman</p>

            <div class="lc-set-sub">
                <h4>Reduce motion</h4>
                <p>Mematikan animasi intro, panel yang tersusun masuk, dan angka odometer. Pengaturan sistem perangkat Anda juga dihormati.</p>
                <label class="lc-switch" for="lc-reduce-motion">
                    <input type="checkbox" id="lc-reduce-motion">
                    <span class="lc-track" aria-hidden="true"></span>
                    <span class="lc-switch-label">Kurangi gerakan</span>
                </label>
                {{-- Umpan balik "Tersimpan" (2026-12-07): saklar ini
                     memang tanpa tombol Simpan — tersimpan otomatis ke
                     localStorage begitu digeser — tapi tanpa umpan
                     balik user mengira tidak terjadi apa-apa. Pola
                     yang sama dengan .lc-accent-saved di atas. --}}
                <span class="lc-accent-saved" id="lc-reduce-saved" role="status" aria-live="polite"></span>
            </div>

            <div class="lc-set-sub">
                <h4>Animasi intro</h4>
                <p>Lihat lagi dashboard menyusun dirinya sendiri dari layar gelap.</p>
                <p><button class="btn btn-secondary" type="button" id="lc-replay-intro">Putar Ulang Intro</button></p>
            </div>
        </div>
    </section>
    @endif
@endsection

@push('scripts')
    <script src="{{ asset('js/admin-settings.js') }}?v={{ filemtime(public_path('js/admin-settings.js')) }}" defer></script>
@endpush
