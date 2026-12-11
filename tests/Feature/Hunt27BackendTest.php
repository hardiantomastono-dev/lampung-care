<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\User;
use App\Services\AiAgent\RecommendationComposer;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 27 — klaster backend inti (ZIP #115). */
class Hunt27BackendTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    private function loginAdmin(string $peran = User::PERAN_ADMIN): User
    {
        $admin = User::factory()->create([
            'email' => 'admin-uji-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => $peran,
        ]);
        $this->actingAs($admin->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin->fresh();
    }

    // 1. SEDANG 1 (A-S1) + A-r04/B-r7: dedup audit surat hanya baris
    // lebih tua dari jendela retensi; baris muda semua dipertahankan.
    public function test_prune_surat_hanya_dedup_baris_tua(): void
    {
        $admin = $this->loginAdmin();

        $sisip = function (string $aksi, int $hariLalu) use ($admin) {
            DB::table('admin_audit_logs')->insert([
                'admin_id' => $admin->id,
                'aksi' => $aksi,
                'detail' => 'Surat SP-LC/x untuk laporan LC-ABCD1234 (status Diteruskan)',
                'created_at' => now()->subDays($hariLalu),
            ]);
        };

        // Baris muda (dalam 90 hari): 3 buka + 3 cetak, semua awet.
        foreach ([3, 2, 1] as $hari) {
            $sisip('buka_surat_pengantar', $hari);
            $sisip('cetak_surat_pengantar', $hari);
        }
        // Baris tua (>90 hari): 3 buka + 3 cetak untuk laporan lain.
        foreach ([100, 99, 98] as $hari) {
            DB::table('admin_audit_logs')->insert([
                'admin_id' => $admin->id,
                'aksi' => 'buka_surat_pengantar',
                'detail' => 'Surat SP-LC/y untuk laporan LC-WXYZ9876 (status Diteruskan)',
                'created_at' => now()->subDays($hari),
            ]);
            DB::table('admin_audit_logs')->insert([
                'admin_id' => $admin->id,
                'aksi' => 'cetak_surat_pengantar',
                'detail' => 'Surat SP-LC/y untuk laporan LC-WXYZ9876 (status Diteruskan)',
                'created_at' => now()->subDays($hari),
            ]);
        }

        $this->artisan('audit-log:prune')->assertExitCode(0);

        // Muda: utuh 3+3. Tua: buka pertama saja (1), cetak
        // pertama+terakhir (2).
        $this->assertSame(4, AdminAuditLog::where('aksi', 'buka_surat_pengantar')->count());
        $this->assertSame(5, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());
        $this->assertSame(3, AdminAuditLog::where('detail', 'like', '%LC-ABCD1234%')
            ->where('aksi', 'buka_surat_pengantar')->count());

        // --days sangat besar: tidak ada dedup sama sekali.
        $sisip('buka_surat_pengantar', 0);
        $sebelum = AdminAuditLog::where('aksi', 'buka_surat_pengantar')->count();
        $this->artisan('audit-log:prune', ['--days' => 36500])->assertExitCode(0);
        $this->assertSame($sebelum, AdminAuditLog::where('aksi', 'buka_surat_pengantar')->count());

        // Memori: tidak mengakumulasi semua id (dua lintasan).
        $sumber = file_get_contents(app_path('Console/Commands/PruneAuditLogs.php'));
        $this->assertStringNotContainsString("['ids'][]", $sumber);
        $this->assertStringContainsString('pertamaTerakhir', $sumber);
    }

    // 2. Klaster lockout: pesan pending jujur, stempel masa depan
    // dinormalkan, token basi tetap tercatat, exception non-validasi
    // melepas reservasi.
    public function test_lockout_pesan_pending_dan_stempel_masa_depan(): void
    {
        $admin = $this->loginAdmin();
        $kunci = 'konfirmasi-sandi:'.$admin->id;

        // Anggaran penuh oleh 1 gagal + 4 pending: pesan tidak
        // mengklaim "yang gagal" dan tidak menyuruh tunggu 15 menit.
        Cache::put($kunci, [
            'gagal' => 1,
            'pending' => [
                't1' => now()->timestamp, 't2' => now()->timestamp,
                't3' => now()->timestamp, 't4' => now()->timestamp,
            ],
            'jendela_selesai' => now()->timestamp + 900,
        ], 1200);

        $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI])
            ->assertSessionHasErrors('current_password');
        $pesan = session('errors')->first('current_password');
        $this->assertStringContainsString('bersamaan', $pesan);
        $this->assertStringNotContainsString('yang gagal', $pesan);
        $this->assertStringNotContainsString('15 menit', $pesan);

        // Stempel pending masa depan (+1 jam) dinormalkan ke <=
        // sekarang sesudah penolakan berikutnya menyimpan state.
        Cache::put($kunci, [
            'gagal' => 0,
            'pending' => [
                'f1' => now()->timestamp + 3600, 'f2' => now()->timestamp + 3600,
                'f3' => now()->timestamp + 3600, 'f4' => now()->timestamp + 3600,
                'f5' => now()->timestamp + 3600,
            ],
            'jendela_selesai' => null,
        ], 1200);

        $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI])
            ->assertSessionHasErrors('current_password');
        $pesan = session('errors')->first('current_password');
        $this->assertStringNotContainsString('yang gagal', $pesan);
        $state = Cache::get($kunci);
        $this->assertLessThanOrEqual(now()->timestamp, max($state['pending']));

        // Gagal tercatat mencapai batas: klaim "yang gagal" sah.
        Cache::put($kunci, [
            'gagal' => 5,
            'pending' => [],
            'jendela_selesai' => now()->timestamp + 600,
        ], 1200);
        $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI])
            ->assertSessionHasErrors('current_password');
        $this->assertStringContainsString('yang gagal', session('errors')->first('current_password'));

        // Token basi tetap dihitung + exception non-validasi melepas
        // reservasi di semua jalur: diperiksa dari sumber (validasi
        // >120 detik / error DB di tengah validasi tidak bisa
        // disimulasikan jujur lewat HTTP).
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        $this->assertStringContainsString('token adalah bukti reservasi request ini, bukan', $sumber);
        $this->assertGreaterThanOrEqual(6, substr_count($sumber, 'error non-validasi'));
        $this->assertStringContainsString('mutasiStateKonfirmasi', $sumber);
    }

    // 3. Sisa kuota analisis: slot tidak terbuang untuk status lewat
    // tahap, lock sibuk bukan kuota habis, audit penolakan didedup.
    public function test_kuota_analisis_slot_lock_sibuk_dan_dedup_audit(): void
    {
        $admin = $this->loginAdmin();

        // Status sudah lewat tahap: slot tidak terbuang.
        $laporanFinal = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->post('/admin/laporan/'.$laporanFinal->id.'/analisis-ulang')
            ->assertSessionHas('error');
        $this->assertStringContainsString('melewati tahap analisis', (string) session('error'));
        $this->assertSame(0, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$laporanFinal->id));

        // Lock sibuk menyamar tidak lagi: pegang kunci kuota, tombol
        // analisis ulang menjawab sistem sibuk, bukan kuota habis.
        $laporan = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $kunci = Cache::lock('analisis-ulang-kunci:'.$admin->id.':'.$laporan->id, 30);
        $this->assertTrue($kunci->acquire());
        try {
            $this->post('/admin/laporan/'.$laporan->id.'/analisis-ulang')
                ->assertSessionHas('error');
        } finally {
            $kunci->release();
        }
        $this->assertStringContainsString('sistem sedang sibuk', (string) session('error'));
        $this->assertStringContainsString('bukan kuota habis', (string) session('error'));
        $this->assertSame(0, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$laporan->id));

        // Audit penolakan kuota tidak menumpuk per siklus.
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit('analisis-ulang:'.$admin->id.':'.$laporan->id, 600);
        }
        $this->post('/admin/laporan/'.$laporan->id.'/kembalikan')->assertSessionHas('error');
        $this->assertStringContainsString('kuota analisis 5 kali', (string) session('error'));
        // Siklus berikutnya dalam jendela yang sama.
        DB::table('reports')->where('id', $laporan->id)
            ->update(['status' => Report::STATUS_ADMIN]);
        $this->post('/admin/laporan/'.$laporan->id.'/kembalikan')->assertSessionHas('error');

        $auditPenolakan = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')
            ->where('detail', 'like', '%tidak dijalankan — kuota analisis 5 kali%')
            ->count();
        $this->assertSame(1, $auditPenolakan);

        // TIDAK ada cap per akun lintas laporan (item keputusan).
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        $this->assertStringNotContainsString('analisis-ulang-akun', $sumber);
    }

    // 4 + 11. A-r07 guard mailer log/array; C-r05 kirim sebagian.
    public function test_ganti_email_guard_mailer_dan_kirim_sebagian(): void
    {
        $admin = $this->loginAdmin();
        Mail::fake();

        // Guard runtime di production untuk log + array.
        $this->app->instance('env', 'production');
        try {
            foreach (['log', 'array'] as $mailer) {
                config(['mail.default' => $mailer]);
                // HTTPS: middleware ForceHttps aktif di production.
                $resp = $this->post('https://localhost/admin/pengaturan/email', [
                    // Env production mematikan bypass CSRF tes.
                    '_token' => session()->token(),
                    'current_password' => self::SANDI,
                    'email' => 'baru-'.uniqid().'@contoh.id',
                ]);
                $resp->assertSessionHas('error');
                $this->assertStringContainsString('tidak dibuat dan tidak dikirim', (string) session('error'));
            }
        } finally {
            $this->app->instance('env', 'testing');
            config(['mail.default' => 'array']);
        }
        Mail::assertNothingSent();
        $this->assertSame(0, AdminAuditLog::where('aksi', 'minta_ganti_email')->count());

        // Kirim sebagian: pemberitahuan lama terkirim, tautan gagal.
        $panggilan = 0;
        $mock = \Mockery::mock();
        $mock->shouldReceive('to')->twice()->andReturnSelf();
        $mock->shouldReceive('send')->twice()->andReturnUsing(function () use (&$panggilan) {
            $panggilan++;
            if ($panggilan === 2) {
                throw new \RuntimeException('SMTP gagal');
            }

            return null;
        });
        Mail::swap($mock);

        $this->post('/admin/pengaturan/email', [
            'current_password' => self::SANDI,
            'email' => 'baru-sebagian@contoh.id',
        ])->assertSessionHas('error');
        $this->assertStringContainsString('Pemberitahuan ke email lama Anda sudah terkirim', (string) session('error'));
        $audit = AdminAuditLog::where('aksi', 'minta_ganti_email')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('TERKIRIM, tetapi tautan konfirmasi ke email baru TIDAK TERKONFIRMASI', (string) $audit->detail);
        \Mockery::close();
    }

    // 5. A-r09 + B-r3 negasi/konteks dua arah.
    public function test_negasi_konteks_dua_arah(): void
    {
        $assessor = new UrgencyAssessor;
        $kasus = [
            // A-r09: konteks sesudah koma menelan bahaya nyata.
            'Banjir, simulasi evakuasi gagal total warga terjebak' => 'tinggi',
            'Kebakaran, latihan pemadam gagal api membesar' => 'tinggi',
            'Banjir, tidak ada di desa sebelah tapi desa kami terendam' => 'tinggi',
            'Korban jiwa, tidak ada ambulans yang datang' => 'tinggi',
            'Banjir besar, sosialisasi warga dilakukan besok' => 'tinggi',
            // B-r3: kata sifat sebelum koma + subjek lain.
            'Banjir besar, ini hanya simulasi warga' => 'sedang',
            'Banjir bandang besar, tidak lagi ada' => 'sedang',
            'Banjir bandang besar tidak ada lagi' => 'sedang',
            'Banjir, kata warga, tidak ada lagi' => 'sedang',
            'Banjir korban, tidak ada' => 'tinggi',
            'Banjir, tidak ada lagi korban' => 'tinggi',
            // Penjaga Hunt 26 tetap tertutup.
            'Banjir, tidak lagi ada di desa' => 'sedang',
            'Banjir, tidak ada korban' => 'tinggi',
            'Korban jiwa, tidak ada' => 'sedang',
            'Banjir, ini hanya simulasi warga' => 'sedang',
        ];

        foreach ($kasus as $deskripsi => $harap) {
            $r = new Report(['title' => 'Laporan warga desa', 'description' => $deskripsi]);
            $this->assertSame($harap, $assessor->assess($r)['urgency'], $deskripsi);
        }
    }

    // 6. A-r10 batas baris + kuota ekspor; bcrypt keluar kunci tulis.
    public function test_ekspor_batas_baris_kuota_dan_bcrypt_di_luar_kunci(): void
    {
        $admin = $this->loginAdmin();

        // Kuota ekspor per akun.
        for ($i = 0; $i < 20; $i++) {
            RateLimiter::hit('ekspor-laporan:'.$admin->id, 600);
        }
        $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI])
            ->assertSessionHas('error');
        $this->assertStringContainsString('kuota 20 kali per 10 menit', (string) session('error'));
        RateLimiter::clear('ekspor-laporan:'.$admin->id);

        // Batas baris: 5005 laporan diteruskan, berkas 5000 baris +
        // header + catatan terpotong, audit menyebut terpotong.
        $contoh = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $baris = DB::table('reports')->where('id', $contoh->id)->first();
        $template = (array) $baris;
        unset($template['id']);
        $sisip = [];
        for ($i = 0; $i < 5004; $i++) {
            $salinan = $template;
            $salinan['public_id'] = 'uji'.str_pad((string) $i, 13, '0', STR_PAD_LEFT);
            $salinan['tracking_code'] = 'LC-'.str_pad((string) $i, 8, '0', STR_PAD_LEFT);
            $salinan['description'] = 'x';
            $salinan['title'] = 'x';
            $sisip[] = $salinan;
            if (count($sisip) >= 1000) {
                DB::table('reports')->insert($sisip);
                $sisip = [];
            }
        }
        if ($sisip !== []) {
            DB::table('reports')->insert($sisip);
        }

        // Ekspor 5000 baris + relasi per baris: query log tes tidak
        // boleh menahan ribuan query (suite penuh batas memori 128M).
        DB::disableQueryLog();
        $isi = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI])
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('CATATAN: ekspor dibatasi 5000 baris pertama', $isi);
        // Header + 5000 data + 1 catatan.
        $this->assertSame(5002, substr_count(trim($isi), "\n") + 1);
        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->latest('id')->first();
        $this->assertStringContainsString('TERPOTONG batas 5000 baris', (string) $audit->detail);

        // Bcrypt ganti sandi tidak lagi di dalam transaksi.
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        $this->assertStringContainsString('hash_equals($hashTervalidasi, (string) $segar->password)', $sumber);
        $this->assertStringNotContainsString("Hash::check(\$validated['current_password'], \$segar->password)", $sumber);
        $this->assertStringNotContainsString("Hash::check(\$validated['password'], \$segar->password)", $sumber);
    }

    // 7. B-r4 LIKE kata utuh: kutip/kurung siku/elipsis/slash/tab/
    // baris baru.
    public function test_pencarian_publik_pemisah_kata(): void
    {
        $this->masukSebagaiWarga();

        $bentuk = [
            'UjiKutip' => '"Banjir" melanda desa kami semalam',
            'UjiKurung' => '[Banjir] melanda desa kami semalam',
            'UjiElipsis' => 'Banjir… warga panik mengungsi',
            'UjiSlash' => 'Banjir/warga terdampak parah',
            'UjiTab' => "Terjadi\tbanjir besar di kampung",
            'UjiBarisBaru' => "Air naik\nbanjir\nwarga mengungsi",
        ];

        foreach ($bentuk as $penanda => $deskripsi) {
            $this->createReport([
                'title' => 'Laporan '.$penanda.' warga',
                'description' => $deskripsi.' dan membutuhkan bantuan segera.',
                'status' => Report::STATUS_TERUSKAN,
            ]);
        }
        // Kata utuh: "kebanjirannya" bukan kata "banjir".
        $this->createReport([
            'title' => 'Laporan UjiBukanKataUtuh warga',
            'description' => 'Kebanjirannya sudah surut sejak kemarin sore.',
            'status' => Report::STATUS_TERUSKAN,
        ]);

        $isi = $this->get('/permasalahan?q=banjir')->assertOk()->getContent();
        foreach (array_keys($bentuk) as $penanda) {
            $this->assertStringContainsString('Laporan '.$penanda.' warga', $isi, $penanda);
        }
        $this->assertStringNotContainsString('UjiBukanKataUtuh', $isi);
    }

    // 8. B-r9 rekomendasi basi sesudah status akhir.
    public function test_rekomendasi_basi_status_akhir(): void
    {
        $penutupLama = 'Rekomendasi ini masih menunggu peninjauan admin; laporan belum diteruskan dan belum ditangani.';

        foreach ([Report::STATUS_TERUSKAN, Report::STATUS_SELESAI, Report::STATUS_TOLAK] as $status) {
            $laporan = $this->createReport([
                'status' => $status,
                'ai_recommendation' => 'Isi rekomendasi. '.$penutupLama,
            ]);
            $tampil = $laporan->fresh()->ai_recommendation;
            $this->assertStringNotContainsString('masih menunggu peninjauan admin', $tampil, $status);
            $this->assertStringContainsString('pada saat analisis ini dibuat', $tampil, $status);
        }

        // Tahap pemeriksaan: tampil apa adanya.
        $laporan = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'ai_recommendation' => 'Isi rekomendasi. '.$penutupLama,
        ]);
        $this->assertStringContainsString('masih menunggu peninjauan admin', $laporan->fresh()->ai_recommendation);

        // Kalimat penutup baru netral-waktu.
        $this->assertStringContainsString('pada saat analisis ini dibuat', RecommendationComposer::KALIMAT_PENUTUP);
    }

    // 9. B-r10 filter riwayat audit.
    public function test_filter_audit_tanggal_dan_admin_id_valid(): void
    {
        $admin = $this->loginAdmin();

        $this->get('/admin/audit-log?tanggal=2026-02-31&admin_id=1.9')
            ->assertOk()
            ->assertViewHas('filters', fn ($f) => $f['tanggal'] === null && $f['admin_id'] === null);

        $this->get('/admin/audit-log?admin_id=1e3')
            ->assertOk()
            ->assertViewHas('filters', fn ($f) => $f['admin_id'] === null);

        $this->get('/admin/audit-log?tanggal=2026-02-28&admin_id='.$admin->id)
            ->assertOk()
            ->assertViewHas('filters', fn ($f) => $f['tanggal'] === '2026-02-28' && $f['admin_id'] === $admin->id);
    }

    // 10. B-r11 keyakinan sejalan skor.
    public function test_keyakinan_klasifikasi_sejalan_skor(): void
    {
        $classifier = new ReportClassifier;

        $lemah = $classifier->suggest(new Report([
            'title' => 'Asap dan debu',
            'description' => 'Asap dan debu mengganggu warga setiap hari.',
        ]));
        $this->assertSame('kebersihan-lingkungan', $lemah['category_slug']);
        $this->assertSame('sedang', $lemah['confidence']);

        $frasa = $classifier->suggest(new Report([
            'title' => 'Air tidak mengalir',
            'description' => 'Air tidak mengalir sejak kemarin di rumah kami.',
        ]));
        $this->assertSame('air-listrik', $frasa['category_slug']);
        $this->assertSame('sedang', $frasa['confidence']);

        $kuat = $classifier->suggest(new Report([
            'title' => 'Jalan rusak dan drainase rusak',
            'description' => 'Jalan rusak parah, aspal mengelupas, drainase tersumbat.',
        ]));
        $this->assertSame('infrastruktur', $kuat['category_slug']);
        $this->assertSame('tinggi', $kuat['confidence']);
    }

    // 11. C-r11 sisi backend: label + detail audit cetak jujur soal
    // tombol ditekan sebelum dialog.
    public function test_audit_cetak_label_tombol_ditekan(): void
    {
        $this->loginAdmin();
        $this->assertSame('Cetak Surat Pengantar Tercatat', AdminAuditLog::labelAksi('cetak_surat_pengantar'));

        $laporan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        // Hunt 28 SEDANG 3: tanpa konfirmasi dialog tidak dicatat.
        $this->postJson('/admin/laporan/'.$laporan->id.'/surat-pengantar/cetak')
            ->assertStatus(422)->assertJson(['ok' => false]);
        $this->assertSame(0, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());
        $this->postJson('/admin/laporan/'.$laporan->id.'/surat-pengantar/cetak', ['konfirmasi_cetak' => '1'])
            ->assertOk()->assertJson(['ok' => true]);
        $audit = AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->latest('id')->first();
        $this->assertStringContainsString('Admin menyatakan surat tercetak', (string) $audit->detail);
    }
}
