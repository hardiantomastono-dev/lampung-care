<?php

namespace Tests\Feature;

use App\Models\ReportSupport;
use App\Models\User;
use App\Services\SimpleCaptcha;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Butir 5 (usability): setiap form memberi umpan balik yang JELAS dan
 * INFORMATIF dalam Bahasa Indonesia saat gagal — menyebut kolom yang
 * salah dan cara memperbaikinya — bukan pesan generik atau halaman
 * error mentah. Test ini mengunci teks pesannya.
 *
 * Pengecualian yang disengaja (keamanan): pesan login gagal tetap
 * generik ("Email atau kata sandi salah.") supaya tidak membocorkan
 * apakah email terdaftar — dikunci test_login_email_tidak_ada_... di
 * AdminAuthTest.
 */
class PesanErrorTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    public function test_form_lapor_kosong_pesan_menyebut_kolom(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', [])
            ->assertSessionHasErrors([
                'title' => 'Judul laporan wajib diisi.',
                'description' => 'Isi laporan wajib diisi.',
                'category_id' => 'Kategori wajib dipilih.',
                'district_id' => 'Kecamatan wajib dipilih.',
                'village_id' => 'Desa wajib dipilih.',
                'address_detail' => 'Detail alamat wajib diisi.',
                'photo' => 'Foto bukti wajib diunggah.',
                'reporter_wa' => 'Nomor WhatsApp wajib diisi sebagai kunci verifikasi Riwayat Saya.',
                // CAPTCHA (OWASP #4, ZIP #34): form kosong juga wajib
                // menjawab hitungan — pesannya menyebut kolomnya.
                'captcha' => SimpleCaptcha::PESAN_WAJIB,
            ]);
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_form_lapor_judul_pendek_dan_wa_salah_format_pesan_jelas(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload([
            'title' => 'Jalan',
            'reporter_wa' => '12345',
        ]))->assertSessionHasErrors([
            'title' => 'Judul laporan minimal 10 karakter.',
            'reporter_wa' => 'Nomor WhatsApp harus format Indonesia (08xxxxxxxxxx, 62xxxxxxxxxx, atau +62xxxxxxxxxx), 10–15 digit.',
        ]);
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_form_lapor_desa_beda_kecamatan_pesan_jelas(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload([
            'district_id' => $this->district->id,
            'village_id' => $this->otherVillage->id,
        ]))
            ->assertStatus(422)
            ->assertSessionHasErrors([
                'village_id' => 'Desa yang dipilih tidak berada di kecamatan yang dipilih.',
            ]);
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_form_lapor_foto_bukan_gambar_pesan_jelas(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload([
            'photo' => \Illuminate\Http\UploadedFile::fake()->create('bukti.txt', 10, 'text/plain'),
        ]))->assertSessionHasErrors([
            'photo' => 'Foto harus berformat JPG, PNG, atau WebP.',
        ]);
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_login_kosong_pesan_bahasa_indonesia(): void
    {
        $this->post('/admin/login', [])
            ->assertSessionHasErrors([
                'email' => 'Alamat email wajib diisi.',
                'password' => 'Kata sandi wajib diisi.',
            ]);
        $this->assertGuest();
    }

    public function test_login_email_tidak_valid_pesan_jelas(): void
    {
        $this->post('/admin/login', ['email' => 'bukan-email', 'password' => 'apapun'])
            ->assertSessionHasErrors([
                'email' => 'Alamat email tidak valid. Periksa kembali penulisannya.',
            ]);
        $this->assertGuest();
    }

    public function test_admin_ubah_laporan_tanpa_status_dan_urgensi_pesan_jelas(): void
    {
        $report = $this->createReport();
        $admin = User::where('email', 'admin@lampungcare.local')->first();

        $this->actingAs($admin, 'admin')
            ->put('/admin/laporan/'.$report->id, ['status' => '', 'urgency' => ''])
            ->assertSessionHasErrors([
                'status' => 'Status wajib dipilih.',
                'urgency' => 'Tingkat urgensi wajib dipilih.',
            ]);
    }

    public function test_admin_tolak_tanpa_alasan_pesan_jelas(): void
    {
        $report = $this->createReport();
        $admin = User::where('email', 'admin@lampungcare.local')->first();

        $this->actingAs($admin, 'admin')
            ->post('/admin/laporan/'.$report->id.'/tolak', ['alasan' => ''])
            ->assertSessionHasErrors([
                'alasan' => 'Alasan penolakan wajib diisi.',
            ]);
        $this->assertSame('baru_masuk', $report->fresh()->status);
    }

    public function test_admin_buat_cerita_kosong_pesan_jelas(): void
    {
        $admin = User::where('email', 'admin@lampungcare.local')->first();

        $this->actingAs($admin, 'admin')
            ->post('/admin/cerita', [])
            ->assertSessionHasErrors([
                'title' => 'Judul cerita wajib diisi.',
                'body' => 'Isi cerita wajib diisi.',
            ]);
    }

    public function test_dukung_kedua_pesan_jelas_bukan_diam(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // R11-17: dukungan diblokir sampai laporan disetujui.
        $report = $this->createReport(['status' => 'diteruskan']);

        $pertama = $this->post('/permasalahan/'.$report->public_id.'/dukung');
        $pertama->assertSessionHas('support_success', 'Terima kasih — dukungan Anda sudah tercatat.');
        $this->assertSame(1, ReportSupport::count());

        $token = $pertama->getCookie('lc_support')->getValue();
        $this->withCookie('lc_support', $token)
            ->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');
        $this->assertSame(1, ReportSupport::count());
    }

    public function test_halaman_404_ramah_bahasa_indonesia(): void
    {
        $this->get('/halaman-yang-tidak-ada')
            ->assertNotFound()
            ->assertSee('Halaman Tidak Ditemukan')
            ->assertSee('Kembali ke Beranda');
    }

    public function test_halaman_429_ramah_bahasa_indonesia(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'salah']);
        }

        $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'salah'])
            ->assertStatus(429)
            ->assertSee('Terlalu Banyak Percobaan');
    }

    public function test_halaman_429_menampilkan_waktu_tunggu_dari_retry_after(): void
    {
        // Hunt putaran 8 #18: halaman 429 tidak boleh hardcode "satu
        // menit" — throttle login admin 5/menit membawa Retry-After
        // 60 detik, jadi halaman menampilkan "1 menit".
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'salah']);
        }

        $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'salah'])
            ->assertStatus(429)
            ->assertSee('1 menit');
    }
}
