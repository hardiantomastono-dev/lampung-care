@extends('layouts.admin')

@section('title', 'Kelola Nomor Darurat — Lampung Care')

@section('content')
    <div class="container">
        <div class="page-head">
            <p class="breadcrumb"><a href="{{ route('admin.dashboard') }}">Dashboard Admin</a> <span aria-hidden="true">/</span> Nomor Darurat</p>
            <h1>Kelola Nomor Darurat</h1>
            <p>Nomor tambahan di sini tampil di halaman Nomor Darurat, sesudah nomor bawaan. Nomor bawaan tetap tampil.</p>
        </div>

        <section class="section">
            @if ($errors->any())
                <div class="flash flash-rejected" role="alert">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if (auth('admin')->user()?->boleh('darurat.kelola'))
                <p><a class="btn btn-accent btn-sm" href="{{ route('admin.nomor-darurat.create') }}">+ Tambah Nomor Darurat</a></p>
            @endif

            @if ($daftar->isEmpty())
                <p class="empty-state">Belum ada nomor darurat tambahan.</p>
            @else
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Nama Layanan</th><th>Nomor</th><th>Keterangan</th><th>Aksi</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($daftar as $item)
                                <tr>
                                    <td>{{ $item->nama }}</td>
                                    <td>{{ $item->nomor }}</td>
                                    <td>{{ $item->keterangan ?? '—' }}</td>
                                    <td class="admin-actions">
                                        @if (auth('admin')->user()?->boleh('darurat.kelola'))
                                        <a class="btn btn-ghost btn-sm" href="{{ route('admin.nomor-darurat.edit', ['nomorDarurat' => $item->id]) }}">Ubah</a>
                                        <form method="POST" action="{{ route('admin.nomor-darurat.destroy', ['nomorDarurat' => $item->id]) }}" class="inline-form">
                                            @csrf
                                            @method('DELETE')
                                            <span class="pw-wrap pw-wrap--inline">
                                                <input id="hapus-darurat-password-{{ $item->id }}" type="password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi" aria-label="Kata sandi admin untuk menghapus nomor darurat {{ $item->nama }}">
                                                <button type="button" class="toggle-pw" data-target="hapus-darurat-password-{{ $item->id }}" aria-label="Tampilkan kata sandi konfirmasi hapus nomor darurat" aria-pressed="false">
                                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                                </button>
                                            </span>
                                            <button type="submit" class="lc-report-hide-btn" data-confirm="Hapus nomor darurat &quot;{{ $item->nama }}&quot; permanen?" aria-label="Hapus nomor darurat {{ $item->nama }} permanen" title="Hapus nomor darurat permanen">&times;</button>
                                        </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $daftar->links() }}
            @endif
        </section>
    </div>
@endsection
