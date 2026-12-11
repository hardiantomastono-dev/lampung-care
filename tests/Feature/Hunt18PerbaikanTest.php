<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Mail\DecoyOtpMail;
use App\Mail\EmailVerificationCodeMail;
use App\Models\EmailVerificationCode;
use App\Models\PasswordResetOtp;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\ReportSupport;
use App\Models\User;
use App\Services\AiAgent\GeminiClient;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Perbaikan Hunt Putaran 18 (ZIP #85).
 *
 * - H18-M1: form edit tidak bisa lagi menolak laporan diteruskan
 *   (peta transisi + guard transaksi + form Tolak disembunyikan).
 * - H18-M2: kode verifikasi email punya batas per-email (tebakan
 *   global 30/jam, kirim-ulang 10/jam + jeda 60 detik); kirim-ulang
 *   TIDAK me-reset anggaran tebakan.
 * - H18-M3: dasbor tidak lagi mengklaim laporan ditolak "tidak tampil".
 * - r02: dari_status wajib di approveReport (diliput tes H12 yang
 *   ditulis ulang — lihat Hunt12AdminRaceTest).
 * - r03: mostSupported mengecualikan laporan demo.
 * - r04: warna pin Pendidikan dicocokkan lewat slug.
 * - r06: penyebab terakhir Mode Aturan tampil di kotak analisis.
 * - r07: pesan kode hangus disamakan dengan pesan generik (diliput
 *   tes #84 yang diperbarui — Hunt17VerifikasiKode6DigitTest).
 * - r08: kirim-ulang tamu mengirim decoy bila akun tidak ada.
 * - r09: gerbang WA reset kata sandi menolak WA degeneratif ''.
 * - r11/r12/r13/r14/r15: teks jujur (sub-stat Diteruskan, label
 *   tahap 5, pesan dukungan 24 jam, kotak dinas, halaman 403).
 *
 * r10 (cabang race kirimKodeVerifikasi) TIDAK punya tes: cabang itu
 * hampir tidak terjangkau dan hanya bisa dipicu balapan nyata dua
 * proses; perbaikannya (return false) dibuktikan lewat pembacaan
 * kode, bukan eksekusi. r05 (komentar basi) juga tidak bisa dites.
 */
class Hunt18PerbaikanTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const EMAIL = 'baru@example.com';

    private const WA = '081234567890';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
        // Pad kecil supaya tes cepat.
        config(['otp.timing_delay_ms' => 100]);
        // Throttle route (10/menit/IP) dimatikan di file ini supaya
        // penghitung per-email di controller yang diuji, bukan
        // middleware throttle.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function buatKodeVerifikasi(string $email, string $kode = '123456'): EmailVerificationCode
    {
        return EmailVerificationCode::create([
            'email' => $email,
            'code_hash' => Hash::make($kode),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'used_at' => null,
        ]);
    }

    /** Tebak kode salah lewat HTTP (IP bisa diputar untuk uji global). */
    private function tebakSalah(string $email, string $ip = '127.0.0.1')
    {
        return $this->call('POST', '/email/verifikasi', [
            'email' => $email,
            'kode' => '654321',
        ], [], [], ['REMOTE_ADDR' => $ip]);
    }

    /** Kirim-ulang tamu; jeda 60 detik dibersihkan manual supaya tes deterministik. */
    private function kirimUlangTamu(string $email)
    {
        RateLimiter::clear('verifikasi-kirim-ulang-jeda:'.$email);

        return $this->post('/email/kirim-ulang-verifikasi', ['email' => $email]);
    }

    // ------------------------------------------------------------------
    // H18-M1 — tolak dari diteruskan ditutup
    // ------------------------------------------------------------------

    public function test_m1_edit_diteruskan_ke_ditolak_ditolak(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_TOLAK,
            'urgency' => 'sedang',
            'note' => 'Alasan penolakan yang cukup panjang.',
        ])->assertSessionHasErrors('status');

        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
        $this->assertFalse(ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_TOLAK)->exists());
    }

    public function test_m1_dropdown_edit_diteruskan_tidak_menawarkan_ditolak(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->get(route('admin.reports.edit', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('value="'.Report::STATUS_SELESAI.'"', false)
            ->assertDontSee('value="'.Report::STATUS_TOLAK.'"', false);
    }

    public function test_m1_form_tolak_tidak_tampil_untuk_diteruskan(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertDontSee('Alasan penolakan')
            ->assertSee('tidak bisa ditolak lagi');
    }

    public function test_m1_guard_transaksi_menolak_tolak_diteruskan_basi(): void
    {
        // TOCTOU: validasi lolos dari status basi (menunggu_admin →
        // ditolak sah), tetapi di dalam transaksi status segar sudah
        // 'diteruskan' — guard H18-M1 menolak dengan sentinel, tanpa
        // menulis apa pun. Pola pemanggilan langsung seperti
        // Hunt10AdminTest (dua klik Setujui bersamaan).
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $basi = Report::find($report->id);
        Report::whereKey($report->id)->update(['status' => Report::STATUS_TERUSKAN]);

        $this->loginAdmin();
        $this->get(route('admin.reports.index'))->assertOk();

        $controller = app(AdminController::class);
        $controller->updateReport(Request::create('/ubah', 'PUT', [
            'status' => Report::STATUS_TOLAK,
            'urgency' => 'sedang',
            'note' => 'Alasan penolakan yang cukup panjang.',
        ]), $basi);

        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
        $this->assertFalse(ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_TOLAK)->exists());
    }

    // ------------------------------------------------------------------
    // H18-M2 — batas per-email kode verifikasi
    // ------------------------------------------------------------------

    public function test_m2_kirim_ulang_tidak_me_reset_anggaran_tebakan_global(): void
    {
        User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '123456');

        // 5 tebakan salah → kode 1 hangus, anggaran global = 5.
        for ($i = 0; $i < 5; $i++) {
            $this->tebakSalah(self::EMAIL)
                ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);
        }
        $this->assertSame(5, RateLimiter::attempts('verifikasi-kode-global:'.self::EMAIL));

        // Kirim-ulang: kode baru lahir dengan attempts 0...
        $this->kirimUlangTamu(self::EMAIL)->assertRedirectContains('/email/verifikasi');
        $this->assertSame(0, EmailVerificationCode::where('email', self::EMAIL)->firstOrFail()->attempts);

        // ...tetapi anggaran global TETAP 5 (tidak di-reset).
        $this->assertSame(5, RateLimiter::attempts('verifikasi-kode-global:'.self::EMAIL));

        // 5 tebakan salah lagi pada kode baru → anggaran global = 10.
        for ($i = 0; $i < 5; $i++) {
            $this->tebakSalah(self::EMAIL)
                ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);
        }
        $this->assertSame(10, RateLimiter::attempts('verifikasi-kode-global:'.self::EMAIL));
    }

    public function test_m2_anggaran_global_mengunci_setelah_30_tebakan(): void
    {
        Mail::fake();
        User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '123456');

        // 3 IP × 10 tebakan (di bawah ambang per-IP 15) = 30 tebakan
        // global; tiap 5 tebakan kode hangus lalu kirim-ulang.
        $ips = ['10.0.0.1', '10.0.0.2', '10.0.0.3'];
        for ($i = 0; $i < 29; $i++) {
            if ($i > 0 && $i % 5 === 0) {
                $this->kirimUlangTamu(self::EMAIL)->assertRedirectContains('/email/verifikasi');
            }
            $this->tebakSalah(self::EMAIL, $ips[$i % 3])
                ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);
        }

        // Tebakan ke-30: lockout global (15 menit pertama).
        $this->kirimUlangTamu(self::EMAIL)->assertRedirectContains('/email/verifikasi');
        $this->tebakSalah(self::EMAIL, $ips[2])
            ->assertSessionHasErrors(['kode' => 'Terlalu banyak percobaan verifikasi. Coba lagi setelah 15 menit.']);

        // Kode benar pun ditolak selama lockout — anggaran tidak bisa
        // diakali dengan kode baru.
        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '123456'])
            ->assertSessionHasErrors(['kode' => 'Terlalu banyak percobaan verifikasi. Coba lagi setelah 15 menit.']);
    }

    public function test_m2_jeda_kirim_ulang_60_detik(): void
    {
        Mail::fake();
        User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '111111');

        // Kirim-ulang pertama terkirim.
        $this->post('/email/kirim-ulang-verifikasi', ['email' => self::EMAIL])
            ->assertRedirectContains('/email/verifikasi');
        Mail::assertSent(EmailVerificationCodeMail::class, 1);

        // Kirim-ulang kedua langsung sesudahnya DITOLAK jeda: tidak
        // ada mail kedua (pesan ke warga tetap generik).
        $this->post('/email/kirim-ulang-verifikasi', ['email' => self::EMAIL])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Bila email Anda terdaftar dan belum terverifikasi, permintaan kode baru sudah diproses; bila kode baru terkirim, kode sebelumnya (bila ada) tidak berlaku lagi. Bila pengiriman tertunda, kode sebelumnya yang masih berlaku tetap bisa dipakai.');
        Mail::assertSent(EmailVerificationCodeMail::class, 1);

        // Sesudah jeda berlalu, kirim-ulang jalan lagi.
        $this->kirimUlangTamu(self::EMAIL)->assertRedirectContains('/email/verifikasi');
        Mail::assertSent(EmailVerificationCodeMail::class, 2);
    }

    public function test_m2_batas_kirim_ulang_10_per_jam_per_email(): void
    {
        Mail::fake();
        User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '111111');

        for ($i = 0; $i < 10; $i++) {
            $this->kirimUlangTamu(self::EMAIL)->assertRedirectContains('/email/verifikasi');
        }
        Mail::assertSent(EmailVerificationCodeMail::class, 10);

        // Kirim-ulang ke-11 dalam satu jam DITOLAK: tidak ada mail
        // ke-11 (pesan ke warga tetap generik).
        $this->kirimUlangTamu(self::EMAIL)->assertRedirectContains('/email/verifikasi');
        Mail::assertSent(EmailVerificationCodeMail::class, 10);
    }

    // ------------------------------------------------------------------
    // H18-M3 + r11 — dasbor jujur
    // ------------------------------------------------------------------

    public function test_m3_dasbor_tidak_mengklaim_ditolak_tidak_tampil(): void
    {
        $this->loginAdmin();

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('laporan ditolak tampil sebagai pin abu-abu')
            ->assertDontSee('kecuali yang ditolak');
    }

    public function test_r11_substat_diteruskan_tidak_mengklaim_pengiriman(): void
    {
        $this->loginAdmin();

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('disetujui admin — siap diteruskan ke dinas tujuan')
            ->assertDontSee('menunggu pengiriman ke dinas tujuan');
    }

    // ------------------------------------------------------------------
    // H18-r03 — mostSupported tanpa demo
    // ------------------------------------------------------------------

    public function test_r03_most_supported_tidak_memuat_laporan_demo(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $target = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Jalan rusak target yang dilihat warga',
        ]);
        $demo = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'is_demo' => true,
            'title' => 'LAPORAN DEMO UNIK XYZ',
        ]);
        $nyata = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Drainase mampet di RT sebelah',
        ]);

        // Demo punya dukungan terbanyak (5 vs 1) — tanpa perbaikan,
        // demo tampil di "Juga Banyak Didukung".
        foreach (range(1, 5) as $i) {
            ReportSupport::create([
                'report_id' => $demo->id,
                'token_hash' => hash('sha256', 'demo-token-'.$i),
                'ip_hash' => hash('sha256', 'demo-ip-'.$i),
            ]);
        }
        ReportSupport::create([
            'report_id' => $nyata->id,
            'token_hash' => hash('sha256', 'nyata-token-1'),
            'ip_hash' => hash('sha256', 'nyata-ip-1'),
        ]);

        $this->get(route('reports.show', ['public_id' => $target->public_id]))
            ->assertOk()
            ->assertSee('Juga Banyak Didukung')
            ->assertSee('Drainase mampet di RT sebelah')
            ->assertDontSee('LAPORAN DEMO UNIK XYZ');
    }

    // ------------------------------------------------------------------
    // H18-r04 — warna pin lewat slug
    // ------------------------------------------------------------------

    public function test_r04_pin_pendidikan_tetap_biru_bila_nama_kategori_diubah(): void
    {
        $pendidikan = \App\Models\Category::where('slug', 'pendidikan')->firstOrFail();
        $pendidikan->update(['name' => 'Pendidikan & Kebudayaan']);

        $report = $this->createReport([
            'status' => Report::STATUS_BARU,
            'category_id' => $pendidikan->id,
        ]);

        $this->assertSame('#2563eb', $report->fresh()->mapMarkerColor());
    }

    // ------------------------------------------------------------------
    // H18-r06 — penyebab Mode Aturan tampil
    // ------------------------------------------------------------------

    public function test_r06_kuota_gemini_habis_tampil_di_kotak_analisis(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        Http::fake(['*' => Http::response('kuota habis', 429)]);

        $this->post('/lapor', $this->validPayload())->assertRedirectContains('/lapor/berhasil'); // ZIP #95

        $report = Report::firstOrFail();
        $this->assertSame('aturan', $report->ai_mode);
        $this->assertSame(429, Cache::get('gemini:terakhir-gagal')['status']);

        $this->loginAdmin();
        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('Mode Aturan')
            ->assertSee('kuota Gemini habis');
    }

    public function test_r06_tanpa_kunci_tampil_alasan_belum_diisi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload())->assertRedirectContains('/lapor/berhasil'); // ZIP #95

        $report = Report::firstOrFail();
        $this->assertSame('aturan', $report->ai_mode);

        $this->loginAdmin();
        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('kunci Gemini belum diisi');
    }

    public function test_r06_gemini_sukses_menghapus_catatan_kegagalan(): void
    {
        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        // Bentuk $hasilAturan SAMA seperti AiAgentService::analyze():
        // 'urgensi' berupa array (bukan string) — refine() membaca
        // $urgensi['urgency'] di bangunPrompt().
        $hasilAturan = [
            'klasifikasi' => ['category_slug' => 'infrastruktur', 'confidence' => 'tinggi', 'alasan' => 'jalan rusak'],
            'kelengkapan' => ['lengkap' => true, 'items' => [], 'kurang' => []],
            'urgensi' => ['urgency' => 'sedang', 'alasan' => 'tanpa kata bahaya'],
            'rekomendasi' => 'Teruskan ke dinas terkait.',
        ];

        // Satu fake dengan penghitung: Http::fake() kedua TIDAK
        // menggantikan stub '*' pertama (stub di-merge, yang pertama
        // menang) — jadi urutan 429-lalu-200 harus lewat satu closure.
        $panggilan = 0;
        Http::fake(function () use (&$panggilan) {
            $panggilan++;

            if ($panggilan === 1) {
                return Http::response('kuota habis', 429);
            }

            return Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode([
                    'category_slug' => 'kesehatan',
                    'urgency' => 'tinggi',
                    'recommendation' => 'Segera teruskan ke Dinas Kesehatan karena menyangkut keselamatan warga di sekitar pasar.',
                ])]]]]],
            ], 200);
        });
        $this->assertNull((new GeminiClient)->refine($report, $hasilAturan));
        $this->assertSame(429, Cache::get('gemini:terakhir-gagal')['status']);

        $this->assertNotNull((new GeminiClient)->refine($report, $hasilAturan));
        $this->assertNull(Cache::get('gemini:terakhir-gagal'));
    }

    // ------------------------------------------------------------------
    // H18-r08 — decoy kirim-ulang tamu
    // ------------------------------------------------------------------

    public function test_r08_kirim_ulang_tamu_tanpa_akun_mengirim_decoy(): void
    {
        Mail::fake();

        $this->post('/email/kirim-ulang-verifikasi', ['email' => 'tidak-ada@example.com'])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Bila email Anda terdaftar dan belum terverifikasi, permintaan kode baru sudah diproses; bila kode baru terkirim, kode sebelumnya (bila ada) tidak berlaku lagi. Bila pengiriman tertunda, kode sebelumnya yang masih berlaku tetap bisa dipakai.');

        Mail::assertNotSent(EmailVerificationCodeMail::class);

        $dari = (string) config('mail.from.address');
        Mail::assertSent(DecoyOtpMail::class, function ($mail) use ($dari) {
            return $mail->hasTo($dari)
                && str_contains($mail->envelope()->subject, '[DECOY]');
        });
    }

    public function test_r08_kirim_ulang_tamu_akun_ada_mengirim_kode_bukan_decoy(): void
    {
        Mail::fake();
        User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '111111');

        $this->post('/email/kirim-ulang-verifikasi', ['email' => self::EMAIL])
            ->assertRedirectContains('/email/verifikasi');

        Mail::assertSent(EmailVerificationCodeMail::class, fn ($mail) => $mail->hasTo(self::EMAIL));
        Mail::assertNotSent(DecoyOtpMail::class);
    }

    // ------------------------------------------------------------------
    // H18-r09 — WA degeneratif di gerbang reset kata sandi
    // ------------------------------------------------------------------

    public function test_r09_wa_degeneratif_tidak_bisa_minta_otp_reset(): void
    {
        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->whatsapp = '6200000000';
        $user->save();
        $this->assertSame('', \App\Models\Report::normalisasiWa($user->fresh()->whatsapp));

        $this->post('/lupa-kata-sandi/minta-kode', [
            'email' => self::EMAIL,
            'whatsapp' => '6200000000',
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ])->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionMissing('password_reset_email');

        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
    }

    // ------------------------------------------------------------------
    // H18-r12/r13/r14/r15 — teks jujur
    // ------------------------------------------------------------------

    public function test_r12_label_tahap_5_tidak_mengklaim_tindak_lanjut(): void
    {
        $this->assertSame('Menunggu diteruskan ke instansi', Report::stageLabels()[4]);
        $this->assertSame('Menunggu diteruskan ke instansi', Report::stageInfoForStatus(Report::STATUS_TERUSKAN)['label']);
    }

    public function test_r14_kotak_dinas_tanpa_dinas_otomatis_tidak_mengklaim_otomatis(): void
    {
        $this->loginAdmin();
        $lainnya = \App\Models\Category::where('slug', 'lainnya')->firstOrFail();
        $this->assertNull($lainnya->institution);

        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $lainnya->id,
        ]);

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('Dinas belum terisi otomatis — pilih manual')
            ->assertDontSee('Otomatis · Periksa Sebelum Teruskan')
            ->assertDontSee('Sistem mengisi dinas dari bidang laporan');
    }

    public function test_r14_kotak_dinas_dengan_dinas_otomatis_tetap_menampilkan_badge(): void
    {
        $this->loginAdmin();
        $kat = \App\Models\Category::whereHas('institution')->orderBy('sort_order')->firstOrFail();

        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $kat->id,
        ]);

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('Otomatis · Periksa Sebelum Teruskan')
            ->assertSee('Sistem mengisi dinas dari bidang laporan')
            ->assertDontSee('Dinas belum terisi otomatis');
    }

    public function test_r15_halaman_403_tidak_lagi_menyuruh_masuk_dulu(): void
    {
        $html = view('errors.403')->render();

        // Hunt 23 C-S4: satu-satunya tautan bertanda tangan = konfirmasi
        // ganti email admin; arahan ke Pengaturan, bukan verifikasi warga.
        $this->assertStringContainsString('Pengaturan', $html);
        $this->assertStringNotContainsString('minta kode verifikasi baru lewat formulir kirim ulang', $html);
        $this->assertStringNotContainsString('silakan masuk, lalu minta kode verifikasi baru', $html);
        $this->assertStringNotContainsString('Masuk & Minta Kode Baru', $html);
    }
}
