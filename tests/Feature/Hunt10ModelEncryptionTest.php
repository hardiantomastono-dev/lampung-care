<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoReportSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt putaran 10 — KELOMPOK 2 "Model + enkripsi":
 * H10-02 (enkripsi users.whatsapp), H10-03 (normalisasi '62'+'08'),
 * H10-07 (ciphertext reporter rusak tidak boleh 500-kan daftar
 * admin), H10-R14 (urgency keluar dari $fillable Report).
 */
class Hunt10ModelEncryptionTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    // ---------- H10-02: enkripsi users.whatsapp ----------

    public function test_users_whatsapp_tersimpan_terenkripsi_di_db(): void
    {
        $user = User::factory()->create();
        $user->whatsapp = '081234567890';
        $user->save();

        $mentah = DB::table('users')->where('id', $user->id)->first();

        // Nilai mentah di database BUKAN plaintext.
        $this->assertNotSame('081234567890', $mentah->whatsapp);
        $this->assertNotEmpty($mentah->whatsapp);

        // Tapi mendekripsi kembali ke nilai asli.
        $this->assertSame('081234567890', Crypt::decryptString($mentah->whatsapp));

        // Lewat model, nilainya terbaca normal (dekripsi otomatis).
        $this->assertSame('081234567890', User::find($user->id)->whatsapp);
    }

    public function test_users_whatsapp_null_tetap_null(): void
    {
        $user = User::factory()->create();

        $this->assertNull($user->whatsapp);

        $mentah = DB::table('users')->where('id', $user->id)->first();
        $this->assertNull($mentah->whatsapp);
    }

    public function test_users_whatsapp_perbandingan_in_memory_tetap_jalan(): void
    {
        // Jalur AuthController (requestOtp / kirim OTP) hanya
        // membandingkan in-memory via Report::normalisasiWa() — tidak
        // ada query SQL atas users.whatsapp — jadi enkripsi tidak
        // merusaknya, termasuk bentuk '62'+'08' (H10-03).
        $user = User::factory()->create();
        $user->whatsapp = '081234567890';
        $user->save();

        $user = $user->fresh();

        $this->assertSame(
            Report::normalisasiWa($user->whatsapp),
            Report::normalisasiWa('+6281234567890')
        );
        $this->assertSame(
            Report::normalisasiWa($user->whatsapp),
            Report::normalisasiWa('62081234567890')
        );
        $this->assertNotSame(
            Report::normalisasiWa($user->whatsapp),
            Report::normalisasiWa('081299988877')
        );
    }

    public function test_migrasi_backfill_whatsapp_tidak_enkripsi_ganda(): void
    {
        // Simulasi data lama: satu baris masih POLOS, satu baris
        // SUDAH terenkripsi (migrasi pernah jalan sebagian).
        $polos = User::factory()->create();
        DB::table('users')->where('id', $polos->id)->update(['whatsapp' => '081234567890']);

        $sudah = User::factory()->create();
        DB::table('users')->where('id', $sudah->id)->update([
            'whatsapp' => Crypt::encryptString('081299988877'),
        ]);

        // Jalankan backfill migrasi H10-02 DUA KALI (idempotensi).
        $migrasi = require database_path('migrations/2026_12_07_100000_encrypt_users_whatsapp.php');
        $migrasi->up();
        $migrasi->up();

        // Baris polos kini terenkripsi dan terbaca kembali.
        $mentahPolos = DB::table('users')->where('id', $polos->id)->first();
        $this->assertNotSame('081234567890', $mentahPolos->whatsapp);
        $this->assertSame('081234567890', Crypt::decryptString($mentahPolos->whatsapp));
        $this->assertSame('081234567890', User::find($polos->id)->whatsapp);

        // Baris yang sudah terenkripsi TIDAK dienkripsi 2x: sekali
        // dekripsi langsung mengembalikan plaintext, bukan ciphertext.
        $mentahSudah = DB::table('users')->where('id', $sudah->id)->first();
        $this->assertSame('081299988877', Crypt::decryptString($mentahSudah->whatsapp));
        $this->assertSame('081299988877', User::find($sudah->id)->whatsapp);
    }

    // ---------- H10-03: normalisasi '62' + '08...' ----------

    public function test_normalisasi_wa_keempat_bentuk_hash_sama(): void
    {
        // Bentuk '62'+'08...' (62081234567890) sebelumnya pecah
        // menjadi '0081234567890' dengan hash berbeda.
        $this->assertSame('081234567890', Report::normalisasiWa('081234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('6281234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('+6281234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('62081234567890'));

        $hash = Report::hashWa('081234567890');
        $this->assertSame($hash, Report::hashWa('6281234567890'));
        $this->assertSame($hash, Report::hashWa('+6281234567890'));
        $this->assertSame($hash, Report::hashWa('62081234567890'));

        // Nomor lain tetap berbeda.
        $this->assertNotSame($hash, Report::hashWa('081299988877'));
        $this->assertNotSame($hash, Report::hashWa('62081299988877'));
    }

    public function test_batas_harian_wa_bentuk_62_08_ikut_terhitung(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // 5 laporan dengan WA '081234567890' (batas harian per WA = 5).
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Jalan rusak parah laporan ke-{$i}",
                'reporter_wa' => '081234567890',
            ]))->assertStatus(302);
        }

        $this->assertSame(5, Report::count());

        // Nomor SAMA dalam bentuk '62'+'08...' ikut kena batas (429),
        // bukan lolos sebagai nomor baru.
        $this->post('/lapor', $this->validPayload([
            'title' => 'Jalan rusak parah laporan 6208',
            'reporter_wa' => '62081234567890',
        ]))->assertStatus(429);

        $this->assertSame(5, Report::count());

        // WA yang benar-benar lain masih bisa melapor.
        $this->post('/lapor', $this->validPayload([
            'title' => 'Jalan rusak parah laporan WA lain',
            'reporter_wa' => '081299988877',
        ]))->assertStatus(302);

        $this->assertSame(6, Report::count());
    }

    // ---------- H10-07: ciphertext reporter rusak ----------

    public function test_baris_reporter_rusak_tidak_melempar_dan_tampil_kosong(): void
    {
        $report = $this->createReport([
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
        ]);

        $hashSebelum = Report::hashWa('081234567890');
        $this->assertSame($hashSebelum, $report->reporter_wa_hash);

        // Rusak ciphertext langsung di DB (simulasi data korup /
        // APP_KEY berubah).
        DB::table('reports')->where('id', $report->id)->update([
            'reporter_name' => 'bukan-ciphertext-valid',
            'reporter_wa' => 'juga-bukan-ciphertext-valid',
        ]);

        $rusak = $report->fresh();

        // Akses TIDAK throw; nilai korup tampil sebagai kosong.
        $this->assertNull($rusak->reporter_name);
        $this->assertNull($rusak->reporter_wa);
        $this->assertSame('—', $rusak->waTersamar());
        $this->assertSame('', $rusak->waMeUrl());

        // Menyimpan ulang baris korup (mis. admin ubah status) TIDAK
        // menghapus hash WA lama (hook saving mempertahankannya).
        $rusak->status = 'selesai';
        $rusak->save();

        $mentah = DB::table('reports')->where('id', $report->id)->first();
        $this->assertSame($hashSebelum, $mentah->reporter_wa_hash);
    }

    public function test_daftar_admin_tetap_render_dengan_baris_reporter_rusak(): void
    {
        $this->seed([AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);

        $baik = $this->createReport(['title' => 'Laporan Baik-Baik Saja']);
        $rusak = $this->createReport(['title' => 'Laporan Baris Rusak']);

        DB::table('reports')->where('id', $rusak->id)->update([
            'reporter_name' => 'bukan-ciphertext-valid',
            'reporter_wa' => 'juga-bukan-ciphertext-valid',
        ]);

        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');

        // Semua daftar admin yang merender reporter_name / waTersamar
        // tetap 200 meski ada baris korup — dan ciphertext rusak
        // tidak bocor ke layar.
        $this->get('/admin')->assertOk()->assertDontSee('bukan-ciphertext-valid');
        $this->get('/admin/laporan')->assertOk()->assertDontSee('bukan-ciphertext-valid');
        $this->get('/admin/laporan/hari-ini')->assertOk();
        $this->get('/admin/laporan/'.$rusak->id)->assertOk()
            ->assertDontSee('bukan-ciphertext-valid')
            ->assertDontSee('juga-bukan-ciphertext-valid');

        // Baris yang sehat tetap tampil normal di halaman yang sama.
        $this->get('/admin/laporan/'.$baik->id)->assertOk()->assertSee('Budi Santoso');
    }

    // ---------- H10-R14: urgency keluar dari $fillable ----------

    public function test_urgency_tidak_bisa_mass_assignment_tapi_bisa_assignment_langsung(): void
    {
        $this->assertNotContains('urgency', (new Report)->getFillable());

        // Mass assignment urgency DIABAIKAN (diam-diam dibuang).
        $report = Report::create([
            'title' => 'Jalan rusak parah di depan balai desa',
            'description' => 'Jalan di depan balai desa rusak parah dan membahayakan warga yang melintas setiap hari.',
            'category_id' => $this->category->id,
            'district_id' => $this->district->id,
            'village_id' => $this->village->id,
            'address_detail' => 'RT 03 RW 01, dekat balai desa',
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
            'urgency' => 'tinggi',
        ]);

        $this->assertNull($report->fresh()->urgency);

        // Jalur tepercaya (assignment langsung) tetap bisa menulisnya.
        $report->urgency = 'tinggi';
        $report->save();

        $this->assertSame('tinggi', $report->fresh()->urgency);
    }

    public function test_seeder_demo_tetap_menyimpan_urgency(): void
    {
        $this->seed([DemoReportSeeder::class]);

        $demo = Report::where('is_demo', true)->get();
        $this->assertNotEmpty($demo);

        // Seeder menulis urgency lewat assignment langsung (H10-R14),
        // jadi semua laporan demo tetap punya urgensi valid.
        foreach ($demo as $report) {
            $this->assertContains($report->urgency, ['rendah', 'sedang', 'tinggi']);
        }
    }
}
