<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hunt 22 worker C (UI/teks/rute/dokumen): M5 tautan Nomor Darurat
 * (+ Bantuan) di halaman auth, M6 /bantuan terbuka tamu, M12 dokumen
 * SMTP, r01/M9 peringatan akun demo di README, r11 definisi
 * statistik, r17-r22 teks/badge/CSS.
 */
class Hunt22UiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
    }

    public function test_m6_tamu_bisa_membuka_bantuan_dan_darurat(): void
    {
        $this->get('/bantuan')->assertOk()
            ->assertSee('Cara Melapor')
            // r17: FAQ menyebut pengecualian darurat + bantuan.
            ->assertSee('kecuali halaman')
            ->assertSee('Nomor Darurat')
            ->assertSee('yang bisa dibuka tanpa masuk')
            // r11: definisi jujur statistik/Total Laporan.
            ->assertSee('Total Laporan')
            ->assertSee('laporan berstatus Ditolak tidak dihitung')
            ->assertSee('disembunyikan admin dari daftar admin tetap dihitung');

        $this->get('/darurat')->assertOk()
            ->assertSee('Nomor Darurat')
            // r18: tamu melihat tanda wajib masuk di tombol
            // Lapor/Beranda halaman darurat.
            ->assertSee('aria-label="Lapor Masalah (wajib masuk)"', false)
            ->assertSee('aria-label="Kembali ke Beranda (wajib masuk)"', false)
            ->assertSee('<span class="nav-lock">wajib masuk</span>', false);

        // Halaman lain tetap tertutup tamu.
        $this->get('/')->assertRedirect(route('auth.login'));
        $this->get('/tentang')->assertRedirect(route('auth.login'));
    }

    public function test_m5_halaman_auth_hanya_tautan_bantuan_zip128(): void
    {
        foreach (['/lupa-kata-sandi', '/email/verifikasi'] as $url) {
            // ZIP #128 (permintaan user): tautan Nomor Darurat di
            // halaman auth dihapus, hanya Bantuan yang tersisa.
            // Halaman /darurat sendiri tetap ada.
            // ZIP #139: /masuk tidak lagi di sini — tautan Bantuannya
            // kini ke bantuan khusus buat akun (lihat bawah).
            $this->get($url)->assertOk()
                ->assertDontSee('Keadaan darurat?')
                ->assertDontSee('href="'.route('darurat.index').'"', false)
                ->assertSee('href="'.route('bantuan.index').'"', false)
                ->assertSee('Bantuan');
        }

        // ZIP #138: /daftar tetap hanya menaut Bantuan (tanpa
        // Nomor Darurat), tetapi ke bantuan khusus buat akun.
        // ZIP #139 (koreksi user 11 Des 20:03 WIB): /masuk juga —
        // orang yang butuh bantuan di Masuk adalah orang yang
        // belum punya akun.
        foreach (['/daftar', '/masuk'] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee('Keadaan darurat?')
                ->assertDontSee('href="'.route('darurat.index').'"', false)
                ->assertSee('href="'.route('bantuan.buat-akun').'"', false)
                ->assertSee('Bantuan');
        }

        // Halaman kode masuk butuh pending sesi; buktikan lewat file
        // view: halaman .lc-lock yang tersisa memasang partial
        // tautan tamu, tidak ada yang tertinggal. ZIP #139:
        // login-register.blade.php tidak lagi memakai partial itu
        // (tautan Bantuannya langsung ke bantuan khusus buat akun).
        foreach ([
            'auth/login-code.blade.php',
            'auth/verify-email-code.blade.php',
        ] as $view) {
            $isi = file_get_contents(resource_path('views/'.$view));
            $this->assertStringContainsString('lc-lock', $isi, $view);
            $this->assertStringContainsString("@include('partials.auth-tautan-tamu')", $isi, $view);
        }

        // r22: catatan halaman kode dilunakkan (tidak mengklaim kode
        // masih berlaku sesudah kedaluwarsa).
        $kode = file_get_contents(resource_path('views/auth/login-code.blade.php'));
        $this->assertStringContainsString('berlaku {{ (int) config(\'otp.expires_minutes\', 10) }} menit sejak kode dibuat (sebelum email terkirim)', $kode);
        $this->assertStringNotContainsString('digit telah dikirim ke email Anda', $kode);
    }

    public function test_r17_r19_teks_lapor_dan_r11_tentang(): void
    {
        $this->masukSebagaiWarga();

        $this->get('/lapor')->assertOk()
            // r17: panduan lima langkah, bukan empat.
            ->assertSee('lima langkah bergambar')
            ->assertDontSee('empat langkah')
            // r19: hint WA akurat.
            ->assertSee('tidak tampil ke publik')
            ->assertSee('Nomor terenkripsi')
            ->assertDontSee('di halaman publik hanya tampil tersamar');

        $this->get('/tentang')->assertOk()
            ->assertSee('Total Laporan')
            ->assertSee('laporan Ditolak tidak dihitung')
            ->assertSee('disembunyikan admin dari daftar admin tetap dihitung');
    }

    public function test_r18_pengguna_masuk_tidak_melihat_tanda_wajib_masuk_di_darurat(): void
    {
        $this->masukSebagaiWarga();

        $this->get('/darurat')->assertOk()
            ->assertSee('Lapor Masalah')
            ->assertDontSee('nav-lock', false)
            ->assertDontSee('(wajib masuk)');
    }

    public function test_r20_halaman_berhasil_menyebut_riwayat_akun_langsung(): void
    {
        $html = view('reports.berhasil', [
            'trackingCode' => 'LC-AB12CD34',
            'trackingQr' => null,
            'menitBerlaku' => 30,
        ])->render();

        $this->assertStringContainsString('terikat akun Anda, jadi tampil langsung di', $html);
        $this->assertStringContainsString('Riwayat Saya', $html);
        $this->assertStringContainsString('tanpa perlu memasukkan kode lacak + nomor WhatsApp', $html);
        $this->assertStringContainsString('Kode lacak di atas tetap simpan', $html);
    }

    public function test_r22_badge_terbaru_hanya_bawah_48_jam(): void
    {
        $render = function (Report $report): string {
            return view('partials.report-chips', [
                'report' => $report,
                'statusLabels' => Report::statusLabels(),
            ])->render();
        };

        $baru = new Report;
        $baru->forceFill([
            'status' => Report::STATUS_BARU,
            'created_at' => now()->subHours(2),
            'is_demo' => false,
            'is_darurat' => false,
        ]);
        $this->assertStringContainsString('TERBARU', $render($baru));

        $lama = new Report;
        $lama->forceFill([
            'status' => Report::STATUS_BARU,
            'created_at' => now()->subDays(10),
            'is_demo' => false,
            'is_darurat' => false,
        ]);
        $htmlLama = $render($lama);
        $this->assertStringNotContainsString('TERBARU', $htmlLama);
        // Lencana statusnya tetap jujur: Baru Masuk.
        $this->assertStringContainsString('Baru Masuk', $htmlLama);
    }

    public function test_r21_placeholder_dan_subjudul_lebih_terbaca(): void
    {
        foreach (['css/app/13-admin.css', 'css/app.css'] as $css) {
            $isi = file_get_contents(public_path($css));
            // Placeholder field + captcha alpha 0,6 (dari 0,42).
            $this->assertSame(2, substr_count($isi, 'color: rgba(243, 234, 210, 0.6);'), $css);
            $this->assertStringNotContainsString('color: rgba(243, 234, 210, 0.42);', $isi, $css);
            // Sub-judul .lc-lock-sub alpha 0,85 (dari 0,66).
            $this->assertStringContainsString('color: rgba(247, 234, 217, 0.85);', $isi, $css);
        }
    }

    public function test_m12_dokumen_smtp_dan_r01_readme_akun_demo(): void
    {
        $smtp = file_get_contents(base_path('docs/PEMULIHAN-SMTP.md'));
        $this->assertStringContainsString('daftar, verifikasi email, kode masuk warga, dan lupa kata', $smtp);
        $this->assertStringContainsString('akun demo juri masuk tanpa', $smtp);
        $this->assertStringContainsString('bukan menonaktifkan kode warga', $smtp);
        $this->assertStringNotContainsString('tidak ada'."\n".'yang bisa masuk — termasuk Admin Utama', $smtp);

        $readme = file_get_contents(base_path('README.md'));
        $this->assertStringContainsString('Peringatan akun bersama (Hunt 22 r01/M9)', $readme);
        $this->assertStringContainsString('jangan pakai nomor WhatsApp', $readme);
        $this->assertStringContainsString('akun demo sendiri ikut', $readme);
        $this->assertStringContainsString('deploy:check` memperingatkan bila', $readme);
    }
}
