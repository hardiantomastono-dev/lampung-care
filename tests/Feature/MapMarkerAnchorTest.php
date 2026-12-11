<?php

namespace Tests\Feature;

use App\Http\Controllers\MapController;
use App\Models\District;
use App\Models\Report;
use App\Models\User;
use App\Models\Village;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoReportSeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * S-01 — pin peta DIKUNCI ke jangkar resmi (titik tengah desa bila
 * ada datanya, bila tidak titik tengah kecamatan dari
 * config/district-coordinates.php), BUKAN lat/lng mentah laporan.
 *
 * Asal lat/lng: ReportController::store() TIDAK menerima lat/lng
 * dari input user dan TIDAK memakai geocoding — ia mengisi
 * koordinat dari titik tengah kecamatan (koordinatKecamatan).
 * Namun MapController::markerPublik() dulu memakai lat/lng mentah
 * laporan apa adanya, sehingga baris legacy / seeder demo (yang
 * koordinatnya sedikit meleset dari pusat kecamatan) tampil
 * sebagai pin yang drift. Tes di sini mengunci perilaku baru:
 * marker SELALU memakai jangkar, betapa pun anehnya lat/lng
 * yang tersimpan.
 *
 * Catatan: data koordinat DESA tidak ada di proyek ini (tabel
 * villages hanya punya id/district_id/name, dan tidak ada file
 * config/village-coordinates.php) — jadi jangkar yang aktif saat
 * ini adalah titik tengah kecamatan. Cabang desa diuji lewat
 * config() runtime (tanpa file), supaya aktif bila suatu saat
 * data resmi desa tersedia.
 */
class MapMarkerAnchorTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
    }

    /** Jangkar kecamatan distrik pertama (Bandar Sribhawono). */
    private function jangkarKecamatan(): array
    {
        $peta = config('district-coordinates');

        $this->assertIsArray($peta, 'config district-coordinates harus termuat.');
        $this->assertArrayHasKey($this->district->name, $peta);

        return [
            (float) $peta[$this->district->name]['latitude'],
            (float) $peta[$this->district->name]['longitude'],
        ];
    }

    private function markerUntuk(Report $report): ?array
    {
        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));

        return $markers->firstWhere('public_id', $report->public_id);
    }

    /** Login sebagai admin lewat actingAs (pola AdminDashboardTest). */
    private function loginSebagaiAdmin(): void
    {
        $this->seed([AdminSeeder::class]);
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->firstOrFail(), 'admin');
    }

    /** Marker admin di /admin/peta, dicari dari data view. */
    private function markerAdminUntuk(Report $report): ?array
    {
        $markers = $this->get('/admin/peta')->assertOk()->viewData('markers');

        $this->assertIsArray($markers, 'Halaman /admin/peta harus membawa data markers.');

        return collect($markers)->firstWhere('kode', $report->tracking_code);
    }

    public function test_marker_admin_memakai_jangkar_kecamatan_bukan_lat_lng_tersimpan(): void
    {
        // Keputusan user 2026-12-07 ("samakan aja"): pin admin
        // DIKUNCI ke jangkar yang sama dengan pin publik.
        $this->loginSebagaiAdmin();

        $report = $this->createReport([
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        [$lat, $lng] = $this->jangkarKecamatan();
        $marker = $this->markerAdminUntuk($report);

        $this->assertNotNull($marker, 'Laporan harus tetap punya marker admin.');
        $this->assertSame($lat, $marker['lat']);
        $this->assertSame($lng, $marker['lng']);
    }

    public function test_marker_admin_tanpa_jangkar_kecamatan_tidak_tampil(): void
    {
        $this->loginSebagaiAdmin();

        $distrikFiktif = District::create(['name' => 'Kecamatan Fiktif']);
        $desaFiktif = Village::create([
            'district_id' => $distrikFiktif->id,
            'name' => 'Desa Fiktif',
        ]);

        $report = $this->createReport([
            'district_id' => $distrikFiktif->id,
            'village_id' => $desaFiktif->id,
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        $this->assertNull($this->markerAdminUntuk($report));
    }

    public function test_marker_memakai_jangkar_kecamatan_bukan_lat_lng_tersimpan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // lat/lng "aneh" yang tersimpan di laporan (bukan pusat
        // kecamatan mana pun) — marker WAJIB menempel ke jangkar.
        $report = $this->createReport([
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        $this->assertSame(-5.123456, (float) $report->fresh()->latitude);

        [$lat, $lng] = $this->jangkarKecamatan();
        $marker = $this->markerUntuk($report);

        $this->assertNotNull($marker, 'Laporan harus tetap punya marker.');
        $this->assertSame($lat, $marker['lat']);
        $this->assertSame($lng, $marker['lng']);
    }

    public function test_marker_lat_lng_di_luar_lampung_timur_tetap_di_jangkar(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Koordinat tersimpan yang mustahil (0,0 — Teluk Guinea)
        // TIDAK BOLEH menjadi pin di tengah laut: pin tetap di
        // jangkar kecamatan laporan itu.
        $report = $this->createReport([
            'latitude' => 0.0,
            'longitude' => 0.0,
        ]);

        [$lat, $lng] = $this->jangkarKecamatan();
        $marker = $this->markerUntuk($report);

        $this->assertNotNull($marker);
        $this->assertSame($lat, $marker['lat']);
        $this->assertSame($lng, $marker['lng']);
    }

    public function test_marker_tanpa_jangkar_kecamatan_tidak_tampil(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Kecamatan yang TIDAK ada di config/district-coordinates.php:
        // daripada pin meleset, laporan TIDAK mendapat pin sama sekali.
        $distrikFiktif = District::create(['name' => 'Kecamatan Fiktif']);
        $desaFiktif = Village::create([
            'district_id' => $distrikFiktif->id,
            'name' => 'Desa Fiktif',
        ]);

        $report = $this->createReport([
            'district_id' => $distrikFiktif->id,
            'village_id' => $desaFiktif->id,
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        $this->assertNull(MapController::anchorCoordinates($report->fresh()));
        $this->assertNull($this->markerUntuk($report));
        $this->assertSame(0, count($this->getJson('/api/peta/markers')->json('markers')));
    }

    public function test_marker_memakai_jangkar_desa_bila_tersedia(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Bila suatu saat data koordinat desa tersedia (config
        // 'village-coordinates'), pin memakai titik tengah DESA —
        // lebih presisi daripada titik tengah kecamatan.
        config()->set('village-coordinates', [
            $this->district->name => [
                $this->village->name => ['latitude' => -5.2900, 'longitude' => 105.7600],
            ],
        ]);

        $report = $this->createReport([
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        $marker = $this->markerUntuk($report);

        $this->assertNotNull($marker);
        $this->assertSame(-5.29, $marker['lat']);
        $this->assertSame(105.76, $marker['lng']);
    }

    public function test_entri_desa_rusak_jatuh_ke_jangkar_kecamatan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Entri desa yang tidak valid (bukan angka) TIDAK BOLEH
        // menggugurkan pin — jatuh ke jangkar kecamatan.
        config()->set('village-coordinates', [
            $this->district->name => [
                $this->village->name => ['latitude' => 'rusak', 'longitude' => null],
            ],
        ]);

        $report = $this->createReport([
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        [$lat, $lng] = $this->jangkarKecamatan();
        $marker = $this->markerUntuk($report);

        $this->assertNotNull($marker);
        $this->assertSame($lat, $marker['lat']);
        $this->assertSame($lng, $marker['lng']);
    }

    public function test_lapor_http_menyimpan_jangkar_dan_marker_memakainya(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Jalur simpan (POST /lapor) sudah mengisi lat/lng dari
        // titik tengah kecamatan — kunci di sini: nilai tersimpan
        // DAN marker-nya sama-sama jangkar, bukan alamat/geocoding.
        $this->post('/lapor', $this->validPayload())->assertStatus(302);

        $report = Report::firstOrFail();
        [$lat, $lng] = $this->jangkarKecamatan();

        $this->assertSame($lat, (float) $report->latitude);
        $this->assertSame($lng, (float) $report->longitude);

        $marker = $this->markerUntuk($report);

        $this->assertNotNull($marker);
        $this->assertSame($lat, $marker['lat']);
        $this->assertSame($lng, $marker['lng']);
    }

    public function test_marker_demo_menempel_pada_jangkar_kecamatan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Seeder demo menyimpan koordinat yang sedikit meleset dari
        // pusat kecamatan (mis. Way Bungur -4.9470 vs jangkar -4.95):
        // ke-8 pin demo WAJIB menempel tepat pada jangkar
        // kecamatannya masing-masing.
        $this->seed(DemoReportSeeder::class);

        $peta = config('district-coordinates');
        $markers = $this->getJson('/api/peta/markers')->assertOk()->json('markers');

        $this->assertCount(8, $markers);

        foreach ($markers as $marker) {
            $this->assertArrayHasKey($marker['kecamatan'], $peta);
            $this->assertSame((float) $peta[$marker['kecamatan']]['latitude'], $marker['lat']);
            $this->assertSame((float) $peta[$marker['kecamatan']]['longitude'], $marker['lng']);
        }
    }
}
