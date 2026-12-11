<?php

namespace Tests\Feature\Concerns;

use App\Models\Category;
use App\Models\District;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Village;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

trait MakesReports
{
    protected District $district;
    protected District $otherDistrict;
    protected Village $village;
    protected Village $otherVillage;
    protected Category $category;
    protected Category $otherCategory;

    protected function seedLookupData(): void
    {
        $this->district = District::first();
        $this->village = $this->district->villages()->orderBy('name')->first();
        $this->otherDistrict = District::where('id', '!=', $this->district->id)->first();
        $this->otherVillage = $this->otherDistrict->villages()->orderBy('name')->first();
        $this->category = Category::first();
        $this->otherCategory = Category::where('id', '!=', $this->category->id)->first();
    }

    /**
     * Payload POST /lapor yang valid; override lewat $overrides.
     *
     * Jawaban CAPTCHA (kunci 'lapor', ZIP #34) ikut disertakan:
     * GET /lapor dulu untuk mengambil soal yang masih berlaku, lalu
     * hitung jawabannya — tantangan sekali pakai, jadi tiap
     * validPayload() mengambil jawaban segar untuk POST berikutnya.
     * Test yang sengaja menguji captcha (tanpa / salah jawaban)
     * membangun payload sendiri tanpa helper ini.
     */
    protected function validPayload(array $overrides = []): array
    {
        $payload = array_merge([
            'title' => 'Jalan rusak parah di depan balai desa',
            'description' => 'Jalan di depan balai desa rusak parah dan membahayakan warga yang melintas setiap hari.',
            'category_id' => $this->category->id,
            'district_id' => $this->district->id,
            'village_id' => $this->village->id,
            'address_detail' => 'RT 03 RW 01, dekat balai desa',
            'photo' => UploadedFile::fake()->image('bukti.jpg', 200, 200),
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
        ], $overrides);

        // Override 'captcha' eksplisit (mis. jawaban salah untuk test
        // negatif) dipertahankan — hanya bila tidak di-override,
        // ambil jawaban yang sah.
        if (! array_key_exists('captcha', $overrides)) {
            $payload['captcha'] = $this->captchaJawaban('/lapor');
        }

        return $payload;
    }

    /** Buat laporan langsung di DB (tanpa HTTP), lengkap dengan 1 riwayat. */
    protected function createReport(array $overrides = []): Report
    {
        // Kolom internal (is_demo, ai_recommendation, institution_id)
        // TIDAK ada di $fillable Report — dipisah dari mass assignment
        // dan ditulis lewat forceFill sesudah create (jalur tepercaya).
        // Sama untuk tracking_code, photo_path, dan status (juga di luar
        // $fillable sejak A36) — bila di-override, ikut dipisah ke sini.
        // 'urgency' ikut dipisah sejak H10-R14 (2026-12-07): keluar
        // dari $fillable, jadi createReport yang meng-override urgency
        // harus menuliskannya lewat forceFill juga.
        $internal = [];

        // Hunt 21 M7/M10: user_id + is_hidden juga di luar
        // $fillable — override fixture ditulis lewat forceFill.
        foreach (['is_demo', 'ai_recommendation', 'institution_id', 'tracking_code', 'photo_path', 'status', 'urgency', 'user_id', 'is_hidden'] as $key) {
            if (array_key_exists($key, $overrides)) {
                $internal[$key] = $overrides[$key];
                unset($overrides[$key]);
            }
        }

        $report = Report::create(array_merge([
            'tracking_code' => 'LC-'.Str::upper(Str::random(8)),
            'title' => 'Jalan rusak parah di depan balai desa',
            'description' => 'Jalan di depan balai desa rusak parah dan membahayakan warga yang melintas setiap hari.',
            'category_id' => $this->category->id,
            'district_id' => $this->district->id,
            'village_id' => $this->village->id,
            'address_detail' => 'RT 03 RW 01, dekat balai desa',
            'photo_path' => 'reports/contoh.jpg',
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
            'status' => 'baru_masuk',
        ], $overrides));

        // Nilai default tracking_code / photo_path / status di atas
        // TIDAK ikut tersimpan lewat mass assignment (di luar $fillable)
        // — tulis lewat forceFill bersama kolom internal.
        $report->forceFill(array_merge([
            'tracking_code' => 'LC-'.Str::upper(Str::random(8)),
            'photo_path' => 'reports/contoh.jpg',
            'status' => 'baru_masuk',
        ], $internal))->save();

        // H14-r01: hasRealPhoto() kini memeriksa file benar-benar ada
        // di disk — jadi foto fixture default HARUS benar-benar ada.
        // Tanpa ini, semua tes yang memakai createReport() default
        // akan menganggap laporan tidak berfoto (file contoh.jpg
        // tidak pernah ditulis). Ditulis sekali bila belum ada (di
        // disk fake saat Storage::fake aktif, di disk nyata bila
        // tidak — file kecil, diabaikan git).
        if ($report->photo_path === 'reports/contoh.jpg'
            && ! Storage::disk('public')->exists('reports/contoh.jpg')
        ) {
            Storage::disk('public')->put('reports/contoh.jpg', 'foto-contoh-fixture');
        }

        ReportStatusHistory::create([
            'report_id' => $report->id,
            'status' => $report->status,
            'note' => 'Laporan diterima',
        ]);

        return $report;
    }

    /** Foto JPEG asli kecil (1x1 px merah) yang dibuat dengan GD, sebagai UploadedFile mode test. */
    protected function realSmallJpeg(string $name = 'foto-asli.jpg'): UploadedFile
    {
        $path = sys_get_temp_dir().'/'.uniqid('lc-test-', true).'.jpg';
        $img = imagecreatetruecolor(8, 8);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
        imagejpeg($img, $path, 85);
        imagedestroy($img);

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }
}
