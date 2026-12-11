<?php

namespace App\Http\Controllers;

use App\Models\AdminAuditLog;
use App\Models\NomorDarurat;
use App\Models\Report;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Kelola nomor darurat tambahan dari dashboard (ZIP #129).
 * Pola sama seperti pengumuman: peran di route, audit tiap perubahan. */
class NomorDaruratController extends Controller
{
    public function index()
    {
        return view('admin.nomor-darurat.index', [
            'daftar' => NomorDarurat::orderBy('id')->paginate(20),
            'badgeBaru' => $this->badgeBaru(),
        ]);
    }

    public function create()
    {
        return view('admin.nomor-darurat.form', ['item' => new NomorDarurat, 'badgeBaru' => $this->badgeBaru()]);
    }

    public function store(Request $request)
    {
        $data = $this->validasi($request);

        DB::transaction(function () use ($data) {
            $item = NomorDarurat::create($data);
            AdminAuditLog::catat(auth('admin')->id(), 'buat_nomor_darurat', $item->nama.' '.$item->nomor);
        });

        return redirect()->route('admin.nomor-darurat.index')
            ->with('success', 'Nomor darurat berhasil ditambah dan tampil di halaman Nomor Darurat.');
    }

    public function edit(NomorDarurat $nomorDarurat)
    {
        return view('admin.nomor-darurat.form', ['item' => $nomorDarurat, 'badgeBaru' => $this->badgeBaru()]);
    }

    public function update(Request $request, NomorDarurat $nomorDarurat)
    {
        $data = $this->validasi($request);

        DB::transaction(function () use ($nomorDarurat, $data) {
            $nomorDarurat->update($data);
            AdminAuditLog::catat(auth('admin')->id(), 'ubah_nomor_darurat', $nomorDarurat->nama.' '.$nomorDarurat->nomor);
        });

        return redirect()->route('admin.nomor-darurat.index')
            ->with('success', 'Nomor darurat berhasil diperbarui.');
    }

    public function destroy(Request $request, NomorDarurat $nomorDarurat)
    {
        // Hapus permanen wajib kata sandi admin (pola pengumuman).
        $request->validate(['current_password' => ['required', 'current_password:admin']], [
            'current_password.required' => 'Kata sandi admin wajib diisi untuk menghapus nomor darurat.',
            'current_password.current_password' => 'Kata sandi admin salah — nomor darurat tidak dihapus.',
        ]);

        DB::transaction(function () use ($nomorDarurat) {
            AdminAuditLog::catat(auth('admin')->id(), 'hapus_nomor_darurat', $nomorDarurat->nama.' '.$nomorDarurat->nomor);
            $nomorDarurat->delete();
        });

        return redirect()->route('admin.nomor-darurat.index')
            ->with('success', 'Nomor darurat berhasil dihapus.');
    }

    private function badgeBaru(): int
    {
        $staf = auth('admin')->user();

        return $staf !== null && $staf->boleh('laporan.antrean') ? Report::hitungBadgeAntrean() : 0;
    }

    private function validasi(Request $request): array
    {
        return $request->validate([
            'nama' => ['required', 'string', 'max:100'],
            'nomor' => ['required', 'string', 'max:32', 'regex:/^[+0-9][0-9\s\-()]{2,30}$/'],
            'keterangan' => ['nullable', 'string', 'max:255'],
        ], [
            'nama.required' => 'Nama layanan wajib diisi.',
            'nomor.required' => 'Nomor telepon wajib diisi.',
            'nomor.regex' => 'Nomor telepon hanya boleh berisi angka, spasi, tanda hubung, kurung, dan + di depan.',
        ]);
    }
}
