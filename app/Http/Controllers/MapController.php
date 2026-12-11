<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\District;
use App\Models\Report;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MapController extends Controller
{
    /** Hunt 30 C-r07: batas penanda peta satu definisi — penegakan di sini,
     * beranda, dan peta admin, serta teks Blade/JS (lewat JSON batasPenanda)
     * semuanya menurunkan angka dari konstanta ini. */
    public const BATAS_PENANDA_PETA = 500;

    // markers() dipakai peta beranda lewat /api/peta/markers.

    /** Marker publik peta: hanya data publik (tanpa nama/WA/alamat detail pelapor), filter
     * tidak valid diabaikan. Pin dikunci ke jangkar desa/kecamatan, bukan lat/lng mentah
     * laporan; tanpa jangkar tidak diberi pin. */
    public function markers(Request $request): JsonResponse
    {
        // Pin dihitung dari jangkar kecamatan/desa, lat/lng tersimpan tidak pernah
        // dipakai. Laporan tanpa jangkar dibuang di bawah.
        $demoKeluar = HomeController::demoSudahKeluar();
        $modeDemo = HomeController::modeDemo($demoKeluar);

        $query = Report::query()
            ->with(['category', 'district', 'village', 'user:id,is_demo'])
            // Laporan yang ditolak tidak tampil di peta publik: sama seperti daftar
            // publik (ReportController). Marker admin (AdminController::markersAdmin)
            // sengaja tidak difilter — admin perlu melihat laporan ditolak.
            ->where('status', '!=', Report::STATUS_TOLAK)
            // Perlakuan demo satu definisi dengan statistik + Laporan
            // Terverifikasi Terbaru beranda (Hunt 22 M2/M4): sesudah latch
            // demo-keluar menyala pin demo keluar dari peta publik (tetap
            // tampil di peta admin berlabel data demo); selama mode demo
            // pin hanya demo — laporan asli yang belum diteruskan tidak
            // dicampur ke permukaan demo.
            ->when($demoKeluar, fn ($q) => $q->bukanDemoEfektif())
            ->when($modeDemo, fn ($q) => $q->demoEfektif());

        $this->terapkanFilterMarker($query, $request);

        // Hunt 23 B-r7: batasnya 500 MARKER berjangkar, bukan 500 baris.
        // Ambil per potongan sampai terkumpul 501 marker berjangkar atau
        // baris habis — baris tanpa jangkar di antara yang terbaru tidak
        // lagi menggeser marker berjangkar yang lebih tua keluar diam-diam
        // dan tidak mematikan penanda terpotong.
        $markers = collect();
        $offset = 0;
        // Hunt 24 B-r2: batas atas pemindaian 10 potongan (5.000 baris)
        // per request — baris tanpa jangkar dalam jumlah besar tidak lagi
        // memindai seluruh tabel. Perilaku normal (<=10 potongan) sama.
        $potongan = 0;

        while ($markers->count() <= self::BATAS_PENANDA_PETA && $potongan < 10) {
            $potongan++;
            $reports = (clone $query)->withCount('supports')
                // latest() tanpa tiebreaker — created_at berpresisi detik, jadi marker yang
                // dibuat dalam detik yang sama berurutan tak tentu antar-refresh.
                ->latest()
                ->orderBy('id', 'desc')
                ->offset($offset)
                ->limit(self::BATAS_PENANDA_PETA)->get();

            if ($reports->isEmpty()) {
                break;
            }

            $offset += $reports->count();

            // Marker tanpa jangkar (markerPublik() mengembalikan null) dibuang — pin
            // meleset lebih buruk daripada tanpa pin.
            $markers = $markers->concat(
                $reports->map(fn (Report $report) => $this->markerPublik($report))->filter()
            );

            if ($reports->count() < self::BATAS_PENANDA_PETA) {
                break;
            }
        }

        // Terbatas bila marker ke-501 terpotong, ATAU batas potongan
        // tercapai padahal masih ada baris yang belum dipindai (marker
        // berjangkar berikutnya bisa saja ada di sana).
        $petaTerbatas = $markers->count() > self::BATAS_PENANDA_PETA
            || ($potongan >= 10 && (clone $query)->count() > $offset);

        return response()->json([
            'markers' => $markers->take(self::BATAS_PENANDA_PETA)->values(),
            'petaTerbatas' => $petaTerbatas,
            'batasPenanda' => self::BATAS_PENANDA_PETA,
        ]);
    }

    /** Filter marker lewat query string — semuanya opsional dan diabaikan bila tidak
     * valid, supaya peta tidak pernah 500: district_id (kecamatan), category_id, urgency,
     * status. */
    private function terapkanFilterMarker(Builder $query, Request $request): void
    {
        // Filter kecamatan/kategori: hanya ID yang benar-benar ada di DB yang dipakai
        // (Report::filterId — helper bersama dengan ReportController publik dan
        // filterIdAdmin); ID yang tidak ada diabaikan, bukan error.
        $districtId = Report::filterId($request->query('district_id'), District::class);
        if ($districtId !== null) {
            $query->where('district_id', $districtId);
        }

        $categoryId = Report::filterId($request->query('category_id'), Category::class);
        if ($categoryId !== null) {
            $query->where('category_id', $categoryId);
        }

        // Filter urgensi: hanya nilai yang dikenal yang dipakai.
        $urgency = $request->query('urgency');
        if (is_string($urgency) && in_array($urgency, [Report::URGENSI_RENDAH, Report::URGENSI_SEDANG, Report::URGENSI_TINGGI], true)) {
            if ($urgency === Report::URGENSI_SEDANG) {
                $query->where(function ($q) {
                    $q->where('urgency', Report::URGENSI_SEDANG)->orWhereNull('urgency');
                });
            } else {
                $query->where('urgency', $urgency);
            }
        }

        // Filter status: hanya status yang dikenal yang dipakai. 'ditolak' diabaikan
        // (bukan daftar kosong): laporan ditolak memang tidak tampil di peta publik, jadi
        // filter itu diperlakukan sebagai tanpa filter status.
        $status = $request->query('status');
        if (is_string($status) && array_key_exists($status, Report::statusLabels()) && $status !== Report::STATUS_TOLAK) {
            $query->where('status', $status);
        }
    }

    /** Jangkar pin: titik tengah desa bila ada, kalau tidak titik tengah kecamatan. Tidak
     * pernah mengembalikan lat/lng mentah laporan.
     *
     * @return array{0: float, 1: float}|null [latitude, longitude] */
    public static function anchorCoordinates(Report $report): ?array
    {
        $districtName = $report->district?->name;

        if (! is_string($districtName) || $districtName === '') {
            return null;
        }

        // Titik tengah desa (bila datanya tersedia).
        $desa = config('village-coordinates');
        $villageName = $report->village?->name;

        if (is_array($desa) && is_string($villageName)
            && isset($desa[$districtName][$villageName]) && is_array($desa[$districtName][$villageName])) {
            $titikDesa = self::titikValid($desa[$districtName][$villageName]);

            if ($titikDesa !== null) {
                return $titikDesa;
            }
            // Entri desa rusak → jatuh ke jangkar kecamatan di bawah.
        }

        // Titik tengah kecamatan (config/district-coordinates.php — dibaca lewat config()
        // seperti file config lainnya; bila belum termuat, baca langsung dari file, pola
        // yang sama dengan ReportController::koordinatKecamatan()).
        $peta = config('district-coordinates');

        if (! is_array($peta) && is_file(config_path('district-coordinates.php'))) {
            $peta = require config_path('district-coordinates.php');
        }

        if (is_array($peta) && isset($peta[$districtName])) {
            return self::titikValid($peta[$districtName]);
        }

        return null;
    }

    /** Titik valid bila numerik dan dalam rentang wajar Lampung Timur (lihat header
     * config/district-coordinates.php).
     *
     * @return array{0: float, 1: float}|null [latitude, longitude] */
    private static function titikValid(mixed $titik): ?array
    {
        if (! is_array($titik)) {
            return null;
        }

        $lat = $titik['latitude'] ?? $titik[0] ?? null;
        $lng = $titik['longitude'] ?? $titik[1] ?? null;

        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }

        $lat = (float) $lat;
        $lng = (float) $lng;

        if ($lat < -5.6 || $lat > -4.4 || $lng < 105.25 || $lng > 106.3) {
            return null;
        }

        return [$lat, $lng];
    }

    /** Satu marker publik: hanya data publik. Tautan ke halaman detail diberikan lewat
     * 'detail_url' (URL lengkap berbasis public_id — bukan kode lacak); JS peta wajib
     * memakai 'detail_url', bukan 'kode'. */
    private function markerPublik(Report $report): ?array
    {
        // Posisi pin dikunci ke jangkar resmi (desa/kecamatan). lat/lng mentah laporan
        // tidak pernah dipakai — nilai itu bisa meleset (seeder lama, baris legacy, atau
        // input aneh).
        $jangkar = self::anchorCoordinates($report);

        if ($jangkar === null) {
            return null;
        }

        $kontenDisembunyikan = $report->kontenPublikDisembunyikan();

        return [
            'public_id' => $report->public_id,
            // Hunt 31 C-S1: public_id kosong tidak boleh membuat
            // route() melempar dan mematikan SELURUH respons marker
            // (500 untuk semua warga). detail_url null — JS peta
            // sudah merender kartu tanpa tautan bila kosong.
            // Hunt 32 B32-r12: satu definisi kosong — '0' terisi
            // (tautan sah), ' ' kosong (tautan pasti 404).
            'detail_url' => $report->publicIdTerisi()
                ? route('reports.show', ['public_id' => $report->public_id])
                : null,
            // (a): judul laporan yang belum disetujui admin ikut disembunyikan dari
            // publik — diganti teks pengganti yang sama dengan deskripsi/foto. Judul
            // wajib 10–150 karakter, cukup untuk tuduhan lengkap.
            'judul' => $kontenDisembunyikan
                ? Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI
                : $report->title,
            'kategori' => $report->category?->name ?? '—',
            'kecamatan' => $report->district?->name ?? '—',
            'desa' => $report->village?->name ?? '—',
            'deskripsi' => $kontenDisembunyikan
                ? Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI
                : mb_substr($report->description ?? '', 0, 200),
            // Bukan cek photo_path mentah. photo_path bisa berisi sentinel
            // 'placeholder.jpg' (bukan foto sungguhan) atau path file yang sudah tidak
            // ada di disk. Keduanya harus menghasilkan foto null, bukan URL 404.
            // Hunt 32 C-r03: hanya keadaan 'ada' yang terbukti —
            // 'tidak_diketahui' (gangguan storage) foto null, bukan
            // URL gambar rusak di kartu peta.
            'foto' => ($kontenDisembunyikan || $report->keadaanFoto() !== 'ada')
                ? null
                : $report->fotoUrl(),
            'status' => Report::publicStatusLabels()[$report->status] ?? $report->status,
            'urgency' => $report->urgencyLabel(),
            'dukungan' => $report->supports_count ?? $report->supports()->count(),
            'lat' => $jangkar[0],
            'lng' => $jangkar[1],
            // Warna mengikuti aturan di Report::mapMarkerColor().
            'warna' => $report->mapMarkerColor(),
            'is_demo' => $report->isDemoEfektif(),
        ];
    }
}
