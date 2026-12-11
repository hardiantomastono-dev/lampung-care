# app/Services/AiAgent — Agen AI pemeriksa laporan

Agen bekerja **di latar belakang, bukan chatbot**: tiap laporan baru
diperiksa otomatis, hasilnya + jejak langkahnya ditampilkan ke admin di
kotak "Hasil Analisis AI". Keputusan akhir selalu admin manusia
(human-in-the-loop) — agen tidak meneruskan/menolak laporan sendiri.
Panduan lengkap: `../../../PANDUAN-LENGKAP.md` Bab 6.

- `AiAgentService.php` — pengatur utama: menjalankan semua pemeriksaan,
  menulis hasil + jejak (`ai_trace`) ke laporan, status berjalan
  `baru_masuk` → `diperiksa_ai` → `menunggu_admin`.
- `ReportClassifier.php` — tool 1: klasifikasi kategori laporan.
- `CompletenessChecker.php` — tool 2: cek kelengkapan isi laporan.
- `UrgencyAssessor.php` — tool 3: nilai tingkat urgensi/mendesak.
- `RecommendationComposer.php` — tool 4: susun rekomendasi + dinas tujuan.
- `DuplicateDetector.php` — deteksi laporan ganda/mirip (hanya tanda
  untuk admin, tidak mengubah status apa pun).
- `GeminiClient.php` — pemanggil model Gemini bila `GEMINI_API_KEY` diisi
  di `.env`; tanpa kunci atau bila gagal, agen berjalan **Mode Aturan**
  (logika kata kunci di kode sendiri) dan mencatatnya jujur di jejak.
- `TeksPencarianNegasi.php` — alat bantu membaca teks (negasi kata kunci).

Kunci Gemini hanya dari `.env`, tidak pernah tampil di halaman/log/DB.
Publik tidak melihat kata "AI" (di lacak tertulis "Menunggu Verifikasi").
Peringatan pola dashboard ada di `../PeringatanPola.php`.
