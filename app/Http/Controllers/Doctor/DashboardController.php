<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\EkgSession;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $doctor = Doctor::where('user_id', $request->user()->id)->first();

        // Dokter tanpa profil penugasan: tampilkan dashboard kosong yang jujur.
        if (! $doctor) {
            return view('doctor.dashboard', [
                'doctor' => null,
                'stats' => null,
                'patients' => collect(),
                'recentSessions' => collect(),
            ]);
        }

        $patientIds = $doctor->patients()->pluck('id');

        $stats = [
            'patients' => count($patientIds),
            'sessions_today' => EkgSession::whereIn('patient_id', $patientIds)->whereDate('started_at', today())->count(),
            'sessions_active' => EkgSession::whereIn('patient_id', $patientIds)->where('status', 'aktif')->count(),
        ];

        $patients = $doctor->patients()
            ->with('primaryDevice')
            ->withMax('sessions', 'started_at')
            ->orderBy('name')
            ->limit(8)
            ->get();

        $recentSessions = EkgSession::with(['patient', 'device'])
            ->whereIn('patient_id', $patientIds)
            ->latest('started_at')
            ->limit(8)
            ->get();

        // Catatan: grafik EKG realtime di dashboard dokter sudah DIHAPUS sesuai
        // permintaan. Pemantauan grafik cukup lewat menu Monitoring EKG saja,
        // sehingga dashboard tidak lagi memuat 1500 sampel setiap kali dibuka
        // (jauh lebih ringan dan cepat).

        return view('doctor.dashboard', compact('doctor', 'stats', 'patients', 'recentSessions'));
    }
}
