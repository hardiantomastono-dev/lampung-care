<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tanda laporan mirip (ZIP #122) — hanya untuk panel admin.
 * Keputusan admin tercatat di status/decided_by/decided_at;
 * 'digabungkan' tidak menghapus laporan mana pun dan tidak
 * mengubah status laporan secara otomatis. */
class ReportDuplicateMark extends Model
{
    public const STATUS_DITANDAI = 'ditandai';

    public const STATUS_DIABAIKAN = 'diabaikan';

    public const STATUS_DIGABUNGKAN = 'digabungkan';

    protected $fillable = [
        'report_id',
        'duplicate_report_id',
        'status',
        'skor',
        'alasan',
        'decided_by',
        'decided_at',
    ];

    /** Alasan kemiripan memuat kata kunci isi laporan — khusus
     * admin, tidak ikut terserialisasi ke permukaan publik/API. */
    protected $hidden = ['alasan'];

    protected function casts(): array
    {
        return [
            'skor' => 'float',
            'decided_at' => 'datetime',
        ];
    }

    /** Laporan yang dianalisis saat tanda ini ditemukan. */
    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    /** Laporan lain yang mirip dengan report(). */
    public function duplicateReport(): BelongsTo
    {
        return $this->belongsTo(Report::class, 'duplicate_report_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Laporan di sisi lain pasangan ini, dilihat dari $report. */
    public function laporanLain(Report $report): ?Report
    {
        return (int) $this->report_id === (int) $report->id
            ? $this->duplicateReport
            : $this->report;
    }

    public function labelStatus(): string
    {
        return match ($this->status) {
            self::STATUS_DIABAIKAN => 'Bukan duplikat (diabaikan admin)',
            self::STATUS_DIGABUNGKAN => 'Digabungkan admin (laporan yang sama)',
            default => 'Menunggu keputusan admin',
        };
    }
}
