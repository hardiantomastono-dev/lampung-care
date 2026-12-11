<?php

namespace Tests\Feature;

use App\Models\Pengumuman;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ZIP #134 — 4 laporan user 11 Des 07:30–07:38:
 * 1) Kata sandi Masuk warga masih terisi otomatis + nilainya terlihat
 *    terang, padahal #133 mengklaim autofill mati di 22 kolom.
 *    Akar: browser SENGAJA mengabaikan autocomplete="off" pada kolom
 *    kredensial; yang dipatuhi adalah "new-password". Nilai terang =
 *    type sempat jadi "text" (tombol mata) lalu dipulihkan bfcache.
 *    Perbaikan: new-password di semua kolom + guard JS (type=password,
 *    nilai kosong, readonly sampai fokus, ulang saat pageshow).
 *    Penegasan user 07:38: ketik MANUAL saja, tapi prompt "Simpan
 *    kata sandi?" Chrome tetap boleh muncul dan pengguna yang pencet
 *    (readonly lepas saat fokus, submit normal).
 * 2) Checkbox Aktif di Buat Pengumuman tumpang tindih dengan teks.
 * 3) Tombol X di Kelola Pengumuman membingungkan (ganti Hapus) dan
 *    letaknya jatuh ke bawah (tidak sebaris).
 * 4) Penjelasan peran di Kelola Admin menumpuk panjang di atas tabel
 *    (pindah ke halaman khusus Panduan Peran).
 */
class Zip134PerbaikanTest extends TestCase
{
    use RefreshDatabase;

    /** Nilai env asli, disimpan per kunci (pola AdminSeederEmailTest). */
    private array $envAsli = [];

    protected function tearDown(): void
    {
        $this->kembalikanEnv('ADMIN_PASSWORD');

        parent::tearDown();
    }

    private function setEnv(string $key, ?string $value): void
    {
        if (! array_key_exists($key, $this->envAsli)) {
            $this->envAsli[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
        }

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        } else {
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        }
    }

    private function kembalikanEnv(string $key): void
    {
        if (! array_key_exists($key, $this->envAsli)) {
            return;
        }

        $lama = $this->envAsli[$key];
        if ($lama['env'] === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $lama['env'];
        }
        if ($lama['server'] === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $lama['server'];
        }
        if ($lama['getenv'] === false) {
            putenv($key);
        } else {
            putenv($key.'='.$lama['getenv']);
        }
        unset($this->envAsli[$key]);
    }

    private function masukSebagaiAdminUtama(): User
    {
        $this->setEnv('ADMIN_PASSWORD', 'Kuat-Sekali-99!');
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->actingAs($admin, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin;
    }

    public function test_masuk_warga_kata_sandi_new_password_dan_kosong(): void
    {
        $this->get('/masuk')
            ->assertOk()
            ->assertSee('id="loginPassword" name="password" required autocomplete="new-password"', false)
            ->assertDontSee('id="loginPassword" name="password" required autocomplete="off"', false)
            ->assertDontSee('autocomplete="current-password"', false);

        $this->get('/daftar')
            ->assertOk()
            ->assertSee('id="regPassword" name="password" required minlength="12" autocomplete="new-password"', false)
            ->assertSee('id="regPasswordConfirmation" name="password_confirmation" required autocomplete="new-password"', false);
    }

    public function test_masuk_admin_kata_sandi_new_password(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('id="password" name="password" required autocomplete="new-password"', false)
            ->assertDontSee('id="password" name="password" required autocomplete="off"', false)
            ->assertDontSee('autocomplete="current-password"', false);
    }

    public function test_semua_kolom_kata_sandi_new_password(): void
    {
        $jumlah = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views'))
        );
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            foreach (explode("\n", file_get_contents($file->getPathname())) as $baris) {
                if (! str_contains($baris, 'type="password"')) {
                    continue;
                }
                $jumlah++;
                $this->assertStringContainsString(
                    'autocomplete="new-password"',
                    $baris,
                    'Kolom kata sandi tanpa new-password: '.$file->getPathname()
                );
                $this->assertStringNotContainsString('autocomplete="off"', $baris);
                $this->assertStringNotContainsString('autocomplete="current-password"', $baris);
                // Kolom kata sandi tidak boleh membawa nilai (terisi/terlihat).
                $this->assertDoesNotMatchRegularExpression(
                    '/type="password"[^>]*value="/',
                    $baris
                );
            }
        }
        // 22 kolom (hitungan ZIP #133) — guard supaya pemindaian di atas
        // tidak lolos diam-diam bila tidak menemukan apa-apa.
        $this->assertSame(22, $jumlah);
    }

    public function test_js_kunci_kata_sandi_ada_di_tiga_bundle(): void
    {
        $auth = file_get_contents(public_path('js/auth-panel.js'));
        $admin = file_get_contents(public_path('js/admin.js'));
        $app = file_get_contents(public_path('js/app.js'));

        foreach (['auth-panel.js' => $auth, 'admin.js' => $admin, 'app.js' => $app] as $nama => $js) {
            $this->assertStringContainsString('new-password', $js, $nama);
            $this->assertStringContainsString('readonly', $js, $nama);
            $this->assertStringContainsString('pageshow', $js, $nama);
            $this->assertStringContainsString("type = 'password'", $js, $nama);
            $this->assertStringContainsString("value = ''", $js, $nama);
        }

        // Guard-nya bernama dan dipanggil; admin.js mengunci juga kolom
        // yang dimuat belakangan lewat fetch (drawer detail).
        $this->assertStringContainsString('kunciKolomKataSandi', $auth);
        $this->assertStringContainsString('kunciKolomKataSandi', $admin);
        $this->assertStringContainsString('MutationObserver', $admin);
        $this->assertStringContainsString('initKunciKataSandi', $app);
        // Kolom yang sempat dibuka matanya (type="text") tetap terkunci
        // saat kembali lewat bfcache — penanda data-lc-kunci.
        $this->assertStringContainsString('data-lc-kunci', $auth);
        $this->assertStringContainsString('data-lc-kunci', $admin);
    }

    public function test_checkbox_aktif_reset_total(): void
    {
        $partial = file_get_contents(public_path('css/app/12-fitur.css'));
        $bundle = file_get_contents(public_path('css/app.css'));

        // Selektor LEBIH spesifik dari .form-field input supaya menang
        // apa pun urutan bundle-nya; reset total gaya kolom-teks.
        $this->assertStringContainsString('.form-field--check input[type="checkbox"]', $partial);
        $this->assertStringContainsString('width: 20px', $partial);
        $this->assertStringContainsString('min-height: 0', $partial);
        $this->assertStringContainsString('padding: 0', $partial);
        $this->assertStringContainsString('accent-color: #2b5a3c', $partial);
        $this->assertStringContainsString('.form-field--check input[type="checkbox"]', $bundle);
    }

    public function test_buat_pengumuman_checkbox_tampil(): void
    {
        $this->masukSebagaiAdminUtama();

        $this->get('/admin/pengumuman/buat')
            ->assertOk()
            ->assertSee('form-field form-field--check', false)
            ->assertSee('id="is_active"', false)
            ->assertSee('Aktif — tampil di beranda', false);
    }

    public function test_kelola_pengumuman_tombol_hapus_dan_sebaris(): void
    {
        $this->masukSebagaiAdminUtama();
        Pengumuman::create([
            'title' => 'Gotong Royong Bersih Desa',
            'body' => 'Isi pengumuman.',
            'is_active' => true,
        ]);

        $this->get('/admin/pengumuman')
            ->assertOk()
            ->assertSee('admin-actions admin-actions--pengumuman', false)
            // Tombol Hapus yang jelas (bukan X saja), merah.
            ->assertSee('class="btn btn-danger btn-sm"', false)
            ->assertSee('>Hapus</button>', false)
            ->assertDontSee('lc-report-hide-btn', false)
            // Konfirmasi kata sandi + dialog tetap ada.
            ->assertSee('hapus-pengumuman-password-', false)
            ->assertSee('autocomplete="new-password" placeholder="Kata sandi"', false)
            ->assertSee('data-confirm="Hapus pengumuman', false);

        // CSS sebaris: jangan membungkus + kolom kata sandi 150px.
        $partial = file_get_contents(public_path('css/app/13-admin.css'));
        $bundle = file_get_contents(public_path('css/app.css'));
        $this->assertStringContainsString('.admin-actions--pengumuman{flex-wrap:nowrap}', $partial);
        $this->assertStringContainsString('.admin-actions--pengumuman .pw-wrap--inline{flex:none;width:150px}', $partial);
        $this->assertStringContainsString('.admin-actions--pengumuman{flex-wrap:nowrap}', $bundle);
    }

    public function test_panduan_peran_halaman_khusus(): void
    {
        $this->masukSebagaiAdminUtama();

        // Kelola Admin: tinggal satu baris + tautan, tanpa tumpukan
        // daftar peran di atas tabel.
        $this->get('/admin/kelola-admin')
            ->assertOk()
            ->assertSee('lihat Panduan Peran', false)
            ->assertSee('/admin/kelola-admin/panduan-peran', false)
            ->assertDontSee('lc-peran-ringkas', false);

        // Halaman khusus: teks singkat padat jelas per peran.
        $this->get('/admin/kelola-admin/panduan-peran')
            ->assertOk()
            ->assertSee('Panduan Peran', false)
            ->assertSee('Admin Utama', false)
            ->assertSee('akses penuh, satu-satunya yang bisa Kelola Admin', false)
            ->assertSee('Moderator', false)
            ->assertSee('Petugas Lapangan', false)
            ->assertSee('Pengamat', false)
            ->assertSee('hanya melihat, termasuk Riwayat Audit', false)
            ->assertSee('Semua peran bisa mengubah profilnya sendiri di Pengaturan', false)
            ->assertSee('Kembali ke Kelola Admin', false);
    }

    public function test_panduan_peran_hanya_admin_utama(): void
    {
        $this->masukSebagaiAdminUtama();
        $pengamat = User::factory()->create();
        $pengamat->forceFill([
            'role' => 'admin',
            'peran' => User::PERAN_PENGAMAT,
            'is_super_admin' => false,
            'email_verified_at' => now(),
            'must_change_password' => false,
        ])->save();
        $this->actingAs($pengamat, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        $this->get('/admin/kelola-admin/panduan-peran')->assertForbidden();
        $this->get('/admin/kelola-admin')->assertForbidden();
    }
}
