{{-- Lapor Masalah (form Lapor) — dibangun ulang dari preview
     (v-aspirasi .fm). Urutan field PERSIS preview: Nama, Nomor
     WhatsApp, Kecamatan, Desa, Jenis masalah, Laporan Darurat,
     Ceritakan masalahnya, Foto bukti. Laravel menambah dua field
     wajib validasi (Detail alamat setelah Desa; Judul laporan sebelum
     Ceritakan masalahnya) — keduanya disisipkan tanpa mengubah urutan
     relatif field preview. Foto memakai pemilih "Pilih Foto" preview
     (.lc-up); input file tetap ada di baliknya.
     Toggle Laporan Darurat (is_darurat): TAMPILAN dipulihkan seperti
     preview, dan penandanya TERSIMPAN (Tugas 4) — ReportController@store
     menerima is_darurat boolean dan ikut menyimpan urgency='tinggi'.
     Setelah terkirim, pengguna dialihkan ke halaman sukses terpisah
     /lapor/berhasil (ZIP #95) — banner sukses + kode + QR tidak lagi
     menempel di atas form ini. --}}
@extends('layouts.app')

@section('title', 'Lapor Masalah — Lampung Care')

@section('content')
    <div class="v on pg" id="v-aspirasi">
        @include('partials.back-button', ['fallback' => route('home'), 'label' => 'Kembali ke Beranda'])
        <h1>Lapor Masalah</h1>
        <p class="lead">Ceritakan permasalahan di lingkungan Anda. Laporan Anda akan dibaca dan diproses, lalu admin memeriksa dan memutuskan tindak lanjutnya.</p>
        @include('partials.banner-akun-demo')
        <p class="panduan-link">Baru pertama kali melapor? <a href="{{ route('bantuan.index') }}#cara-melapor">Lihat panduan cara melapor</a> — lima langkah bergambar, dari daftar dan masuk sampai memantau status laporan.</p>

        {{-- ZIP #95: banner sukses lama (kode + QR di atas form) sudah
             pindah ke halaman terpisah /lapor/berhasil. Yang tersisa di
             sini hanya pesan ramah bila halaman sukses dibuka tanpa
             session pengiriman yang masih hidup / sudah kedaluwarsa —
             tanpa membocorkan kode lacak siapa pun. --}}
        @if (session('error'))
            <p class="flash flash-rejected" role="alert">{{ session('error') }}</p>
        @endif

        @error('token_kiriman')
            <p class="flash flash-rejected" role="alert">{{ $message }}</p>
        @enderror

        <form class="fm" id="fm" method="POST" action="{{ route('reports.store') }}" enctype="multipart/form-data" novalidate data-desa-url="{{ route('api.villages', ['district' => ':id']) }}">
            @csrf
            {{-- H20-r12/D2: token idempotency sekali pakai — klik
                 ganda / kirim ulang form yang sama tidak membuat
                 laporan kedua. old() mempertahankan token yang sama
                 sesudah koreksi error validasi. --}}
            <input type="hidden" name="token_kiriman" value="{{ old('token_kiriman', $tokenKiriman ?? '') }}">

            <label>
                Nama <span class="optional-label">(opsional)</span>
                <input type="text" id="reporter_name" name="reporter_name" value="{{ old('reporter_name', $prefillNama ?? '') }}" maxlength="100" placeholder="Nama Anda" @error('reporter_name') class="is-invalid" aria-invalid="true" @enderror>
                <span class="hint">Terisi dari akun Anda — boleh diubah atau dikosongkan, laporan Anda tetap diproses. Nama tidak ditampilkan ke publik.</span>
                @error('reporter_name')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>

            <label>
                <span>Nomor WhatsApp <span class="req" aria-hidden="true">*</span></span>
                <input type="tel" id="reporter_wa" name="reporter_wa" value="{{ old('reporter_wa', $prefillWa ?? '') }}" inputmode="numeric" pattern="^\+?(08[0-9]{8,13}|62[0-9]{8,13})$" required placeholder="Contoh: 081234567890" @error('reporter_wa') class="is-invalid" aria-invalid="true" @enderror>
                <span class="hint">Wajib diisi. Nomor terenkripsi, tidak tampil ke publik, hanya untuk tindak lanjut laporan.</span>
                @error('reporter_wa')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>

            <label>
                <span>Kecamatan <span class="req" aria-hidden="true">*</span></span>
                <select id="district_id" name="district_id" required @error('district_id') class="is-invalid" aria-invalid="true" @enderror>
                    <option value="">Pilih Kecamatan</option>
                    @foreach ($districts as $district)
                        <option value="{{ $district->id }}" @selected(old('district_id') == $district->id)>{{ $district->name }}</option>
                    @endforeach
                </select>
                @error('district_id')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>

            <label>
                <span>Desa <span class="req" aria-hidden="true">*</span></span>
                <select id="village_id" name="village_id" required data-selected="{{ old('village_id') }}" aria-describedby="village_hint" @error('village_id') class="is-invalid" aria-invalid="true" @enderror>
                    <option value="">Pilih desa</option>
                </select>
                {{-- Hunt 32 C-r08: hint mengikuti keadaan dropdown desa
                     (diperbarui app.js) dan diumumkan ke pembaca layar
                     lewat aria-live saat memuat/termumat/gagal. --}}
                <span class="hint" id="village_hint" aria-live="polite">Pilih kecamatan terlebih dahulu untuk memuat daftar desa.</span>
                @error('village_id')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>

            <label>
                <span>Detail alamat <span class="req" aria-hidden="true">*</span></span>
                <input type="text" id="address_detail" name="address_detail" value="{{ old('address_detail') }}" required maxlength="255" placeholder="Contoh: RT 03 RW 01, dekat balai desa" @error('address_detail') class="is-invalid" aria-invalid="true" @enderror>
                @error('address_detail')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>

            <label>
                <span>Jenis masalah <span class="req" aria-hidden="true">*</span></span>
                <select id="category_id" name="category_id" required @error('category_id') class="is-invalid" aria-invalid="true" @enderror>
                    <option value="">Pilih jenis masalah</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected(old('category_id') == $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
                @error('category_id')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>

            <label class="urg-l" for="is_darurat">
                <span class="urg-tx">
                    <b>Laporan Darurat</b>
                    <small>Centang bila masalah membahayakan atau mendesak — jalan tertutup total, banjir, atau bahaya keselamatan. Laporan darurat ditandai merah dan diprioritaskan.</small>
                </span>
                <span class="sw"><input type="checkbox" id="is_darurat" name="is_darurat" value="1" @checked(old('is_darurat'))><i></i></span>
            </label>

            <label>
                <span>Judul laporan <span class="req" aria-hidden="true">*</span></span>
                <input type="text" id="title" name="title" value="{{ old('title') }}" required minlength="10" maxlength="150" placeholder="Contoh: Jalan desa rusak parah" @error('title') class="is-invalid" aria-invalid="true" @enderror>
                <span class="hint">Minimal 10 karakter, maksimal 150 karakter.</span>
                @error('title')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>

            <label>
                <span>Ceritakan masalahnya <span class="req" aria-hidden="true">*</span></span>
                <textarea id="description" name="description" required minlength="20" maxlength="5000" placeholder="Apa yang terjadi, di mana tepatnya, dan sejak kapan?" @error('description') class="is-invalid" aria-invalid="true" @enderror>{{ old('description') }}</textarea>
                <span class="hint">Jelaskan masalahnya dengan jelas. Minimal 20 karakter, maksimal 5000 karakter.</span>
                @error('description')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>

            <label>
                <span>Foto bukti <span class="req" aria-hidden="true">*</span> (wajib)</span>
                <span class="lc-up @error('photo') is-invalid @enderror" id="lcUp">
                    <input type="file" id="photo" name="photo" accept=".jpg,.jpeg,.png,.webp" required @error('photo') class="is-invalid" aria-invalid="true" @enderror>
                    <span class="lc-up-cta">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>
                        <b>Pilih Foto</b>
                    </span>
                    <span class="lc-up-name" id="photoName">Belum ada foto dipilih — ketuk untuk memilih dari galeri atau kamera.</span>
                </span>
                <img class="lc-up-prev" id="photoPrev" alt="Pratinjau foto bukti" decoding="async" hidden>
                <span class="hint">Wajib. Format JPG, PNG, atau WebP, maksimal 5 MB.</span>
                {{-- Foto TIDAK bisa diisi ulang otomatis (hunt putaran 8
                     #16): input file tidak bisa di-repopulasi browser
                     demi keamanan, jadi bila form dikembalikan karena
                     ada kesalahan, foto yang tadi dipilih HILANG dan
                     wajib dipilih ulang — tidak ada penyimpanan
                     sementara (butuh endpoint + jadwal hapus file
                     yang belum terverifikasi, berisiko menumpuk file
                     liar). Pesan ini hanya tampil saat form kembali
                     dengan error. --}}
                @if ($errors->any())
                    <span class="field-error">Foto perlu dipilih ulang — file foto tidak tersimpan saat form dikembalikan karena ada kesalahan di atas. Silakan pilih lagi foto buktinya.</span>
                @endif
                @error('photo')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>

            {{-- CAPTCHA hitung-hitungan (OWASP #4, ZIP #34, kunci 'lapor'):
                 bukti manusia sebelum laporan diproses — partial yang
                 sama dengan form masuk / Riwayat. --}}
            @include('partials.captcha', ['captchaQuestion' => $captchaQuestion, 'captchaKey' => 'lapor'])

            <div class="form-actions">
                <button class="btn y" id="fs" type="submit">Kirim Laporan</button>
                <a class="btn" href="{{ route('home') }}">Batal</a>
            </div>
        </form>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/report-photo.js') }}?v={{ filemtime(public_path('js/report-photo.js')) }}" defer></script>
@endpush
