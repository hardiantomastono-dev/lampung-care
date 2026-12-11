@extends('layouts.admin')

@section('title', ($item->exists ? 'Ubah Nomor Darurat' : 'Tambah Nomor Darurat') . ' — Lampung Care')

@section('content')
    <div class="container">
        <div class="page-head">
            <p><a class="btn btn-secondary js-back" href="{{ route('admin.nomor-darurat.index') }}">← Kembali ke Nomor Darurat</a></p>
            <h1>{{ $item->exists ? 'Ubah Nomor Darurat' : 'Tambah Nomor Darurat' }}</h1>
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

            <form class="form-card form-card--darurat" id="formNomorDarurat" method="POST" novalidate action="{{ $item->exists ? route('admin.nomor-darurat.update', ['nomorDarurat' => $item->id]) : route('admin.nomor-darurat.store') }}">
                @csrf
                @if ($item->exists)
                    @method('PUT')
                @endif
                <label>
                    Nama layanan
                    <span class="lc-field-wrap"><input type="text" name="nama" value="{{ old('nama', $item->nama) }}" required maxlength="100" placeholder="Contoh: Puskesmas Sukadana"><span class="lc-field-ikon" aria-hidden="true">!</span></span>
                </label>
                <label>
                    Nomor telepon
                    <span class="lc-field-wrap"><input type="tel" name="nomor" value="{{ old('nomor', $item->nomor) }}" required maxlength="32" placeholder="Contoh: 0812-3456-7890"><span class="lc-field-ikon" aria-hidden="true">!</span></span>
                </label>
                <label>
                    Keterangan (boleh kosong)
                    <span class="lc-field-wrap"><input type="text" name="keterangan" value="{{ old('keterangan', $item->keterangan) }}" maxlength="255" placeholder="Contoh: Layanan 24 jam"><span class="lc-field-ikon" aria-hidden="true">!</span></span>
                </label>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">{{ $item->exists ? 'Simpan Perubahan' : 'Tambah Nomor' }}</button>
                </div>
            </form>
        </section>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/nomor-darurat-validate.js') }}?v={{ filemtime(public_path('js/nomor-darurat-validate.js')) }}" defer></script>
@endpush
