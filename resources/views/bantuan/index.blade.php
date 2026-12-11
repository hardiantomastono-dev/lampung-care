{{-- Bantuan — halaman sendiri (Tugas 3). Sebelumnya seksi #bantuan +
     #faqTanya tinggal di /tentang; dipindah ke sini. Dua perbaikan
     saat pindah: (1) langkah "Tekan menu Aspirasi di bagian bawah
     layar" sudah kedaluwarsa (bottom nav hanya Beranda/Lapor/Lacak)
     → "Tekan menu Lapor"; (2) Hunt 21 M11: seluruh website wajib daftar +
     verifikasi email + masuk berkode; Riwayat Saya menampilkan
     laporan akun, kode lacak + WA tetap untuk laporan lama.
     Hunt 22 M6: halaman ini terbuka untuk tamu (panduan umum,
     tanpa data pribadi/pengumuman sensitif). --}}
@extends('layouts.app')

@section('title', 'Bantuan — Lampung Care')

{{-- ZIP #129: halaman tersendiri tanpa header/menu website. --}}
@section('tanpa-header', '1')

@section('content')
    <div class="v on pg" id="v-bantuan">
        @php($tamuBantuan = ! auth('web')->check() && ! auth('admin')->check())
        @include('partials.back-button', ['fallback' => route('home'), 'label' => 'Kembali'])
        {{-- Panduan cara melapor bergambar (ZIP #78): 5 langkah sesuai
             alur nyata aplikasi. JUJUR: tidak ada janji balasan WA
             (tidak ada notifikasi WA ke pelapor) dan tidak ada janji
             waktu selesai — nomor WA dipakai untuk Riwayat Saya
             (bersama kode lacak). Status memakai 6 tahap yang sama
             dengan halaman Lacak. --}}
        <section class="panduansec" id="cara-melapor" aria-labelledby="cara-melapor-judul">
            <h2 class="sec" id="cara-melapor-judul">Cara Melapor</h2>
            <p class="lead2">Lima langkah dari membuat akun sampai laporan diperiksa admin dan dipantau statusnya (laporan bisa ditandai selesai, atau ditolak bila tidak lolos verifikasi). Melapor gratis, tetapi wajib punya akun: daftar, verifikasi email, lalu masuk dengan kode yang dikirim ke email Anda.</p>
            <div class="panduan-grid">
                <article class="panduan-step">
                    <span class="panduan-nomor" aria-hidden="true">1</span>
                    <span class="panduan-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><use href="#i-check"/></svg></span>
                    <h3>Daftar dan masuk</h3>
                    <p>Tekan <b>Daftar</b>, isi nama, email, nomor WhatsApp, dan kata sandi. Masukkan <b>kode verifikasi email</b> yang dikirim ke inbox Anda untuk mengaktifkan akun, lalu <b>Masuk</b> — setiap kali masuk, kode masuk baru dikirim ke email dan wajib dimasukkan.</p>
                </article>
                <article class="panduan-step">
                    <span class="panduan-nomor" aria-hidden="true">2</span>
                    <span class="panduan-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><use href="#i-doc"/></svg></span>
                    <h3>Isi form Lapor</h3>
                    <p>Tekan menu <b>Lapor</b> dan isi formulir: <b>nama boleh dikosongkan</b>, <b>nomor WhatsApp wajib</b>, pilih <b>kecamatan</b> dan <b>desa</b>, isi <b>detail alamat</b>, pilih <b>jenis masalah</b>, tulis <b>judul laporan</b> dan <b>ceritakan masalahnya</b>, lalu lampirkan <b>foto bukti</b> (wajib).</p>
                </article>
                <article class="panduan-step">
                    <span class="panduan-nomor" aria-hidden="true">3</span>
                    <span class="panduan-illus" aria-hidden="true"><svg class="panduan-qr" viewBox="0 0 24 24"><rect x="1" y="1" width="7" height="7"/><rect x="3" y="3" width="3" height="3"/><rect x="16" y="1" width="7" height="7"/><rect x="18" y="3" width="3" height="3"/><rect x="1" y="16" width="7" height="7"/><rect x="3" y="18" width="3" height="3"/><rect x="10" y="1" width="2" height="2"/><rect x="13" y="4" width="2" height="2"/><rect x="10" y="7" width="2" height="2"/><rect x="13" y="10" width="2" height="2"/><rect x="10" y="13" width="2" height="2"/><rect x="16" y="10" width="2" height="2"/><rect x="19" y="13" width="2" height="2"/><rect x="22" y="16" width="1" height="1"/><rect x="10" y="16" width="2" height="2"/><rect x="13" y="19" width="2" height="2"/><rect x="16" y="19" width="2" height="2"/><rect x="19" y="16" width="2" height="2"/><rect x="22" y="19" width="1" height="1"/><rect x="10" y="22" width="2" height="1"/></svg></span>
                    <h3>Simpan kode lacak</h3>
                    <p>Tekan <b>Kirim Laporan</b>, lalu di halaman <b>Laporan Berhasil Terkirim</b> simpan <b>kode lacak</b> yang muncul (contoh: LC-AB12CD34) — salin atau foto kodenya, karena halaman itu hanya bisa dibuka sebentar sesudah laporan terkirim. <b>Kode QR</b>-nya, bila tampil, ada di halaman yang sama — pindai untuk membuka halaman <b>Lacak</b> (wajib masuk; bila belum masuk di browser itu, masuk dulu lalu masukkan kode lacaknya — kode harus diketik ulang).</p>
                </article>
                <article class="panduan-step">
                    <span class="panduan-nomor" aria-hidden="true">4</span>
                    <span class="panduan-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><use href="#i-search"/></svg></span>
                    <h3>Cek status di Lacak atau Riwayat Saya</h3>
                    <p>Laporan yang Anda kirim saat masuk tampil di <b>Riwayat Saya</b> akun Anda. Untuk laporan lama, masukkan <b>kode lacak</b> di menu <b>Lacak</b>, atau buka <b>Riwayat Saya</b> dengan kode lacak dan nomor WhatsApp yang dipakai saat melapor.</p>
                </article>
                <article class="panduan-step">
                    <span class="panduan-nomor" aria-hidden="true">5</span>
                    <span class="panduan-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><use href="#i-check"/></svg></span>
                    <h3>Tunggu diteruskan ke instansi</h3>
                    <p>Laporan diperiksa admin, lalu disiapkan untuk diteruskan ke instansi terkait. Statusnya berubah tahap demi tahap: <b>Laporan diterima</b>, <b>Menunggu verifikasi</b>, <b>Menunggu verifikasi admin</b>, <b>Disetujui admin untuk diteruskan</b>, <b>Menunggu diteruskan ke instansi</b>, sampai <b>Selesai</b> — atau <b>Ditolak</b> bila tidak lolos verifikasi.</p>
                </article>
            </div>
            <p class="panduan-catatan">Tidak ada janji waktu selesai — pantau perkembangannya lewat menu <b>Lacak</b> dengan kode lacak Anda.</p>
        </section>
        {{-- Penjelasan keamanan visual (ZIP #127): langkah bernomor
             bahasa manusia + diagram alir sederhana. Isinya hanya
             perlindungan yang BENAR-BENAR ada di sistem (hash kata
             sandi, enkripsi data pelapor, kode masuk sekali pakai
             khusus warga, peran admin berjenjang) — tanpa detail
             teknis yang membantu penyerang (nama tabel/kolom,
             algoritma, nilai rahasia tidak disebut). --}}
        <section class="amansec" id="keamanan" aria-labelledby="keamanan-judul">
            <div class="aman-kepala">
                <img class="aman-maskot" src="{{ asset('images/maskot-gajah-melambai.webp') }}" alt="Maskot badak Lampung Care melambai" width="92" height="92" loading="lazy" decoding="async">
                <div>
                    <h2 class="sec" id="keamanan-judul">Bagaimana Data Anda Dijaga</h2>
                    <p class="lead2">Enam cara Lampung Care menjaga akun dan data warga — dijelaskan sederhana, tanpa istilah rumit.</p>
                </div>
            </div>
            <ol class="aman-alir" aria-label="Alur kata sandi: kata sandi Anda diblender menjadi hash, hash itulah yang tersimpan, dan saat masuk hasil blendernya dibandingkan">
                <li>
                    <div class="aman-kotak"><b>Kata sandi Anda</b><span>Yang Anda ketik saat daftar dan masuk.</span></div>
                    <span class="aman-panah" aria-hidden="true">&rarr;</span>
                </li>
                <li>
                    <div class="aman-kotak aman-kotak-utama"><b>Diblender jadi hash</b><span>Diubah menjadi deretan acak yang tidak bisa dikembalikan seperti semula.</span></div>
                    <span class="aman-panah" aria-hidden="true">&rarr;</span>
                </li>
                <li>
                    <div class="aman-kotak"><b>Hash yang tersimpan</b><span>Kata sandi aslinya sendiri tidak disimpan di mana pun.</span></div>
                    <span class="aman-panah" aria-hidden="true">&rarr;</span>
                </li>
                <li>
                    <div class="aman-kotak"><b>Saat Anda masuk</b><span>Ketikan Anda diblender lagi — hasil yang sama berarti kata sandinya benar.</span></div>
                </li>
            </ol>
            <div class="aman-grid">
                <article class="aman-step">
                    <span class="aman-nomor" aria-hidden="true">1</span>
                    <span class="aman-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 3h12l-1.5 9h-9zM8 12v3a4 4 0 0 0 8 0v-3M9 21h6M12 19v2"/></svg></span>
                    <h3>Kata sandi diblender (hash)</h3>
                    <p>Kata sandi Anda tidak disimpan apa adanya, melainkan diubah dulu menjadi <b>hash</b> — seperti buah yang diblender menjadi jus: jusnya tidak bisa dikembalikan menjadi buah utuh. Begitu juga hash, tidak bisa dikembalikan menjadi kata sandi asli Anda.</p>
                </article>
                <article class="aman-step">
                    <span class="aman-nomor" aria-hidden="true">2</span>
                    <span class="aman-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3M12 15v2"/></svg></span>
                    <h3>Server tidak tahu kata sandi asli</h3>
                    <p>Karena yang tersimpan hanya hasil blendernya, <b>tidak ada orang di Lampung Care yang bisa melihat kata sandi Anda</b> — termasuk admin. Saat Anda masuk, sistem hanya membandingkan hasil blender ketikan Anda dengan yang tersimpan.</p>
                </article>
                <article class="aman-step">
                    <span class="aman-nomor" aria-hidden="true">3</span>
                    <span class="aman-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="8" cy="15" r="5"/><path d="M11.5 11.5 20 3M16 7l3 3M13.5 9.5l2.5 2.5"/></svg></span>
                    <h3>Lupa kata sandi? Buat yang baru</h3>
                    <p>Bila Anda lupa, sistem <b>tidak mengirimkan kata sandi lama</b> — memang tidak ada yang bisa dikirim, karena kata sandi asli tidak pernah disimpan. Sebagai gantinya, kode dikirim ke email Anda untuk <b>membuat kata sandi baru</b>.</p>
                </article>
                <article class="aman-step">
                    <span class="aman-nomor" aria-hidden="true">4</span>
                    <span class="aman-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6z"/><path d="M9 12l2 2 4-4"/></svg></span>
                    <h3>Data warga terenkripsi</h3>
                    <p>Nama dan nomor WhatsApp pelapor disimpan dalam keadaan <b>terenkripsi</b> (terkunci dan teracak), dan tidak ditampilkan ke publik. Laporan yang belum diteruskan ke instansi juga disembunyikan foto, judul, dan ceritanya dari publik sampai lolos verifikasi admin.</p>
                </article>
                <article class="aman-step">
                    <span class="aman-nomor" aria-hidden="true">5</span>
                    <span class="aman-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 8l9 6 9-6"/></svg></span>
                    <h3>Kode masuk sekali pakai</h3>
                    <p>Setiap kali akun warga masuk, <b>kode masuk baru dikirim ke email</b> dan wajib dimasukkan. Kode itu <b>hanya bisa dipakai sekali</b> — sesudah dipakai atau kedaluwarsa, kode lama tidak berlaku lagi, jadi orang lain tidak bisa memakai ulang kode Anda.</p>
                </article>
                <article class="aman-step">
                    <span class="aman-nomor" aria-hidden="true">6</span>
                    <span class="aman-illus" aria-hidden="true"><svg viewBox="0 0 24 24"><use href="#i-user"/></svg></span>
                    <h3>Peran admin berjenjang</h3>
                    <p>Petugas di balik layar tidak semuanya punya akses yang sama. Ada <b>peran berjenjang</b> — dari yang hanya boleh melihat, yang memeriksa laporan, sampai yang mengelola petugas lain — sehingga tiap orang hanya bisa membuka yang memang menjadi tugasnya.</p>
                </article>
            </div>
            <p class="aman-catatan">Perlindungan di atas bekerja paling baik bila Anda ikut menjaga: jangan bagikan kata sandi dan kode masuk Anda kepada siapa pun, termasuk orang yang mengaku sebagai admin — admin Lampung Care tidak pernah memintanya.</p>
        </section>
        <section class="faqsec" id="bantuan">
            <h2 class="sec">Bantuan &amp; Tanya Jawab</h2>
            <p class="lead2">Panduan memakai Lampung Care untuk melaporkan dan memantau permasalahan di lingkungan Anda.</p>
            <div class="faq-grid">
                <div class="faq-card">
                    <h4>Cara Melapor</h4>
                    <ol class="howlist">
                        <li><b>Daftar</b> akun, verifikasi email dengan kode yang dikirim ke inbox Anda, lalu <b>Masuk</b> dengan kode masuk yang dikirim ke email (kode masuk diminta setiap kali masuk).</li>
                        <li>Tekan menu <b>Lapor</b>.</li>
                        <li>Periksa nama dan <b>nomor WhatsApp</b> yang terisi dari akun Anda (boleh diubah; nomor wajib — dipakai admin pemeriksa untuk tindak lanjut dan sebagai kunci verifikasi laporan lama), lalu pilih <b>Kecamatan</b> — pilihan Desa akan muncul mengikuti kecamatan yang dipilih. Nama boleh dikosongkan (opsional).</li>
                        <li>Pilih desa, isi <b>detail alamat</b> (wajib), lalu pilih jenis masalah. Tulis <b>judul laporan</b> (wajib, minimal 10 karakter) dan ceritakan masalahnya serinci mungkin: apa yang terjadi, di mana tepatnya, dan sejak kapan.</li>
                        <li>Lampirkan <b>foto bukti</b> kondisi di lokasi (wajib).</li>
                        <li>Tekan <b>Kirim Laporan</b>, lalu simpan kode lacak yang muncul (contoh: LC-AB12CD34).</li>
                    </ol>
                </div>
                <div class="faq-card">
                    <h4>Cara Melacak Laporan</h4>
                    <ol class="howlist">
                        <li>Tekan menu <b>Lacak</b> (di atas pada laptop, di bawah pada HP).</li>
                        <li>Masukkan kode lacak yang Anda terima setelah mengirim laporan (contoh: LC-AB12CD34).</li>
                        <li>Tekan <b>Lacak Laporan</b> — status penanganan laporan Anda akan tampil dalam 6 tahap: Laporan diterima, Menunggu verifikasi, Menunggu verifikasi admin, Disetujui admin untuk diteruskan, Menunggu diteruskan ke instansi, sampai Selesai — serta kemungkinan Ditolak bila laporan tidak lolos verifikasi.</li>
                    </ol>
                    <h4>Riwayat laporan Anda</h4>
                    <p class="faq-p">Laporan yang Anda kirim saat masuk tampil di <a href="{{ route('riwayat.index') }}"><b>Riwayat Saya</b></a> akun Anda. Simpan juga kode lacak yang Anda terima — kode itu dipakai memantau status lewat menu <b>Lacak</b> dan membuka laporan lama di Riwayat Saya bersama nomor WhatsApp saat melapor.</p>
                </div>
            </div>
            <div class="faq-card kontak-card">
                <h4>Kontak</h4>
                {{-- H20-r23: jangan arahkan pertanyaan kontak ke form
                     Lapor (itu form laporan masalah berfoto wajib —
                     pertanyaan akan jadi antrean laporan). Belum ada
                     kanal kontak resmi yang tersedia di situs ini;
                     jangan mengarang nomor/email. --}}
                <p class="faq-p">Kanal kontak khusus untuk pertanyaan saat ini <b>belum tersedia</b> di Lampung Care. Menu <b>Lapor</b> hanya untuk melaporkan permasalahan (bukan untuk pertanyaan), jadi jangan sampaikan pertanyaan lewat form itu. Status laporan Anda dapat selalu dicek lewat menu <b>Lacak</b> dengan kode lacak, atau tanyakan langsung ke perangkat desa/kecamatan setempat dengan menunjukkan kode lacak laporan Anda.</p>
            </div>
        </section>
        <section class="faqsec faqsec-tanya" id="faqTanya">
            <h3 class="sec">Pertanyaan yang Sering Diajukan</h3>
            <p class="lead2">Jawaban singkat untuk pertanyaan yang paling sering diajukan warga.</p>
            <div class="faq-list">
                <div class="faq-item"><b>Apakah melapor dikenakan biaya?</b><p>Tidak. Melapor melalui Lampung Care gratis.</p></div>
                <div class="faq-item"><b>Kenapa pilihan Desa belum muncul?</b><p>Pilih Kecamatan terlebih dahulu — daftar Desa akan terisi otomatis mengikuti kecamatan yang dipilih.</p></div>
                <div class="faq-item"><b>Apakah harus punya akun untuk melapor?</b><p>Ya, wajib. Seluruh website Lampung Care hanya bisa dibuka sesudah Anda daftar, memverifikasi email dengan kode yang dikirim ke inbox Anda, dan masuk dengan kode masuk yang dikirim ke email (kode masuk diminta setiap kali masuk) — kecuali halaman <b>Nomor Darurat</b> dan halaman <b>Bantuan</b> ini, yang bisa dibuka tanpa masuk. Sesudah masuk, tekan menu Lapor untuk melapor; laporan dari akun Anda tampil di Riwayat Saya.</p></div>
                <div class="faq-item"><b>Apa yang terjadi setelah saya melapor?</b><p>Laporan Anda masuk ke admin untuk diverifikasi; bila lolos verifikasi, laporan disiapkan untuk diteruskan ke instansi terkait. Pantau perkembangannya lewat menu Lacak dengan kode lacak Anda.</p></div>
                <div class="faq-item"><b>Apa arti angka statistik di Beranda, termasuk &ldquo;Total Laporan&rdquo;?</b><p>Angka statistik menghitung laporan warga yang masuk dan <b>tidak ditolak</b> — laporan berstatus Ditolak tidak dihitung. Laporan yang disembunyikan admin dari daftar admin tetap dihitung, sama seperti kartu dan pin laporan itu yang tetap tampil publik. Bila angka berlabel DATA DEMO, angka itu berasal dari laporan contoh, bukan laporan warga.</p></div>
                <div class="faq-item"><b>Bagaimana bila masalahnya darurat?</b><p>Centang pilihan <b>Laporan Darurat</b> di formulir Lapor — laporan Anda mendapat badge merah <b>Darurat</b> dan tampil di atas daftar laporan publik. Warna pin peta mengikuti status/kategori laporan, bukan tanda daruratnya.</p></div>
            </div>
        </section>
    </div>
@endsection
