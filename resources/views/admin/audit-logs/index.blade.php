@extends('layouts.admin')

@section('title', 'Riwayat Audit — Dashboard Admin Lampung Care')
@section('page-title', 'Riwayat Audit')

@section('head-actions')
    @if (auth('admin')->user()?->isSuperAdmin())
        <form method="POST" action="{{ route('admin.audit-log.bersihkan') }}">
            @csrf
            <button class="btn btn-danger" type="submit" data-confirm="Bersihkan semua catatan Riwayat Audit? Catatan lama terhapus permanen dan tidak bisa dikembalikan.">Bersihkan</button>
        </form>
    @endif
    <a class="lc-back-btn" href="{{ route('admin.dashboard') }}">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5"/><path d="m12 19-7-7 7-7"/></svg>
        Kembali
    </a>
@endsection

@section('content')
    <section class="lc-panel lc-rise" style="--d:0ms" aria-label="Riwayat audit admin">
        <div class="lc-panel-head">
            <div>
                <h2>Riwayat Audit</h2>
                {{-- Hunt 26 C-r06: pengecualian penanda surat dari retensi 90 hari. --}}
                <p class="lc-panel-note">Jejak aksi admin sensitif — terbaru dulu · entri lebih tua dari 90 hari dihapus otomatis setiap hari bila penjadwal server (schedule:run) berjalan, kecuali penanda buka/cetak surat pengantar: buka pertama serta cetak pertama dan terakhir per laporan dipertahankan, duplikat penanda surat yang lebih tua dari 90 hari dibersihkan berkala (di dalam 90 hari semua jejak buka/cetak dipertahankan)</p>
            </div>
        </div>

        {{-- Filter memakai dropdown KUSTOM .lc-dd (ZIP #65, seperti filter
             dashboard) supaya daftar pilihan tampil senada dengan situs,
             bukan dropdown putih bawaan browser. Form ini TIDAK
             autosubmit (tanpa data-autosubmit): memilih opsi hanya
             mengisi hidden input, pengiriman tetap lewat tombol
             Terapkan Filter — lihat guard di public/js/admin.js. --}}
        @php
            $adminAktif = $admins->firstWhere('id', $filters['admin_id']);
            // H20-r11: label filter snapshot pelaku terhapus.
            $snapshotAktif = is_string($filters['admin_id'] ?? null) && str_starts_with($filters['admin_id'], 'snapshot:')
                ? ($pelakuSnapshot ?? collect())->firstWhere('admin_email', substr($filters['admin_id'], 9))
                : null;
        @endphp
        <form class="lc-filter lc-filter-audit" action="{{ route('admin.audit-log') }}" method="get" role="search">
            <div class="lc-filter-row">
                <div class="lc-filter-field">
                    <span class="lc-filter-caption">Aksi</span>
                    <div class="lc-dd" data-lc-dd>
                        <input type="hidden" name="aksi" value="{{ $filters['aksi'] ?? '' }}">
                        <button type="button" class="lc-dd-btn" aria-haspopup="listbox" aria-expanded="false">
                            <span class="lc-dd-label">{{ $filters['aksi'] !== null ? \App\Models\AdminAuditLog::labelAksi($filters['aksi']) : 'Semua aksi' }}</span>
                            <svg class="lc-dd-chevron" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                        </button>
                        <ul class="lc-dd-list" role="listbox" aria-label="Filter aksi" hidden>
                            <li role="option" data-value="" aria-selected="{{ $filters['aksi'] === null ? 'true' : 'false' }}" tabindex="-1">Semua aksi</li>
                            @foreach ($aksiList as $nilaiAksi)
                                <li role="option" data-value="{{ $nilaiAksi }}" aria-selected="{{ $filters['aksi'] === $nilaiAksi ? 'true' : 'false' }}" tabindex="-1">{{ \App\Models\AdminAuditLog::labelAksi($nilaiAksi) }}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
                <div class="lc-filter-field">
                    <span class="lc-filter-caption">Admin</span>
                    <div class="lc-dd" data-lc-dd>
                        <input type="hidden" name="admin_id" value="{{ $filters['admin_id'] ?? '' }}">
                        <button type="button" class="lc-dd-btn" aria-haspopup="listbox" aria-expanded="false">
                            <span class="lc-dd-label">{{ $adminAktif?->name ?? ($snapshotAktif ? $snapshotAktif->admin_name.' (akun terhapus)' : 'Semua admin') }}</span>
                            <svg class="lc-dd-chevron" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                        </button>
                        <ul class="lc-dd-list" role="listbox" aria-label="Filter admin" hidden>
                            <li role="option" data-value="" aria-selected="{{ $filters['admin_id'] === null ? 'true' : 'false' }}" tabindex="-1">Semua admin</li>
                            @foreach ($admins as $admin)
                                <li role="option" data-value="{{ $admin->id }}" aria-selected="{{ $filters['admin_id'] === $admin->id ? 'true' : 'false' }}" tabindex="-1">{{ $admin->name }}</li>
                            @endforeach
                            {{-- H20-r11: pelaku snapshot yang akunnya terhapus. --}}
                            @foreach ($pelakuSnapshot ?? [] as $snapshot)
                                <li role="option" data-value="snapshot:{{ $snapshot->admin_email }}" aria-selected="{{ $filters['admin_id'] === 'snapshot:'.$snapshot->admin_email ? 'true' : 'false' }}" tabindex="-1">{{ $snapshot->admin_name ?? $snapshot->admin_email }} (akun terhapus)</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
                <div class="lc-filter-field">
                    <span class="lc-filter-caption">Tanggal</span>
                    <input type="date" name="tanggal" value="{{ $filters['tanggal'] ?? '' }}" aria-label="Tanggal">
                </div>
            </div>
            <div class="lc-filter-row lc-filter-actions">
                <button class="lc-btn" type="submit">Terapkan Filter</button>
                <a class="lc-btn-ghost" href="{{ route('admin.audit-log') }}">Reset</a>
            </div>
        </form>

        @if ($logs->total() > 0)
            <p class="lc-count">Menampilkan <b>{{ $logs->firstItem() }}–{{ $logs->lastItem() }}</b> dari <b>{{ $logs->total() }}</b> entri audit</p>
        @endif

        @if ($logs->isEmpty())
            <p class="empty-state">Belum ada entri audit untuk filter ini.</p>
        @else
            <ul class="lc-report-list">
                @foreach ($logs as $log)
                    <li class="lc-report-card">
                        <div class="lc-report-top">
                            <span class="track-code">{{ \App\Models\AdminAuditLog::labelAksi($log->aksi) }}</span>
                            <span class="lc-report-time" title="{{ $log->created_at->translatedFormat('d F Y, H:i') }} WIB">{{ $log->created_at->diffForHumans() }}</span>
                        </div>
                        {{-- Hunt 31 C-r02: nilai tampil detailUntuk() yang
                             menentukan (penanda percobaan-cetak tersembunyi;
                             detail yang tinggal penanda tidak dirender). --}}
                        @php($detailTampil = $log->detailUntuk(auth('admin')->user()))
                        @if ($detailTampil)
                            <p class="lc-report-desc">{{ $detailTampil }}</p>
                        @endif
                        <p class="lc-report-meta">
                            {{-- H19-M3: snapshot pelaku bila akunnya sudah dihapus. --}}
                            {{ $log->namaPelaku() }}@if ($log->emailPelaku()) ({{ $log->emailPelaku() }})@endif
                            @if ($log->ip_address)
                                · IP {{ $log->ip_address }}
                            @endif
                        </p>
                    </li>
                @endforeach
            </ul>

            {{ $logs->links() }}
        @endif
    </section>
@endsection
