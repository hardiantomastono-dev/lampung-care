<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Akun DEMO juri (ZIP #106) — seeder TERPISAH, TIDAK dipanggil
 * DatabaseSeeder. Jalankan manual hanya bila akun demo memang
 * dibutuhkan (mis. penjurian Tech League):
 *
 *   php artisan db:seed --class=DemoUserSeeder
 *
 * Akun warga demo@lampungcare.local dengan is_demo=true:
 * masuk TANPA kode verifikasi email (juri tidak punya inbox
 * akun ini), tetap wajib kata sandi + bukti manusia. Warga
 * umum tetap wajib kode; admin masuk tanpa kode.
 *
 * Kata sandi HANYA dari env DEMO_USER_PASSWORD. Bawaan aman:
 * bila env kosong/lemah seeder GAGAL (fail-closed, pola
 * AdminSeeder) — tidak ada kata sandi bawaan yang tertulis di
 * repo, tidak pernah mencetak kata sandi ke console/log.
 * Menjalankan ulang seeder memperbarui kata sandi akun demo ke
 * nilai env terbaru (rotasi sesudah penjurian / bila bocor).
 * Akun non-demo yang kebetulan memakai email demo TIDAK diubah
 * diam-diam — seeder gagal supaya pemilik memeriksa sendiri.
 * Sesudah penjurian selesai, jalankan `php artisan demo:clear`
 * (ikut menghapus akun ini + laporan/dukungan terikatnya, Hunt 22
 * M8) supaya bypass kode tidak tertinggal.
 */
class DemoUserSeeder extends Seeder
{
    public const EMAIL = 'demo@lampungcare.local';

    public function run(): void
    {
        $password = env('DEMO_USER_PASSWORD');

        if (! is_string($password) || $password === '') {
            throw new \RuntimeException(
                'DemoUserSeeder gagal: DEMO_USER_PASSWORD kosong. Isi DEMO_USER_PASSWORD di .env '
                .'dengan kata sandi demo yang kuat, lalu jalankan seeder ulang. '
                .'Seeder tidak membuat kata sandi acak dan tidak pernah mencetak kata sandi.'
            );
        }

        $validator = Validator::make(
            ['password' => $password],
            ['password' => ['required', 'string', Password::defaults()]]
        );

        if ($validator->fails()) {
            throw new \RuntimeException(
                'DemoUserSeeder gagal: DEMO_USER_PASSWORD terlalu lemah — harus minimal 12 karakter '
                .'dengan huruf besar, huruf kecil, angka, dan simbol. Isi DEMO_USER_PASSWORD di .env '
                .'dengan kata sandi yang kuat, lalu jalankan seeder ulang.'
            );
        }

        $existing = User::where('email', self::EMAIL)->first();

        if ($existing !== null && (! (bool) $existing->is_demo || $existing->isAdmin())) {
            throw new \RuntimeException(
                'DemoUserSeeder gagal: email demo sudah dipakai akun yang bukan akun demo warga. '
                .'Seeder tidak mengubah akun itu menjadi akun demo. Periksa akun tersebut lebih dulu.'
            );
        }

        if ($existing !== null) {
            // Rotasi kata sandi + pastikan tetap terverifikasi. Hunt 22 M8:
            // sesi demo yang sedang login dicabut (kata sandi bocor tidak
            // meninggalkan sesi hidup) dan password_changed_at disetel —
            // hook User::booted juga menyetelnya saat password berubah,
            // ditulis eksplisit di sini supaya tidak bergantung hook saja.
            $existing->password = Hash::make($password);
            $existing->password_changed_at = now();
            $existing->email_verified_at ??= now();
            $existing->save();

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $existing->id)->delete();
            }

            return;
        }

        $demo = User::create([
            'name' => 'Demo Juri',
            'email' => self::EMAIL,
            'password' => Hash::make($password),
        ]);

        // Assignment langsung: 'is_demo' SENGAJA tidak ada di
        // $fillable User (kunci mass assignment) — hanya jalur
        // tepercaya ini yang boleh menyetelnya. Email langsung
        // terverifikasi (akun dibuat pengelola untuk juri).
        $demo->is_demo = true;
        $demo->email_verified_at = now();
        $demo->save();
    }
}
