{{--
    Surat pengantar ke dinas (ZIP #73) — dokumen mandiri ramah-cetak.

    SENGAJA tidak memakai layout admin / partial apa pun: halaman ini
    dicetak ke PDF lewat browser, jadi sidebar, intro, dan tombol
    dashboard tidak boleh ikut tercetak; dan supaya tidak ada partial
    yang membocorkan data pelapor (nama / WA pelapor TIDAK ADA di
    surat ini — hanya isi laporannya).

    Gaya mengikuti palet proyek: Forest #263D35 / #1B4332, Golden
    #E5A900, Soft Gold #F2CB70, Warm Cream #F5F2E9.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Surat Pengantar {{ $nomorSurat }} — Lampung Care</title>
    <style nonce="{{ $cspNonce ?? '' }}">
        :root {
            --lc-forest: #263d35;
            --lc-forest-deep: #1b4332;
            --lc-gold: #e5a900;
            --lc-gold-soft: #f2cb70;
            --lc-cream: #f5f2e9;
            --lc-ink: #1f2937;
            --lc-ink-soft: #4b5563;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            background: #e5e7eb;
            color: var(--lc-ink);
            font-family: Georgia, 'Times New Roman', serif;
            font-size: 15px;
            line-height: 1.6;
        }

        .lc-surat-actions {
            max-width: 820px;
            margin: 18px auto;
            padding: 0 16px;
            display: flex;
            gap: 10px;
            align-items: center;
            font-family: system-ui, -apple-system, 'Segoe UI', sans-serif;
        }

        .lc-surat-actions a,
        .lc-surat-actions button {
            font: inherit;
            font-size: 14px;
            font-weight: 600;
            padding: 9px 16px;
            border-radius: 8px;
            border: 1px solid var(--lc-forest-deep);
            cursor: pointer;
            text-decoration: none;
        }

        .lc-surat-actions a {
            background: #fff;
            color: var(--lc-forest-deep);
        }

        .lc-surat-actions button {
            background: var(--lc-forest-deep);
            color: #fff;
        }

        .lc-surat-actions .lc-surat-note {
            margin-left: auto;
            font-size: 12px;
            color: #4b5563;
        }

        .lc-surat {
            max-width: 820px;
            margin: 0 auto 40px;
            padding: 48px 56px 40px;
            background: #fff;
            box-shadow: 0 2px 18px rgba(0, 0, 0, .12);
        }

        .lc-surat-kop { text-align: center; }
        .lc-surat-kop h1 {
            margin: 0;
            font-size: 30px;
            letter-spacing: 4px;
            color: var(--lc-forest-deep);
            text-transform: uppercase;
        }
        .lc-surat-kop p {
            margin: 2px 0 0;
            font-size: 13px;
            color: var(--lc-ink-soft);
            font-style: italic;
        }
        .lc-surat-kop hr {
            border: none;
            border-top: 3px solid var(--lc-forest-deep);
            border-bottom: 1px solid var(--lc-gold);
            height: 6px;
            margin: 14px 0 22px;
            padding-top: 1px;
        }

        .lc-surat-meta {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        .lc-surat-meta td {
            padding: 2px 0;
            vertical-align: top;
        }
        .lc-surat-meta td:first-child { width: 96px; }
        .lc-surat-meta td:nth-child(2) { width: 14px; }

        .lc-surat-tujuan { margin: 0 0 18px; }
        .lc-surat-tujuan p { margin: 0; }

        .lc-surat-isi p { margin: 0 0 12px; text-align: justify; }

        .lc-surat-ringkasan {
            width: 100%;
            border-collapse: collapse;
            margin: 6px 0 18px;
            font-size: 14px;
        }
        .lc-surat-ringkasan th,
        .lc-surat-ringkasan td {
            border: 1px solid #d1d5db;
            padding: 8px 10px;
            vertical-align: top;
            text-align: left;
        }
        .lc-surat-ringkasan th {
            width: 170px;
            background: var(--lc-cream);
            color: var(--lc-forest);
            font-weight: 700;
        }

        .lc-surat-ttd {
            margin-top: 34px;
            margin-left: auto;
            width: 280px;
            text-align: center;
        }
        .lc-surat-ttd p { margin: 0; }
        .lc-surat-ttd .lc-surat-nama {
            margin-top: 64px;
            font-weight: 700;
            text-decoration: underline;
            text-underline-offset: 3px;
        }

        .lc-surat-kaki {
            margin-top: 40px;
            padding-top: 10px;
            border-top: 1px solid #d1d5db;
            font-size: 12px;
            color: var(--lc-ink-soft);
            font-family: system-ui, -apple-system, 'Segoe UI', sans-serif;
        }

        @page { size: A4; margin: 18mm 16mm; }

        @media print {
            body { background: #fff; }
            .lc-surat-actions { display: none !important; }
            /* Hunt 24 C-r09: catatan audit internal hanya di layar,
               tidak ikut tercetak ke surat untuk dinas. */
            .lc-surat-no-print { display: none !important; }
            .lc-surat {
                max-width: none;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
        }
    </style>
</head>
<body>
    <div class="lc-surat-actions">
        <a href="{{ route('admin.reports.show', ['report' => $report->id]) }}">&larr; Kembali ke Detail</a>
        <form method="POST" action="{{ route('admin.reports.surat-pengantar.cetak', ['report' => $report->id]) }}" id="lc-form-cetak-surat">
            @csrf
            <button type="submit" id="lc-cetak-surat" disabled>Cetak Surat</button>
        </form>
        {{-- Hunt 29 S1: tombol manual untuk browser tanpa sinyal
             afterprint — muncul sesudah timer pengingat, memicu
             konfirmasi pencatatan yang sama (bukan cetak ulang). --}}
        <button type="button" id="lc-catat-cetak-manual" hidden>Catat cetakan ini</button>
        <span class="lc-surat-note">Cetak ke PDF lewat dialog cetak browser. Pencatatan cetak di Riwayat Audit dilakukan sesudah dialog selesai dan Anda mengonfirmasi surat benar-benar tercetak/tersimpan — membatalkan dialog tidak tercatat sebagai cetak. Cetak lewat Ctrl+P/menu browser juga meminta konfirmasi yang sama sesudah dialog selesai. Bila sinyal selesai cetak tidak datang, tombol &quot;Catat cetakan ini&quot; muncul untuk mencatatnya manual — jangan cetak ulang hanya untuk pencatatan. Bila Anda salah klik Batal pada konfirmasi padahal surat sudah tercetak, tombol &quot;Salah klik Batal? Catat cetakan ini&quot; muncul untuk mencatatnya tanpa cetak ulang.</span>
        <noscript><span class="lc-surat-note">JavaScript nonaktif: tombol Cetak Surat tidak aktif dan pencatatan cetak tidak tersedia — aktifkan JavaScript untuk mencetak sekaligus mencatatnya di Riwayat Audit. Mencetak lewat Ctrl+P tanpa JavaScript tidak akan tercatat.</span></noscript>
    </div>

    <article class="lc-surat">
        <header class="lc-surat-kop">
            <h1>Lampung Care</h1>
            <p>Layanan Pengaduan Masyarakat &mdash; Kabupaten Lampung Timur</p>
            <p>Inisiatif siswa — bukan layanan resmi pemerintah</p>
            <hr>
        </header>

        <table class="lc-surat-meta">
            <tr>
                <td>Nomor</td>
                <td>:</td>
                <td>{{ $nomorSurat }}</td>
            </tr>
            <tr>
                <td>Lampiran</td>
                <td>:</td>
                <td>&mdash;</td>
            </tr>
            <tr>
                <td>Perihal</td>
                <td>:</td>
                <td>{{ $report->status === 'selesai' ? 'Penyampaian Laporan Selesai' : 'Penerusan Laporan' }} {{ $report->category?->name ?? 'Permasalahan' }}</td>
            </tr>
        </table>

        <div class="lc-surat-tujuan">
            <p>Kepada Yth.</p>
            @if ($institution)
                <p><strong>{{ $institution->name }}</strong></p>
            @else
                <p><strong>&mdash; Dinas tujuan belum ditentukan &mdash;</strong></p>
            @endif
            <p>di tempat</p>
        </div>

        <div class="lc-surat-isi">
            <p>Dengan hormat,</p>
            @if ($report->status === 'selesai')
            {{-- H20-M1: laporan selesai tidak disurati seolah memohon tindak lanjut. --}}
            <p>
                Melalui surat ini, Lampung Care menyampaikan laporan permasalahan yang
                diterima dari masyarakat dan telah ditandai selesai penanganannya.
                Ringkasan laporan tersebut adalah sebagai berikut:
            </p>
            @else
            <p>
                Melalui surat ini, Lampung Care menyampaikan laporan permasalahan yang
                diterima dari masyarakat untuk ditindaklanjuti oleh instansi yang
                berwenang. Ringkasan laporan tersebut adalah sebagai berikut:
            </p>
            @endif

            <table class="lc-surat-ringkasan">
                <tr>
                    <th>Kategori</th>
                    <td>{{ $report->category?->name ?? '—' }}</td>
                </tr>
                <tr>
                    <th>Lokasi</th>
                    <td>Kecamatan {{ $report->district?->name ?? '—' }}, Desa {{ $report->village?->name ?? '—' }}</td>
                </tr>
                <tr>
                    <th>Alamat</th>
                    <td>{{ $report->address_detail ?? '—' }}</td>
                </tr>
                <tr>
                    <th>Tanggal Lapor</th>
                    <td>{{ $report->created_at?->translatedFormat('d F Y') ?? '—' }}</td>
                </tr>
                <tr>
                    <th>Uraian Laporan</th>
                    <td>{{ $report->description }}</td>
                </tr>
            </table>

            @if ($report->status === 'selesai')
            <p>
                Laporan ini telah ditandai selesai di sistem Lampung Care, sehingga
                surat ini bersifat penyampaian hasil penanganan, bukan permohonan
                tindak lanjut baru. Riwayat penanganan dapat dipantau pelapor
                melalui situs Lampung Care sesudah masuk dengan akunnya (daftar dan verifikasi email terlebih dahulu bila belum punya akun).
            </p>
            @else
            <p>
                Sehubungan dengan hal tersebut, kami memohon agar laporan ini dapat
                ditindaklanjuti sesuai dengan kewenangan instansi
                {{ $institution ? $institution->name : 'yang berwenang' }}.
                Perkembangan penanganan dapat dipantau pelapor
                melalui situs Lampung Care sesudah masuk dengan akunnya (daftar dan verifikasi email terlebih dahulu bila belum punya akun).
            </p>
            @endif
            <p>
                Atas perhatian dan kerja sama yang baik, kami mengucapkan terima kasih.
            </p>
        </div>

        <div class="lc-surat-ttd">
            <p>Sukadana, {{ $tanggalSurat }}</p>
            <p>Hormat kami,</p>
            <p>{{ $labelPenandaTangan ?? 'Admin Lampung Care' }}</p>
            <p class="lc-surat-nama">{{ $adminName }}</p>
        </div>

        <footer class="lc-surat-kaki" id="lc-surat-kaki">
            Surat ini dibuat otomatis oleh sistem Lampung Care.
            Rujuk laporan ini dengan nomor surat di atas.@if ($cetakUlang ?? false) Surat ini adalah <strong>cetak ulang</strong><span class="lc-surat-no-print"> — pencatatan cetak surat ini pernah ada sebelumnya (tercatat di Riwayat Audit)</span>; tanggal dan penanda tangan mengikuti halaman surat ini saat dibuka.@elseif ($pernahDibuka ?? false) <span class="lc-surat-no-print" id="lc-surat-catatan-belum-tentu">Halaman surat ini pernah dibuka sebelumnya (tercatat di Riwayat Audit) — belum tentu pernah dicetak.</span>@endif
        </footer>
    </article>

    <script nonce="{{ $cspNonce ?? '' }}">
        // Hunt 23 S3 + Hunt 27 C-r11: audit cetak TIDAK lagi dicatat
        // sebelum dialog dibuka (batal cetak ikut tercatat). Urutan
        // kini: buka dialog -> event afterprint (dialog selesai/
        // ditutup) -> admin mengonfirmasi surat benar-benar
        // tercetak/tersimpan PDF -> baru POST pencatatan (CSRF).
        // afterprint sendiri juga menyala saat dialog dibatalkan,
        // jadi konfirmasi sesudahnya yang membedakan batal vs cetak;
        // tanpa konfirmasi tidak ada catatan cetak. Membuka halaman
        // saja tetap hanya tercatat Buka Surat Pengantar (server).
        (function () {
            var form = document.getElementById('lc-form-cetak-surat');
            var tombol = document.getElementById('lc-cetak-surat');
            var tombolManual = document.getElementById('lc-catat-cetak-manual');
            var menungguDialogSelesai = false;
            var pengingatAfterprint = null;
            // Hunt 30 A-r09/B-r13: token percobaan cetak sekali-pakai
            // per dialog cetak. Retry tombol manual sesudah respons
            // hilang memakai token yang SAMA, jadi server tidak
            // mencatat cetakan fisik yang sama dua kali; dialog
            // cetak berikutnya membuat token baru.
            var tokenPercobaanCetak = null;

            function buatTokenPercobaanCetak() {
                if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                    return window.crypto.randomUUID();
                }
                return 'cetak-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 14);
            }

            function mulaiPercobaanCetak() {
                menungguDialogSelesai = true;
                tokenPercobaanCetak = buatTokenPercobaanCetak();
                if (tombolManual) {
                    tombolManual.hidden = true;
                    tombolManual.textContent = 'Catat cetakan ini';
                }
            }

            // Tombol hanya aktif bila JS jalan (tanpa JS: noscript
            // menjelaskan, tidak ada POST JSON tercatat tanpa cetak).
            if (tombol) { tombol.disabled = false; }

            form.addEventListener('submit', function (event) {
                event.preventDefault();
                mulaiPercobaanCetak();
                window.print();
            });

            // Ctrl+P / menu browser: konfirmasi yang sama sesudahnya.
            window.addEventListener('beforeprint', function () {
                mulaiPercobaanCetak();
                // Hunt 29 S1: timer 60 detik HANYA pengingat — dialog
                // pratinjau bisa terbuka lebih lama dari itu (memilih
                // printer/menamai PDF), jadi timer TIDAK mematikan
                // menungguDialogSelesai dan TIDAK menuduh browser
                // tidak punya afterprint. afterprint yang datang
                // terlambat tetap memicu konfirmasi; untuk browser
                // yang memang tanpa afterprint, tombol manual
                // "Catat cetakan ini" dimunculkan (tanpa cetak ulang).
                if (pengingatAfterprint) { clearTimeout(pengingatAfterprint); }
                pengingatAfterprint = setTimeout(function () {
                    if (menungguDialogSelesai) {
                        if (tombolManual) { tombolManual.hidden = false; }
                        alert('Bila dialog cetak sudah selesai dan surat benar-benar tercetak/tersimpan, gunakan tombol "Catat cetakan ini" yang kini tampil untuk mencatatnya di Riwayat Audit — jangan cetak ulang hanya untuk pencatatan. Bila dialog cetak masih terbuka, selesaikan dulu; konfirmasi pencatatan tetap diminta sesudah dialog selesai.');
                    }
                }, 60000);
            });

            // Konfirmasi pencatatan yang sama untuk afterprint
            // (termasuk yang terlambat sesudah timer) dan tombol
            // manual browser tanpa afterprint.
            function mintaKonfirmasiCetak() {
                if (!menungguDialogSelesai) { return; }
                menungguDialogSelesai = false;
                if (pengingatAfterprint) { clearTimeout(pengingatAfterprint); pengingatAfterprint = null; }
                if (tombolManual) { tombolManual.hidden = true; }
                if (!window.confirm('Apakah surat benar-benar tercetak atau tersimpan sebagai PDF? Klik OK untuk mencatatnya sebagai cetak di Riwayat Audit; klik Batal bila dialog cetak tadi dibatalkan (tidak akan tercatat).')) {
                    // Hunt 30 C-r11: Batal bisa saja salah klik
                    // padahal surat tercetak — beri jalan pulih
                    // TANPA cetak ulang. Keadaan menunggu + token
                    // percobaan yang sama dipertahankan; tombol
                    // manual memicu konfirmasi yang sama lagi, jadi
                    // dialog yang benar-benar dibatalkan tetap tidak
                    // tercatat kecuali admin mengonfirmasi ulang.
                    menungguDialogSelesai = true;
                    if (tombolManual) {
                        tombolManual.textContent = 'Salah klik Batal? Catat cetakan ini';
                        tombolManual.hidden = false;
                    }
                    return;
                }
                fetch(form.action, {
                    method: 'POST',
                    body: (function () {
                        var fd = new FormData(form);
                        fd.append('konfirmasi_cetak', '1');
                        if (tokenPercobaanCetak) { fd.append('token_percobaan_cetak', tokenPercobaanCetak); }
                        return fd;
                    })(),
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin'
                }).then(function (respons) {
                    // Hunt 30 C-S2: respons.ok saja TIDAK cukup —
                    // redirect must_change/ganti kata sandi yang
                    // diikuti fetch menjadi 200 HTML halaman lain,
                    // bukan bukti pencatatan sampai server (pola
                    // warna aksen admin-settings.js). Tuntut JSON
                    // ok === true; selain itu cabang gagal di bawah
                    // (alert + tombol manual), tanpa penanda kaki
                    // "cetak ulang" palsu.
                    if (!respons.ok) { throw new Error('cetak gagal dicatat'); }
                    return respons.json().catch(function () { return null; });
                }).then(function (data) {
                    if (!data || data.ok !== true) { throw new Error('cetak gagal dicatat'); }
                    // Tercatat terverifikasi: percobaan selesai,
                    // token dibuang (dialog berikutnya token baru).
                    tokenPercobaanCetak = null;
                    // Hunt 32 C-r01: sesudah pencatatan terverifikasi
                    // APA PUN hasilnya (termasuk cetakan pertama),
                    // kaki DOM diperbarui menjadi keadaan "cetak
                    // ulang" untuk cetakan BERIKUTNYA dari halaman
                    // yang sama tanpa muat ulang — salinan fisik yang
                    // baru keluar tidak terpengaruh perubahan DOM
                    // sesudah dialog, tetapi cetakan kedua tidak lagi
                    // keluar tanpa label padahal audit mencatatnya
                    // sebagai cetak ulang. Catatan layar "belum tentu
                    // pernah dicetak" juga dicabut: pencatatan cetak
                    // kini sudah ada (tercatat di Riwayat Audit).
                    var catatanBelumTentu = document.getElementById('lc-surat-catatan-belum-tentu');
                    if (catatanBelumTentu) { catatanBelumTentu.remove(); }
                    var kaki = document.getElementById('lc-surat-kaki');
                    if (kaki && kaki.textContent.indexOf('cetak ulang') === -1) {
                        var kuat = document.createElement('strong');
                        kuat.textContent = 'cetak ulang';
                        var catatan = document.createElement('span');
                        catatan.className = 'lc-surat-no-print';
                        catatan.textContent = ' — pencatatan cetak surat ini sudah tercatat di Riwayat Audit; cetakan berikutnya dari halaman ini adalah cetak ulang';
                        kaki.appendChild(document.createTextNode(' Surat ini adalah '));
                        kaki.appendChild(kuat);
                        kaki.appendChild(catatan);
                        kaki.appendChild(document.createTextNode('; tanggal dan penanda tangan mengikuti halaman surat ini saat dibuka.'));
                    }
                }).catch(function () {
                    // Pencatatan gagal terkirim/tidak terverifikasi:
                    // tawarkan tombol manual untuk mencoba mencatat
                    // lagi TANPA cetak ulang, dengan token percobaan
                    // yang sama (Hunt 30 A-r09/B-r13 — retry aman,
                    // cetakan yang sama tidak tercatat dua kali
                    // walau POST pertama sebenarnya sampai server).
                    menungguDialogSelesai = true;
                    if (tombolManual) {
                        tombolManual.textContent = 'Catat cetakan ini';
                        tombolManual.hidden = false;
                    }
                    alert('Surat sudah tercetak, tetapi pencatatan cetaknya gagal atau tidak terverifikasi — periksa koneksi/sesi Anda (bila diminta ganti kata sandi atau sesi berakhir, selesaikan itu dulu). Catatan cetak di Riwayat Audit mungkin belum ada untuk cetakan ini; gunakan tombol "Catat cetakan ini" untuk mencoba mencatatnya lagi — mencoba lagi aman, cetakan yang sama tidak akan tercatat dua kali. Jangan cetak ulang hanya untuk pencatatan.');
                });
            }

            window.addEventListener('afterprint', mintaKonfirmasiCetak);
            if (tombolManual) { tombolManual.addEventListener('click', mintaKonfirmasiCetak); }
        })();
    </script>
</body>
</html>
