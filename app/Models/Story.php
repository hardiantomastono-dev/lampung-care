<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use App\Services\PhotoStorage;

class Story extends Model
{
    // KEAMANAN (mass assignment): is_demo SENGAJA tidak ada di sini — kolom ini
    // hanya boleh ditulis dari jalur tepercaya (seeder demo) lewat assignment
    // langsung / forceFill, bukan lewat input form.
    protected $fillable = [
        'title',
        'body',
        'author_name',
        'photo_path',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    /** Tulis kolom internal (is_demo) dari jalur tepercaya: seeder demo. Kolom ini
     * SENGAJA tidak ada di $fillable supaya tidak bisa diisi lewat input form (mass
     * assignment). */
    public function tulisKolomInternal(array $data): void
    {
        $this->forceFill($data)->save();
    }

    /** Hanya cerita yang sudah diterbitkan (published_at terisi dan tidak di masa
     * depan) yang boleh tampil di halaman publik. */
    public function fotoUrl(): ?string
    {
        // Hunt 32 A-r01: path di luar stories/ tidak pernah
        // dibuatkan URL (route-nya pun menolak) — foto laporan
        // belum disetujui yang tercatat di cerita tidak bocor.
        return PhotoStorage::pathFotoAmanUntuk(
            is_string($this->photo_path) ? $this->photo_path : null,
            'stories'
        )
            ? route('foto-cerita', ['story' => $this->id])
            : null;
    }

    /** Apakah photo_path tercatat nyata (bukan kosong/spasi/sentinel
     * placeholder kanonis)? Sejajar Report::photoPathTercatat.
     * Hunt 31 B-r09/A-r01: dinilai sesudah normalisasi yang sama
     * dengan migrasi — ' stories/placeholder.jpg ' adalah sentinel,
     * 'stories/sub/placeholder.jpg' adalah foto biasa. */
    public function photoPathTercatat(): bool
    {
        $path = PhotoStorage::normalisasiPathFoto((string) $this->photo_path);

        return $path !== '' && ! PhotoStorage::pathPlaceholderSentinel($path);
    }

    /** Keadaan foto cerita, TIGA keadaan (Hunt 31 C-r06):
     * - 'ada': berkas benar-benar ada di disk privat 'foto' atau
     *   'public' lama belum termigrasi;
     * - 'hilang': photo_path tidak tercatat (kosong/sentinel) atau
     *   berkas tidak ditemukan di kedua disk;
     * - 'tidak_diketahui': storage tak terbaca (gangguan) — keadaan
     *   berkas tidak bisa dipastikan. Publik MENYEMBUNYIKAN img pada
     *   keadaan ini (bukan gambar rusak ber-alt mengklaim ada foto)
     *   dan form admin menampilkan catatan gangguan storage,
     *   bukan menuduh berkas hilang.
     * Hunt 31 B-r09: path dinormalisasi sama seperti migrasi +
     * route foto, jadi path tercatat tak rapi yang berkas kanonisnya
     * ada terbaca 'ada' dan benar-benar tampil.
     * Hunt 32 B32-r10 + A-r01: kedua disk diperiksa terpisah di
     * PhotoStorage::keadaanFotoTercatat — gangguan disk privat
     * tidak menyembunyikan salinan publik yang masih terbaca,
     * log gangguan di-ratelimit (bukan per cerita per render),
     * dan path di luar stories/ terbaca 'hilang'. */
    public function keadaanFoto(): string
    {
        return PhotoStorage::keadaanFotoTercatat(
            is_string($this->photo_path) ? $this->photo_path : null,
            'stories'
        );
    }

    /** Apakah cerita punya foto yang berkasnya BENAR-BENAR ada (Hunt 29
     * C-r11, sejajar Report::hasRealPhoto). Storage tak terbaca tetap
     * fail-open true untuk pemanggil lama yang hanya butuh boolean
     * (jangan tuduh hilang karena gangguan storage); permukaan yang
     * merender img memakai keadaanFoto() supaya keadaan
     * 'tidak_diketahui' tidak jadi gambar rusak (Hunt 31 C-r06). */
    public function hasRealPhoto(): bool
    {
        return $this->keadaanFoto() !== 'hilang';
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }
}
