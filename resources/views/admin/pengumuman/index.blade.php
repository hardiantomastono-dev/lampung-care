@extends('layouts.admin')

@section('title', (auth('admin')->user()?->boleh('pengumuman.kelola') ? 'Kelola Pengumuman' : 'Pengumuman') . ' — Lampung Care')

@section('content')
    <div class="container">
        <div class="page-head">
            <p class="breadcrumb"><a href="{{ route('admin.dashboard') }}">Dashboard Admin</a> <span aria-hidden="true">/</span> Pengumuman</p>
            <h1>{{ auth('admin')->user()?->boleh('pengumuman.kelola') ? 'Kelola Pengumuman' : 'Pengumuman' }}</h1>
            {{-- H20-M12: header mengikuti kemampuan peran. --}}
            <p>{{ auth('admin')->user()?->boleh('pengumuman.kelola')
                ? 'Buat, ubah, hapus, aktifkan, atau nonaktifkan pengumuman yang tampil di beranda.'
                : 'Hanya melihat daftar pengumuman — peran Anda tidak bisa mengubah pengumuman.' }}</p>
        </div>

        <section class="section">
            {{-- Flash success/error dirender SATU kali oleh
                 layouts/admin.blade.php — jangan render lagi di sini
                 (bug flash dobel, ZIP #87). --}}
            {{-- H19-r02: error konfirmasi kata sandi hapus permanen. --}}
            @if ($errors->any())
                <div class="flash flash-rejected" role="alert">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- ZIP #94: pengumuman hanya diubah admin; moderator/
                 pengamat hanya melihat daftar ini. --}}
            @if (auth('admin')->user()?->boleh('pengumuman.kelola'))
                <p><a class="btn btn-accent btn-sm" href="{{ route('admin.pengumuman.create') }}">+ Buat Pengumuman Baru</a></p>
            @endif

            @if ($pengumuman->isEmpty())
                <p class="empty-state">Belum ada pengumuman.</p>
            @else
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Judul</th>
                                <th>Status</th>
                                <th>Kedaluwarsa</th>
                                <th>Dibuat</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($pengumuman as $item)
                                <tr>
                                    <td>{{ $item->title }}</td>
                                    <td>
                                        @if ($item->sudahKedaluwarsa())
                                            <span class="badge badge--menunggu">Kedaluwarsa</span>
                                        @elseif ($item->is_active)
                                            <span class="badge badge--selesai">Aktif</span>
                                        @else
                                            <span class="badge badge--menunggu">Tidak Aktif</span>
                                        @endif
                                    </td>
                                    <td>{{ $item->expires_at?->translatedFormat('d M Y H:i') ?? '—' }}</td>
                                    <td>{{ $item->created_at->translatedFormat('d M Y H:i') }}</td>
                                    <td class="admin-actions admin-actions--pengumuman">
                                        @if (auth('admin')->user()?->boleh('pengumuman.kelola'))
                                        <a class="btn btn-ghost btn-sm" href="{{ route('admin.pengumuman.edit', ['pengumuman' => $item->id]) }}">Ubah</a>
                                        @if ($item->is_active)
                                            <form method="POST" action="{{ route('admin.pengumuman.deactivate', ['pengumuman' => $item->id]) }}" class="inline-form">
                                                @csrf
                                                <button class="btn btn-secondary btn-sm" type="submit">Nonaktifkan</button>
                                            </form>
                                        @else
                                            <form method="POST" action="{{ route('admin.pengumuman.activate', ['pengumuman' => $item->id]) }}" class="inline-form">
                                                @csrf
                                                <button class="btn btn-primary btn-sm" type="submit">Aktifkan</button>
                                            </form>
                                        @endif
                                        {{-- ZIP #87: tombol hapus permanen
                                             (pola data-confirm admin.js;
                                             tanpa inline handler karena
                                             diblokir CSP). ZIP #134: tombol
                                             X (lc-report-hide-btn) diganti
                                             tombol "Hapus" yang jelas —
                                             laporan user 11 Des 07:34, X
                                             saja membingungkan. Konfirmasi
                                             kata sandi (kolom di atas) +
                                             dialog data-confirm tetap. --}}
                                        <form method="POST" action="{{ route('admin.pengumuman.destroy', ['pengumuman' => $item->id]) }}" class="inline-form">
                                            @csrf
                                            @method('DELETE')
                                            {{-- H19-r02: hapus permanen wajib konfirmasi kata sandi admin. --}}
                                            {{-- ZIP #100: tombol mata (id unik per pengumuman). --}}
                                            <span class="pw-wrap pw-wrap--inline">
                                                <input id="hapus-pengumuman-password-{{ $item->id }}" type="password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi" aria-label="Kata sandi admin untuk menghapus pengumuman {{ $item->title }} permanen">
                                                <button type="button" class="toggle-pw" data-target="hapus-pengumuman-password-{{ $item->id }}" aria-label="Tampilkan kata sandi konfirmasi hapus pengumuman permanen" aria-pressed="false">
                                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                                </button>
                                            </span>
                                            <button type="submit" class="btn btn-danger btn-sm" data-confirm="Hapus pengumuman &quot;{{ $item->title }}&quot; permanen? Pengumuman akan hilang dari daftar dan beranda dan tidak bisa dikembalikan." aria-label="Hapus pengumuman {{ $item->title }} permanen" title="Hapus pengumuman permanen">Hapus</button>
                                        </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{ $pengumuman->links() }}
            @endif
        </section>
    </div>
@endsection
