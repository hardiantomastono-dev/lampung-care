<?php

namespace Tests\Unit\AiAgent;

use App\Models\Category;
use App\Models\Report;
use Illuminate\Support\Facades\Schema;

/**
 * Langkah 1 — Fondasi data Agen AI: migrasi kolom ai_* di reports,
 * relasi aiCategory, dan larangan mass assignment kolom ai_*.
 */
class AiAnalysisMigrationTest extends AiAgentTestCase
{
    /** Migrasi menambah kelima kolom ai_* ke tabel reports. */
    public function test_migrasi_menambah_kolom_ai(): void
    {
        $this->assertTrue(Schema::hasColumn('reports', 'ai_category_id'));
        $this->assertTrue(Schema::hasColumn('reports', 'ai_urgency'));
        $this->assertTrue(Schema::hasColumn('reports', 'ai_completeness'));
        $this->assertTrue(Schema::hasColumn('reports', 'ai_mode'));
        $this->assertTrue(Schema::hasColumn('reports', 'ai_analyzed_at'));
    }

    /** Relasi aiCategory bekerja (kategori saran AI). */
    public function test_relasi_ai_category_bekerja(): void
    {
        $report = $this->createReport();
        $keamanan = Category::where('slug', 'keamanan')->first();

        $report->tulisKolomInternal(['ai_category_id' => $keamanan->id]);

        $this->assertSame('keamanan', $report->fresh()->aiCategory->slug);
        // Kategori pilihan warga (category_id) TIDAK ikut berubah.
        $this->assertSame($this->category->id, $report->fresh()->category_id);
    }

    /** Kolom ai_* TIDAK bisa diisi lewat mass assignment. */
    public function test_kolom_ai_tidak_bisa_diisi_lewat_mass_assignment(): void
    {
        $report = $this->createReport([
            'ai_mode' => 'aturan',
            'ai_urgency' => 'tinggi',
            'ai_category_id' => Category::where('slug', 'keamanan')->first()->id,
            'ai_completeness' => ['lengkap' => true],
            'ai_analyzed_at' => now(),
        ]);

        $segar = $report->fresh();

        $this->assertNull($segar->ai_mode);
        $this->assertNull($segar->ai_urgency);
        $this->assertNull($segar->ai_category_id);
        $this->assertNull($segar->ai_completeness);
        $this->assertNull($segar->ai_analyzed_at);
    }

    /** Jalur tepercaya (tulisKolomInternal) BISA menulis kolom ai_*. */
    public function test_jalur_tepercaya_bisa_menulis_kolom_ai(): void
    {
        $report = $this->createReport();
        $waktu = now();

        $report->tulisKolomInternal([
            'ai_category_id' => Category::where('slug', 'kesehatan')->first()->id,
            'ai_urgency' => 'tinggi',
            'ai_completeness' => ['lengkap' => false, 'kurang' => ['Foto bukti ada']],
            'ai_mode' => 'aturan',
            'ai_analyzed_at' => $waktu,
        ]);

        $segar = $report->fresh();

        $this->assertSame('kesehatan', $segar->aiCategory->slug);
        $this->assertSame('tinggi', $segar->ai_urgency);
        $this->assertSame(['lengkap' => false, 'kurang' => ['Foto bukti ada']], $segar->ai_completeness);
        $this->assertSame('aturan', $segar->ai_mode);
        // Bandingkan sampai detik: SQLite menyimpan timestamp tanpa
        // mikrodetik, jadi equalTo() (presisi mikrodetik) gagal walau
        // nilainya sama.
        $this->assertSame($waktu->format('Y-m-d H:i:s'), $segar->ai_analyzed_at->format('Y-m-d H:i:s'));
    }

    /** ai_* juga tidak ada di $fillable model (pemeriksaan langsung). */
    public function test_kolom_ai_tidak_ada_di_fillable(): void
    {
        $fillable = (new Report())->getFillable();

        foreach (['ai_category_id', 'ai_urgency', 'ai_completeness', 'ai_mode', 'ai_analyzed_at'] as $kolom) {
            $this->assertNotContains($kolom, $fillable, "Kolom {$kolom} tidak boleh ada di \$fillable.");
        }
    }
}
