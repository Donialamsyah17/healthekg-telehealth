<?php

namespace App\Http\Controllers\Patient;

use App\Http\Controllers\Controller;
use App\Models\EkgSession;
use App\Support\EkgRecap;
use Illuminate\Http\Request;

class HistoryController extends Controller
{
    public function index(Request $request)
    {
        $patient = $request->user()->patient;

        // Tanpa batas jumlah: SEMUA riwayat sesi tetap tampil selama perangkat
        // aktif merekam (dulu dibatasi 15 per halaman sehingga terkesan data
        // berhenti tercatat). Data terus bertambah dan urut dari yang terbaru.
        $sessions = $patient
            ? $patient->sessions()
                ->when($request->filled('from'), fn ($q) => $q->whereDate('started_at', '>=', $request->input('from')))
                ->when($request->filled('to'), fn ($q) => $q->whereDate('started_at', '<=', $request->input('to')))
                ->with('device')
                ->latest('started_at')
                ->get()
            : collect();

        return view('patient.history.index', [
            'patient' => $patient,
            'sessions' => $sessions,
        ]);
    }

    /**
     * Rekap Pengukuran per Menit untuk satu sesi — dimuat saat baris
     * riwayat diklik (lazy load), agar halaman riwayat tetap ringan.
     *
     * Mengembalikan HTML tabel rekap siap tempel ke panel di bawah baris.
     */
    public function rekap(Request $request, EkgSession $session)
    {
        // Pasien hanya dapat melihat sesi miliknya sendiri (anti manipulasi URL).
        $patient = $request->user()->patient;
        abort_unless($patient && $session->patient_id === $patient->id, 403,
            'Data pemeriksaan ini bukan milik Anda.');

        $isActive = $session->status === 'aktif';
        $data = EkgRecap::forSession($session, $isActive);

        $html = view('patient.history._rekap', [
            'session' => $session,
            'recap' => $data['rows'],
            'totalMenit' => $data['totalMenit'],
            'isActive' => $isActive,
        ])->render();

        return response()->json([
            'ok' => true,
            'html' => $html,
        ]);
    }
}
