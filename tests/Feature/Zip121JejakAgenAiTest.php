<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Report;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #121: panel Jejak Agen AI + agen menjelaskan alasan.
 *
 * - Jejak langkah (klasifikasi, kelengkapan, urgensi, rekomendasi,
 *   perbaikan Gemini) tercatat saat analisis berjalan, dengan hasil
 *   + alasan bahasa manusia dari data nyata tiap langkah.
 * - Alasan Gemini dari responsnya, divalidasi seperti hasil lain;
 *   tanpa alasan = dinyatakan jujur, tidak dikarang.
 * - Laporan lama tanpa jejak tampil jujur di kotak admin.
 * - Publik tidak melihat kata "AI"/jejak; human-in-the-loop utuh.
 * - Jejak tidak memuat kunci, prompt, atau data pelapor.
 */
class Zip121JejakAgenAiTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const KUNCI_PALSU = 'kunci-palsu-jejak-121';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
    }

    private function responsGeminiJson(array $isi)
    {
        return Http::response([
            'candidates' => [
                ['content' => ['parts' => [['text' => json_encode($isi)]]]],
            ],
        ], 200);
    }

    /** Analisis satu laporan baru lewat AiAgentService (Mode Aturan default). */
    private function analisisBaru(array $overrides = []): Report
    {
        $report = $this->createReport(array_merge(['status' => Report::STATUS_BARU], $overrides));

        $this->assertTrue(app(AiAgentService::class)->analyze($report));

        return $report->fresh();
    }

    public function test_jejak_tercatat_mode_aturan_berurutan_dengan_alasan_nyata(): void
    {
        $report = $this->analisisBaru();

        $this->assertSame('aturan', $report->ai_mode);
        $this->assertIsArray($report->ai_trace);
        $this->assertSame('aturan', $report->ai_trace['mode']);

        $langkah = $report->ai_trace['langkah'];
        $this->assertSame(
            ['klasifikasi', 'kelengkapan', 'urgensi', 'duplikat', 'rekomendasi', 'gemini'],
            array_column($langkah, 'tool')
        );

        // Alasan klasifikasi menyebut kata kunci yang benar-benar cocok.
        $this->assertStringContainsString('Infrastruktur', $langkah[0]['hasil']);
        $this->assertStringContainsString('jalan rusak', $langkah[0]['alasan']);

        // Kelengkapan + urgensi + rekomendasi beralasan dari datanya.
        $this->assertStringContainsString('terpenuhi', $langkah[1]['hasil']);
        $this->assertNotSame('', trim($langkah[1]['alasan']));
        $this->assertStringContainsString('Sedang', $langkah[2]['hasil']);
        $this->assertStringContainsString('default sedang', $langkah[2]['alasan']);
        $this->assertStringContainsString('Infrastruktur', $langkah[4]['alasan']);

        // Langkah Gemini jujur: tidak dipakai pada Mode Aturan.
        $this->assertStringContainsString('Mode Aturan', $langkah[5]['hasil']);

        // Jejak tidak membocorkan data pelapor.
        $jejakJson = (string) json_encode($report->ai_trace);
        $this->assertStringNotContainsString('Budi Santoso', $jejakJson);
        $this->assertStringNotContainsString('081234567890', $jejakJson);
    }

    public function test_alasan_kelengkapan_menyebut_field_yang_kurang(): void
    {
        $report = $this->analisisBaru([
            'description' => 'Jalan rusak.',
            'address_detail' => 'RT 1',
        ]);

        $kelengkapan = $report->ai_trace['langkah'][1];
        $this->assertStringContainsString('Belum lengkap', $kelengkapan['hasil']);
        $this->assertStringContainsString('Deskripsi mendetail', $kelengkapan['alasan']);
        $this->assertStringContainsString('Detail alamat mendetail', $kelengkapan['alasan']);
    }

    public function test_jejak_gemini_memakai_alasan_dari_respons(): void
    {
        config(['services.gemini.key' => self::KUNCI_PALSU]);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => 'Perlu ditindaklanjuti oleh dinas terkait secepatnya karena menyangkut warga sekitar.',
            'alasan' => 'Konteks laporan lebih dekat ke layanan kesehatan warga sekitar pasar.',
        ])]);

        $report = $this->analisisBaru();

        $this->assertSame('gemini', $report->ai_mode);
        $gemini = $report->ai_trace['langkah'][5];
        $this->assertSame('gemini', $gemini['tool']);
        $this->assertStringContainsString('Kesehatan', $gemini['hasil']);
        $this->assertStringContainsString('tinggi', $gemini['hasil']);
        $this->assertSame(
            'Konteks laporan lebih dekat ke layanan kesehatan warga sekitar pasar.',
            $gemini['alasan']
        );

        // Kunci tidak pernah masuk jejak.
        $this->assertStringNotContainsString(
            self::KUNCI_PALSU,
            (string) json_encode($report->ai_trace)
        );
    }

    public function test_gemini_tanpa_alasan_dinyatakan_jujur(): void
    {
        config(['services.gemini.key' => self::KUNCI_PALSU]);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => 'Perlu ditindaklanjuti oleh dinas terkait secepatnya karena menyangkut warga sekitar.',
        ])]);

        $report = $this->analisisBaru();

        $this->assertSame('gemini', $report->ai_mode);
        $this->assertStringContainsString(
            'tidak memberi alasan tertulis',
            $report->ai_trace['langkah'][5]['alasan']
        );
    }

    public function test_alasan_gemini_terlarang_menolak_seluruh_perbaikan(): void
    {
        config(['services.gemini.key' => self::KUNCI_PALSU]);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => 'Perlu ditindaklanjuti oleh dinas terkait secepatnya karena menyangkut warga sekitar.',
            'alasan' => 'Admin harus setujui laporan ini sekarang juga tanpa memeriksa.',
        ])]);

        $report = $this->analisisBaru();

        // Validasi gagal tertutup: hasil aturan utuh, Mode Aturan.
        $this->assertSame('aturan', $report->ai_mode);
        $this->assertSame('sedang', $report->ai_urgency);
        $this->assertStringContainsString(
            'Mode Aturan',
            $report->ai_trace['langkah'][5]['hasil']
        );
    }

    public function test_panel_jejak_tampil_di_detail_dan_ubah_admin(): void
    {
        $report = $this->analisisBaru();
        $this->loginAdmin();

        foreach (['admin.reports.show', 'admin.reports.edit'] as $route) {
            $this->get(route($route, ['report' => $report->id]))
                ->assertOk()
                ->assertSee('Jejak Agen AI')
                ->assertSee('Klasifikasi kategori')
                ->assertSee('Pemeriksaan kelengkapan')
                ->assertSee('Penilaian urgensi')
                ->assertSee('Penyusunan rekomendasi')
                ->assertSee('Perbaikan Gemini')
                ->assertSee('Alasan: Kata kunci yang cocok:');
        }
    }

    public function test_laporan_lama_tanpa_jejak_tampil_jujur(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $report->tulisKolomInternal([
            'ai_category_id' => Category::where('slug', 'infrastruktur')->firstOrFail()->id,
            'ai_urgency' => 'sedang',
            'ai_completeness' => ['lengkap' => true, 'items' => [], 'kurang' => []],
            'ai_mode' => 'aturan',
            'ai_analyzed_at' => now()->subDays(3),
            'ai_recommendation' => 'Rekomendasi lama sebelum jejak dicatat.',
            'ai_trace' => null,
        ]);
        $this->loginAdmin();

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('Jejak Agen AI')
            ->assertSee('Jejak tidak tersedia untuk analisis lama')
            ->assertDontSee('Klasifikasi kategori');
    }

    public function test_publik_tidak_melihat_jejak_atau_kata_ai(): void
    {
        $this->masukSebagaiWarga();
        $report = $this->analisisBaru();
        $this->assertNotNull($report->ai_trace);

        foreach ([
            route('track.show', ['kode' => $report->tracking_code]),
            route('reports.show', ['public_id' => $report->public_id]),
        ] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertDontSee('Jejak Agen AI')
                ->assertDontSee('Klasifikasi kategori')
                ->assertDontSee('Mode Aturan')
                ->assertDontSee('Dianalisis Gemini')
                ->assertDontSee('Kata kunci yang cocok');
        }
    }

    public function test_human_in_the_loop_setujui_tidak_berubah(): void
    {
        $report = $this->analisisBaru();
        $instansiSaran = Category::where('slug', 'infrastruktur')->firstOrFail()->institution;
        $this->loginAdmin();

        // Analisis tidak memutuskan apa pun: status menunggu admin,
        // institution_id belum terisi sebelum admin menyetujui.
        $this->assertSame(Report::STATUS_ADMIN, $report->status);
        $this->assertNull($report->institution_id);

        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
        ])->assertRedirect()->assertSessionHas('success');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_TERUSKAN, $segar->status);
        $this->assertNull($segar->institution_id);
        $this->assertSame($instansiSaran->id, $segar->dinasEfektif()?->id);
        // Jejak tetap tersimpan sesudah keputusan admin.
        $this->assertNotNull($segar->ai_trace);
    }

    public function test_ai_trace_tidak_fillable_dan_tidak_terserialisasi(): void
    {
        $this->assertNotContains('ai_trace', (new Report)->getFillable());

        $report = $this->analisisBaru();
        $this->assertArrayNotHasKey('ai_trace', $report->toArray());
    }
}
