<?php

namespace App\Services\AiAgent;

use App\Models\Category;
use App\Models\Report;
use App\Models\ReportDuplicateMark;
use App\Models\ReportStatusHistory;
use App\Support\ImmediateTransaction;
use Illuminate\Support\Facades\Log;

/** Orkestrasi Agen AI: 4 tool deterministik selalu jalan, Gemini memperbaiki bila
 * kunci ada. Hitungan di luar transaksi, tulis satu transaksi singkat cek
 * versi/isi. Hanya kolom ai_* ditulis; analyze() tidak pernah melempar exception. */
class AiAgentService
{
    /** Hunt 29 A-r10/B-r05: kode hasil analyzeDenganHasil() — pemanggil
     * berkuota harus bisa membedakan "status sudah berubah/lewat tahap,
     * analisis tidak menghasilkan apa-apa" (slot kuota kembali, tanpa
     * audit analisis) dari kegagalan analisis sungguhan. */
    public const HASIL_OK = 'ok';

    public const HASIL_STATUS_BERUBAH = 'status_berubah';

    /** Hunt 30 A-r03: status berubah BARU ketahuan di transaksi tulis,
     * yaitu SESUDAH hitungan deterministik + panggilan Gemini (bila
     * kunci ada) berjalan dan biayanya terbakar. Berbeda dari
     * HASIL_STATUS_BERUBAH (cek awal, analisis tidak pernah jalan):
     * pemanggil berkuota TIDAK mengembalikan slot dan audit analisis
     * dicatat sebagai dibuang — siklus status di tengah analisis
     * tidak lagi mengembalikan kuota tanpa jejak. */
    public const HASIL_DIBUANG_STATUS_BERUBAH = 'dibuang_status_berubah';

    public const HASIL_GAGAL = 'gagal';

    public function __construct(
        private ReportClassifier $classifier,
        private CompletenessChecker $completeness,
        private UrgencyAssessor $urgency,
        private RecommendationComposer $composer,
        private GeminiClient $gemini,
        // ZIP #122: opsional supaya konstruksi manual lama (tes)
        // tetap jalan; container mengisinya otomatis.
        private ?DuplicateDetector $duplicates = null,
    ) {
        $this->duplicates ??= new DuplicateDetector;
    }

    /** Analisis satu laporan sampai selesai (sinkron). Return false bila gagal atau
     * laporan sudah melewati tahap analisis; tidak pernah melempar exception. */
    public function analyze(Report $report): bool
    {
        return $this->analyzeDenganHasil($report) === self::HASIL_OK;
    }

    /** Sama seperti analyze(), tetapi mengembalikan kode hasil:
     * HASIL_OK / HASIL_STATUS_BERUBAH (laporan tidak ditemukan atau
     * statusnya sudah lewat tahap analisis saat CEK AWAL, sebelum
     * hitungan apa pun) / HASIL_DIBUANG_STATUS_BERUBAH (status berubah
     * di jeda hitungan, baru ketahuan di transaksi tulis sesudah
     * Gemini terpanggil — hasil dibuang, slot kuota tetap terbakar) /
     * HASIL_GAGAL (analisis jalan tetapi gagal atau hasilnya dibuang
     * karena isi/versi berubah). Tidak pernah melempar. */
    public function analyzeDenganHasil(Report $report): string
    {
        // Baca-ulang status segar SEBELUM menghitung: model yang dilewatkan (mis.
        // dari job antrean) bisa basi, dan tidak ada gunanya memanggil Gemini untuk
        // laporan yang sudah melewati tahap analisis.
        $segar = $report->getKey() === null
            ? null
            : Report::whereKey($report->getKey())->first();

        if ($segar === null || ! in_array($segar->status, [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN], true)) {
            return self::HASIL_STATUS_BERUBAH;
        }

        // Optimistic concurrency: cap ai_analyzed_at + updated_at + ai_version saat
        // pre-check; transaksi tulis menolak bila berubah (analisis/edit lain
        // menang duluan).
        $analyzedAtAwal = $segar->ai_analyzed_at?->toDateTimeString();
        $diperbaruiAwal = $segar->updated_at?->toDateTimeString();
        $versiAwal = (int) ($segar->ai_version ?? 0);
        // Cap HASH ISI laporan. updated_at berpresisi detik buta terhadap edit
        // admin / hide dalam detik yang sama dengan pre-check — hash isi tidak.
        $hashIsiAwal = $this->hashIsi($segar);

        try {
            // Tahap 1 — hitung SEMUANYA di luar transaksi: keempat tools
            // deterministik + lapisan Gemini (HTTP s.d. 8 detik).
            $klasifikasi = $this->classifier->suggest($segar);
            $kelengkapan = $this->completeness->check($segar);
            $urgensi = $this->urgency->assess($segar);
            $rekomendasi = $this->composer->compose($segar, $klasifikasi, $kelengkapan, $urgensi);

            // ZIP #122: deteksi laporan ganda (deterministik, Mode
            // Aturan tetap jalan). Gagal deteksi TIDAK menggagalkan
            // analisis — langkah jejaknya dinyatakan jujur.
            try {
                $duplikat = $this->duplicates->cari($segar);
            } catch (\Throwable $e) {
                Log::warning('Deteksi laporan ganda gagal.', [
                    'report_id' => $segar->getKey(),
                    'jenis' => class_basename($e),
                ]);
                $duplikat = null;
            }

            $hasilAturan = [
                'klasifikasi' => $klasifikasi,
                'kelengkapan' => $kelengkapan,
                'urgensi' => $urgensi,
                'rekomendasi' => $rekomendasi,
            ];

            // Lapisan Gemini (opsional). refine() mengembalikan null
            // bila tanpa kunci / gagal — pemanggil memakai hasil
            // aturan apa adanya (Mode Aturan, gagal tertutup).
            $mode = 'aturan';
            $aiCategoryId = $klasifikasi['category_id'];
            $aiUrgency = $urgensi['urgency'];
            $aiRecommendation = $rekomendasi;

            $perbaikan = $this->gemini->refine($segar, $hasilAturan);

            if ($perbaikan !== null) {
                $mode = 'gemini';

                // category_slug Gemini sudah divalidasi terhadap
                // tabel categories oleh GeminiClient; bila barisnya
                // tetap tidak ditemukan, pertahankan saran aturan.
                if ($perbaikan['category_slug'] !== null) {
                    $kategoriGemini = Category::where('slug', $perbaikan['category_slug'])->first();

                    if ($kategoriGemini !== null) {
                        $aiCategoryId = $kategoriGemini->id;
                    }
                }

                if ($perbaikan['urgency'] !== null) {
                    $aiUrgency = $perbaikan['urgency'];
                }

                if ($perbaikan['recommendation'] !== null) {
                    $aiRecommendation = $perbaikan['recommendation'];
                } else {
                    // Gemini mengganti kategori/urgensi tanpa memberi rekomendasi —
                    // teks rekomendasi aturan menyebut kategori/urgensi LAMA dan
                    // bertentangan dengan saran tampil.
                    $aiRecommendation = $this->composer->compose(
                        $segar,
                        ['category_id' => $aiCategoryId],
                        $kelengkapan,
                        ['urgency' => $aiUrgency],
                    );
                }

                // Observabilitas, bukan pembatasan: bila Gemini menimpa hasil
                // aturan, hasil aturan yang ditimpa DICATAT sebagai pembanding —
                // admin/audit bisa melihat apa yang diubah Gemini.
                if ($aiCategoryId !== $klasifikasi['category_id']
                    || $aiUrgency !== $urgensi['urgency']
                ) {
                    Log::info('Analisis AI: Gemini menimpa hasil aturan (H13-r16, pembanding).', [
                        'report_id' => $segar->getKey(),
                        'aturan_category_id' => $klasifikasi['category_id'],
                        'gemini_category_id' => $aiCategoryId,
                        'aturan_urgency' => $urgensi['urgency'],
                        'gemini_urgency' => $aiUrgency,
                        'aturan_is_darurat' => (bool) $segar->is_darurat,
                    ]);
                }
            }

            // ZIP #121: jejak langkah agen dibangun dari hasil NYATA
            // tiap tool di atas (kata kunci cocok, field kurang,
            // alasan Gemini tervalidasi) — bukan karangan. Tanpa
            // kunci/prompt/data pelapor; hanya untuk panel admin.
            $jejak = $this->bangunJejak($klasifikasi, $kelengkapan, $urgensi, $mode, $perbaikan, $aiCategoryId, $aiUrgency, $duplikat);

            // Tahap 2 — SATU transaksi tulis singkat: baca-ulang status di dalam
            // transaksi dan tolak bila admin sudah memindahkan laporan ke status
            // final di jeda antara hitungan dan tulis.
            $ditulis = ImmediateTransaction::run(function () use ($segar, $kelengkapan, $mode, $aiCategoryId, $aiUrgency, $aiRecommendation, $jejak, $duplikat, $analyzedAtAwal, $diperbaruiAwal, $versiAwal, $hashIsiAwal) {
                // Hunt 24 A-S2/B-S2: lockForUpdate baris laporan (no-op di
                // SQLite, kunci baris sungguhan di MySQL) — snapshot status
                // yang dicek di bawah tidak bisa basi oleh transisi admin
                // yang commit di tengah transaksi tulis ini, jadi analisis
                // tidak menghidupkan lagi laporan yang baru ditolak/
                // diteruskan admin. Urutan kunci: baris laporan saja.
                $tulis = Report::whereKey($segar->getKey())->lockForUpdate()->first();

                if ($tulis === null || ! in_array($tulis->status, [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN], true)) {
                    // Hunt 30 A-r03: status lewat tahap di jeda
                    // hitungan BUKAN "analisis tidak pernah jalan" —
                    // hitungan + Gemini sudah berjalan, jadi hasil
                    // dibuang dengan slot tetap terbakar + audit,
                    // bukan refund seperti cek awal.
                    return self::HASIL_DIBUANG_STATUS_BERUBAH;
                }

                // Optimistic concurrency: tolak bila ai_analyzed_at ATAU updated_at
                // berubah sejak pre-check — analisis lain sudah menulis duluan.
                if ((int) ($tulis->ai_version ?? 0) !== $versiAwal
                    || $tulis->ai_analyzed_at?->toDateTimeString() !== $analyzedAtAwal
                    || $tulis->updated_at?->toDateTimeString() !== $diperbaruiAwal
                    // H20-D1: isi berubah (edit narasi/dinas/foto,
                    // hide/unhide) walau dalam detik yang sama.
                    || $this->hashIsi($tulis) !== $hashIsiAwal
                ) {
                    return 'berubah';
                }

                $statusSebelumTulis = $tulis->status;
                $tulis->status = Report::STATUS_ADMIN;
                $tulis->save();

                // Kolom ai_* ditulis lewat tulisKolomInternal (bukan
                // $fillable — lihat Report).
                $tulis->tulisKolomInternal([
                    'ai_category_id' => $aiCategoryId,
                    'ai_urgency' => $aiUrgency,
                    'ai_completeness' => $kelengkapan,
                    'ai_trace' => $jejak,
                    'ai_mode' => $mode,
                    'ai_analyzed_at' => now(),
                    'ai_recommendation' => $aiRecommendation,
                    // H14-M1: naikkan versi — inilah yang membuat
                    // analisis bersamaan berikutnya melihat versi
                    // sudah berubah dan menolak menulis.
                    'ai_version' => $versiAwal + 1,
                ]);

                // ZIP #122: tanda laporan mirip ditulis dalam
                // transaksi yang sama dengan hasil analisis.
                // Keputusan admin sebelumnya (diabaikan/digabungkan)
                // TIDAK ditimpa dan tidak ditandai ulang; tanda
                // lama yang masih menunggu tetapi tidak lagi mirip
                // (isi berubah) dibersihkan.
                if ($duplikat !== null) {
                    $idMirip = array_column($duplikat['hasil'], 'report_id');

                    ReportDuplicateMark::where('report_id', $tulis->id)
                        ->where('status', ReportDuplicateMark::STATUS_DITANDAI)
                        ->when($idMirip !== [], fn ($q) => $q->whereNotIn('duplicate_report_id', $idMirip))
                        ->delete();

                    foreach ($duplikat['hasil'] as $mirip) {
                        $tanda = ReportDuplicateMark::firstOrNew([
                            'report_id' => $tulis->id,
                            'duplicate_report_id' => $mirip['report_id'],
                        ]);

                        if ($tanda->exists && $tanda->status !== ReportDuplicateMark::STATUS_DITANDAI) {
                            continue;
                        }

                        $tanda->fill([
                            'status' => ReportDuplicateMark::STATUS_DITANDAI,
                            'skor' => $mirip['skor'],
                            'alasan' => $mirip['alasan'],
                        ])->save();
                    }
                }

                // Catatan riwayat SENGAJA netral (tanpa kata "AI"/"agen"/ mode):
                // riwayat status yang sama tampil di halaman lacak publik — warga
                // tidak boleh melihat cara kerja analisis.
                // Hunt 25 B-r10: riwayat hanya bila status benar-benar
                // berubah — analisis ulang dari menunggu_admin tidak
                // menumpuk baris identik di timeline warga.
                if ($statusSebelumTulis !== Report::STATUS_ADMIN) {
                    ReportStatusHistory::create([
                        'report_id' => $tulis->id,
                        'status' => Report::STATUS_ADMIN,
                        'note' => 'Diverifikasi awal, menunggu persetujuan admin',
                    ]);
                }

                return true;
            });

            // Tulis ditolak karena laporan BERUBAH di jeda hitungan
            // (edit/hide/status pindah/analisis lain menang) BUKAN kegagalan
            // verifikasi.
            if ($ditulis === 'berubah' || $ditulis === self::HASIL_DIBUANG_STATUS_BERUBAH) {
                Log::info('Analisis AI dibuang: laporan berubah saat analisis berjalan (H20-D1).', [
                    'report_id' => $segar->getKey(),
                ]);

                return $ditulis === self::HASIL_DIBUANG_STATUS_BERUBAH
                    ? self::HASIL_DIBUANG_STATUS_BERUBAH
                    : self::HASIL_GAGAL;
            }

            return $ditulis === true ? self::HASIL_OK : self::HASIL_GAGAL;
        } catch (\Throwable $e) {
            // Gagal di tengah jalan. Bila gagalnya saat hitungan (tahap 1), belum
            // ada tulis apa pun — status utuh. Bila gagalnya saat tulis (tahap 2),
            // transaksi sudah rollback.
            Log::warning('Analisis AI gagal.', [
                'report_id' => $report->getKey(),
                'jenis' => class_basename($e),
            ]);

            $this->pulihkanStatusBaru($report);

            return self::HASIL_GAGAL;
        }
    }

    /** Bangun jejak langkah agen (ZIP #121) dari hasil nyata keempat
     * tool + lapisan Gemini. Tiap langkah: tool, judul, hasil, alasan
     * bahasa manusia. Alasan klasifikasi/urgensi berasal dari tool-nya
     * sendiri (kata kunci yang cocok / tanda bahaya); kelengkapan dari
     * daftar field yang kurang; rekomendasi dari masukan penyusunnya;
     * Gemini dari field "alasan" responsnya yang sudah divalidasi
     * GeminiClient — bila Gemini tidak memberi alasan, itu dinyatakan
     * jujur, tidak dikarang. Jejak TIDAK memuat kunci, prompt mentah,
     * judul/deskripsi laporan, atau data pelapor. */
    private function bangunJejak(array $klasifikasi, array $kelengkapan, array $urgensi, string $mode, ?array $perbaikan, ?int $aiCategoryId, string $aiUrgency, ?array $duplikat = null): array
    {
        $labelUrgensi = ['rendah' => 'Rendah', 'sedang' => 'Sedang', 'tinggi' => 'Tinggi'];
        $namaKategoriAturan = $this->namaKategori($klasifikasi['category_id'] ?? null, $klasifikasi['category_slug'] ?? null);
        $keyakinan = $labelUrgensi[$klasifikasi['confidence'] ?? ''] ?? '—';

        $items = is_array($kelengkapan['items'] ?? null) ? $kelengkapan['items'] : [];
        $terpenuhi = count(array_filter($items, fn ($item) => ! empty($item['ok'])));
        $kurang = is_array($kelengkapan['kurang'] ?? null) ? $kelengkapan['kurang'] : [];

        $langkah = [
            [
                'tool' => 'klasifikasi',
                'judul' => 'Klasifikasi kategori',
                'hasil' => 'Kategori saran: '.$namaKategoriAturan.' (keyakinan '.mb_strtolower($keyakinan).')',
                'alasan' => (string) ($klasifikasi['alasan'] ?? 'Tidak ada alasan tercatat dari langkah klasifikasi.'),
            ],
            [
                'tool' => 'kelengkapan',
                'judul' => 'Pemeriksaan kelengkapan',
                'hasil' => ($kelengkapan['lengkap'] ?? false)
                    ? 'Lengkap ('.$terpenuhi.' dari '.count($items).' terpenuhi)'
                    : 'Belum lengkap ('.$terpenuhi.' dari '.count($items).' terpenuhi)',
                'alasan' => $kurang === []
                    ? 'Semua yang diperiksa terpenuhi: kecamatan, desa, detail alamat, foto bukti, dan deskripsi.'
                    : 'Yang masih kurang: '.implode(', ', $kurang).'.',
            ],
            [
                'tool' => 'urgensi',
                'judul' => 'Penilaian urgensi',
                'hasil' => 'Urgensi saran: '.($labelUrgensi[$urgensi['urgency'] ?? ''] ?? '—'),
                'alasan' => (string) ($urgensi['alasan'] ?? 'Tidak ada alasan tercatat dari langkah urgensi.'),
            ],
            $this->langkahDuplikat($duplikat),
            [
                'tool' => 'rekomendasi',
                'judul' => 'Penyusunan rekomendasi',
                'hasil' => 'Rekomendasi tersusun untuk admin',
                'alasan' => 'Disusun dari kategori saran '.$namaKategoriAturan
                    .', urgensi '.mb_strtolower($labelUrgensi[$urgensi['urgency'] ?? ''] ?? 'sedang')
                    .', dan kelengkapan '.($kurang === [] ? 'yang sudah terpenuhi' : 'yang masih kurang ('.implode(', ', $kurang).')')
                    .'. Keputusan akhir tetap di tangan admin.',
            ],
        ];

        if ($mode === 'gemini' && $perbaikan !== null) {
            $perubahan = [];

            if ($aiCategoryId !== ($klasifikasi['category_id'] ?? null)) {
                $perubahan[] = 'kategori saran diubah dari '.$namaKategoriAturan
                    .' menjadi '.$this->namaKategori($aiCategoryId, $perbaikan['category_slug'] ?? null);
            }

            if ($aiUrgency !== ($urgensi['urgency'] ?? null)) {
                $perubahan[] = 'urgensi saran diubah dari '.mb_strtolower($labelUrgensi[$urgensi['urgency'] ?? ''] ?? '—')
                    .' menjadi '.mb_strtolower($labelUrgensi[$aiUrgency] ?? '—');
            }

            if (($perbaikan['recommendation'] ?? null) !== null) {
                $perubahan[] = 'teks rekomendasi diganti';
            } elseif ($perubahan !== []) {
                $perubahan[] = 'teks rekomendasi disusun ulang mengikuti saran baru';
            }

            $langkah[] = [
                'tool' => 'gemini',
                'judul' => 'Perbaikan Gemini',
                'hasil' => $perubahan === []
                    ? 'Tidak ada perubahan dari hasil aturan'
                    : 'Perubahan: '.implode('; ', $perubahan),
                'alasan' => ($perbaikan['alasan'] ?? null) !== null
                    ? (string) $perbaikan['alasan']
                    : 'Gemini tidak memberi alasan tertulis untuk perbaikan ini; perubahan di atas adalah hasil yang lolos validasi sistem.',
            ];
        } else {
            $langkah[] = [
                'tool' => 'gemini',
                'judul' => 'Perbaikan Gemini',
                'hasil' => 'Tidak dipakai — hasil aturan dipakai apa adanya (Mode Aturan)',
                'alasan' => 'Analisis ini berjalan tanpa perbaikan Gemini, jadi kesimpulan di atas seluruhnya berasal dari empat langkah aturan.',
            ];
        }

        return [
            'versi' => 1,
            'mode' => $mode,
            'langkah' => $langkah,
        ];
    }

    /** Langkah jejak deteksi laporan ganda (ZIP #122) dari hasil
     * nyata DuplicateDetector; null = pemeriksaan gagal dijalankan
     * (dinyatakan jujur, analisis lain tetap tersimpan). */
    private function langkahDuplikat(?array $duplikat): array
    {
        if ($duplikat === null) {
            return [
                'tool' => 'duplikat',
                'judul' => 'Pemeriksaan laporan mirip',
                'hasil' => 'Pemeriksaan laporan mirip gagal dijalankan pada analisis ini',
                'alasan' => 'Langkah lain tetap tersimpan; jalankan ulang analisis untuk memeriksa laporan mirip.',
            ];
        }

        $jumlah = count($duplikat['hasil']);

        if ($jumlah > 0) {
            return [
                'tool' => 'duplikat',
                'judul' => 'Pemeriksaan laporan mirip',
                'hasil' => 'Ditemukan '.$jumlah.' laporan mirip (kemungkinan ganda)',
                'alasan' => 'Ditandai dari kecamatan/desa, kategori, dan kemiripan isi teks. '
                    .'Tautan dan alasan tiap laporan ada di bagian Laporan Mirip di bawah; '
                    .'keputusan abaikan atau gabungkan tetap di tangan admin.',
            ];
        }

        return [
            'tool' => 'duplikat',
            'judul' => 'Pemeriksaan laporan mirip',
            'hasil' => 'Tidak ditemukan laporan mirip',
            'alasan' => $duplikat['alasan_kosong']
                ?? 'Tidak ada laporan lain sekecamatan dengan desa/kategori sama dan isi teks yang cukup mirip.',
        ];
    }

    /** Nama tampil kategori dari id (utama) atau slug; jujur bila tidak ada. */
    private function namaKategori(?int $id, ?string $slug): string
    {
        $kategori = $id !== null
            ? Category::find($id)
            : ($slug !== null && $slug !== '' ? Category::where('slug', $slug)->first() : null);

        if ($kategori !== null) {
            return $kategori->name;
        }

        return $slug !== null && $slug !== ''
            ? mb_convert_case(str_replace('-', ' ', $slug), MB_CASE_TITLE, 'UTF-8')
            : 'tidak ada kategori saran';
    }

    /** Hash isi laporan yang relevan untuk analisis: semua field yang dibaca keempat
     * tools + status + is_hidden + institution_id (dinas manual). */
    private function hashIsi(Report $report): string
    {
        return hash('sha256', (string) json_encode([
            (string) $report->status,
            (bool) $report->is_hidden,
            (string) $report->title,
            (string) $report->description,
            (string) $report->kronologi,
            (string) $report->dampak,
            (string) $report->aspirasi,
            $report->category_id === null ? null : (int) $report->category_id,
            $report->district_id === null ? null : (int) $report->district_id,
            $report->village_id === null ? null : (int) $report->village_id,
            $report->institution_id === null ? null : (int) $report->institution_id,
            (string) $report->address_detail,
            $report->latitude === null ? null : (string) $report->latitude,
            $report->longitude === null ? null : (string) $report->longitude,
            (string) $report->photo_path,
            (bool) $report->is_darurat,
            (string) $report->urgency,
        ]));
    }

    /** Kembalikan status ke baru_masuk + riwayat jujur sesudah analisis gagal — TAPI
     * hanya bila status segar saat ini masih diperiksa_ai DAN tidak ada analisis
     * sukses sebelumnya. */
    private function pulihkanStatusBaru(Report $report): void
    {
        try {
            ImmediateTransaction::run(function () use ($report) {
                // Hunt 24 A-S2/B-S2: lockForUpdate yang sama seperti tahap
                // tulis — pemulihan kegagalan tidak meregresi laporan yang
                // baru dipindah admin di MySQL.
                $segar = Report::whereKey($report->getKey())->lockForUpdate()->first();

                if ($segar === null) {
                    return;
                }

                // Sudah menunggu_admin: biarkan status + ai_* lama utuh — TAPI bila
                // belum pernah ada analisis (ai_analyzed_at null), kegagalan ini
                // harus meninggalkan SATU jejak jujur, bukan senyap.
                if ($segar->status === Report::STATUS_ADMIN) {
                    if ($segar->ai_analyzed_at === null) {
                        $this->catatGagalVerifikasiSekali($segar);
                    }

                    return;
                }

                // Hanya regresi dari diperiksa_ai. Status lain
                // (baru_masuk, atau sudah dipindah admin ke status
                // final) tidak disentuh statusnya.
                if ($segar->status === Report::STATUS_AI) {
                    // Ai_* dari analisis sukses sebelumnya (ai_analyzed_at terisi)
                    // — JANGAN diregresi dan JANGAN dihapus.
                    if ($segar->ai_analyzed_at !== null) {
                        return;
                    }

                    $segar->status = Report::STATUS_BARU;
                    $segar->save();

                    // Hapus ai_* lama: saran dari analisis sebelumnya
                    // sudah basi bila laporan kembali ke baru_masuk.
                    $segar->tulisKolomInternal([
                        'ai_category_id' => null,
                        'ai_urgency' => null,
                        'ai_completeness' => null,
                        'ai_trace' => null,
                        'ai_mode' => null,
                        'ai_analyzed_at' => null,
                        'ai_recommendation' => null,
                    ]);
                }

                // Catat riwayat jujur bila laporan tetap baru_masuk sesudah
                // analisis gagal, supaya warga/admin melihat kegagalannya, bukan
                // senyap.
                if ($segar->status === Report::STATUS_BARU) {
                    $this->catatGagalVerifikasiSekali($segar);
                }
            });
        } catch (\Throwable) {
            // Pemulihan gagal (mis. laporan terhapus di tengah jalan):
            // tidak ada yang bisa dilakukan dari sini; admin tetap bisa
            // mengulang analisis secara manual bila laporan masih ada.
        }
    }

    /** Tulis entri riwayat "Verifikasi awal gagal, bisa diulang admin" SEKALI: bila
     * entri riwayat TERAKHIR laporan ini sudah memakai kalimat yang sama, lewati. */
    private function catatGagalVerifikasiSekali(Report $segar): void
    {
        $terakhir = ReportStatusHistory::where('report_id', $segar->id)
            ->orderBy('id', 'desc')
            ->first();

        if ($terakhir !== null && $terakhir->note === 'Verifikasi awal gagal, bisa diulang admin') {
            return;
        }

        ReportStatusHistory::create([
            'report_id' => $segar->id,
            'status' => $segar->status,
            // Netral seperti catatan sukses (lihat analyze()):
            // riwayat yang sama tampil di lacak publik.
            'note' => 'Verifikasi awal gagal, bisa diulang admin',
        ]);
    }
}
