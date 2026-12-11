{{--
    Kotak "Hasil Analisis" (Agen AI Tahap 2, Langkah 5) — human-in-the-loop.

    Tampil HANYA bila laporan sudah dianalisis (ai_analyzed_at terisi).
    Dipakai di admin/reports/show.blade.php DAN admin/reports/edit.blade.php.
    TIDAK PERNAH dipakai di view publik mana pun — hasil analisis hanya
    untuk admin.

    Isi: badge mode (Dianalisis Gemini / Mode Aturan), waktu analisis,
    kategori saran (+ catatan bila berbeda dari pilihan warga), urgensi
    saran, checklist kelengkapan, rekomendasi, instansi tujuan efektif
    (atau "belum ada instansi otomatis" bila tidak ada), dan instansi
    dari kategori saran (atau "kategori saran tidak punya instansi").
--}}
@if ($report->ai_analyzed_at)
    @php
        $aiKategori = $report->aiCategory;
        $aiUrgensiLabel = \App\Models\Report::urgencyLabels()[$report->ai_urgency] ?? '—';
        $aiKelengkapan = is_array($report->ai_completeness) ? $report->ai_completeness : [];
        $aiKelengkapanItems = is_array($aiKelengkapan['items'] ?? null) ? $aiKelengkapan['items'] : [];
        $aiInstansi = $aiKategori?->institution?->name;
        $dinasEfektifNama = $report->dinasEfektif()?->name;
    @endphp
    <section class="lc-panel lc-rise" style="--d:80ms" aria-label="Hasil analisis" id="hasil-analisis-ai">
        <div class="lc-ai-box">
            <div class="lc-ai-head">
                <b>Hasil Analisis</b>
                {{-- H12-r06: ai_mode null (mis. tulis manual/seeder) bukan
                     "Mode Aturan" — tampilkan '—' supaya badge tidak
                     mengklaim analisis yang tidak pernah berjalan. --}}
                <span class="lc-ai-conf">{{ $report->ai_mode === 'gemini' ? 'Dianalisis Gemini' : ($report->ai_mode === 'aturan' ? 'Mode Aturan' : '—') }}</span>
            </div>
            {{-- H18-r06: penyebab terakhir Mode Aturan, supaya admin
                 bisa membedakan "kunci belum diisi" dari "kuota Gemini
                 habis" (429) — dua penyebab dengan tindakan berbeda.
                 Hanya tampil bila mode-nya Aturan; tanpa kunci, tanpa
                 kegagalan tercatat, dan tanpa perubahan perilaku
                 analisis (tetap fail-closed ke hasil aturan). --}}
            @if ($report->ai_mode === 'aturan')
                @php($geminiGagal = \App\Services\AiAgent\GeminiClient::kegagalanTerakhir())
                @if (trim((string) config('services.gemini.key')) === '')
                    {{-- Hunt 29 C-r6: config dibaca SEKARANG untuk
                         analisis LAMA — redaksi keadaan saat ini,
                         bukan klaim sebab historis. --}}
                    <p class="lc-note">Mode Aturan — kunci Gemini belum diisi saat ini (keadaan sekarang; belum tentu sebab Mode Aturan saat analisis ini dibuat). Isi GEMINI_API_KEY supaya analisis berikutnya memakai AI.</p>
                @elseif ($geminiGagal !== null)
                    @php($waktuGagalGemini = \Carbon\Carbon::parse($geminiGagal['waktu']))
                    {{-- Hunt 29 C-r6: "berdekatan" hanya kegagalan
                         sebelum/saat analisis (maks. 1 jam sebelumnya);
                         kegagalan SESUDAH analisis bukan penyebabnya. --}}
                    @php($selisihGagalDetik = $report->ai_analyzed_at ? $waktuGagalGemini->timestamp - $report->ai_analyzed_at->timestamp : null)
                    <p class="lc-note">Mode Aturan — catatan sistem (global, bukan khusus laporan ini): kegagalan Gemini terakhir di sistem @if (($geminiGagal['status'] ?? 0) === 429) kuota Gemini habis @elseif (($geminiGagal['status'] ?? 0) === 0) tidak dapat dihubungi @else gagal (HTTP {{ $geminiGagal['status'] }}) @endif pada {{ $waktuGagalGemini->translatedFormat('d F Y, H:i') }} WIB{{ $selisihGagalDetik !== null && $selisihGagalDetik <= 0 && $selisihGagalDetik >= -3600 ? ' — berdekatan dengan waktu analisis laporan ini' : ($selisihGagalDetik !== null && $selisihGagalDetik > 0 ? ' — kegagalan ini terjadi sesudah analisis laporan ini, jadi bukan penyebab Mode Aturan laporan ini' : ' — tidak berdekatan dengan waktu analisis laporan ini, jadi belum tentu penyebab Mode Aturan laporan ini') }}.</p>
                @endif
            @endif
            <div class="lc-ai-rows">
                <div class="lc-ai-row"><span>Waktu analisis</span><b>{{ $report->ai_analyzed_at->translatedFormat('d F Y, H:i') }} WIB</b></div>
                <div class="lc-ai-row">
                    <span>Kategori saran</span>
                    <b>{{ $aiKategori?->name ?? '—' }}@if ($aiKategori && $report->category && (int) $aiKategori->id !== (int) $report->category_id) (pilihan warga: {{ $report->category->name }})@endif</b>
                </div>
                <div class="lc-ai-row">
                    <span>Urgensi saran</span>
                    <b @if ($aiUrgensiLabel === 'Tinggi') class="lc-red" @endif>{{ $aiUrgensiLabel }}</b>
                </div>
                {{-- Hunt 29 C-r6: label cadangan PER BARIS — kategori
                     saran tanpa instansi bukan "belum ada instansi
                     otomatis" (baris efektif bisa terisi dari
                     kategori laporan/pilihan manual). --}}
                <div class="lc-ai-row"><span>Instansi tujuan (efektif)</span><b>{{ $dinasEfektifNama ?? 'belum ada instansi otomatis' }}</b></div>
                <div class="lc-ai-row"><span>Instansi dari kategori saran</span><b>{{ $aiInstansi ?? ($aiKategori ? 'kategori saran tidak punya instansi' : 'tidak ada kategori saran') }}</b></div>
            </div>
            @if ($aiKelengkapanItems !== [])
                <div class="lc-checklist" style="margin-top:12px">
                    <h3>Kelengkapan</h3>
                    <ul>
                        @foreach ($aiKelengkapanItems as $item)
                            <li>
                                @if (! empty($item['ok'])) <span class="lc-check lc-check--ok" aria-hidden="true">✓</span> @else <span class="lc-check lc-check--no" aria-hidden="true">✗</span> @endif
                                {{ $item['label'] ?? '—' }}
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <p class="lc-ai-rekom-label">Rekomendasi</p>
            {{-- Hunt 27 B-r9: rekomendasi ditulis saat laporan belum
                 diteruskan; sesudah diteruskan/selesai/ditolak kalimatnya
                 basi ("belum diteruskan dan belum ditangani") — sembunyikan
                 dan jelaskan, jangan tampilkan seolah keadaan sekarang. --}}
            @if (in_array($report->status, [\App\Models\Report::STATUS_TERUSKAN, \App\Models\Report::STATUS_SELESAI, \App\Models\Report::STATUS_TOLAK], true) && $report->ai_recommendation)
                <p class="lc-ai-rekom"><strong>Rekomendasi historis</strong> (dibuat pada tahap pemeriksaan awal; status sekarang: {{ \App\Models\Report::statusLabels()[$report->status] ?? $report->status }}): {{ $report->ai_recommendation }}</p>
            @elseif ($report->ai_recommendation)
                <p class="lc-ai-rekom">{{ $report->ai_recommendation }}</p>
            @else
                <p class="lc-ai-rekom">Tidak ada rekomendasi dari analisis ini.</p>
            @endif
            {{-- ZIP #121: panel Jejak Agen AI — langkah yang dijalankan
                 agen (urutan + hasil + alasan), hanya untuk admin.
                 Laporan lama tanpa jejak tampil jujur, tidak dikarang. --}}
            <p class="lc-ai-rekom-label">Jejak Agen AI</p>
            @php($aiJejak = is_array($report->ai_trace) ? $report->ai_trace : null)
            @php($aiLangkah = is_array($aiJejak['langkah'] ?? null) ? $aiJejak['langkah'] : [])
            @if ($aiLangkah !== [])
                <ol class="lc-ai-jejak">
                    @foreach ($aiLangkah as $langkah)
                        <li>
                            <b>{{ $langkah['judul'] ?? 'Langkah analisis' }}</b>
                            <span class="lc-ai-jejak-hasil">{{ $langkah['hasil'] ?? '—' }}</span>
                            <span class="lc-ai-jejak-alasan">Alasan: {{ $langkah['alasan'] ?? 'Tidak ada alasan tercatat untuk langkah ini.' }}</span>
                        </li>
                    @endforeach
                </ol>
            @else
                <p class="lc-ai-rekom">Jejak tidak tersedia untuk analisis lama — analisis ini dibuat sebelum jejak langkah dicatat. Jalankan ulang analisis untuk melihat jejak langkahnya.</p>
            @endif
            {{-- ZIP #122: laporan mirip (kemungkinan ganda) +
                 keputusan admin abaikan/gabungkan. --}}
            @include('partials.duplicate-marks')
            <p class="lc-note">Hasil analisis — hanya untuk admin. Keputusan akhir tetap di tangan admin.</p>
        </div>
    </section>
@elseif ($report->duplicateMarks()->exists() || $report->duplicateMarksDari()->exists())
    {{-- ZIP #122: laporan ini belum dianalisis, tetapi analisis
         laporan lain menandainya sebagai mirip — tanda tetap
         ditampilkan jujur untuk admin, tanpa klaim analisis
         laporan ini sendiri. --}}
    <section class="lc-panel lc-rise" style="--d:80ms" aria-label="Laporan mirip" id="laporan-mirip">
        <div class="lc-ai-box">
            @include('partials.duplicate-marks')
            <p class="lc-note">Hanya untuk admin. Keputusan akhir tetap di tangan admin.</p>
        </div>
    </section>
@endif
