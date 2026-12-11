<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;

use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Story;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use App\Services\AiAgent\CompletenessChecker;
use App\Services\AiAgent\GeminiClient;
use App\Services\AiAgent\RecommendationComposer;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PDO;
use PDOException;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Bukti generik H14-r07 (lanjutan H13-M12): tiap situs pemakaian
 * ImmediateTransaction::run benar-benar membuka BEGIN IMMEDIATE
 * (kunci tulis RESERVED) — bukan sekadar DB::transaction biasa.
 *
 * Pola file-DB seperti Hunt13ImmediateTransactionTest (dua koneksi
 * PDO ke file yang sama; :memory: tidak bisa, RefreshDatabase
 * menutupi karena transaksi luarnya membuat run() jatuh ke fallback
 * callback polos). Bedanya: di sini yang diuji BUKAN helper-nya
 * secara langsung, melainkan tiap SITUS pemakaian — diputar dalam
 * SATU tes generik, bukan 13 uji dua-proses terpisah.
 *
 * Cara kerja sonda: listener model (Report/User/Story saving,
 * ReportStatusHistory creating) dipasang sekali di setUp. Saat
 * sonda AKTIF (hanya selama operasi situs berjalan), listener
 * mencoba menulis dari koneksi PDO KEDUA ke file yang sama. Bila
 * situs itu membuka BEGIN IMMEDIATE, kunci RESERVED sedang
 * dipegang → tulis kedua gagal SQLITE_BUSY ("database is locked").
 * Bila situs itu memakai DB::transaction biasa (deferred), pada
 * saat event saving/creating (SEBELUM tulis pertama) belum ada
 * kunci yang dipegang → tulis kedua BERHASIL. Jadi sonda yang
 * berjalan tapi TIDAK terkunci = situs itu TIDAK memakai
 * ImmediateTransaction (atau memanggilnya sesudah tulis pertama).
 *
 * Batasan yang jujur: sonda membuktikan kunci dipegang pada saat
 * event model pertama di dalam transaksi. Situs yang menulis ke
 * tabel lain SEBELUM save model pertama tetap terdeteksi (kunci
 * sudah dipegang sejak BEGIN), tapi situs yang memakai
 * DB::transaction biasa DAN menulis dulu sebelum save model akan
 * lolos sebagai positif-palsu — tidak ada situs seperti itu saat
 * ini (semua situs diverifikasi memakai ImmediateTransaction::run
 * lewat grep + tes ini).
 *
 * Situs yang diputar: returnReport, rejectReport,
 * terapkanPerubahanLaporan (lewat updateReport), updatePhoto,
 * updatePassword (admin), konfirmasiEmailBaru (admin — penerapan
 * ganti email), storeStory,
 * updateStory, analyze() tulis hasil, analyze() pemulihan
 * (pulihkanStatusBaru).
 */
class Hunt14ImmediateTransactionTest extends TestCase
{
    use MakesReports;

    private string $fileDb;

    private bool $sondaAktif = false;

    private bool $sondaBerjalan = false;

    private bool $sondaTerkunci = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fileDb = sys_get_temp_dir().'/hunt14-immediate-'.uniqid().'.sqlite';
        config(['database.connections.sqlite.database' => $this->fileDb]);
        DB::purge('sqlite');

        $this->artisan('migrate:fresh', ['--force' => true]);
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
        Storage::fake('public');

        // Sonda: event model pertama di dalam transaksi situs.
        Report::saving(fn () => $this->sonda());
        ReportStatusHistory::creating(fn () => $this->sonda());
        User::saving(fn () => $this->sonda());
        Story::saving(fn () => $this->sonda());
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');

        parent::tearDown();

        foreach ([$this->fileDb, $this->fileDb.'-wal', $this->fileDb.'-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** Koneksi PDO kedua ke file yang sama, busy_timeout 100 ms. */
    private function koneksiKedua(): PDO
    {
        $pdo = new PDO('sqlite:'.$this->fileDb);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 100');

        return $pdo;
    }

    /**
     * Sonda kunci: bila dipanggil di dalam transaksi situs, coba
     * tulis dari koneksi kedua. GAGAL (SQLITE_BUSY) = kunci
     * RESERVED dipegang = BEGIN IMMEDIATE terbukti. SUKSES = belum
     * ada kunci = situs memakai transaksi deferred biasa.
     */
    private function sonda(): void
    {
        if (! $this->sondaAktif) {
            return;
        }

        $this->sondaBerjalan = true;

        try {
            $this->koneksiKedua()->exec(
                "INSERT INTO settings (\"key\", \"value\") VALUES ('sonda-r07-".uniqid()."', '1')"
            );
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'database is locked')) {
                $this->sondaTerkunci = true;
            }
        }
    }

    private function mulaiSonda(): void
    {
        $this->sondaBerjalan = false;
        $this->sondaTerkunci = false;
        $this->sondaAktif = true;
    }

    private function selesaiSonda(string $situs): void
    {
        $this->sondaAktif = false;

        $this->assertTrue(
            $this->sondaBerjalan,
            "Situs {$situs}: sonda tidak pernah berjalan — operasi tidak menyentuh model yang dipantau di dalam transaksi (tes tidak membuktikan apa-apa untuk situs ini)."
        );
        $this->assertTrue(
            $this->sondaTerkunci,
            "Situs {$situs}: koneksi kedua BISA menulis saat transaksi situs berjalan — BEGIN IMMEDIATE tidak terbukti (kemungkinan memakai DB::transaction biasa)."
        );
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function responsGeminiJson(array $isi, int $status = 200)
    {
        return Http::response([
            'candidates' => [
                ['content' => ['parts' => [['text' => json_encode($isi)]]]],
            ],
        ], $status);
    }

    private function layananDenganGemini(GeminiClient $gemini): AiAgentService
    {
        return new AiAgentService(
            new ReportClassifier,
            new CompletenessChecker,
            new UrgencyAssessor,
            new RecommendationComposer,
            $gemini,
        );
    }

    private function isiCerita(): array
    {
        return [
            'title' => 'Cerita warga tentang jalan yang diperbaiki',
            'body' => 'Jalan di depan balai desa akhirnya diperbaiki setelah laporan warga diteruskan ke dinas terkait dan dikerjakan dengan baik sekali.',
            'author_name' => 'Budi Santoso',
        ];
    }

    /**
     * Kontrol negatif sonda: di dalam DB::transaction biasa
     * (deferred), pada saat event saving (SEBELUM tulis pertama)
     * belum ada kunci yang dipegang — koneksi kedua HARUS bisa
     * menulis. Bila kontrol ini gagal, sonda tidak bisa membedakan
     * BEGIN IMMEDIATE dari transaksi biasa dan tes di atas tidak
     * membuktikan apa-apa.
     */
    public function test_kontrol_transaksi_biasa_tidak_memegang_kunci(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->mulaiSonda();
        DB::transaction(function () use ($report) {
            $report->title = 'Judul diubah di transaksi biasa';
            $report->save();
        });
        $this->sondaAktif = false;

        $this->assertTrue($this->sondaBerjalan, 'Sonda seharusnya berjalan saat save di dalam transaksi biasa.');
        $this->assertFalse($this->sondaTerkunci, 'Kontrol gagal: koneksi kedua seharusnya BISA menulis sebelum tulis pertama transaksi deferred.');
    }

    public function test_semua_situs_memakai_begin_immediate(): void
    {
        $this->loginAdmin();

        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => 'Segera teruskan ke Dinas Kesehatan karena menyangkut keselamatan warga.',
        ])]);

        // --- analyze(): tulis hasil ---
        $reportAnalisis = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->mulaiSonda();
        $this->assertTrue($this->layananDenganGemini(new GeminiClient)->analyze($reportAnalisis));
        $this->selesaiSonda('analyze() tulis hasil');

        // --- analyze(): pemulihan (pulihkanStatusBaru) ---
        $reportGagal = $this->createReport(['status' => Report::STATUS_BARU]);
        $geminiMelempar = new class extends GeminiClient
        {
            public function refine(Report $report, array $hasilAturan): ?array
            {
                throw new \RuntimeException('Gemini gagal (simulasi H14-r07).');
            }
        };
        $this->mulaiSonda();
        $this->assertFalse($this->layananDenganGemini($geminiMelempar)->analyze($reportGagal));
        $this->selesaiSonda('analyze() pemulihan');

        // --- returnReport ---
        $reportKembali = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->mulaiSonda();
        $this->post(route('admin.reports.return', $reportKembali))->assertRedirect();
        $this->selesaiSonda('returnReport');

        // --- rejectReport ---
        $reportTolak = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->mulaiSonda();
        $this->post(route('admin.reports.reject', $reportTolak), ['alasan' => 'Laporan ini tidak valid karena datanya tidak lengkap.'])->assertRedirect();
        $this->selesaiSonda('rejectReport');

        // --- terapkanPerubahanLaporan (lewat updateReport) ---
        $reportUbah = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->mulaiSonda();
        $this->put(route('admin.reports.update', $reportUbah), [
            'versi_laporan' => AdminController::versiLaporan($reportUbah->fresh()),
            'status' => Report::STATUS_AI,
            'urgency' => 'sedang',
        ])->assertRedirect();
        $this->selesaiSonda('terapkanPerubahanLaporan');

        // --- updatePhoto ---
        $reportFoto = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->mulaiSonda();
        $this->post(route('admin.reports.photo', $reportFoto), [
            'photo' => UploadedFile::fake()->image('baru.jpg', 200, 200),
        ])->assertRedirect();
        $this->selesaiSonda('updatePhoto');

        // --- storeStory ---
        $this->mulaiSonda();
        $this->post(route('admin.stories.store'), $this->isiCerita())->assertRedirect();
        $this->selesaiSonda('storeStory');

        // --- updateStory ---
        $story = Story::orderBy('id')->firstOrFail();
        $this->mulaiSonda();
        $this->put(route('admin.stories.update', $story), array_merge(
            // token versi wajib H20-r18 disisipkan di array_merge bawah
            $this->isiCerita(),
            ['title' => 'Cerita warga tentang jalan yang diperbaiki (diubah)', 'versi_cerita' => AdminController::versiCerita($story->fresh())],
        ))->assertRedirect();
        $this->selesaiSonda('updateStory');

        // --- updateEmail (admin) + konfirmasiEmailBaru ---
        // S-2 (Hunt 17): POST hanya MEMINTA ganti email (kirim tautan
        // konfirmasi, tanpa tulis model yang dipantau sonda) — penulisan
        // email baru terjadi di konfirmasiEmailBaru, di dalam
        // ImmediateTransaction; sondanya dipasang di langkah itu.
        $this->post(route('admin.settings.email'), [
            'current_password' => 'admin123',
            'email' => 'admin-baru@lampungcare.local',
        ])->assertRedirect();

        $tautan = URL::temporarySignedRoute(
            'admin.settings.email.confirm',
            now()->addMinutes(60),
            ['email_lama' => 'admin@lampungcare.local', 'email_baru' => 'admin-baru@lampungcare.local']
        );
        $this->mulaiSonda();
        $this->get($tautan)->assertRedirect();
        $this->selesaiSonda('konfirmasiEmailBaru');

        // --- updatePassword (admin) — TERAKHIR: kata sandi berubah,
        // jadi tidak ada situs sesudahnya yang butuh kata sandi lama.
        $this->mulaiSonda();
        $this->post(route('admin.settings.password'), [
            'current_password' => 'admin123',
            'password' => 'SandiBaruKuat123!@#',
            'password_confirmation' => 'SandiBaruKuat123!@#',
        ])->assertRedirect();
        $this->selesaiSonda('updatePassword');
    }
}
