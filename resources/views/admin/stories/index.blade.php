@extends('layouts.admin')

@section('title', (auth('admin')->user()?->boleh('cerita.kelola') ? 'Kelola Cerita Lampung Care' : 'Cerita Lampung Care') . ' — Lampung Care')

@section('content')
    <div class="container">
        <div class="page-head">
            <p class="breadcrumb"><a href="{{ route('admin.dashboard') }}">Dashboard Admin</a> <span aria-hidden="true">/</span> Cerita Lampung Care</p>
            <h1>{{ auth('admin')->user()?->boleh('cerita.kelola') ? 'Kelola Cerita Lampung Care' : 'Cerita Lampung Care' }}</h1>
            {{-- H20-M12: header mengikuti kemampuan peran. --}}
            <p>{{ auth('admin')->user()?->boleh('cerita.kelola')
                ? 'Buat, ubah, hapus, terbitkan, atau tarik cerita dari halaman publik.'
                : (auth('admin')->user()?->boleh('cerita.terbit')
                    ? 'Lihat cerita dan terbitkan atau tarik cerita dari halaman publik.'
                    : 'Hanya melihat daftar cerita — peran Anda tidak bisa mengubah cerita.') }}</p>
        </div>

        <section class="section">
            {{-- Flash success/error dirender SATU kali oleh
                 layouts/admin.blade.php — jangan render lagi di sini
                 (bug flash dobel Kelola Cerita, ZIP #88, pola #87).
                 Blok $errors di bawah TETAP: layout tidak
                 me-render error bag. --}}
            {{-- H16-M4: tampilkan error validasi kata sandi hapus
                 (destroyStory memakai current_password). --}}
            @if ($errors->any())
                <div class="flash flash-rejected" role="alert">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- ZIP #94: buat/ubah/hapus cerita = admin; moderator
                 hanya terbitkan/tarik; pengamat hanya melihat. --}}
            @if (auth('admin')->user()?->boleh('cerita.kelola'))
                <p><a class="btn btn-accent btn-sm" href="{{ route('admin.stories.create') }}">+ Buat Cerita Baru</a></p>
            @endif

            @if ($stories->isEmpty())
                <p class="empty-state">Belum ada cerita.</p>
            @else
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Judul</th>
                                <th>Penulis</th>
                                <th>Status</th>
                                <th>Dibuat</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($stories as $story)
                                <tr>
                                    <td>{{ $story->title }} @if ($story->is_demo)<span class="badge-demo">DATA DEMO</span>@endif</td>
                                    <td>{{ $story->author_name ?? '—' }}</td>
                                    <td>
                                        @if ($story->published_at && $story->published_at <= now())
                                            <span class="badge badge--selesai">Terbit</span>
                                        @elseif ($story->published_at)
                                            <span class="badge badge--menunggu">Terjadwal (belum tampil)</span>
                                        @else
                                            <span class="badge badge--menunggu">Draf</span>
                                        @endif
                                    </td>
                                    <td>{{ $story->created_at->translatedFormat('d M Y H:i') }}</td>
                                    <td class="admin-actions">
                                        @if (auth('admin')->user()?->boleh('cerita.kelola'))
                                            <a class="btn btn-ghost btn-sm" href="{{ route('admin.stories.edit', ['story' => $story->id]) }}">Ubah</a>
                                        @endif
                                        @if (auth('admin')->user()?->boleh('cerita.terbit'))
                                        @if ($story->published_at && $story->published_at <= now())
                                            <form method="POST" action="{{ route('admin.stories.unpublish', ['story' => $story->id]) }}" class="inline-form">
                                                @csrf
                                                <button class="btn btn-secondary btn-sm" type="submit">Tarik</button>
                                            </form>
                                        @else
                                            <form method="POST" action="{{ route('admin.stories.publish', ['story' => $story->id]) }}" class="inline-form">
                                                @csrf
                                                <button class="btn btn-primary btn-sm" type="submit">Terbitkan</button>
                                            </form>
                                        @endif
                                        @endif
                                        {{-- H16-M4: hapus permanen wajib
                                             konfirmasi kata sandi admin. --}}
                                        @if (auth('admin')->user()?->boleh('cerita.hapus'))
                                        <form method="POST" action="{{ route('admin.stories.destroy', ['story' => $story->id]) }}" class="inline-form">
                                            @csrf
                                            @method('DELETE')
                                            {{-- ZIP #100: tombol mata (id unik per cerita). --}}
                                            <span class="pw-wrap pw-wrap--inline">
                                                <input id="hapus-cerita-password-{{ $story->id }}" type="password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi" aria-label="Kata sandi admin untuk menghapus cerita">
                                                <button type="button" class="toggle-pw" data-target="hapus-cerita-password-{{ $story->id }}" aria-label="Tampilkan kata sandi konfirmasi hapus cerita permanen" aria-pressed="false">
                                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                                </button>
                                            </span>
                                            <button class="btn btn-danger btn-sm" type="submit" data-confirm="Hapus cerita ini? Tindakan ini tidak bisa dibatalkan.">Hapus</button>
                                        </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{ $stories->links() }}
            @endif
        </section>
    </div>
@endsection
