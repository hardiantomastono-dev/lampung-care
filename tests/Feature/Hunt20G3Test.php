<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Models\EmailVerificationCode;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 20 pekerja G3 (ZIP #97): r04, r05, r08, r12+D2, r13, r14,
 * r21, r22, r23, r24, r25, r26.
 */
class Hunt20G3Test extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        config(['otp.timing_delay_ms' => 100]);
    }

    private function buatWarga(string $email, bool $terverifikasi = false): User
    {
        $user = new User([
            'name' => 'Warga Uji',
            'email' => $email,
            'password' => Hash::make('Rahasia123!@#'),
        ]);
        $user->whatsapp = '081234567890';
        $user->email_verified_at = $terverifikasi ? now() : null;
        $user->save();

        return $user;
    }

    private function buatKode(string $email, string $kode = '123456'): EmailVerificationCode
    {
        return EmailVerificationCode::create([
            'email' => $email,
            'code_hash' => Hash::make($kode),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'used_at' => null,
        ]);
    }

    // r04 — email tidak lagi di URL ?email=; prefill dari session flash.
    public function test_r04_daftar_dan_kirim_ulang_tanpa_email_di_url(): void
    {
        Mail::fake();

        $daftar = $this->post('/daftar', [
            'name' => 'Warga Baru',
            'email' => 'baru-r04@example.com',
            'whatsapp' => '081234567890',
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'Rahasia123!@#',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ]);
        $daftar->assertRedirect('/email/verifikasi');
        $this->assertStringNotContainsString('baru-r04@example.com', (string) $daftar->headers->get('Location'));
        $daftar->assertSessionHas('email_verifikasi_prefill', 'baru-r04@example.com');

        // Halaman kode terisi dari flash session.
        $this->get('/email/verifikasi')->assertOk()->assertSee('baru-r04@example.com');

        // Query ?email= tidak lagi dibaca.
        $this->get('/email/verifikasi?email=orang-lain@example.com')
            ->assertOk()
            ->assertDontSee('orang-lain@example.com');

        $ulang = $this->post('/email/kirim-ulang-verifikasi', ['email' => 'baru-r04@example.com']);
        $ulang->assertRedirect('/email/verifikasi');
        $this->assertStringNotContainsString('baru-r04@example.com', (string) $ulang->headers->get('Location'));
        $ulang->assertSessionHas('email_verifikasi_prefill', 'baru-r04@example.com');
    }

    // r05 — sudah terverifikasi: kode salah tetap generik, kode benar sukses.
    public function test_r05_sudah_terverifikasi_tetap_periksa_kode(): void
    {
        $this->buatWarga('sudah@example.com', terverifikasi: true);
        $this->buatKode('sudah@example.com', '123456');

        $this->post('/email/verifikasi', ['email' => 'sudah@example.com', 'kode' => '654321'])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.'])
            ->assertSessionMissing('status');

        $this->post('/email/verifikasi', ['email' => 'sudah@example.com', 'kode' => '123456'])
            ->assertRedirectContains('/masuk')
            ->assertSessionHas('status', 'Alamat email berhasil diverifikasi. Silakan masuk.');
    }

    // r08 — kata utuh saja; substring "lampung timur" tidak mencocokkan semua.
    public function test_r08_pencarian_kata_utuh(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'title' => 'Jembatan Ambruk di Sungai',
            'description' => 'Jembatan penghubung desa ambruk setelah banjir besar.',
            'status' => Report::STATUS_TERUSKAN,
        ]);
        $this->createReport([
            'title' => 'Lampu Jalan Mati Total',
            'description' => 'Lampu penerangan jalan padam sejak kemarin malam.',
            'status' => Report::STATUS_TERUSKAN,
        ]);

        foreach (['a', 'tim', 'ung', 'mur', 'jemb', 'lamp'] as $q) {
            $this->get('/permasalahan?q='.urlencode($q))
                ->assertOk()
                ->assertDontSee('Jembatan Ambruk di Sungai')
                ->assertDontSee('Lampu Jalan Mati Total');
        }

        // Kata utuh ketemu; multi-token: semua token harus cocok.
        $this->get('/permasalahan?q=jembatan')->assertOk()
            ->assertSee('Jembatan Ambruk di Sungai')
            ->assertDontSee('Lampu Jalan Mati Total');
        $this->get('/permasalahan?q='.urlencode('jembatan ambruk'))->assertOk()
            ->assertSee('Jembatan Ambruk di Sungai');
        $this->get('/permasalahan?q='.urlencode('jembatan lampu'))->assertOk()
            ->assertDontSee('Jembatan Ambruk di Sungai')
            ->assertDontSee('Lampu Jalan Mati Total');

        // Kata utuh lampung/timur tetap cocok semua; digabung kata
        // lain, kata lain itu yang menyaring.
        $this->get('/permasalahan?q='.urlencode('lampung timur'))->assertOk()
            ->assertSee('Jembatan Ambruk di Sungai')
            ->assertSee('Lampu Jalan Mati Total');
        $this->get('/permasalahan?q='.urlencode('lampung timur jembatan'))->assertOk()
            ->assertSee('Jembatan Ambruk di Sungai')
            ->assertDontSee('Lampu Jalan Mati Total');
    }

    // r12+D2 — token sekali pakai + antrean kode per kiriman.
    public function test_r12_d2_token_sekali_pakai_dan_antrean_dua_tab(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Tab 1 dan tab 2 membuka form: token berbeda.
        $html1 = $this->get('/lapor')->assertOk()->getContent();
        preg_match('/name="token_kiriman" value="([^"]+)"/', $html1, $m1);
        $token1 = $m1[1];
        $payload1 = $this->validPayload(['token_kiriman' => $token1, 'title' => 'Laporan tab pertama warga']);
        // validPayload GET /lapor lagi (token tab 2 + captcha segar).
        $html2 = $this->get('/lapor')->assertOk()->getContent();
        preg_match('/name="token_kiriman" value="([^"]+)"/', $html2, $m2);
        $token2 = $m2[1];
        $this->assertNotSame($token1, $token2);

        $kirim1 = $this->post('/lapor', array_merge($payload1, [
            'captcha' => $this->captchaJawaban('/lapor'),
            'token_kiriman' => $token1,
        ]));
        $kirim1->assertStatus(302);
        $lokasi1 = (string) $kirim1->headers->get('Location');
        $this->assertStringContainsString('/lapor/berhasil?k=', $lokasi1);
        $laporan1 = Report::where('title', 'Laporan tab pertama warga')->firstOrFail();

        $kirim2 = $this->post('/lapor', $this->validPayload([
            'token_kiriman' => $token2,
            'title' => 'Laporan tab kedua warga',
        ]));
        $lokasi2 = (string) $kirim2->headers->get('Location');
        $laporan2 = Report::where('title', 'Laporan tab kedua warga')->firstOrFail();
        $this->assertNotSame($lokasi1, $lokasi2);

        // Tab 1 membuka halaman suksesnya SETELAH tab 2 terkirim:
        // tetap kode tab 1, bukan tertimpa tab 2.
        $this->get($lokasi1)->assertOk()
            ->assertSee($laporan1->tracking_code)
            ->assertDontSee($laporan2->tracking_code);
        $this->get($lokasi2)->assertOk()
            ->assertSee($laporan2->tracking_code)
            ->assertDontSee($laporan1->tracking_code);

        // Double-submit token yang sama: tidak ada laporan kedua,
        // diarahkan ke sukses yang sama (captcha pun tidak ditanya).
        $jumlah = Report::count();
        $ganda = $this->post('/lapor', array_merge($payload1, ['captcha' => '0']));
        $ganda->assertRedirect($lokasi1);
        $this->assertSame($jumlah, Report::count());

        // Token karangan ditolak rapi.
        $this->post('/lapor', $this->validPayload(['token_kiriman' => str_repeat('x', 40)]))
            ->assertStatus(422)
            ->assertSessionHasErrors('token_kiriman');
        $this->assertSame($jumlah, Report::count());

        // Ref karangan tidak menampilkan kode kiriman lain.
        $this->get('/lapor/berhasil?k=refkarangan12345')
            ->assertRedirectContains('/lapor')
            ->assertSessionHas('error');
    }

    // r13 — pesan batas menyebut tertua di jendela, bukan terakhir.
    public function test_r13_pesan_batas_24_jam_arah_benar(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        for ($i = 0; $i < 5; $i++) {
            $this->createReport(['reporter_wa' => '081234567890']);
        }

        $this->post('/lapor', $this->validPayload())
            ->assertStatus(429)
            ->assertSessionHasErrors(['reporter_wa' => 'Batas laporan (24 jam) sudah tercapai. Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah laporan tertua Anda dalam jendela itu.']);
    }

    // r14 — gagal SMTP: kode bersamaan tidak ikut terhapus, jeda/kuota tidak terbakar.
    public function test_r14_gagal_smtp_tidak_menghapus_kode_lain_dan_tidak_membakar_jeda(): void
    {
        $email = 'gagal-smtp@example.com';
        $this->buatWarga($email);

        // Simulasi race: saat pengiriman berjalan, kirim-ulang
        // bersamaan mengganti kode aktif dengan hash miliknya,
        // lalu SMTP request ini gagal.
        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andReturnUsing(function () use ($email) {
            EmailVerificationCode::where('email', $email)
                ->update(['code_hash' => Hash::make('999999')]);
            throw new \RuntimeException('SMTP down');
        });
        Mail::shouldReceive('to')->andReturn($pending);
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');

        $this->post('/email/kirim-ulang-verifikasi', ['email' => $email])
            ->assertRedirect('/email/verifikasi');

        // Kode bersamaan (hash 999999) tetap hidup.
        $baris = EmailVerificationCode::where('email', $email)->first();
        $this->assertNotNull($baris);
        $this->assertTrue(Hash::check('999999', $baris->code_hash));

        // Jeda + kuota tidak terbakar oleh kegagalan itu.
        $this->assertSame(0, RateLimiter::attempts('verifikasi-kirim-ulang-jeda:'.$email));
        $this->assertSame(0, RateLimiter::attempts('verifikasi-kirim-ulang-global:'.$email));

        // Kirim ulang berikutnya langsung bisa (tidak kena jeda) dan
        // sesudah BERHASIL jeda/kuota baru ter-hit.
        Mail::fake();
        $this->post('/email/kirim-ulang-verifikasi', ['email' => $email])
            ->assertRedirect('/email/verifikasi');
        Mail::assertSent(EmailVerificationCodeMail::class);
        $this->assertSame(1, RateLimiter::attempts('verifikasi-kirim-ulang-jeda:'.$email));
        $this->assertSame(1, RateLimiter::attempts('verifikasi-kirim-ulang-global:'.$email));
    }

    // r21 — catatan publik generik, baris lama dinetralkan.
    public function test_r21_riwayat_publik_tanpa_ai_mode_aturan(): void
    {
        $lamaAi = new ReportStatusHistory(['note' => 'Disetujui admin (diteruskan ke pemeriksaan AI)']);
        $this->assertSame('Disetujui admin (diteruskan ke pemeriksaan awal)', $lamaAi->notePublik());

        $lamaAturan = new ReportStatusHistory(['note' => 'Dikembalikan admin ke pemeriksaan (Mode Aturan)']);
        $this->assertSame('Dikembalikan admin ke pemeriksaan awal', $lamaAturan->notePublik());
    }

    // r22 — empty state filter jujur + opsi status Petugas.
    public function test_r22_empty_state_filter_dan_opsi_petugas(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport(['title' => 'Jalan Rusak Parah Sekali', 'status' => Report::STATUS_TERUSKAN]);

        $this->get('/permasalahan?q=zzzzzz')->assertOk()
            ->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.')
            ->assertDontSee('Jadilah yang pertama melapor');

        $petugas = new User([
            'name' => 'Petugas Uji',
            'email' => 'petugas-r22@lampungcare.local',
            'password' => Hash::make('StafBaru#2026Kuat'),
        ]);
        $petugas->role = 'admin';
        $petugas->peran = User::PERAN_PETUGAS;
        $petugas->is_super_admin = false;
        $petugas->email_verified_at = now();
        $petugas->save();

        $html = $this->actingAs($petugas, 'admin')
            ->withSession(['admin_login_at' => now()->timestamp])
            ->get('/admin/laporan?q=zzzzzz')
            ->assertOk()
            ->assertSee('Tidak ada laporan yang tampil di daftar ini untuk filter/mode ini.')
            ->getContent();

        // Opsi status filter hanya cakupan Petugas.
        $this->assertStringContainsString('data-value="diteruskan"', $html);
        $this->assertStringContainsString('data-value="selesai"', $html);
        $this->assertStringNotContainsString('data-value="baru_masuk"', $html);
        $this->assertStringNotContainsString('data-value="menunggu_admin"', $html);
        $this->assertStringNotContainsString('data-value="ditolak"', $html);

        // Empty state filter yang sama di Hari Ini + Aspirasi.
        $this->get('/admin/laporan/hari-ini?q=zzzzzz')->assertOk()
            ->assertSee('Tidak ada laporan hari ini yang cocok dengan filter ini dalam cakupan Anda (diteruskan/selesai).');
        // Aspirasi bukan cakupan Petugas — cek sebagai Admin.
        $petugas->peran = User::PERAN_ADMIN;
        $petugas->save();
        $this->actingAs($petugas, 'admin')
            ->withSession(['admin_login_at' => now()->timestamp])
            ->get('/admin/aspirasi?q=zzzzzz')->assertOk()
            ->assertSee('Tidak ada aspirasi yang cocok dengan filter ini.');
    }

    // r23+r24 — Bantuan jujur; r24 teks browser ini.
    public function test_r23_r24_bantuan_dan_teks_sukses(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/bantuan')->assertOk()
            ->assertSee('belum tersedia')
            ->assertDontSee('sampaikan melalui menu')
            ->assertSee('badge merah')
            ->assertDontSee('ditandai merah, diprioritaskan')
            ->assertSee('bila tampil');

        $this->post('/lapor', $this->validPayload())->assertStatus(302);
        $this->get('/lapor/berhasil')->assertOk()
            ->assertSee('browser ini')
            ->assertDontSee('perangkat ini');
    }

    // r25 — cerita tanpa penulis bukan "Warga Lampung".
    public function test_r25_cerita_tanpa_penulis(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        Story::create([
            'title' => 'Cerita Tanpa Nama Penulis',
            'body' => 'Isi cerita yang cukup panjang untuk tampil di beranda.',
            'author_name' => null,
            'published_at' => now()->subDay(),
        ]);

        $this->get('/')->assertOk()
            ->assertSee('Cerita Tanpa Nama Penulis')
            ->assertDontSee('Warga Lampung');
        $this->get('/cerita')->assertOk()
            ->assertDontSee('Warga Lampung');
    }

    // r26 — hint mini-peta pusat desa/kecamatan.
    public function test_r26_hint_mini_peta(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $laporan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->get('/permasalahan/'.$laporan->public_id)->assertOk()
            ->assertSee('pusat desa/kecamatan')
            ->assertDontSee('(pusat kecamatan)');
    }
}
