<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\NomorDarurat;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\Setting;
use App\Models\Story;
use Illuminate\Support\Collection;

class HomeController extends Controller
{
    public function index()
    {
        // Selama latch demo-keluar belum menyala dan data demo ada, statistik/
        // peta/terbaru hanya menghitung data demo berlabel jelas (Hunt 22
        // M2/M4); sesudah latch menyala demo keluar bersamaan dan tidak
        // pernah kembali.
        $demoKeluar = self::demoSudahKeluar();
        $statistikDemo = self::modeDemo($demoKeluar);

        return view('home', [
            // Angka beranda adalah hitungan asli dari database (statistikNyata()), bukan
            // lagi angka demo dari config/demo.php. Bertambah saat laporan masuk.
            'stats' => $this->statistikNyata(modeDemo: $statistikDemo),
            'statsIsDemo' => $statistikDemo,
            // Peta beranda dibatasi 500 marker terbaru (MapController::markers) — view
            // menampilkan penanda "Menampilkan 500 laporan terbaru" bila batas tersentuh.
            'petaTerbatas' => $this->petaMenyentuhBatas($demoKeluar),
            // Chip kategori peta dari data kategori (urutan sama dengan form/daftar),
            // bukan hardcoded di Blade — kategori baru/ganti nama langsung punya chip.
            'categories' => Category::orderBy('sort_order')->orderBy('name')->get(),
            'latestReports' => $this->laporanTerbaru($statistikDemo),
            'statusLabels' => Report::publicStatusLabels(),
            // Cerita Sukses: dipindah dari Blade ke sini — home.blade.php memakai
            // variabel $ceritaSukses. Cerita Warga di beranda 2 kartu kiri-kanan seimbang
            // (menggantikan aturan lama 1 kartu) — dua cerita terbit terbaru.
            'ceritaSukses' => Story::published()->orderByDesc('published_at')->orderByDesc('id')->take(2)->get(),
            // Pengumuman: maks. 5 pengumuman aktif terbaru; seksi di home.blade.php hanya
            // dirender bila koleksi ini tidak kosong.
            'pengumumanAktif' => Pengumuman::active()->orderByDesc('created_at')->orderByDesc('id')->take(5)->get(),
        ]);
    }

    /** Apakah data demo sudah keluar dari permukaan publik (statistik + peta +
     * Laporan Terverifikasi Terbaru + /permasalahan)? Satu definisi: dipakai
     * index() di sini, MapController::markers(), dan ReportController.
     *
     * Hunt 22 M2: keluar bersifat LATCH sekali jalan (flag settings
     * demo_sudah_keluar). Pemicunya: pernah ada laporan asli (is_demo=false,
     * bukan laporan akun demo juri) berstatus diteruskan/selesai — termasuk
     * yang kini tersembunyi admin (r11: tersembunyi tetap tampil publik).
     * Menyembunyikan/mengembalikan/menghapus laporan pemicu sesudah latch
     * menyala tidak menghidupkan demo lagi. Instalasi lama yang demo-nya
     * sudah keluar sebelum latch ada: pemeriksaan pertama yang menemukan
     * pemicu langsung menulis latch (backfill malas). */
    public static function demoSudahKeluar(): bool
    {
        // ZIP #130 (permintaan user 10 Des 17:57): data demo kembali
        // tampil berlabel DATA DEMO — latch lama tidak dipakai lagi.
        return false;
    }

    /** Mode demo: latch belum menyala DAN data demo benar-benar ada. Selama
     * mode demo permukaan publik demo hanya berisi demo (M4); bila data demo
     * sudah dibersihkan (demo:clear) sebelum ada pemicu, permukaan kembali
     * menampilkan laporan asli apa adanya. */
    public static function modeDemo(?bool $demoKeluar = null): bool
    {
        // ZIP #130 (permintaan user 10 Des 17:57): data demo tetap
        // tampil berlabel DATA DEMO, latch tidak lagi menyembunyikannya.
        return Report::demoEfektif()
            ->where('status', '!=', Report::STATUS_TOLAK)
            ->exists();
    }

    /** Statistik beranda dari database. Tren persen = laporan masuk 7 hari terakhir dibanding 7 hari sebelumnya, dari data yang sama. Selama mode
     * demo HANYA laporan demo yang dihitung (M4 — angka berlabel DATA DEMO
     * tidak mencampur laporan asli); di luar mode demo hanya laporan asli.
     * Laporan tersembunyi admin (is_hidden) IKUT dihitung (r11): kartu/pin/
     * daftar tetap menampilkannya, jadi definisi statistik disamakan.
     * Laporan ditolak tetap dikecualikan di semua angka. */
    private function statistikNyata(bool $modeDemo = false): array
    {
        // Hunt 24: statistik memakai definisi demo efektif yang sama.
        $saringDemo = fn ($query) => $modeDemo ? $query->demoEfektif() : $query->bukanDemoEfektif();

        // Persen naik/turun mingguan, dihitung dari tanggal laporan masuk.
        $tren = function (callable $dasar, bool $wilayah = false) use ($saringDemo) {
            $hitung = function ($dari, $sampai) use ($dasar, $saringDemo, $wilayah) {
                $q = $dasar($saringDemo(Report::query()))
                    ->where('created_at', '>=', $dari)
                    ->where('created_at', '<', $sampai);

                return $wilayah ? $q->distinct()->count('district_id') : $q->count();
            };
            $ini = $hitung(now()->subDays(7), now()->addSecond());
            $lalu = $hitung(now()->subDays(14), now()->subDays(7));
            if ($lalu === 0) {
                return $ini > 0 ? '+100%' : '0%';
            }
            $persen = (int) round(($ini - $lalu) / $lalu * 100);

            return ($persen > 0 ? '+' : '').$persen.'%';
        };

        return [
            'total' => [
                // Demo dikecualikan dari semua counter. Label "Total Laporan" kini cocok
                // dengan laporan yang benar-benar diterima/diproses, dan gerak angka
                // tidak membocorkan peristiwa penolakan.
                'nilai' => $saringDemo(Report::query())
                    ->where('status', '!=', Report::STATUS_TOLAK)
                    ->count(),
                'tren' => $tren(fn ($q) => $q->where('status', '!=', Report::STATUS_TOLAK)),
            ],
            'teridentifikasi' => [
                'nilai' => $saringDemo(Report::query())
                    ->where('status', '!=', Report::STATUS_SELESAI)
                    ->where('status', '!=', Report::STATUS_TOLAK)
                    ->count(),
                'tren' => $tren(fn ($q) => $q->where('status', '!=', Report::STATUS_SELESAI)->where('status', '!=', Report::STATUS_TOLAK)),
            ],
            'wilayah' => [
                // Kecamatan yang satu-satunya laporannya ditolak bukan "Wilayah
                // Terdampak".
                'nilai' => $saringDemo(Report::query())
                    ->where('status', '!=', Report::STATUS_TOLAK)
                    ->distinct()->count('district_id'),
                'tren' => $tren(fn ($q) => $q->where('status', '!=', Report::STATUS_TOLAK), true),
            ],
            'ditindaklanjuti' => [
                'nilai' => $saringDemo(Report::query())->whereIn('status', [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI])->count(),
                'tren' => $tren(fn ($q) => $q->whereIn('status', [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI])),
            ],
        ];
    }

    /** Apakah peta beranda menyentuh batas 500 marker terbaru? Jalan pintas murah: bila
     * laporan non-ditolak <= 500, batas pasti tidak tersentuh (tanpa memuat baris apa
     * pun). Hunt 23 B-r7: penanda dihitung dari marker BERJANGKAR ke-501 —
     * baris tanpa jangkar di antara 500 terbaru tidak lagi mematikan
     * penanda padahal marker berjangkar yang lebih tua terpotong. */
    private function petaMenyentuhBatas(bool $demoKeluar = false): bool
    {
        // Definisi marker sama dengan API (MapController::markers): sesudah
        // demo keluar hanya asli; selama mode demo hanya demo (M4).
        $modeDemo = self::modeDemo($demoKeluar);
        $dasar = fn () => Report::query()
            ->where('status', '!=', Report::STATUS_TOLAK)
            ->when($demoKeluar, fn ($q) => $q->bukanDemoEfektif())
            ->when($modeDemo, fn ($q) => $q->demoEfektif());

        if ($dasar()->count() <= MapController::BATAS_PENANDA_PETA) {
            return false;
        }

        $berjangkar = 0;
        $offset = 0;
        // Hunt 24 B-r2: batas atas pemindaian 10 potongan (5.000 baris)
        // per muat beranda, sama seperti API peta.
        $potongan = 0;

        while ($potongan < 10) {
            $potongan++;
            $terbaru = $dasar()
                ->with(['district', 'village'])
                ->latest()
                ->orderBy('id', 'desc')
                ->offset($offset)
                ->limit(MapController::BATAS_PENANDA_PETA)
                ->get();

            if ($terbaru->isEmpty()) {
                return false;
            }

            $offset += $terbaru->count();

            foreach ($terbaru as $report) {
                if (MapController::anchorCoordinates($report) !== null) {
                    $berjangkar++;
                    if ($berjangkar > MapController::BATAS_PENANDA_PETA) {
                        return true;
                    }
                }
            }

            if ($terbaru->count() < MapController::BATAS_PENANDA_PETA) {
                return false;
            }
        }

        // Batas potongan tercapai sebelum marker ke-501: terbatas hanya
        // bila memang masih ada baris yang belum dipindai.
        return $dasar()->count() > $offset;
    }

    /** Laporan Terverifikasi Terbaru: maks. 3 laporan yang fotonya benar-benar tampil;
     * jangan diisi placeholder bila yang berfoto kurang dari 3. Hunt 23
     * B-r1: definisi demo SAMA dengan statistik/peta (modeDemo) — selama
     * mode demo hanya demo; di luar mode demo (latch menyala ATAU data
     * demo sudah dibersihkan sebelum latch) hanya non-demo, termasuk
     * laporan lama akun demo yang belum bertanda is_demo. */
    private function laporanTerbaru(bool $modeDemo = false): Collection
    {
        $hasil = collect();
        $offset = 0;
        // Hunt 25 A-r03/B-r5: batas pindai 10 potongan (500 kandidat)
        // seperti marker — file foto yang hilang massal tidak membuat
        // beranda memindai seluruh himpunan tiap muat.
        $potongan = 0;

        while ($hasil->count() < 3 && $potongan < 10) {
            $potongan++;
            $kandidat = Report::query()
                ->with(['category.institution', 'district', 'village', 'institution', 'aiCategory.institution', 'user:id,is_demo'])
                ->withCount('supports')
                ->whereIn('status', [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI])
                ->when($modeDemo, fn ($q) => $q->demoEfektif(), fn ($q) => $q->bukanDemoEfektif())
                // Saring foto di query sejauh bisa: keberadaan file tetap dicek
                // keadaanFoto() di PHP di bawah.
                ->whereNotNull('photo_path')
                ->where('photo_path', '!=', '')
                ->where('photo_path', '!=', 'placeholder.jpg')
                ->latest()
                // Tiebreaker id — dua laporan sedetik yang sama tidak boleh tampil
                // terbalik antar-refresh.
                ->orderByDesc('id')
                ->offset($offset)
                ->take(50)
                ->get();

            if ($kandidat->isEmpty()) {
                break;
            }

            $offset += $kandidat->count();

            foreach ($kandidat as $report) {
                // Hunt 32 C-r03: "terbaru berfoto" hanya yang
                // berkasnya TERBUKTI ada — gangguan storage
                // ('tidak_diketahui') tidak mengklaim berfoto.
                if ($report->keadaanFoto() === 'ada') {
                    $hasil->push($report);
                    if ($hasil->count() >= 3) {
                        break;
                    }
                }
            }
        }

        return $hasil->values();
    }

    // Halaman /solusi dihapus — method solutions() yang hanya melayani halaman itu ikut
    // dihapus.

    /** Halaman Tentang Kami. */
    public function about()
    {
        return view('about.index');
    }

    /** Halaman Nomor Darurat: panel nomor yang sebelumnya tinggal di beranda
     * (#darurat-nomor, CSS:target) kini halaman sendiri. */
    public function darurat()
    {
        // Nomor tambahan dari dashboard tampil sesudah nomor bawaan.
        return view('darurat.index', [
            'nomorTambahan' => \Illuminate\Support\Facades\Schema::hasTable('nomor_darurat') ? NomorDarurat::orderBy('id')->get() : collect(),
        ]);
    }

    /** Halaman Bantuan: seksi #bantuan + #faqTanya yang sebelumnya tinggal di /tentang
     * kini halaman sendiri. */
    public function bantuan()
    {
        return view('bantuan.index');
    }

    /** ZIP #138: Bantuan khusus buat akun — panduan singkat hanya untuk Daftar. */
    public function bantuanBuatAkun()
    {
        return view('bantuan.buat-akun');
    }
}
