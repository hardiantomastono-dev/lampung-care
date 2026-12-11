<?php

namespace App\Support;

/** Helper mailer efektif (Hunt 28 SEDANG 1): mailer failover/roundrobin bisa
 * jatuh ke transport log/array walau nama mailer default bukan log/array.
 * Transport log menulis isi email (kode/tautan rahasia) polos ke laravel.log;
 * transport array menelan email (sukses palsu). Keduanya wajib ditolak untuk
 * jalur kode/tautan di production dan digagalkan deploy:check. */
class MailerAman
{
    /** Daftar transport daun yang benar-benar bisa dipakai mailer terpilih,
     * menelusuri rantai failover/roundrobin secara rekursif (anti-siklus). */
    public static function transportEfektif(?string $namaMailer = null): array
    {
        $namaMailer = trim((string) ($namaMailer ?? config('mail.default', '')));
        $hasil = [];
        $terlihat = [];
        $antre = [$namaMailer];

        while ($antre !== []) {
            $nama = array_shift($antre);
            if ($nama === '' || isset($terlihat[$nama])) {
                continue;
            }
            $terlihat[$nama] = true;

            $definisi = config("mail.mailers.{$nama}");
            if (! is_array($definisi)) {
                // Mailer tak dikenal: namanya sendiri adalah transport dugaan
                // (mis. MAIL_MAILER=log tanpa definisi) — perlakukan apa adanya.
                $hasil[] = strtolower($nama);
                continue;
            }

            $transport = strtolower(trim((string) ($definisi['transport'] ?? $nama)));
            if (in_array($transport, ['failover', 'roundrobin'], true)) {
                foreach ((array) ($definisi['mailers'] ?? []) as $anak) {
                    $antre[] = trim((string) $anak);
                }
                if (($definisi['mailers'] ?? []) === []) {
                    $hasil[] = $transport;
                }
                continue;
            }

            $hasil[] = $transport;
        }

        return array_values(array_unique($hasil));
    }

    /** Apakah mailer terpilih benar-benar terdefinisi di config
     * mail.mailers (Hunt 29 B-r11): nama kosong / salah ketik bukan
     * mailer — deploy:check menggagalkannya, runtime akan melempar
     * saat kiriman pertama. */
    public static function mailerTerdefinisi(?string $namaMailer = null): bool
    {
        $namaMailer = trim((string) ($namaMailer ?? config('mail.default', '')));

        return $namaMailer !== '' && is_array(config("mail.mailers.{$namaMailer}"));
    }

    /** Nama mailer daun yang transport efektifnya smtp (menelusuri
     * failover/roundrobin, anti-siklus) — definisi INILAH yang kata
     * sandinya harus diperiksa, bukan selalu mail.mailers.smtp
     * (mailer kustom "gmail" bertransport smtp menyimpan kata sandi
     * di definisinya sendiri — Hunt 29 B-r11). */
    public static function mailerSmtp(?string $namaMailer = null): array
    {
        $namaMailer = trim((string) ($namaMailer ?? config('mail.default', '')));
        $hasil = [];
        $terlihat = [];
        $antre = [$namaMailer];

        while ($antre !== []) {
            $nama = array_shift($antre);
            if ($nama === '' || isset($terlihat[$nama])) {
                continue;
            }
            $terlihat[$nama] = true;

            $definisi = config("mail.mailers.{$nama}");
            if (! is_array($definisi)) {
                continue;
            }

            $transport = strtolower(trim((string) ($definisi['transport'] ?? $nama)));
            if (in_array($transport, ['failover', 'roundrobin'], true)) {
                foreach ((array) ($definisi['mailers'] ?? []) as $anak) {
                    $antre[] = trim((string) $anak);
                }
                continue;
            }

            if ($transport === 'smtp') {
                $hasil[] = $nama;
            }
        }

        return array_values(array_unique($hasil));
    }

    /** Transport daun yang dikenal MailManager Laravel (create*Transport)
     * — di luar daftar ini kiriman pertama melempar "Unsupported mail
     * transport" di runtime (Hunt 30 A-r07/B-r11). Transport kustom
     * lewat Mail::extend tidak dikenal di sini dan digagalkan
     * deploy:check secara fail-closed. */
    public const TRANSPORT_DIKENAL = [
        'smtp', 'sendmail', 'ses', 'ses-v2', 'resend', 'cloudflare',
        'mail', 'mailgun', 'postmark', 'log', 'array',
    ];

    /** Masalah rantai mailer efektif (Hunt 30 A-r07/B-r11): anak
     * failover/roundrobin yang tak terdefinisi, rantai tanpa anak,
     * transport daun asing, dan siklus per jalur (termasuk cabang
     * bersiklus di samping daun sehat, Hunt 32 A-r05) — semuanya dulu lolos deploy:check
     * hijau lalu melempar/gagal di kiriman kode pertama. Mengembalikan
     * daftar kalimat masalah (kosong = rantai utuh). Mailer teratas
     * yang tak terdefinisi dilaporkan mailerTerdefinisi(), bukan di
     * sini, supaya pesannya tidak dobel. */
    public static function masalahRantai(?string $namaMailer = null): array
    {
        $namaMailer = trim((string) ($namaMailer ?? config('mail.default', '')));
        $masalah = [];
        $adaDaun = false;
        // Hunt 32 A-r05/B32-r06: deteksi siklus PER JALUR (tumpukan
        // leluhur DFS), bukan bendera daun global — cabang bersiklus
        // di samping daun sehat (a→[b,c], b→[a], c=smtp) tetap
        // masalah karena resolusi runtime a rekursif lewat b.
        // Simpul yang selesai ditelusuri tanpa siklus ditandai
        // ($selesai) supaya DAG sehat yang berbagi anak tidak
        // salah dibaca siklus.
        $selesai = [];
        $telusuri = function (string $nama, bool $teratas, array $leluhur) use (&$telusuri, &$masalah, &$adaDaun, &$selesai): void {
            if ($nama === '') {
                if (! $teratas) {
                    $masalah[] = 'ada anak rantai mailer yang namanya kosong';
                }

                return;
            }
            if (in_array($nama, $leluhur, true)) {
                $masalah[] = "rantai mailer bersiklus pada jalur ".implode(' → ', [...$leluhur, $nama]);

                return;
            }
            if (isset($selesai[$nama])) {
                return;
            }

            $definisi = config("mail.mailers.{$nama}");
            if (! is_array($definisi)) {
                if (! $teratas) {
                    $masalah[] = "anak rantai mailer '{$nama}' tidak terdefinisi di config mail.mailers";
                }
                $selesai[$nama] = true;

                return;
            }

            $transport = strtolower(trim((string) ($definisi['transport'] ?? $nama)));
            if (in_array($transport, ['failover', 'roundrobin'], true)) {
                $anakMentah = (array) ($definisi['mailers'] ?? []);
                $anak = array_map(
                    static fn ($a): string => is_scalar($a) ? trim((string) $a) : '',
                    $anakMentah
                );
                if (array_filter($anak, static fn (string $a): bool => $a !== '') === []) {
                    $masalah[] = "mailer '{$nama}' bertransport {$transport} tetapi tidak punya mailer anak";
                    $selesai[$nama] = true;

                    return;
                }
                foreach ($anak as $namaAnak) {
                    $telusuri($namaAnak, false, [...$leluhur, $nama]);
                }
                $selesai[$nama] = true;

                return;
            }

            $adaDaun = true;
            if (! in_array($transport, self::TRANSPORT_DIKENAL, true)) {
                $masalah[] = "mailer '{$nama}' memakai transport '{$transport}' yang tidak dikenal/didukung";
            }
            $selesai[$nama] = true;
        };
        $telusuri($namaMailer, true, []);

        // Hunt 31 A-r02: siklus tanpa satu pun daun tetap disebut
        // dengan frasa lamanya. Mailer teratas tak terdefinisi
        // dilaporkan mailerTerdefinisi(), bukan di sini.
        if (! $adaDaun && $namaMailer !== ''
            && is_array(config("mail.mailers.{$namaMailer}"))
            && array_filter($masalah, static fn (string $m): bool => str_contains($m, 'bersiklus')) !== []) {
            $masalah[] = "rantai mailer '{$namaMailer}' bersiklus/tidak punya transport daun";
        }

        return array_values(array_unique($masalah));
    }

    /** Nama mailer daun => transport efektifnya (menelusuri
     * failover/roundrobin, anti-siklus) — untuk pemeriksaan
     * kredensial per transport di deploy:check. */
    public static function mailerDaun(?string $namaMailer = null): array
    {
        $namaMailer = trim((string) ($namaMailer ?? config('mail.default', '')));
        $hasil = [];
        $terlihat = [];
        $antre = [$namaMailer];

        while ($antre !== []) {
            $nama = array_shift($antre);
            if ($nama === '' || isset($terlihat[$nama])) {
                continue;
            }
            $terlihat[$nama] = true;

            $definisi = config("mail.mailers.{$nama}");
            if (! is_array($definisi)) {
                continue;
            }

            $transport = strtolower(trim((string) ($definisi['transport'] ?? $nama)));
            if (in_array($transport, ['failover', 'roundrobin'], true)) {
                foreach ((array) ($definisi['mailers'] ?? []) as $anak) {
                    $antre[] = trim((string) $anak);
                }
                continue;
            }

            $hasil[$nama] = $transport;
        }

        return $hasil;
    }

    /** Transport berbahaya yang terkandung mailer efektif: subset ['log','array']. */
    public static function transportBerbahaya(?string $namaMailer = null): array
    {
        return array_values(array_intersect(self::transportEfektif($namaMailer), ['log', 'array']));
    }

    public static function mengandungLogAtauArray(?string $namaMailer = null): bool
    {
        return self::transportBerbahaya($namaMailer) !== [];
    }

    /** Tolak kirim kode/tautan? Hanya di production (dev/test boleh log/array). */
    public static function ditolakDiProduction(?string $namaMailer = null): bool
    {
        return app()->environment('production') && self::mengandungLogAtauArray($namaMailer);
    }
}
