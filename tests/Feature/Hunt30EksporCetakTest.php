<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt Putaran 30 gelombang 1 — ekspor CSV + cetak surat:
 * SEDANG 3 (B-S3/A-r02/C-r08), SEDANG 4 (C-S2), B-r15,
 * A-r09/B-r13, C-r11, C-r12.
 */
class Hunt30EksporCetakTest extends TestCase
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

    private function loginStaf(string $peran = User::PERAN_ADMIN): User
    {
        $staf = new User([
            'name' => 'Staf Hunt30 '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'hunt30-'.$peran.'-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        $this->flushSession();
        $this->actingAs($staf->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $staf->fresh();
    }

    // ---------- SEDANG 3: cakupan otorisasi per potongan ekspor ----------

    public function test_ekspor_moderator_baris_keluar_cakupan_di_tengah_stream_gugur(): void
    {
        $this->loginStaf(User::PERAN_MODERATOR);
        $tetap = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Tetap cakupan']);
        $dalamCakupan = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Berubah dalam cakupan']);
        $jadiMenunggu = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Kembali menunggu']);
        $disembunyikan = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Disembunyikan tengah stream']);
        $jadiDemo = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Jadi demo tengah stream']);

        // Snapshot id dibekukan saat POST; stream baru jalan saat
        // streamedContent() — mutasi di antaranya meniru perubahan
        // admin lain selama unduhan berjalan.
        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();

        $dalamCakupan->forceFill(['status' => Report::STATUS_SELESAI])->save();
        $jadiMenunggu->forceFill(['status' => Report::STATUS_ADMIN])->save();
        $disembunyikan->forceFill(['is_hidden' => true])->save();
        $jadiDemo->forceFill(['is_demo' => true])->save();

        $isi = (string) $respons->streamedContent();

        $this->assertStringContainsString($tetap->public_id, $isi);
        // Berubah tetapi masih di dalam cakupan Moderator: tetap
        // sekali (anti-drift snapshot tidak berubah).
        $this->assertSame(1, substr_count($isi, $dalamCakupan->public_id));
        $this->assertStringNotContainsString($jadiMenunggu->public_id, $isi);
        $this->assertStringNotContainsString($disembunyikan->public_id, $isi);
        $this->assertStringNotContainsString($jadiDemo->public_id, $isi);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'ekspor_laporan')
            ->where('detail', 'like', 'Ekspor CSV 2 baris%')->count());
    }

    public function test_ekspor_admin_default_dan_tersembunyi_cakupan_diterapkan_ulang(): void
    {
        $this->loginStaf();
        $tetap = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $jadiMenunggu = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $jadiMenunggu->forceFill(['status' => Report::STATUS_ADMIN])->save();
        $isi = (string) $respons->assertOk()->streamedContent();

        // Default Admin menjanjikan menunggu tidak ikut.
        $this->assertStringContainsString($tetap->public_id, $isi);
        $this->assertStringNotContainsString($jadiMenunggu->public_id, $isi);

        // Tab Tersembunyi (hidden=1): baris yang ditampilkan lagi di
        // tengah stream keluar cakupan tersembunyi, ikut gugur.
        $tetapTersembunyi = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'is_hidden' => true]);
        $ditampilkanLagi = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'is_hidden' => true]);

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI, 'hidden' => 1]);
        $ditampilkanLagi->forceFill(['is_hidden' => false])->save();
        $isi = (string) $respons->assertOk()->streamedContent();

        $this->assertStringContainsString($tetapTersembunyi->public_id, $isi);
        $this->assertStringNotContainsString($ditampilkanLagi->public_id, $isi);
    }

    public function test_ekspor_antrean_dan_menumpuk_cakupan_diterapkan_ulang(): void
    {
        $this->loginStaf();
        $tetapAntrean = $this->createReport(['status' => Report::STATUS_BARU]);
        $keluarAntrean = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI, 'antrean' => 1]);
        $keluarAntrean->forceFill(['status' => Report::STATUS_TERUSKAN])->save();
        $isi = (string) $respons->assertOk()->streamedContent();

        $this->assertStringContainsString($tetapAntrean->public_id, $isi);
        $this->assertStringNotContainsString($keluarAntrean->public_id, $isi);

        // Menumpuk memuat tersembunyi (SLA) — disembunyikan/
        // ditampilkan lagi di tengah stream TIDAK menggugurkan;
        // keluar status menunggu menggugurkan.
        $tetapMenumpuk = $this->createReport(['status' => Report::STATUS_ADMIN, 'is_hidden' => true]);
        $tetapMenumpuk->forceFill(['created_at' => now()->subDays(10)])->save();
        $keluarMenumpuk = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $keluarMenumpuk->forceFill(['created_at' => now()->subDays(10)])->save();

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI, 'menumpuk' => 1]);
        $tetapMenumpuk->forceFill(['is_hidden' => false])->save();
        $keluarMenumpuk->forceFill(['status' => Report::STATUS_TERUSKAN])->save();
        $isi = (string) $respons->assertOk()->streamedContent();

        $this->assertStringContainsString($tetapMenumpuk->public_id, $isi);
        $this->assertStringNotContainsString($keluarMenumpuk->public_id, $isi);
    }

    // ---------- B-r15: terpotong dari ukuran snapshot ----------

    public function test_ekspor_terpotong_tetap_tercatat_bila_baris_snapshot_terhapus_di_tengah_stream(): void
    {
        $this->loginStaf();
        $contoh = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $template = (array) DB::table('reports')->where('id', $contoh->id)->first();
        unset($template['id']);
        $sisip = [];
        // Total 5.001 baris diteruskan = snapshot batas+1.
        for ($i = 0; $i < 5000; $i++) {
            $salinan = $template;
            $salinan['public_id'] = 'h30'.str_pad((string) $i, 13, '0', STR_PAD_LEFT);
            $salinan['tracking_code'] = 'LC-H30'.str_pad((string) $i, 6, '0', STR_PAD_LEFT);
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

        DB::disableQueryLog();
        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();
        // Satu baris snapshot terhapus di tengah stream: baris data
        // terkirim tepat 5.000, tetapi hasil filter saat snapshot
        // melebihi batas — CATATAN + audit terpotong wajib tetap ada.
        DB::table('reports')->where('id', $contoh->id)->delete();
        $isi = (string) $respons->streamedContent();

        $this->assertStringContainsString('CATATAN: ekspor dibatasi 5000 baris pertama', $isi);
        // Header + 5.000 data + 1 catatan.
        $this->assertSame(5002, substr_count(trim($isi), "\n") + 1);
        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->latest('id')->first();
        $this->assertStringContainsString('Ekspor CSV 5000 baris', (string) $audit->detail);
        $this->assertStringContainsString('TERPOTONG batas 5000 baris', (string) $audit->detail);
    }

    // ---------- A-r09/B-r13: idempotensi pencatatan cetak ----------

    public function test_cetak_retry_token_sama_tidak_mencatat_dua_kali(): void
    {
        $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $token = '11111111-2222-4333-8444-555555555555';
        $url = '/admin/laporan/'.$report->id.'/surat-pengantar/cetak';

        $this->postJson($url, ['konfirmasi_cetak' => 1, 'token_percobaan_cetak' => $token])
            ->assertOk()
            ->assertJson(['ok' => true, 'cetak_ulang' => false, 'sudah_tercatat' => false]);

        // Respons pertama hilang di jaringan, admin menekan tombol
        // manual: token sama = cetakan yang sama, sukses idempoten
        // tanpa baris audit kedua.
        $this->postJson($url, ['konfirmasi_cetak' => 1, 'token_percobaan_cetak' => $token])
            ->assertOk()
            ->assertJson(['ok' => true, 'sudah_tercatat' => true]);

        $this->assertSame(1, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());
        // Token mentah tidak disimpan di audit, hanya hash-nya.
        $detail = (string) AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->value('detail');
        $this->assertStringNotContainsString($token, $detail);
        $this->assertStringContainsString('[percobaan-cetak:'.hash('sha256', $token).']', $detail);

        // Status berubah sesudah tercatat: retry token sama tetap
        // sukses idempoten, bukan 422 yang mengunci tombol manual.
        $report->forceFill(['status' => Report::STATUS_ADMIN])->save();
        $this->postJson($url, ['konfirmasi_cetak' => 1, 'token_percobaan_cetak' => $token])
            ->assertOk()
            ->assertJson(['ok' => true, 'sudah_tercatat' => true]);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());
    }

    public function test_cetak_token_baru_mencatat_lagi_dan_token_rusak_ditolak(): void
    {
        $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $lain = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $url = '/admin/laporan/'.$report->id.'/surat-pengantar/cetak';
        $token = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

        $this->postJson($url, ['konfirmasi_cetak' => 1, 'token_percobaan_cetak' => $token])
            ->assertOk()->assertJson(['ok' => true, 'cetak_ulang' => false]);

        // Dialog cetak berikutnya = token baru = cetak ulang sah.
        $this->postJson($url, ['konfirmasi_cetak' => 1, 'token_percobaan_cetak' => 'ffffffff-0000-4111-8222-333333333333'])
            ->assertOk()->assertJson(['ok' => true, 'cetak_ulang' => true, 'sudah_tercatat' => false]);
        $this->assertSame(2, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());

        // Token yang sama untuk laporan LAIN bukan duplikat laporan
        // ini — tetap tercatat untuk laporan itu.
        $this->postJson('/admin/laporan/'.$lain->id.'/surat-pengantar/cetak', [
            'konfirmasi_cetak' => 1, 'token_percobaan_cetak' => $token,
        ])->assertOk()->assertJson(['ok' => true, 'sudah_tercatat' => false]);
        $this->assertSame(3, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());

        // Token rusak: fail-closed 422, tidak ada catatan baru.
        $this->postJson($url, ['konfirmasi_cetak' => 1, 'token_percobaan_cetak' => 'rusak!'])
            ->assertStatus(422)->assertJson(['ok' => false]);
        $this->assertSame(3, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());

        // Tanpa token (klien lama): perilaku lama tetap jalan.
        $this->postJson($url, ['konfirmasi_cetak' => 1])
            ->assertOk()->assertJson(['ok' => true, 'sudah_tercatat' => false]);
        $this->assertSame(4, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());
    }

    // ---------- SEDANG 4 (C-S2) + C-r11: JS halaman surat ----------

    public function test_surat_js_verifikasi_json_ok_token_dan_jalan_pulih_batal(): void
    {
        $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->assertSee('Salah klik Batal? Catat cetakan ini')
            ->assertSee('token_percobaan_cetak', false)
            ->assertSee('data.ok !== true', false);

        $surat = file_get_contents(resource_path('views/admin/reports/surat-pengantar.blade.php'));

        // C-S2: parse JSON + tuntut ok === true SEBELUM penanda kaki
        // "cetak ulang" ditambahkan ke DOM; respons 200 HTML
        // (redirect must_change) masuk cabang gagal.
        $this->assertStringContainsString('return respons.json().catch(function () { return null; });', $surat);
        $posisiCekOk = strpos($surat, 'if (!data || data.ok !== true)');
        $posisiPenandaKaki = strpos($surat, "kaki.appendChild(document.createTextNode(' Surat ini adalah '))");
        $this->assertNotFalse($posisiCekOk);
        $this->assertNotFalse($posisiPenandaKaki);
        $this->assertLessThan($posisiPenandaKaki, $posisiCekOk);

        // A-r09/B-r13: token dibuat per dialog (mulaiPercobaanCetak
        // dari submit + beforeprint) dan dikirim pada POST; retry
        // cabang gagal mempertahankan keadaan menunggu + tombol
        // manual tanpa membuang token.
        $this->assertStringContainsString('tokenPercobaanCetak = buatTokenPercobaanCetak();', $surat);
        $this->assertStringContainsString("fd.append('token_percobaan_cetak', tokenPercobaanCetak)", $surat);
        $awalCatch = strpos($surat, '}).catch(function () {');
        $blokCatch = substr($surat, $awalCatch, strpos($surat, '});', $awalCatch) - $awalCatch);
        $this->assertStringContainsString('menungguDialogSelesai = true;', $blokCatch);
        $this->assertStringContainsString('tombolManual.hidden = false;', $blokCatch);
        $this->assertStringNotContainsString('tokenPercobaanCetak = null;', $blokCatch);

        // C-r11: cabang Batal konfirmasi menghidupkan lagi keadaan
        // menunggu + tombol manual berteks jujur (jalan pulih tanpa
        // cetak ulang), bukan mematikan keduanya.
        $awalBatal = strpos($surat, "if (!window.confirm('Apakah surat benar-benar tercetak");
        $blokBatal = substr($surat, $awalBatal, strpos($surat, 'fetch(form.action', $awalBatal) - $awalBatal);
        $this->assertStringContainsString('menungguDialogSelesai = true;', $blokBatal);
        $this->assertStringContainsString("tombolManual.textContent = 'Salah klik Batal? Catat cetakan ini';", $blokBatal);
        $this->assertStringContainsString('tombolManual.hidden = false;', $blokBatal);
    }

    // ---------- C-r12: error hapus permanen flash saja ----------

    public function test_hapus_permanen_kata_sandi_salah_flash_saja_tidak_menempel_di_form_ekspor(): void
    {
        $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'is_hidden' => true]);

        $this->from(route('admin.reports.index', ['hidden' => 1]))
            ->delete(route('admin.reports.destroy', ['report' => $report->id]), [
                'current_password' => 'salah-salah',
            ])
            ->assertRedirect(route('admin.reports.index', ['hidden' => 1]))
            ->assertSessionDoesntHaveErrors('current_password')
            ->assertSessionHas('error', 'Kata sandi salah — laporan tidak dihapus.');
        $this->assertDatabaseHas('reports', ['id' => $report->id]);

        // Render daftar sesudah redirect: pesan tampil SEKALI
        // (flash layout), bukan dobel dan bukan di form ekspor.
        $isi = (string) $this->followingRedirects()
            ->from(route('admin.reports.index', ['hidden' => 1]))
            ->delete(route('admin.reports.destroy', ['report' => $report->id]), [
                'current_password' => 'salah-lagi',
            ])->assertOk()->getContent();
        $this->assertStringContainsString('Unduh CSV', $isi);
        $this->assertSame(1, substr_count($isi, 'Kata sandi salah — laporan tidak dihapus.'));

        // Error ekspor tetap error bag current_password di form
        // ekspornya sendiri — pembedaan kedua aksi terjaga.
        $this->from(route('admin.reports.index'))
            ->post('/admin/laporan/ekspor', ['current_password' => 'salah-ekspor'])
            ->assertSessionHasErrors('current_password');

        // Halaman detail tidak lagi punya @error hapus yang mati;
        // form ekspor di daftar tetap memilikinya.
        $detail = file_get_contents(resource_path('views/admin/reports/show.blade.php'));
        $this->assertStringNotContainsString("@error('current_password')", $detail);
        $daftar = file_get_contents(resource_path('views/admin/reports/index.blade.php'));
        $this->assertStringContainsString("@error('current_password')", $daftar);
    }
}
