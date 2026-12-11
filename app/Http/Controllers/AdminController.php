<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\NormalizesBlankInput;
use App\Jobs\AnalyzeReportJob;
use App\Mail\AdminEmailChangeConfirmation;
use App\Mail\AdminEmailChangeRequested;
use App\Models\AdminAuditLog;
use App\Models\Category;
use App\Models\District;
use App\Models\EmailVerificationCode;
use App\Models\Institution;
use App\Models\LoginVerificationCode;
use App\Models\PasswordResetOtp;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\ReportDuplicateMark;
use App\Models\ReportStatusHistory;
use App\Models\Setting;
use App\Models\Story;
use App\Models\User;
use App\Models\Village;
use App\Services\AiAgent\AiAgentService;
use App\Services\PeringatanPola;
use App\Services\PhotoStorage;
use App\Support\GerbangMasuk;
use App\Support\ImmediateTransaction;
use App\Support\MailerAman;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Semua aksi admin wajib login + CSRF: verifikasi/kelola laporan, ganti foto (encode
 * ulang, EXIF hilang), statistik, cerita. Status hanya berubah lewat aksi admin. */
class AdminController extends Controller
{
    use NormalizesBlankInput;

    /** Hunt 30 C-r07: batas daftar dashboard satu definisi (query + teks Blade). */
    public const BATAS_DAFTAR_DASHBOARD = 10;

    // Service disuntikkan lewat constructor (dependency injection), bukan dipanggil
    // statis — mudah diganti / di-mock.
    public function __construct(
        private PhotoStorage $photoStorage,
    ) {}

    // Dasbor utama (desain sidebar acuan): 5 angka kunci hero + peta mini dengan pin
    // laporan sungguhan, dan daftar laporan terbaru dengan pencarian + filter.
    /** Apakah staf yang login Petugas Lapangan? Perannya hanya melihat laporan yang sudah
     * diteruskan (+ yang sudah selesai ditindaklanjuti) dan menandainya selesai. */
    private function petugasLapangan(): bool
    {
        $staf = auth('admin')->user();

        return $staf !== null
            && ! $staf->isSuperAdmin()
            && $staf->peranEfektif() === User::PERAN_PETUGAS;
    }

    /** Angka badge antrean menu Laporan untuk staf yang login. Definisi hitungnya satu
     * sumber di Report::hitungBadgeAntrean() (baru_masuk + diperiksa_ai + menunggu_admin,
     * non-demo, tidak tersembunyi). */
    private function badgeAntrean(): int
    {
        $staf = auth('admin')->user();

        if ($staf === null || ! $staf->boleh('laporan.antrean')) {
            return 0;
        }

        return Report::hitungBadgeAntrean();
    }

    /** Batasi query laporan ke cakupan Petugas Lapangan. */
    private function batasiCakupanPetugas($query)
    {
        if ($this->petugasLapangan()) {
            $query->whereIn('status', [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI]);
        }

        return $query;
    }

    public function dashboard(Request $request)
    {
        $filters = $this->parseFilterAdmin($request);

        $query = Report::query()
            ->with(['category', 'district', 'village', 'user:id,is_demo'])
            ->withCount('supports')
            ->where('is_hidden', false);
        // Petugas Lapangan hanya melihat laporan diteruskan/selesai, termasuk di dasbor +
        // peta dasbor.
        $this->batasiCakupanPetugas($query);
        $this->urutMendesakDulu($query);
        $this->terapkanFilterAdmin($query, $filters);

        // Daftar dasbor: 10 laporan (mendesak dulu, halaman penuh ada di /admin/laporan).
        $reports = (clone $query)->limit(self::BATAS_DAFTAR_DASHBOARD)->get();

        // Marker peta dibatasi 500 marker berjangkar (Hunt 23 B-r7) —
        // penanda terpotong dari marker berjangkar ke-501, satu definisi
        // dengan API (MapController) dan beranda.
        $laporanPeta = Report::query()
            ->with(['category', 'district', 'village', 'user:id,is_demo'])
            ->withCount('supports')
            ->where('is_hidden', false);
        $this->batasiCakupanPetugas($laporanPeta);
        [$markers, $petaTerbatas] = $this->ambilMarkerAdminTerbatas($laporanPeta);

        // Angka hero hitungan asli. Definisi disamakan badge/peta/cakupan peran di
        // statistikNyata(). total_titik pil hero menghitung marker non-demo saja (sama
        // definisi dengan angka hero lain).
        $stats = $this->statistikNyata(
            count(array_filter($markers, fn ($m) => empty($m['is_demo']))),
            count(array_filter($markers, fn ($m) => ! empty($m['is_demo']))),
        );

        return view('admin.dashboard', [
            'reports' => $reports,
            'markers' => $markers,
            // True bila ada marker berjangkar ke-501 yang terpotong —
            // view menampilkan catatan "menampilkan 500 terbaru".
            'petaTerbatas' => $petaTerbatas,
            'batasDaftarDashboard' => self::BATAS_DAFTAR_DASHBOARD,
            'filters' => $filters,
            'categories' => Category::orderBy('sort_order')->orderBy('name')->get(),
            'districts' => District::orderBy('name')->get(),
            'statusLabels' => Report::statusLabels(),
            'stats' => $stats,
            // ZIP #131: sama dengan website — mode demo berlabel DATA DEMO.
            'statsIsDemo' => $stats['is_demo'] ?? false,
            // Filter aktif (q/status/category_id/district_id) sebagai query string,
            // supaya tautan "Lihat Semua Laporan" di view bisa meneruskannya ke
            // /admin/laporan.
            'filterQuery' => http_build_query(array_filter($filters, fn ($v) => $v !== null && $v !== '')),
            // Laporan demo tidak ikut badge antrean — seeder menaruh 2 demo baru_masuk,
            // dan badge yang menggelembung +2 membunyikan toast/suara untuk laporan demo.
            'badgeBaru' => $this->badgeAntrean(),
            // Laporan "Lainnya" yang sudah menunggu_admin tapi belum punya dinas tujuan
            // (kategorinya tidak punya instansi otomatis).
            'badgeLainnya' => $this->hitungLainnyaMenungguInstansi(),
            // SLA: laporan menumpuk — jumlah nyata (bukan demo) + 5 laporan menumpuk
            // tertua untuk daftar prioritas di dasbor.
            'badgeMenumpuk' => $this->petugasLapangan() ? 0 : Report::menumpuk()->count(),
            'laporanMenumpuk' => $this->petugasLapangan() ? collect() : Report::menumpuk()
                ->with(['category', 'district', 'village', 'user:id,is_demo'])
                ->withCount('supports')
                ->oldest()
                ->orderBy('id')
                ->limit(5)
                ->get(),
            // Grafik tren laporan — 12 minggu kalender terakhir (Senin–Minggu, minggu
            // berjalan ikut dihitung), angka nyata dari database (bukan data demo seperti
            // hero).
            'tren' => $this->hitungTrenLaporan(),
            // ZIP #123: peringatan pola (kategori+wilayah berulang
            // dalam rentang pendek) — hanya peran kelola laporan;
            // Pengamat/Petugas tidak menerima datanya sama sekali.
            // Murni peringatan, tidak mengubah status apa pun.
            'peringatanPola' => (auth('admin')->user()?->boleh('laporan.kelola') ?? false)
                ? PeringatanPola::deteksi()
                : null,
        ]);
    }

    /** Grafik tren laporan di dasbor admin. Yang hilang dari grafik hanyalah laporan yang
     * disembunyikan admin (tombol X).
     *
     * @return array{mingguan: array<int, array{mulai: Carbon, label: string, jumlah: int}>, perKategori: array<int, array{nama: string, jumlah: int}>, total: int, mulai: Carbon, akhir: Carbon} */
    private function hitungTrenLaporan(): array
    {
        $awalMingguBerjalan = now()->startOfWeek(Carbon::MONDAY);
        $mulai = $awalMingguBerjalan->copy()->subWeeks(11)->startOfDay();
        $akhir = $awalMingguBerjalan->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();

        $mingguan = [];
        for ($i = 0; $i < 12; $i++) {
            $awalMinggu = $mulai->copy()->addWeeks($i);
            $mingguan[] = [
                'mulai' => $awalMinggu->copy(),
                'label' => $awalMinggu->translatedFormat('j M'),
                'jumlah' => 0,
            ];
        }

        // Hunt 25 B-r6: tren dihitung agregat di query (per tanggal +
        // per kategori), bukan memuat semua baris 12 minggu ke PHP.
        $dasarTren = function () use ($mulai, $akhir) {
            $q = Report::query()
                ->where('reports.is_hidden', false)
                // Laporan demo tidak ikut tren — grafik mengklaim "angka nyata", dan seeder
                // menaruh 8 demo di dalam jendela 12 minggu ini.
                ->bukanDemoEfektif()
                ->where('reports.created_at', '>=', $mulai)
                ->where('reports.created_at', '<=', $akhir);
            // Tren Petugas hanya cakupannya (diteruskan/selesai).
            $this->batasiCakupanPetugas($q);

            return $q;
        };

        $total = 0;
        foreach ($dasarTren()->selectRaw('DATE(reports.created_at) as tgl, COUNT(*) as jumlah')->groupBy('tgl')->get() as $baris) {
            $indeks = (int) $mulai->diffInWeeks(
                Carbon::parse($baris->tgl)->startOfWeek(Carbon::MONDAY)
            );
            if (isset($mingguan[$indeks])) {
                $mingguan[$indeks]['jumlah'] += (int) $baris->jumlah;
                $total += (int) $baris->jumlah;
            }
        }

        $perKategori = [];
        $agregatKategori = $dasarTren()
            ->leftJoin('categories', 'categories.id', '=', 'reports.category_id')
            ->selectRaw("COALESCE(categories.name, 'Tanpa kategori') as nama, COUNT(*) as jumlah")
            ->groupBy('categories.name')
            ->get();
        foreach ($agregatKategori as $baris) {
            $perKategori[$baris->nama] = (int) $baris->jumlah;
        }

        $rincian = [];
        foreach ($perKategori as $nama => $jumlah) {
            $rincian[] = ['nama' => $nama, 'jumlah' => $jumlah];
        }
        // Urut dari terbanyak; seri dipecah abjad nama supaya urutan deterministik
        // antar-refresh.
        usort($rincian, fn ($a, $b) => $b['jumlah'] <=> $a['jumlah'] ?: $a['nama'] <=> $b['nama']);

        return [
            'mingguan' => $mingguan,
            'perKategori' => $rincian,
            'total' => $total,
            'mulai' => $mulai,
            'akhir' => $akhir,
        ];
    }

    /** Polling ringan notifikasi laporan baru untuk dasbor admin — dipanggil JS tiap 30
     * detik (tanpa websocket /layanan berbayar). Tidak menyertakan data pelapor (nama/WA)
     * — hanya public_id + judul + created_at. */
    public function notifikasiBaru()
    {
        $staf = auth('admin')->user();
        if ($staf === null || ! $staf->boleh('laporan.antrean')) {
            return response()->json(['antrean' => 0, 'terbaru' => [], 'antrean_ids' => [], 'antrean_ids_terpotong' => false, 'admin_id' => $staf?->id, 'boleh_antrean' => false]);
        }

        // Laporan demo tidak ikut hitungan/toast antrean — sama seperti badge dasbor.
        $terbaru = Report::query()
            ->whereIn('status', Report::STATUS_MENUNGGU)
            ->bukanDemoEfektif()
            // Tersembunyi tidak membunyikan toast/badge.
            ->where('is_hidden', false)
            ->latest()
            ->orderBy('id', 'desc')
            ->limit(3)
            ->get(['public_id', 'title', 'created_at']);

        // Daftar id seluruh antrean (public_id saja, tanpa data pelapor) supaya JS bisa
        // membedakan laporan yang benar-benar baru masuk antrean dari laporan lama ke-4
        // yang naik ke 3 teratas sesudah yang teratas diproses
        // Hunt 25 B-r6: batas himpunan polling — 1.000 id terbaru,
        // selaras SEEN_MAKS di public/js/admin.js.
        // Hunt 26 B-r2: ambil 1.001 id — id ke-1.001 adalah bukti
        // antrean terpotong; JS menekan deteksi pendatang selama
        // terpotong (laporan lama yang masuk jendela 1.000 saat
        // antrean menyusut bukan pendatang baru).
        $antreanIds = Report::query()
            ->whereIn('status', Report::STATUS_MENUNGGU)
            ->bukanDemoEfektif()
            ->where('is_hidden', false)
            ->orderByDesc('id')
            ->limit(1001)
            ->pluck('public_id')
            ->all();
        $antreanIdsTerpotong = count($antreanIds) > 1000;
        $antreanIds = array_slice($antreanIds, 0, 1000);

        return response()->json([
            'antrean' => $this->badgeAntrean(),
            'terbaru' => $terbaru->map(fn (Report $report) => [
                'public_id' => $report->public_id,
                'judul' => $report->title,
                'dibuat' => $report->created_at->toIso8601String(),
            ])->all(),
            'antrean_ids' => $antreanIds,
            'antrean_ids_terpotong' => $antreanIdsTerpotong,
            'admin_id' => $staf->id,
            'boleh_antrean' => true,
        ]);
    }

    /** Jumlah laporan kategori tanpa instansi otomatis (mis. "Lainnya") yang sudah
     * berstatus menunggu_admin dan belum punya institution_id. */
    private function hitungLainnyaMenungguInstansi(): int
    {
        // Kartu "Lainnya menunggu instansi" hanya untuk pemeriksa yang bisa memilih dinas
        // (Admin/Moderator/Admin Utama) — Petugas/Pengamat menerima 0 (kartu tidak
        // dirender; gerbang yang sama juga di view dasbor).
        if (! (auth('admin')->user()?->boleh('laporan.kelola') ?? false)) {
            return 0;
        }

        return Report::query()
            ->where('status', Report::STATUS_ADMIN)
            // Saringan sama dengan badge antrean (tersembunyi + demo tidak dihitung)
            // supaya angka cocok dengan daftar.
            ->where('is_hidden', false)
            ->bukanDemoEfektif()
            ->whereNull('institution_id')
            ->whereHas('category', fn ($q) => $q->whereDoesntHave('institution'))
            // Laporan yang saran AI-nya punya instansi tidak menunggu pilihan manual —
            // server (approveReport) meneruskannya otomatis lewat saran AI itu, jadi
            // jangan dihitung sebagai "menunggu instansi".
            ->whereDoesntHave('aiCategory', fn ($q) => $q->whereHas('institution'))
            ->count();
    }

    /** Angka hero dasbor dihitung dari database, bukan angka karangan. */
    private function statistikNyata(?int $jumlahMarker = null, int $jumlahMarkerDemo = 0): array
    {
        // Marker demo dihitung terpisah di total_titik_demo supaya pil hero tidak
        // mencampur dua definisi dalam satu baris. Petugas Lapangan hanya agregat
        // cakupannya (diteruskan/selesai); kartu tak relevan disembunyikan di view.
        // ZIP #131 (permintaan user 10 Des 20:55): angka kartu dashboard
        // disamakan dengan website — selama data demo ada, yang dihitung
        // data demo berlabel DATA DEMO, bukan 0 semua.
        $modeDemo = HomeController::modeDemo();
        $petugas = $this->petugasLapangan();
        $dasar = fn () => $modeDemo
            ? Report::query()->demoEfektif()->where('is_hidden', false)
            : Report::query()->bukanDemoEfektif()->where('is_hidden', false);
        $cakupan = function ($query) use ($petugas) {
            if ($petugas) {
                $query->whereIn('status', [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI]);
            }

            return $query;
        };

        if ($jumlahMarker === null) {
            $laporanPeta = Report::query()
                ->with(['district', 'village', 'user:id,is_demo'])
                ->where('is_hidden', false);
            $this->batasiCakupanPetugas($laporanPeta);
            // Definisi marker yang sama dengan dasbor/peta (B-r7): maks.
            // 500 marker berjangkar terbaru.
            [$semuaMarker] = $this->ambilMarkerAdminTerbatas($laporanPeta);
            $jumlahMarker = count(array_filter($semuaMarker, fn ($m) => empty($m['is_demo'])));
            $jumlahMarkerDemo = count(array_filter($semuaMarker, fn ($m) => ! empty($m['is_demo'])));
        }

        return [
            'is_demo' => $modeDemo,
            'total_titik' => $modeDemo ? $jumlahMarkerDemo : $jumlahMarker,
            'total_titik_demo' => $modeDemo ? 0 : $jumlahMarkerDemo,
            'baru_hari_ini' => $cakupan($dasar())->whereDate('created_at', today())->count(),
            'mendesak' => $cakupan($dasar())->where('urgency', Report::URGENSI_TINGGI)
                ->whereNotIn('status', [Report::STATUS_SELESAI, Report::STATUS_TOLAK])
                ->count(),
            // Mode demo: kartu menunggu menghitung antrean demo juga
            // (badge menu tetap tanpa demo, tidak diubah).
            'menunggu' => $petugas ? 0 : ($modeDemo
                ? Report::query()->demoEfektif()->whereIn('status', Report::STATUS_MENUNGGU)->where('is_hidden', false)->count()
                : Report::hitungBadgeAntrean()),
            'diteruskan' => $dasar()->where('status', Report::STATUS_TERUSKAN)->count(),
            'selesai' => $dasar()->where('status', Report::STATUS_SELESAI)->count(),
        ];
    }

    /** Daftar laporan penuh (menu laporan): pencarian + filter server-side dengan
     * paginasi. Filter tidak valid diabaikan (halaman tetap 200). */
    public function reportsIndex(Request $request)
    {
        $filters = $this->parseFilterAdmin($request);

        // Tab "Tersembunyi" (?hidden=1) menampilkan laporan is_hidden=true beserta tombol
        // tampilkan-lagi.
        $showHidden = ! $this->petugasLapangan() && $request->boolean('hidden');

        // SLA: filter ?menumpuk=1 — hanya laporan menumpuk (definisi satu sumber:
        // Report::scopeMenumpuk(), biasa 7 hari, darurat 3 hari).
        $menumpuk = ! $this->petugasLapangan() && $request->boolean('menumpuk');

        // ?antrean=1 = laporan menunggu (baru_masuk+diperiksa_ai+menunggu_admin,
        // tidak tersembunyi). ZIP #128 (permintaan user): laporan DATA DEMO
        // IKUT tampil di antrean berlabel jelas; badge/toast tetap tidak
        // menghitung demo, statistik asli/CSV tetap tanpa demo.
        // Antrean menang atas tab Tersembunyi/Menumpuk +
        // filter status supaya definisinya tidak menyempit diam-diam.
        $antrean = ! $this->petugasLapangan() && $request->boolean('antrean');
        if ($antrean) {
            $showHidden = false;
            $menumpuk = false;
            $filters['status'] = null;
        }

        $query = Report::query()
            ->with(['category', 'district', 'village', 'user:id,is_demo'])
            ->withCount('supports');
        // Hunt 23 r03: daftar prioritas SLA (?menumpuk=1) memakai definisi
        // scopeMenumpuk() yang sama dengan badge — demo dikecualikan,
        // tersembunyi tetap dihitung SLA; saringan is_hidden di sini hanya
        // untuk daftar biasa/tab Tersembunyi.
        if (! $menumpuk || $showHidden) {
            $query->where('is_hidden', $showHidden);
        }
        $this->batasiCakupanPetugas($query);
        // Daftar Menumpuk = daftar prioritas SLA, urut tertua dulu (sama seperti kartu
        // dasbor) — bukan urutan mendesak/terbaru daftar biasa yang menampilkan yang
        // paling baru di antara yang menumpuk.
        if ($menumpuk) {
            $query->orderBy('created_at')->orderBy('id');
        } else {
            $this->urutMendesakDulu($query);
        }
        $this->terapkanFilterAdmin($query, $filters);

        if ($menumpuk) {
            $query->menumpuk();
        }

        if ($antrean) {
            $query->whereIn('status', Report::STATUS_MENUNGGU);
            // is_hidden=false sudah dipasang cabang di atas ($showHidden=false,
            // $menumpuk=false).
        }

        return view('admin.reports.index', [
            'reports' => $query->paginate(15)->withQueryString(),
            'filters' => $filters,
            'showHidden' => $showHidden,
            'menumpuk' => $menumpuk,
            'antrean' => $antrean,
            'hiddenCount' => Report::where('is_hidden', true)->count(),
            'categories' => Category::orderBy('sort_order')->orderBy('name')->get(),
            'districts' => District::orderBy('name')->get(),
            'statusLabels' => Report::statusLabels(),
            'badgeBaru' => $this->badgeAntrean(),
            // Hunt 29 C-r8: angka batas/kuota ekspor dari konstanta
            // yang sama dengan penegakannya — Blade tidak hardcode.
            'eksporMaksBaris' => self::EKSPOR_MAKS_BARIS,
            'eksporKuotaMaks' => self::EKSPOR_KUOTA_MAKS,
            'eksporKuotaJendela' => self::frasaJendelaKuota(self::EKSPOR_KUOTA_DETIK),
            'eksporKuotaDetik' => self::EKSPOR_KUOTA_DETIK,
        ]);
    }

    /** Ekspor CSV untuk dinas, wajib konfirmasi kata sandi. Kolom pertama public_id, bukan
     * kode lacak rahasia. */
    /** Hunt 27 A-r10: batas ekspor CSV per unduhan + kuota ekspor
     * per akun — ekspor penuh berulang tidak lagi menahan worker +
     * query tanpa batas. Bila hasil melebihi batas baris, berkas
     * memuat baris catatan jujur di akhir + audit menyebut
     * terpotong; persempit filter untuk sisanya. */
    private const EKSPOR_MAKS_BARIS = 5000;

    private const EKSPOR_KUOTA_MAKS = 20;

    private const EKSPOR_KUOTA_DETIK = 600; // 10 menit

    // Hunt 32 A-r02/B32-r05: cek ulang akses selama stream jauh
    // lebih rapat daripada per potongan 100 baris — paling banyak
    // 10 baris data terkirim sesudah pencabutan terdeteksi, dan
    // klien lambat (fputcsv memblokir mengikuti kecepatan baca)
    // tidak memperpanjang jendela: sesudah 2 detik sejak cek
    // terakhir, baris berikutnya wajib cek ulang dulu.
    private const EKSPOR_CEK_AKSES_PER_BARIS = 10;

    private const EKSPOR_CEK_AKSES_PER_DETIK = 2.0;

    /** Hunt 30 C-r07: frasa jendela kuota diturunkan dari konstanta
     * *_KUOTA_DETIK penegakannya — flash/audit/Blade tidak lagi
     * hardcode "per 10 menit" yang drift diam-diam bila konstanta
     * diubah. Jendela bukan kelipatan menit disebut dalam detik. */
    private static function frasaJendelaKuota(int $detik): string
    {
        return $detik % 60 === 0
            ? intdiv($detik, 60).' menit'
            : $detik.' detik';
    }

    public function exportReports(Request $request)
    {
        // Konfirmasi kata sandi wajib (sesi curian tanpa kata sandi tidak bisa
        // mengeksfiltrasi CSV).
        $this->validasiKonfirmasiKataSandi(
            $request,
            'ekspor_laporan',
            'Kata sandi Anda wajib diisi untuk mengekspor laporan.',
            'Kata sandi Anda salah — laporan tidak diekspor.'
        );

        $staf = auth('admin')->user();
        $moderator = $staf !== null && ! $staf->isSuperAdmin()
            && $staf->peranEfektif() === User::PERAN_MODERATOR;

        // Kuota ekspor per akun (sesudah kata sandi terbukti benar,
        // supaya tebakan salah tidak membakar kuota ekspor),
        // direservasi atomik di bawah lock seperti kuota analisis.
        $kunciKuotaEkspor = 'ekspor-laporan:'.auth('admin')->id();
        // Hunt 30 B-r03: cap kedaluwarsa jendela reservasi ini —
        // refund hanya boleh memotong jendela yang sama, bukan
        // jendela baru milik reservasi lain sesudah jendela asal lewat.
        $kedaluwarsaJendelaEkspor = null;
        try {
            $sisaKuotaEkspor = Cache::lock('ekspor-laporan-kunci:'.auth('admin')->id(), 10)
                ->block(5, function () use ($kunciKuotaEkspor, &$kedaluwarsaJendelaEkspor) {
                    if (RateLimiter::attempts($kunciKuotaEkspor) >= self::EKSPOR_KUOTA_MAKS) {
                        return max(1, RateLimiter::availableIn($kunciKuotaEkspor));
                    }
                    RateLimiter::hit($kunciKuotaEkspor, self::EKSPOR_KUOTA_DETIK);
                    $kedaluwarsaJendelaEkspor = time() + RateLimiter::availableIn($kunciKuotaEkspor);

                    return null;
                });
        } catch (LockTimeoutException) {
            return back()->with('error', 'Ekspor laporan tidak dijalankan karena sistem sedang sibuk memproses permintaan lain (bukan kuota habis). Coba lagi sebentar lagi.');
        }
        if ($sisaKuotaEkspor !== null) {
            $menitEkspor = max(1, (int) ceil($sisaKuotaEkspor / 60));

            return back()->with('error', 'Ekspor laporan sudah terlalu sering dijalankan (kuota '.self::EKSPOR_KUOTA_MAKS.' kali per '.self::frasaJendelaKuota(self::EKSPOR_KUOTA_DETIK).' per akun). Coba lagi setelah ±'.$menitEkspor.' menit.');
        }

        $filters = $this->parseFilterAdmin($request);
        $showHidden = $request->boolean('hidden');
        $menumpuk = $request->boolean('menumpuk');
        $antrean = $request->boolean('antrean');
        if ($antrean) {
            // Persis daftar antrean=1.
            $showHidden = false;
            $menumpuk = false;
            $filters['status'] = null;
        }

        $relasiEkspor = ['category.institution', 'district', 'village', 'institution', 'aiCategory.institution', 'user:id,is_demo'];
        $query = Report::query()
            ->with($relasiEkspor)
            ->bukanDemoEfektif();

        // Menumpuk=1 persis daftar — tersembunyi ikut (SLA menghitungnya), kecuali tab
        // Tersembunyi eksplisit.
        if (! $menumpuk || $showHidden) {
            $query->where('is_hidden', $showHidden);
        }

        if ($moderator) {
            // Moderator hanya laporan disetujui, apa pun filter status/menumpuk/antrean
            // yang dikirim.
            $query->whereIn('status', [
                Report::STATUS_TERUSKAN,
                Report::STATUS_SELESAI,
                Report::STATUS_TOLAK,
            ]);
        } elseif ($filters['status'] === null && ! $menumpuk && ! $antrean) {
            // Default Admin: diteruskan+selesai+ditolak saja.
            $query->whereNotIn('status', Report::STATUS_MENUNGGU);
        }

        $this->urutMendesakDulu($query);
        $this->terapkanFilterAdmin($query, $filters);

        if ($menumpuk) {
            $query->menumpuk();
        }

        if ($antrean) {
            $query->whereIn('status', Report::STATUS_MENUNGGU);
        }

        // Audit ditulis sesudah stream selesai dengan jumlah baris yang benar-benar
        // terkirim (bukan hitungan query sebelum stream). Unduhan putus/gagal di tengah
        // tercatat sebagai ekspor gagal/terputus, bukan ekspor penuh.
        // Hunt 25 B-r8: cakupan status EFEKTIF di audit — default dan
        // Moderator sama-sama hanya diteruskan/selesai/ditolak, bukan
        // "semua".
        // Hunt 26 B-r7: cakupan Moderator mengikuti filter yang
        // benar-benar diterapkan — status terisi ditulis status itu,
        // antrean/menumpuk (menunggu ∩ disetujui Moderator) ditulis
        // kosong eksplisit, bukan selalu tiga status disetujui.
        // Antrean meng-nol-kan filter status + menumpuk di atas.
        if ($moderator) {
            $cakupanStatusEkspor = match (true) {
                $antrean => 'moderator-antrean(kosong: menunggu∩disetujui)',
                $menumpuk => 'moderator-menumpuk(kosong: menunggu∩disetujui)',
                $filters['status'] !== null && in_array($filters['status'], [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI, Report::STATUS_TOLAK], true)
                    => 'moderator-status('.$filters['status'].')',
                $filters['status'] !== null
                    => 'moderator-status('.$filters['status'].',kosong-di-luar-disetujui)',
                default => 'moderator-disetujui(diteruskan,selesai,ditolak)',
            };
        } else {
            $cakupanStatusEkspor = $antrean
                ? 'antrean(menunggu)'
                : ($filters['status'] ?? ($menumpuk ? 'menumpuk' : 'default-disetujui(diteruskan,selesai,ditolak)'));
        }
        $detailFilterEkspor = sprintf(
            '(status=%s, kategori=%s, kecamatan=%s, pencarian=%s, tersembunyi=%s, menumpuk=%s, antrean=%s)',
            $cakupanStatusEkspor,
            $filters['category_id'] ?? 'semua',
            $filters['district_id'] ?? 'semua',
            ! empty($filters['q']) ? 'ada' : 'tidak',
            $showHidden ? 'ya' : 'tidak',
            $menumpuk ? 'ya' : 'tidak',
            $antrean ? 'ya' : 'tidak'
        );
        $adminIdEkspor = auth('admin')->id();

        // Hunt 29 A-r07/B-r09: bekukan daftar id (maks. batas+1, urutan
        // final mendesak-dulu) SEBELUM stream. Potongan diambil per
        // himpunan id snapshot, bukan chunk() offset — laporan yang
        // berubah status/urgensi di tengah stream tidak lagi muncul
        // dua kali atau terlewat karena offset bergeser; baris yang
        // terhapus di tengah boleh hilang, yang berubah tetapi masih
        // di dalam cakupan tetap sekali. Hunt 30 SEDANG 3
        // (B-S3/A-r02/C-r08): snapshot membekukan himpunan id, BUKAN
        // otorisasi per baris — cakupan otorisasi (status Moderator/
        // default/antrean/menumpuk, demo-efektif, tersembunyi)
        // diterapkan ulang pada query tiap potongan di bawah, jadi
        // baris yang keluar cakupan di tengah stream gugur seperti
        // baris terhapus. Hunt 31 C-r01: filter eksplisit pilihan
        // pengguna (pencarian/kategori/kecamatan/status) juga
        // diterapkan ulang per potongan dengan definisi yang sama —
        // baris yang keluar filter di tengah stream gugur seperti
        // keluar cakupan, jadi klaim filter di audit tetap benar
        // untuk isi berkas (snapshot hanya membekukan himpunan id +
        // urutan, bukan nilai baris). Hunt 31 A-r06/B-r12: peran
        // efektif akun juga dibaca ulang per potongan (lihat closure
        // stream) — pencabutan/penurunan akses di tengah unduhan
        // menghentikan stream, bukan menunggu unduhan selesai.
        // Satu id ekstra untuk tahu hasil terpotong batas atau memang
        // habis tepat di batas.
        try {
            $idSnapshotEkspor = (clone $query)
                ->limit(self::EKSPOR_MAKS_BARIS + 1)
                ->pluck('reports.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        } catch (\Throwable $e) {
            // Gagal sebelum baris pertama: slot kuota kembali (aman,
            // Hunt 29 B-r04) + audit gagal, lalu exception diteruskan.
            $this->kembalikanSlotRateLimiter($kunciKuotaEkspor, self::EKSPOR_KUOTA_DETIK, 'ekspor-laporan-kunci:'.$adminIdEkspor, $kedaluwarsaJendelaEkspor);
            try {
                AdminAuditLog::catat($adminIdEkspor, 'ekspor_laporan',
                    'Ekspor CSV GAGAL/terputus sesudah 0 baris terkirim '.$detailFilterEkspor);
            } catch (\Throwable) {
            }

            throw $e;
        }

        $filename = 'lampung-care-laporan-'.today()->format('Y-m-d').'.csv';
        $statusLabels = Report::statusLabels();
        // Hunt 30 SEDANG 3: cakupan status bawaan (bukan filter status
        // eksplisit pilihan pengguna) yang wajib diterapkan ulang per
        // potongan — persis cabang query snapshot di atas.
        $batasiBukanMenungguEkspor = ! $moderator && $filters['status'] === null && ! $menumpuk && ! $antrean;
        // Hunt 31 A-r06/B-r12: tingkat cakupan yang dipakai snapshot
        // ini (Moderator = hanya disetujui; Admin/Admin Utama =
        // cakupan penuh ekspor). Per potongan peran efektif dibaca
        // ulang: tingkat yang menyempit di bawah tingkat awal
        // (mis. Admin → Moderator) menghentikan stream — cakupan
        // lama tidak boleh terus dipakai sampai unduhan habis.
        // Tingkat yang melebar tidak mengubah cakupan snapshot.
        $tingkatCakupanAwalEkspor = $moderator ? 1 : 2;

        // Hunt 32 A-r02/B32-r05: keadaan sesi pengekspor ditangkap
        // SEBELUM stream supaya cek ulang di tengah unduhan sama
        // cakupannya dengan EnsureAdmin — kata sandi yang diganti
        // sesudah login sesi ini (password_changed_at > 
        // admin_login_at) dan baris sesi yang dicabut (dihapus dari
        // tabel sessions) menghentikan ekspor, bukan hanya request
        // berikutnya. Baris sesi hanya dinilai bila driver database
        // dan barisnya memang ada saat ekspor dimulai (driver lain
        // / sesi tanpa baris tidak diblokir palsu).
        $loginPadaEkspor = null;
        $sesiLoginNyataEkspor = false;
        $idSesiEkspor = null;
        $barisSesiAwalAdaEkspor = false;
        if ($request->hasSession()) {
            $loginMentahEkspor = $request->session()->get('admin_login_at');
            $loginPadaEkspor = is_numeric($loginMentahEkspor) ? (int) $loginMentahEkspor : null;
            foreach (array_keys($request->session()->all()) as $kunciSesiEkspor) {
                if (str_starts_with((string) $kunciSesiEkspor, 'login_admin_')) {
                    $sesiLoginNyataEkspor = true;
                    break;
                }
            }
            $idSesiEkspor = $request->session()->getId();
        }
        $driverSesiEkspor = (string) config('session.driver', '');
        $koneksiSesiEkspor = trim((string) (config('session.connection') ?? '')) ?: null;
        $tabelSesiEkspor = trim((string) (config('session.table') ?? '')) ?: 'sessions';
        if ($driverSesiEkspor === 'database' && is_string($idSesiEkspor) && $idSesiEkspor !== '') {
            try {
                $barisSesiAwalAdaEkspor = DB::connection($koneksiSesiEkspor)
                    ->table($tabelSesiEkspor)->where('id', $idSesiEkspor)->exists();
            } catch (\Throwable) {
                $barisSesiAwalAdaEkspor = false;
            }
        }

        return response()->stream(function () use ($idSnapshotEkspor, $relasiEkspor, $statusLabels, $detailFilterEkspor, $adminIdEkspor, $kunciKuotaEkspor, $kedaluwarsaJendelaEkspor, $moderator, $showHidden, $menumpuk, $antrean, $batasiBukanMenungguEkspor, $filters, $tingkatCakupanAwalEkspor, $loginPadaEkspor, $sesiLoginNyataEkspor, $idSesiEkspor, $barisSesiAwalAdaEkspor, $koneksiSesiEkspor, $tabelSesiEkspor) {
            $barisTerkirim = 0;
            // Alasan stream dihentikan paksa (akses berubah) untuk
            // audit terputus yang jujur — null = terputus biasa.
            $alasanTerputusEkspor = null;
            // Hunt 30 B-r15: terpotong ditentukan dari ukuran snapshot
            // sejak awal (snapshot dibatasi batas+1) — baris snapshot
            // yang terhapus/keluar cakupan di tengah stream tidak lagi
            // menghilangkan baris CATATAN + penanda audit, walau baris
            // yang akhirnya terkirim tepat di bawah batas.
            $terpotongEkspor = count($idSnapshotEkspor) > self::EKSPOR_MAKS_BARIS;

            try {
                $handle = fopen('php://output', 'w');
                // BOM UTF-8 supaya Excel membaca CSV dengan benar.
                fwrite($handle, "\xEF\xBB\xBF");
                $tertulisHeader = fputcsv($handle, [
                    'ID Publik',
                    'Kategori',
                    'Status',
                    'Kecamatan',
                    'Desa',
                    'Alamat',
                    'Deskripsi',
                    'Tanggal Lapor',
                    'Instansi Tujuan',
                    'Urgensi',
                    // Saran ini dari "Analisis" — bisa Mode Aturan (aturan kata kunci, bukan
                    // AI) bila tanpa kunci Gemini — jadi headernya tidak boleh mengklaim
                    // "AI".
                    'Saran Kategori (Analisis)',
                    'WhatsApp',
                ]);
                if ($tertulisHeader === false) {
                    throw new \RuntimeException('Unduhan ekspor terputus.');
                }

                // Hunt 32 A-r02/B32-r05 + C-r06: satu definisi cek
                // ulang akses untuk seluruh stream. Cakupannya sama
                // seperti EnsureAdmin + aturan ekspor: akun terhapus,
                // bukan staf, wajib ganti kata sandi, kehilangan
                // laporan.ekspor, akun menjadi demo, kata sandi
                // diganti sesudah login sesi ini, baris sesi dicabut,
                // atau cakupan peran menyempit = hentikan stream.
                // Sebelum throw, satu baris CATATAN generik (tanpa
                // data laporan) ditulis ke berkas parsial supaya
                // penerima tidak mengiranya hasil filter lengkap.
                $waktuCekAksesTerakhirEkspor = microtime(true);
                $barisSejakCekAksesEkspor = 0;
                $hentikanEksporAksesBerubah = function (string $alasan, string $pesan) use ($handle, &$alasanTerputusEkspor): void {
                    $alasanTerputusEkspor = $alasan;
                    try {
                        fputcsv($handle, array_merge([
                            'CATATAN: ekspor dihentikan di tengah unduhan karena akses berubah — berkas ini TIDAK LENGKAP dan bukan hasil filter lengkap; jangan dipakai sebagai data utuh.',
                        ], array_fill(0, 11, '')));
                        fflush($handle);
                    } catch (\Throwable) {
                        // Klien sudah pergi: alasan audit tetap dicatat
                        // pemanggil, exception asli tetap diteruskan.
                    }

                    throw new \RuntimeException($pesan);
                };
                $periksaAksesEkspor = function () use (&$waktuCekAksesTerakhirEkspor, &$barisSejakCekAksesEkspor, $hentikanEksporAksesBerubah, $adminIdEkspor, $tingkatCakupanAwalEkspor, $loginPadaEkspor, $sesiLoginNyataEkspor, $idSesiEkspor, $barisSesiAwalAdaEkspor, $koneksiSesiEkspor, $tabelSesiEkspor): void {
                    $waktuCekAksesTerakhirEkspor = microtime(true);
                    $barisSejakCekAksesEkspor = 0;

                    $akunSegarEkspor = User::query()->find($adminIdEkspor);
                    if ($akunSegarEkspor === null
                        || ! $akunSegarEkspor->isAdmin()
                        || (bool) $akunSegarEkspor->must_change_password
                        || ! $akunSegarEkspor->boleh('laporan.ekspor')) {
                        $hentikanEksporAksesBerubah(
                            'dihentikan karena akses ekspor akun sudah tidak berlaku saat unduhan berjalan (akun terhapus/bukan staf lagi/wajib ganti kata sandi/peran kehilangan laporan.ekspor)',
                            'Unduhan ekspor dihentikan: akses ekspor akun sudah tidak berlaku.'
                        );
                    }
                    if ((bool) $akunSegarEkspor->is_demo) {
                        $hentikanEksporAksesBerubah(
                            'dihentikan karena akun pengekspor menjadi akun demo saat unduhan berjalan',
                            'Unduhan ekspor dihentikan: akses ekspor akun sudah tidak berlaku (akun demo).'
                        );
                    }
                    // Persis EnsureAdmin: sesi login nyata yang dibuat
                    // sebelum kata sandi terakhir diganti tidak berlaku.
                    if ($sesiLoginNyataEkspor && $akunSegarEkspor->password_changed_at !== null) {
                        $diubahPadaEkspor = $akunSegarEkspor->password_changed_at instanceof \DateTimeInterface
                            ? $akunSegarEkspor->password_changed_at->getTimestamp()
                            : null;
                        if ($loginPadaEkspor === null
                            || ($diubahPadaEkspor !== null && $loginPadaEkspor < $diubahPadaEkspor)) {
                            $hentikanEksporAksesBerubah(
                                'dihentikan karena kata sandi akun diganti sesudah sesi pengekspor login saat unduhan berjalan (sesi lama tidak berlaku lagi)',
                                'Unduhan ekspor dihentikan: akses ekspor akun sudah tidak berlaku (kata sandi diganti).'
                            );
                        }
                    }
                    if ($barisSesiAwalAdaEkspor) {
                        try {
                            $barisSesiMasihAdaEkspor = DB::connection($koneksiSesiEkspor)
                                ->table($tabelSesiEkspor)->where('id', $idSesiEkspor)->exists();
                        } catch (\Throwable) {
                            // Tabel/koneksi sesi tidak terbaca sesaat:
                            // jangan menghentikan ekspor sehat karena
                            // gangguan baca; cek berikutnya menilai lagi.
                            $barisSesiMasihAdaEkspor = true;
                        }
                        if (! $barisSesiMasihAdaEkspor) {
                            $hentikanEksporAksesBerubah(
                                'dihentikan karena sesi pengekspor dicabut saat unduhan berjalan',
                                'Unduhan ekspor dihentikan: akses ekspor akun sudah tidak berlaku (sesi dicabut).'
                            );
                        }
                    }
                    $moderatorKiniEkspor = ! $akunSegarEkspor->isSuperAdmin()
                        && $akunSegarEkspor->peranEfektif() === User::PERAN_MODERATOR;
                    if (($moderatorKiniEkspor ? 1 : 2) < $tingkatCakupanAwalEkspor) {
                        $hentikanEksporAksesBerubah(
                            'dihentikan karena cakupan peran akun menyempit di bawah cakupan yang dipakai ekspor ini saat unduhan berjalan',
                            'Unduhan ekspor dihentikan: cakupan peran akun menyempit.'
                        );
                    }
                };

                // Hunt 29 A-r07/B-r09: ambil per potongan 100 id
                // snapshot (eager load with() per potongan seperti
                // Hunt 28 A-r06, tanpa N+1), tulis mengikuti urutan
                // snapshot persis. Id yang barisnya sudah terhapus
                // dilewati. Hunt 30 SEDANG 3 (B-S3/A-r02/C-r08):
                // cakupan otorisasi diterapkan ULANG di sini dengan
                // definisi yang sama seperti query snapshot —
                // bukan-demo-efektif selalu; tersembunyi persis
                // syarat snapshot (menumpuk tanpa tab Tersembunyi
                // tetap memuat tersembunyi); status Moderator hanya
                // disetujui, default Admin bukan menunggu, antrean/
                // menumpuk hanya menunggu (menumpuk ikut ambang
                // umurnya). Baris yang keluar cakupan di tengah
                // stream tidak terambil, gugur seperti terhapus;
                // urutan snapshot + anti-drift tidak berubah.
                foreach (array_chunk($idSnapshotEkspor, 100) as $potonganId) {
                    // Hunt 31 A-r06/B-r12 + Hunt 32 A-r02: baca
                    // ulang akses di awal tiap potongan DAN di tengah
                    // potongan (per 10 baris / 2 detik, di loop baris
                    // di bawah) — middleware hanya jalan sekali di
                    // awal request, jadi tanpa ini akun yang dicabut/
                    // diturunkan di tengah unduhan tetap menerima
                    // sisa CSV.
                    $periksaAksesEkspor();

                    $queryPotongan = Report::query()
                        ->with($relasiEkspor)
                        ->bukanDemoEfektif()
                        ->whereIn('reports.id', $potonganId);

                    if (! $menumpuk || $showHidden) {
                        $queryPotongan->where('reports.is_hidden', $showHidden);
                    }

                    if ($moderator) {
                        $queryPotongan->whereIn('reports.status', [
                            Report::STATUS_TERUSKAN,
                            Report::STATUS_SELESAI,
                            Report::STATUS_TOLAK,
                        ]);
                    } elseif ($batasiBukanMenungguEkspor) {
                        $queryPotongan->whereNotIn('reports.status', Report::STATUS_MENUNGGU);
                    }

                    if ($menumpuk) {
                        $queryPotongan->menumpuk();
                    }

                    if ($antrean) {
                        $queryPotongan->whereIn('reports.status', Report::STATUS_MENUNGGU);
                    }

                    // Hunt 31 C-r01: filter eksplisit (status/
                    // kategori/kecamatan/pencarian) diterapkan ulang
                    // per potongan persis definisi snapshot — baris
                    // yang keluar filter di tengah stream (status/
                    // kategori/kecamatan/isi berubah) gugur seperti
                    // keluar cakupan otorisasi di atas.
                    $this->terapkanFilterAdmin($queryPotongan, $filters);

                    $perId = $queryPotongan->get()->keyBy('id');

                    foreach ($potonganId as $idSnapshot) {
                        $report = $perId->get($idSnapshot);
                        if ($report === null) {
                            continue;
                        }

                        if ($barisTerkirim >= self::EKSPOR_MAKS_BARIS) {
                            $terpotongEkspor = true;

                            break 2;
                        }

                        // Hunt 32 A-r02: di tengah potongan, cek
                        // ulang sebelum baris berikutnya bila sudah
                        // 10 baris sejak cek terakhir atau 2 detik
                        // berlalu (klien lambat) — pencabutan tidak
                        // menunggu sisa 100 baris potongan terkirim.
                        if ($barisSejakCekAksesEkspor >= self::EKSPOR_CEK_AKSES_PER_BARIS
                            || microtime(true) - $waktuCekAksesTerakhirEkspor >= self::EKSPOR_CEK_AKSES_PER_DETIK) {
                            $periksaAksesEkspor();
                        }

                        $tertulis = fputcsv($handle, [
                            $this->amankanSelCsv($report->public_id),
                            $this->amankanSelCsv($report->category?->name ?? '—'),
                            $this->amankanSelCsv($statusLabels[$report->status] ?? $report->status),
                            $this->amankanSelCsv($report->district?->name ?? '—'),
                            $this->amankanSelCsv($report->village?->name ?? '—'),
                            $this->amankanSelCsv($report->address_detail ?? ''),
                            $this->amankanSelCsv($report->description ?? ''),
                            $this->amankanSelCsv($report->created_at?->format('Y-m-d H:i') ?? ''),
                            $this->amankanSelCsv($report->dinasEfektif()?->name ?? '—'),
                            $this->amankanSelCsv($report->urgencyLabel()),
                            $this->amankanSelCsv($report->aiCategory?->name ?? ''),
                            $this->amankanSelCsv($report->waTersamar()),
                        ]);

                        if ($tertulis === false || connection_aborted()) {
                            throw new \RuntimeException('Unduhan ekspor terputus.');
                        }

                        $barisTerkirim++;
                        $barisSejakCekAksesEkspor++;
                    }
                }

                if ($terpotongEkspor) {
                    // Catatan jujur di dalam berkas itu sendiri —
                    // penerima CSV tidak boleh mengira ini seluruh
                    // hasil filter.
                    $tertulisCatatan = fputcsv($handle, array_merge([
                        'CATATAN: ekspor dibatasi '.self::EKSPOR_MAKS_BARIS.' baris pertama menurut urutan mendesak dulu (baru masuk, urgensi, lalu terbaru); hasil filter saat ekspor dimulai masih lebih banyak dari batas itu (baris yang terhapus/keluar cakupan/keluar filter di tengah unduhan tidak ikut, jadi jumlah baris data bisa kurang dari batas) — persempit filter (status/kategori/kecamatan/pencarian) untuk mengunduh sebagian lain.',
                    ], array_fill(0, 11, '')));
                    if ($tertulisCatatan === false) {
                        throw new \RuntimeException('Unduhan ekspor terputus.');
                    }
                }

                fclose($handle);
            } catch (\Throwable $e) {
                // Gagal sebelum baris data pertama: slot kuota kembali
                // (Hunt 29 B-r04: aman dari attempts -1, di bawah lock
                // kuota ekspor yang sama).
                if ($barisTerkirim === 0) {
                    $this->kembalikanSlotRateLimiter($kunciKuotaEkspor, self::EKSPOR_KUOTA_DETIK, 'ekspor-laporan-kunci:'.$adminIdEkspor, $kedaluwarsaJendelaEkspor);
                }
                AdminAuditLog::catat($adminIdEkspor, 'ekspor_laporan',
                    'Ekspor CSV GAGAL/terputus sesudah '.$barisTerkirim.' baris terkirim'
                    .($alasanTerputusEkspor !== null ? ' — '.$alasanTerputusEkspor : '')
                    .' '.$detailFilterEkspor);

                throw $e;
            }

            AdminAuditLog::catat($adminIdEkspor, 'ekspor_laporan',
                'Ekspor CSV '.$barisTerkirim.' baris'.($terpotongEkspor ? ' (TERPOTONG batas '.self::EKSPOR_MAKS_BARIS.' baris; hasil filter lebih banyak)' : '').' '.$detailFilterEkspor);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /** Netralisasi formula injection untuk satu sel CSV. \s (PCRE, mode Unicode) tidak
     * mencakup BOM U+FEFF, zero-width U+200B–U+200F, dan pengarah bidi U+202A–U+202E. */
    private function amankanSelCsv(mixed $nilai): string
    {
        $teks = is_string($nilai) ? $nilai : (string) $nilai;
        // Trim ascii dulu, lalu whitespace Unicode + karakter tak-terlihat di depan (\s
        // dengan /u mencakup NBSP U+00A0, U+2000–U+200A, U+3000, dll.; kelas tambahan
        // mencakup BOM + zero-width + pengarah bidi).
        $bersih = ltrim($teks, " \t\r\n\x0B\x0C");
        $bersih = preg_replace('/^[\s\x{FEFF}\x{200B}-\x{200F}\x{202A}-\x{202E}]+/u', '', $bersih) ?? $bersih;

        if ($bersih !== '' && in_array($bersih[0], ['=', '+', '-', '@', '|', '%'], true)) {
            return "'".$bersih;
        }

        return $teks;
    }

    /** Riwayat audit: daftar jejak aksi admin sensitif (aksi laporan, ganti kata sandi,
     * ubah pengaturan, aksi cerita) — terbaru dulu, 20 per halaman. */
    public function auditLog(Request $request)
    {
        $aksi = $request->query('aksi');
        $aksi = is_string($aksi) && $aksi !== '' && AdminAuditLog::where('aksi', $aksi)->exists()
            ? $aksi
            : null;

        // Filter pelaku menerima id akun hidup maupun snapshot pelaku yang akunnya sudah
        // terhapus.
        $adminIdMentah = $request->query('admin_id');
        $adminId = null;
        $snapshotEmail = null;
        // Hunt 27 B-r10: admin_id hanya digit utuh — "1.9"/"1e3"
        // tidak lagi diam-diam menjadi admin 1/1000.
        if (is_string($adminIdMentah) && ctype_digit($adminIdMentah) && (int) $adminIdMentah > 0
            && User::where('id', (int) $adminIdMentah)->exists()) {
            $adminId = (int) $adminIdMentah;
        } elseif (is_string($adminIdMentah) && str_starts_with($adminIdMentah, 'snapshot:')) {
            $email = substr($adminIdMentah, strlen('snapshot:'));
            if ($email !== '' && AdminAuditLog::where('admin_email', $email)->exists()) {
                $snapshotEmail = $email;
            }
        }

        $tanggal = $request->query('tanggal');
        // Hunt 27 B-r10: tanggal kalender sungguhan — strtotime
        // menerima "2026-02-31" (digeser ke 3 Maret), checkdate tidak.
        $tanggal = is_string($tanggal)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tanggal, $bagianTanggal)
            && checkdate((int) $bagianTanggal[2], (int) $bagianTanggal[3], (int) $bagianTanggal[1])
            ? $tanggal
            : null;

        // latest() tanpa tiebreaker — created_at berpresisi detik, jadi marker yang
        // dibuat dalam detik yang sama berurutan tak tentu antar-refresh.
        $query = AdminAuditLog::query()->with('admin')->latest()->orderBy('id', 'desc');

        if ($aksi !== null) {
            $query->where('aksi', $aksi);
        }

        if ($adminId !== null) {
            $query->where('admin_id', $adminId);
        }

        if ($snapshotEmail !== null) {
            // Baris snapshot pelaku terhapus: admin_id sudah null (FK nullOnDelete),
            // identitasnya di admin_email.
            $query->where('admin_email', $snapshotEmail)->whereNull('admin_id');
        }

        if ($tanggal !== null) {
            $query->whereDate('created_at', $tanggal);
        }

        return view('admin.audit-logs.index', [
            'logs' => $query->paginate(20)->withQueryString(),
            'filters' => [
                'aksi' => $aksi,
                'admin_id' => $adminId ?? ($snapshotEmail !== null ? 'snapshot:'.$snapshotEmail : null),
                'tanggal' => $tanggal,
            ],
            'aksiList' => AdminAuditLog::query()->select('aksi')->distinct()->orderBy('aksi')->pluck('aksi'),
            'admins' => User::whereIn('id', AdminAuditLog::query()->select('admin_id')->distinct())
                ->orderBy('name')->get(),
            // Pelaku snapshot yang akunnya sudah terhapus (admin_id null, nama/email
            // snapshot ada) untuk dropdown filter — sebelumnya tidak bisa difilter.
            'pelakuSnapshot' => AdminAuditLog::query()
                ->whereNull('admin_id')
                ->whereNotNull('admin_email')
                ->select('admin_name', 'admin_email')
                ->distinct()
                ->orderBy('admin_name')
                ->get(),
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    /** ZIP #131: bersihkan riwayat audit — HANYA Admin Utama. */
    public function bersihkanAuditLog(Request $request)
    {
        abort_unless($request->user('admin')?->isSuperAdmin(), 403);

        $jumlah = AdminAuditLog::query()->count();
        AdminAuditLog::query()->delete();
        AdminAuditLog::catat($request->user('admin')->id, 'bersihkan_riwayat_audit', $jumlah.' catatan dibersihkan');

        return redirect()->route('admin.audit-log')
            ->with('success', 'Riwayat Audit dibersihkan ('.$jumlah.' catatan).');
    }

    /** Laporan yang masuk hari ini (menu laporan > Laporan Hari Ini). */
    public function todayReports(Request $request)
    {
        $filters = $this->parseFilterAdmin($request);

        $query = Report::query()
            ->with(['category', 'district', 'village', 'user:id,is_demo'])
            ->withCount('supports')
            ->where('is_hidden', false)
            // Laporan demo tidak ikut "Laporan Hari Ini" — sama seperti badge antrean.
            ->bukanDemoEfektif()
            ->whereDate('created_at', today());
        $this->batasiCakupanPetugas($query);
        $this->urutMendesakDulu($query);
        $this->terapkanFilterAdmin($query, $filters);

        return view('admin.reports.today', [
            'reports' => $query->paginate(15)->withQueryString(),
            'filters' => $filters,
            'categories' => Category::orderBy('sort_order')->orderBy('name')->get(),
            'districts' => District::orderBy('name')->get(),
            'statusLabels' => Report::statusLabels(),
            // Laporan demo tidak ikut badge antrean.
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    /** Aspirasi warga (menu aspirasi): laporan yang membawa isi aspirasi (kolom aspirasi
     * terisi). */
    public function aspirationsIndex(Request $request)
    {
        $filters = $this->parseFilterAdmin($request);

        $query = Report::query()
            // Dinas efektif butuh relasi dinas lengkap.
            ->with(['category.institution', 'district', 'village', 'institution', 'aiCategory.institution', 'user:id,is_demo'])
            ->withCount('supports')
            // Laporan tersembunyi tidak boleh muncul di daftar Aspirasi — sama seperti 5
            // query daftar admin lainnya.
            ->where('is_hidden', false)
            // ZIP #128: aspirasi DATA DEMO ikut tampil berlabel jelas;
            // laporan ditolak tetap bukan aspirasi aktif.
            ->where('status', '!=', Report::STATUS_TOLAK)
            ->whereNotNull('aspirasi')
            ->where('aspirasi', '<>', '')
            // Tiebreaker id.
            ->latest()
            ->orderBy('id', 'desc');
        $this->terapkanFilterAdmin($query, $filters);

        return view('admin.aspirations.index', [
            'reports' => $query->paginate(15)->withQueryString(),
            'filters' => $filters,
            'categories' => Category::orderBy('sort_order')->orderBy('name')->get(),
            'districts' => District::orderBy('name')->get(),
            'statusLabels' => Report::statusLabels(),
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    /** Peta laporan penuh: pin laporan sungguhan, dibatasi 500 marker berjangkar terbaru. */
    public function mapIndex()
    {
        // Hunt 23 B-r7: penanda terpotong dari marker berjangkar ke-501,
        // satu definisi dengan API (MapController) dan beranda. Pin
        // dihitung dari jangkar kecamatan/desa.
        $laporanPeta = Report::query()
            ->with(['category', 'district', 'village', 'user:id,is_demo'])
            ->withCount('supports')
            ->where('is_hidden', false);
        [$markers, $petaTerbatas] = $this->ambilMarkerAdminTerbatas($laporanPeta);

        return view('admin.map.index', [
            'markers' => $markers,
            'petaTerbatas' => $petaTerbatas,
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    /** Detail laporan (panel detail acuan): isi laporan + analisis AI (dari kolom yang
     * ada) + dinas otomatis + riwayat status. */
    public function showReport(Report $report)
    {
        // Petugas Lapangan hanya membuka laporan yang sudah diteruskan/selesai — detail
        // laporan yang belum disetujui (termasuk data pelapornya) di luar cakupannya.
        if ($this->petugasLapangan()
            && ! in_array($report->status, [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI], true)) {
            abort(403, 'Petugas Lapangan hanya melihat laporan yang sudah diteruskan.');
        }

        $report->load(['category.institution', 'district', 'village', 'institution', 'aiCategory.institution', 'user:id,is_demo']);

        return view('admin.reports.show', [
            'report' => $report,
            'statusLabels' => Report::statusLabels(),
            'urgencyLabels' => Report::urgencyLabels(),
            'institutions' => Institution::orderBy('name')->get(),
            'autoInstitution' => $report->category?->institution,
            // Kotak dinas + preselect dropdown memakai dinas efektif (manual/ditetapkan >
            // saran AI > kategori).
            'effectiveInstitution' => $report->dinasEfektif(),
            // (blade:248): konfirmasi "Jalankan ulang analisis" sadar-mode — bila ai_mode
            // null (belum pernah dianalisis), label yang tampil ditentukan kunci Gemini:
            // tanpa kunci, analisis berjalan Mode Aturan.
            'adaKunciGemini' => trim((string) config('services.gemini.key')) !== '',
            // Hunt 30 C-r07: angka kuota analisis dari konstanta
            // penegakannya, bukan hardcode Blade.
            'analisisKuotaMaks' => self::ANALISIS_KUOTA_MAKS,
            'analisisKuotaJendela' => self::frasaJendelaKuota(self::ANALISIS_KUOTA_DETIK),
            // Tiebreaker id — dua entri riwayat sedetik yang sama (mis. approve +
            // analyze) tidak boleh tampil terbalik antar-refresh.
            'histories' => $report->statusHistories()->orderByDesc('created_at')->orderBy('id', 'desc')->get(),
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    /** Surat pengantar ke dinas: halaman HTML ramah-cetak untuk laporan yang diteruskan —
     * admin mencetaknya ke PDF lewat browser (window.print). Unik per laporan, stabil di
     * tiap cetak ulang. */
    public function suratPengantar(Report $report)
    {
        if ($report->isDemoEfektif()) {
            return back()->with('error', 'Surat pengantar tidak bisa dibuat untuk laporan demo.');
        }

        if (! in_array($report->status, [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI], true)) {
            return back()->with('error', 'Surat pengantar hanya bisa dibuat untuk laporan yang sudah diteruskan — laporan '.$report->tracking_code.' masih berstatus "'.(Report::statusLabels()[$report->status] ?? $report->status).'".');
        }

        $report->load(['category', 'district', 'village', 'institution', 'aiCategory.institution', 'category.institution', 'user:id,is_demo']);

        $institution = $report->dinasEfektif();

        $nomorSurat = 'SP-LC/'.$report->public_id.'/'.$report->created_at->format('m/Y');

        // Hunt 23 S3/A-r06: GET hanya menampilkan + audit BUKA; audit
        // CETAK hanya dari POST tombol Cetak (cetakSuratPengantar).
        // Penanda kaki surat mengikuti bukti: pernah dicetak (POST
        // cetak sebelumnya) vs baru pernah dibuka.
        $pernahDicetak = AdminAuditLog::where('aksi', 'cetak_surat_pengantar')
            ->where('detail', 'like', '%'.$report->tracking_code.'%')
            ->exists();
        $pernahDibuka = AdminAuditLog::where('aksi', 'buka_surat_pengantar')
            ->where('detail', 'like', '%'.$report->tracking_code.'%')
            ->exists();
        AdminAuditLog::catat(auth('admin')->id(), 'buka_surat_pengantar',
            'Surat '.$nomorSurat.' untuk laporan '.$report->tracking_code
            .' (status '.(Report::statusLabels()[$report->status] ?? $report->status).')');

        $penandaTangan = auth('admin')->user();

        return view('admin.reports.surat-pengantar', [
            'report' => $report,
            'institution' => $institution,
            'nomorSurat' => $nomorSurat,
            'adminName' => $penandaTangan->name ?? 'Admin',
            // Label tanda tangan = peran sebenarnya penanda tangan.
            'labelPenandaTangan' => ($penandaTangan?->labelPeran() ?? 'Admin').' Lampung Care',
            'cetakUlang' => $pernahDicetak,
            'pernahDibuka' => $pernahDibuka,
            'tanggalSurat' => now()->translatedFormat('d F Y'),
        ]);
    }

    /** Hunt 23 S3/A-r06: catat audit CETAK hanya saat tombol Cetak
     * ditekan (POST + CSRF dari halaman surat) — membuka halaman
     * (GET) tidak lagi tercatat sebagai cetak. Penanda cetak ulang
     * dihitung dari POST cetak sebelumnya saja.
     *
     * Hunt 31 B-r04: parameter {report} diterima sebagai id mentah,
     * BUKAN implicit model binding — binding melempar 404 sebelum
     * controller jalan bila laporan sudah terhapus, padahal retry
     * token yang pencatatan pertamanya sebenarnya sudah tercatat
     * (respons hilang, lalu laporan dihapus admin lain) wajib
     * dijawab sukses idempoten sudah_tercatat dari bukti auditnya,
     * bukan gagal. Id tidak berbentuk digit tetap 404 seperti
     * binding lama. */
    public function cetakSuratPengantar($report)
    {
        $reportId = is_int($report) || (is_string($report) && ctype_digit($report))
            ? (int) $report
            : null;
        if ($reportId === null || $reportId <= 0) {
            abort(404);
        }
        // Hunt 28 SEDANG 3: POST tanpa konfirmasi dialog TIDAK
        // dicatat sebagai cetak (tanpa JS tombol nonaktif; POST
        // langsung bukan bukti surat tercetak).
        if (! request()->boolean('konfirmasi_cetak')) {
            return response()->json(['ok' => false, 'pesan' => 'Pencatatan cetak memerlukan konfirmasi sesudah dialog cetak selesai — tidak ada catatan cetak dibuat.'], 422);
        }

        // Hunt 30 A-r09/B-r13 (+ bagian retry C-r11): token percobaan
        // cetak sekali-pakai dari halaman surat — dibuat per dialog
        // cetak, SAMA pada retry tombol manual. Bila POST pertama
        // sebenarnya tercatat tetapi responsnya hilang, retry dengan
        // token yang sama tidak mencatat cetakan fisik yang sama dua
        // kali. Token opsional (klien lama tanpa token tetap jalan
        // seperti sebelumnya), tetapi bila dikirim bentuknya wajib
        // sah — token rusak ditolak fail-closed, bukan diam-diam
        // diperlakukan tanpa idempotensi. Yang disimpan di audit
        // hanya hash token, bukan tokennya. Hunt 31 B-r04: detail
        // audit ikut menulis "(ID laporan <id>, status ...)" yang
        // terbaca manusia supaya bukti token tetap bisa dicocokkan
        // ke laporan ini SESUDAH laporannya terhapus
        // (tracking_code tidak lagi bisa dibaca), dan token yang
        // sama pada laporan lain tetap bukan retry laporan ini.
        // Baris audit lama tanpa ID laporan tetap dikenali selama
        // laporannya masih ada (cocok tracking_code + penanda).
        $tokenPercobaan = request()->input('token_percobaan_cetak');
        if ($tokenPercobaan !== null
            && ! (is_string($tokenPercobaan) && preg_match('/^[A-Za-z0-9-]{16,64}$/', $tokenPercobaan) === 1)) {
            return response()->json(['ok' => false, 'pesan' => 'Token percobaan cetak tidak sah — tidak ada catatan cetak dibuat.'], 422);
        }
        $penandaToken = $tokenPercobaan !== null
            ? '[percobaan-cetak:'.hash('sha256', $tokenPercobaan).']'
            : null;
        $adminId = auth('admin')->id();

        // Cek token + tulis audit di dalam satu transaksi berkunci
        // baris laporan (pola destroyReport): dua retry bersamaan
        // dengan token yang sama tidak bisa sama-sama lolos cek lalu
        // mencatat dua kali. Kegagalan tulis audit di dalam transaksi
        // melempar (AdminAuditLog::catat) — tidak ada sukses palsu.
        $hasil = ImmediateTransaction::run(function () use ($reportId, $penandaToken, $adminId) {
            $segar = Report::whereKey($reportId)->lockForUpdate()->first();

            // Hunt 31 B-r04: cek token idempoten SEBELUM cek laporan
            // hilang — retry yang sebenarnya sudah tercatat dijawab
            // sukses sudah_tercatat dari baris auditnya, walau
            // laporan sudah terhapus atau statusnya berubah sesudah
            // pencatatan pertama. Bukan error, bukan baris kedua.
            if ($penandaToken !== null && AdminAuditLog::where('aksi', 'cetak_surat_pengantar')
                ->where('admin_id', $adminId)
                ->where(function ($q) use ($penandaToken, $reportId, $segar) {
                    // Format baru: ID laporan + penanda token.
                    // Koma sesudah id mencegah id 12 cocok ke 123.
                    $q->where('detail', 'like', '%ID laporan '.$reportId.',%'.$penandaToken.'%');
                    if ($segar !== null) {
                        // Format lama (sebelum Hunt 31): tracking_code
                        // + penanda, hanya bisa dinilai selagi
                        // laporannya masih ada.
                        $q->orWhere('detail', 'like', '%'.$segar->tracking_code.'%'.$penandaToken.'%');
                    }
                })
                ->exists()) {
                return ['ok' => true, 'kode' => 200, 'cetak_ulang' => true, 'sudah_tercatat' => true];
            }

            if ($segar === null) {
                return ['ok' => false, 'kode' => 422, 'pesan' => 'Laporan sudah tidak ada — tidak ada catatan cetak dibuat.'];
            }

            if ($segar->isDemoEfektif()) {
                return ['ok' => false, 'kode' => 422, 'pesan' => 'Surat pengantar tidak bisa dibuat untuk laporan demo.'];
            }

            if (! in_array($segar->status, [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI], true)) {
                return ['ok' => false, 'kode' => 422, 'pesan' => 'Surat pengantar hanya bisa dicetak untuk laporan yang sudah diteruskan.'];
            }

            $nomorSurat = 'SP-LC/'.$segar->public_id.'/'.$segar->created_at->format('m/Y');
            $cetakUlang = AdminAuditLog::where('aksi', 'cetak_surat_pengantar')
                ->where('detail', 'like', '%'.$segar->tracking_code.'%')
                ->exists();
            // Hunt 29 A-r09: flag konfirmasi bukan bukti dialog —
            // redaksi jujur "admin menyatakan", bukan klaim
            // verifikasi sistem.
            AdminAuditLog::catat($adminId, 'cetak_surat_pengantar',
                'Admin menyatakan surat tercetak/tersimpan PDF sesudah dialog cetak (pernyataan admin, bukan verifikasi sistem): surat '
                .$nomorSurat.' laporan '.$segar->tracking_code
                .' (ID laporan '.$segar->id.', status '.(Report::statusLabels()[$segar->status] ?? $segar->status).')'
                .($cetakUlang ? ' — pencatatan cetak pernah ada sebelumnya' : '')
                .($penandaToken !== null ? ' '.$penandaToken : ''));

            return ['ok' => true, 'kode' => 200, 'cetak_ulang' => $cetakUlang, 'sudah_tercatat' => false];
        });

        $kodeHttp = $hasil['kode'];
        unset($hasil['kode']);

        return response()->json($hasil, $kodeHttp);
    }

    /** Pengaturan admin (menu pengaturan). */
    public function settings()
    {
        return view('admin.settings', [
            'admin' => auth('admin')->user(),
            'badgeBaru' => $this->badgeAntrean(),
            'accentColor' => Setting::accentColor(),
            'accentPresets' => Setting::accentPresets(),
            'glassFrost' => Setting::glassFrost(),
            // ZIP #123: ambang peringatan pola dashboard.
            'polaAmbang' => PeringatanPola::ambang(),
            'polaHari' => PeringatanPola::hari(),
            'gantiEmailMenit' => self::GANTI_EMAIL_TAUTAN_MENIT,
            // Hunt 29 C-r7: kuota permintaan ganti email untuk hint
            // Pengaturan — angka dari konstanta penegakannya.
            'gantiEmailKuotaMaks' => self::GANTI_EMAIL_KUOTA_MAKS,
            'gantiEmailKuotaJendela' => self::frasaJendelaKuota(self::GANTI_EMAIL_KUOTA_DETIK),
            // ZIP #135: status mode Agen AI di Pengaturan — kunci ada
            // atau tidak, tanpa menampilkan kunci.
            'adaKunciGemini' => trim((string) config('services.gemini.key')) !== '',
        ]);
    }

    /** Unggah/ganti foto profil admin sendiri. Validasi + pembersihan sama ketatnya dengan
     * foto laporan (PhotoStorage: isi file diperiksa, encode ulang GD, EXIF hilang, maks
     * 5 MB). */
    public function updateProfilePhoto(Request $request)
    {
        $request->validate([
            'photo' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
        ], [
            'photo.required' => 'Pilih foto profil terlebih dahulu.',
            'photo.file' => 'Foto harus berupa file gambar yang valid.',
            'photo.max' => 'Ukuran foto maksimal 5 MB.',
            'photo.mimes' => 'Foto harus berformat JPG, PNG, atau WebP.',
        ]);

        $pathBaru = $this->photoStorage->storeCleanProfilePhoto($request->file('photo'));

        if ($pathBaru === null) {
            return back()
                ->withErrors(['photo' => 'Foto tidak dapat diproses. Pastikan file adalah gambar yang valid.'])
                ->withInput();
        }

        $admin = $request->user('admin');
        $pathLama = $admin->photo_path;

        try {
            $diganti = ImmediateTransaction::run(function () use ($admin, $pathBaru, $pathLama) {
                $segar = User::whereKey($admin->id)->lockForUpdate()->firstOrFail();

                // Race ganti foto bersamaan: path segar sudah beda dari saat request
                // masuk — tolak rapi (file baru dihapus pemanggil supaya tidak yatim).
                if ($segar->photo_path !== $pathLama) {
                    return false;
                }

                // 'photo_path' tidak ada di $fillable — assignment langsung.
                $segar->photo_path = $pathBaru;
                $segar->save();

                AdminAuditLog::catat($segar->id, 'ubah_foto_profil_admin', 'Foto profil diganti');

                return true;
            });
        } catch (\Throwable $e) {
            $this->photoStorage->hapus($pathBaru);

            throw $e;
        }

        if (! $diganti) {
            $this->photoStorage->hapus($pathBaru);

            return back()->with('error', 'Foto profil sudah berubah — muat ulang halaman dan coba lagi.');
        }

        // Foto lama dibersihkan sesudah foto baru resmi tersimpan.
        if (is_string($pathLama) && $pathLama !== $pathBaru) {
            $this->photoStorage->hapus($pathLama);
        }

        return back()->with('success', 'Foto profil berhasil diperbarui.');
    }

    /** Sajikan foto profil admin yang sedang login — hanya milik sendiri, tidak ada
     * parameter id, jadi tidak ada jalan melihat foto staf lain lewat route ini. */
    public function showProfilePhoto(Request $request)
    {
        $admin = $request->user('admin');

        if ($admin === null || ! $admin->punyaFotoProfil()) {
            abort(404);
        }

        return $this->sajikanFotoProfil($request, $admin);
    }

    /** Foto profil staf lain hanya untuk Admin Utama di Kelola Admin (route di grup
     * super-admin + cek lapis kedua di sini). */
    public function showStaffPhoto(Request $request, User $user)
    {
        if ($tolak = $this->tolakBukanAdminUtama()) {
            return $tolak;
        }

        if (! $user->isAdmin() || ! $user->punyaFotoProfil()) {
            abort(404);
        }

        return $this->sajikanFotoProfil($request, $user);
    }

    /** Hapus foto profil sendiri — kembali ke placeholder inisial/avatar bawaan. Baris
     * segar dibaca di dalam transaksi + audit; file dibersihkan sesudahnya. Belum ada
     * foto = sukses idempoten (sudah placeholder). */
    public function destroyProfilePhoto(Request $request)
    {
        $admin = $request->user('admin');
        $pathLama = null;

        ImmediateTransaction::run(function () use ($admin, &$pathLama) {
            $segar = User::whereKey($admin->id)->lockForUpdate()->firstOrFail();
            $pathLama = $segar->photo_path;

            if ($pathLama === null) {
                return;
            }

            $segar->photo_path = null;
            $segar->save();

            AdminAuditLog::catat($segar->id, 'hapus_foto_profil_admin', 'Foto profil dihapus');
        });

        $this->photoStorage->hapus($pathLama);

        return back()->with('success', 'Foto profil berhasil dihapus.');
    }

    /** Sajikan satu file foto profil dari disk privat (ETag + cache privat). */
    private function sajikanFotoProfil(Request $request, User $admin)
    {

        $pathAbsolut = Storage::disk('foto')->path($admin->photo_path);
        $etag = '"'.sha1($admin->photo_path.'|'.@filemtime($pathAbsolut).'|'.@filesize($pathAbsolut)).'"';

        $headers = [
            'Content-Type' => match (strtolower(pathinfo($admin->photo_path, PATHINFO_EXTENSION))) {
                'png' => 'image/png',
                'webp' => 'image/webp',
                default => 'image/jpeg',
            },
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'ETag' => $etag,
        ];

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        return response()->file($pathAbsolut, $headers);
    }

    /** Ubah nama tampil admin sendiri. Tercatat di audit log (ubah_nama_admin, nama lama →
     * nama baru). */
    public function updateName(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100', "regex:/^[\\p{L}][\\p{L}\\s.'-]*$/u"],
        ], [
            'name.required' => 'Nama wajib diisi.',
            'name.min' => 'Nama minimal 2 karakter.',
            'name.max' => 'Nama maksimal 100 karakter.',
            'name.regex' => 'Nama hanya boleh berisi huruf, spasi, titik, tanda hubung, dan apostrof.',
        ]);

        $admin = $request->user('admin');
        $namaBaru = trim(preg_replace('/\s+/u', ' ', $validated['name']));
        $namaLama = $admin->name;

        if ($namaBaru === $namaLama) {
            return back()->with('success', 'Nama tidak berubah.');
        }

        // Nama tidak boleh sama persis (kapital/spasi diabaikan) dengan staf dasbor lain
        // mana pun, dua arah — termasuk Admin Utama memakai nama staf.
        if ($pesanNama = $this->errorNamaStafDuplikat($namaBaru, $admin)) {
            throw ValidationException::withMessages(['name' => $pesanNama]);
        }

        // Simpan + audit dalam satu ImmediateTransaction (pola) — audit yang gagal tidak
        // lagi hilang diam-diam sesudah nama tersimpan. Duplikat dicek ulang atas baris
        // segar di dalam transaksi (race dua staf mengganti nama bersamaan).
        $hasilNama = $this->denganKunciNamaStaf(fn () => ImmediateTransaction::run(function () use ($admin, $namaBaru) {
            $segar = User::whereKey($admin->id)->lockForUpdate()->firstOrFail();

            if ($this->errorNamaStafDuplikat($namaBaru, $segar) !== null) {
                return 'duplikat';
            }

            $namaLamaSegar = $segar->name;
            $segar->name = $namaBaru;
            $segar->save();

            AdminAuditLog::catat($segar->id, 'ubah_nama_admin', $namaLamaSegar.' → '.$namaBaru);

            return 'ok';
        }));

        if ($hasilNama === 'duplikat') {
            throw ValidationException::withMessages([
                'name' => $this->errorNamaStafDuplikat($namaBaru, $admin) ?? 'Nama itu sudah dipakai staf lain — pakai nama lain.',
            ]);
        }

        $admin->name = $namaBaru; // sinkron instance auth sesi ini

        return back()->with('success', 'Nama berhasil diubah menjadi '.$namaBaru.'.');
    }

    /** Simpan warna aksen dashboard admin. Hanya hex #rrggbb yang sah; hijau hutan dasar
     * dashboard tetap, hanya aksen yang berubah. Hunt 30 B-r10/C-r01:
     * sesi halaman + nomor urut klik diteruskan ke
     * Setting::simpanWarnaAksen supaya request klik lama yang
     * commit belakangan ditolak server (409 + warna aktif),
     * bukan menimpa klik yang lebih baru. */
    public function updateAccentColor(Request $request)
    {
        $validated = $request->validate([
            'accent_color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sesi_aksen' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'urutan_aksen' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ], [
            'accent_color.required' => 'Warna aksen wajib dipilih.',
            'accent_color.regex' => 'Warna aksen harus berupa kode warna hex yang sah, contoh #1B4332.',
        ]);

        // Simpan + audit satu transaksi (pola updateName).
        $hasil = ImmediateTransaction::run(function () use ($request, $validated) {
            $hasil = Setting::simpanWarnaAksen(
                $validated['accent_color'],
                $validated['sesi_aksen'] ?? null,
                isset($validated['urutan_aksen']) ? (int) $validated['urutan_aksen'] : null,
            );

            if ($hasil['audit']) {
                AdminAuditLog::catat($request->user('admin')->id, 'ubah_warna_aksen', $validated['accent_color']);
            }

            return $hasil;
        });

        if (! $hasil['diterima']) {
            if ($request->ajax() || $request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'accent_color' => $hasil['warna_aktif'],
                    'pesan' => 'Warna aksen yang lebih baru sudah tersimpan; permintaan lama ini diabaikan.',
                ], 409);
            }

            return back()->with('error', 'Warna aksen yang lebih baru sudah tersimpan ('.$hasil['warna_aktif'].'); permintaan lama ini diabaikan supaya tidak menimpanya.');
        }

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['ok' => true, 'accent_color' => $hasil['warna_aktif']]);
        }

        // Hunt 32 B32-r03: simpan warna yang sama persis dengan
        // aktif diterima idempoten (audit=false, penanda tidak
        // bergerak) — flash-nya jujur menyebut tidak ada
        // perubahan, bukan mengklaim warna baru tersimpan.
        return back()->with('success', $hasil['audit']
            ? 'Warna aksen dashboard berhasil diubah.'
            : 'Warna aksen sudah '.$hasil['warna_aktif'].' — tidak ada perubahan.');
    }

    /** Simpan glass frost panel kaca dashboard admin (0–100). Tabel settings key-value
     * sudah cukup — tidak perlu migrasi baru. */
    public function updateGlassFrost(Request $request)
    {
        $validated = $request->validate([
            'glass_frost' => ['required', 'integer', 'min:0', 'max:100'],
        ], [
            'glass_frost.required' => 'Glass frost wajib diisi.',
            'glass_frost.integer' => 'Glass frost harus berupa angka bulat.',
            'glass_frost.min' => 'Glass frost paling kecil 0.',
            'glass_frost.max' => 'Glass frost paling besar 100.',
        ]);

        // Simpan + audit satu transaksi (pola updateName).
        ImmediateTransaction::run(function () use ($request, $validated) {
            Setting::set(Setting::GLASS_FROST_KEY, (string) $validated['glass_frost']);

            AdminAuditLog::catat($request->user('admin')->id, 'ubah_glass_frost', (string) $validated['glass_frost']);
        });

        return back()->with('success', 'Glass frost dashboard berhasil diubah.');
    }

    /** ZIP #123: atur ambang peringatan pola dashboard (minimal
     * berapa laporan kategori+wilayah yang sama dalam berapa hari
     * sebelum peringatan muncul). Route dibatasi peran
     * pengaturan.situs. Hanya mengubah ambang tampilan peringatan
     * — tidak mengubah status laporan apa pun. */
    public function updatePeringatanPola(Request $request)
    {
        $validated = $request->validate([
            'pola_ambang' => ['required', 'integer', 'min:'.PeringatanPola::AMBANG_MIN, 'max:'.PeringatanPola::AMBANG_MAKS],
            'pola_hari' => ['required', 'integer', 'min:'.PeringatanPola::HARI_MIN, 'max:'.PeringatanPola::HARI_MAKS],
        ], [
            'pola_ambang.required' => 'Ambang jumlah laporan wajib diisi.',
            'pola_ambang.integer' => 'Ambang jumlah laporan harus berupa angka bulat.',
            'pola_ambang.min' => 'Ambang jumlah laporan paling kecil '.PeringatanPola::AMBANG_MIN.'.',
            'pola_ambang.max' => 'Ambang jumlah laporan paling besar '.PeringatanPola::AMBANG_MAKS.'.',
            'pola_hari.required' => 'Rentang hari wajib diisi.',
            'pola_hari.integer' => 'Rentang hari harus berupa angka bulat.',
            'pola_hari.min' => 'Rentang hari paling kecil '.PeringatanPola::HARI_MIN.' hari.',
            'pola_hari.max' => 'Rentang hari paling besar '.PeringatanPola::HARI_MAKS.' hari.',
        ]);

        // Simpan + audit satu transaksi (pola updateGlassFrost).
        ImmediateTransaction::run(function () use ($request, $validated) {
            Setting::set(PeringatanPola::AMBANG_KEY, (string) $validated['pola_ambang']);
            Setting::set(PeringatanPola::HARI_KEY, (string) $validated['pola_hari']);

            AdminAuditLog::catat($request->user('admin')->id, 'ubah_peringatan_pola',
                'Ambang '.$validated['pola_ambang'].' laporan dalam '.$validated['pola_hari'].' hari');
        });

        return back()->with('success', 'Ambang peringatan pola berhasil diubah.');
    }

    /** Lockout konfirmasi kata sandi per akun admin: 5 kegagalan
     * tercatat dalam jendela 15 menit (dari kegagalan tercatat
     * pertama, dari IP mana pun) mengunci SEMUA form konfirmasi kata
     * sandi akun itu sampai jendela berakhir — kuncinya bersama,
     * bukan per aksi (Hunt 26 C-r05: pesan/audit tidak lagi menyebut
     * aksi spesifik seolah hanya aksi itu yang dikunci). */
    private const GANTI_SANDI_MAX_ATTEMPTS = 5;

    private const GANTI_SANDI_DECAY_SECONDS = 900; // 15 menit

    /** Reservasi pending yang lebih tua dari ini dianggap basi
     * (request-nya mati di tengah) dan dibuang saat reservasi
     * berikutnya — bcrypt + validasi jauh di bawah batas ini. */
    private const KONFIRMASI_PENDING_MAKS_DETIK = 120;

    /** Hunt 29 A-r05/B-r07: tombstone generasi+bersih_pada bertahan
     * 24 jam walau state kosong — kegagalan yang request-nya
     * menggantung sangat lama sesudah pembersihan sah/reset jendela
     * tetap dikenali basi, bukan membuka jendela lockout baru. */
    private const KONFIRMASI_TOMBSTONE_DETIK = 86400; // 24 jam

    /** Throttle route per IP saja tidak cukup — sesi curian dari banyak IP tetap bisa
     * menebak kata sandi tanpa henti (oracle tebakan). Nama aksi tetap dicatat di audit
     * kegagalan beruntun. Satu kunci state per akun untuk semua aksi. */
    private function kunciLockoutKonfirmasi(string $aksi = ''): string
    {
        return 'konfirmasi-sandi:'.auth('admin')->id();
    }

    /** State lockout konfirmasi di Cache (di bawah Cache::lock yang
     * sama untuk semua mutasi): {gagal: int, pending: {token:
     * timestamp}, jendela_selesai: ?timestamp}. Hunt 26 B-r1:
     * pelepasan/pembersihan terikat token reservasi pemiliknya —
     * keberhasilan/pelepasan sah tidak lagi menghapus kegagalan
     * paralel milik request lain. Nilai lama non-array (penghitung
     * RateLimiter pra-Hunt 26) diperlakukan state kosong.
     * Normalisasi: pending basi (>120 detik) dibuang; jendela gagal
     * yang sudah lewat mereset gagal + jendela.
     *
     * @return array{gagal: int, pending: array<string, int>, jendela_selesai: ?int} */
    private function bacaStateKonfirmasi(): array
    {
        $state = Cache::get($this->kunciLockoutKonfirmasi());
        $sekarang = now()->timestamp;

        $gagal = is_array($state) && is_int($state['gagal'] ?? null) ? max(0, $state['gagal']) : 0;
        $jendelaSelesai = is_array($state) && is_int($state['jendela_selesai'] ?? null)
            ? $state['jendela_selesai']
            : null;
        $pending = [];

        if (is_array($state) && is_array($state['pending'] ?? null)) {
            foreach ($state['pending'] as $token => $stempel) {
                if (is_string($token) && is_int($stempel)
                    && $stempel >= $sekarang - self::KONFIRMASI_PENDING_MAKS_DETIK) {
                    // Hunt 27 A-r01/B-r2: stempel masa depan (jam
                    // server mundur/NTP melompat sesudah reservasi)
                    // dinormalkan ke sekarang — slot tetap terhitung
                    // (tidak jadi celah), tetapi basi maks. 120 detik
                    // dari sekarang, bukan menunggu waktu mengejar
                    // stempel masa depan itu.
                    $pending[$token] = min($stempel, $sekarang);
                }
            }
        }

        // Jendela gagal yang ujungnya jauh di masa depan (jam
        // mundur yang sama) dibatasi satu jendela penuh dari
        // sekarang — pesan tunggu tidak melebih-lebihkan.
        if ($jendelaSelesai !== null) {
            $jendelaSelesai = min($jendelaSelesai, $sekarang + self::GANTI_SANDI_DECAY_SECONDS);
        }

        $generasi = is_array($state) && is_int($state['generasi'] ?? null) ? max(0, $state['generasi']) : 0;
        // Hunt 29 A-r05/B-r07: bersih_pada kini cap MILIDETIK (token
        // reservasi juga milidetik — reservasi sesudah pembersihan sah
        // pada detik yang sama tidak lagi ikut terabaikan). Nilai lama
        // beresolusi detik (< 1e11) dinaikkan ke milidetik. Stempel
        // masa depan (jam server melompat maju lalu mundur) di-clamp
        // ke sekarang seperti pending — kegagalan sah sesudahnya tidak
        // ikut terabaikan dan stempel masa depan tidak awet.
        $bersihPada = is_array($state) && is_int($state['bersih_pada'] ?? null) ? $state['bersih_pada'] : null;
        if ($bersihPada !== null) {
            if ($bersihPada < 100_000_000_000) {
                $bersihPada *= 1000;
            }
            $bersihPada = min($bersihPada, (int) (microtime(true) * 1000));
        }

        if ($jendelaSelesai !== null && $sekarang >= $jendelaSelesai) {
            $gagal = 0;
            // Hunt 29 A-r05: reset jendela juga meninggalkan cap
            // bersih_pada (akhir jendela) supaya tombstone generasi
            // punya titik umur 24 jam yang jelas.
            $bersihPada = max($bersihPada ?? 0, $jendelaSelesai * 1000);
            $jendelaSelesai = null;
            // Hunt 28 B-r01: reset jendela menaikkan generasi —
            // kegagalan basi dari generasi lama tidak membuka
            // jendela baru.
            $generasi++;
        }

        return ['gagal' => $gagal, 'pending' => $pending, 'jendela_selesai' => $jendelaSelesai, 'generasi' => $generasi, 'bersih_pada' => $bersihPada];
    }

    /** Simpan state lockout. TTL cache hanya pagar luar — kedaluwarsa
     * logis ditegakkan normalisasi bacaStateKonfirmasi().
     * Hunt 29 A-r05/B-r07: kunci HANYA dihapus bila state kosong DAN
     * belum pernah ada generasi/pembersihan yang perlu diingat
     * (generasi 0 + bersih_pada null/sudah lewat 24 jam). Selain itu
     * tombstone generasi+bersih_pada dipertahankan 24 jam walau state
     * kosong — TTL put juga 24 jam supaya state non-kosong yang
     * jendelanya berakhir tidak kehilangan tombstone di tengah jalan. */
    private function simpanStateKonfirmasi(array $state): void
    {
        $kosong = $state['gagal'] === 0 && $state['pending'] === [] && $state['jendela_selesai'] === null;
        $bersihPada = $state['bersih_pada'] ?? null;
        $bersihBaru = $bersihPada !== null
            && $bersihPada >= (int) (microtime(true) * 1000) - self::KONFIRMASI_TOMBSTONE_DETIK * 1000;

        if ($kosong && ($state['generasi'] ?? 0) === 0 && ! $bersihBaru) {
            Cache::forget($this->kunciLockoutKonfirmasi());

            return;
        }

        $ttl = (($state['generasi'] ?? 0) > 0 || $bersihPada !== null)
            ? self::KONFIRMASI_TOMBSTONE_DETIK
            : self::GANTI_SANDI_DECAY_SECONDS + self::KONFIRMASI_PENDING_MAKS_DETIK + 60;

        Cache::put($this->kunciLockoutKonfirmasi(), $state, $ttl);
    }

    /** Pesan lockout generik untuk semua jalur konfirmasi (Hunt 26
     * C-r05): kuncinya bersama semua form akun ini.
     *
     * Hunt 27 A-r01/B-r2/C-r03: pesan + waktu tunggu jujur soal
     * penyebab anggaran penuh. Klaim "yang gagal" + tunggu sampai
     * akhir jendela HANYA bila kegagalan tercatat memang mencapai
     * batas. Bila anggaran penuh campuran gagal+pending (atau
     * pending saja), slot bebas begitu cukup banyak reservasi
     * pending selesai/basi — waktu tunggu dihitung dari pending
     * yang membebaskan slot, bukan akhir jendela 15 menit. */
    private function pesanLockoutKonfirmasi(array $state): string
    {
        $sekarang = now()->timestamp;

        if ($state['gagal'] >= self::GANTI_SANDI_MAX_ATTEMPTS) {
            $sisaDetik = $state['jendela_selesai'] !== null
                ? max(0, $state['jendela_selesai'] - $sekarang)
                : self::GANTI_SANDI_DECAY_SECONDS;
            $menit = max(1, (int) ceil($sisaDetik / 60));

            return 'Terlalu banyak percobaan konfirmasi kata sandi yang gagal, termasuk kemungkinan dari form konfirmasi lain pada akun ini. Coba lagi setelah ±'.$menit.' menit.';
        }

        // Slot bebas saat pending ke-(gagal + jumlah pending -
        // batas + 1) tertua selesai/basi.
        $stempelPending = array_values($state['pending']);
        sort($stempelPending);
        $indeksBebas = max(0, $state['gagal'] + count($stempelPending) - self::GANTI_SANDI_MAX_ATTEMPTS);
        $bebasPada = ($stempelPending[$indeksBebas] ?? $sekarang) + self::KONFIRMASI_PENDING_MAKS_DETIK;
        $sisaDetik = max(0, $bebasPada - $sekarang);

        $tunggu = $sisaDetik <= 60
            ? 'coba lagi sebentar lagi (kurang dari ±1 menit)'
            : 'coba lagi setelah ±'.max(1, (int) ceil($sisaDetik / 60)).' menit';

        return 'Terlalu banyak percobaan konfirmasi kata sandi bersamaan pada akun ini, termasuk kemungkinan dari form konfirmasi lain yang sedang diproses — '.$tunggu.'.';
    }

    /** Mutasi state lockout di bawah Cache::lock per akun, dengan
     * retry terbatas bila lock sibuk (Hunt 27 A-r02/B-r2):
     * kegagalan/pelepasan/pembersihan tidak langsung hilang hanya
     * karena satu percobaan lock timeout. Mengembalikan true bila
     * mutasi berjalan. Pembersihan sesudah kata sandi benar memakai
     * retry lebih banyak (Hunt 30 A-r10). */
    private function mutasiStateKonfirmasi(callable $mutasi, int $percobaanMaks = 3): bool
    {
        for ($percobaan = 1; $percobaan <= $percobaanMaks; $percobaan++) {
            try {
                Cache::lock('konfirmasi-sandi-kunci:'.auth('admin')->id(), 10)
                    ->block($percobaan === 1 ? 5 : 1, $mutasi);

                return true;
            } catch (LockTimeoutException) {
                // Coba lagi — pemegang lock lain biasanya selesai
                // dalam hitungan milidetik (mutasi cache saja).
            } catch (\Throwable $e) {
                // Hunt 28 B-r01: exception mutasi/audit tidak boleh
                // menelan exception asal pemanggil (mis. pesan kata
                // sandi salah berubah 500).
                Log::warning('Mutasi state lockout konfirmasi gagal', ['jenis' => class_basename($e)]);

                return false;
            }
        }

        return false;
    }

    /** Hunt 25 A-S1 + Hunt 26 B-r1: reservasi slot konfirmasi kata
     * sandi SEBELUM bcrypt, atomik di bawah Cache::lock per akun.
     * Gelombang request paralel tidak lagi semuanya lolos cek "belum
     * 5 gagal" sebelum kegagalan pertama tercatat: gagal tercatat +
     * reservasi pending yang masih hidup sama-sama mengonsumsi
     * anggaran. Mengembalikan token reservasi pemiliknya — token
     * itu yang diteruskan ke catatGagal/lepaskan/bersihkan supaya
     * penyelesaian satu request tidak menyentuh slot request lain. */
    private function reservasiSlotKonfirmasi(string $aksi): string
    {
        try {
            return Cache::lock('konfirmasi-sandi-kunci:'.auth('admin')->id(), 10)->block(5, function () {
                $state = $this->bacaStateKonfirmasi();

                if ($state['gagal'] + count($state['pending']) >= self::GANTI_SANDI_MAX_ATTEMPTS) {
                    $this->simpanStateKonfirmasi($state);

                    throw ValidationException::withMessages([
                        'current_password' => $this->pesanLockoutKonfirmasi($state),
                    ]);
                }

                // Token membawa cap reservasi MILIDETIK + generasi
                // state (Hunt 28 A-r10/B-r01; milidetik Hunt 29
                // A-r05 — reservasi sesudah pembersihan sah pada
                // detik yang sama tidak ikut terabaikan).
                $token = Str::random(32).'.'.(int) (microtime(true) * 1000).'.'.($state['generasi'] ?? 0);
                $state['pending'][$token] = now()->timestamp;
                $this->simpanStateKonfirmasi($state);

                return $token;
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'current_password' => 'Konfirmasi kata sandi sedang diproses. Coba lagi sesaat lagi.',
            ]);
        }
    }

    /** Kata sandi salah/kosong: reservasi token ini berubah jadi
     * kegagalan tercatat. Hunt 27 A-r02/B-r2: token yang sudah
     * tidak ada di pending (reservasi basi >120 detik karena
     * validasi sangat lambat, atau state tereset jendela) TETAP
     * dihitung — token adalah bukti reservasi request ini, bukan
     * syarat umur; pemanggil hanya memanggil sekali per reservasi
     * jadi tidak ada hitung ganda. Jendela 900 detik dimulai dari
     * kegagalan tercatat pertama episode ini. Audit tepat saat
     * gagal mencapai batas. */
    private function catatGagalKonfirmasi(string $aksi, string $token): void
    {
        $capaiBatas = false;

        $berhasil = $this->mutasiStateKonfirmasi(function () use ($token, &$capaiBatas) {
            $state = $this->bacaStateKonfirmasi();

            $adaDiPending = isset($state['pending'][$token]);
            unset($state['pending'][$token]);

            if (! $adaDiPending) {
                // Token basi (sudah terbuang dari pending): abaikan
                // bila reservasi mendahului pembersihan sah terakhir
                // atau generasinya lama (jendela sudah reset) —
                // kegagalan lama tidak mengunci sesudah keberhasilan
                // sah / membuka jendela baru.
                $bagian = explode('.', $token);
                // Cap token milidetik (Hunt 29 A-r05); token lama
                // beresolusi detik (< 1e11) dinaikkan ke milidetik
                // supaya sebanding dengan bersih_pada.
                $padaReservasi = isset($bagian[1]) && ctype_digit($bagian[1]) ? (int) $bagian[1] : null;
                if ($padaReservasi !== null && $padaReservasi < 100_000_000_000) {
                    $padaReservasi *= 1000;
                }
                $generasiToken = isset($bagian[2]) && ctype_digit($bagian[2]) ? (int) $bagian[2] : null;
                // Hunt 30 B-r14: token yang jauh lebih tua dari umur
                // pending maksimum + masa tombstone (120 detik + 24
                // jam) adalah kegagalan purba yang request-nya
                // menggantung melewati kedaluwarsa tombstone —
                // sesudah kunci cache hilang state mulai lagi dari
                // generasi 0, dan token generasi 0 purba itu tidak
                // boleh ikut mengisi episode lockout baru. Kegagalan
                // basi yang lebih muda tetap terhitung (Hunt 27).
                $tokenPurba = $padaReservasi !== null
                    && $padaReservasi < (int) (microtime(true) * 1000)
                        - (self::KONFIRMASI_TOMBSTONE_DETIK + self::KONFIRMASI_PENDING_MAKS_DETIK) * 1000;
                if ($padaReservasi !== null
                    && ($tokenPurba
                        || (($state['bersih_pada'] ?? null) !== null && $state['bersih_pada'] >= $padaReservasi)
                        || ($generasiToken !== null && $generasiToken !== ($state['generasi'] ?? 0)))) {
                    $this->simpanStateKonfirmasi($state);

                    return;
                }
            }

            if ($state['gagal'] === 0) {
                $state['jendela_selesai'] = now()->timestamp + self::GANTI_SANDI_DECAY_SECONDS;
            }

            $sebelum = $state['gagal'];
            $state['gagal']++;
            $capaiBatas = $sebelum < self::GANTI_SANDI_MAX_ATTEMPTS
                && $state['gagal'] >= self::GANTI_SANDI_MAX_ATTEMPTS;
            $this->simpanStateKonfirmasi($state);
        });

        if (! $berhasil) {
            // Hunt 29 B-r08: kegagalan mutasi cache saat catat-gagal
            // TIDAK boleh senyap — tebakan tidak terhitung lockout,
            // jadi pemanggil menerima sinyal jelas "sistem sibuk"
            // (gagal-tertutup untuk percobaan ini, tanpa membocorkan
            // apa pun soal kata sandi) alih-alih pesan kata-sandi-salah
            // biasa yang menyembunyikan gangguan pencatatan.
            Log::warning('Catat gagal konfirmasi kata sandi gagal: mutasi cache/kunci sibuk sesudah retry', ['aksi' => $aksi]);

            throw ValidationException::withMessages([
                'current_password' => 'Sistem sedang sibuk mencatat percobaan konfirmasi kata sandi. Coba lagi sesaat lagi.',
            ]);
        }

        if ($capaiBatas) {
            try {
                AdminAuditLog::catat(
                (int) auth('admin')->id(),
                'konfirmasi_sandi_gagal_beruntun',
                    'Konfirmasi kata sandi akun ini gagal '.self::GANTI_SANDI_MAX_ATTEMPTS.' kali dalam jendela 15 menit (aksi terakhir: '.$aksi.') — semua konfirmasi kata sandi akun ini dikunci sampai jendela berakhir (±15 menit dari kegagalan pertama), bukan hanya aksi tersebut.'
                );
            } catch (\Throwable $e) {
                Log::warning('Audit lockout konfirmasi gagal dicatat', ['jenis' => class_basename($e), 'aksi' => $aksi]);
            }
        }
    }

    /** Kata sandi benar tetapi field lain gagal validasi — atau
     * exception non-validasi di tengah validasi (Hunt 27
     * A-r02/B-r2): lepaskan HANYA reservasi token ini supaya
     * kegagalan field lain/error server tidak mengisi lockout
     * 120 detik — kegagalan/reservasi paralel tidak tersentuh
     * (Hunt 26 B-r1). */
    private function lepaskanSlotKonfirmasi(string $aksi, string $token): void
    {
        $berhasil = $this->mutasiStateKonfirmasi(function () use ($token) {
            $state = $this->bacaStateKonfirmasi();
            unset($state['pending'][$token]);
            $this->simpanStateKonfirmasi($state);
        });

        if (! $berhasil) {
            // Reservasi pending basi sendiri sesudah 120 detik.
            Log::warning('Kembalikan slot konfirmasi kata sandi gagal: kunci sibuk sesudah retry', ['aksi' => $aksi]);
        }
    }

    /** Validasi lolos (kata sandi benar): hapus reservasi token ini +
     * reset kegagalan tercatat dan jendelanya. Kegagalan paralel yang
     * masih pending TETAP ada dan terhitung saat mereka selesai
     * gagal — keberhasilan sah tidak menghapusnya (Hunt 26 B-r1).
     * Hunt 30 A-r10: kegagalan mutasi cache TIDAK lagi senyap —
     * samakan dengan catat-gagal (Hunt 29 B-r08): retry lebih lama
     * khusus pembersihan, lalu sinyal "sistem sibuk" ke pemanggil
     * SEBELUM aksi dijalankan (semua pemanggil memanggil ini sesudah
     * validasi, sebelum aksinya), jadi admin sah tidak diam-diam
     * tetap terkunci pada konfirmasi berikutnya tanpa pesan. */
    private function bersihkanLockoutKonfirmasi(string $aksi, string $token): void
    {
        $berhasil = $this->mutasiStateKonfirmasi(function () use ($token) {
            $state = $this->bacaStateKonfirmasi();
            unset($state['pending'][$token]);
            $state['gagal'] = 0;
            $state['jendela_selesai'] = null;
            $state['generasi'] = ($state['generasi'] ?? 0) + 1;
            // Cap milidetik (Hunt 29 A-r05) — sebanding token reservasi.
            $state['bersih_pada'] = (int) (microtime(true) * 1000);
            $this->simpanStateKonfirmasi($state);
        }, 5);

        if (! $berhasil) {
            // Jangan paksa hapus state di luar lock — itu menghapus
            // reservasi paralel (kelas bug Hunt 26 B-r1). State
            // kedaluwarsa sendiri di akhir jendela, tetapi pemanggil
            // menerima sinyal jelas dan aksinya belum dijalankan —
            // admin diminta mencoba konfirmasi lagi, bukan dibiarkan
            // mengira lockout sudah tereset.
            Log::warning('Bersihkan lockout konfirmasi kata sandi gagal: mutasi cache/kunci sibuk sesudah retry', ['aksi' => $aksi]);

            throw ValidationException::withMessages([
                'current_password' => 'Sistem sedang sibuk mereset catatan percobaan konfirmasi kata sandi, jadi permintaan ini belum dijalankan. Coba lagi sesaat lagi.',
            ]);
        }
    }

    /** Validasi konfirmasi kata sandi admin (current_password guard admin) +
     * reservasi slot lockout per akun di atas. */
    private function validasiKonfirmasiKataSandi(Request $request, string $aksi, string $pesanWajib, string $pesanSalah): void
    {
        $token = $this->reservasiSlotKonfirmasi($aksi);

        try {
            $request->validate([
                'current_password' => ['required', 'string', 'current_password:admin'],
            ], [
                'current_password.required' => $pesanWajib,
                'current_password.current_password' => $pesanSalah,
            ]);
        } catch (ValidationException $e) {
            if (isset($e->errors()['current_password'])) {
                $this->catatGagalKonfirmasi($aksi, $token);
            } else {
                $this->lepaskanSlotKonfirmasi($aksi, $token);
            }

            throw $e;
        } catch (\Throwable $e) {
            // Hunt 27 A-r02/B-r2: error non-validasi (mis. DB
            // tersendat) tidak meninggalkan reservasi yatim yang
            // mengunci form sah sampai 120 detik.
            $this->lepaskanSlotKonfirmasi($aksi, $token);

            throw $e;
        }

        $this->bersihkanLockoutKonfirmasi($aksi, $token);
    }

    /** Masa berlaku tautan konfirmasi ganti email admin (menit) — tautan bertanda tangan
     * ke alamat baru hanya hidup 60 menit; sesudah itu (atau sesudah dipakai sekali)
     * admin harus meminta ganti email lagi. */
    private const GANTI_EMAIL_TAUTAN_MENIT = 60;

    /** Hunt 28 A-r04 + Hunt 29 A-r06/B-r10/C-r7: kuota permintaan
     * ganti email per akun — slot di-hit SEBELUM kirim, jadi percobaan
     * yang gagal terkirim ikut terhitung (anti bakar kuota SMTP);
     * redaksi pesan + hint menyebut "permintaan", bukan "dikirim". */
    private const GANTI_EMAIL_KUOTA_MAKS = 3;

    private const GANTI_EMAIL_KUOTA_DETIK = 600; // 10 menit

    /** Hunt 31 B-r07: batas kasar target teraudit penolakan kuota
     * ganti email per akun+jenis per jendela — dedup per target
     * (Hunt 30) tanpa batas ini membuka banjir baris audit + entri
     * cache dedup dari ribuan alamat tujuan berbeda. */
    private const GANTI_EMAIL_AUDIT_PENOLAKAN_MAKS_TARGET = 10;

    /** Audit penolakan kuota/sibuk ganti email terdedup (Hunt 29
     * A-r06/B-r10, pola audit penolakan analisis): satu baris per
     * akun+jenis+email tujuan per jendela dedup (Hunt 30 A-r08/B-r12:
     * kunci lama per akun+jenis saja menelan penolakan ke alamat
     * tujuan berbeda — pola mencoba banyak alamat saat kuota habis
     * tidak terlihat utuh di Riwayat Audit; tujuan masuk sebagai
     * hash ternormalisasi, bukan alamat polos di cache).
     * Hunt 31 B-r07: himpunan hash target teraudit disimpan dalam
     * SATU entri cache per akun+jenis (maks.
     * GANTI_EMAIL_AUDIT_PENOLAKAN_MAKS_TARGET hash) — target berbeda
     * ke-11 dan seterusnya dalam jendela yang sama tidak menambah
     * baris audit per alamat maupun entri cache; cukup satu baris
     * ringkasan saat batas pertama kali terlampaui.
     * Hunt 32 B32-r08: lock hanya memegang baca/putus + tulis tanda
     * dedup (operasi cache singkat, block maks. 0,5 detik
     * fail-soft), BUKAN tulis audit DB — banjir penolakan tidak
     * lagi terserialisasi menunggu lock sampai 2 detik. Tanda
     * dedup (hash target / ringkasan) ditulis SESUDAH audit
     * berhasil tercatat: proses mati atau audit gagal di tengah
     * tidak meninggalkan tanda yang menelan penolakan berikutnya
     * tanpa jejak (paling jauh duplikat baris audit). Alamat tujuan
     * di cache tetap hanya hash. Seluruhnya fail-soft — kegagalan
     * cache/lock/audit tidak mengubah respons penolakan jadi 500. */
    private function auditPenolakanKuotaGantiEmail(int $adminId, string $jenis, int $sisaDetik, string $emailLama, string $emailBaru): void
    {
        $jenis = $jenis === 'sibuk' ? 'sibuk' : 'habis';
        $jendelaDetik = $jenis === 'sibuk' ? 60 : max(1, $sisaDetik);
        $kunciHimpunan = 'ganti-email-penolakan-audit-himpunan:'.$adminId.':'.$jenis;
        $kunciLock = 'ganti-email-penolakan-audit-kunci:'.$adminId.':'.$jenis;
        $hashTujuan = hash('sha256', Str::lower(trim($emailBaru)));

        // Baca + normalkan himpunan dedup. Keadaan rusak/kedaluwarsa
        // = jendela baru berjangkar sekarang, BELUM ditulis ke cache
        // — tanda dedup baru ditulis sesudah audit berhasil.
        $bacaKeadaan = function () use ($kunciHimpunan, $jendelaDetik): array {
            $sekarang = time();
            $keadaan = Cache::get($kunciHimpunan);
            if (! is_array($keadaan)
                || ! isset($keadaan['hash'], $keadaan['kedaluwarsa'])
                || ! is_array($keadaan['hash'])
                || (int) $keadaan['kedaluwarsa'] <= $sekarang) {
                return [
                    'hash' => [],
                    'ringkasan' => false,
                    'kedaluwarsa' => $sekarang + $jendelaDetik,
                ];
            }
            $keadaan['ringkasan'] = ! empty($keadaan['ringkasan']);

            return $keadaan;
        };

        try {
            // Fase 1 (lock singkat): putuskan saja — dedup per
            // target, batas target, atau ringkasan. Tanpa tulis
            // cache/audit di dalam lock.
            $keputusan = null; // 'target' | 'ringkasan' | null (dedup/diam)
            $kedaluwarsaJendela = null;
            Cache::lock($kunciLock, 5)
                ->block(0.5, function () use (&$keputusan, &$kedaluwarsaJendela, $bacaKeadaan, $hashTujuan) {
                    $keadaan = $bacaKeadaan();
                    $kedaluwarsaJendela = (int) $keadaan['kedaluwarsa'];

                    // Dedup per target: alamat yang sama dalam
                    // jendela ini sudah teraudit, tidak diulang dan
                    // tidak memakan slot target baru.
                    if (in_array($hashTujuan, $keadaan['hash'], true)) {
                        return;
                    }

                    if (count($keadaan['hash']) >= self::GANTI_EMAIL_AUDIT_PENOLAKAN_MAKS_TARGET) {
                        // Batas target terlampaui: satu baris
                        // ringkasan saja, sesudah itu diam — hash
                        // target berikutnya tidak disimpan (entri
                        // cache tetap satu + terbatas).
                        $keputusan = empty($keadaan['ringkasan']) ? 'ringkasan' : null;

                        return;
                    }

                    $keputusan = 'target';
                });

            if ($keputusan === null) {
                return;
            }

            // Fase 2 (tanpa lock): tulis audit DULU. catat() di luar
            // transaksi mengembalikan null saat gagal (bukan
            // melempar) — null diperlakukan gagal: tanda dedup
            // TIDAK ditulis supaya penolakan berikutnya ke alamat
            // ini tetap bisa tercatat.
            $detail = $keputusan === 'ringkasan'
                ? $emailLama.' → (beberapa alamat tujuan) (permintaan ganti email tidak dijalankan — '
                    .($jenis === 'sibuk'
                        ? 'sistem sibuk memproses permintaan lain, bukan kuota habis; '
                        : 'kuota permintaan ganti email '.self::GANTI_EMAIL_KUOTA_MAKS.' kali per '.self::frasaJendelaKuota(self::GANTI_EMAIL_KUOTA_DETIK).' per akun habis; ')
                    .'penolakan ke lebih dari '.self::GANTI_EMAIL_AUDIT_PENOLAKAN_MAKS_TARGET.' alamat tujuan berbeda dalam jendela ini diringkas dalam baris ini, alamat berikutnya tidak dicatat satu per satu; email belum berubah)'
                : $emailLama.' → '.$emailBaru.' (permintaan ganti email tidak dijalankan — '
                    .($jenis === 'sibuk'
                        ? 'sistem sibuk memproses permintaan lain, bukan kuota habis; email belum berubah)'
                        : 'kuota permintaan ganti email '.self::GANTI_EMAIL_KUOTA_MAKS.' kali per '.self::frasaJendelaKuota(self::GANTI_EMAIL_KUOTA_DETIK).' per akun habis, percobaan gagal terkirim ikut terhitung; email belum berubah)');

            try {
                $tercatat = AdminAuditLog::catat($adminId, 'minta_ganti_email', $detail);
            } catch (\Throwable $e) {
                Log::warning('Audit penolakan kuota ganti email gagal dicatat — tanda dedup tidak ditulis supaya penolakan berikutnya bisa tercatat', ['jenis' => class_basename($e)]);

                return;
            }

            if ($tercatat === null) {
                Log::warning('Audit penolakan kuota ganti email gagal dicatat (catat mengembalikan null) — tanda dedup tidak ditulis supaya penolakan berikutnya bisa tercatat');

                return;
            }

            // Jendela yang diaudit sudah lewat selama penulisan:
            // jangan tandai jendela berikutnya — penolakan pertama
            // di jendela baru berhak tercatat segar.
            if ($kedaluwarsaJendela !== null && time() >= $kedaluwarsaJendela) {
                return;
            }

            // Fase 3 (lock singkat lagi): tanda dedup ditulis
            // SESUDAH audit berhasil tercatat di atas.
            try {
                Cache::lock($kunciLock, 5)
                    ->block(0.5, function () use ($bacaKeadaan, $kunciHimpunan, $keputusan, $hashTujuan, $kedaluwarsaJendela) {
                        $keadaan = $bacaKeadaan();

                        if ($keputusan === 'ringkasan') {
                            // Hanya tandai ringkasan pada jendela yang
                            // sama, atau jendela yang memang sudah
                            // mencapai batas — jendela baru yang mulai
                            // sesudah audit ini tidak kehilangan
                            // ringkasannya sendiri.
                            if ((int) $keadaan['kedaluwarsa'] !== $kedaluwarsaJendela
                                && count($keadaan['hash']) < self::GANTI_EMAIL_AUDIT_PENOLAKAN_MAKS_TARGET) {
                                return;
                            }
                            $keadaan['ringkasan'] = true;
                        } elseif (! in_array($hashTujuan, $keadaan['hash'], true)
                            && count($keadaan['hash']) < self::GANTI_EMAIL_AUDIT_PENOLAKAN_MAKS_TARGET) {
                            $keadaan['hash'][] = $hashTujuan;
                        }

                        $sisaJendela = (int) $keadaan['kedaluwarsa'] - time();
                        if ($sisaJendela > 0) {
                            Cache::put($kunciHimpunan, $keadaan, $sisaJendela);
                        }
                    });
            } catch (\Throwable $e) {
                // Audit sudah tercatat; tanda yang gagal ditulis
                // hanya berarti penolakan berikutnya bisa tercatat
                // lagi (duplikat), bukan penolakan hilang tanpa jejak.
                Log::warning('Tanda dedup audit penolakan kuota ganti email gagal ditulis sesudah audit tercatat', ['jenis' => class_basename($e)]);
            }
        } catch (\Throwable $e) {
            Log::warning('Audit penolakan kuota ganti email gagal (dedup cache)', ['jenis' => class_basename($e)]);
        }
    }
    // Beranda hanya menampilkan 5 pengumuman aktif terbaru (HomeController::take(5)) —
    // pengumuman aktif ke-6 akan hilang diam-diam dari beranda, jadi aktivasi ke-6
    // ditolak di sini.
    private const PENGUMUMAN_AKTIF_MAKS = 5;

    /** Ubah kata sandi admin — kata sandi lama wajib benar. */
    public function updatePassword(Request $request)
    {
        $admin = $request->user('admin');

        // Hunt 23 B-r2(c): intended hanya dikonsumsi bila ganti kata
        // sandi ini adalah kewajiban must_change (flag dibaca
        // SEBELUM transaksi membersihkannya) — ganti rutin mendarat
        // di Pengaturan, bukan halaman lama yang kebetulan tersimpan.
        $wajibGantiSandi = (bool) $admin->must_change_password;

        // Lockout konfirmasi satu kunci per akun, berbagi dengan semua form
        // current_password lain.
        $tokenKonfirmasi = $this->reservasiSlotKonfirmasi('ganti_kata_sandi');

        try {
            $validated = $request->validate([
                // current_password harus memakai guard 'admin': admin login lewat guard
                // admin, bukan guard web (default).
                'current_password' => ['required', 'string', 'current_password:admin'],
                // Kata sandi baru memakai Password::defaults(): minimal 12 karakter +
                // huruf besar-kecil + angka + simbol.
                'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            ], [
                'current_password.required' => 'Kata sandi lama wajib diisi.',
                'current_password.current_password' => 'Kata sandi lama salah.',
                'password.required' => 'Kata sandi baru wajib diisi.',
                // Pesan gabungan untuk semua sub-aturan Password
                // (panjang/campuran/angka/simbol) — kunci 'password.password' menimpa
                // pesan bawaan rule itu.
                'password.password' => 'Kata sandi baru minimal 12 karakter dan harus mengandung huruf besar, huruf kecil, angka, dan simbol.',
                'password.confirmed' => 'Konfirmasi kata sandi baru tidak cocok.',
            ]);
        } catch (ValidationException $e) {
            // Hanya kata sandi lama yang salah yang mengisi penghitung lockout — kata
            // sandi baru yang lemah tidak.
            if (isset($e->errors()['current_password'])) {
                $this->catatGagalKonfirmasi('ganti_kata_sandi', $tokenKonfirmasi);
            } else {
                $this->lepaskanSlotKonfirmasi('ganti_kata_sandi', $tokenKonfirmasi);
            }

            throw $e;
        } catch (\Throwable $e) {
            // Hunt 27 A-r02/B-r2: error non-validasi tidak
            // meninggalkan reservasi yatim 120 detik.
            $this->lepaskanSlotKonfirmasi('ganti_kata_sandi', $tokenKonfirmasi);

            throw $e;
        }

        $this->bersihkanLockoutKonfirmasi('ganti_kata_sandi', $tokenKonfirmasi);

        // Hash::make (bcrypt 12 ronde di produksi, ~250 ms) dihitung sebelum
        // ImmediateTransaction. Di dalam transaksi ia menahan kunci tulis SQLite selama
        // hashing (kelas bug yang sama dengan yang hanya memperbaiki requestOtp).
        $hashBaru = Hash::make($validated['password']);

        // Hunt 27 A-r10: dua Hash::check bcrypt juga keluar dari
        // kunci tulis. Validasi current_password di atas membuktikan
        // kata sandi lama terhadap hash model sesi ini; di dalam
        // transaksi cukup bandingkan STRING hash segar dengan hash
        // yang divalidasi itu (hash_equals) — bila sama, bukti kata
        // sandi lama + hasil cek idempotensi di bawah tetap sah
        // untuk baris segar; bila beda, kata sandi lama sudah
        // berubah (Hunt 26 A-r01) tanpa bcrypt di dalam kunci.
        $hashTervalidasi = (string) $admin->password;
        $samaDenganSandiLama = Hash::check($validated['password'], $hashTervalidasi);

        // Penulisan audit harus di dalam transaksi yang sama dengan ganti kata sandi —
        // bila insert audit gagal, kata sandi ikut rollback (tidak ada aksi tanpa jejak).
        $sandiBerubah = ImmediateTransaction::run(function () use ($admin, $hashBaru, $hashTervalidasi, $samaDenganSandiLama) {
            $segar = User::whereKey($admin->id)->lockForUpdate()->firstOrFail();

            // Hunt 26 A-r01: bukti kata sandi lama diikat ke baris
            // segar — validasi current_password di atas membaca model
            // sesi sebelum transaksi; request paralel yang lolos
            // sebelum rotasi sah commit tidak boleh menimpa kata
            // sandi hasil rotasi itu. Dicek SEBELUM idempotensi di
            // bawah: kata sandi baru yang kebetulan sama dengan hasil
            // rotasi pun ditolak bila kata sandi lama sudah berubah.
            if (! hash_equals($hashTervalidasi, (string) $segar->password)) {
                return 'sandi_lama_berubah';
            }

            // Idempotensi: hasil Hash::check di luar transaksi sah
            // karena hash segar terbukti sama persis di atas.
            if ($samaDenganSandiLama) {
                // Hunt 22 r12: saat must_change, kata sandi baru = lama bukan
                // "tidak ada perubahan" yang sukses — flag wajib-ganti tetap
                // menyala, jadi balas error jujur di bawah.
                return (bool) $segar->must_change_password ? 'sama_wajib_ganti' : false;
            }

            // $hashBaru sudah hash (dihitung di luar transaksi) — cast 'hashed' tidak
            // meng-hash ulang.
            $segar->must_change_password = false;
            $segar->update(['password' => $hashBaru]);

            AdminAuditLog::catat($segar->id, 'ganti_kata_sandi');

            return true;
        });

        // Flag global lama sudah dipensiunkan — ganti kata sandi hanya membersihkan flag
        // per-user akun ini (di dalam transaksi di atas); staf lain tidak terpengaruh.

        // No-op (kata sandi baru sama dengan yang lama) — lewati pencabutan sesi +
        // regenerate, dan jangan tampilkan sukses "berhasil diubah": tidak ada yang
        // berubah. (Flag wajib-ganti juga tidak dibersihkan — di atas.)
        // Hunt 26 A-r01: kata sandi lama sudah berubah sejak form
        // dibuka (rotasi dari sesi lain) — tidak ada yang diubah.
        if ($sandiBerubah === 'sandi_lama_berubah') {
            return back()->with('error', 'Kata sandi lama sudah berubah sejak form ini dibuka (mungkin diganti dari sesi lain) — kata sandi tidak diubah. Muat ulang halaman dan coba lagi dengan kata sandi saat ini.');
        }

        if ($sandiBerubah === 'sama_wajib_ganti') {
            return back()->with('error', 'Kata sandi baru sama dengan kata sandi saat ini — Anda wajib menggantinya dengan kata sandi yang berbeda sebelum memakai Dashboard.');
        }

        if (! $sandiBerubah) {
            return back()->with('success', 'Tidak ada perubahan: kata sandi baru sama dengan kata sandi saat ini.');
        }

        // Cabut sesi admin lain di server —, diperluas ("semua admin keluar"): bila kata
        // sandi satu admin bocor lalu diganti, sesi curian di perangkat lain harus mati.
        // Lihat komentar fail-closed di sana.
        $sesiBerjalan = session()->getId();

        // Pencabutan sesi di luar transaksi dan bisa melempar sesudah kata sandi commit —
        // sebelumnya pengguna melihat 500 (dan mengira ganti sandi gagal) sementara sesi
        // curian tetap hidup.
        $pencabutanGagal = ! $this->cabutSesiSesudahGantiSandi($admin, $sesiBerjalan, $validated['password']);

        // Regenerasi sesi sesudah kata sandi admin berubah — sama seperti updateEmail:
        // sesi lama tidak boleh dipakai lagi sesudah kredensial berubah.
        session()->regenerate();

        // Tindak lanjut segarkan stempel login sesi pengganti supaya sesi ini tetap
        // hidup. Sesi admin lain tetap mati (sudah dicabut di atas + ditolak EnsureAdmin
        // karena stempelnya lebih tua).
        session()->put('admin_login_at', now()->timestamp);

        if ($pencabutanGagal) {
            return back()
                ->with('success', 'Kata sandi berhasil diubah.')
                ->with('error', 'PERINGATAN: pencabutan sesi admin lain GAGAL — sesi di perangkat lain mungkin masih aktif. Silakan ulangi ganti kata sandi atau hubungi Admin Utama.');
        }

        // Hunt 22 r14 + Hunt 23 B-r2(a,c): tujuan awal (intended) yang
        // disimpan saat must_change dipakai sesudah kata sandi
        // berhasil diganti — termasuk halaman publik yang pertama
        // disentuh staf must_change (intended guard web dari
        // WajibMasuk; sesi staf memang boleh membuka situs publik).
        // Tanpa intended — atau ganti rutin bukan must_change —
        // tetap di Pengaturan seperti semula. Daftar-putih + umur
        // intended tetap ditegakkan ambilIntended().
        $intendedMentah = $request->session()->get('url.intended');
        $guardIntended = is_string($intendedMentah)
            ? GerbangMasuk::guardUntukPath($intendedMentah)
            : 'admin';

        return redirect()->to($wajibGantiSandi
            ? GerbangMasuk::ambilIntended($request, $guardIntended, route('admin.settings'))
            : route('admin.settings'))
            ->with('success', 'Kata sandi berhasil diubah.');
    }

    /** Cabut semua sesi admin lain + sesi web milik admin ini: tiga langkah pencabutan
     * sesudah ganti kata sandi, dengan 1x retry. */
    private function cabutSesiSesudahGantiSandi(User $admin, string $sesiBerjalan, ?string $passwordBaru): bool
    {
        for ($percobaan = 1; $percobaan <= 2; $percobaan++) {
            try {
                self::cabutSesiAdminLain($sesiBerjalan);

                // Sesi guard web milik admin ini di perangkat lain (user_id terisi =
                // admin ini login lewat guard web di sana. Sesi warga lain (user_id = id
                // warga lain) tidak tersentuh.
                DB::table('sessions')
                    ->where('user_id', $admin->id)
                    ->where('id', '!=', $sesiBerjalan)
                    ->delete();

                // Segarkan user guard sebelum logoutOtherDevices(). Dengan
                // setUser(fresh()), hash yang divalidasi sudah yang baru.
                $segar = $admin->fresh();

                if ($segar !== null) {
                    Auth::guard('admin')->setUser($segar);
                }

                // Pelapis: logoutOtherDevices() tetap dipanggil. Dilewati bila kata sandi
                // tidak tersedia (konfirmasi ganti email — penghapusan baris sesi di atas
                // sudah mencabut sesi lain).
                if ($passwordBaru !== null) {
                    Auth::guard('admin')->logoutOtherDevices($passwordBaru);
                }

                return true;
            } catch (\Throwable $e) {
                Log::warning('Pencabutan sesi sesudah ganti kata sandi gagal (H12-M11).', [
                    'admin_id' => $admin->id,
                    'percobaan' => $percobaan,
                    'jenis' => class_basename($e),
                ]);

                if ($percobaan === 2) {
                    return false;
                }
            }
        }

        return false;
    }

    /** Decode payload satu baris tabel sessions jadi array atribut sesi, atau null bila
     * gagal. Ubah kedua salinan (Admin/Auth) bersamaan. */
    private static function dekodePayloadSesi(?string $payload): ?array
    {
        if (! is_string($payload) || $payload === '') {
            return null;
        }

        $mentah = base64_decode($payload, true);

        if ($mentah === false) {
            return null;
        }

        $teks = null;

        if ((bool) config('session.encrypt', false)) {
            try {
                $hasil = Crypt::decrypt($mentah);
                $teks = is_string($hasil) ? $hasil : null;
            } catch (\Throwable) {
                $teks = null;
            }

            // Baris yang ditulis saat encrypt masih false (mis. konfigurasi berubah di
            // tengah jalan) — coba sebagai JSON polos sebelum menyerah.
            if ($teks === null) {
                $teks = $mentah;
            }
        } else {
            $teks = $mentah;

            // Baris yang ditulis saat encrypt masih true — coba decrypt bila teksnya
            // bukan JSON polos.
            if (! str_starts_with(ltrim($teks), '{')) {
                try {
                    $hasil = Crypt::decrypt($mentah);
                    if (is_string($hasil)) {
                        $teks = $hasil;
                    }
                } catch (\Throwable) {
                    // Tetap pakai teks mentah; json_decode di bawah gagal dan
                    // mengembalikan null.
                }
            }
        }

        if (! is_string($teks)) {
            return null;
        }

        $atribut = json_decode($teks, true);

        return is_array($atribut) ? $atribut : null;
    }

    /** Id pemilik sesi guard admin dari atribut sesi yang sudah di-decode, atau null bila
     * sesi ini bukan sesi admin. Untuk guard 'admin' kuncinya berawalan 'login_admin_'
     * dan nilainya id admin itu. */
    private static function idAdminDariPayload(array $atribut): ?int
    {
        foreach ($atribut as $kunci => $nilai) {
            if (str_starts_with((string) $kunci, 'login_admin_') && is_numeric($nilai)) {
                return (int) $nilai;
            }
        }

        return null;
    }

    /** Apakah atribut sesi ini milik sesi admin — penanda eksplisit 'sesi_admin' (ditulis
     * AdminAuthController::login) atau kunci login_admin_* framework. Tamu tidak pernah
     * mendapat keduanya. */
    private static function apakahSesiAdmin(array $atribut): bool
    {
        if (($atribut['sesi_admin'] ?? null) === true) {
            return true;
        }

        return self::idAdminDariPayload($atribut) !== null;
    }

    /** Baris sesi ber-user_id NULL dalam masa hidup sesi, dipindai
     * per potongan. Hunt 25 A-r04 + Hunt 26 A-r05/B-r6: satu helper
     * untuk semua pencabutan sesi admin (ganti sandi, hapus admin,
     * koreksi email) supaya pola lazyById + saring last_activity
     * tidak divergen lagi — payload sesi tamu kedaluwarsa tidak ikut
     * di-decode tanpa batas. lazyById aman sambil menghapus baris
     * yang sudah dilewati. */
    private static function barisSesiAnonimAktif(): iterable
    {
        return DB::table('sessions')->whereNull('user_id')
            ->where('last_activity', '>=', now()->timestamp - max(1, (int) config('session.lifetime', 120)) * 60)
            ->lazyById(500, 'id');
    }

    /** Cabut sesi guard admin milik satu user dari payload-nya (sesi
     * admin ber-user_id NULL, jadi hapus by user_id saja tidak
     * menangkapnya) — dipakai hapus admin + koreksi email staf. */
    private static function cabutSesiAdminMilikUser(int $userId): void
    {
        foreach (self::barisSesiAnonimAktif() as $row) {
            $atribut = self::dekodePayloadSesi($row->payload);

            if ($atribut !== null && self::idAdminDariPayload($atribut) === $userId) {
                DB::table('sessions')->where('id', $row->id)->delete();
            }
        }
    }

    /** Cabut semua sesi admin lain: dari semua baris ber-user_id NULL kecuali sesi
     * berjalan, hapus yang terbukti sesi admin — milik siapa pun. Di aksi ganti kata
     * sandi admin, keamanan menang atas kenyamanan. */
    private static function cabutSesiAdminLain(string $sesiBerjalan): void
    {
        foreach (self::barisSesiAnonimAktif() as $row) {
            if ($row->id === $sesiBerjalan) {
                continue;
            }

            $atribut = self::dekodePayloadSesi($row->payload);

            // Tidak bisa di-decode → fail-closed: hapus.
            if ($atribut === null) {
                DB::table('sessions')->where('id', $row->id)->delete();

                continue;
            }

            // Sesi admin siapa pun (termasuk admin lain), atau bertanda sesi_admin tanpa
            // kunci pemilik — hapus.
            if (self::apakahSesiAdmin($atribut)) {
                DB::table('sessions')->where('id', $row->id)->delete();
            }

            // Selain itu: tamu / anonim — biarkan hidup.
        }
    }

    /** Minta ganti email admin ("mana ini ubah email blm ada"): Pengaturan hanya
     * menampilkan email, belum ada cara mengubahnya. Wajib kata sandi saat ini (bukti
     * identitas) + lockout seperti ganti kata sandi. */
    public function updateEmail(Request $request)
    {
        $admin = $request->user('admin');

        // Hunt 27 A-r07: guard runtime mailer log/array di
        // production, sama seperti jalur kode verifikasi/masuk/OTP.
        // Mailer 'log' menulis tautan konfirmasi bertanda tangan ke
        // laravel.log; mailer 'array' membuat send() "berhasil"
        // tanpa mengirim apa pun. Tolak SEBELUM tautan dibuat dan
        // sebelum slot lockout terpakai — deploy:check manual bukan
        // satu-satunya pertahanan.
        if (MailerAman::ditolakDiProduction()) {
            Log::warning('GANTI EMAIL ADMIN: ditolak — MAIL_MAILER='.config('mail.default').' di production');

            return back()->with('error', 'Pengiriman email belum terkonfigurasi dengan benar di server (mailer '.config('mail.default').') — tautan konfirmasi ganti email tidak dibuat dan tidak dikirim. Perbaiki konfigurasi email (MAIL_MAILER=smtp), lalu coba lagi.');
        }

        // Lockout konfirmasi satu kunci per akun, berbagi dengan ganti kata sandi + semua
        // form konfirmasi lain.
        $tokenKonfirmasi = $this->reservasiSlotKonfirmasi('ganti_email');

        try {
            // Lowercase + trim email sebelum Rule::unique divalidasi (seperti
            // register/login/requestOtp). Tanpa ini, email milik akun lain yang diketik
            // beda kapitalisasi lolos validasi lalu menabrak unique index (500).
            $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

            $validated = $request->validate([
                // current_password harus memakai guard 'admin'.
                'current_password' => ['required', 'string', 'current_password:admin'],
                'email' => [
                    'required', 'string', 'email', 'max:255',
                    Rule::unique('users', 'email')->ignore($admin->id),
                    // Tolak email yang sama dengan email sekarang (perbandingan
                    // ternormalisasi — mutator User menyimpan email huruf kecil tanpa
                    // spasi). Lewat HTTP biasa validasi ini yang menolak duluan.
                    function ($attribute, $value, $fail) use ($admin) {
                        if (strtolower(trim((string) $value)) === strtolower(trim((string) $admin->email))) {
                            $fail('Email baru harus berbeda dari email saat ini.');
                        }
                    },
                ],
            ], [
                'current_password.required' => 'Kata sandi saat ini wajib diisi.',
                'current_password.current_password' => 'Kata sandi saat ini salah.',
                'email.required' => 'Email baru wajib diisi.',
                'email.email' => 'Email baru harus berupa alamat email yang sah.',
                'email.max' => 'Email baru maksimal 255 karakter.',
                'email.unique' => 'Email baru sudah dipakai akun lain.',
            ]);
        } catch (ValidationException $e) {
            // Hanya kata sandi yang salah yang mengisi penghitung lockout — email baru
            // yang tidak sah tidak.
            if (isset($e->errors()['current_password'])) {
                $this->catatGagalKonfirmasi('ganti_email', $tokenKonfirmasi);
            } else {
                $this->lepaskanSlotKonfirmasi('ganti_email', $tokenKonfirmasi);
            }

            throw $e;
        } catch (\Throwable $e) {
            // Hunt 27 A-r02/B-r2: error non-validasi tidak
            // meninggalkan reservasi yatim 120 detik.
            $this->lepaskanSlotKonfirmasi('ganti_email', $tokenKonfirmasi);

            throw $e;
        }

        $this->bersihkanLockoutKonfirmasi('ganti_email', $tokenKonfirmasi);

        // Hunt 28 A-r04: kuota kirim ganti email per akun (3/10
        // menit, atomik) — tiap permintaan mengirim 2 email;
        // throttle rute saja membiarkan banjir + bakar kuota SMTP.
        $emailLamaKuota = Str::lower(trim((string) $admin->email));
        $kunciKuotaEmail = 'ganti-email-kirim:'.$admin->id;
        try {
            $sisaKuotaEmail = Cache::lock('ganti-email-kirim-kunci:'.$admin->id, 10)
                ->block(5, function () use ($kunciKuotaEmail) {
                    if (RateLimiter::attempts($kunciKuotaEmail) >= self::GANTI_EMAIL_KUOTA_MAKS) {
                        return max(1, RateLimiter::availableIn($kunciKuotaEmail));
                    }
                    RateLimiter::hit($kunciKuotaEmail, self::GANTI_EMAIL_KUOTA_DETIK);

                    return null;
                });
        } catch (LockTimeoutException) {
            // Hunt 29 A-r06/B-r10: penolakan sibuk ikut teraudit terdedup.
            $this->auditPenolakanKuotaGantiEmail((int) $admin->id, 'sibuk', 60, $emailLamaKuota, $validated['email']);

            return back()->with('error', 'Permintaan ganti email tidak dijalankan karena sistem sedang sibuk memproses permintaan lain (bukan kuota habis). Coba lagi sebentar lagi.');
        }
        if ($sisaKuotaEmail !== null) {
            $this->auditPenolakanKuotaGantiEmail((int) $admin->id, 'habis', (int) $sisaKuotaEmail, $emailLamaKuota, $validated['email']);

            // Hunt 29 C-r7: redaksi "permintaan" — slot terhitung
            // sebelum kirim, percobaan gagal ikut terhitung.
            return back()->with('error', 'Permintaan ganti email sudah terlalu sering diajukan (maksimal '.self::GANTI_EMAIL_KUOTA_MAKS.' permintaan per '.self::frasaJendelaKuota(self::GANTI_EMAIL_KUOTA_DETIK).' per akun; percobaan yang gagal terkirim juga terhitung). Coba lagi setelah ±'.max(1, (int) ceil($sisaKuotaEmail / 60)).' menit.');
        }

        // Email baru tidak langsung diterapkan. Tanpa verifikasi + pemberitahuan,
        // penyerang yang memegang sesi + kata sandi admin bisa memindahkan kanal
        // pemulihan (OTP reset) ke emailnya secara diam-diam dan permanen.
        $emailLama = Str::lower(trim((string) $admin->email));
        $emailBaru = $validated['email'];

        $tautan = URL::temporarySignedRoute(
            'admin.settings.email.confirm',
            now()->addMinutes(self::GANTI_EMAIL_TAUTAN_MENIT),
            ['email_lama' => $emailLama, 'email_baru' => $emailBaru]
        );

        // Hunt 27 C-r05: dua kiriman bisa berhasil sebagian —
        // pemberitahuan ke email lama terkirim lalu tautan ke email
        // baru gagal. Keadaan sebenarnya dicatat di audit + flash,
        // bukan pesan gagal generik tanpa jejak.
        $pemberitahuanTerkirim = false;

        try {
            Mail::to($emailLama)->send(new AdminEmailChangeRequested($emailLama, $emailBaru));
            $pemberitahuanTerkirim = true;
            Mail::to($emailBaru)->send(new AdminEmailChangeConfirmation($emailLama, $emailBaru, $tautan, self::GANTI_EMAIL_TAUTAN_MENIT));
        } catch (\Throwable $e) {
            Log::warning('Ganti email admin gagal: email pemberitahuan/konfirmasi tidak terkirim', ['jenis' => class_basename($e)]);

            // Hunt 28 B-r05/C-r08: exception SMTP bisa sesudah server
            // menerima email — redaksi tidak-terkonfirmasi, audit
            // juga untuk kegagalan total, dan kegagalan audit tidak
            // boleh mengubah respons jadi 500.
            try {
                AdminAuditLog::catat($admin->id, 'minta_ganti_email',
                    $emailLama.' → '.$emailBaru.($pemberitahuanTerkirim
                        ? ' (pemberitahuan ke email lama TERKIRIM, tetapi tautan konfirmasi ke email baru TIDAK TERKONFIRMASI terkirim — email belum berubah)'
                        : ' (pemberitahuan ke email lama TIDAK TERKONFIRMASI terkirim dan tautan konfirmasi tidak dikirim — email belum berubah)'));
            } catch (\Throwable $eAudit) {
                Log::warning('Audit minta ganti email gagal dicatat', ['jenis' => class_basename($eAudit)]);
            }

            if ($pemberitahuanTerkirim) {
                return back()->with('error', 'Pemberitahuan ke email lama Anda sudah terkirim, tetapi tautan konfirmasi ke '.$emailBaru.' tidak terkonfirmasi terkirim — email belum berubah. Periksa kotak masuk email baru (tautan mungkin tetap sampai) dan konfigurasi email, lalu coba lagi bila perlu (pemberitahuan akan dikirim ulang ke email lama).');
            }

            return back()->with('error', 'Pemberitahuan ke email lama tidak terkonfirmasi terkirim dan tautan konfirmasi tidak dikirim — email belum berubah. Periksa konfigurasi email, lalu coba lagi.');
        }

        // Hunt 29 A-r06/C-r7: audit sukses fail-soft seperti cabang
        // gagal — insert audit yang gagal tidak boleh jadi 500
        // sesudah kedua email terkirim dan tautan hidup 60 menit.
        try {
            AdminAuditLog::catat($admin->id, 'minta_ganti_email', $emailLama.' → '.$emailBaru);
        } catch (\Throwable $eAudit) {
            Log::warning('Audit minta ganti email gagal dicatat', ['jenis' => class_basename($eAudit)]);
        }

        return back()->with('success', 'Tautan konfirmasi telah dikirim ke '.$emailBaru.'. Email baru aktif sesudah tautan itu diklik (berlaku '.self::GANTI_EMAIL_TAUTAN_MENIT.' menit sejak tautan dibuat, sebelum email terkirim). Pemberitahuan juga dikirim ke email lama Anda.');
    }

    /** Terapkan email admin baru sesudah tautan konfirmasi diklik. Route bertanda tangan
     * (middleware 'signed' — 60 menit, lihat GANTI_EMAIL_TAUTAN_MENIT) + wajib login
     * admin. */
    public function konfirmasiEmailBaru(Request $request)
    {
        $admin = $request->user('admin');
        $emailLama = Str::lower(trim((string) $request->query('email_lama', '')));
        $emailBaru = Str::lower(trim((string) $request->query('email_baru', '')));

        if ($emailLama === '' || $emailBaru === ''
            || Str::lower(trim((string) $admin->email)) !== $emailLama
        ) {
            return redirect()->route('admin.settings')
                ->with('error', 'Tautan konfirmasi ganti email sudah tidak berlaku (email admin sudah berubah atau tautan sudah dipakai). Minta ganti email lagi bila perlu.');
        }

        if ($emailBaru === $emailLama
            || User::where('email', $emailBaru)->whereKeyNot($admin->id)->exists()
        ) {
            return redirect()->route('admin.settings')
                ->with('error', 'Email baru tidak bisa dipakai (sudah sama dengan email saat ini atau sudah dipakai akun lain). Minta ganti email lagi bila perlu.');
        }

        // Penulisan audit harus di dalam transaksi yang sama dengan ubah email — bila
        // insert audit gagal, email ikut rollback (tidak ada aksi tanpa jejak). Cek ulang
        // kepemilikan email baru di dalam transaksi + tangkap tabrakan unik.
        try {
            $emailBerubah = ImmediateTransaction::run(function () use ($admin, $emailLama, $emailBaru) {
                // Hunt 24 A-r01: lockForUpdate baris user (serial di MySQL)
                // — konfirmasi ganti email vs koreksi email Admin Utama
                // tidak saling menimpa tanpa urutan yang benar.
                $segar = User::whereKey($admin->id)->lockForUpdate()->firstOrFail();

                if (Str::lower(trim((string) $segar->email)) !== $emailLama || $segar->email === $emailBaru) {
                    return false;
                }

                if (User::where('email', $emailBaru)->whereKeyNot($segar->id)->exists()) {
                    return 'dipakai';
                }

                $segar->update(['email' => $emailBaru]);

                AdminAuditLog::catat($segar->id, 'ganti_email', $emailLama.' → '.$emailBaru);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            $emailBerubah = 'dipakai';
        }

        if ($emailBerubah === 'dipakai') {
            return redirect()->route('admin.settings')
                ->with('error', 'Email baru tidak bisa dipakai (sudah sama dengan email saat ini atau sudah dipakai akun lain). Minta ganti email lagi bila perlu.');
        }

        // No-op (email sudah berubah — mis. dua klik bersamaan, yang kedua tiba sesudah
        // yang pertama) — tautan sudah tidak berlaku, jangan tampilkan sukses.
        if (! $emailBerubah) {
            return redirect()->route('admin.settings')
                ->with('error', 'Tautan konfirmasi ganti email sudah tidak berlaku (email admin sudah berubah atau tautan sudah dipakai). Minta ganti email lagi bila perlu.');
        }

        // Cabut sesi admin lain saat email berubah (simetris dengan updatePassword). Kata
        // sandi tidak dikirim ke sini. Segarkan admin_login_at supaya sesi ini tetap
        // hidup; sesi admin lain tetap mati.
        $sesiBerjalan = session()->getId();
        $pencabutanGagal = ! $this->cabutSesiSesudahGantiSandi($admin, $sesiBerjalan, null);

        // Regenerasi sesi sesudah email admin berubah — sesi lama (yang mengikat
        // identitas/email lama) tidak boleh dipakai lagi.
        session()->regenerate();
        session()->put('admin_login_at', now()->timestamp);

        if ($pencabutanGagal) {
            return redirect()->route('admin.settings')
                ->with('success', 'Email berhasil diubah menjadi '.$emailBaru.'.')
                ->with('error', 'PERINGATAN: pencabutan sesi admin lain GAGAL — sesi di perangkat lain mungkin masih aktif. Silakan ulangi ganti email atau hubungi Admin Utama.');
        }

        return redirect()->route('admin.settings')
            ->with('success', 'Email berhasil diubah menjadi '.$emailBaru.'.');
    }

    /** Kembalikan laporan ke pemeriksaan (tahap diperiksa_ai, tombol "Kembalikan" di panel
     * detail): hanya dari menunggu_admin atau diteruskan. Return dari menunggu_admin
     * tidak berubah (alasan tidak wajib). */
    public function returnReport(Report $report, ?Request $request = null)
    {
        $request ??= request();

        // Alasan wajib hanya bila status saat ini diteruskan; dari menunggu_admin
        // perilaku lama dipertahankan.
        $validated = [];
        if ($report->status === Report::STATUS_TERUSKAN) {
            $validated = $request->validate([
                'alasan' => ['required', 'string', 'min:10', 'max:500'],
            ], [
                'alasan.required' => 'Alasan pengembalian wajib diisi.',
                'alasan.min' => 'Alasan pengembalian minimal 10 karakter.',
                'alasan.max' => 'Alasan pengembalian maksimal 500 karakter.',
            ]);
        } elseif (is_string($request->input('alasan'))) {
            // Alasan yang ikut terkirim tetap dibawa — bila status segar ternyata sudah
            // diteruskan (race), panjangnya ditegakkan di jalur transisi di bawah, bukan
            // hanya validasi binding ini.
            $validated = ['alasan' => $request->input('alasan')];
        }

        // Status dibaca ulang di dalam ImmediateTransaction.
        $hasil = ImmediateTransaction::run(function () use ($report, $validated) {
            // Hunt 23 A-S2: lockForUpdate baris laporan (no-op di SQLite,
            // kunci baris sungguhan di MySQL) — transisi dua admin terserialisasi.
            $segar = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();

            if (! in_array($segar->status, [Report::STATUS_ADMIN, Report::STATUS_TERUSKAN], true)) {
                return null;
            }

            // (lomba status): bila laporan sempat diteruskan sesudah validasi di atas,
            // alasan tetap wajib dan minimal 10 karakter (maks 500). Alasan pendek/kosong
            // ditolak rapi tanpa riwayat/audit.
            if ($segar->status === Report::STATUS_TERUSKAN) {
                $alasanSegar = trim((string) ($validated['alasan'] ?? ''));
                if (mb_strlen($alasanSegar) < 10 || mb_strlen($alasanSegar) > 500) {
                    return 'alasan_wajib';
                }
                $validated['alasan'] = $alasanSegar;
            }

            $dariDiteruskan = $segar->status === Report::STATUS_TERUSKAN;

            // 'status' tidak ada di $fillable — assignment langsung.
            $segar->status = Report::STATUS_AI;
            $segar->save();
            ReportStatusHistory::create([
                'report_id' => $segar->id,
                'status' => Report::STATUS_AI,
                // Sadar-mode. Alasan return internal admin saja. Alasan lengkap tercatat
                // di audit di bawah.
                'note' => $dariDiteruskan
                    ? 'Dikembalikan admin dari Diteruskan ke '.$this->frasaPemeriksaan($report->ai_mode).' untuk pemeriksaan ulang.'
                    : 'Dikembalikan admin ke '.$this->frasaPemeriksaan($report->ai_mode),
                'admin_id' => auth('admin')->id(),
                'ip_address' => request()->ip(),
            ]);

            // Aksi laporan masuk jejak audit. Jejak recall — sebut asal diteruskan.
            // Alasan return (internal) ikut detail audit — bila laporan dihapus permanen,
            // alasan recall tidak hilang total.
            AdminAuditLog::catat(auth('admin')->id(), 'kembalikan_laporan', $segar->tracking_code.' → diperiksa_ai'.($dariDiteruskan
                ? ' (dikembalikan dari diteruskan — surat pengantar mungkin sudah dicetak. Alasan: '.($validated['alasan'] ?? '').')'
                : ''));

            return Report::STATUS_AI;
        });

        if ($hasil === 'alasan_wajib') {
            return back()->with('error', 'Laporan yang sudah diteruskan hanya bisa dikembalikan dengan alasan (minimal 10 karakter) — surat pengantar mungkin sudah dicetak.');
        }

        if ($hasil === null) {
            $statusKini = $report->fresh()->status;

            return back()->with('error', 'Laporan berstatus "'.Report::statusLabels()[$statusKini].'" tidak bisa dikembalikan ke pemeriksaan.');
        }

        // Laporan yang dikembalikan ke diperiksa_ai harus langsung dianalisis —
        // sebelumnya ia duduk di status itu tanpa analisis apa pun sampai admin ingat
        // menekan "Jalankan Ulang Analisis".
        $hasilAnalisis = $this->jalankanAnalisisSesudahAksi($report, 'kembalikan laporan', $sisaKuotaDetik);

        if ($hasilAnalisis !== 'ok') {
            $segar = $report->fresh();
            $statusKini = $segar !== null ? (Report::statusLabels()[$segar->status] ?? $segar->status) : 'tidak ditemukan';

            // Pesan gagal sadar-mode.
            $labelAnalisis = $this->labelAnalisis($segar?->ai_mode);

            $pesan = match ($hasilAnalisis) {
                // Hunt 26 A-S1/B-S1: status sudah dikembalikan,
                // analisisnya yang tidak dijalankan (kuota habis).
                'kuota_habis' => $this->pesanKuotaAnalisisHabis($report, 'sudah dikembalikan ke tahap pemeriksaan', $sisaKuotaDetik),
                'sistem_sibuk' => $this->pesanSistemSibukAnalisis($report, 'sudah dikembalikan ke tahap pemeriksaan'),
                'gagal_regresi' => 'Laporan '.$report->tracking_code.' dikembalikan, tetapi '.$labelAnalisis.' gagal dijalankan — laporan kembali berstatus Baru Masuk. Silakan jalankan ulang analisis dari halaman detail.',
                // Hasil lama tetap tampil — jangan klaim kosong.
                'gagal_tanpa_analisis' => 'Laporan '.$report->tracking_code.' dikembalikan, tetapi '.$labelAnalisis.' gagal dijalankan — laporan tidak mendapat hasil analisis baru (kegagalan tercatat di riwayat; hasil lama, bila ada, tetap tampil). Silakan jalankan ulang analisis dari halaman detail.',
                'keputusan_admin' => 'Laporan '.$report->tracking_code.' dikembalikan, tetapi statusnya sudah berubah menjadi "'.$statusKini.'" oleh admin lain — silakan muat ulang halaman.',
                default => 'Laporan '.$report->tracking_code.' dikembalikan, tetapi '.$labelAnalisis.' gagal dijalankan. Silakan jalankan ulang analisis dari halaman detail.',
            };

            return back()->with('error', $pesan);
        }

        return back()->with('success', 'Laporan '.$report->tracking_code.' dikembalikan ke pemeriksaan dan sudah dianalisis ulang.');
    }

    /** Kuota analisis manual bersama per akun+laporan (Hunt 26
     * A-S1/B-S1): maks. 5 per 600 detik untuk SEMUA pemicu manual —
     * tombol analisis ulang, kembalikan, edit ke diperiksa_ai, dan
     * setujui baru → AI. Siklus status tidak lagi melewati kuota
     * tombolnya. */
    private const ANALISIS_KUOTA_MAKS = 5;

    private const ANALISIS_KUOTA_DETIK = 600; // 10 menit

    /** Reservasi satu slot kuota analisis atomik di bawah Cache::lock
     * per akun+laporan (cek + hit di dalam lock — gelombang paralel
     * tidak sama-sama lolos cek). Mengembalikan
     * ['jenis' => 'tereservasi', 'sisa' => 0,
     *  'kedaluwarsa_jendela' => epoch] bila slot tereservasi (analisis
     * boleh jalan), atau ['jenis' => 'habis'|'sibuk', 'sisa' => detik]
     * bila tidak. Hunt 30 B-r03: kedaluwarsa jendela dibawa ke refund
     * supaya refund basi tidak memotong jendela baru reservasi lain.
     * Hunt 27 A-r03/B-r1/C-r02: lock sibuk BUKAN kuota habis —
     * keduanya dibedakan di pesan + audit pemanggil (gagal-tertutup
     * tetap: analisis tidak dijalankan). */
    private function reservasiKuotaAnalisis(Report $report): array
    {
        $kunci = 'analisis-ulang:'.auth('admin')->id().':'.$report->id;

        try {
            return Cache::lock('analisis-ulang-kunci:'.auth('admin')->id().':'.$report->id, 10)
                ->block(5, function () use ($kunci) {
                    if (RateLimiter::attempts($kunci) >= self::ANALISIS_KUOTA_MAKS) {
                        return ['jenis' => 'habis', 'sisa' => max(1, RateLimiter::availableIn($kunci))];
                    }

                    RateLimiter::hit($kunci, self::ANALISIS_KUOTA_DETIK);

                    return [
                        'jenis' => 'tereservasi',
                        'sisa' => 0,
                        'kedaluwarsa_jendela' => time() + RateLimiter::availableIn($kunci),
                    ];
                });
        } catch (LockTimeoutException) {
            return ['jenis' => 'sibuk', 'sisa' => 60];
        }
    }

    /** Pemicu analisis manual yang dikenal — kunci dedup audit
     * penolakan menyertakan pemicu (Hunt 29 B-r06), dan daftar ini
     * yang dibersihkan saat slot kembali/analisis berhasil. */
    private const PEMICU_ANALISIS = [
        'tombol analisis ulang',
        'aksi admin (kembalikan laporan)',
        'aksi admin (ubah laporan)',
        'aksi admin (setujui laporan)',
    ];

    private function kunciDedupPenolakanAnalisis(Report $report, string $pemicu, bool $sibuk): string
    {
        return 'analisis-penolakan-audit:'.auth('admin')->id().':'.$report->id
            .':'.($sibuk ? 'sibuk' : 'habis')
            .':'.substr(hash('sha256', $pemicu), 0, 12);
    }

    /** Hapus dedup audit penolakan kuota analisis (semua pemicu+jenis,
     * termasuk kunci lama tanpa pemicu) — dipanggil saat slot kembali
     * atau analisis berhasil supaya episode penolakan berikutnya
     * tercatat lagi (Hunt 29 B-r06). Fail-soft. */
    private function hapusDedupPenolakanKuotaAnalisis(Report $report): void
    {
        try {
            foreach ([false, true] as $sibuk) {
                Cache::forget('analisis-penolakan-audit:'.auth('admin')->id().':'.$report->id.':'.($sibuk ? 'sibuk' : 'habis'));
                foreach (self::PEMICU_ANALISIS as $pemicu) {
                    Cache::forget($this->kunciDedupPenolakanAnalisis($report, $pemicu, $sibuk));
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Hapus dedup audit penolakan kuota analisis gagal', ['jenis' => class_basename($e), 'report_id' => $report->id]);
        }
    }

    /** Audit penolakan kuota/sibuk terdedup (Hunt 28 A-r08): TTL
     * persis sisa kuota (tanpa lantai 60 detik yang menelan episode
     * berikutnya); kunci dedup dilepas bila audit gagal supaya
     * penolakan berikutnya tetap bisa tercatat.
     * Hunt 29 B-r06: kunci dedup menyertakan PEMICU (tombol vs
     * Setujui dll. tidak saling menelan), dan SELURUH audit penolakan
     * fail-soft — Cache::add/forget yang melempar tidak menjadi 500
     * sesudah aksi status commit, hanya log peringatan. */
    private function auditPenolakanKuotaAnalisis(Report $report, string $pemicu, array $reservasi): void
    {
        try {
            $sibuk = $reservasi['jenis'] === 'sibuk';
            $kunci = $this->kunciDedupPenolakanAnalisis($report, $pemicu, $sibuk);
            if (! Cache::add($kunci, 1, $sibuk ? 60 : max(1, (int) $reservasi['sisa']))) {
                return;
            }
            try {
                AdminAuditLog::catat((int) auth('admin')->id(), 'analisis_ulang_laporan',
                    'Analisis laporan '.$report->tracking_code.' dipicu '.$pemicu.' tidak dijalankan — '
                    .($sibuk
                        ? 'sistem sibuk (kunci kuota analisis sedang dipakai permintaan lain), bukan kuota habis.'
                        : 'kuota analisis '.self::ANALISIS_KUOTA_MAKS.' kali per '.self::frasaJendelaKuota(self::ANALISIS_KUOTA_DETIK).' per akun+laporan habis.'));
            } catch (\Throwable $e) {
                try {
                    Cache::forget($kunci);
                } catch (\Throwable) {
                }
                Log::warning('Audit penolakan kuota analisis gagal dicatat', ['jenis' => class_basename($e), 'report_id' => $report->id]);
            }
        } catch (\Throwable $e) {
            Log::warning('Audit penolakan kuota analisis gagal (dedup cache)', ['jenis' => class_basename($e), 'report_id' => $report->id]);
        }
    }

    /** Kembalikan satu slot RateLimiter dengan aman (Hunt 29 B-r04):
     * di bawah lock kuota yang sama dengan reservasi bila ada, dan
     * HANYA bila attempts > 0 serta timer jendela asal masih hidup —
     * decrement pada kunci kosong/kedaluwarsa membuat attempts -1
     * (kuota efektif +1 di jendela berikutnya). Hasil decrement yang
     * tetap negatif (jendela kedaluwarsa persis di tengah) dibersihkan
     * supaya tidak memberi kuota ekstra. Fail-soft: refund gagal =
     * slot tetap terbakar (gagal-tertutup), bukan 500.
     * Hunt 30 B-r03: bila cap kedaluwarsa jendela reservasi asal
     * diberikan, refund HANYA memotong jendela yang kedaluwarsanya
     * sama (toleransi 2 detik untuk granularitas timer) — refund yang
     * mendarat sesudah jendela asal lewat tidak lagi men-decrement
     * jendela BARU milik reservasi lain. */
    private function kembalikanSlotRateLimiter(string $kunci, int $detikJendela, ?string $kunciLock = null, ?int $kedaluwarsaJendela = null): void
    {
        $kerja = function () use ($kunci, $detikJendela, $kedaluwarsaJendela) {
            if (RateLimiter::attempts($kunci) <= 0) {
                return;
            }
            $sisaJendela = RateLimiter::availableIn($kunci);
            if ($sisaJendela <= 0) {
                return;
            }
            if ($kedaluwarsaJendela !== null
                && abs((time() + $sisaJendela) - $kedaluwarsaJendela) > 2) {
                // Jendela yang hidup bukan jendela reservasi asal
                // (sudah berganti) — slot asal hangus bersama
                // jendelanya, jangan potong slot reservasi lain.
                return;
            }
            $hasil = RateLimiter::decrement($kunci, $detikJendela);
            if ($hasil < 0 || RateLimiter::attempts($kunci) < 0) {
                RateLimiter::clear($kunci);
            }
        };

        try {
            if ($kunciLock !== null) {
                Cache::lock($kunciLock, 10)->block(5, $kerja);
            } else {
                $kerja();
            }
        } catch (\Throwable $e) {
            Log::warning('Kembalikan slot kuota gagal', ['jenis' => class_basename($e)]);
        }
    }

    private function kembalikanSlotKuotaAnalisis(Report $report, ?int $kedaluwarsaJendela = null): void
    {
        $this->kembalikanSlotRateLimiter(
            'analisis-ulang:'.auth('admin')->id().':'.$report->id,
            self::ANALISIS_KUOTA_DETIK,
            'analisis-ulang-kunci:'.auth('admin')->id().':'.$report->id,
            $kedaluwarsaJendela
        );
        // Slot kembali = episode penolakan berikutnya harus tercatat
        // lagi (Hunt 29 B-r06).
        $this->hapusDedupPenolakanKuotaAnalisis($report);
    }

    /** Pesan kuota analisis habis sesudah aksi status sudah terjadi
     * (Hunt 26 A-S1/B-S1 + C-r05): aksi statusnya jujur disebut
     * sudah terjadi, analisisnya tidak dijalankan, waktu dari sisa
     * kuota dibulatkan ke atas — bukan janji mutlak 10 menit.
     * Hunt 27 A-r03: klaim tahap laporan dibaca dari status segar,
     * bukan diasumsikan masih di tahap pemeriksaan. */
    private function pesanKuotaAnalisisHabis(Report $report, string $aksiSudahTerjadi, ?int $sisaDetik): string
    {
        $menit = max(1, (int) ceil(($sisaDetik ?? self::ANALISIS_KUOTA_DETIK) / 60));

        return 'Laporan '.$report->tracking_code.' '.$aksiSudahTerjadi.', tetapi analisis tidak dijalankan karena kuota analisis '
            .self::ANALISIS_KUOTA_MAKS.' kali per '.self::frasaJendelaKuota(self::ANALISIS_KUOTA_DETIK).' per akun+laporan sudah habis. Coba lagi setelah ±'.$menit
            .' menit; '.$this->frasaStatusSegarAnalisis($report);
    }

    /** Pesan lock kuota sibuk sesudah aksi status (Hunt 27
     * A-r03/B-r1/C-r02): sistem sibuk, bukan kuota habis — coba
     * ulang sebentar lagi bisa berhasil. */
    private function pesanSistemSibukAnalisis(Report $report, string $aksiSudahTerjadi): string
    {
        return 'Laporan '.$report->tracking_code.' '.$aksiSudahTerjadi.', tetapi analisis tidak dijalankan karena sistem sedang sibuk memproses permintaan lain (bukan kuota habis). Coba lagi sebentar lagi; '
            .$this->frasaStatusSegarAnalisis($report);
    }

    /** Frasa status laporan dari baris segar untuk pesan analisis
     * tidak dijalankan. */
    private function frasaStatusSegarAnalisis(Report $report): string
    {
        $segar = $report->fresh();

        if ($segar !== null && in_array($segar->status, [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN], true)) {
            return 'laporan tetap di tahap pemeriksaan.';
        }

        return 'status laporan saat ini "'.($segar !== null ? (Report::statusLabels()[$segar->status] ?? $segar->status) : 'tidak ditemukan').'".';
    }

    /** Jalankan analisis AI sinkron sesudah aksi admin menaruh laporan di diperiksa_ai
     * (returnReport + updateReport edit ke diperiksa_ai + approveReport baru → AI).
     * Dipanggil sesudah transaksi aksi commit. Hunt 26 A-S1/B-S1:
     * kuota bersama direservasi dulu — kuota habis mengembalikan
     * 'kuota_habis' TANPA menjalankan analisis (laporan tetap di
     * diperiksa_ai, $sisaKuotaDetik terisi untuk pesan pemanggil),
     * dan analisis yang dipicu aksi ini diaudit sebagai analisis
     * juga (tambahan di atas audit aksi pemicunya). Kode lain:
     * 'ok' / 'sistem_sibuk' / 'gagal_regresi' / 'keputusan_admin' /
     * 'gagal_tanpa_analisis'.
     *
     * Hunt 27 A-r03/B-r1: status segar dicek SEBELUM reservasi —
     * analisis yang tidak akan pernah jalan (status sudah lewat
     * tahap analisis) tidak membakar slot kuota dan tidak menulis
     * audit analisis; audit penolakan kuota/sibuk didedup per
     * akun+laporan per jendela supaya siklus status sesudah kuota
     * habis tidak menumpuk baris audit yang sama. */
    private function jalankanAnalisisSesudahAksi(Report $report, string $pemicu, ?int &$sisaKuotaDetik = null): string
    {
        $sisaKuotaDetik = null;

        $segarAwal = $report->fresh();
        if ($segarAwal === null
            || ! in_array($segarAwal->status, [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN], true)) {
            return 'keputusan_admin';
        }

        $reservasi = $this->reservasiKuotaAnalisis($report);

        if ($reservasi['jenis'] !== 'tereservasi') {
            $sisaKuotaDetik = $reservasi['sisa'];
            $sibuk = $reservasi['jenis'] === 'sibuk';

            $this->auditPenolakanKuotaAnalisis($report, 'aksi admin ('.$pemicu.')', $reservasi);

            return $sibuk ? 'sistem_sibuk' : 'kuota_habis';
        }

        $hasil = $this->jalankanAnalisisTerkunciKuota($report);

        if ($hasil === 'keputusan_admin_tanpa_analisis') {
            // Race status sesudah reservasi, SEBELUM hitungan:
            // analisis tidak pernah jalan — slot kuota kembali
            // (hanya dari jendela reservasi ini, Hunt 30 B-r03),
            // tanpa audit analisis.
            $this->kembalikanSlotKuotaAnalisis($report, $reservasi['kedaluwarsa_jendela'] ?? null);

            return 'keputusan_admin';
        }

        if ($hasil === 'ok') {
            // Analisis berhasil = episode penolakan berikutnya harus
            // tercatat lagi (Hunt 29 B-r06).
            $this->hapusDedupPenolakanKuotaAnalisis($report);
        }

        $segar = $report->fresh();
        AdminAuditLog::catat((int) auth('admin')->id(), 'analisis_ulang_laporan',
            'Analisis laporan '.$report->tracking_code.' dipicu aksi admin ('.$pemicu.') — '
            .match ($hasil) {
                'ok' => 'berhasil (mode '.($segar?->ai_mode ?? 'aturan').').',
                // Hunt 30 A-r03: analisis benar-benar jalan (Gemini
                // terpanggil bila kunci ada) lalu hasilnya dibuang
                // karena status berubah — slot tetap terbakar dan
                // audit menyebutnya, bukan refund senyap.
                'keputusan_admin_dibuang' => 'hasilnya dibuang karena status laporan berubah saat analisis berjalan (analisis sudah dijalankan, slot kuota tetap terhitung).',
                'keputusan_admin' => 'tidak menghasilkan analisis baru (status sudah berubah oleh admin lain).',
                default => 'gagal dijalankan / tidak menghasilkan analisis baru.',
            });

        return $hasil === 'keputusan_admin_dibuang' ? 'keputusan_admin' : $hasil;
    }

    /** Badan analisis sesudah kuota tereservasi (dipisah supaya audit
     * di jalankanAnalisisSesudahAksi membungkus semua kode hasil). */
    private function jalankanAnalisisTerkunciKuota(Report $report): string
    {
        $segarAwal = $report->fresh();
        if ($segarAwal === null
            || ! in_array($segarAwal->status, [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN], true)) {
            return 'keputusan_admin_tanpa_analisis';
        }

        // Hunt 31 B-r10: cap versi + waktu analisis SEBELUM dispatch.
        // 'ok' dari keadaan segar sesudah kegagalan hanya sah bila
        // salah satunya benar-benar naik — ai_analyzed_at lama yang
        // sekadar tidak null (hasil analisis sebelumnya, status
        // dimajukan manual ke menunggu_admin) bukan bukti analisis
        // baru dan tidak boleh menelan kegagalan jadi keberhasilan.
        $versiSebelumAnalisis = (int) ($segarAwal->ai_version ?? 0);
        $analyzedAtSebelumAnalisis = $segarAwal->ai_analyzed_at?->toDateTimeString();

        try {
            // Hunt 29 A-r10/B-r05: bedakan hasil service "status sudah
            // berubah/lewat tahap" (race sesudah cek segar terakhir di
            // atas) dari kegagalan analisis — yang pertama slotnya
            // kembali + tanpa audit analisis di pemanggil.
            $hasilService = app(AiAgentService::class)->analyzeDenganHasil($report->fresh() ?? $report);
            if ($hasilService === AiAgentService::HASIL_OK) {
                return 'ok';
            }
            if ($hasilService === AiAgentService::HASIL_STATUS_BERUBAH) {
                return 'keputusan_admin_tanpa_analisis';
            }
            if ($hasilService === AiAgentService::HASIL_DIBUANG_STATUS_BERUBAH) {
                return 'keputusan_admin_dibuang';
            }
        } catch (\Throwable) {
            Log::warning('Analisis AI sesudah aksi admin gagal (H12-M3).', [
                'report_id' => $report->id,
            ]);
        }

        $segar = $report->fresh();

        if ($segar === null) {
            return 'keputusan_admin';
        }

        // Analisis dimenangkan proses lain (duplikat basi ditolak tapi pemenangnya
        // menulis hasil BARU): tujuan tercapai. Hunt 31 B-r10:
        // wajib bukti hasil baru dibanding cap sebelum dispatch
        // (versi naik, atau ai_analyzed_at maju dari sebelumnya) —
        // timestamp lama saja tidak cukup.
        $analyzedAtSegar = $segar->ai_analyzed_at?->toDateTimeString();
        $adaHasilBaru = (int) ($segar->ai_version ?? 0) > $versiSebelumAnalisis
            || ($analyzedAtSegar !== null
                && ($analyzedAtSebelumAnalisis === null || $analyzedAtSegar > $analyzedAtSebelumAnalisis));
        if ($segar->status === Report::STATUS_ADMIN && $adaHasilBaru) {
            return 'ok';
        }

        if (in_array($segar->status, [Report::STATUS_TERUSKAN, Report::STATUS_TOLAK, Report::STATUS_SELESAI], true)) {
            return 'keputusan_admin';
        }

        if ($segar->status === Report::STATUS_BARU) {
            return 'gagal_regresi';
        }

        return 'gagal_tanpa_analisis';
    }

    /** Label analisis sadar-mode: tanpa kunci Gemini agen jalan dalam Mode Aturan, jadi
     * label tidak boleh mengklaim AI. */
    private function labelAnalisis(?string $aiMode): string
    {
        if ($aiMode === 'aturan') {
            return 'Analisis (Mode Aturan)';
        }

        if ($aiMode === 'gemini') {
            return 'Analisis AI';
        }

        return trim((string) config('services.gemini.key')) !== ''
            ? 'Analisis AI'
            : 'Analisis (Mode Aturan)';
    }

    /** Frasa "pemeriksaan..." sadar-mode untuk catatan riwayat. */
    private function frasaPemeriksaan(?string $aiMode): string
    {
        // Frasa ini masuk catatan riwayat yang dibaca warga (Lacak/Riwayat) — generik
        // saja, tanpa kata AI /Mode Aturan, konsisten dengan label publik "Menunggu
        // Verifikasi".
        return 'pemeriksaan awal';
    }

    /** Baca + amankan parameter filter GET admin. Sama seperti filter publik: yang tidak
     * valid diabaikan, halaman tetap 200. */
    private function parseFilterAdmin(Request $request): array
    {
        // input() (query + body): ekspor CSV kini POST membawa filter di body form;
        // daftar GET tetap sama.
        $q = $request->input('q');
        $q = is_string($q) ? trim(mb_substr($q, 0, 100)) : null;

        $status = $request->input('status');
        $status = is_string($status) && array_key_exists($status, Report::statusLabels())
            ? $status
            : null;

        return [
            'q' => $q,
            'category_id' => $this->filterIdAdmin($request->input('category_id'), Category::class),
            'district_id' => $this->filterIdAdmin($request->input('district_id'), District::class),
            // ZIP #123: filter desa supaya tautan peringatan pola
            // membuka daftar yang tepat (kategori+kecamatan+desa).
            'village_id' => $this->filterIdAdmin($request->input('village_id'), Village::class),
            'status' => $status,
        ];
    }

    private function filterIdAdmin(mixed $value, string $model): ?int
    {
        // Hunt 28 B-r11: digit utuh saja — "1.9"/"1e1" tidak menjadi 1/10.
        if (! ((is_int($value) && $value > 0) || (is_string($value) && ctype_digit($value) && (int) $value > 0))) {
            return null;
        }

        // ID yang tidak ada di tabel = filter tidak valid → diabaikan, konsisten dengan
        // status yang tidak dikenal (bukan daftar kosong).
        return $model::where('id', (int) $value)->exists() ? (int) $value : null;
    }

    /** Urutan default daftar laporan admin: baru masuk dulu. Dipakai daftar Laporan,
     * Dasbor, dan Laporan Hari Ini. */
    private function urutMendesakDulu($query)
    {
        return $query->orderByRaw(
            'CASE WHEN status = ? THEN 0 ELSE 1 END',
            [Report::STATUS_BARU]
        )->orderByRaw(
            // Hunt 25 B-r7: urgensi kosong = sedang (definisi kanonis
            // urgencyOrDefault), bukan rendah.
            'CASE WHEN urgency = ? THEN 0 WHEN urgency = ? OR urgency IS NULL THEN 1 ELSE 2 END',
            [Report::URGENSI_TINGGI, Report::URGENSI_SEDANG]
            // Tiebreaker id sesudah latest() — daftar dasbor (limit 10) + /admin/laporan +
            // hari-ini (paginasi) memakai urutan ini; tanpa tiebreaker, baris sedetik yang
            // sama berurutan tak tentu.
        )->latest()->orderBy('id', 'desc');
    }

    /** Terapkan filter admin (pencarian literal + kategori + kecamatan + status). */
    private function terapkanFilterAdmin($query, array $filters): void
    {
        if (! empty($filters['q'])) {
            // Hunt 24 A-r02: escape literal dengan '!' + klausa ESCAPE
            // eksplisit. Backslash bukan escape bawaan LIKE di SQLite
            // (\% tetap wildcard), sedangkan ESCAPE '!' berlaku sama di
            // SQLite dan MySQL; '!' sendiri ikut di-escape (!!).
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw("title like ? escape '!'", [$term])
                    ->orWhereRaw("description like ? escape '!'", [$term])
                    ->orWhereRaw("tracking_code like ? escape '!'", [$term]);
            });
        }

        if ($filters['category_id'] !== null) {
            $query->where('category_id', $filters['category_id']);
        }

        if ($filters['district_id'] !== null) {
            $query->where('district_id', $filters['district_id']);
        }

        if (($filters['village_id'] ?? null) !== null) {
            $query->where('village_id', $filters['village_id']);
        }

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }
    }

    /** Marker peta admin: data laporan sungguhan + tautan ke detail admin. */
    private function markersAdmin($reports): array
    {
        return $reports->map(fn (Report $report) => $this->markerAdmin($report))
            ->filter()
            ->values()
            ->all();
    }

    /** Satu marker admin, atau null bila laporannya tanpa jangkar valid. */
    private function markerAdmin(Report $report): ?array
    {
        $jangkar = MapController::anchorCoordinates($report);

        if ($jangkar === null) {
            return null;
        }

        return [
            'id' => $report->id,
            'kode' => $report->tracking_code,
            'judul' => $report->title,
            'kategori' => $report->category?->name ?? '—',
            'kecamatan' => $report->district?->name ?? '—',
            'desa' => $report->village?->name ?? '—',
            'status' => Report::statusLabels()[$report->status] ?? $report->status,
            'urgency' => $report->urgencyLabel(),
            'lat' => $jangkar[0],
            'lng' => $jangkar[1],
            'warna' => $this->warnaPinAdmin($report),
            'is_demo' => $report->isDemoEfektif(),
            'url' => route('admin.reports.show', $report),
        ];
    }

    /** Warna pin admin sama dengan Report::mapMarkerColor(): selesai hijau, baru
     * masuk/mendesak merah, selain itu kuning. */
    private function warnaPinAdmin(Report $report): string
    {
        if ($report->status === Report::STATUS_SELESAI) {
            return '#16a34a';
        }

        if ($report->status === Report::STATUS_TOLAK) {
            return '#6b7280';
        }

        if ($report->status === Report::STATUS_BARU
            || $report->urgencyOrDefault() === Report::URGENSI_TINGGI) {
            return '#dc2626';
        }

        return '#eab308';
    }

    /** Apakah laporan ini demo — delegasi ke SATU definisi bersama
     * Report::isDemoEfektif() (Hunt 24 A-S1/B-S1): bertanda is_demo ATAU
     * laporan lama akun demo yang belum bertanda. Dipakai blokir edit,
     * pemicu latch, approve, dan complete supaya tidak ada definisi ganda. */
    private function laporanDemo(Report $report): bool
    {
        return $report->isDemoEfektif();
    }

    /** Hunt 23 B-S1/A-r02: nyalakan latch demo-keluar DI DALAM transaksi
     * transisi ke diteruskan/selesai untuk laporan non-demo bukan akun
     * demo — jangan menunggu kunjungan publik pertama (approve lalu
     * return/hapus sebelum beranda dibuka tidak lagi menghidupkan demo).
     * Backfill malas HomeController::demoSudahKeluar() tetap ada untuk
     * instalasi lama. Panggil sesudah status baru tersimpan, masih di
     * dalam transaksi yang sama. */
    private function nyalakanLatchBilaPemicu(Report $segar, string $statusBaru): void
    {
        if (! in_array($statusBaru, [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI], true)) {
            return;
        }

        if ($this->laporanDemo($segar)) {
            return;
        }

        Setting::nyalakanDemoLatch();
    }

    /** Hunt 23 B-r7: ambil maks. 500 marker admin BERJANGKAR terbaru +
     * penanda terpotong yang jujur. Query diambil per potongan sampai
     * terkumpul 501 marker berjangkar atau baris habis — baris tanpa
     * jangkar di antara 500 terbaru tidak menggeser marker berjangkar
     * yang lebih tua keluar diam-diam.
     *
     * @return array{0: array, 1: bool} [markers, petaTerbatas] */
    private function ambilMarkerAdminTerbatas($query): array
    {
        $markers = [];
        $offset = 0;
        // Hunt 24 B-r2: batas atas pemindaian 10 potongan (5.000 baris),
        // sama seperti API peta/beranda.
        $potongan = 0;

        while (count($markers) <= MapController::BATAS_PENANDA_PETA && $potongan < 10) {
            $potongan++;
            $laporanPeta = (clone $query)
                ->latest()
                ->orderBy('id', 'desc')
                ->offset($offset)
                ->limit(MapController::BATAS_PENANDA_PETA)
                ->get();

            if ($laporanPeta->isEmpty()) {
                break;
            }

            $offset += $laporanPeta->count();
            $markers = array_merge($markers, $this->markersAdmin($laporanPeta));

            if ($laporanPeta->count() < MapController::BATAS_PENANDA_PETA) {
                break;
            }
        }

        $petaTerbatas = count($markers) > MapController::BATAS_PENANDA_PETA
            || ($potongan >= 10 && (clone $query)->count() > $offset);

        return [array_slice($markers, 0, MapController::BATAS_PENANDA_PETA), $petaTerbatas];
    }

    /** Hunt 23 A-S2: serialisasi kuota pengumuman aktif. Kuota global
     * tidak punya satu baris jangkar (pengumuman baru belum punya baris),
     * jadi kunci cache global mengelilingi transaksi hitung-lalu-simpan
     * (pola denganKunciEmail); lockForUpdate baris pengumuman di dalam
     * transaksi jadi lapis kedua di MySQL. Timeout kunci = sentinel
     * 'sibuk', pemanggil membalas pesan jujur. */
    private function denganKunciKuotaPengumuman(callable $kerja): mixed
    {
        try {
            return Cache::lock('kuota-pengumuman-aktif', 30)->block(5, $kerja);
        } catch (LockTimeoutException) {
            return 'sibuk';
        }
    }

    // Laporan: verifikasi + kelola

    public function editReport(Report $report)
    {
        // Opsi status "selesai" hanya ditawarkan ke peran yang boleh menandai selesai
        // (admin/petugas) — moderator memeriksa laporan, bukan menyelesaikannya.
        // Penegakan server-side-nya di updateReport().
        $opsiStatus = $this->statusYangBisaDipilih($report->status);
        if (! auth('admin')->user()?->boleh('laporan.selesai')
            && $report->status !== Report::STATUS_SELESAI) {
            unset($opsiStatus[Report::STATUS_SELESAI]);
        }

        // Hunt 23 B-S2: dropdown edit laporan demo tidak menawarkan
        // diteruskan/selesai (blokir approve/complete r15 tidak boleh
        // dilewati lewat form edit). Status saat ini tetap ditawarkan
        // bila demo lama sudah terlanjur di status itu, supaya edit isi
        // lain tanpa pindah status tetap bisa disimpan.
        if ($this->laporanDemo($report)) {
            foreach ([Report::STATUS_TERUSKAN, Report::STATUS_SELESAI] as $statusDemo) {
                if ($report->status !== $statusDemo) {
                    unset($opsiStatus[$statusDemo]);
                }
            }
        }

        return view('admin.reports.edit', [
            'report' => $report->load(['category.institution', 'district', 'village', 'institution', 'aiCategory.institution', 'user:id,is_demo']),
            // Saran otomatis sebagai info di form ubah.
            'effectiveInstitution' => $report->dinasEfektif(),
            // Arah (a): dropdown hanya menawarkan status yang memang bisa dipilih dari
            // status saat ini (bukan semua status) — menunggu_admin tidak ditawarkan
            // untuk laporan baru_masuk.
            'statusLabels' => $opsiStatus,
            'urgencyLabels' => Report::urgencyLabels(),
            'institutions' => Institution::orderBy('name')->get(),
            // Tiebreaker id.
            'histories' => $report->statusHistories()->orderByDesc('created_at')->orderBy('id', 'desc')->get(),
            'badgeBaru' => $this->badgeAntrean(),
            // Hunt 30 C-r07: angka kuota analisis dari konstanta
            // penegakannya, bukan hardcode Blade.
            'analisisKuotaMaks' => self::ANALISIS_KUOTA_MAKS,
            'analisisKuotaJendela' => self::frasaJendelaKuota(self::ANALISIS_KUOTA_DETIK),
        ]);
    }

    /** Token versi isi laporan (hash field yang bisa diubah form edit saat form dirender;
     * pola versiCerita). */
    public static function versiLaporan(Report $report): string
    {
        return hash('sha256', json_encode([
            $report->status,
            $report->urgencyOrDefault(),
            (bool) $report->is_darurat,
            $report->kronologi,
            $report->dampak,
            $report->aspirasi,
            $report->institution_id !== null ? (int) $report->institution_id : null,
        ]));
    }

    public function updateReport(Request $request, Report $report)
    {
        $validated = $this->validasiPerubahanLaporan($request, $report);

        // Memindahkan laporan ke selesai lewat form ubah sama dengan tombol Tandai
        // Selesai — hanya peran laporan.selesai (admin/petugas).
        if ($validated['status'] === Report::STATUS_SELESAI
            && $report->status !== Report::STATUS_SELESAI
            && ! auth('admin')->user()?->boleh('laporan.selesai')) {
            abort(403, 'Peran Anda tidak bisa menandai laporan selesai.');
        }

        // Token versi isi wajib — form lama/tab basi tanpa token, atau isi segar sudah
        // berbeda (admin lain menyimpan duluan), ditolak dengan pesan segar sebelum
        // menulis apa pun.
        $tokenVersi = $request->input('versi_laporan');
        $tokenVersi = is_string($tokenVersi) && $tokenVersi !== '' ? $tokenVersi : null;

        if ($tokenVersi === null
            || ! hash_equals(self::versiLaporan($report->fresh() ?? $report), $tokenVersi)) {
            return back()
                ->with('error', 'Laporan '.$report->tracking_code.' sudah diubah admin lain sejak halaman ini dibuka — muat ulang halaman sebelum mengedit lagi, supaya perubahan admin lain tidak tertimpa.')
                ->withInput();
        }

        // TerapkanPerubahanLaporan membaca ulang status di dalam ImmediateTransaction.
        // Bila status sudah berubah sejak validasi (klik ganda / dua admin bersamaan),
        // perubahan ditolak rapi tanpa riwayat/audit ganda.
        $hasilTerap = $this->terapkanPerubahanLaporan($report, $validated, $tokenVersi);

        if ($hasilTerap === 'demo') {
            return back()
                ->with('error', 'Laporan contoh (DATA DEMO) tidak dapat disetujui, diteruskan, atau ditandai selesai.')
                ->withInput();
        }

        if ($hasilTerap === 'diteruskan_tolak') {
            return back()
                ->with('error', 'Laporan yang sudah diteruskan tidak bisa ditolak lagi — surat pengantar mungkin sudah dicetak dan tidak bisa ditarik kembali.')
                ->withInput();
        }

        if ($hasilTerap === 'tanpa_dinas') {
            return back()
                ->with('error', 'Laporan '.$report->tracking_code.' tidak bisa diteruskan: tidak ada dinas tujuan yang bisa ditentukan — pilih dinas tujuan secara manual sebelum meneruskan.')
                ->withInput();
        }

        // Catatan tanpa perubahan lain tidak disimpan — katakan terus terang, jangan
        // flash "berhasil" palsu.
        if ($hasilTerap === 'catatan_tanpa_perubahan') {
            return back()
                ->with('error', 'Tidak ada perubahan pada laporan '.$report->tracking_code.' — catatan tidak disimpan. Catatan hanya tercatat bila disertai perubahan status/isi laporan.')
                ->withInput();
        }

        if ($hasilTerap === 'basi') {
            return back()
                ->with('error', 'Laporan '.$report->tracking_code.' sudah diubah admin lain sejak halaman ini dibuka — muat ulang halaman sebelum mengedit lagi, supaya perubahan admin lain tidak tertimpa.')
                ->withInput();
        }

        if ($hasilTerap !== true) {
            return back()
                ->with('error', 'Laporan '.$report->tracking_code.' sudah berubah statusnya — muat ulang halaman dan coba lagi.')
                ->withInput();
        }

        // Edit yang memindahkan laporan ke diperiksa_ai harus langsung dianalisis (pola
        // returnReport/approveReport) — sebelumnya laporan bisa sampai diteruskan tanpa
        // pernah dianalisis.
        if ($validated['status'] === Report::STATUS_AI && $report->status !== Report::STATUS_AI) {
            $hasilAnalisis = $this->jalankanAnalisisSesudahAksi($report, 'ubah laporan', $sisaKuotaDetik);

            if ($hasilAnalisis !== 'ok') {
                $segar = $report->fresh();
                $statusKini = $segar !== null ? (Report::statusLabels()[$segar->status] ?? $segar->status) : 'tidak ditemukan';

                // Pesan gagal sadar-mode.
                $labelAnalisis = $this->labelAnalisis($segar?->ai_mode);

                $pesan = match ($hasilAnalisis) {
                    // Hunt 26 A-S1/B-S1: perubahan + pindah status
                    // sudah terjadi, analisisnya tidak dijalankan.
                    'kuota_habis' => $this->pesanKuotaAnalisisHabis($report, 'berhasil diperbarui dan dipindah ke tahap pemeriksaan', $sisaKuotaDetik),
                    'sistem_sibuk' => $this->pesanSistemSibukAnalisis($report, 'berhasil diperbarui dan dipindah ke tahap pemeriksaan'),
                    'gagal_regresi' => 'Laporan '.$report->tracking_code.' berhasil diperbarui, tetapi '.$labelAnalisis.' gagal dijalankan — laporan kembali berstatus Baru Masuk. Silakan jalankan ulang analisis dari halaman detail.',
                    // Hasil lama tetap tampil — jangan klaim kosong.
                    'gagal_tanpa_analisis' => 'Laporan '.$report->tracking_code.' berhasil diperbarui, tetapi '.$labelAnalisis.' gagal dijalankan — laporan tidak mendapat hasil analisis baru (kegagalan tercatat di riwayat; hasil lama, bila ada, tetap tampil). Silakan jalankan ulang analisis dari halaman detail.',
                    'keputusan_admin' => 'Laporan '.$report->tracking_code.' berhasil diperbarui, tetapi statusnya sudah berubah menjadi "'.$statusKini.'" oleh admin lain — silakan muat ulang halaman.',
                    default => 'Laporan '.$report->tracking_code.' berhasil diperbarui, tetapi '.$labelAnalisis.' gagal dijalankan. Silakan jalankan ulang analisis dari halaman detail.',
                };

                return back()->with('error', $pesan);
            }
        }

        $respons = redirect()
            ->route('admin.dashboard')
            ->with('success', 'Laporan '.$report->tracking_code.' berhasil diperbarui.');

        // Katup manual diperiksa_ai → menunggu_admin tanpa hasil analisis dipertahankan,
        // dengan peringatan eksplisit.
        if ($report->status === Report::STATUS_AI
            && $validated['status'] === Report::STATUS_ADMIN
            && $report->fresh()?->ai_analyzed_at === null) {
            $respons->with('warning', 'PERINGATAN: laporan '.$report->tracking_code.' dimajukan ke Menunggu Persetujuan TANPA hasil analisis (belum pernah dianalisis). Periksa isinya manual atau jalankan ulang analisis.');
        }

        return $respons;
    }

    /** Aturan validasi ubah laporan + pesan error Bahasa Indonesia. Menolak wajib disertai
     * alasan — alasan itu yang dilihat pelapor di halaman lacak, jadi tidak boleh kosong.
     * Menunggu_admin -> diteruskan/ditolak. */
    private function validasiPerubahanLaporan(Request $request, Report $report): array
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', array_keys(Report::statusLabels()))],
            'urgency' => ['required', 'string', 'in:rendah,sedang,tinggi'],
            // Flag darurat boleh diubah admin; bila true, urgency dipaksa 'tinggi' di
            // terapkanPerubahanLaporan().
            'is_darurat' => ['nullable', 'boolean'],
            'kronologi' => ['nullable', 'string', 'max:5000'],
            'dampak' => ['nullable', 'string', 'max:5000'],
            'aspirasi' => ['nullable', 'string', 'max:5000'],
            // Dinas tujuan boleh dikoreksi di sini (opsional) — dipakai bila dinas yang
            // ditetapkan saat penerusan ternyata keliru.
            'institution_id' => ['nullable', 'integer', 'exists:institutions,id'],
            // Catatan admin untuk riwayat status (opsional, kecuali saat menolak).
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'status.required' => 'Status wajib dipilih.',
            'status.in' => 'Status yang dipilih tidak dikenal.',
            'urgency.required' => 'Tingkat urgensi wajib dipilih.',
            'urgency.in' => 'Urgensi yang dipilih tidak dikenal.',
            'institution_id.integer' => 'Dinas tujuan yang dipilih tidak valid.',
            'institution_id.exists' => 'Dinas tujuan yang dipilih tidak ditemukan.',
        ]);

        $transisiSah = self::petaTransisiSah();

        $statusBaru = $validated['status'];

        // Hunt 23 B-S2: transisi laporan demo ke diteruskan/selesai lewat
        // form edit ditolak — sama seperti blokir approve/complete (r15).
        // Tetap di status yang sama (demo lama yang sudah diteruskan)
        // bukan transisi, edit isi lain tetap boleh.
        if ($statusBaru !== $report->status
            && in_array($statusBaru, [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI], true)
            && $this->laporanDemo($report)
        ) {
            throw ValidationException::withMessages([
                'status' => 'Laporan contoh (DATA DEMO) tidak dapat disetujui, diteruskan, atau ditandai selesai.',
            ]);
        }

        if ($statusBaru !== $report->status
            && ! in_array($statusBaru, $transisiSah[$report->status] ?? [], true)
        ) {
            // Lompat tahap (maju lebih dari satu tahap sekaligus) diizinkan hanya bila
            // admin mengisi alasan yang wajib — alasan itu yang tercatat di riwayat + log
            // audit. Mundur tahap / dari status final tetap ditolak di bawah.
            if ($this->adalahLompatTahap($report->status, $statusBaru)) {
                // Arah (a): lompat tahap yang berasal dari baru_masuk melewati
                // diperiksa_ai — laporan baru wajib lewat analisis dulu, jadi lompat dari
                // baru_masuk ditolak meski ada alasan.
                if ($report->status === Report::STATUS_BARU) {
                    throw ValidationException::withMessages([
                        'status' => 'Laporan baru wajib diperiksa dan dianalisis dulu (tahap "Diperiksa AI") sebelum bisa maju ke tahap berikutnya.',
                    ]);
                }

                $request->validate([
                    'note' => ['required', 'string', 'min:10', 'max:500'],
                ], [
                    'note.required' => 'Lompat tahap wajib disertai alasan.',
                    'note.min' => 'Alasan lompat tahap minimal 10 karakter.',
                ]);
                $validated['note'] = $request->input('note');
            } else {
                $labels = Report::statusLabels();

                throw ValidationException::withMessages([
                    'status' => 'Status "'.($labels[$report->status] ?? $report->status)
                        .'" tidak bisa diubah menjadi "'.($labels[$statusBaru] ?? $statusBaru).'".',
                ]);
            }
        }

        if ($validated['status'] === Report::STATUS_TOLAK) {
            $request->validate([
                'note' => ['required', 'string', 'min:10', 'max:500'],
            ], [
                'note.required' => 'Alasan penolakan wajib diisi.',
                'note.min' => 'Alasan penolakan minimal 10 karakter.',
            ]);
            $validated['note'] = $request->input('note');
        }

        // Meneruskan laporan tanpa dinas tujuan yang bisa ditentukan (institution_id
        // kosong + laporan belum punya institution_id + kategori tanpa instansi otomatis)
        // wajib memilih dinas manual. Urutan ini disamakan dengan approveReport.
        if ($validated['status'] === Report::STATUS_TERUSKAN
            && empty($validated['institution_id'])
            && $report->dinasSaranOtomatis() === null
        ) {
            $request->validate([
                'institution_id' => ['required', 'integer', 'exists:institutions,id'],
            ], [
                'institution_id.required' => 'Kategori laporan ini tidak punya dinas otomatis — pilih dinas tujuan secara manual sebelum meneruskan.',
            ]);
            $validated['institution_id'] = (int) $request->input('institution_id');
        }

        // Laporan final (selesai/ditolak) tidak boleh diubah narasi
        // (kronologi/dampak/aspirasi) maupun urgensinya lewat updateReport. Isi publik
        // laporan yang sudah final bisa ditulis ulang diam-diam sesudah final bila ini
        if (in_array($report->status, [Report::STATUS_SELESAI, Report::STATUS_TOLAK], true)) {
            $urgensiBaru = (bool) ($validated['is_darurat'] ?? false)
                ? Report::URGENSI_TINGGI
                : $validated['urgency'];

            // Institution_id ikut dijaga. Guard sebelumnya hanya membandingkan
            // urgensi/is_darurat/narasi, sehingga "Dinas tujuan" laporan final bisa
            // diubah tanpa jejak yang terlihat warga (hanya audit log admin).
            $narasiBerubah = $urgensiBaru !== $report->urgencyOrDefault()
                || (bool) ($validated['is_darurat'] ?? false) !== (bool) $report->is_darurat
                || $this->nullIfBlank($validated['kronologi'] ?? null) !== $this->nullIfBlank($report->kronologi)
                || $this->nullIfBlank($validated['dampak'] ?? null) !== $this->nullIfBlank($report->dampak)
                || $this->nullIfBlank($validated['aspirasi'] ?? null) !== $this->nullIfBlank($report->aspirasi)
                || (empty($validated['institution_id']) ? null : (int) $validated['institution_id']) !== $report->institution_id;

            if ($narasiBerubah) {
                throw ValidationException::withMessages([
                    'status' => 'Laporan yang sudah selesai atau ditolak tidak bisa diubah narasi, urgensi, dinas tujuan, atau fotonya.',
                ]);
            }
        }

        return $validated;
    }

    /** Peta transisi normal satu tahap (satu sumber untuk validasi ubah laporan dan opsi
     * dropdown halaman edit). Menunggu_admin ditutup dari sini, karena jalur itu melewati
     * analisis. */
    private static function petaTransisiSah(): array
    {
        return [
            Report::STATUS_BARU => [Report::STATUS_AI, Report::STATUS_TOLAK],
            Report::STATUS_AI => [Report::STATUS_ADMIN, Report::STATUS_TOLAK],
            Report::STATUS_ADMIN => [Report::STATUS_TERUSKAN, Report::STATUS_TOLAK],
            // Penolakan dari 'diteruskan' ditutup — surat pengantar mungkin sudah
            // dicetak/diantar dan tidak ada mekanisme recall (sama seperti rejectReport).
            // Laporan diteruskan hanya bisa ke 'selesai'.
            Report::STATUS_TERUSKAN => [Report::STATUS_SELESAI],
            Report::STATUS_SELESAI => [],
            Report::STATUS_TOLAK => [],
        ];
    }

    /** Opsi status untuk dropdown halaman edit (arah a): status yang sama (submit ulang
     * tanpa perubahan) + transisi normal + lompat tahap yang masih diizinkan. */
    private function statusYangBisaDipilih(string $statusSaatIni): array
    {
        $labels = Report::statusLabels();
        $boleh = [$statusSaatIni => $labels[$statusSaatIni] ?? $statusSaatIni];

        foreach (self::petaTransisiSah()[$statusSaatIni] ?? [] as $target) {
            $boleh[$target] = $labels[$target] ?? $target;
        }

        if ($statusSaatIni !== Report::STATUS_BARU) {
            $indeksSaatIni = self::URUTAN_TAHAP[$statusSaatIni] ?? null;

            if ($indeksSaatIni !== null) {
                foreach (self::URUTAN_TAHAP as $tahap => $indeks) {
                    if ($indeks > $indeksSaatIni + 1) {
                        $boleh[$tahap] = $labels[$tahap] ?? $tahap;
                    }
                }
            }
        }

        return $boleh;
    }

    /** Urutan tahap alur verifikasi — satu sumber urutan tahap untuk validasi lompat
     * tahap. */
    private const URUTAN_TAHAP = [
        Report::STATUS_BARU => 0,
        Report::STATUS_AI => 1,
        Report::STATUS_ADMIN => 2,
        Report::STATUS_TERUSKAN => 3,
        Report::STATUS_SELESAI => 4,
    ];

    /** Apakah perubahan status ini melompati tahap: target maju lebih dari satu tahap dari
     * status sekarang (mis. menunggu_admin → selesai, baru_masuk → diteruskan). */
    private function adalahLompatTahap(string $dari, string $ke): bool
    {
        $dariIndeks = self::URUTAN_TAHAP[$dari] ?? null;
        $keIndeks = self::URUTAN_TAHAP[$ke] ?? null;

        if ($dariIndeks === null || $keIndeks === null) {
            return false;
        }

        return $keIndeks > $dariIndeks + 1;
    }

    /** Terapkan perubahan laporan + catat riwayat bila status berubah atau ada catatan
     * admin, dalam satu transaksi. */
    private function terapkanPerubahanLaporan(Report $report, array $validated, ?string $tokenVersi = null): bool|string
    {
        $statusLama = $report->status;

        return ImmediateTransaction::run(function () use ($report, $validated, $statusLama, $tokenVersi) {
            // Hunt 23 A-S2: lockForUpdate baris laporan (no-op di SQLite,
            // kunci baris sungguhan di MySQL) — transisi dua admin terserialisasi.
            $segar = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();

            // Cek ulang token atas baris segar di dalam transaksi (admin lain bisa
            // menyimpan di antara cek updateReport dan transaksi ini).
            if ($tokenVersi === null || ! hash_equals(self::versiLaporan($segar), $tokenVersi)) {
                return 'basi';
            }

            if ($segar->status !== $statusLama) {
                return false;
            }

            // Penolakan dari 'diteruskan' ditolak di sini juga (pertahanan lapis kedua,
            // pola rejectReport): validasi di luar transaksi sudah menutupnya lewat
            // petaTransisiSah()
            if ($validated['status'] === Report::STATUS_TOLAK
                && $segar->status === Report::STATUS_TERUSKAN
            ) {
                return 'diteruskan_tolak';
            }

            // Hunt 23 B-S2 cek ulang atas baris segar: transisi demo ke
            // diteruskan/selesai ditolak di sini juga (validasi di luar
            // transaksi bisa basi bila flag demo berubah di celahnya).
            if ($validated['status'] !== $segar->status
                && in_array($validated['status'], [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI], true)
                && $this->laporanDemo($segar)
            ) {
                return 'demo';
            }

            // Flag darurat: checkbox admin memakai hidden input 0 + checkbox 1, jadi
            // kuncinya selalu ada. Bila darurat, urgency dipaksa 'tinggi' (pemetaan yang
            // sama dengan jalur publik); bila tidak, pakai urgensi form.
            $isDarurat = (bool) ($validated['is_darurat'] ?? false);
            $urgensiBaru = $isDarurat ? 'tinggi' : $validated['urgency'];
            $kronologiBaru = $this->nullIfBlank($validated['kronologi'] ?? null);
            $dampakBaru = $this->nullIfBlank($validated['dampak'] ?? null);
            $aspirasiBaru = $this->nullIfBlank($validated['aspirasi'] ?? null);

            // Dinas tujuan efektif memakai urutan yang sama seperti approveReport. Kosong
            // = Ikuti otomatis → institution_id null (saran tidak dibekukan); pilihan
            // manual disimpan.
            $institusiBaru = empty($validated['institution_id'])
                ? null
                : (int) $validated['institution_id'];

            // Bila targetnya diteruskan (dari status yang bukan diteruskan) dan tidak ada
            // dinas yang bisa ditentukan dari baris segar, tolak dengan sentinel.
            if ($validated['status'] === Report::STATUS_TERUSKAN
                && $institusiBaru === null
                && $segar->dinasSaranOtomatis() === null
            ) {
                return 'tanpa_dinas';
            }

            // Bandingkan dulu nilai lama vs baru — bila tidak ada field yang berubah,
            // lewati tulis + riwayat + audit (sebelumnya updateReport menulis audit meski
            // tidak ada perubahan).
            $adaPerubahan = $validated['status'] !== $statusLama
                || $urgensiBaru !== $segar->urgencyOrDefault()
                || $isDarurat !== (bool) $segar->is_darurat
                || $kronologiBaru !== $this->nullIfBlank($segar->kronologi)
                || $dampakBaru !== $this->nullIfBlank($segar->dampak)
                || $aspirasiBaru !== $this->nullIfBlank($segar->aspirasi)
                || $institusiBaru !== $segar->institution_id;

            // Nama field yang berubah untuk audit.
            $fieldBerubah = array_keys(array_filter([
                'status' => $validated['status'] !== $statusLama,
                'urgensi' => $urgensiBaru !== $segar->urgencyOrDefault(),
                'darurat' => $isDarurat !== (bool) $segar->is_darurat,
                'kronologi' => $kronologiBaru !== $this->nullIfBlank($segar->kronologi),
                'dampak' => $dampakBaru !== $this->nullIfBlank($segar->dampak),
                'aspirasi' => $aspirasiBaru !== $this->nullIfBlank($segar->aspirasi),
                'dinas tujuan' => $institusiBaru !== ($segar->institution_id === null ? null : (int) $segar->institution_id), // Hunt 25 B-r8: pengosongan ke otomatis juga tercatat
            ]));

            if (! $adaPerubahan) {
                return $this->nullIfBlank($validated['note'] ?? null) !== null
                    ? 'catatan_tanpa_perubahan'
                    : true;
            }

            // Status + urgency ditulis lewat assignment langsung ('status'/'urgency'
            // tidak ada di $fillable — lihat Report::$fillable). Mass-assignment urgency
            // diam-diam dibuang Eloquent, jadi jangan lewat update().
            $segar->status = $validated['status'];
            $segar->urgency = $urgensiBaru;
            $segar->update([
                'is_darurat' => $isDarurat,
                'kronologi' => $kronologiBaru,
                'dampak' => $dampakBaru,
                'aspirasi' => $aspirasiBaru,
            ]);

            // Dinas tujuan ditulis bila berubah (institution_id tidak ada di $fillable —
            // tulis lewat jalur tepercaya).
            if ($institusiBaru !== $segar->institution_id) {
                $segar->tulisKolomInternal(['institution_id' => $institusiBaru]);
            }

            $statusBerubah = $validated['status'] !== $statusLama;
            $catatan = $this->nullIfBlank($validated['note'] ?? null);

            if ($statusBerubah || $catatan !== null) {
                ReportStatusHistory::create([
                    'report_id' => $segar->id,
                    'status' => $validated['status'],
                    'note' => $catatan
                        ?? 'Status diubah admin menjadi '.Report::statusLabels()[$validated['status']],
                    'admin_id' => auth('admin')->id(),
                    'ip_address' => request()->ip(),
                ]);
            }

            // Setiap ubah laporan masuk jejak audit — juga bila hanya urgensi/narasi yang
            // berubah (tanpa entri riwayat status di atas).
            $lompatTahap = $this->adalahLompatTahap($statusLama, $validated['status']);
            $detailAudit = $segar->tracking_code.' → '.Report::statusLabels()[$validated['status']];

            // Field yang berubah ikut detail audit — sebelumnya audit hanya mencatat
            // status tujuan, tidak bisa direkonstruksi siapa mengubah apa. Lihat
            // $fieldBerubah yang dihitung sebelum tulis..
            if ($fieldBerubah !== []) {
                $detailAudit .= ' (field berubah: '.implode(', ', $fieldBerubah).')';
            }

            if ($lompatTahap && $catatan !== null) {
                $detailAudit .= ' (lompat tahap — alasan: '.$catatan.')';
            }

            // Penolakan lewat form edit — alasan ikut audit seperti rejectReport.
            if ($validated['status'] === Report::STATUS_TOLAK && $catatan !== null && ! $lompatTahap) {
                $detailAudit .= ' (alasan: '.$catatan.')';
            }

            AdminAuditLog::catat(
                auth('admin')->id(),
                'ubah_laporan',
                $detailAudit
            );

            // Hunt 23 B-S1: transisi edit ke diteruskan/selesai laporan
            // asli menyalakan latch di transaksi yang sama.
            if ($statusBerubah) {
                $this->nyalakanLatchBilaPemicu($segar, $validated['status']);
            }

            return true;
        });
    }

    /** Setujui: majukan laporan satu tahap di alur verifikasi. baru_masuk -> diperiksa_ai
     * (+ analisis langsung) -> menunggu_admin. Diperiksa_ai -> menunggu_admin
     * (terverifikasi, menunggu persetujuan akhir). */
    public function approveReport(Request $request, Report $report)
    {
        // Hunt 22 r15: laporan demo tidak dapat disetujui/diteruskan (return/
        // reject/hide tetap boleh) — demo bukan laporan warga sungguhan.
        if ($this->laporanDemo($report)) {
            return back()->with('error', 'Laporan contoh (DATA DEMO) tidak dapat disetujui atau diteruskan.');
        }

        // Guard idempotensi: status saat form dirender. dari_status wajib.
        $dariStatus = $request->input('dari_status');
        $dariStatus = is_string($dariStatus) && $dariStatus !== '' ? $dariStatus : null;

        if ($dariStatus === null) {
            throw ValidationException::withMessages([
                'dari_status' => 'Status awal wajib disertakan — muat ulang halaman dan coba lagi.',
            ]);
        }

        if (! array_key_exists($dariStatus, Report::statusLabels())) {
            throw ValidationException::withMessages([
                'dari_status' => 'Status awal tidak dikenal.',
            ]);
        }

        // (perbaikan race): guard idempotensi dibaca dulu dari status segar — sebelum
        // validasi dinas. Flaky: tergantung tiba sebelum/sesudah analisis pemenang
        // menulis ai_category_id.
        $statusSegar = Report::whereKey($report->id)->value('status');

        if ($statusSegar !== null && $statusSegar !== $dariStatus) {
            return back()->with('error', 'Laporan '.$report->tracking_code.' sudah berubah — muat ulang halaman dan coba lagi.');
        }

        // Keputusan validasi dinas memakai status segar (bukan status basi route binding)
        // — hanya menentukan apakah form perlu institution_id; tahap yang benar-benar
        // dimajukan ditentukan di dalam transaksi dari baris yang segar.
        $berikutnyaAwal = match ($statusSegar ?? $report->status) {
            Report::STATUS_BARU => Report::STATUS_AI,
            Report::STATUS_AI => Report::STATUS_ADMIN,
            Report::STATUS_ADMIN => Report::STATUS_TERUSKAN,
            default => null,
        };

        $institutionId = null;

        if ($berikutnyaAwal === Report::STATUS_TERUSKAN) {
            $validated = $request->validate([
                'institution_id' => ['nullable', 'integer', 'exists:institutions,id'],
            ]);
            // Hanya pilihan manual yang disimpan ke institution_id; kosong = Ikuti
            // otomatis (null), saran tidak dibekukan.
            $institutionId = $validated['institution_id'] ?? null;
            $institutionId = $institutionId === null ? null : (int) $institutionId;

            // Laporan kategori tanpa instansi otomatis (mis. "Lainnya") tidak boleh
            // diteruskan tanpa dinas. Jangan karang dinas default: tolak validasi supaya
            // laporan tetap menunggu_admin sampai dinas dipilih.
            if ($institutionId === null && $report->dinasSaranOtomatis() === null) {
                throw ValidationException::withMessages([
                    'institution_id' => 'Kategori laporan ini tidak punya dinas otomatis — pilih dinas tujuan secara manual sebelum meneruskan.',
                ]);
            }
        }

        // ImmediateTransaction (begin immediate di SQLite) + baca ulang
        // status di dalam transaksi; lockForUpdate baris laporan untuk
        // serialisasi di MySQL (Hunt 23 A-S2).
        $berikutnya = ImmediateTransaction::run(function () use ($report, $institutionId, $dariStatus) {
            // Hunt 23 A-S2: lockForUpdate baris laporan (no-op di SQLite,
            // kunci baris sungguhan di MySQL) — transisi dua admin terserialisasi.
            $segar = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();

            // r15 cek ulang atas baris segar.
            if ($this->laporanDemo($segar)) {
                return 'demo';
            }

            // Guard idempotensi: form dirender dari status lain — laporan sudah berubah
            // sejak itu (klik ganda / admin lain). Tolak rapi tanpa menulis apa pun.
            if ($segar->status !== $dariStatus) {
                return 'basi';
            }

            $next = match ($segar->status) {
                Report::STATUS_BARU => Report::STATUS_AI,
                Report::STATUS_AI => Report::STATUS_ADMIN,
                Report::STATUS_ADMIN => Report::STATUS_TERUSKAN,
                default => null,
            };

            if ($next === null) {
                return null;
            }

            // Toctou dinas — bila $next === diteruskan, dinas tujuan wajib bisa
            // ditentukan dari baris segar di dalam transaksi ini.
            if ($next === Report::STATUS_TERUSKAN
                && $institutionId === null
                && $segar->dinasSaranOtomatis() === null) {
                return 'tanpa_dinas';
            }

            // 'status' tidak ada di $fillable — assignment langsung.
            $segar->status = $next;
            $segar->save();

            if ($next === Report::STATUS_TERUSKAN) {
                // Manual saja; kosong mengosongkan kembali ke otomatis.
                $segar->tulisKolomInternal(['institution_id' => $institutionId]);
            }

            ReportStatusHistory::create([
                'report_id' => $segar->id,
                'status' => $next,
                'note' => match ($next) {
                    // "diteruskan" di sini hanya flag status — belum ada pengiriman nyata
                    // ke dinas (surat dicetak manual), jadi bahasanya "siap diteruskan".
                    Report::STATUS_TERUSKAN => 'Disetujui admin, siap diteruskan ke pihak terkait',
                    Report::STATUS_ADMIN => 'Disetujui admin (terverifikasi, menunggu persetujuan akhir)',
                    // Sadar-mode.
                    default => 'Disetujui admin (diteruskan ke '.$this->frasaPemeriksaan($report->ai_mode).')',
                },
                'admin_id' => auth('admin')->id(),
                'ip_address' => request()->ip(),
            ]);

            // Aksi laporan masuk jejak audit.
            AdminAuditLog::catat(
                auth('admin')->id(),
                'setujui_laporan',
                $segar->tracking_code.' → '.Report::statusLabels()[$next]
            );

            // Hunt 23 B-S1: approve ke diteruskan laporan asli
            // menyalakan latch di transaksi yang sama.
            $this->nyalakanLatchBilaPemicu($segar, $next);

            return $next;
        });

        if ($berikutnya === 'demo') {
            return back()->with('error', 'Laporan contoh (DATA DEMO) tidak dapat disetujui atau diteruskan.');
        }

        if ($berikutnya === 'basi') {
            return back()->with('error', 'Laporan '.$report->tracking_code.' sudah berubah — muat ulang halaman dan coba lagi.');
        }

        // Tidak ada dinas yang bisa ditentukan untuk penerusan — tolak rapi, laporan
        // tetap menunggu_admin sampai admin memilih dinas tujuan secara manual.
        if ($berikutnya === 'tanpa_dinas') {
            return back()->with('error', 'Laporan '.$report->tracking_code.' tidak bisa diteruskan: tidak ada dinas tujuan yang bisa ditentukan — pilih dinas tujuan secara manual sebelum meneruskan.');
        }

        if ($berikutnya === null) {
            $statusKini = $report->fresh()->status;

            return back()->with('error', 'Laporan berstatus "'.Report::statusLabels()[$statusKini].'" tidak bisa disetujui lagi.');
        }

        // Baru → AI memicu analisis sinkron (seperti returnReport di atas) — tanpa ini
        // laporan duduk di diperiksa_ai tanpa analisis apa pun.
        if ($berikutnya === Report::STATUS_AI) {
            $hasilAnalisis = $this->jalankanAnalisisSesudahAksi($report, 'setujui laporan', $sisaKuotaDetik);

            if ($hasilAnalisis !== 'ok') {
                $segar = $report->fresh();
                $statusKini = $segar !== null ? (Report::statusLabels()[$segar->status] ?? $segar->status) : 'tidak ditemukan';

                // Pesan gagal sadar-mode.
                $labelAnalisis = $this->labelAnalisis($segar?->ai_mode);

                $pesan = match ($hasilAnalisis) {
                    // Hunt 26 A-S1/B-S1: persetujuan + pindah status
                    // sudah terjadi, analisisnya tidak dijalankan.
                    'kuota_habis' => $this->pesanKuotaAnalisisHabis($report, 'sudah disetujui dan dipindah ke tahap pemeriksaan', $sisaKuotaDetik),
                    'sistem_sibuk' => $this->pesanSistemSibukAnalisis($report, 'sudah disetujui dan dipindah ke tahap pemeriksaan'),
                    'gagal_regresi' => $labelAnalisis.' gagal dijalankan sesudah persetujuan — laporan '.$report->tracking_code.' kembali berstatus Baru Masuk. Silakan setujui lagi.',
                    // Hasil analisis lama bisa masih ada — jangan klaim "belum memiliki
                    // hasil analisis".
                    'gagal_tanpa_analisis' => $labelAnalisis.' gagal dijalankan sesudah persetujuan — laporan '.$report->tracking_code.' tidak mendapat hasil analisis baru (kegagalan tercatat di riwayat; hasil lama, bila ada, tetap tampil). Silakan jalankan ulang analisis dari halaman detail.',
                    'keputusan_admin' => $labelAnalisis.' gagal dijalankan sesudah persetujuan — status laporan '.$report->tracking_code.' sudah berubah menjadi "'.$statusKini.'" oleh admin lain. Silakan muat ulang halaman.',
                    default => $labelAnalisis.' gagal dijalankan sesudah persetujuan — laporan '.$report->tracking_code.'. Silakan jalankan ulang analisis dari halaman detail.',
                };

                return back()->with('error', $pesan);
            }
        }

        $respons = back()->with('success', 'Laporan '.$report->tracking_code.' disetujui.');

        // Peringatan eksplisit bila dimajukan manual diperiksa_ai → menunggu_admin tanpa
        // hasil analisis.
        if ($dariStatus === Report::STATUS_AI
            && $berikutnya === Report::STATUS_ADMIN
            && $report->fresh()?->ai_analyzed_at === null) {
            $respons->with('warning', 'PERINGATAN: laporan '.$report->tracking_code.' dimajukan ke Menunggu Persetujuan TANPA hasil analisis (belum pernah dianalisis). Periksa isinya manual atau jalankan ulang analisis.');
        }

        return $respons;
    }

    /** Jalankan Ulang Analisis (Agen AI Tahap 2, Langkah 4) — tombol di halaman detail
     * admin. Hanya untuk laporan yang masih berada di tahap analisis (baru_masuk /
     * diperiksa_ai / menunggu_admin). */
    public function reanalyzeReport(Report $report)
    {
        // Hunt 27 B-r1: status SEGAR dicek sebelum reservasi kuota
        // — model binding bisa basi (admin lain sudah meneruskan
        // laporan ini), dan analisis yang tidak pernah jalan tidak
        // boleh membakar slot kuota.
        $report = $report->fresh() ?? $report;

        if (! in_array($report->status, [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN], true)) {
            return back()->with('error', 'Laporan ini sudah melewati tahap analisis.');
        }

        // Hunt 25 A-r05/B-r10: kuota analisis ulang per akun+laporan
        // (maks. ANALISIS_KUOTA_MAKS per ANALISIS_KUOTA_DETIK) —
        // kuota Gemini bersama tidak bisa
        // dibakar tombol ini berulang; pelaku tercatat di audit di bawah.
        // Hunt 26 A-S1/B-S1: kuota yang sama dipakai semua pemicu
        // manual (reservasiKuotaAnalisis, atomik di bawah lock);
        // Hunt 26 C-r05: waktu tunggu dari sisa kuota sebenarnya,
        // bukan janji mutlak 10 menit.
        $reservasiKuota = $this->reservasiKuotaAnalisis($report);
        if ($reservasiKuota['jenis'] !== 'tereservasi') {
            $this->auditPenolakanKuotaAnalisis($report, 'tombol analisis ulang', $reservasiKuota);
            // Hunt 27 B-r1/C-r02: lock sibuk bukan kuota habis.
            if ($reservasiKuota['jenis'] === 'sibuk') {
                return back()->with('error', 'Analisis ulang laporan ini tidak dijalankan karena sistem sedang sibuk memproses permintaan lain (bukan kuota habis). Coba lagi sebentar lagi.');
            }

            $menit = max(1, (int) ceil($reservasiKuota['sisa'] / 60));

            return back()->with('error', 'Analisis ulang laporan ini sudah terlalu sering dijalankan (kuota '.self::ANALISIS_KUOTA_MAKS.' kali per '.self::frasaJendelaKuota(self::ANALISIS_KUOTA_DETIK).' per akun+laporan, termasuk dari Kembalikan/edit/Setujui). Coba lagi setelah ±'.$menit.' menit.');
        }
        $kedaluwarsaJendelaKuota = $reservasiKuota['kedaluwarsa_jendela'] ?? null;

        // Race status sesudah reservasi, sebelum dispatch: analisis
        // tidak pernah jalan, slot kembali dari jendelanya sendiri.
        $segarPraDispatch = $report->fresh();
        if ($segarPraDispatch === null
            || ! in_array($segarPraDispatch->status, [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN], true)) {
            $this->kembalikanSlotKuotaAnalisis($report, $kedaluwarsaJendelaKuota);

            return back()->with('error', 'Laporan ini sudah melewati tahap analisis.');
        }

        // Hunt 30 B-r04/C-r13: hasil dibaca dari KODE HASIL service
        // yang dititipkan job lewat token sekali-pakai, bukan
        // inferensi keadaan segar — inferensi lama menelan kegagalan
        // sungguhan jadi "tidak pernah jalan" (refund + tanpa audit)
        // dan mengklaim keberhasilan dari perubahan versi admin lain.
        // Cap versi sebelum hanya untuk redaksi netral "analisis
        // terbaru dari proses lain tersedia", bukan bukti sukses.
        $analyzedAtSebelum = $segarPraDispatch->ai_analyzed_at?->toDateTimeString();
        $versiSebelum = (int) ($segarPraDispatch->ai_version ?? 0);
        $tokenHasil = bin2hex(random_bytes(16));

        try {
            AnalyzeReportJob::dispatchSync($report, $tokenHasil);
        } catch (\Throwable) {
            AdminAuditLog::catat((int) auth('admin')->id(), 'analisis_ulang_laporan',
                'Analisis ulang laporan '.$report->tracking_code.' gagal dijalankan.');
            // Pesan gagal sadar-mode.
            return back()->with('error', $this->labelAnalisis($report->ai_mode).' gagal dijalankan. Silakan coba lagi.');
        }

        try {
            $kodeHasil = Cache::pull('analisis-hasil:'.$tokenHasil);
        } catch (\Throwable) {
            $kodeHasil = null;
        }
        $segar = $report->fresh();

        // Status sudah berubah SEBELUM hitungan (cek awal service):
        // analisis tidak pernah jalan — slot kembali, tanpa audit
        // analisis palsu (Hunt 29 A-r10/B-r05, kini dari kode hasil).
        if ($kodeHasil === AiAgentService::HASIL_STATUS_BERUBAH) {
            $this->kembalikanSlotKuotaAnalisis($report, $kedaluwarsaJendelaKuota);

            return back()->with('error', $segar !== null
                ? 'Laporan ini sudah melewati tahap analisis — statusnya sudah berubah menjadi "'.(Report::statusLabels()[$segar->status] ?? $segar->status).'" oleh admin lain. Silakan muat ulang halaman.'
                : 'Laporan ini sudah tidak ditemukan atau sudah melewati tahap analisis.');
        }

        // Hunt 31 SEDANG 3 (C-S2/B-r11): kode hasil null/tidak
        // dikenal (Cache::put job atau Cache::pull di sini gagal
        // sesaat) = TIDAK TERKONFIRMASI, bukan kegagalan pasti.
        // Analisisnya mungkin benar-benar berhasil dan tersimpan,
        // mungkin dibuang, atau mungkin tidak berjalan karena
        // status berubah (cabang HASIL_STATUS_BERUBAH yang kodenya
        // hilang ikut keadaan ini) — server tidak tahu, jadi audit
        // + flash berredaksi tidak terkonfirmasi, keberhasilan
        // sendiri tidak dituduhkan ke "proses lain", tidak ada
        // saran coba lagi yang membakar slot kedua, dan slot tidak
        // direfund (keadaan tidak terkonfirmasi, fail-closed).
        $tidakTerkonfirmasi = ! in_array($kodeHasil, [
            AiAgentService::HASIL_OK,
            AiAgentService::HASIL_DIBUANG_STATUS_BERUBAH,
            AiAgentService::HASIL_GAGAL,
        ], true);
        $sukses = $kodeHasil === AiAgentService::HASIL_OK;
        $dibuang = $kodeHasil === AiAgentService::HASIL_DIBUANG_STATUS_BERUBAH;
        // Analisis terbaru dari proses/admin lain selama permintaan
        // ini berjalan: disebut netral, tidak diklaim milik sendiri.
        // Tidak pernah dinyalakan untuk keadaan tidak terkonfirmasi:
        // kenaikan versi di sana bisa keberhasilan permintaan ini
        // sendiri yang kodenya hilang dari cache.
        $adaAnalisisLain = $segar !== null && ! $sukses && ! $tidakTerkonfirmasi
            && ((int) ($segar->ai_version ?? 0) !== $versiSebelum
                || $segar->ai_analyzed_at?->toDateTimeString() !== $analyzedAtSebelum);
        $frasaAnalisisLain = $adaAnalisisLain
            ? ' Analisis terbaru dari proses lain sudah tersedia di laporan ini.'
            : '';

        if ($sukses) {
            // Analisis berhasil = episode penolakan berikutnya harus
            // tercatat lagi (Hunt 29 B-r06).
            $this->hapusDedupPenolakanKuotaAnalisis($report);
        }

        AdminAuditLog::catat((int) auth('admin')->id(), 'analisis_ulang_laporan',
            'Analisis ulang laporan '.$report->tracking_code.' — '.match (true) {
                // Hunt 32 B32-r09: tidak terkonfirmasi + laporan
                // sudah terhapus — audit menyebut laporannya hilang,
                // tanpa mengklaim hasil analisisnya.
                $tidakTerkonfirmasi && $segar === null => 'hasilnya tidak terkonfirmasi (kode hasil tidak terbaca dari cache; hasil mungkin sempat tersimpan, atau analisis mungkin tidak berjalan karena status berubah) dan laporan sudah tidak ditemukan sesudah analisis dijalankan — laporan sudah tidak ada, halaman detailnya tidak bisa dimuat ulang (slot kuota tetap terhitung karena keadaan tidak terkonfirmasi, tidak dikembalikan)',
                // Hunt 31 SEDANG 3: redaksi tidak terkonfirmasi,
                // bukan "tidak menghasilkan" dan tanpa tuduhan
                // proses lain; slot jujur disebut tetap terhitung.
                $tidakTerkonfirmasi => 'hasilnya tidak terkonfirmasi (kode hasil tidak terbaca dari cache; hasil mungkin sudah tersimpan, atau analisis mungkin tidak berjalan karena status berubah — slot kuota tetap terhitung karena keadaan tidak terkonfirmasi, tidak dikembalikan)',
                $sukses => 'berhasil (mode '.($segar?->ai_mode ?? 'aturan').')',
                // Hunt 30 A-r03: Gemini/hitungan sudah berjalan lalu
                // hasil dibuang karena status berubah — slot tetap
                // terbakar, audit menyebutnya.
                $dibuang => 'hasilnya dibuang karena status laporan berubah saat analisis berjalan (analisis sudah dijalankan, slot kuota tetap terhitung)'.($adaAnalisisLain ? '; analisis terbaru yang tampil berasal dari proses lain' : ''),
                $segar === null => 'tidak menghasilkan analisis baru dari permintaan ini (laporan tidak ditemukan sesudah analisis dijalankan)',
                default => 'tidak menghasilkan analisis baru dari permintaan ini'.($adaAnalisisLain ? ' (analisis terbaru yang tampil berasal dari proses lain)' : ''),
            }.'.');

        if ($sukses) {
            // Pesan sadar-mode — tanpa kunci Gemini agen jalan dalam Mode Aturan (aturan
            // kata kunci, bukan AI), jadi flash sukses tidak boleh mengklaim "Analisis
            // AI".
            $pesan = $segar?->ai_mode === 'aturan'
                ? 'Analisis (Mode Aturan) berhasil dijalankan ulang untuk laporan '.$report->tracking_code.'.'
                : 'Analisis AI berhasil dijalankan ulang untuk laporan '.$report->tracking_code.'.';

            return back()->with('success', $pesan);
        }

        if ($tidakTerkonfirmasi) {
            // Hunt 32 B32-r09: laporan sudah terhapus selama
            // analisis — jangan menyuruh muat ulang halaman detail
            // yang kini 404; sebut jujur laporannya sudah tidak ada.
            if ($segar === null) {
                return back()->with('warning', 'Hasil analisis ulang laporan '.$report->tracking_code.' tidak terkonfirmasi — kode hasil tidak terbaca dari cache, jadi hasil mungkin sempat tersimpan (atau analisis mungkin tidak berjalan karena status berubah). Laporan ini sudah tidak ada (tidak ditemukan), jadi halaman detailnya tidak bisa dimuat ulang untuk memastikan hasil yang tampil; slot kuota tetap terhitung karena keadaan tidak terkonfirmasi.');
            }

            // Hunt 31 SEDANG 3: bukan flash gagal pasti dan bukan
            // saran coba lagi — hasil mungkin sudah tersimpan di
            // halaman yang sama; muat ulang untuk memastikan.
            return back()->with('warning', 'Hasil analisis ulang laporan '.$report->tracking_code.' tidak terkonfirmasi — kode hasil tidak terbaca dari cache, jadi hasil mungkin sudah tersimpan (atau analisis mungkin tidak berjalan karena status berubah). Muat ulang halaman untuk memastikan hasil yang tampil; slot kuota tetap terhitung karena keadaan tidak terkonfirmasi.');
        }

        if ($segar === null) {
            // Hunt 32 B32-r09 (sekelas): laporan sudah tidak ada —
            // muat ulang halaman detail hanya menghasilkan 404.
            return back()->with('error', 'Analisis ulang laporan '.$report->tracking_code.' tidak menghasilkan analisis baru dari permintaan ini — laporan sudah tidak ada (tidak ditemukan), jadi halaman detailnya tidak bisa dimuat ulang.');
        }

        // Pesan gagal sadar-mode.
        $labelAnalisis = $this->labelAnalisis($segar->ai_mode);

        if ($dibuang) {
            return back()->with('error', $labelAnalisis.' untuk laporan '.$report->tracking_code.' sudah dijalankan, tetapi hasilnya dibuang karena status laporan berubah menjadi "'.(Report::statusLabels()[$segar->status] ?? $segar->status).'" saat analisis berjalan — slot kuota tetap terhitung.'.$frasaAnalisisLain.' Silakan muat ulang halaman.');
        }

        if ($segar->status === Report::STATUS_BARU) {
            return back()->with('error', $labelAnalisis.' gagal dijalankan — laporan '.$report->tracking_code.' kembali berstatus Baru Masuk.'.$frasaAnalisisLain.' Silakan coba lagi.');
        }

        if (in_array($segar->status, [Report::STATUS_TERUSKAN, Report::STATUS_TOLAK, Report::STATUS_SELESAI], true)) {
            return back()->with('error', $labelAnalisis.' gagal dijalankan — status laporan '.$report->tracking_code.' sudah berubah menjadi "'.(Report::statusLabels()[$segar->status] ?? $segar->status).'".'.$frasaAnalisisLain.' Silakan muat ulang halaman.');
        }

        return back()->with('error', $labelAnalisis.' gagal dijalankan — laporan '.$report->tracking_code.' tidak mendapat hasil analisis baru dari permintaan ini (kegagalan tercatat di riwayat).'.$frasaAnalisisLain.' Silakan coba lagi.');
    }

    /** Tandai Selesai — hanya dari status "diteruskan". Dipakai admin sesudah dinas
     * terkait mengonfirmasi masalah sudah diperbaiki. */
    public function completeReport(Report $report)
    {
        // Status dibaca ulang di dalam ImmediateTransaction (pola approveReport) — klik
        // kedua "Tandai Selesai" membaca status yang sudah selesai dan ditolak rapi,
        // bukan menulis riwayat/audit ganda.
        $hasil = ImmediateTransaction::run(function () use ($report) {
            // Hunt 23 A-S2: lockForUpdate baris laporan (no-op di SQLite,
            // kunci baris sungguhan di MySQL) — transisi dua admin terserialisasi.
            $segar = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();

            // Hunt 22 r15: laporan demo tidak dapat ditandai selesai.
            if ($this->laporanDemo($segar)) {
                return 'demo';
            }

            if ($segar->status !== Report::STATUS_TERUSKAN) {
                return null;
            }

            // 'status' tidak ada di $fillable — assignment langsung.
            $segar->status = Report::STATUS_SELESAI;
            $segar->save();

            ReportStatusHistory::create([
                'report_id' => $segar->id,
                'status' => Report::STATUS_SELESAI,
                // "selesai" di sini hanya klik staf — tidak ada verifikasi bahwa dinas
                // benar-benar memperbaiki. Sebut peran sebenarnya (Petugas Lapangan bukan
                // "admin"), netral bila peran tak dikenal.
                'note' => 'Ditandai selesai oleh '.(auth('admin')->user()?->labelPeran() ?? 'staf'),
                'admin_id' => auth('admin')->id(),
                'ip_address' => request()->ip(),
            ]);

            // Aksi laporan masuk jejak audit.
            AdminAuditLog::catat(auth('admin')->id(), 'selesai_laporan', $segar->tracking_code.' → selesai');

            // Hunt 23 B-S1: complete laporan asli menyalakan latch di
            // transaksi yang sama (juga untuk data lama yang diteruskan
            // sebelum latch ada).
            $this->nyalakanLatchBilaPemicu($segar, Report::STATUS_SELESAI);

            return Report::STATUS_SELESAI;
        });

        if ($hasil === 'demo') {
            return back()->with('error', 'Laporan contoh (DATA DEMO) tidak dapat ditandai selesai.');
        }

        if ($hasil === null) {
            $statusKini = $report->fresh()->status;

            return back()->with('error', 'Laporan berstatus "'.Report::statusLabels()[$statusKini].'" tidak bisa ditandai selesai — hanya laporan yang sudah diteruskan.');
        }

        return back()->with('success', 'Laporan '.$report->tracking_code.' ditandai selesai.');
    }

    /** Keputusan admin atas tanda laporan mirip (ZIP #122,
     * human-in-the-loop): 'abaikan' = bukan duplikat (tercatat,
     * tidak ditandai ulang), 'gabungkan' = laporan yang sama
     * (tercatat saja — kedua laporan tetap tersimpan, statusnya
     * tidak diubah otomatis; admin tetap memproses seperti biasa).
     * Route sudah dibatasi peran laporan.kelola (Admin/Moderator);
     * Pengamat/Petugas 403. Audit ditulis dalam transaksi yang sama. */
    public function duplicateDecision(Request $request, Report $report, ReportDuplicateMark $mark)
    {
        $validated = $request->validate([
            'keputusan' => ['required', 'in:abaikan,gabungkan'],
        ]);

        // Tanda harus benar-benar pasangan laporan ini (dua arah).
        if ((int) $mark->report_id !== (int) $report->id
            && (int) $mark->duplicate_report_id !== (int) $report->id) {
            abort(404);
        }

        $statusBaru = $validated['keputusan'] === 'gabungkan'
            ? ReportDuplicateMark::STATUS_DIGABUNGKAN
            : ReportDuplicateMark::STATUS_DIABAIKAN;

        $hasil = ImmediateTransaction::run(function () use ($mark, $statusBaru) {
            $segar = ReportDuplicateMark::whereKey($mark->id)->lockForUpdate()->firstOrFail();

            // Klik kedua / keputusan sudah ada: idempoten, tanpa
            // audit ganda dan tanpa menimpa keputusan pertama.
            if ($segar->status !== ReportDuplicateMark::STATUS_DITANDAI) {
                return 'sudah';
            }

            $segar->fill([
                'status' => $statusBaru,
                'decided_by' => auth('admin')->id(),
                'decided_at' => now(),
            ])->save();

            $kodeA = Report::whereKey($segar->report_id)->value('tracking_code');
            $kodeB = Report::whereKey($segar->duplicate_report_id)->value('tracking_code');

            AdminAuditLog::catat(
                auth('admin')->id(),
                $statusBaru === ReportDuplicateMark::STATUS_DIGABUNGKAN
                    ? 'gabungkan_laporan_mirip'
                    : 'abaikan_laporan_mirip',
                $kodeA.' ↔ '.$kodeB.($statusBaru === ReportDuplicateMark::STATUS_DIGABUNGKAN
                    ? ' digabungkan sebagai laporan yang sama (kedua laporan tetap tersimpan)'
                    : ' ditandai bukan duplikat')
            );

            return 'ok';
        });

        if ($hasil === 'sudah') {
            return back()->with('success', 'Tanda laporan mirip ini sudah diputuskan sebelumnya.');
        }

        return back()->with('success', $statusBaru === ReportDuplicateMark::STATUS_DIGABUNGKAN
            ? 'Laporan mirip digabungkan sebagai laporan yang sama. Kedua laporan tetap tersimpan dan statusnya tidak berubah otomatis.'
            : 'Tanda laporan mirip diabaikan: dicatat sebagai bukan duplikat dan tidak akan ditandai ulang.');
    }

    /** Sembunyikan laporan dari daftar admin saja (tetap publik). Hapus permanen lewat X
     * di tab Tersembunyi, wajib kata sandi. */
    public function hideReport(Report $report)
    {
        // Status + is_hidden dibaca ulang di dalam ImmediateTransaction — klik kedua
        // tombol X membaca is_hidden yang sudah true dan mengembalikan 'sudah' tanpa
        // audit ganda.
        $hasil = ImmediateTransaction::run(function () use ($report) {
            $segar = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();

            if ($segar->is_hidden) {
                return 'sudah';
            }

            // 'is_hidden' tidak ada di $fillable — assignment langsung.
            $segar->is_hidden = true;
            $segar->save();

            AdminAuditLog::catat(auth('admin')->id(), 'sembunyikan_laporan', $segar->tracking_code.' disembunyikan dari daftar');

            return 'ok';
        });

        if ($hasil === 'sudah') {
            return back()->with('success', 'Laporan '.$report->tracking_code.' sudah disembunyikan dari daftar.');
        }

        return back()->with('success', 'Laporan '.$report->tracking_code.' disembunyikan dari daftar.');
    }

    /** Tampilkan lagi laporan yang disembunyikan: jalan kembali dari hideReport. Audit
     * 'tampilkan_laporan' ditulis di dalam transaksi yang sama dengan aksinya. */
    public function unhideReport(Report $report)
    {
        // is_hidden dibaca ulang di dalam ImmediateTransaction — klik kedua "Tampilkan
        // lagi" membaca is_hidden yang sudah false dan mengembalikan 'sudah' tanpa audit
        // ganda.
        $hasil = ImmediateTransaction::run(function () use ($report) {
            $segar = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();

            if (! $segar->is_hidden) {
                return 'sudah';
            }

            // 'is_hidden' tidak ada di $fillable — assignment langsung.
            $segar->is_hidden = false;
            $segar->save();

            AdminAuditLog::catat(auth('admin')->id(), 'tampilkan_laporan', $segar->tracking_code.' ditampilkan lagi di daftar');

            return 'ok';
        });

        if ($hasil === 'sudah') {
            return back()->with('success', 'Laporan '.$report->tracking_code.' sudah tampil di daftar.');
        }

        return back()->with('success', 'Laporan '.$report->tracking_code.' ditampilkan lagi di daftar.');
    }

    /** Hapus laporan permanen: baris laporan + file foto + baris terkait (dukungan,
     * riwayat status). Foto dihapus sesudah transaksi commit (bila transaksi gagal,
     * laporan + foto tetap utuh). */
    public function destroyReport(Request $request, Report $report)
    {
        // Hapus permanen wajib konfirmasi kata sandi admin (rule current_password guard
        // admin, pola updatePassword). Throttle route juga diturunkan ke 10/menit
        // (routes/web.php).
        try {
            // Lockout per akun + audit kegagalan beruntun.
            $this->validasiKonfirmasiKataSandi(
                $request,
                'hapus_laporan',
                'Kata sandi wajib diisi untuk menghapus laporan permanen.',
                'Kata sandi salah — laporan tidak dihapus.'
            );
        } catch (ValidationException $e) {
            // (bug "hapus permanen ga berfungsi"): form hapus juga hidup di drawer detail
            // (admin.js mengambil isi halaman detail ke panel). validate() biasa
            // me-redirect back() ke halaman daftar dengan error bag.
            // Hunt 30 C-r12: HANYA flash, tanpa error bag
            // current_password — di daftar laporan satu-satunya
            // @error('current_password') ada di form ekspor CSV,
            // jadi error hapus tampil menempel di form ekspor
            // seolah ekspor yang gagal, plus pesan yang sama dobel
            // (flash + error bag). Flash layout tampil sekali di
            // halaman mana pun form hapus dikirim (daftar/detail/
            // drawer).
            return back()
                ->with('error', $e->errors()['current_password'][0] ?? 'Kata sandi salah — laporan tidak dihapus.');
        }

        $kode = $report->tracking_code;
        $judul = $report->title;
        $foto = $report->photo_path;

        // Baris dibaca ulang di dalam transaksi (pola hideReport) — dua klik/hapus
        // bersamaan tidak lagi menulis dua audit hapus + sukses untuk laporan yang sudah
        // hilang.
        $hasil = ImmediateTransaction::run(function () use ($report, $kode, $judul) {
            $segar = Report::whereKey($report->id)->lockForUpdate()->first();

            if ($segar === null) {
                return 'tidak_ada';
            }

            // Audit ini sengaja tetap ada sesudah laporan hilang (kode + judul) — teks
            // konfirmasi di UI menyatakan itu, bukan mengklaim hilang dari mana-mana.
            AdminAuditLog::catat(auth('admin')->id(), 'hapus_laporan', $kode.' — '.$judul);

            $segar->statusHistories()->delete();
            $segar->supports()->delete();
            $segar->delete();

            return 'ok';
        });

        if ($hasil === 'tidak_ada') {
            return redirect()->route('admin.reports.index')
                ->with('error', 'Laporan '.$kode.' sudah dihapus sebelumnya.');
        }

        $this->hapusFoto($foto);

        return redirect()->route('admin.reports.index')
            ->with('success', 'Laporan '.$kode.' berhasil dihapus permanen beserta foto dan riwayatnya.');
    }

    /** Tolak laporan — alasan wajib, tercatat di riwayat + tampil di lacak. */
    public function rejectReport(Request $request, Report $report)
    {
        $validated = $request->validate([
            'alasan' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'alasan.required' => 'Alasan penolakan wajib diisi.',
            'alasan.min' => 'Alasan penolakan minimal 10 karakter.',
            'alasan.max' => 'Alasan penolakan maksimal 500 karakter.',
        ]);

        // Status dibaca ulang di dalam ImmediateTransaction — klik kedua "Tolak" membaca
        // status yang sudah ditolak dan ditolak rapi, bukan menulis riwayat/audit ganda.
        $hasil = ImmediateTransaction::run(function () use ($report, $validated) {
            // Hunt 23 A-S2: lockForUpdate baris laporan (no-op di SQLite,
            // kunci baris sungguhan di MySQL) — transisi dua admin terserialisasi.
            $segar = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();

            // Penolakan dari 'diteruskan' ditolak. Timeline lacak 'diteruskan → ditolak'
            // tanpa penjelasan dilarang. Penolakan hanya dari baru_masuk / diperiksa_ai
            // /menunggu_admin.
            if ($segar->status === Report::STATUS_TERUSKAN) {
                return 'diteruskan';
            }

            if (in_array($segar->status, [Report::STATUS_SELESAI, Report::STATUS_TOLAK], true)) {
                return null;
            }

            // 'status' tidak ada di $fillable — assignment langsung.
            $segar->status = Report::STATUS_TOLAK;
            $segar->save();
            ReportStatusHistory::create([
                'report_id' => $segar->id,
                'status' => Report::STATUS_TOLAK,
                'note' => $validated['alasan'],
                'admin_id' => auth('admin')->id(),
                'ip_address' => request()->ip(),
            ]);

            // Aksi laporan masuk jejak audit. Alasan penolakan ikut detail audit
            // (internal) — bila laporan dihapus permanen, riwayat ikut hilang dan alasan
            // tidak boleh hilang total (pola alasan return).
            AdminAuditLog::catat(auth('admin')->id(), 'tolak_laporan', $segar->tracking_code.' → ditolak (alasan: '.$validated['alasan'].')');

            return Report::STATUS_TOLAK;
        });

        if ($hasil === 'diteruskan') {
            return back()->with('error', 'Laporan yang sudah diteruskan tidak bisa ditolak lagi — surat pengantar mungkin sudah dicetak dan tidak bisa ditarik kembali.');
        }

        if ($hasil === null) {
            return back()->with('error', 'Laporan yang sudah selesai atau sudah ditolak tidak bisa ditolak lagi.');
        }

        return back()->with('success', 'Laporan '.$report->tracking_code.' ditolak.');
    }

    /** Ganti foto laporan — validasi + pembersihan sama seperti upload publik
     * (PhotoStorage). Setiap ganti foto tercatat di log audit (foto lama → foto baru). */
    public function updatePhoto(Request $request, Report $report)
    {
        // Foto laporan final (selesai/ditolak) tidak bisa diganti — guard final yang sama
        // seperti narasi/urgensi/dinas di updateReport. Dicek di sini + diulang atas
        // baris segar di dalam transaksi di bawah (race status).
        if (in_array($report->status, [Report::STATUS_SELESAI, Report::STATUS_TOLAK], true)) {
            return back()->with('error', 'Laporan yang sudah selesai atau ditolak tidak bisa diubah narasi, urgensi, dinas tujuan, atau fotonya.');
        }

        $request->validate([
            'photo' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
        ], [
            'photo.required' => 'Pilih foto pengganti.',
            'photo.file' => 'Foto harus berupa file gambar yang valid.',
            'photo.max' => 'Ukuran foto maksimal 5 MB.',
            'photo.mimes' => 'Foto harus berformat JPG, PNG, atau WebP.',
        ]);

        $pathBaru = $this->photoStorage->storeCleanPhoto($request->file('photo'));

        if ($pathBaru === null) {
            return back()
                ->withErrors(['photo' => 'Foto tidak dapat diproses. Pastikan file adalah gambar yang valid.'])
                ->withInput();
        }

        // Foto yang sedang diganti dibaca ulang di dalam ImmediateTransaction. Ganti foto
        // wajib tercatat di log audit. Foto lama → foto baru (nama file/path saja, bukan
        // isi file).
        $pathLama = $report->photo_path;

        try {
            $diganti = ImmediateTransaction::run(function () use ($report, $pathBaru, $pathLama) {
                $segar = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();

                // Status segar final (race) = tolak.
                if (in_array($segar->status, [Report::STATUS_SELESAI, Report::STATUS_TOLAK], true)) {
                    return 'final';
                }

                if ($segar->photo_path !== $pathLama) {
                    return false;
                }

                // 'photo_path' tidak ada di $fillable — assignment langsung.
                $segar->photo_path = $pathBaru;
                $segar->save();

                AdminAuditLog::catat(
                    auth('admin')->id(),
                    'ganti_foto_laporan',
                    $segar->tracking_code.' foto: '.($pathLama ?? '—').' → '.$pathBaru
                );

                return true;
            });
        } catch (\Throwable $e) {
            $this->hapusFoto($pathBaru);

            throw $e;
        }

        if ($diganti === 'final') {
            $this->hapusFoto($pathBaru);

            return back()->with('error', 'Laporan yang sudah selesai atau ditolak tidak bisa diubah narasi, urgensi, dinas tujuan, atau fotonya.');
        }

        if (! $diganti) {
            $this->hapusFoto($pathBaru);

            return back()->with('error', 'Foto laporan '.$report->tracking_code.' sudah diganti — muat ulang halaman sebelum mengganti lagi.');
        }

        $this->hapusFoto($pathLama);

        return back()->with('success', 'Foto laporan '.$report->tracking_code.' berhasil diganti.');
    }

    // Cerita masyarakat: CRUD + terbit/tarik

    public function storiesIndex()
    {
        return view('admin.stories.index', [
            // Tiebreaker id.
            'stories' => Story::latest()->orderBy('id', 'desc')->paginate(20),
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    public function createStory()
    {
        return view('admin.stories.form', [
            'story' => new Story,
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    public function storeStory(Request $request)
    {
        $validated = $this->validateStory($request);

        $story = new Story([
            'title' => $validated['title'],
            'body' => $validated['body'],
            'author_name' => $this->nullIfBlank($validated['author_name'] ?? null),
            'published_at' => $request->boolean('published') ? now() : null,
        ]);

        if ($request->hasFile('photo')) {
            $path = $this->photoStorage->storeCleanPhoto($request->file('photo'), false);

            if ($path === null) {
                return back()
                    ->withErrors(['photo' => 'Foto tidak dapat diproses. Pastikan file adalah gambar yang valid.'])
                    ->withInput();
            }

            $story->photo_path = $path;
        }

        // Simpan + audit dalam satu ImmediateTransaction. Bila transaksi melempar, foto
        // yang sudah disimpan di atas ikut dihapus supaya tidak yatim di storage — pola
        // ReportController::store.
        try {
            ImmediateTransaction::run(function () use ($story) {
                $story->save();

                AdminAuditLog::catat(auth('admin')->id(), 'buat_cerita', $story->title);
            });
        } catch (\Throwable $e) {
            $this->hapusFoto($story->photo_path);

            throw $e;
        }

        return redirect()
            ->route('admin.stories.index')
            ->with('success', 'Cerita berhasil dibuat'.($story->published_at ? ' dan diterbitkan.' : ' sebagai draf.'));
    }

    public function editStory(Story $story)
    {
        return view('admin.stories.form', [
            'story' => $story,
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    /** Token versi isi cerita (hash isi saat form dirender). Hash isi (bukan updated_at)
     * supaya perubahan dalam detik yang sama tetap terdeteksi. */
    public static function versiCerita(Story $story): string
    {
        return hash('sha256', json_encode([
            $story->title,
            $story->body,
            $story->author_name,
            $story->published_at?->toDateTimeString(),
            $story->photo_path,
        ]));
    }

    public function updateStory(Request $request, Story $story)
    {
        $validated = $this->validateStory($request);

        // Token versi isi wajib — POST tanpa versi_cerita (form lama/tab basi) ditolak,
        // sama seperti token yang tidak cocok dengan isi segar.
        $tokenVersi = $request->input('versi_cerita');
        $tokenVersi = is_string($tokenVersi) && $tokenVersi !== '' ? $tokenVersi : null;

        if ($tokenVersi === null || ! hash_equals(self::versiCerita($story->fresh() ?? $story), $tokenVersi)) {
            return back()
                ->with('error', 'Cerita "'.$story->title.'" sudah diubah admin lain sejak halaman ini dibuka — muat ulang halaman sebelum mengedit lagi, supaya perubahan admin lain tidak tertimpa.')
                ->withInput();
        }

        $data = [
            'title' => $validated['title'],
            'body' => $validated['body'],
            'author_name' => $this->nullIfBlank($validated['author_name'] ?? null),
            // published_at masa depan warisan bukan terbit — centang "Terbitkan sekarang"
            // menerbitkannya sekarang juga, bukan mempertahankan tanggal masa depan.
            'published_at' => $request->boolean('published')
                ? (($story->published_at !== null && $story->published_at->lte(now())) ? $story->published_at : now())
                : null,
        ];

        // Foto baru (bila ada) diproses dulu; foto lama baru dihapus sesudah update
        // berhasil, supaya cerita tidak kehilangan foto bila proses gagal.
        $pathLama = null;

        if ($request->hasFile('photo')) {
            $path = $this->photoStorage->storeCleanPhoto($request->file('photo'), false);

            if ($path === null) {
                return back()
                    ->withErrors(['photo' => 'Foto tidak dapat diproses. Pastikan file adalah gambar yang valid.'])
                    ->withInput();
            }

            $pathLama = $story->photo_path;
            $data['photo_path'] = $path;
        }

        // Bandingkan dulu nilai lama vs baru. Bila tidak ada perubahan, lewati tulis +
        // audit (pola di updateReport. Sebelumnya updateStory menulis audit 'ubah_cerita'
        // meski form disubmit ulang tanpa perubahan).
        $tidakBerubah = $data['title'] === $story->title
            && $data['body'] === $story->body
            && $data['author_name'] === $this->nullIfBlank($story->author_name)
            && ($request->boolean('published') === ($story->published_at !== null && $story->published_at->lte(now())))
            && ! isset($data['photo_path']);

        if ($tidakBerubah) {
            return redirect()->route('admin.stories.index')->with('success', 'Tidak ada perubahan pada cerita "'.$story->title.'".');
        }

        // Ubah + audit dalam satu ImmediateTransaction; foto lama baru dihapus sesudah
        // transaksi berhasil, supaya cerita tidak kehilangan foto bila gagal. Pola
        // ReportController::store.
        $pathBaru = $data['photo_path'] ?? null;

        try {
            // Cek ulang token atas baris segar di dalam transaksi (admin lain bisa
            // menyimpan di antara cek di atas dan transaksi ini) dan tulis ke baris
            // segar, bukan model basi route binding.
            $hasilUbah = ImmediateTransaction::run(function () use ($story, $data, $tokenVersi) {
                // Hunt 24 B-r3: lockForUpdate baris cerita (serial di MySQL).
                $segar = Story::whereKey($story->id)->lockForUpdate()->firstOrFail();

                if ($tokenVersi === null || ! hash_equals(self::versiCerita($segar), $tokenVersi)) {
                    return 'basi';
                }

                $segar->update($data);

                AdminAuditLog::catat(auth('admin')->id(), 'ubah_cerita', $segar->title);

                return 'ok';
            });
        } catch (\Throwable $e) {
            $this->hapusFoto($pathBaru);

            throw $e;
        }

        if ($hasilUbah === 'basi') {
            $this->hapusFoto($pathBaru);

            return back()
                ->with('error', 'Cerita "'.$story->title.'" sudah diubah admin lain sejak halaman ini dibuka — muat ulang halaman sebelum mengedit lagi, supaya perubahan admin lain tidak tertimpa.')
                ->withInput();
        }

        $this->hapusFoto($pathLama);

        return redirect()->route('admin.stories.index')->with('success', 'Cerita berhasil diperbarui.');
    }

    public function destroyStory(Request $request, Story $story)
    {
        // Hapus permanen wajib konfirmasi kata sandi admin + throttle 10/menit di
        // routes/web.php. Lockout per akun + audit kegagalan beruntun.
        $this->validasiKonfirmasiKataSandi(
            $request,
            'hapus_cerita',
            'Kata sandi wajib diisi untuk menghapus cerita permanen.',
            'Kata sandi salah — cerita tidak dihapus.'
        );

        $path = $story->photo_path;
        $judul = $story->title;

        // Baris dibaca ulang di dalam transaksi (pola destroyReport) — dua submit
        // bersamaan tidak lagi menulis dua audit hapus + sukses untuk cerita yang sudah
        // hilang. Foto baru dihapus sesudah transaksi berhasil.
        $hasil = ImmediateTransaction::run(function () use ($story, $judul) {
            // Hunt 24 A-r01/B-r3: lockForUpdate baris cerita.
            $segar = Story::whereKey($story->id)->lockForUpdate()->first();

            if ($segar === null) {
                return 'tidak_ada';
            }

            AdminAuditLog::catat(auth('admin')->id(), 'hapus_cerita', $judul);

            $segar->delete();

            return 'ok';
        });

        if ($hasil === 'tidak_ada') {
            return redirect()->route('admin.stories.index')
                ->with('error', 'Cerita "'.$judul.'" sudah dihapus sebelumnya.');
        }

        $this->hapusFoto($path);

        return redirect()->route('admin.stories.index')->with('success', 'Cerita berhasil dihapus.');
    }

    /** Terbitkan cerita (published_at = sekarang). */
    public function publishStory(Story $story)
    {
        // published_at dibaca ulang di dalam ImmediateTransaction — klik kedua
        // "Terbitkan" membaca published_at yang sudah terisi dan mengembalikan 'sudah'
        // tanpa audit ganda; simpan + audit satu transaksi.
        $hasil = ImmediateTransaction::run(function () use ($story) {
            // Hunt 24 A-r01/B-r3: lockForUpdate baris cerita.
            $segar = Story::whereKey($story->id)->lockForUpdate()->firstOrFail();

            // Tanggal masa depan = belum terbit; Terbitkan memajukannya ke sekarang.
            if ($segar->published_at !== null && $segar->published_at->lte(now())) {
                return 'sudah';
            }

            $segar->update(['published_at' => now()]);

            AdminAuditLog::catat(auth('admin')->id(), 'terbit_cerita', $segar->title);

            return 'ok';
        });

        if ($hasil === 'sudah') {
            return back()->with('success', 'Cerita "'.$story->title.'" sudah diterbitkan.');
        }

        return back()->with('success', 'Cerita "'.$story->title.'" diterbitkan.');
    }

    /** Tarik cerita dari halaman publik (published_at = null). */
    public function unpublishStory(Story $story)
    {
        // Sama seperti publishStory — klik kedua "Tarik" membaca published_at yang sudah
        // null dan mengembalikan 'sudah' tanpa audit ganda.
        $hasil = ImmediateTransaction::run(function () use ($story) {
            // Hunt 24 A-r01/B-r3: lockForUpdate baris cerita.
            $segar = Story::whereKey($story->id)->lockForUpdate()->firstOrFail();

            if ($segar->published_at === null) {
                return 'sudah';
            }

            $segar->update(['published_at' => null]);

            AdminAuditLog::catat(auth('admin')->id(), 'tarik_cerita', $segar->title);

            return 'ok';
        });

        if ($hasil === 'sudah') {
            return back()->with('success', 'Cerita "'.$story->title.'" sudah ditarik dari halaman publik.');
        }

        return back()->with('success', 'Cerita "'.$story->title.'" ditarik dari halaman publik.');
    }

    /** Hapus satu file foto dari disk 'public' (abaikan bila kosong). Bila file ada tapi
     * penghapusannya gagal (izin/disk), catat warning — sebelumnya gagal diam-diam dan
     * file jadi yatim tanpa jejak. */
    private function hapusFoto(?string $path): void
    {
        // Hapus dari disk privat 'foto' dan public lama (sentinel placeholder.jpg dijaga
        // di PhotoStorage::hapus, kegagalan hapus di-log).
        $this->photoStorage->hapus($path);
    }

    /** Validasi form cerita (buat + ubah) — foto opsional, maks 5 MB. */
    private function validateStory(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'min:5', 'max:200'],
            'body' => ['required', 'string', 'min:50', 'max:20000'],
            'author_name' => ['nullable', 'string', 'max:100'],
            'photo' => ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
        ], [
            'title.required' => 'Judul cerita wajib diisi.',
            'title.min' => 'Judul cerita minimal 5 karakter.',
            'title.max' => 'Judul cerita maksimal 200 karakter.',
            'body.required' => 'Isi cerita wajib diisi.',
            'body.min' => 'Isi cerita minimal 50 karakter.',
            'body.max' => 'Isi cerita maksimal 20000 karakter.',
            'author_name.max' => 'Nama penulis maksimal 100 karakter.',
            'photo.file' => 'Foto harus berupa file gambar yang valid.',
            'photo.max' => 'Ukuran foto maksimal 5 MB.',
            'photo.mimes' => 'Foto harus berformat JPG, PNG, atau WebP.',
        ]);
    }

    // Pengumuman di beranda: buat/ubah/aktifkan/nonaktifkan/hapus. Pola yang sama seperti
    // cerita di atas (simpan + audit dalam satu ImmediateTransaction).

    public function pengumumanIndex()
    {
        return view('admin.pengumuman.index', [
            // Tiebreaker id.
            'pengumuman' => Pengumuman::latest()->orderBy('id', 'desc')->paginate(20),
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    public function createPengumuman()
    {
        return view('admin.pengumuman.form', [
            'pengumuman' => new Pengumuman(['is_active' => true]),
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    public function storePengumuman(Request $request)
    {
        $validated = $this->validatePengumuman($request);

        $pengumuman = new Pengumuman([
            'title' => $validated['title'],
            'body' => $validated['body'],
            'is_active' => $request->boolean('is_active'),
            'expires_at' => $validated['expires_at'] ?? null,
        ]);

        // Tolak pengumuman aktif ke-6 (maks 5 tampil di beranda) — dicek di dalam
        // transaksi supaya dua admin yang bersamaan tidak sama-sama lolos.
        $hasil = $this->denganKunciKuotaPengumuman(fn () => ImmediateTransaction::run(function () use ($pengumuman) {
            if ($pengumuman->is_active && ! $pengumuman->sudahKedaluwarsa() && Pengumuman::active()->lockForUpdate()->get(['id'])->count() >= self::PENGUMUMAN_AKTIF_MAKS) {
                return 'penuh';
            }

            $pengumuman->save();

            AdminAuditLog::catat(auth('admin')->id(), 'buat_pengumuman', $pengumuman->title);

            return 'ok';
        }));

        if ($hasil === 'penuh') {
            return back()
                ->with('error', 'Maksimal '.self::PENGUMUMAN_AKTIF_MAKS.' pengumuman aktif — nonaktifkan salah satu pengumuman aktif sebelum membuat pengumuman aktif yang baru.')
                ->withInput();
        }

        if ($hasil === 'sibuk') {
            return back()
                ->with('error', 'Sistem sedang sibuk memproses pengumuman lain — coba lagi sebentar.')
                ->withInput();
        }

        return redirect()
            ->route('admin.pengumuman.index')
            ->with('success', 'Pengumuman berhasil dibuat'.($pengumuman->sudahKedaluwarsa()
                ? ' tetapi sudah kedaluwarsa sehingga tidak ditampilkan di beranda.'
                : ($pengumuman->is_active ? ' dan ditampilkan di beranda.' : ' sebagai tidak aktif.')));
    }

    public function editPengumuman(Pengumuman $pengumuman)
    {
        return view('admin.pengumuman.form', [
            'pengumuman' => $pengumuman,
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    /** Token versi isi pengumuman (pola versiCerita). */
    public static function versiPengumuman(Pengumuman $pengumuman): string
    {
        return hash('sha256', json_encode([
            $pengumuman->title,
            $pengumuman->body,
            (bool) $pengumuman->is_active,
            $pengumuman->expires_at?->toDateTimeString(),
        ]));
    }

    public function updatePengumuman(Request $request, Pengumuman $pengumuman)
    {
        $validated = $this->validatePengumuman($request);

        // Token versi wajib (pola cerita) — dua admin mengedit pengumuman bersamaan tidak
        // lagi saling menimpa diam-diam; POST tanpa token ditolak.
        $tokenVersi = $request->input('versi_pengumuman');
        $tokenVersi = is_string($tokenVersi) && $tokenVersi !== '' ? $tokenVersi : null;

        if ($tokenVersi === null
            || ! hash_equals(self::versiPengumuman($pengumuman->fresh() ?? $pengumuman), $tokenVersi)) {
            return back()
                ->with('error', 'Pengumuman "'.$pengumuman->title.'" sudah diubah admin lain sejak halaman ini dibuka — muat ulang halaman sebelum mengedit lagi, supaya perubahan admin lain tidak tertimpa.')
                ->withInput();
        }

        $data = [
            'title' => $validated['title'],
            'body' => $validated['body'],
            'is_active' => $request->boolean('is_active'),
            'expires_at' => $validated['expires_at'] ?? null,
        ];

        // (pola updateStory): bila tidak ada perubahan, lewati tulis + audit.
        $tidakBerubah = $data['title'] === $pengumuman->title
            && $data['body'] === $pengumuman->body
            && $data['is_active'] === (bool) $pengumuman->is_active
            && ($data['expires_at'] === null
                ? $pengumuman->expires_at === null
                : $pengumuman->expires_at !== null
                    && $pengumuman->expires_at->equalTo(\Illuminate\Support\Carbon::parse($data['expires_at'])));

        if ($tidakBerubah) {
            return redirect()->route('admin.pengumuman.index')->with('success', 'Tidak ada perubahan pada pengumuman "'.$pengumuman->title.'".');
        }

        // Gate yang sama seperti storePengumuman /activatePengumuman (maks 5 aktif) —
        // dicek di dalam transaksi supaya dua admin yang bersamaan tidak sama-sama lolos.
        $hasil = $this->denganKunciKuotaPengumuman(fn () => ImmediateTransaction::run(function () use ($pengumuman, $data, $tokenVersi) {
            $segar = Pengumuman::whereKey($pengumuman->id)->lockForUpdate()->firstOrFail();

            // Cek ulang token atas baris segar + tulis ke baris segar (bukan model
            // binding basi).
            if ($tokenVersi === null || ! hash_equals(self::versiPengumuman($segar), $tokenVersi)) {
                return 'basi';
            }

            // Hunt 22 r09: kuota dihitung dari TRANSISI masuk himpunan aktif
            // tampil (is_active + belum kedaluwarsa), bukan hanya dari
            // is_active false — pengumuman aktif-tapi-kedaluwarsa yang
            // diperpanjang tanggalnya ikut jadi aktif ke-6 bila kuota penuh.
            $terhitungAktifSebelum = (bool) $segar->is_active && ! $segar->sudahKedaluwarsa();
            $terhitungAktifSesudah = $data['is_active'] && ! (new Pengumuman($data))->sudahKedaluwarsa();

            if ($terhitungAktifSesudah && ! $terhitungAktifSebelum
                && Pengumuman::active()->lockForUpdate()->get(['id'])->count() >= self::PENGUMUMAN_AKTIF_MAKS) {
                return 'penuh';
            }

            $segar->update($data);

            AdminAuditLog::catat(auth('admin')->id(), 'ubah_pengumuman', $segar->title);

            return 'ok';
        }));

        if ($hasil === 'basi') {
            return back()
                ->with('error', 'Pengumuman "'.$pengumuman->title.'" sudah diubah admin lain sejak halaman ini dibuka — muat ulang halaman sebelum mengedit lagi, supaya perubahan admin lain tidak tertimpa.')
                ->withInput();
        }

        if ($hasil === 'penuh') {
            return back()
                ->with('error', 'Maksimal '.self::PENGUMUMAN_AKTIF_MAKS.' pengumuman aktif — nonaktifkan salah satu pengumuman aktif sebelum mengaktifkan "'.$pengumuman->title.'".')
                ->withInput();
        }

        if ($hasil === 'sibuk') {
            return back()
                ->with('error', 'Sistem sedang sibuk memproses pengumuman lain — coba lagi sebentar.')
                ->withInput();
        }

        $pengumumanSegar = $pengumuman->fresh() ?? $pengumuman;

        return redirect()->route('admin.pengumuman.index')->with('success', 'Pengumuman berhasil diperbarui'.($pengumumanSegar->sudahKedaluwarsa()
            ? ' tetapi sudah kedaluwarsa sehingga tidak ditampilkan di beranda.'
            : ($pengumumanSegar->is_active ? ' dan ditampilkan di beranda.' : ' sebagai tidak aktif sehingga tidak ditampilkan di beranda.')));
    }

    /** Aktifkan pengumuman (tampil lagi di beranda). */
    public function activatePengumuman(Pengumuman $pengumuman)
    {
        // (pola publishStory): is_active dibaca ulang di dalam ImmediateTransaction —
        // klik kedua mengembalikan 'sudah' tanpa audit ganda; simpan + audit satu
        // transaksi.
        $hasil = $this->denganKunciKuotaPengumuman(fn () => ImmediateTransaction::run(function () use ($pengumuman) {
            $segar = Pengumuman::whereKey($pengumuman->id)->lockForUpdate()->firstOrFail();

            if ($segar->sudahKedaluwarsa()) {
                return 'kedaluwarsa';
            }

            if ($segar->is_active) {
                return 'sudah';
            }

            // Tolak aktivasi ke-6 (maks 5 pengumuman aktif).
            if (Pengumuman::active()->lockForUpdate()->get(['id'])->count() >= self::PENGUMUMAN_AKTIF_MAKS) {
                return 'penuh';
            }

            $segar->update(['is_active' => true]);

            AdminAuditLog::catat(auth('admin')->id(), 'aktifkan_pengumuman', $segar->title);

            return 'ok';
        }));

        if ($hasil === 'kedaluwarsa') {
            return back()->with('error', 'Pengumuman "'.$pengumuman->title.'" sudah kedaluwarsa — ubah tanggal kedaluwarsanya dulu sebelum mengaktifkan lagi.');
        }

        if ($hasil === 'sudah') {
            return back()->with('success', 'Pengumuman "'.$pengumuman->title.'" sudah aktif.');
        }

        if ($hasil === 'penuh') {
            return back()->with('error', 'Maksimal '.self::PENGUMUMAN_AKTIF_MAKS.' pengumuman aktif — nonaktifkan salah satu pengumuman aktif sebelum mengaktifkan "'.$pengumuman->title.'".');
        }

        if ($hasil === 'sibuk') {
            return back()->with('error', 'Sistem sedang sibuk memproses pengumuman lain — coba lagi sebentar.');
        }

        return back()->with('success', 'Pengumuman "'.$pengumuman->title.'" diaktifkan dan tampil di beranda.');
    }

    /** Nonaktifkan pengumuman (hilang dari beranda). */
    public function deactivatePengumuman(Pengumuman $pengumuman)
    {
        // (pola unpublishStory): sama seperti activatePengumuman — klik kedua
        // mengembalikan 'sudah' tanpa audit ganda.
        $hasil = ImmediateTransaction::run(function () use ($pengumuman) {
            // Hunt 24 A-r01/B-r3: lockForUpdate baris pengumuman.
            $segar = Pengumuman::whereKey($pengumuman->id)->lockForUpdate()->firstOrFail();

            if (! $segar->is_active) {
                return 'sudah';
            }

            $segar->update(['is_active' => false]);

            AdminAuditLog::catat(auth('admin')->id(), 'nonaktifkan_pengumuman', $segar->title);

            return 'ok';
        });

        if ($hasil === 'sudah') {
            return back()->with('success', 'Pengumuman "'.$pengumuman->title.'" sudah tidak aktif.');
        }

        return back()->with('success', 'Pengumuman "'.$pengumuman->title.'" dinonaktifkan dan hilang dari beranda.');
    }

    /** Hapus pengumuman permanen. Wajib konfirmasi kata sandi admin + lockout per akun,
     * standar yang sama seperti hapus laporan/cerita permanen. */
    public function destroyPengumuman(Request $request, Pengumuman $pengumuman)
    {
        $this->validasiKonfirmasiKataSandi(
            $request,
            'hapus_pengumuman',
            'Kata sandi wajib diisi untuk menghapus pengumuman permanen.',
            'Kata sandi salah — pengumuman tidak dihapus.'
        );

        $judul = $pengumuman->title;

        // Baris dibaca ulang di dalam transaksi (pola destroyStory): dua submit bersamaan
        // tidak menulis dua audit/sukses untuk pengumuman yang sudah hilang. Audit
        // ditulis sebelum hapus dalam transaksi yang sama.
        $hasil = ImmediateTransaction::run(function () use ($pengumuman, $judul) {
            // Hunt 24 A-r01/B-r3: lockForUpdate baris pengumuman.
            $segar = Pengumuman::whereKey($pengumuman->id)->lockForUpdate()->first();

            if ($segar === null) {
                return 'tidak_ada';
            }

            AdminAuditLog::catat(auth('admin')->id(), 'hapus_pengumuman', $judul);

            $segar->delete();

            return 'ok';
        });

        if ($hasil === 'tidak_ada') {
            return redirect()->route('admin.pengumuman.index')
                ->with('error', 'Pengumuman "'.$judul.'" sudah dihapus sebelumnya.');
        }

        return redirect()->route('admin.pengumuman.index')
            ->with('success', 'Pengumuman "'.$judul.'" berhasil dihapus permanen.');
    }

    /** Kelola Admin: hanya Admin Utama yang bisa membuat akun admin untuk orang lain dan
     * menghapus admin lain. Admin yang dihapus tidak bisa login lagi dan sesi aktifnya
     * ditendang (baris sessions dihapus). */
    public function adminsIndex()
    {
        if ($tolak = $this->tolakBukanAdminUtama()) {
            return $tolak;
        }

        return view('admin.admins.index', [
            // Pilihan peran untuk form buat + ubah peran.
            'daftarPeran' => User::LABEL_PERAN,
            'admins' => User::where('role', 'admin')
                ->orderByDesc('is_super_admin')
                ->orderBy('id')
                ->get(),
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    /** Panduan Peran (ZIP #134): halaman khusus penjelasan peran staf —
     * dipindah dari Kelola Admin supaya daftar peran tidak menumpuk
     * panjang di atas tabel. Khusus Admin Utama, sama seperti
     * Kelola Admin (middleware super-admin + cek ulang di sini). */
    public function panduanPeran()
    {
        if ($tolak = $this->tolakBukanAdminUtama()) {
            return $tolak;
        }

        return view('admin.admins.panduan-peran', [
            'badgeBaru' => $this->badgeAntrean(),
        ]);
    }

    public function storeAdmin(Request $request)
    {
        if ($tolak = $this->tolakBukanAdminUtama()) {
            return $tolak;
        }

        // Normalisasi email sebelum validasi unik (mutator User menyimpan huruf kecil;
        // tanpa ini 'Baru@Contoh.id' lolos unik lalu menabrak indeks unik database).
        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email', ''))),
            'name' => trim(preg_replace('/\s+/u', ' ', (string) $request->input('name', ''))),
        ]);

        // Buat admin wajib konfirmasi kata sandi Admin Utama + lockout per akun — sesi
        // Admin Utama yang dicuri tidak boleh bisa membuat akun admin persisten
        // berkatasandi pilihan penyerang (jalur persistensi terkuat di aplikasi).
        $tokenKonfirmasi = $this->reservasiSlotKonfirmasi('buat_admin');

        try {
            $validated = $request->validate([
                // Regex nama disamakan dengan updateName.
                'name' => ['required', 'string', 'min:2', 'max:100', "regex:/^[\p{L}][\p{L}\s.'-]*$/u"],
                'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
                'password' => ['required', 'string', Password::defaults(), 'confirmed'],
                // Peran staf baru dipilih Admin Utama. Nullable + default peran paling
                // terbatas (Pengamat) di bawah — form tanpa field ini tidak boleh
                // diam-diam memberi kuasa Admin.
                'peran' => ['nullable', 'string', Rule::in(array_keys(User::LABEL_PERAN))],
                'current_password' => ['required', 'string', 'current_password:admin'],
            ], [
                'name.required' => 'Nama admin wajib diisi.',
                'name.min' => 'Nama admin minimal 2 karakter.',
                'name.max' => 'Nama admin maksimal 100 karakter.',
                'name.regex' => 'Nama hanya boleh berisi huruf, spasi, titik, tanda hubung, dan apostrof.',
                'email.required' => 'Email admin wajib diisi.',
                'email.email' => 'Alamat email tidak valid. Periksa kembali penulisannya.',
                'email.unique' => 'Email itu sudah terdaftar. Pakai email lain.',
                'password.required' => 'Kata sandi admin wajib diisi.',
                'password.password' => 'Kata sandi minimal 12 karakter dan harus mengandung huruf besar, huruf kecil, angka, dan simbol.',
                'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
                'peran.in' => 'Peran yang dipilih tidak dikenal.',
                'current_password.required' => 'Kata sandi Anda wajib diisi untuk membuat akun admin.',
                'current_password.current_password' => 'Kata sandi Anda salah — akun admin tidak dibuat.',
            ]);
        } catch (ValidationException $e) {
            if (isset($e->errors()['current_password'])) {
                $this->catatGagalKonfirmasi('buat_admin', $tokenKonfirmasi);
            } else {
                $this->lepaskanSlotKonfirmasi('buat_admin', $tokenKonfirmasi);
            }

            throw $e;
        } catch (\Throwable $e) {
            // Hunt 27 A-r02/B-r2: error non-validasi tidak
            // meninggalkan reservasi yatim 120 detik.
            $this->lepaskanSlotKonfirmasi('buat_admin', $tokenKonfirmasi);

            throw $e;
        }

        $this->bersihkanLockoutKonfirmasi('buat_admin', $tokenKonfirmasi);

        // Nama staf baru tidak boleh sama persis dengan staf dasbor mana pun yang sudah
        // ada.
        if ($pesanNama = $this->errorNamaStafDuplikat($validated['name'], null)) {
            throw ValidationException::withMessages(['name' => $pesanNama]);
        }

        $admin = new User([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);
        // Peran + penanda ditulis assignment langsung: 'role' dan 'is_super_admin'
        // sengaja tidak ada di $fillable.
        $admin->role = 'admin';
        $admin->peran = $validated['peran'] ?? User::PERAN_PENGAMAT;
        $admin->is_super_admin = false;
        // Kata sandi awal diketahui Admin Utama pembuatnya — admin baru wajib
        // menggantinya saat login pertama (EnsureAdmin membatasi ke Pengaturan sampai
        // diganti; updatePassword mematikan flag ini).
        $admin->must_change_password = true;
        // Dibuat oleh Admin Utama — email langsung terverifikasi tanpa kode verifikasi
        // email; masuk tanpa kode.
        $admin->email_verified_at = now();

        try {
            $hasilBuat = $this->denganKunciNamaStaf(fn () => ImmediateTransaction::run(function () use ($admin) {
                // Cek ulang duplikat nama di dalam transaksi (staf lain bisa
                // dibuat/diganti nama bersamaan).
                if ($this->errorNamaStafDuplikat($admin->name, null) !== null) {
                    return 'duplikat';
                }

                $admin->save();
                AdminAuditLog::catat(
                    auth('admin')->id(),
                    'buat_admin',
                    // Peran ikut tercatat di audit.
                    $admin->name.' ('.$admin->email.') — peran '.$admin->labelPeran()
                );

                return 'ok';
            }));
        } catch (UniqueConstraintViolationException) {
            // Lomba email duplikat (dua submit bersamaan sama-sama lolos validasi unik)
            // berakhir error validasi rapi, bukan 500.
            throw ValidationException::withMessages([
                'email' => 'Email itu sudah terdaftar. Pakai email lain.',
            ]);
        }

        if ($hasilBuat === 'duplikat') {
            throw ValidationException::withMessages([
                'name' => $this->errorNamaStafDuplikat($admin->name, null) ?? 'Nama itu sudah dipakai staf lain — pakai nama lain.',
            ]);
        }

        return redirect()->route('admin.admins.index')
            ->with('success', 'Akun '.$admin->labelPeran().' "'.$admin->name.'" ('.$admin->email.') berhasil dibuat. Ia masuk dengan email dan kata sandi awalnya (tanpa kode verifikasi); saat login pertama, ia juga wajib mengganti kata sandi awalnya.');
    }

    public function destroyAdmin(Request $request, User $user)
    {
        if ($tolak = $this->tolakBukanAdminUtama()) {
            return $tolak;
        }

        if (! $user->isAdmin()) {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Akun itu bukan akun admin.');
        }

        if ($user->id === auth('admin')->id()) {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Anda tidak bisa menghapus akun Anda sendiri.');
        }

        if ($user->isSuperAdmin()) {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Akun Admin Utama tidak bisa dihapus.');
        }

        // Hapus admin wajib konfirmasi kata sandi Admin Utama + lockout per akun (pola
        // storeAdmin di atas).
        $this->validasiKonfirmasiKataSandi(
            $request,
            'hapus_admin',
            'Kata sandi Anda wajib diisi untuk menghapus akun admin.',
            'Kata sandi Anda salah — akun admin tidak dihapus.'
        );

        $nama = $user->name;
        $email = $user->email;
        // Path foto profil staf yang dihapus — ditangkap dari baris segar di dalam
        // transaksi, filenya dibersihkan sesudah akun benar-benar terhapus.
        $pathFotoStaf = null;

        // Baris dibaca ulang di dalam transaksi (pola destroyPengumuman) + guard diulang
        // atas baris segar: dua submit bersamaan / perubahan peran di tengah jalan tidak
        // menghapus akun yang salah.
        $hasil = ImmediateTransaction::run(function () use ($user, $nama, $email, &$pathFotoStaf) {
            // Hunt 24 A-r01: lockForUpdate baris user — hapus vs ubah
            // peran/koreksi email akun yang sama terserialisasi di MySQL,
            // audit tidak tercatat untuk aksi yang tidak terjadi.
            $segar = User::whereKey($user->id)->lockForUpdate()->first();

            if ($segar === null) {
                return 'tidak_ada';
            }

            if (! $segar->isAdmin() || $segar->isSuperAdmin()
                || $segar->id === auth('admin')->id()) {
                return 'ditolak';
            }

            // Backfill snapshot nama/email pelaku pada baris audit + riwayat lama milik
            // admin ini yang belum punya snapshot (baris sebelum migrasi snapshot
            // /ditulis jalur lain) sebelum akunnya hilang.
            DB::table('admin_audit_logs')
                ->where('admin_id', $segar->id)
                ->whereNull('admin_name')
                ->update(['admin_name' => $nama, 'admin_email' => $email]);
            DB::table('report_status_histories')
                ->where('admin_id', $segar->id)
                ->whereNull('admin_name')
                ->update(['admin_name' => $nama, 'admin_email' => $email]);

            $pathFotoStaf = $segar->photo_path;

            AdminAuditLog::catat(
                auth('admin')->id(),
                'hapus_admin',
                // Peran akun yang dihapus ikut tercatat.
                $nama.' ('.$email.') — peran '.$segar->labelPeran()
            );

            $segar->delete();

            return 'ok';
        });

        if ($hasil === 'ok') {
            // Foto wajah staf terhapus tidak boleh menetap di disk privat (retensi data
            // pribadi).
            $this->photoStorage->hapus($pathFotoStaf);

            // Tendang sesi admin terhapus dari payload-nya — sesi guard admin ber-user_id
            // NULL, jadi hapus by user_id saja tidak menangkapnya dan baris sesi yatim
            // tertinggal. Aksesnya toh berakhir karena akunnya sudah hilang.
            DB::table('sessions')->where('user_id', $user->id)->delete();

            // Hunt 26 A-r05/B-r6: pindai per potongan + saring masa
            // hidup sesi (helper bersama), bukan memuat semua sesi
            // tamu sekaligus.
            self::cabutSesiAdminMilikUser($user->id);
        }

        if ($hasil === 'tidak_ada') {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Akun admin "'.$nama.'" sudah dihapus sebelumnya.');
        }

        if ($hasil === 'ditolak') {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Akun admin "'.$nama.'" tidak bisa dihapus.');
        }

        return redirect()->route('admin.admins.index')
            ->with('success', 'Akun admin "'.$nama.'" ('.$email.') berhasil dihapus. Akun itu tidak bisa dipakai masuk lagi.');
    }

    /** Nama staf dasbor tidak boleh sama persis dengan staf lain (kapital/spasi
     * diabaikan). Kembalikan pesan error bila duplikat, atau null. */
    /** Hunt 25 B-r12: cek duplikat nama staf + simpan diserialisasi kunci
     * cache global — di MySQL dua buat/ganti nama bersamaan tidak lagi
     * sama-sama lolos cek lalu tersimpan bernama identik. */
    private function denganKunciNamaStaf(callable $kerja): mixed
    {
        try {
            return Cache::lock('nama-staf-kunci', 15)->block(5, $kerja);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'name' => 'Penyimpanan nama sedang diproses. Coba lagi sesaat lagi.',
            ]);
        }
    }

    private function errorNamaStafDuplikat(string $nama, ?User $pemilik): ?string
    {
        $normal = fn (string $s) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
        $target = $normal($nama);

        $stafLain = User::where('role', 'admin')
            ->when($pemilik !== null, fn ($q) => $q->whereKeyNot($pemilik->id))
            ->get(['id', 'name', 'is_super_admin']);

        foreach ($stafLain as $staf) {
            if ($normal((string) $staf->name) === $target) {
                return $staf->is_super_admin
                    ? 'Nama itu sama dengan nama Admin Utama — pakai nama lain.'
                    : 'Nama itu sudah dipakai staf lain — pakai nama lain.';
            }
        }

        return null;
    }

    /** Gerbang Kelola Admin lapis controller. Staf bukan Admin Utama mendapat 403 (akses
     * URL langsung di luar peran), sama seperti middleware 'super-admin'/'peran'. */
    private function tolakBukanAdminUtama()
    {
        if (auth('admin')->user()?->isSuperAdmin()) {
            return null;
        }

        abort(403, 'Halaman Kelola Admin khusus Admin Utama.');
    }

    /** Ubah peran staf yang sudah ada: khusus Admin Utama, wajib konfirmasi kata sandi +
     * lockout per akun (standar yang sama seperti buat/hapus admin). Tercatat di audit
     * ubah_peran_admin. */
    public function updateAdminPeran(Request $request, User $user)
    {
        if ($tolak = $this->tolakBukanAdminUtama()) {
            return $tolak;
        }

        if (! $user->isAdmin()) {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Akun itu bukan akun admin.');
        }

        if ($user->isSuperAdmin()) {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Peran Admin Utama tidak bisa diubah — Admin Utama selalu akses penuh.');
        }

        $tokenKonfirmasi = $this->reservasiSlotKonfirmasi('ubah_peran_admin');

        try {
            $validated = $request->validate([
                'peran' => ['required', 'string', Rule::in(array_keys(User::LABEL_PERAN))],
                'current_password' => ['required', 'string', 'current_password:admin'],
            ], [
                'peran.required' => 'Peran wajib dipilih.',
                'peran.in' => 'Peran yang dipilih tidak dikenal.',
                'current_password.required' => 'Kata sandi Anda wajib diisi untuk mengubah peran.',
                'current_password.current_password' => 'Kata sandi Anda salah — peran tidak diubah.',
            ]);
        } catch (ValidationException $e) {
            if (isset($e->errors()['current_password'])) {
                $this->catatGagalKonfirmasi('ubah_peran_admin', $tokenKonfirmasi);
            } else {
                $this->lepaskanSlotKonfirmasi('ubah_peran_admin', $tokenKonfirmasi);
            }

            throw $e;
        } catch (\Throwable $e) {
            // Hunt 27 A-r02/B-r2: error non-validasi tidak
            // meninggalkan reservasi yatim 120 detik.
            $this->lepaskanSlotKonfirmasi('ubah_peran_admin', $tokenKonfirmasi);

            throw $e;
        }

        $this->bersihkanLockoutKonfirmasi('ubah_peran_admin', $tokenKonfirmasi);

        $peranBaru = $validated['peran'];
        $nama = $user->name;
        $email = $user->email;

        // Baris dibaca ulang di dalam transaksi + guard diulang atas baris segar (pola
        // destroyAdmin): perubahan peran/status di tengah jalan tidak mengubah akun yang
        // salah.
        $hasil = ImmediateTransaction::run(function () use ($user, $peranBaru, $nama, $email) {
            // Hunt 24 A-r01: lockForUpdate baris user (pola destroyAdmin).
            $segar = User::whereKey($user->id)->lockForUpdate()->first();

            if ($segar === null) {
                return 'tidak_ada';
            }

            if (! $segar->isAdmin() || $segar->isSuperAdmin()) {
                return 'ditolak';
            }

            $peranLama = $segar->peranEfektif();

            if ($peranLama === $peranBaru) {
                return 'sudah';
            }

            $segar->peran = $peranBaru;
            $segar->save();

            AdminAuditLog::catat(
                auth('admin')->id(),
                'ubah_peran_admin',
                $nama.' ('.$email.'): '.User::LABEL_PERAN[$peranLama].' → '.User::LABEL_PERAN[$peranBaru]
            );

            return 'ok';
        });

        if ($hasil === 'tidak_ada') {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Akun admin "'.$nama.'" sudah dihapus sebelumnya.');
        }

        if ($hasil === 'ditolak') {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Peran akun "'.$nama.'" tidak bisa diubah.');
        }

        if ($hasil === 'sudah') {
            return redirect()->route('admin.admins.index')
                ->with('success', 'Peran "'.$nama.'" tidak berubah — tetap '.User::LABEL_PERAN[$peranBaru].'.');
        }

        return redirect()->route('admin.admins.index')
            ->with('success', 'Peran "'.$nama.'" ('.$email.') diubah menjadi '.User::LABEL_PERAN[$peranBaru].' dan berlaku seketika.');
    }

    /** Koreksi email staf: khusus Admin Utama, wajib konfirmasi kata sandi + lockout per
     * akun (standar yang sama seperti ubah peran). Tercatat di audit koreksi_email_admin. */
    public function updateAdminEmail(Request $request, User $user)
    {
        if ($tolak = $this->tolakBukanAdminUtama()) {
            return $tolak;
        }

        if (! $user->isAdmin()) {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Akun itu bukan akun admin.');
        }

        if ($user->isSuperAdmin() || $user->id === auth('admin')->id()) {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Email Admin Utama diganti lewat Pengaturan, bukan di halaman ini.');
        }

        // Normalisasi sebelum validasi unik (pola storeAdmin).
        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email', ''))),
        ]);

        $tokenKonfirmasi = $this->reservasiSlotKonfirmasi('koreksi_email_admin');

        try {
            $validated = $request->validate([
                'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
                'current_password' => ['required', 'string', 'current_password:admin'],
            ], [
                'email.required' => 'Email baru wajib diisi.',
                'email.email' => 'Alamat email tidak valid. Periksa kembali penulisannya.',
                'email.unique' => 'Email itu sudah terdaftar. Pakai email lain.',
                'current_password.required' => 'Kata sandi Anda wajib diisi untuk mengoreksi email staf.',
                'current_password.current_password' => 'Kata sandi Anda salah — email staf tidak dikoreksi.',
            ]);
        } catch (ValidationException $e) {
            if (isset($e->errors()['current_password'])) {
                $this->catatGagalKonfirmasi('koreksi_email_admin', $tokenKonfirmasi);
            } else {
                $this->lepaskanSlotKonfirmasi('koreksi_email_admin', $tokenKonfirmasi);
            }

            throw $e;
        } catch (\Throwable $e) {
            // Hunt 27 A-r02/B-r2: error non-validasi tidak
            // meninggalkan reservasi yatim 120 detik.
            $this->lepaskanSlotKonfirmasi('koreksi_email_admin', $tokenKonfirmasi);

            throw $e;
        }

        $this->bersihkanLockoutKonfirmasi('koreksi_email_admin', $tokenKonfirmasi);

        $emailBaru = $validated['email'];
        $nama = $user->name;

        // Baris dibaca ulang di dalam transaksi + guard diulang atas baris segar (pola
        // updateAdminPeran).
        try {
            $hasil = ImmediateTransaction::run(function () use ($user, $emailBaru, $nama) {
                // Hunt 24 A-r01: lockForUpdate baris user (pola destroyAdmin).
                $segar = User::whereKey($user->id)->lockForUpdate()->first();

                if ($segar === null) {
                    return ['tidak_ada', null];
                }

                if (! $segar->isAdmin() || $segar->isSuperAdmin()
                    || $segar->id === auth('admin')->id()) {
                    return ['ditolak', null];
                }

                $emailLama = $segar->email;

                if ($emailLama === $emailBaru) {
                    return ['sudah', $emailLama];
                }

                $segar->email = $emailBaru;
                $segar->email_verified_at = now();
                $segar->save();

                // Kode lama untuk email lama tidak boleh ditebus lagi (kode masuk /
                // verifikasi / reset).
                LoginVerificationCode::where('email', $emailLama)->delete();
                EmailVerificationCode::where('email', $emailLama)->delete();
                PasswordResetOtp::where('email', $emailLama)->delete();

                AdminAuditLog::catat(
                    auth('admin')->id(),
                    'koreksi_email_admin',
                    $nama.': '.$emailLama.' → '.$emailBaru
                );

                return ['ok', $emailLama];
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'email' => 'Email itu sudah terdaftar. Pakai email lain.',
            ]);
        }

        [$status, $emailLama] = $hasil;

        if ($status === 'ok') {
            // Tendang sesi aktif staf itu (pola destroyAdmin): identitas masuknya
            // berubah, ia masuk ulang dengan email yang benar dan kata sandinya (tanpa
            // kode).
            DB::table('sessions')->where('user_id', $user->id)->delete();

            // Hunt 26 A-r05/B-r6: pindai per potongan + saring masa
            // hidup sesi (helper bersama), bukan memuat semua sesi
            // tamu sekaligus.
            self::cabutSesiAdminMilikUser($user->id);

            return redirect()->route('admin.admins.index')
                ->with('success', 'Email "'.$nama.'" dikoreksi dari '.$emailLama.' menjadi '.$emailBaru.'. Sesi aktifnya ditendang — ia masuk lagi dengan email baru dan kata sandinya.');
        }

        if ($status === 'sudah') {
            return redirect()->route('admin.admins.index')
                ->with('success', 'Email "'.$nama.'" tidak berubah — tetap '.$emailBaru.'.');
        }

        if ($status === 'tidak_ada') {
            return redirect()->route('admin.admins.index')
                ->with('error', 'Akun admin "'.$nama.'" sudah dihapus sebelumnya.');
        }

        return redirect()->route('admin.admins.index')
            ->with('error', 'Email akun "'.$nama.'" tidak bisa dikoreksi di halaman ini.');
    }

    /** Validasi form pengumuman (buat + ubah). */
    private function validatePengumuman(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
            'is_active' => ['boolean'],
            // Kedaluwarsa opsional; tanggal lampau diterima tetapi pengumuman langsung
            // berstatus Kedaluwarsa dan tidak tampil (pesan jujur di flash).
            'expires_at' => ['nullable', 'date'],
        ], [
            'title.required' => 'Judul pengumuman wajib diisi.',
            'title.max' => 'Judul pengumuman maksimal 255 karakter.',
            'body.required' => 'Isi pengumuman wajib diisi.',
            'body.max' => 'Isi pengumuman maksimal 5000 karakter.',
            'expires_at.date' => 'Tanggal kedaluwarsa pengumuman tidak valid.',
        ]);
    }
}
