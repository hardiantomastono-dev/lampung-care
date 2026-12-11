<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** CAPTCHA hitungan server-side: soal format acak, jawaban hanya hash bcrypt di
 * session, sekali pakai, 10 menit, per form. Hanya yang lolos captcha mengisi
 * penghitung lockout. */
class SimpleCaptcha
{
    /** Masa berlaku satu tantangan (detik). */
    private const TTL_SECONDS = 600; // 10 menit

    /** Pesan bila jawaban salah / tantangan kedaluwarsa. */
    public const PESAN_SALAH = 'Jawaban hitungan salah. Coba lagi.';

    /** Pesan bila soal sudah kedaluwarsa — dibedakan dari jawaban salah: pengguna
     * yang menjawab soal lama dengan jawaban benar harus tahu soalnya yang
     * kedaluwarsa, bukan jawabannya yang salah. */
    public const PESAN_KEDALUWARSA = 'Soal sudah kedaluwarsa, soal baru ditampilkan.';

    /** Pesan bila field captcha kosong. */
    public const PESAN_WAJIB = 'Jawaban hitungan wajib diisi.';

    /** Kembalikan soal yang masih berlaku untuk form ini, atau buat tantangan baru
     * bila belum ada / sudah kedaluwarsa. */
    public static function pastikan(Request $request, string $kunci): string
    {
        $sesi = $request->session();
        $soal = $sesi->get('captcha_soal:'.$kunci);
        $kadaluarsa = (int) $sesi->get('captcha_kadaluarsa:'.$kunci, 0);

        if (is_string($soal) && $soal !== ''
            && $kadaluarsa > now()->timestamp
            && $sesi->has('captcha_hash:'.$kunci)
        ) {
            return $soal;
        }

        return self::buatBaru($request, $kunci);
    }

    /** Buat tantangan baru (soal + hash jawaban + kedaluwarsa) dan simpan di
     * session. Mengembalikan teks soal untuk ditampilkan. */
    public static function buatBaru(Request $request, string $kunci): string
    {
        // 50 soal puluhan sama satuan (mis. 50 − 7), 25 pertambahan + 25 pengurangan (permintaan user 10 Des 21:40),
        // dipilih acak, tidak mengulang soal sebelumnya di form ini.
        $pool = [[15, '+', 5], [16, '−', 9], [19, '+', 7], [20, '+', 2], [20, '+', 6], [21, '+', 3], [21, '−', 3], [24, '−', 9], [25, '+', 9], [28, '+', 2], [28, '+', 5], [28, '−', 8], [29, '−', 7], [31, '+', 7], [31, '−', 2], [32, '−', 4], [32, '−', 7], [32, '−', 8], [33, '+', 2], [33, '+', 8], [34, '−', 5], [34, '−', 6], [36, '−', 4], [37, '+', 9], [38, '−', 6], [43, '+', 9], [43, '−', 3], [44, '+', 7], [45, '−', 2], [46, '+', 9], [46, '−', 5], [51, '+', 3], [54, '+', 5], [56, '+', 8], [57, '+', 3], [58, '+', 3], [59, '+', 8], [64, '+', 2], [64, '+', 4], [64, '−', 8], [69, '+', 6], [73, '+', 5], [73, '−', 3], [75, '−', 7], [75, '−', 8], [76, '−', 5], [79, '−', 3], [80, '−', 9], [81, '−', 6], [83, '−', 2]];
        $sebelumnya = $request->session()->get('captcha_soal:'.$kunci);
        do {
            [$a, $op, $b] = $pool[random_int(0, count($pool) - 1)];
            $soal = "{$a} {$op} {$b}";
        } while ($soal === $sebelumnya);
        $jawaban = $op === '+' ? $a + $b : $a - $b;

        $sesi = $request->session();
        $sesi->put('captcha_soal:'.$kunci, $soal);
        // HANYA HASH yang disimpan — jawaban polos tidak pernah
        // ditulis ke session (dan tidak pernah ke log/database).
        $sesi->put('captcha_hash:'.$kunci, Hash::make((string) $jawaban));
        $sesi->put('captcha_kadaluarsa:'.$kunci, now()->addSeconds(self::TTL_SECONDS)->timestamp);

        return $soal;
    }

    /** Gambar soal: latar gelap, angka berwarna, garis pengganggu.
     * Data URI PNG; teks soal tidak ditulis di HTML. */
    public static function gambar(string $soal): string
    {
        $teks = str_replace('−', '-', $soal).' = ?';
        $w = 300;
        $h = 88;
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 22, 48, 31));
        // Siger samar ciri Lampung Care di latar (garis emas tipis).
        $siger = imagecolorallocatealpha($img, 201, 162, 39, 95);
        $titik = [205, 62, 218, 30, 232, 52, 243, 22, 255, 48, 267, 22, 278, 52, 290, 30, 296, 62];
        for ($i = 0; $i + 3 < count($titik); $i += 2) {
            imageline($img, $titik[$i], $titik[$i + 1], $titik[$i + 2], $titik[$i + 3], $siger);
        }
        imageline($img, 205, 62, 296, 62, $siger);
        imageline($img, 205, 68, 296, 68, $siger);
        for ($i = 0; $i < 7; $i++) {
            $c = imagecolorallocate($img, random_int(90, 170), random_int(110, 160), random_int(40, 90));
            imageline($img, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $c);
        }
        for ($i = 0; $i < 220; $i++) {
            $c = imagecolorallocate($img, random_int(120, 200), random_int(140, 190), random_int(60, 110));
            imagesetpixel($img, random_int(0, $w - 1), random_int(0, $h - 1), $c);
        }
        $warna = [[255, 209, 102], [140, 230, 170], [255, 255, 255], [150, 200, 255], [255, 170, 150]];
        // Tiap huruf digambar kecil lalu diperbesar 3x supaya besar jelas.
        $x = 22;
        foreach (str_split($teks) as $i => $huruf) {
            if ($huruf !== ' ') {
                [$r, $g, $b] = $warna[$i % count($warna)];
                $kecil = imagecreatetruecolor(10, 16);
                imagecolortransparent($kecil, imagecolorallocate($kecil, 0, 0, 0));
                imagechar($kecil, 5, 0, 0, $huruf, imagecolorallocate($kecil, $r, $g, $b));
                imagecopyresized($img, $kecil, $x, 22 + random_int(-7, 7), 0, 0, 30, 48, 10, 16);
                imagedestroy($kecil);
            }
            $x += $huruf === ' ' ? 16 : 27;
        }
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        imagedestroy($img);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    /** Periksa jawaban dari input 'captcha'. Mengembalikan true bila benar dan masih
     * berlaku. Tantangan SELALU dihapus sesudah diperiksa (sekali pakai). */
    public static function periksa(Request $request, string $kunci): bool
    {
        return self::periksaDenganPesan($request, $kunci) === null;
    }

    /** Seperti periksa(), tapi mengembalikan pesan kegagalan yang tepat untuk
     * ditampilkan — null bila jawaban benar dan masih berlaku, PESAN_KEDALUWARSA
     * bila soal sudah kedaluwarsa. */
    public static function periksaDenganPesan(Request $request, string $kunci): ?string
    {
        $sesi = $request->session();
        $hash = $sesi->get('captcha_hash:'.$kunci);
        $kadaluarsa = (int) $sesi->get('captcha_kadaluarsa:'.$kunci, 0);
        $jawaban = trim((string) $request->input('captcha', ''));

        // Sekali pakai: hapus dulu, apa pun hasilnya.
        $sesi->forget([
            'captcha_soal:'.$kunci,
            'captcha_hash:'.$kunci,
            'captcha_kadaluarsa:'.$kunci,
        ]);

        // Tidak ada tantangan / sudah lewat 10 menit: soalnya yang
        // kedaluwarsa — bukan jawabannya yang salah.
        if (! is_string($hash) || $hash === ''
            || $kadaluarsa <= now()->timestamp
        ) {
            return self::PESAN_KEDALUWARSA;
        }

        if ($jawaban === '') {
            return self::PESAN_SALAH;
        }

        // Bandingkan sebagai bilangan: "07" / "007" == 7.
        $jawabanNormal = preg_match('/^\d+$/', $jawaban)
            ? (string) (int) $jawaban
            : $jawaban;

        return Hash::check($jawabanNormal, $hash) ? null : self::PESAN_SALAH;
    }
}
