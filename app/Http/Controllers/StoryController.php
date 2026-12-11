<?php

namespace App\Http\Controllers;

use App\Models\Story;
use Illuminate\View\View;

class StoryController extends Controller
{
    /** Daftar cerita publik: hanya yang sudah diterbitkan, terbaru dulu, 12 per halaman.
     * Draf/jadwal masa depan tidak tampil supaya tidak bisa diintip. */
    public function index(): View
    {
        return view('stories.index', [
            'stories' => Story::published()
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->paginate(12),
        ]);
    }

    /** Detail cerita publik: hanya yang sudah diterbitkan yang bisa dibuka; draf dan
     * jadwal masa depan menjawab 404. */
    public function show(Story $story): View
    {
        $story = Story::published()->findOrFail($story->getKey());

        return view('stories.show', [
            'story' => $story,
        ]);
    }
}
