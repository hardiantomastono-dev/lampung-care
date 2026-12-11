<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class AdminSeeder extends Seeder
{
    /**
     * Email admin bawaan bila ADMIN_EMAIL tidak diisi di .env.
     */
    private const DEFAULT_EMAIL = 'admin@lampungcare.local';

    /**
     * Seed the application's database.
     *
     * Kata sandi admin HANYA dari env ADMIN_PASSWORD. Bila env itu
     * kosong, seeder GAGAL dengan pesan error yang jelas — JANGAN
     * pernah membuat kata sandi acak dan JANGAN PERNAH mencetak kata
     * sandi ke console (kata sandi yang tercetak di log/console bisa
     * bocor). Isi ADMIN_PASSWORD lalu jalankan seeder ulang.
     * Bila akun sudah ada, seeder tidak mengubah kata sandi lama.
     *
     * Email admin dari env ADMIN_EMAIL (ZIP #35): bila akun admin
     * sudah ada dan emailnya berbeda dari ADMIN_EMAIL, seeder
     * memperbarui email akun itu ke nilai ADMIN_EMAIL — kata sandi
     * tetap TIDAK berubah. Bila ADMIN_EMAIL tidak diisi, dipakai
     * email bawaan di atas. Format ADMIN_EMAIL yang salah membuat
     * seeder GAGAL (fail-closed), sama seperti ADMIN_PASSWORD.
     */
    public function run(): void
    {
        // Cek ADMIN_PASSWORD dulu, SEBELUM cabang akun-sudah-ada:
        // seeder harus GAGAL bila env kosong walau akun admin sudah
        // ada — kalau tidak, deploy dengan .env yang kehilangan
        // ADMIN_PASSWORD lolos diam-diam (B5).
        $password = env('ADMIN_PASSWORD');

        if (! is_string($password) || $password === '') {
            throw new \RuntimeException(
                'AdminSeeder gagal: ADMIN_PASSWORD kosong. Isi ADMIN_PASSWORD di .env '
                .'dengan kata sandi admin yang kuat, lalu jalankan seeder ulang. '
                .'Seeder tidak membuat kata sandi acak dan tidak pernah mencetak kata sandi.'
            );
        }

        // Validasi kekuatan kata sandi (OWASP #12, ZIP #34): "123"
        // pun diterima sebelumnya — sekarang harus lolos aturan
        // bawaan aplikasi (Password::defaults(): minimal 12 karakter
        // + huruf besar-kecil, angka, dan simbol — lihat
        // AppServiceProvider). Gagal fail-closed dengan RuntimeException
        // (gaya yang sama seperti bila ADMIN_PASSWORD kosong) dan
        // kata sandi TIDAK pernah dicetak ke console/log.
        // CATATAN (H20-r03): kewajiban ganti kata sandi sesudah
        // seed pertama memakai flag PER-USER must_change_password
        // (flag global lama dipensiunkan) — disetel di bawah HANYA
        // saat akun admin pertama kali dibuat. updatePassword
        // membersihkannya; EnsureAdmin menegakkan redirect-nya;
        // seeder ini TIDAK pernah membersihkan / menyetel ulang.
        $validator = Validator::make(
            ['password' => $password],
            ['password' => ['required', 'string', Password::defaults()]]
        );

        if ($validator->fails()) {
            throw new \RuntimeException(
                'AdminSeeder gagal: ADMIN_PASSWORD terlalu lemah — harus minimal 12 karakter '
                .'dengan huruf besar, huruf kecil, angka, dan simbol. Isi ADMIN_PASSWORD di .env '
                .'dengan kata sandi yang kuat, lalu jalankan seeder ulang.'
            );
        }

        // Email admin dari env (ZIP #35). Bila ADMIN_EMAIL kosong
        // (string ''), validasi di bawah menolaknya fail-closed —
        // sama seperti ADMIN_PASSWORD kosong — supaya .env yang
        // kehilangan nilai tidak lolos diam-diam. Nilai ADMIN_EMAIL
        // TIDAK pernah dicetak ke console/log.
        $email = env('ADMIN_EMAIL', self::DEFAULT_EMAIL);
        // H19-r05: normalisasi huruf kecil — mutator User menyimpan
        // email huruf kecil, lookup case-sensitive dengan
        // 'Admin@Contoh.id' sebelumnya tidak menemukan akun yang
        // ada lalu jatuh ke cadangan role=admin / membuat utama
        // kedua.
        $email = is_string($email) ? strtolower(trim($email)) : '';

        $emailValidator = Validator::make(
            ['email' => $email],
            ['email' => ['required', 'string', 'email', 'max:255']]
        );

        if ($emailValidator->fails()) {
            throw new \RuntimeException(
                'AdminSeeder gagal: ADMIN_EMAIL tidak sah — harus berupa alamat email yang valid. '
                .'Isi ADMIN_EMAIL di .env dengan email admin yang benar, lalu jalankan seeder ulang.'
            );
        }

        // Cari akun admin yang sudah ada, dalam urutan ini:
        // 1) akun dengan email = ADMIN_EMAIL (sudah benar);
        // 2) akun dengan email bawaan lama — akun yang di-seed
        //    sebelum ADMIN_EMAIL ada (role-nya bisa 'warga' bila
        //    di-seed sebelum kolom role ada);
        // 3) akun dengan role 'admin' — emailnya sudah pernah
        //    diganti lewat ADMIN_EMAIL di seed sebelumnya.
        // Urutan ini memastikan seeder tidak pernah membuat akun
        // admin kedua bila email diganti lewat .env.
        // H19-r05: cadangan role=admin diurutkan Admin Utama dulu
        // lalu id terkecil — sesudah Kelola Admin (#89) ada banyak
        // admin, dan yang emailnya diperbarui harus akun pemilik,
        // bukan admin biasa yang kebetulan pertama terambil.
        $existing = User::where('email', $email)->first()
            ?? User::where('email', self::DEFAULT_EMAIL)->first()
            ?? User::where('role', 'admin')
                ->orderByDesc('is_super_admin')
                ->orderBy('id')
                ->first();

        if ($existing !== null) {
            // H19-r05: akun WARGA yang emailnya kebetulan sama
            // dengan ADMIN_EMAIL (bukan email bawaan lama) TIDAK
            // dinaikkan jadi admin/Admin Utama diam-diam — itu
            // memberi hak penuh ke akun yang mungkin bukan milik
            // pemilik. Gagal fail-closed: pemilik harus mengganti
            // ADMIN_EMAIL atau menaikkan akun itu secara eksplisit
            // lewat jalur lain. Pengecualian: akun email BAWAAN
            // lama ber-role warga adalah akun admin hasil seed
            // sebelum kolom role ada — itu tetap dinaikkan di
            // bawah supaya pemilik tidak terkunci dari dasbor.
            if (! $existing->isAdmin() && $existing->email !== self::DEFAULT_EMAIL) {
                throw new \RuntimeException(
                    'AdminSeeder gagal: ADMIN_EMAIL sudah dipakai akun warga yang bukan admin. '
                    .'Seeder tidak menaikkan akun warga menjadi admin. '
                    .'Pakai ADMIN_EMAIL lain, atau naikkan akun itu secara eksplisit lebih dulu.'
                );
            }

            // H19-r05: email tujuan yang sudah dimiliki akun LAIN
            // tidak boleh ditimpa (sebelumnya save() menabrak unik
            // / memindahkan email warga ke akun admin).
            if ($existing->email !== $email
                && User::where('email', $email)->whereKeyNot($existing->id)->exists()) {
                throw new \RuntimeException(
                    'AdminSeeder gagal: ADMIN_EMAIL sudah dipakai akun lain. '
                    .'Seeder tidak menimpa email akun lain. Pakai ADMIN_EMAIL lain.'
                );
            }

            // Akun admin lama (di-seed sebelum kolom role ada) mendapat
            // role default 'warga' — naikkan ke 'admin' tanpa menyentuh
            // kata sandi lama, supaya pemiliknya tidak terkunci dari dasbor.
            // Bila emailnya berbeda dari ADMIN_EMAIL, perbarui HANYA
            // emailnya ke nilai ADMIN_EMAIL (ZIP #35).
            if ($existing->email !== $email) {
                $existing->email = $email;
            }

            if (! $existing->isAdmin()) {
                $existing->role = 'admin';
            }

            // ZIP #94: akun pemilik hasil seed berperan 'admin'
            // (Admin Utama selalu akses penuh apa pun perannya;
            // nilai ini menjaga label/tabel Kelola Admin jujur).
            // Peran staf lain yang sudah diatur Admin Utama TIDAK
            // ditimpa re-seed.
            if ($existing->peran === null) {
                $existing->peran = 'admin';
            }

            // ZIP #89 + H19-r05: tandai Admin Utama HANYA bila
            // belum ada Admin Utama sama sekali — re-seed tidak
            // boleh menciptakan Admin Utama kedua (yang tidak bisa
            // dihapus lewat Kelola Admin) dari admin biasa yang
            // emailnya cocok ADMIN_EMAIL.
            if (! $existing->is_super_admin
                && ! User::where('is_super_admin', true)->exists()) {
                $existing->is_super_admin = true;
            }

            if ($existing->isDirty()) {
                $existing->save();
            }

            return;
        }

        $admin = User::create([
            'email' => $email,
            // Nama bawaan admin (ZIP #88, permintaan user 8 Des
            // 16:49): "Ihsan Sanjaya" — tampil di sapaan dasbor
            // ("Halo, Ihsan Sanjaya!") dan profil sidebar. Akun yang
            // sudah di-seed lama tetap bernama lama; admin bisa
            // menggantinya sendiri lewat Pengaturan → Ubah Nama
            // (AdminController::updateName).
            'name' => 'Ihsan Sanjaya',
            'password' => Hash::make($password),
        ]);

        // Peran 'admin' ditulis lewat assignment langsung: 'role'
        // SENGAJA tidak ada di $fillable User (kunci mass assignment),
        // jadi create() di atas tidak bisa mengisinya. ZIP #89:
        // akun seed adalah Admin Utama (satu-satunya yang boleh
        // membuka Kelola Admin).
        $admin->role = 'admin';
        $admin->peran = 'admin';
        $admin->is_super_admin = true;
        // H20-r03: akun admin BARU — kata sandi seed (dari
        // ADMIN_PASSWORD di .env) WAJIB diganti sesudah seed
        // pertama, ditandai flag per-user ini. HANYA di cabang
        // akun baru: cabang akun-sudah-ada (early return) TIDAK
        // menyentuh flag — re-seed tidak menyetel ulang sesudah
        // admin mengganti kata sandinya.
        $admin->must_change_password = true;
        $admin->save();
    }
}
