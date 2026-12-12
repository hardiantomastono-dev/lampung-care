<?php

// PENANDA ZIP #126 — DAFTAR ALAMAT semua halaman. Pola tiap baris:
// alamat -> Controller + fungsi penangan. Tampilan ada di resources/views/,
// logika di app/Http/Controllers/, data di app/Models/. Urutan bagian:
// publik wajib-masuk, tamu (darurat/bantuan/masuk/daftar), warga login
// (riwayat/lapor/lacak), lalu admin. Peta lengkap: PANDUAN-LENGKAP.md.
use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminRealtimeController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\FotoCeritaController;
use App\Http\Controllers\FotoLaporanController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\NomorDaruratController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RiwayatController;
use App\Http\Controllers\StoryController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\TrackController;
use App\Services\SimpleCaptcha;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Seluruh website wajib masuk/daftar dulu — tamu diarahkan ke halaman Masuk (middleware
// 'wajib-masuk'). Terbuka untuk tamu hanya Masuk, Daftar, kode masuk, verifikasi email,
// lupa kata sandi, login admin, Nomor Darurat, dan Bantuan (Hunt 22 M6: panduan umum
// tanpa data pribadi, supaya warga terkunci tetap bisa membaca cara masuk/melapor).
Route::middleware('wajib-masuk')->group(function () {
    Route::get('/', [HomeController::class, 'index'])
        ->middleware('throttle:60,1,beranda')
        ->name('home');

    // Halaman brief: Permasalahan, Tentang. (Peta + Solusi dihapus.)
    Route::get('/permasalahan', [ReportController::class, 'index'])
        ->middleware('throttle:60,1,permasalahan')
        ->name('reports.index');
    // Detail Permasalahan: /permasalahan/{public_id}. Slug publik bukan lagi kode lacak —
    // kode lacak itu rahasia (hanya pelapor yang tahu). Pengenal publiknya public_id (16
    // karakter acak, case-sensitive apa adanya, tanpa normalisasi).
    Route::get('/permasalahan/{public_id}', [ReportController::class, 'show'])
        ->where('public_id', '[A-Za-z0-9]{16}')
        ->middleware('throttle:60,1,permasalahan-detail')
        ->name('reports.show');
    // Dukung Aspirasi: maks 10 dukungan/jam. Endpoint dukung memakai {public_id} (bukan kode
    // lacak) supaya halaman detail publik tidak pernah memuat kode lacak — bahkan di action
    // URL form. public_id case-sensitive apa adanya.
    Route::post('/permasalahan/{public_id}/dukung', [SupportController::class, 'store'])
        ->where('public_id', '[A-Za-z0-9]{16}')
        ->middleware('throttle:10,60,dukung')
        ->name('reports.support');
    // Foto laporan hanya lewat route bergerbang status ini (file di disk privat 'foto'; URL
    // lama /storage/... dicabut). Throttle longgar: satu halaman kartu memuat banyak foto
    // sekaligus.
    Route::get('/foto-laporan/{public_id}', [FotoLaporanController::class, 'show'])
        ->where('public_id', '[A-Za-z0-9]{16}')
        ->middleware('throttle:600,1,foto-laporan')
        ->name('foto-laporan');
    Route::get('/foto-cerita/{story}', [FotoCeritaController::class, 'show'])
        ->middleware('throttle:600,1,foto-cerita')
        ->name('foto-cerita');
    Route::get('/cerita', [StoryController::class, 'index'])
        ->middleware('throttle:60,1,cerita')
        ->name('stories.index');
    Route::get('/cerita/{story}', [StoryController::class, 'show'])
        ->middleware('throttle:60,1,cerita-detail')
        ->name('stories.show');
    Route::get('/tentang', [HomeController::class, 'about'])
        ->middleware('throttle:60,1,tentang')
        ->name('about.index');
});

// Nomor Darurat dibuka untuk tamu — isinya nomor publik (112/110/113/119 dst.), tanpa
// data warga, dan justru dibutuhkan orang yang belum punya akun/tidak bisa masuk. Halaman
// lain tetap terkunci gerbang wajib masuk.
Route::get('/darurat', [HomeController::class, 'darurat'])
    ->middleware('throttle:60,1,darurat')
    ->name('darurat.index');

// Bantuan juga dibuka untuk tamu (Hunt 22 M6, sama seperti Nomor Darurat): isinya panduan
// umum cara daftar/masuk/melapor/melacak — tanpa data pribadi dan tanpa pengumuman
// sensitif — dan justru dibutuhkan warga yang belum bisa masuk.
// Ganti soal captcha (tombol Ganti Soal): soal baru + gambarnya.
Route::post('/captcha/ganti/{kunci}', function (Request $request, string $kunci) {
    abort_unless(in_array($kunci, ['masuk', 'daftar', 'admin-masuk', 'otp', 'lapor', 'riwayat'], true), 404);
    $soal = SimpleCaptcha::buatBaru($request, $kunci);

    return response()->json(['gambar' => SimpleCaptcha::gambar($soal)]);
})->middleware('throttle:30,1,captcha-ganti')->name('captcha.ganti');

Route::get('/bantuan', [HomeController::class, 'bantuan'])
    ->middleware('throttle:60,1,bantuan')
    ->name('bantuan.index');

// ZIP #138: Bantuan khusus buat akun — panduan singkat hanya
// untuk Daftar (langkah daftar, kode verifikasi, captcha).
// Dibuka untuk tamu seperti Bantuan umum.
Route::get('/bantuan/buat-akun', [HomeController::class, 'bantuanBuatAkun'])
    ->middleware('throttle:60,1,bantuan-buat-akun')
    ->name('bantuan.buat-akun');

// Auth publik warga: /masuk, /daftar, /keluar. Login admin (/admin/login) tidak diubah —
// tetap ada di bawah. GET form di-throttle 60/menit: tiap tantangan captcha baru = 1
// bcrypt, jadi banjir GET form = DoS CPU murah tanpa throttle.
Route::get('/masuk', [AuthController::class, 'showLogin'])
    ->middleware('throttle:60,1,masuk-get')
    ->name('auth.login');
Route::post('/masuk', [AuthController::class, 'login'])
    ->middleware('throttle:5,1,masuk')
    ->name('auth.login.post');
Route::get('/daftar', [AuthController::class, 'showRegister'])
    ->middleware('throttle:60,1,daftar-get')
    ->name('auth.register');
Route::post('/daftar', [AuthController::class, 'register'])
    ->middleware('throttle:5,1,daftar')
    ->name('auth.register.post');
Route::post('/keluar', [AuthController::class, 'logout'])->name('auth.logout');

// Langkah kode masuk WARGA — sesudah kata sandi benar, kode 6 digit dikirim ke email
// dan wajib dimasukkan di sini sebelum sesi login penuh diberikan. Admin masuk tanpa
// kode sejak ZIP #106 (login admin ada di bawah).
Route::get('/masuk/kode', [AuthController::class, 'showLoginCode'])
    ->middleware('throttle:60,1,masuk-kode-get')
    ->name('auth.login.code');
Route::post('/masuk/kode', [AuthController::class, 'verifyLoginCode'])
    ->middleware('throttle:10,1,masuk-kode')
    ->name('auth.login.code.submit');
Route::post('/masuk/kode/kirim-ulang', [AuthController::class, 'resendLoginCode'])
    ->middleware('throttle:6,1,masuk-kode-kirim-ulang')
    ->name('auth.login.code.resend');
// Pending kode masuk bisa dibatalkan (tombol batal di halaman kode) — slot pending guard
// itu dibuang, kembali ke Masuk.
Route::post('/masuk/kode/batal', [AuthController::class, 'cancelLoginCode'])
    ->middleware('throttle:10,1,masuk-kode-batal')
    ->name('auth.login.code.cancel');

// Verifikasi email pakai kode 6 digit: login warga diblokir sebelum email terverifikasi,
// jadi halaman kode bisa dibuka tamu. Kirim ulang tamu dibalas pesan generik agar tidak
// membocorkan email terdaftar.
Route::get('/email/verifikasi', [AuthController::class, 'showVerificationCodeForm'])
    ->middleware(['throttle:60,1,verifikasi-notice'])
    ->name('verification.notice');
Route::post('/email/verifikasi', [AuthController::class, 'verifyEmailCode'])
    ->middleware(['throttle:10,1,verifikasi-kode'])
    ->name('verification.code.submit');
Route::post('/email/verification-notification', [AuthController::class, 'resendVerification'])->middleware(['auth', 'throttle:6,1,verifikasi-kirim-ulang'])->name('verification.send');
Route::post('/email/kirim-ulang-verifikasi', [AuthController::class, 'resendVerificationGuest'])->middleware(['throttle:6,1,verifikasi-kirim-ulang-tamu'])->name('verification.send.guest');

// Lupa kata sandi — alur dua langkah dengan OTP: langkah 1 minta kode (email + WA),
// langkah 2 verifikasi OTP + kata sandi baru. Di-throttle seperti login/daftar.
Route::get('/lupa-kata-sandi', [AuthController::class, 'showForgotPassword'])
    ->middleware('throttle:60,1,lupa-sandi-get')
    ->name('password.request');
Route::post('/lupa-kata-sandi/minta-kode', [AuthController::class, 'requestOtp'])
    ->middleware('throttle:5,1,lupa-sandi-otp')
    ->name('password.otp.request');
Route::post('/lupa-kata-sandi', [AuthController::class, 'resetPassword'])
    ->middleware('throttle:10,1,lupa-sandi')
    ->name('password.reset.post');

Route::middleware('wajib-masuk')->group(function () {
    // Riwayat Saya: verifikasi kode + WA lewat POST; WA tidak pernah di URL. /lacak tetap
    // publik tanpa WA (dikunci tes).
    Route::get('/riwayat', [RiwayatController::class, 'index'])
        // Prefix 'riwayat-get': kunci throttle Laravel = domain|IP tanpa method/route, jadi
        // GET tanpa prefix berbagi ember dengan POST verify dan 6×(GET+POST) mengunci
        // verifikasi sebelum lockout aplikasi bekerja (integrasi hunt 10).
        ->middleware('throttle:60,1,riwayat-get')
        ->name('riwayat.index');
    Route::post('/riwayat', [RiwayatController::class, 'verify'])
        ->middleware('throttle:10,1,riwayat-verify')
        ->name('riwayat.verify');
    Route::get('/riwayat/{kode}', [RiwayatController::class, 'show'])
        // Constraint longgar huruf besar/kecil — controller menormalisasi ke huruf besar
        // (strtoupper) supaya kode huruf kecil ('/riwayat/lc-…') tetap sampai ke controller,
        // bukan 404.
        ->where('kode', '[Ll][Cc]-[A-Za-z0-9]{8}')
        ->middleware('throttle:60,1,riwayat-show')
        ->name('riwayat.show');

    // Kompatibilitas URL lama (redirect permanen 301).
    Route::redirect('/laporan', '/permasalahan', 301);
    // Kompatibilitas URL lama (redirect permanen 301). Tidak ada view yang memanggil
    // route('how-it-works') lagi. Halaman Cara Kerja sudah diganti /tentang.
    Route::redirect('/cara-kerja', '/tentang', 301)->name('how-it-works');

    Route::get('/lapor', [ReportController::class, 'create'])
        ->middleware('throttle:60,1,lapor-get')
        ->name('reports.create');
    Route::post('/lapor', [ReportController::class, 'store'])
        ->middleware('throttle:10,60,lapor')
        ->name('reports.store');
    // Halaman sukses terpisah sesudah laporan terkirim.
    Route::get('/lapor/berhasil', [ReportController::class, 'berhasil'])
        ->middleware('throttle:60,1,lapor-berhasil')
        ->name('reports.success');

    Route::get('/lacak', [TrackController::class, 'index'])
        ->middleware('throttle:60,1,lacak-index')
        ->name('track.index');
    // Fallback tanpa JavaScript memakai POST, bukan GET ?kode=... — kode lacak rahasia tidak
    // boleh masuk query string (access log, riwayat browser).
    Route::post('/lacak', [TrackController::class, 'submit'])
        ->middleware('throttle:60,1,lacak-post')
        ->name('track.submit');
    Route::get('/lacak/{kode}', [TrackController::class, 'show'])
        // Batas 60/menit (kunci throttle Laravel = user-id bila sudah login, IP bila tamu —
        // bukan selalu "per IP"): kode lacak punya entropi besar (36^8), tapi tanpa throttle
        // penyerang bisa menebak kode tanpa henti.
        ->middleware('throttle:60,1,lacak-detail')
        ->name('track.show');

    Route::get('/api/desa/{district}', [ReportController::class, 'villages'])
        ->middleware('throttle:60,1,api-desa')
        ->name('api.villages');
    // Marker publik untuk peta Leaflet (tanpa auth, hanya data publik).
    Route::get('/api/peta/markers', [MapController::class, 'markers'])
        ->middleware('throttle:120,1,api-peta')
        ->name('api.map.markers');

});

Route::get('/admin/login', [AdminAuthController::class, 'showLoginForm'])
    ->middleware('throttle:60,1,admin-login-get')
    ->name('admin.login');
Route::post('/admin/login', [AdminAuthController::class, 'login'])
    ->middleware('throttle:5,1,admin-login')
    ->name('admin.login.post');
// Logout admin wajib auth:admin — tanpa ini warga login biasa bisa meng-invalidate sesi
// bersama (sesi admin + web).
Route::post('/admin/logout', [AdminAuthController::class, 'logout'])
    ->middleware('auth:admin')
    ->name('admin.logout');

Route::get('/admin', [AdminController::class, 'dashboard'])
    ->middleware(['auth:admin', 'admin', 'throttle:60,1,admin-dashboard'])
    ->name('admin.dashboard');

// Dasbor admin diperluas: verifikasi + kelola laporan (status/urgensi/narasi/foto) +
// kelola cerita. Semua wajib login dan role admin.
Route::middleware(['auth:admin', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/laporan', [AdminController::class, 'reportsIndex'])->middleware('throttle:60,1,admin-laporan')->name('reports.index');
    // Endpoint polling notifikasi laporan baru (GET /admin/notifikasi-baru, JSON ringan —
    // lihat AdminController::notifikasiBaru).
    Route::get('/notifikasi-baru', [AdminController::class, 'notifikasiBaru'])->middleware('throttle:60,1,admin-notifikasi-baru')->name('notifikasi-baru');
    // ZIP #124: tiket langganan real-time Node.js (SSE) — sesi admin +
    // peran antrean divalidasi dulu di sini; publik/peran lain 403.
    // Browser lalu menyambung langsung ke Node dengan tiket 5 menit.
    Route::get('/realtime/tiket', [AdminRealtimeController::class, 'tiket'])->middleware(['peran:laporan.antrean', 'throttle:60,1,admin-realtime-tiket'])->name('realtime.tiket');
    Route::get('/laporan/hari-ini', [AdminController::class, 'todayReports'])->middleware('throttle:60,1,admin-laporan-hari-ini')->name('reports.today');
    // Ekspor CSV untuk dinas — harus di atas /laporan/{report} (sama seperti
    // /laporan/hari-ini) supaya "ekspor" tidak ditangkap sebagai {report}. Ekspor csv
    // post + konfirmasi kata sandi (bukan GET — kata sandi tidak boleh masuk URL/log).
    Route::post('/laporan/ekspor', [AdminController::class, 'exportReports'])->middleware(['peran:laporan.ekspor', 'throttle:60,1,admin-laporan-ekspor'])->name('reports.export');
    // Surat pengantar ke dinas — halaman HTML ramah-cetak (GET
    // /admin/laporan/{report}/surat-pengantar). Surat resmi hanya Admin/Admin Utama
    // (laporan.surat).
    Route::get('/laporan/{report}/surat-pengantar', [AdminController::class, 'suratPengantar'])->middleware(['peran:laporan.surat', 'throttle:60,1,admin-laporan-surat'])->name('reports.surat-pengantar');
    // Hunt 23 S3/A-r06: audit cetak hanya via POST tombol Cetak (CSRF).
    Route::post('/laporan/{report}/surat-pengantar/cetak', [AdminController::class, 'cetakSuratPengantar'])->middleware(['peran:laporan.surat', 'throttle:60,1,admin-laporan-surat-cetak'])->name('reports.surat-pengantar.cetak');
    Route::get('/laporan/{report}', [AdminController::class, 'showReport'])->middleware('throttle:60,1,admin-laporan-detail')->name('reports.show');
    Route::post('/laporan/{report}/kembalikan', [AdminController::class, 'returnReport'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-kembalikan'])->name('reports.return');
    Route::get('/aspirasi', [AdminController::class, 'aspirationsIndex'])->middleware(['peran:pemantauan.lihat', 'throttle:60,1,admin-aspirasi'])->name('aspirations.index');
    Route::get('/peta', [AdminController::class, 'mapIndex'])->middleware(['peran:pemantauan.lihat', 'throttle:60,1,admin-peta'])->name('map.index');
    Route::get('/pengaturan', [AdminController::class, 'settings'])->middleware('throttle:60,1,admin-pengaturan')->name('settings');
    Route::post('/pengaturan/nama', [AdminController::class, 'updateName'])->middleware('throttle:60,1,admin-nama')->name('settings.name');
    // Foto profil admin sendiri — unggah/ganti (POST) + sajikan milik sendiri (GET, tanpa
    // parameter id). Profil sendiri = semua peran, sama seperti ubah nama.
    Route::post('/pengaturan/foto-profil', [AdminController::class, 'updateProfilePhoto'])->middleware('throttle:20,1,admin-foto-profil')->name('settings.photo');
    Route::get('/pengaturan/foto-profil', [AdminController::class, 'showProfilePhoto'])->middleware('throttle:120,1,admin-foto-profil-lihat')->name('settings.photo.show');
    // Hapus foto profil sendiri (kembali placeholder).
    Route::delete('/pengaturan/foto-profil', [AdminController::class, 'destroyProfilePhoto'])->middleware('throttle:20,1,admin-foto-profil-hapus')->name('settings.photo.destroy');
    Route::post('/pengaturan/kata-sandi', [AdminController::class, 'updatePassword'])->middleware('throttle:60,1,admin-kata-sandi')->name('settings.password');
    Route::post('/pengaturan/email', [AdminController::class, 'updateEmail'])->middleware('throttle:60,1,admin-email')->name('settings.email');
    // Konfirmasi ganti email admin — tautan bertanda tangan (60 menit) yang dikirim ke
    // alamat baru; email baru hanya diterapkan sesudah tautan ini diklik. Middleware
    // 'signed' memverifikasi signature + kedaluwarsa (403 bila tidak sah).
    Route::get('/pengaturan/email/konfirmasi', [AdminController::class, 'konfirmasiEmailBaru'])->middleware(['signed', 'throttle:60,1,admin-email-konfirmasi'])->name('settings.email.confirm');
    Route::post('/pengaturan/warna-aksen', [AdminController::class, 'updateAccentColor'])->middleware(['peran:pengaturan.situs', 'throttle:60,1,admin-warna-aksen'])->name('settings.accent');
    Route::post('/pengaturan/glass-frost', [AdminController::class, 'updateGlassFrost'])->middleware(['peran:pengaturan.situs', 'throttle:60,1,admin-glass-frost'])->name('settings.glass-frost');
    // ZIP #123: ambang peringatan pola dashboard (pengaturan situs).
    Route::post('/pengaturan/peringatan-pola', [AdminController::class, 'updatePeringatanPola'])->middleware(['peran:pengaturan.situs', 'throttle:60,1,admin-peringatan-pola'])->name('settings.peringatan-pola');

    // Riwayat audit admin: AdminController::auditLog. Nama route 'audit-log' saja — grup
    // sudah berawalan nama 'admin.', jadi nama lengkapnya 'admin.audit-log' (seperti view
    // memanggilnya).
    Route::get('/audit-log', [AdminController::class, 'auditLog'])->middleware(['peran:audit.lihat', 'throttle:60,1,admin-audit-log'])->name('audit-log');
    // ZIP #131: bersihkan riwayat audit — HANYA Admin Utama (dicek
    // lagi di controller, peran lain 403).
    Route::post('/audit-log/bersihkan', [AdminController::class, 'bersihkanAuditLog'])->middleware(['peran:audit.lihat', 'throttle:10,1,admin-audit-bersihkan'])->name('audit-log.bersihkan');

    Route::get('/laporan/{report}/ubah', [AdminController::class, 'editReport'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-ubah-form'])->name('reports.edit');
    Route::put('/laporan/{report}', [AdminController::class, 'updateReport'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-ubah'])->name('reports.update');
    Route::post('/laporan/{report}/setujui', [AdminController::class, 'approveReport'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-setujui'])->name('reports.approve');
    // ZIP #122: keputusan admin atas tanda laporan mirip
    // (abaikan = bukan duplikat; gabungkan = tercatat laporan yang
    // sama, tanpa menghapus/mengubah status laporan mana pun).
    Route::post('/laporan/{report}/laporan-mirip/{mark}/keputusan', [AdminController::class, 'duplicateDecision'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-mirip-keputusan'])->name('reports.duplicate-decision');
    Route::post('/laporan/{report}/analisis-ulang', [AdminController::class, 'reanalyzeReport'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-analisis-ulang'])->name('reports.reanalyze');
    Route::post('/laporan/{report}/selesai', [AdminController::class, 'completeReport'])->middleware(['peran:laporan.selesai', 'throttle:60,1,admin-laporan-selesai'])->name('reports.complete');
    Route::post('/laporan/{report}/sembunyikan', [AdminController::class, 'hideReport'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-sembunyikan'])->name('reports.hide');
    // Jalan kembali laporan tersembunyi (tampilkan lagi).
    Route::post('/laporan/{report}/tampilkan', [AdminController::class, 'unhideReport'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-tampilkan'])->name('reports.unhide');
    Route::post('/laporan/{report}/tolak', [AdminController::class, 'rejectReport'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-tolak'])->name('reports.reject');
    Route::post('/laporan/{report}/foto', [AdminController::class, 'updatePhoto'])->middleware(['peran:laporan.kelola', 'throttle:60,1,admin-laporan-foto'])->name('reports.photo');
    // Hapus laporan permanen — beda dengan X "Sembunyikan" (hanya dari daftar admin,
    // laporan tetap publik).
    Route::delete('/laporan/{report}', [AdminController::class, 'destroyReport'])->middleware(['peran:laporan.hapus', 'throttle:10,1,admin-laporan-hapus'])->name('reports.destroy');

    Route::get('/cerita', [AdminController::class, 'storiesIndex'])->middleware(['peran:cerita.lihat', 'throttle:60,1,admin-cerita'])->name('stories.index');
    Route::get('/cerita/buat', [AdminController::class, 'createStory'])->middleware(['peran:cerita.kelola', 'throttle:60,1,admin-cerita-buat'])->name('stories.create');
    Route::post('/cerita', [AdminController::class, 'storeStory'])->middleware(['peran:cerita.kelola', 'throttle:60,1,admin-cerita-simpan'])->name('stories.store');
    Route::get('/cerita/{story}/ubah', [AdminController::class, 'editStory'])->middleware(['peran:cerita.kelola', 'throttle:60,1,admin-cerita-ubah-form'])->name('stories.edit');
    Route::put('/cerita/{story}', [AdminController::class, 'updateStory'])->middleware(['peran:cerita.kelola', 'throttle:60,1,admin-cerita-ubah'])->name('stories.update');
    Route::delete('/cerita/{story}', [AdminController::class, 'destroyStory'])->middleware(['peran:cerita.hapus', 'throttle:10,1,admin-cerita-hapus'])->name('stories.destroy');
    Route::post('/cerita/{story}/terbit', [AdminController::class, 'publishStory'])->middleware(['peran:cerita.terbit', 'throttle:60,1,admin-cerita-terbit'])->name('stories.publish');
    Route::post('/cerita/{story}/tarik', [AdminController::class, 'unpublishStory'])->middleware(['peran:cerita.terbit', 'throttle:60,1,admin-cerita-tarik'])->name('stories.unpublish');

    // Pengumuman di beranda: pola yang sama seperti cerita di atas.
    Route::get('/pengumuman', [AdminController::class, 'pengumumanIndex'])->middleware(['peran:pengumuman.lihat', 'throttle:60,1,admin-pengumuman'])->name('pengumuman.index');
    Route::get('/pengumuman/buat', [AdminController::class, 'createPengumuman'])->middleware(['peran:pengumuman.kelola', 'throttle:60,1,admin-pengumuman-buat'])->name('pengumuman.create');
    Route::post('/pengumuman', [AdminController::class, 'storePengumuman'])->middleware(['peran:pengumuman.kelola', 'throttle:60,1,admin-pengumuman-simpan'])->name('pengumuman.store');
    Route::get('/pengumuman/{pengumuman}/ubah', [AdminController::class, 'editPengumuman'])->middleware(['peran:pengumuman.kelola', 'throttle:60,1,admin-pengumuman-ubah-form'])->name('pengumuman.edit');
    Route::put('/pengumuman/{pengumuman}', [AdminController::class, 'updatePengumuman'])->middleware(['peran:pengumuman.kelola', 'throttle:60,1,admin-pengumuman-ubah'])->name('pengumuman.update');
    Route::delete('/pengumuman/{pengumuman}', [AdminController::class, 'destroyPengumuman'])->middleware(['peran:pengumuman.kelola', 'throttle:10,1,admin-pengumuman-hapus'])->name('pengumuman.destroy');
    Route::post('/pengumuman/{pengumuman}/aktifkan', [AdminController::class, 'activatePengumuman'])->middleware(['peran:pengumuman.kelola', 'throttle:60,1,admin-pengumuman-aktifkan'])->name('pengumuman.activate');
    Route::post('/pengumuman/{pengumuman}/nonaktifkan', [AdminController::class, 'deactivatePengumuman'])->middleware(['peran:pengumuman.kelola', 'throttle:60,1,admin-pengumuman-nonaktifkan'])->name('pengumuman.deactivate');

    // Nomor darurat tambahan dari dashboard (ZIP #129): tampil di
    // halaman Nomor Darurat publik sesudah nomor bawaan.
    Route::get('/nomor-darurat', [NomorDaruratController::class, 'index'])->middleware(['peran:darurat.lihat', 'throttle:60,1,admin-nomor-darurat'])->name('nomor-darurat.index');
    Route::get('/nomor-darurat/buat', [NomorDaruratController::class, 'create'])->middleware(['peran:darurat.kelola', 'throttle:60,1,admin-nomor-darurat-buat'])->name('nomor-darurat.create');
    Route::post('/nomor-darurat', [NomorDaruratController::class, 'store'])->middleware(['peran:darurat.kelola', 'throttle:60,1,admin-nomor-darurat-simpan'])->name('nomor-darurat.store');
    Route::get('/nomor-darurat/{nomorDarurat}/ubah', [NomorDaruratController::class, 'edit'])->middleware(['peran:darurat.kelola', 'throttle:60,1,admin-nomor-darurat-ubah-form'])->name('nomor-darurat.edit');
    Route::put('/nomor-darurat/{nomorDarurat}', [NomorDaruratController::class, 'update'])->middleware(['peran:darurat.kelola', 'throttle:60,1,admin-nomor-darurat-ubah'])->name('nomor-darurat.update');
    Route::delete('/nomor-darurat/{nomorDarurat}', [NomorDaruratController::class, 'destroy'])->middleware(['peran:darurat.kelola', 'throttle:10,1,admin-nomor-darurat-hapus'])->name('nomor-darurat.destroy');

    // Kelola Admin: khusus Admin Utama — middleware 'super-admin' + pemeriksaan ulang di
    // AdminController. Penegakan per peran di route-route atas lewat middleware
    // 'peran:<kemampuan>' (403 di luar peran, peta User::KEMAMPUAN_PERAN).
    Route::middleware('super-admin')->group(function () {
        Route::get('/kelola-admin', [AdminController::class, 'adminsIndex'])->middleware('throttle:60,1,admin-kelola-admin')->name('admins.index');
        // ZIP #134: Panduan Peran — halaman khusus penjelasan peran staf,
        // dipindah dari Kelola Admin supaya tidak menumpuk panjang di atas
        // tabel (laporan user 11 Des 07:36). Grup super-admin yang sama.
        Route::get('/kelola-admin/panduan-peran', [AdminController::class, 'panduanPeran'])->middleware('throttle:60,1,admin-kelola-admin-panduan')->name('admins.panduan-peran');
        // Foto staf lain hanya di Kelola Admin (grup super-admin); controller cek ulang
        // lapis kedua.
        Route::get('/kelola-admin/{user}/foto-profil', [AdminController::class, 'showStaffPhoto'])->middleware('throttle:120,1,admin-kelola-admin-foto')->name('admins.photo.show');
        Route::post('/kelola-admin', [AdminController::class, 'storeAdmin'])->middleware('throttle:10,1,admin-kelola-admin-buat')->name('admins.store');
        Route::delete('/kelola-admin/{user}', [AdminController::class, 'destroyAdmin'])->middleware('throttle:10,1,admin-kelola-admin-hapus')->name('admins.destroy');
        // Ubah peran staf yang sudah ada (wajib konfirmasi kata sandi Admin Utama,
        // seperti buat/hapus admin).
        Route::put('/kelola-admin/{user}/peran', [AdminController::class, 'updateAdminPeran'])->middleware('throttle:10,1,admin-kelola-admin-peran')->name('admins.peran');
        // Admin Utama bisa mengoreksi email staf yang salah ketik (wajib konfirmasi kata
        // sandi + audit, standar yang sama seperti ubah peran).
        Route::put('/kelola-admin/{user}/email', [AdminController::class, 'updateAdminEmail'])->middleware('throttle:10,1,admin-kelola-admin-email')->name('admins.email');
    });
});
