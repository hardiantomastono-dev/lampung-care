@extends('layouts.admin')

@section('title', ($pengumuman->exists ? 'Ubah Pengumuman' : 'Buat Pengumuman') . ' — Lampung Care')

@section('content')
    <div class="container">
        <div class="page-head">
            <p><a class="btn btn-secondary js-back" href="{{ route('admin.pengumuman.index') }}">← Kembali ke Pengumuman</a></p>
            <p class="breadcrumb"><a href="{{ route('admin.dashboard') }}">Dashboard Admin</a> <span aria-hidden="true">/</span> <a href="{{ route('admin.pengumuman.index') }}">Pengumuman</a> <span aria-hidden="true">/</span> {{ $pengumuman->exists ? 'Ubah' : 'Buat' }}</p>
            <h1>{{ $pengumuman->exists ? 'Ubah Pengumuman' : 'Buat Pengumuman Baru' }}</h1>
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

            <form class="form-card form-card--pengumuman" method="POST" action="{{ $pengumuman->exists ? route('admin.pengumuman.update', ['pengumuman' => $pengumuman->id]) : route('admin.pengumuman.store') }}">
                @csrf
                @if ($pengumuman->exists)
                    @method('PUT')
                    {{-- H20-r18: token versi isi wajib. --}}
                    <input type="hidden" name="versi_pengumuman" value="{{ \App\Http\Controllers\AdminController::versiPengumuman($pengumuman) }}">
                @endif

                <div class="form-field">
                    <label for="title">Judul pengumuman</label>
                    <input type="text" id="title" name="title" value="{{ old('title', $pengumuman->title) }}" required maxlength="255" placeholder="Mis. Gotong Royong Bersih Desa, Minggu 14 Desember">
                </div>

                <div class="form-field">
                    <label for="body">Isi pengumuman</label>
                    <textarea id="body" name="body" rows="8" required maxlength="5000">{{ old('body', $pengumuman->body) }}</textarea>
                    <p class="hint">Pisahkan paragraf dengan satu baris kosong. Maksimal 5000 karakter.</p>
                </div>

                <div class="form-field">
                    <label for="expires_at">Kedaluwarsa (opsional)</label>
                    <input type="datetime-local" id="expires_at" name="expires_at" value="{{ old('expires_at', $pengumuman->expires_at?->format('Y-m-d\TH:i')) }}">
                    <p class="hint">Kosongkan bila pengumuman tampil terus sampai dimatikan manual. Sesudah tanggal ini lewat, pengumuman berhenti tampil di beranda dan berstatus Kedaluwarsa.</p>
                    @error('expires_at')
                        <p class="lc-field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="form-field form-field--check">
                    <input type="checkbox" id="is_active" name="is_active" value="1" @checked(old('is_active', $pengumuman->is_active))>
                    <label for="is_active">Aktif — tampil di beranda selama belum kedaluwarsa (bila tidak dicentang, pengumuman tersimpan sebagai tidak aktif)</label>
                </div>

                <button class="btn btn-primary" type="submit">{{ $pengumuman->exists ? 'Simpan Perubahan' : 'Buat Pengumuman' }}</button>
                <a class="btn btn-secondary" href="{{ route('admin.pengumuman.index') }}">Kembali</a>
            </form>
        </section>
    </div>
@endsection
