<?php

namespace App\Console\Commands;

use App\Models\Report;
use App\Models\Setting;
use App\Support\ImmediateTransaction;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Rotasi APP_KEY aman: enkripsi ulang data pelapor/WA, hitung ulang hash + HMAC,
 * perbarui fingerprint, satu transaksi. Jangan ganti APP_KEY manual tanpa ini —
 * data lama tidak terbaca. */
class RotateAppKey extends Command
{
    protected $signature = 'app-key:rotate
        {--new-key= : Kunci APP_KEY baru (format base64:...). Bila tidak diisi, diminta secara interaktif tersembunyi.}
        {--dry-run : Hanya periksa: hitung baris yang bisa didekripsi dengan kunci lama dan akan diubah — TANPA menulis apa pun.}
        {--force : Jalankan walau aplikasi tidak dalam maintenance mode.}';

    protected $description = 'Enkripsi ulang data terproteksi APP_KEY (reporter_name/reporter_wa/users.whatsapp + reporter_wa_hash) dengan kunci baru — JALANKAN selagi .env masih memakai kunci LAMA (lihat RUNBOOK-ROTASI-APP-KEY.md).';

    public function handle(): int
    {
        $kunciLama = (string) config('app.key');

        if (trim($kunciLama) === '') {
            $this->error('APP_KEY sekarang kosong — tidak ada kunci lama yang bisa dipakai mendekripsi. Batal.');

            return self::FAILURE;
        }

        if (! app()->isDownForMaintenance() && ! $this->option('force')) {
            $this->error('Aplikasi TIDAK dalam maintenance mode. Rotasi kunci selagi warga memakai aplikasi bisa merusak verifikasi yang sedang berjalan. Jalankan `php artisan down` dulu, atau pakai --force bila Anda yakin.');
            $this->line('Urutan yang benar ada di RUNBOOK-ROTASI-APP-KEY.md.');

            return self::FAILURE;
        }

        $kunciBaru = trim((string) ($this->option('new-key') ?? ''));

        if ($kunciBaru === '') {
            $kunciBaru = trim((string) $this->secret('Tempel APP_KEY BARU (hasil `php artisan key:generate --show`, format base64:...)'));
        }

        if ($kunciBaru === '') {
            $this->error('Kunci baru kosong. Batal — tidak ada yang diubah.');

            return self::FAILURE;
        }

        if (hash_equals($kunciLama, $kunciBaru)) {
            $this->error('Kunci baru SAMA dengan kunci lama. Batal — tidak ada yang diubah.');

            return self::FAILURE;
        }

        $enkripterBaru = $this->enkripterDariKunci($kunciBaru);

        if ($enkripterBaru === null) {
            $this->error('Kunci baru tidak valid: harus format base64:... dengan panjang yang cocok untuk cipher '.config('app.cipher').' (AES-256-CBC = 32 byte mentah). Buat dengan `php artisan key:generate --show`. Batal — tidak ada yang diubah.');

            return self::FAILURE;
        }

        // Uji round-trip sebelum menyentuh data apa pun.
        try {
            $uji = $enkripterBaru->encryptString('uji-rotasi-app-key');
            $enkripterBaru->decryptString($uji);
        } catch (\Throwable) {
            $this->error('Enkripter kunci baru gagal uji round-trip. Batal — tidak ada yang diubah.');

            return self::FAILURE;
        }

        $kering = (bool) $this->option('dry-run');

        if ($kering) {
            $this->info('Mode --dry-run: TIDAK ada yang ditulis — hanya memeriksa baris yang bisa didekripsi dengan kunci lama.');
        }

        $laporanDiubah = 0;
        $laporanGagal = 0;
        $laporanCipherAda = 0;
        $userDiubah = 0;
        $userGagal = 0;
        $userCipherAda = 0;

        // SATU transaksi untuk seluruh rotasi: gagal di tengah = semua rollback,
        // tidak ada data setengah terenkripsi kunci baru.
        $putar = function () use ($enkripterBaru, $kunciBaru, $kering, &$laporanDiubah, &$laporanGagal, &$laporanCipherAda, &$userDiubah, &$userGagal, &$userCipherAda) {
            // Laporan: reporter_name + reporter_wa + hash. Catch per baris Throwable,
            // bukan hanya DecryptException — payload rusak bisa melempar error lain.
            Report::query()->orderBy('id')->chunk(100, function ($laporan) use ($enkripterBaru, $kunciBaru, $kering, &$laporanDiubah, &$laporanGagal, &$laporanCipherAda) {
                foreach ($laporan as $row) {
                    $mentah = $row->getAttributes();
                    $baru = [];
                    $gagal = false;
                    $waPolos = null;
                    $polosKolom = [];
                    $adaCipher = false;

                    foreach (['reporter_name', 'reporter_wa'] as $kolom) {
                        $cipherLama = $mentah[$kolom] ?? null;

                        if ($cipherLama === null || $cipherLama === '') {
                            $baru[$kolom] = null;

                            continue;
                        }

                        $adaCipher = true;

                        try {
                            $polos = Crypt::decryptString((string) $cipherLama);
                        } catch (\Throwable) {
                            $gagal = true;
                            break;
                        }

                        $polosKolom[$kolom] = $polos;

                        if ($kolom === 'reporter_wa') {
                            $waPolos = $polos;
                        }

                        $baru[$kolom] = $enkripterBaru->encryptString($polos);
                    }

                    if ($adaCipher) {
                        $laporanCipherAda++;
                    }

                    if ($gagal) {
                        // Ciphertext rusak / bukan ciphertext (baris legacy polos):
                        // JANGAN ditimpa — biarkan apa adanya dan laporkan, supaya
                        // tidak ada data yang hilang diam-diam.
                        $laporanGagal++;
                        $this->warn("Laporan #{$row->id}: ciphertext tidak bisa didekripsi dengan kunci lama — DILEWATI (tidak diubah).");

                        continue;
                    }

                    // Verifikasi SAMPEL sebelum tulis — setiap ciphertext baru langsung
                    // didekripsi ulang dengan enkripter baru di memori dan dibandingkan
                    // dengan plaintext asalnya.
                    foreach (['reporter_name', 'reporter_wa'] as $kolom) {
                        if ($baru[$kolom] === null) {
                            continue;
                        }

                        try {
                            $cek = $enkripterBaru->decryptString($baru[$kolom]);
                        } catch (\Throwable) {
                            $gagal = true;
                            break;
                        }

                        $polosAsal = $polosKolom[$kolom] ?? null;

                        if ($cek !== $polosAsal) {
                            $gagal = true;
                            break;
                        }
                    }

                    if ($gagal) {
                        $laporanGagal++;
                        $this->warn("Laporan #{$row->id}: verifikasi enkripsi ulang dengan kunci baru GAGAL — DILEWATI (tidak diubah).");

                        continue;
                    }

                    // Hash pencari WA dihitung ulang dengan kunci BARU
                    // (hashWa() memakai config('app.key') = kunci lama,
                    // jadi dihitung manual di sini).
                    $baru['reporter_wa_hash'] = $waPolos === null || $waPolos === ''
                        ? null
                        : hash_hmac('sha256', Report::normalisasiWa($waPolos), $kunciBaru);

                    if (! $kering) {
                        // Query builder (BUKAN save()): hook saving() Report
                        // akan menghitung ulang hash dengan kunci LAMA.
                        DB::table('reports')->where('id', $row->id)->update($baru);
                    }

                    $laporanDiubah++;
                }
            });

            // --- User: whatsapp ---
            DB::table('users')->orderBy('id')->chunk(100, function ($users) use ($enkripterBaru, $kering, &$userDiubah, &$userGagal, &$userCipherAda) {
                foreach ($users as $user) {
                    $cipherLama = $user->whatsapp ?? null;

                    if ($cipherLama === null || $cipherLama === '') {
                        continue;
                    }

                    $userCipherAda++;

                    try {
                        $polos = Crypt::decryptString((string) $cipherLama);
                    } catch (\Throwable) {
                        $userGagal++;
                        $this->warn("User #{$user->id}: whatsapp tidak bisa didekripsi dengan kunci lama — DILEWATI (tidak diubah).");

                        continue;
                    }

                    $cipherBaru = $enkripterBaru->encryptString($polos);

                    // H13-M7: verifikasi sampel sebelum tulis (lihat laporan di atas).
                    try {
                        $cek = $enkripterBaru->decryptString($cipherBaru);
                    } catch (\Throwable) {
                        $userGagal++;
                        $this->warn("User #{$user->id}: verifikasi enkripsi ulang dengan kunci baru GAGAL — DILEWATI (tidak diubah).");

                        continue;
                    }

                    if ($cek !== $polos) {
                        $userGagal++;
                        $this->warn("User #{$user->id}: verifikasi enkripsi ulang dengan kunci baru GAGAL — DILEWATI (tidak diubah).");

                        continue;
                    }

                    if (! $kering) {
                        DB::table('users')->where('id', $user->id)->update([
                            'whatsapp' => $cipherBaru,
                        ]);
                    }

                    $userDiubah++;
                }
            });
        };

        if ($kering) {
            $putar();

            $this->info("Dry-run selesai: {$laporanDiubah} laporan + {$userDiubah} user AKAN dienkripsi ulang; {$laporanGagal} laporan + {$userGagal} user akan DILEWATI.");
            // H16-r03 (lihat peringatan yang sama di jalur sukses):
            // token dukungan pra-rotasi tidak dihitung ulang.
            $this->warn('PERHATIAN (H16-r03): token dukungan pra-rotasi TIDAK dihitung ulang — browser yang sama bisa mendukung ulang tiap laporan pra-rotasi satu kali sesudah APP_KEY diganti.');

            if ($laporanGagal > 0 || $userGagal > 0) {
                $this->error('Dry-run menemukan baris yang tidak bisa didekripsi dengan kunci lama — periksa baris itu manual sebelum rotasi sungguhan (lihat runbook).');

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        // JANGAN perbarui fingerprint bila ada baris dilewati: sebagian data masih
        // kunci lama, deploy:check akan lolos palsu. Rollback seluruh rotasi.
        try {
            // Transaksi luar memakai ImmediateTransaction (BEGIN IMMEDIATE,
            // standar) — DB::transaction polos adalah DEFERRED di PHP 8.3 dan kalah
            // balapan SQLITE_BUSY dengan penulis lain.
            $rotasi = function () use ($putar, $enkripterBaru, $kunciBaru, &$laporanDiubah, &$laporanGagal, &$laporanCipherAda, &$userDiubah, &$userGagal, &$userCipherAda) {
                // NOL-KAN semua penghitung di awal tiap percobaan transaksi luar —
                // ImmediateTransaction / DB::transaction me-retry closure ini
                // sesudah SQLITE_BUSY.
                $laporanDiubah = 0;
                $laporanGagal = 0;
                $laporanCipherAda = 0;
                $userDiubah = 0;
                $userGagal = 0;
                $userCipherAda = 0;

                $putar();

                if ($laporanGagal > 0 || $userGagal > 0) {
                    throw new RotasiAppKeyGagal('dilewati');
                }

                // Verifikasi sampel AKHIR dari database (bukan hanya memori)
                // sebelum fingerprint diperbarui — baca satu baris laporan yang
                // baru dirotasi dan dekripsi dengan enkripter baru.
                if ($laporanDiubah > 0) {
                    $contoh = DB::table('reports')->whereNotNull('reporter_name')->orderBy('id')->first();

                    if ($contoh !== null) {
                        try {
                            $enkripterBaru->decryptString((string) $contoh->reporter_name);
                        } catch (\Throwable) {
                            throw new RotasiAppKeyGagal('verifikasi');
                        }
                    }
                }

                // --- Fingerprint baseline = kunci BARU ---
                Setting::set('app_key_fingerprint', hash('sha256', $kunciBaru));
            };

            if (DB::connection()->transactionLevel() > 0) {
                DB::transaction($rotasi, 3);
            } else {
                ImmediateTransaction::run($rotasi, 3);
            }
        } catch (RotasiAppKeyGagal $e) {
            if ($e->alasan === 'dilewati') {
                $this->warn("PERHATIAN: {$laporanGagal} laporan + {$userGagal} user DILEWATI (ciphertext tidak bisa didekripsi dengan kunci lama) — periksa baris itu manual sebelum lanjut (lihat runbook).");
                $this->error('Rotasi DIBATALKAN (rollback): ada baris yang dilewati — TIDAK ADA baris yang diubah, database tetap berkunci lama. Perintah mengembalikan FAILURE supaya otomatisasi tidak menganggapnya sukses. Fingerprint TIDAK diperbarui (kunci lama masih terpasang di .env): perbaiki baris yang dilewati, lalu jalankan rotasi ulang.');
                $this->line('Perintah ini TIDAK mengubah .env — ganti APP_KEY HANYA sesudah rotasi penuh berhasil (0 baris dilewati).');
            } else {
                $this->error('Verifikasi akhir GAGAL: baris laporan yang baru dirotasi tidak bisa didekripsi dengan kunci baru — rotasi DIBATALKAN (rollback), fingerprint TIDAK diperbarui. Periksa database manual (lihat runbook).');
            }

            return self::FAILURE;
        }

        $this->info("Rotasi selesai: {$laporanDiubah} laporan + {$userDiubah} user dienkripsi ulang dengan kunci baru.");
        $this->info('Fingerprint APP_KEY di settings diperbarui ke kunci baru.');

        // Peringatan jujur: token dukungan tidak dihitung ulang (token mentah tidak
        // disimpan), jadi browser sama bisa mendukung ulang laporan pra-rotasi
        // sekali.
        $this->warn('PERHATIAN (H16-r03): token dukungan pra-rotasi TIDAK dihitung ulang — browser yang sama bisa mendukung ulang tiap laporan pra-rotasi satu kali sesudah APP_KEY diganti. Data dukungan TIDAK dihapus perintah ini.');

        $this->line('LANGKAH BERIKUTNYA (jangan dilewat):');
        $this->line('  1. Ganti APP_KEY di .env dengan kunci baru yang tadi Anda tempel.');
        $this->line('  2. `php artisan config:clear` lalu `php artisan up`.');
        $this->line('  3. Verifikasi: Riwayat (kode+WA) + OTP lupa kata sandi + login admin — sesuai RUNBOOK-ROTASI-APP-KEY.md.');
        $this->line('  4. `php artisan deploy:check` harus lolos (fingerprint sudah cocok).');

        return self::SUCCESS;
    }

    /** Bangun Encrypter dari string APP_KEY (format base64:...). Mengembalikan null
     * bila format/panjang tidak cocok dengan cipher aplikasi (AES-256-CBC = 32 byte
     * mentah). */
    private function enkripterDariKunci(string $kunci): ?Encrypter
    {
        if (! str_starts_with($kunci, 'base64:')) {
            return null;
        }

        $mentah = base64_decode(substr($kunci, 7), true);

        if ($mentah === false) {
            return null;
        }

        $panjang = config('app.cipher') === 'AES-128-CBC' ? 16 : 32;

        if (strlen($mentah) !== $panjang) {
            return null;
        }

        try {
            return new Encrypter($mentah, (string) config('app.cipher'));
        } catch (\Throwable) {
            return null;
        }
    }
}

/** Penanda rollback rotasi: dilempar dari dalam transaksi rotasi menyeluruh bila ada
 * baris dilewati ('dilewati') atau verifikasi akhir gagal ('verifikasi') —
 * ImmediateTransaction me-rollback SELURUH transaksi (bukan hanya chunk terakhir). */
final class RotasiAppKeyGagal extends \RuntimeException
{
    public function __construct(public readonly string $alasan)
    {
        parent::__construct($alasan);
    }
}
