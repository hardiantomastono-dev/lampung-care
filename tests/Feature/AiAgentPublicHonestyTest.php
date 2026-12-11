<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Services\AiAgent\AiAgentService;
use App\Services\AiAgent\GeminiClient;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Kejujuran publik Agen AI Tahap 2 (Langkah 6 RENCANA-AGEN-AI-TAHAP-2):
 * hasil analisis AI HANYA untuk admin — publik tidak pernah melihat
 * kata "AI", rekomendasi AI, atau kolom ai_*.
 *
 * - Form Lapor tidak menyebut AI.
 * - Halaman Lacak menampilkan "Menunggu Verifikasi" (bukan "Diperiksa AI").
 * - Halaman detail publik tidak memuat rekomendasi AI.
 * - API peta publik tidak memuat kolom ai_*.
 */
class AiAgentPublicHonestyTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        $this->seedLookupData();
    }

    /** Frasa yang tidak boleh muncul di halaman publik mana pun. */
    private const FRASA_AI_TERLARANG = [
        'Agen AI',
        'Diperiksa AI',
        'Hasil Analisis AI',
        'Mode Aturan',
        'Dianalisis Gemini',
        'Dianalisis agen',
    ];

    public function test_form_lapor_tidak_menyebut_ai(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $response = $this->get(route('reports.create'))->assertOk();

        foreach (self::FRASA_AI_TERLARANG as $frasa) {
            $response->assertDontSee($frasa);
        }

        $response->assertSee('Laporan Anda akan dibaca dan diproses');
    }

    public function test_lacak_menunggu_verifikasi_tanpa_kata_ai(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload())
            ->assertRedirectContains('/lapor/berhasil'); // ZIP #95

        $report = Report::firstOrFail();
        $this->assertSame(Report::STATUS_ADMIN, $report->status);
        $this->assertNotNull($report->ai_recommendation);

        $response = $this->get(route('track.show', ['kode' => $report->tracking_code]))
            ->assertOk();

        // Status menunggu_admin tampil publik sebagai 'Menunggu Admin'.
        $response->assertSee('Menunggu Admin');

        foreach (self::FRASA_AI_TERLARANG as $frasa) {
            $response->assertDontSee($frasa);
        }

        $response->assertDontSee($report->ai_recommendation);
    }

    public function test_lacak_tahap_diperiksa_ai_tampil_menunggu_verifikasi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Laporan yang masih dalam tahap diperiksa_ai: label publiknya
        // 'Menunggu Verifikasi' — tanpa kata "AI" (publicStatusLabels).
        $report = $this->createReport([
            'status' => Report::STATUS_AI,
            'title' => 'Jalan rusak parah di depan balai desa',
        ]);

        $response = $this->get(route('track.show', ['kode' => $report->tracking_code]))
            ->assertOk();

        $response->assertSee('Menunggu Verifikasi');

        foreach (self::FRASA_AI_TERLARANG as $frasa) {
            $response->assertDontSee($frasa);
        }
    }

    public function test_detail_publik_tidak_memuat_rekomendasi_ai(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload())
            ->assertRedirectContains('/lapor/berhasil'); // ZIP #95

        $report = Report::firstOrFail();

        $response = $this->get(route('reports.show', ['public_id' => $report->public_id]))
            ->assertOk();

        foreach (self::FRASA_AI_TERLARANG as $frasa) {
            $response->assertDontSee($frasa);
        }

        $response->assertDontSee($report->ai_recommendation);
    }

    public function test_lacak_gagal_analisis_tanpa_kata_ai(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Analisis GAGAL (GeminiClient melempar): catatan riwayat
        // pemulihan juga netral — lacak publik tetap tanpa kata "AI".
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        $this->app->bind(GeminiClient::class, function () {
            return new class extends GeminiClient
            {
                public function refine(Report $report, array $hasilAturan): ?array
                {
                    throw new \RuntimeException('Gemini meledak (tes)');
                }
            };
        });

        $this->assertFalse(app(AiAgentService::class)->analyze($report));

        $response = $this->get(route('track.show', ['kode' => $report->tracking_code]))
            ->assertOk();

        $response->assertSee('Verifikasi awal gagal, bisa diulang admin');

        foreach (self::FRASA_AI_TERLARANG as $frasa) {
            $response->assertDontSee($frasa);
        }

        $response->assertDontSee('Analisis AI gagal');
    }

    public function test_api_peta_publik_tidak_memuat_kolom_ai(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload())
            ->assertRedirectContains('/lapor/berhasil'); // ZIP #95

        $data = $this->get(route('api.map.markers'))->assertOk()->json();

        $this->assertIsArray($data);

        $periksa = function (array $node) use (&$periksa): void {
            foreach ($node as $kunci => $nilai) {
                $this->assertStringStartsNotWith(
                    'ai_',
                    (string) $kunci,
                    "API peta membocorkan kolom {$kunci}."
                );

                if (is_array($nilai)) {
                    $periksa($nilai);
                }
            }
        };

        $periksa($data);
    }
}
