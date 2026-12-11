<?php

namespace App\Http\Controllers;

use App\Models\Story;
use App\Services\PhotoStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Foto cerita bergerbang terbit (Hunt 28 A-r11): publik hanya cerita
 * terbit; draf/ditarik hanya staf berhak cerita.lihat. Penolakan 404.
 * File lama di disk public dipindah ke privat saat pertama disajikan
 * supaya URL lama /storage/... mati. */
class FotoCeritaController extends Controller
{
    public function __construct(
        private PhotoStorage $photoStorage,
    ) {}

    public function show(Request $request, Story $story)
    {
        // Hunt 31 B-r09: satu normalisasi yang sama dengan migrasi +
        // Story::keadaanFoto() — path tercatat tak rapi (' stories//x.jpg ',
        // backslash) yang berkas kanonisnya sudah termigrasi tetap
        // tersaji, bukan 404 gambar rusak.
        // Hunt 32 A-r01: gerbang prefix — hanya stories/ yang
        // boleh tersaji; path anomali warisan (reports/ foto
        // laporan belum disetujui, avatars/, penanda/cap migrasi)
        // 404, tidak pernah bocor lewat route cerita.
        $path = PhotoStorage::normalisasiPathFoto((string) $story->photo_path);

        if (! PhotoStorage::pathFotoAmanUntuk($path, 'stories')) {
            abort(404);
        }

        $terbit = $story->published_at !== null && $story->published_at->lessThanOrEqualTo(now());
        $staf = $request->user('admin');
        $stafBoleh = $staf !== null && $staf->isAdmin()
            && ! (bool) $staf->must_change_password
            && $staf->boleh('cerita.lihat');

        if (! $terbit && ! $stafBoleh) {
            abort(404);
        }

        // Hunt 32 B32-r10: gangguan disk privat tidak boleh
        // menyembunyikan salinan publik yang masih terbaca —
        // migrasi sesaat yang melempar dilewati, disk dipilih
        // dari yang terbukti ada (sejajar keadaanFoto()).
        try {
            $this->photoStorage->pindahkanKePrivat($path);
        } catch (\Throwable) {
            // Salinan yang masih terbaca tetap disajikan di bawah.
        }

        $disk = null;
        foreach (['foto', 'public'] as $namaDisk) {
            try {
                if (Storage::disk($namaDisk)->exists($path)) {
                    $disk = $namaDisk;
                    break;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        if ($disk === null) {
            abort(404);
        }

        $pathAbsolut = Storage::disk($disk)->path($path);
        $etag = '"'.sha1($path.'|'.@filemtime($pathAbsolut).'|'.@filesize($pathAbsolut)).'"';
        $headers = [
            'Content-Type' => match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                'png' => 'image/png',
                'webp' => 'image/webp',
                default => 'image/jpeg',
            },
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'ETag' => $etag,
        ];

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        return response()->file($pathAbsolut, $headers);
    }
}
