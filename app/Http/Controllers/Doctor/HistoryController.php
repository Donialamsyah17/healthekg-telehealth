<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Models\EkgSession;
use App\Support\EkgRecap;
use App\Support\MiniXlsx;
use Illuminate\Http\Request;

class HistoryController extends Controller
{
    /**
     * Query dasar: semua sesi milik pasien dalam kewenangan dokter ini,
     * lengkap dengan filter form (pencarian + rentang tanggal).
     * Dipakai bersama oleh index() (halaman) dan export() (file Excel)
     * supaya isi tabel dan isi Excel selalu sama.
     */
    private function baseQuery(Request $request)
    {
        $patientIds = MyPatientController::patientsQuery($request->user()->id)->pluck('id');

        return EkgSession::query()
            ->with(['patient', 'device'])
            ->whereIn('patient_id', $patientIds)
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->string('q').'%';
                $q->where(fn ($w) => $w
                    ->where('session_code', 'like', $term)
                    ->orWhereHas('patient', fn ($p) => $p->where('name', 'like', $term)));
            })
            ->when($request->filled('from'), fn ($q) => $q->whereDate('started_at', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('started_at', '<=', $request->input('to')))
            ->latest('started_at');
    }

    public function index(Request $request)
    {
        // Disamakan dengan Riwayat EKG pasien: TANPA batas jumlah — semua
        // sesi tampil dan terus bertambah selama perangkat aktif merekam.
        $sessions = $this->baseQuery($request)->get();

        return view('doctor.history.index', compact('sessions'));
    }

    /**
     * Rekap Pengukuran per Menit satu sesi — dimuat saat baris riwayat
     * dokter diklik (lazy load), persis perilaku halaman Riwayat EKG
     * pasien. Panelnya berisi kotak identitas PASIEN (siapa pemilik
     * riwayat ini) di atas tabel rekap per menit.
     */
    public function rekap(Request $request, EkgSession $session)
    {
        // Kewenangan: hanya sesi milik pasien yang ditangani dokter ini.
        abort_unless(MyPatientController::ownsSession($request, $session), 403,
            'Sesi ini bukan milik pasien dalam kewenangan Anda.');

        $isActive = $session->status === 'aktif';
        $session->load(['patient', 'device']);
        $data = EkgRecap::forSession($session, $isActive);

        $html = view('doctor.history._rekap', [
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

    /**
     * Download laporan Excel (.xlsx) — REKAP dari sesi-sesi riwayat EKG yang
     * tampil di tabel, jadi riwayat BPM langsung ketahuan dari file-nya.
     * Mengikuti filter yang sedang aktif di halaman (pencarian + rentang tanggal).
     *
     * Isi file (2 sheet, tanpa dependensi tambahan lewat App\Support\MiniXlsx):
     *  - Sheet "Rekap Sesi"   : satu baris per sesi (sama seperti baris tabel di
     *    halaman) + ringkasan BPM per sesi (rata-rata / terendah / tertinggi).
     *  - Sheet "BPM per Menit": detail hitungan BPM tiap menit tiap sesi, angka
     *    dan sumbernya SAMA dengan panel "Rekap Pengukuran per Menit" di layar.
     */
    public function export(Request $request)
    {
        $sessions = $this->baseQuery($request)->get();

        $headerRekap = ['No', 'Session ID', 'Pasien', 'Kode Pasien', 'Perangkat',
            'Waktu Mulai', 'Waktu Selesai', 'Durasi', 'Jumlah Sampel', 'Jumlah Paket', 'Status',
            'BPM Rata-rata', 'BPM Terendah', 'BPM Tertinggi'];

        $headerMenit = ['No', 'Session ID', 'Pasien', 'Menit ke-', 'Waktu Menit',
            'Jumlah Sampel', 'Jarak Antar Detak (ms)', 'BPM', 'Kategori BPM', 'Catatan'];

        $rowsRekap = [];
        $rowsMenit = [];
        $noMenit = 0;

        foreach ($sessions as $i => $s) {
            $isActive = $s->status === 'aktif';

            // BPM per menit dihitung dengan mesin rekap yang SAMA dengan panel
            // "Rekap Pengukuran per Menit" di halaman (EkgRecap::forSession),
            // jadi angka di Excel tidak akan berbeda dengan angka di layar.
            // Jendela menitnya juga sama: 15 menit terakhir untuk sesi yang
            // masih berjalan, 15 menit pertama untuk sesi yang sudah berakhir.
            $recap = EkgRecap::forSession($s->loadMissing(['patient', 'device']), $isActive)['rows'];

            $bpms = $recap->pluck('bpm')->filter(fn ($b) => $b !== null && (int) $b > 0)->values();
            $rata = \App\Support\BpmKategori::rataRata($bpms->all());

            $rowsRekap[] = [
                $i + 1,
                $s->session_code,
                $s->patient?->name ?? '-',
                $s->patient?->code ?? '-',
                $s->device?->device_uid ?? '-',
                optional($s->started_at)->format('d/m/Y H:i:s') ?? '-',
                optional($s->ended_at)->format('d/m/Y H:i:s') ?? '-',
                EkgRecap::durasiRingkas($s->durationSeconds()),
                (int) $s->sample_count,
                (int) $s->packet_count,
                $s->statusLabel(),
                $rata ?? '-',
                $bpms->isNotEmpty() ? (int) $bpms->min() : '-',
                $bpms->isNotEmpty() ? (int) $bpms->max() : '-',
            ];

            foreach ($recap as $menitKe => $r) {
                $noMenit++;
                $bpm = ($r['bpm'] ?? null) !== null ? (int) $r['bpm'] : null;

                $rowsMenit[] = [
                    $noMenit,
                    $s->session_code,
                    $s->patient?->name ?? '-',
                    $menitKe + 1,
                    $r['waktu'],
                    (int) $r['jml'],
                    ($r['rr_ms'] ?? null) !== null ? (int) $r['rr_ms'] : '-',
                    $bpm ?? '-',
                    $bpm !== null ? \App\Support\BpmKategori::label($bpm) : '-',
                    $r['gagal'] ?? '-',
                ];
            }
        }

        return MiniXlsx::downloadMultiSheetResponse('rekap-riwayat-ekg-'.now()->format('Ymd-His'), [
            ['title' => 'Rekap Sesi', 'header' => $headerRekap, 'rows' => $rowsRekap],
            ['title' => 'BPM per Menit', 'header' => $headerMenit, 'rows' => $rowsMenit],
        ]);
    }
}
