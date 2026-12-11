<?php

namespace App\Http\Controllers\Patient;

use App\Http\Controllers\Controller;
use App\Models\EkgSession;
use App\Support\EkgRecap;
use Illuminate\Http\Request;

class EcgController extends Controller
{
    public function index(Request $request)
    {
        $patient = $request->user()->patient;

        $sessions = $patient
            ? $patient->sessions()->with('device')->latest('started_at')->paginate(15)->withQueryString()
            : collect();

        return view('patient.ecg.index', [
            'patient' => $patient,
            'sessions' => $sessions,
            'visible' => (bool) config('healthekg.patient_ecg_visible', true),
        ]);
    }

    public function show(Request $request, EkgSession $session)
    {
        // Pasien hanya dapat melihat sesi miliknya sendiri (anti manipulasi URL).
        $patient = $request->user()->patient;
        abort_unless($patient && $session->patient_id === $patient->id, 403,
            'Data pemeriksaan ini bukan milik Anda.');

        if (! config('healthekg.patient_ecg_visible', true)) {
            // Kebijakan: grafik hanya boleh diakses tenaga kesehatan.
            return view('patient.ecg.restricted', ['session' => $session]);
        }

        $session->load(['patient', 'doctor', 'device']);

        $isActive = $session->status === 'aktif';

        // Rekap pengukuran per menit (panjang menit, jarak antar detak, BPM) —
        // logikanya dipusatkan di App\Support\EkgRecap supaya halaman Hasil
        // Pengukuran dan halaman Riwayat memakai hitungan yang sama.
        // Halaman ini sengaja TANPA grafik: grafik EKG cukup tampil di dashboard
        // pasien, di sini hanya rekap hitungan per menit.
        $recapData = EkgRecap::forSession($session, $isActive);
        $recap = $recapData['rows'];
        $totalMenit = $recapData['totalMenit'];

        // Durasi ringkas: 4j 12mnt / 7mnt 32dtk / 45dtk.
        $durasiRingkas = EkgRecap::durasiRingkas($session->durationSeconds());

        return view('patient.ecg.show', [
            'session' => $session,
            'isActive' => $isActive,
            'recap' => $recap,
            'totalMenit' => $totalMenit,
            'durasiRingkas' => $durasiRingkas,
        ]);
    }

    public function data(Request $request, EkgSession $session)
    {
        // Endpoint sampel grafik — masih dipakai grafik realtime di dashboard pasien.
        $patient = $request->user()->patient;

        abort_unless($patient && $session->patient_id === $patient->id, 403);

        return \App\Http\Controllers\Doctor\MonitoringController::samplePayload($session);
    }

}
