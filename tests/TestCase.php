<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // H20-r06: foto laporan ditulis ke disk privat 'foto' —
        // fake-kan selalu supaya upload di tes tidak menulis file
        // nyata ke storage/app/private/foto. Tes yang butuh disk
        // 'public' tetap mem-fake-nya sendiri seperti sebelumnya.
        \Illuminate\Support\Facades\Storage::fake('foto');
    }

    /**
     * Seed + wajib-ganti kata sandi: AdminSeeder menyetel flag
     * per-user must_change_password (H20-r03, flag global lama
     * dipensiunkan) setiap kali membuat akun admin BARU — di tes
     * (DB segar tiap tes) itu berarti SETIAP tes yang seed admin
     * langsung kena redirect dan tidak bisa memakai dasbor.
     * Kontrak lama suite: admin hasil seed langsung bisa dipakai;
     * flag hanya aktif bila tes menyetelnya eksplisit. Jadi
     * sesudah seed, flag per-user admin dibersihkan.
     */
    public function seed($class = 'Database\\Seeders\\DatabaseSeeder')
    {
        parent::seed($class);

        try {
            User::where('role', 'admin')->update(['must_change_password' => false]);
        } catch (\Illuminate\Database\QueryException) {
            // Tabel users belum ada — tidak ada flag untuk dibersihkan.
        }

        return $this;
    }

    /**
     * ZIP #104: seluruh website wajib masuk/daftar dulu — tes
     * halaman publik masuk sebagai warga terverifikasi lebih dulu.
     */
    protected function masukSebagaiWarga(): User
    {
        $warga = User::factory()->create();
        $this->actingAs($warga);

        return $warga;
    }

    /**
     * ZIP #104: selesaikan langkah kode masuk sesudah POST kata
     * sandi benar. Wajib Mail::fake() SEBELUM POST login supaya
     * kode terkirim bisa ditangkap di sini.
     */
    protected function selesaikanKodeMasuk(): \Illuminate\Testing\TestResponse
    {
        $kode = null;
        \Illuminate\Support\Facades\Mail::assertSent(
            \App\Mail\LoginVerificationCodeMail::class,
            function ($mail) use (&$kode) {
                $kode = $mail->kode;

                return true;
            }
        );
        return $this->post('/masuk/kode', ['kode' => $kode]);
    }

    /**
     * ZIP #104: bila respons POST kata sandi mengarah ke langkah
     * kode masuk, selesaikan kodenya dan kembalikan respons akhir;
     * bila tidak (gagal/lockout), kembalikan respons apa adanya.
     * Wajib Mail::fake() sebelum POST login.
     */
    protected function selesaikanBilaKodeMasuk(\Illuminate\Testing\TestResponse $respons): \Illuminate\Testing\TestResponse
    {
        if (str_contains((string) $respons->headers->get('Location', ''), '/masuk/kode')) {
            return $this->selesaikanKodeMasuk();
        }

        return $respons;
    }

    /**
     * Jawaban CAPTCHA hitung-hitungan server-side (A33, 2026-12-06;
     * format soal bervariasi sejak ZIP #34 — OWASP #5) untuk form di
     * $formUrl ('/masuk', '/daftar', '/lupa-kata-sandi', '/riwayat').
     *
     * GET halaman form dulu (soal dibuat/disegarkan di sana), baca soal
     * dari HTML respons, hitung jawabannya. Sekali pakai: panggil tepat
     * sebelum POST, karena tantangan dihapus sesudah diperiksa.
     *
     * Format soal (SimpleCaptcha::buatBaru) — semuanya diterima:
     *  - digit + simbol: "Berapa 7 + 5 ?" / "Berapa 9 − 4 ?"
     *    (tanda kurangnya U+2212);
     *  - kata + kata: "Berapa tujuh tambah lima ?" /
     *    "Berapa sembilan kurang empat ?";
     *  - campuran: "Berapa 7 ditambah lima ?" /
     *    "Berapa sembilan dikurangi 4 ?".
     *
     * $formId membatasi pencarian ke dalam <form id="...">…</form>
     * tertentu — halaman /daftar memuat DUA soal (panel masuk kunci
     * 'masuk' + panel daftar kunci 'daftar'), jadi untuk POST /daftar
     * pakai captchaJawaban('/daftar', 'registerForm').
     */
    protected function captchaJawaban(string $formUrl, ?string $formId = null): string
    {
        // Soal kini gambar (ZIP #132), tidak ada teks soal di HTML.
        // Tes membaca soal dari session, kunci sesuai form-nya.
        $this->get($formUrl)->assertOk();
        $kunci = match (true) {
            $formId === 'registerForm' => 'daftar',
            str_contains($formUrl, '/admin/login') => 'admin-masuk',
            str_contains($formUrl, '/lupa-kata-sandi') => 'otp',
            str_contains($formUrl, '/lapor') => 'lapor',
            str_contains($formUrl, '/riwayat') => 'riwayat',
            default => 'masuk',
        };
        $soal = session('captcha_soal:'.$kunci);
        $this->assertIsString($soal, "Soal captcha tidak ditemukan di {$formUrl}.");

        return (string) $this->hitungJawabanCaptcha(trim($soal));
    }

    /**
     * Hitung jawaban dari teks soal captcha ("7 + 5", "9 − 4",
     * "tujuh tambah lima", "7 ditambah lima", ...). Dipakai
     * captchaJawaban() di atas dan test unit SimpleCaptcha.
     */
    protected function hitungJawabanCaptcha(string $soal): int
    {
        $kata = [
            'dua' => 2,
            'tiga' => 3,
            'empat' => 4,
            'lima' => 5,
            'enam' => 6,
            'tujuh' => 7,
            'delapan' => 8,
            'sembilan' => 9,
        ];

        $token = preg_split('/\s+/u', mb_strtolower($soal));
        $this->assertCount(3, $token, "Format soal captcha tidak dikenal: {$soal}");

        $operand = fn (string $t): int => is_numeric($t) ? (int) $t : ($kata[$t] ?? -1);

        $a = $operand($token[0]);
        $b = $operand($token[2]);
        $this->assertGreaterThanOrEqual(0, $a, "Operand captcha tidak dikenal: {$token[0]}");
        $this->assertGreaterThanOrEqual(0, $b, "Operand captcha tidak dikenal: {$token[2]}");

        return match ($token[1]) {
            '+', 'tambah', 'ditambah' => $a + $b,
            '−', '-', 'kurang', 'dikurangi' => $a - $b,
            default => $this->fail("Operator captcha tidak dikenal: {$token[1]}"),
        };
    }
}
