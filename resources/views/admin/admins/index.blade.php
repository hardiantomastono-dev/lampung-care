@extends('layouts.admin')

@section('title', 'Kelola Admin — Lampung Care')

@section('content')
    <div class="container">
        <div class="page-head">
            <p class="breadcrumb"><a href="{{ route('admin.dashboard') }}">Dashboard Admin</a> <span aria-hidden="true">/</span> Kelola Admin</p>
            <h1>Kelola Admin</h1>
            <p>Halaman khusus Admin Utama. Buat akun staf untuk orang lain dengan peran masing-masing, ubah peran staf yang sudah ada, atau hapus akun yang sudah tidak dipakai — sesudah dihapus, akun itu tidak bisa dipakai masuk lagi.</p>
            {{-- ZIP #134 (11 Des 07:36): penjelasan peran dipindah ke halaman
                 khusus Panduan Peran — jangan tumpuk panjang di atas tabel. --}}
            <p>Peran membatasi akses beneran — <a href="{{ route('admin.admins.panduan-peran') }}">lihat Panduan Peran</a>.</p>
        </div>

        <section class="section">
            {{-- Flash success/error dirender SATU kali oleh
                 layouts/admin.blade.php — jangan render lagi di
                 sini (bug flash dobel, ZIP #87). --}}
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Foto</th>
                            <th>Nama</th>
                            <th>Email</th>
                            <th>Peran</th>
                            <th>Dibuat</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($admins as $admin)
                            <tr>
                                <td>
                                    @if ($admin->punyaFotoProfil())
                                        <img class="lc-avatar" src="{{ route('admin.admins.photo.show', ['user' => $admin->id]) }}" alt="Foto profil {{ $admin->name }}" width="44" height="44" loading="lazy" decoding="async">
                                    @else
                                        <span aria-label="Belum ada foto profil {{ $admin->name }}">—</span>
                                    @endif
                                </td>
                                <td>{{ $admin->name }}</td>
                                <td>{{ $admin->email }}</td>
                                <td>
                                    {{-- ZIP #94: badge peran staf. --}}
                                    @if ($admin->isSuperAdmin())
                                        <span class="badge badge--selesai">Admin Utama</span>
                                    @else
                                        <span class="badge badge--menunggu">{{ $admin->labelPeran() }}</span>
                                    @endif
                                </td>
                                <td>{{ $admin->created_at->translatedFormat('d M Y H:i') }}</td>
                                <td class="admin-actions">
                                    {{-- Hapus hanya untuk admin biasa
                                         selain diri sendiri; Admin
                                         Utama tidak bisa dihapus
                                         (guard juga di controller). --}}
                                    @if (! $admin->isSuperAdmin() && $admin->id !== auth('admin')->id())
                                        {{-- ZIP #94: ubah peran staf (wajib
                                             konfirmasi kata sandi Admin
                                             Utama, berlaku seketika). --}}
                                        <form method="POST" action="{{ route('admin.admins.peran', ['user' => $admin->id]) }}" class="inline-form">
                                            @csrf
                                            @method('PUT')
                                            <select name="peran" required aria-label="Peran baru untuk {{ $admin->name }}">
                                                @foreach ($daftarPeran as $nilaiPeran => $labelPeran)
                                                    <option value="{{ $nilaiPeran }}" @selected($admin->peranEfektif() === $nilaiPeran)>{{ $labelPeran }}</option>
                                                @endforeach
                                            </select>
                                            {{-- ZIP #100: tombol mata (id unik per admin). --}}
                                            <span class="pw-wrap pw-wrap--inline">
                                                <input id="ubah-peran-password-{{ $admin->id }}" type="password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi Anda" aria-label="Kata sandi Anda untuk mengubah peran {{ $admin->name }}">
                                                <button type="button" class="toggle-pw" data-target="ubah-peran-password-{{ $admin->id }}" aria-label="Tampilkan kata sandi Anda untuk mengubah peran {{ $admin->name }}" aria-pressed="false">
                                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                                </button>
                                            </span>
                                            <button type="submit" class="btn btn-secondary btn-sm" data-confirm="Ubah peran &quot;{{ $admin->name }}&quot;? Peran baru berlaku seketika, termasuk untuk sesi yang sedang aktif.">Ubah Peran</button>
                                        </form>
                                        {{-- Hunt 21 M6: koreksi email staf yang
                                             salah ketik (wajib konfirmasi kata
                                             sandi Admin Utama + audit; sesi
                                             staf itu ditendang). --}}
                                        <form method="POST" action="{{ route('admin.admins.email', ['user' => $admin->id]) }}" class="inline-form">
                                            @csrf
                                            @method('PUT')
                                            <input type="email" name="email" value="{{ $admin->email }}" required maxlength="255" autocomplete="off" aria-label="Email baru untuk {{ $admin->name }}">
                                            <span class="pw-wrap pw-wrap--inline">
                                                <input id="koreksi-email-password-{{ $admin->id }}" type="password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi Anda" aria-label="Kata sandi Anda untuk mengoreksi email {{ $admin->name }}">
                                                <button type="button" class="toggle-pw" data-target="koreksi-email-password-{{ $admin->id }}" aria-label="Tampilkan kata sandi Anda untuk mengoreksi email {{ $admin->name }}" aria-pressed="false">
                                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                                </button>
                                            </span>
                                            <button type="submit" class="btn btn-secondary btn-sm" data-confirm="Koreksi email &quot;{{ $admin->name }}&quot;? Ia masuk berikutnya dengan email baru dan sesi aktifnya ditendang.">Koreksi Email</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.admins.destroy', ['user' => $admin->id]) }}" class="inline-form">
                                            @csrf
                                            @method('DELETE')
                                            {{-- H19-M1: hapus admin wajib konfirmasi kata sandi Admin Utama. --}}
                                            {{-- ZIP #100: tombol mata (id unik per admin). --}}
                                            <span class="pw-wrap pw-wrap--inline">
                                                <input id="hapus-admin-password-{{ $admin->id }}" type="password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi Anda" aria-label="Kata sandi Anda untuk menghapus akun admin {{ $admin->name }}">
                                                <button type="button" class="toggle-pw" data-target="hapus-admin-password-{{ $admin->id }}" aria-label="Tampilkan kata sandi Anda untuk menghapus akun {{ $admin->name }}" aria-pressed="false">
                                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                                </button>
                                            </span>
                                            <button type="submit" class="lc-report-hide-btn" data-confirm="Hapus akun admin &quot;{{ $admin->name }}&quot; ({{ $admin->email }}) permanen? Akun itu tidak bisa dipakai masuk lagi dan sesi aktifnya akan ditendang." aria-label="Hapus akun admin {{ $admin->name }} permanen" title="Hapus akun admin permanen">&times;</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="section">
            <h2>Buat Akun Staf Baru</h2>
            <p>Akun baru masuk dengan email dan kata sandi di bawah ini sesuai peran yang dipilih (admin masuk tanpa kode verifikasi). Beri tahu orangnya secara langsung — kata sandi tidak dikirim lewat email. Saat login pertama, ia wajib mengganti kata sandi awalnya.</p>

            @if ($errors->any())
                <div class="flash flash-rejected" role="alert">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form class="form-card form-card--staf lc-validasi-getar" method="POST" novalidate action="{{ route('admin.admins.store') }}">
                @csrf

                <div class="form-field">
                    <label for="admin_name">Nama</label>
                    <input type="text" id="admin_name" name="name" value="{{ old('name') }}" required minlength="2" maxlength="100" autocomplete="off" placeholder="Mis. Budi Santoso"><span class="lc-field-ikon" aria-hidden="true">!</span>
                </div>

                <div class="form-field">
                    <label for="admin_email">Email</label>
                    <input type="email" id="admin_email" name="email" value="{{ old('email') }}" required maxlength="255" autocomplete="off" placeholder="nama@contoh.id"><span class="lc-field-ikon" aria-hidden="true">!</span>
                </div>

                {{-- ZIP #94: peran staf baru dipilih Admin Utama. --}}
                <div class="form-field">
                    <label for="admin_peran">Peran</label>
                    <select id="admin_peran" name="peran" required>
                        @foreach ($daftarPeran as $nilaiPeran => $labelPeran)
                            <option value="{{ $nilaiPeran }}" @selected(old('peran', 'pengamat') === $nilaiPeran)>{{ $labelPeran }}</option>
                        @endforeach
                    </select><span class="lc-field-ikon" aria-hidden="true">!</span>
                </div>

                <div class="form-field">
                    <label for="admin_password">Kata sandi</label>
                    <div class="pw-wrap">
                        <input type="password" id="admin_password" name="password" required minlength="12" autocomplete="new-password" placeholder="Minimal 12 karakter, huruf besar-kecil, angka, simbol">
                        <button type="button" class="toggle-pw" data-target="admin_password" aria-label="Tampilkan kata sandi akun staf baru" aria-pressed="false">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div><span class="lc-field-ikon" aria-hidden="true">!</span>
                </div>

                <div class="form-field">
                    <label for="admin_password_confirmation">Ulangi kata sandi</label>
                    <div class="pw-wrap">
                        <input type="password" id="admin_password_confirmation" name="password_confirmation" required minlength="12" autocomplete="new-password">
                        <button type="button" class="toggle-pw" data-target="admin_password_confirmation" aria-label="Tampilkan ulangi kata sandi akun staf baru" aria-pressed="false">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div><span class="lc-field-ikon" aria-hidden="true">!</span>
                </div>

                {{-- H19-M1: buat admin wajib konfirmasi kata sandi
                     Admin Utama sendiri (sesi curian tidak cukup). --}}
                <div class="form-field">
                    <label for="admin_current_password">Kata sandi Anda (konfirmasi)</label>
                    <div class="pw-wrap">
                        <input type="password" id="admin_current_password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi Admin Utama saat ini">
                        <button type="button" class="toggle-pw" data-target="admin_current_password" aria-label="Tampilkan kata sandi Anda (konfirmasi buat akun staf)" aria-pressed="false">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div><span class="lc-field-ikon" aria-hidden="true">!</span>
                </div>

                <button class="btn btn-primary" type="submit">Buat Akun Staf</button>
            </form>
        </section>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/nomor-darurat-validate.js') }}?v={{ filemtime(public_path('js/nomor-darurat-validate.js')) }}" defer></script>
@endpush
