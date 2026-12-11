<?php

namespace Tests\Unit;

use App\Services\SimpleCaptcha;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * CAPTCHA hitung-hitungan (OWASP #5, ZIP #34): format soal bervariasi
 * (digit-simbol / kata-kata / campuran), jawaban selalu angka 1–18
 * yang hanya tersimpan sebagai hash bcrypt sekali pakai (TTL 10
 * menit), dan pastikan() memakai kembali soal yang belum kedaluwarsa
 * — itu throttle sisi GET-nya.
 */
class SimpleCaptchaTest extends TestCase
{
    private function permintaanDenganSesi(): Request
    {
        $request = Request::create('/masuk', 'GET');
        $store = app('session')->driver();
        $store->start();
        $request->setLaravelSession($store);

        return $request;
    }

    /** Bentuk soal dari operandnya: digit-simbol / kata-kata / campuran. */
    private function bentukSoal(string $soal): string
    {
        $token = preg_split('/\s+/u', $soal);
        $angka = fn (string $t): bool => is_numeric($t);

        if ($angka($token[0]) && $angka($token[2])) {
            return 'digit-simbol';
        }

        if (! $angka($token[0]) && ! $angka($token[2])) {
            return 'kata-kata';
        }

        return 'campuran';
    }

    public function test_soal_puluhan_satuan_dari_50_soal(): void
    {
        $soalUnik = [];
        $operator = [];

        for ($i = 0; $i < 800; $i++) {
            $request = $this->permintaanDenganSesi();
            $soal = SimpleCaptcha::buatBaru($request, 'uji');
            $this->assertMatchesRegularExpression('/^\d{2} [+−] \d$/u', $soal);
            $soalUnik[$soal] = true;
            $operator[preg_split('/\s+/u', $soal)[1]] = true;
        }

        // Pool 50 soal: 25 pertambahan + 25 pengurangan.
        $this->assertCount(50, $soalUnik);
        $this->assertArrayHasKey('+', $operator);
        $this->assertArrayHasKey('−', $operator);
    }

    public function test_pastikan_memakai_kembali_soal_yang_belum_kedaluwarsa(): void
    {
        $request = $this->permintaanDenganSesi();

        $pertama = SimpleCaptcha::pastikan($request, 'uji');

        // GET berulang TIDAK membuat soal baru (throttle sisi GET).
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($pertama, SimpleCaptcha::pastikan($request, 'uji'));
        }

        // Soal yang sama dipakai kembali — hash-nya cocok dengan jawaban.
        $this->assertTrue(Hash::check(
            (string) $this->hitungJawabanCaptcha($pertama),
            $request->session()->get('captcha_hash:uji')
        ));
    }

    public function test_periksa_menerima_jawaban_benar(): void
    {
        $request = $this->permintaanDenganSesi();
        $soal = SimpleCaptcha::buatBaru($request, 'uji');

        $request->merge(['captcha' => (string) $this->hitungJawabanCaptcha($soal)]);

        $this->assertTrue(SimpleCaptcha::periksa($request, 'uji'));
    }

    public function test_periksa_sekali_pakai_dan_menolak_jawaban_salah(): void
    {
        $request = $this->permintaanDenganSesi();
        $soal = SimpleCaptcha::buatBaru($request, 'uji');
        $jawaban = $this->hitungJawabanCaptcha($soal);

        $request->merge(['captcha' => (string) ($jawaban + 1)]);
        $this->assertFalse(SimpleCaptcha::periksa($request, 'uji'));

        // Sesudah diperiksa (salah), tantangan sudah dihapus — jawaban
        // benar pun tidak bisa dipakai lagi.
        $request->merge(['captcha' => (string) $jawaban]);
        $this->assertFalse(SimpleCaptcha::periksa($request, 'uji'));
    }

    public function test_periksa_menerima_jawaban_dengan_nol_di_depan(): void
    {
        // Temuan hunt #32: soal yang jawabannya 7, pengguna mengetik
        // "07" — pola klien [0-9]+ mengizinkannya, jadi jawaban
        // dibandingkan sebagai bilangan.
        $request = $this->permintaanDenganSesi();
        $jawaban = null;

        $soal = SimpleCaptcha::buatBaru($request, 'uji');
        $jawaban = $this->hitungJawabanCaptcha($soal);

        $request->merge(['captcha' => '0'.$jawaban]);
        $this->assertTrue(SimpleCaptcha::periksa($request, 'uji'));
    }

    public function test_periksa_dengan_pesan_membedakan_kedaluwarsa_dan_salah(): void
    {
        // Temuan hunt #32: soal kedaluwarsa memakai pesan
        // PESAN_KEDALUWARSA, jawaban salah PESAN_SALAH.
        $request = $this->permintaanDenganSesi();
        $soal = SimpleCaptcha::buatBaru($request, 'uji');
        $jawaban = $this->hitungJawabanCaptcha($soal);

        // Kedaluwarsa: jawaban benar sekalipun ditolak dengan pesan
        // kedaluwarsa.
        $request->session()->put('captcha_kadaluarsa:uji', now()->subMinute()->timestamp);
        $request->merge(['captcha' => (string) $jawaban]);
        $this->assertSame(SimpleCaptcha::PESAN_KEDALUWARSA, SimpleCaptcha::periksaDenganPesan($request, 'uji'));

        // Salah: soal masih berlaku, jawaban salah.
        $request = $this->permintaanDenganSesi();
        $soal = SimpleCaptcha::buatBaru($request, 'uji');
        $jawaban = $this->hitungJawabanCaptcha($soal);

        $request->merge(['captcha' => (string) ($jawaban + 1)]);
        $this->assertSame(SimpleCaptcha::PESAN_SALAH, SimpleCaptcha::periksaDenganPesan($request, 'uji'));

        // Benar: tidak ada pesan (null).
        $request = $this->permintaanDenganSesi();
        $soal = SimpleCaptcha::buatBaru($request, 'uji');
        $jawaban = $this->hitungJawabanCaptcha($soal);

        $request->merge(['captcha' => (string) $jawaban]);
        $this->assertNull(SimpleCaptcha::periksaDenganPesan($request, 'uji'));
    }
}
