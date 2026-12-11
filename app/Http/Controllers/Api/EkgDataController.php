<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\EkgSample;
use App\Models\EkgSession;
use App\Models\Patient;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class EkgDataController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'device_code' => ['required', 'string', 'max:64'],
            'raw_ecg' => ['required', 'numeric'],
            'bpm' => ['nullable', 'numeric', 'min:0', 'max:300'],
            'packet_number' => ['nullable', 'integer', 'min:1'],
            'sampling_rate' => ['nullable', 'integer', 'min:1'],
            'sampled_at' => ['nullable', 'date'],
        ]);

        try {
            $data = DB::transaction(function () use ($validated) {
                $now = Carbon::now();
                $uid = $validated['device_code'];

                $device = Device::where('device_uid', $uid)
                    ->lockForUpdate()
                    ->first();

                if (!$device) {
                    $device = Device::create([
                        'device_uid' => $uid,
                        'name' => 'ESP32 Node (' . $uid . ')',
                        'is_registered' => true,
                        'last_message_at' => $now,
                        'last_packet_number' => 0,
                    ]);
                }

                $patientId = $device->patient_id;

                if (!$patientId || !Patient::whereKey($patientId)->exists()) {
                    $patient = Patient::first();
                    if (!$patient) {
                        throw new \RuntimeException(
                            'Tabel patients belum memiliki data pasien.'
                        );
                    }
                    $patientId = $patient->id;
                }

                $session = EkgSession::where('device_id', $device->id)
                    ->where('status', 'aktif')
                    ->latest('id')
                    ->first();

                if (!$session) {
                    $session = EkgSession::create([
                        'session_code' => 'SESS-' . strtoupper(Str::random(12)),
                        'patient_id' => $patientId,
                        'device_id' => $device->id,
                        'sampling_rate' => $validated['sampling_rate'] ?? 250,
                        'started_at' => $now,
                        'status' => 'aktif',
                        'sample_count' => 0,
                        'packet_count' => 0,
                    ]);
                }

                $packetNumber = isset($validated['packet_number'])
                    ? (int) $validated['packet_number']
                    : ((int) ($device->last_packet_number ?? 0) + 1);

                $sampledAt = isset($validated['sampled_at'])
                    ? Carbon::parse($validated['sampled_at'])
                    : $now;

                $packetId = DB::table('ekg_packets')->insertGetId([
                    'ekg_session_id' => $session->id,
                    'device_id' => $device->id,
                    'device_uid' => $uid,
                    'packet_number' => $packetNumber,
                    'sample_count' => 1,
                    'sampling_rate' => $validated['sampling_rate'] ?? $session->sampling_rate,
                    'device_time' => null,
                    'received_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                EkgSample::create([
                    'ekg_session_id' => $session->id,
                    'ekg_packet_id' => $packetId,
                    'seq' => 1,
                    'value_mv' => $validated['raw_ecg'],
                    'bpm' => $validated['bpm'] ?? null,
                    'sampled_at' => $sampledAt,
                ]);

                DB::table('ekg_sessions')
                    ->where('id', $session->id)
                    ->update([
                        'packet_count' => DB::raw('packet_count + 1'),
                        'sample_count' => DB::raw('sample_count + 1'),
                        'updated_at' => $now,
                    ]);

                $device->update([
                    'last_message_at' => $now,
                    'last_packet_number' => $packetNumber,
                ]);

                return [
                    'device_code' => $uid,
                    'session_id' => $session->id,
                    'packet_id' => $packetId,
                    'packet_number' => $packetNumber,
                    'raw_ecg' => (float) $validated['raw_ecg'],
                    'bpm' => isset($validated['bpm']) ? (float) $validated['bpm'] : null,
                    'received_at' => $now->toISOString(),
                ];
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Data EKG berhasil disimpan.',
                'data' => $data,
            ], 200);
        } catch (Throwable $e) {
            Log::error('Gagal menyimpan data EKG', [
                'error' => $e->getMessage(),
                'device_code' => $request->input('device_code'),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal menyimpan data EKG.',
                'detail' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function latest(Request $request)
    {
        $validated = $request->validate([
            'device_code' => ['required', 'string', 'max:64'],
        ]);

        $device = Device::where('device_uid', $validated['device_code'])->first();

        if (!$device) {
            return response()->json([
                'sample' => null,
                'message' => 'Device belum terdaftar.',
            ], 404);
        }

        // Cek status online: data dalam 5 detik terakhir = online
        $idleSeconds = $device->last_message_at
            ? (int) abs($device->last_message_at->diffInSeconds(now()))
            : null;
        $isOnline = $idleSeconds !== null && $idleSeconds <= 5;

        // Ambil sample terbaru
        $sample = EkgSample::whereHas('session', function ($query) use ($device) {
            $query->where('device_id', $device->id);
        })->latest('id')->first();

        // BPM langsung dari ESP32 (kolom bpm di sample)
        // - Kalau sample ada dan bpm > 0, pakai itu
        // - Kalau bpm = 0 (lead-off), tampilkan 0
        // - Kalau sample tidak ada, tampilkan null
        $bpmFromEsp = null;
        if ($sample) {
            $bpmFromEsp = $sample->bpm !== null ? (int) round((float) $sample->bpm) : null;
        }

        return response()->json([
            'sample' => $sample ? [
                'device_code' => $device->device_uid,
                'voltage_mv' => (float) $sample->value_mv,
                'bpm' => $bpmFromEsp,           // ← BPM dari ESP32 langsung
                'sampled_at' => $sample->sampled_at,
            ] : null,
            'bpm_server' => $bpmFromEsp,         // ← pakai yang sama (dari ESP32)
            'is_online' => $isOnline,
            'idle_seconds' => $idleSeconds,
            'last_message_at' => $device->last_message_at?->toISOString(),
        ]);
    }

    /**
     * Estimasi BPM di server dari sampel EKG (Pan-Tompkins simplified).
     */
    private function estimateBpmFromSamples($samples): ?int
    {
        if (!$samples || $samples->count() < 10) {
            return null;
        }

        $values = $samples->pluck('value_mv')->toArray();
        $times = $samples->pluck('sampled_at')->toArray();

        $mean = array_sum($values) / count($values);
        $max = max($values);
        $threshold = $mean + ($max - $mean) * 0.7;

        $peaks = [];
        $lastPeakIdx = -10;
        $minPeakDistance = 3;

        for ($i = 1; $i < count($values) - 1; $i++) {
            if ($values[$i] > $threshold &&
                $values[$i] > $values[$i-1] &&
                $values[$i] >= $values[$i+1] &&
                ($i - $lastPeakIdx) >= $minPeakDistance) {
                $peaks[] = $times[$i];
                $lastPeakIdx = $i;
            }
        }

        if (count($peaks) < 2) {
            return null;
        }

        $intervals = [];
        for ($i = 1; $i < count($peaks); $i++) {
            $interval = ($peaks[$i]->timestamp - $peaks[$i-1]->timestamp);
            if ($interval > 0.3 && $interval < 2.0) {
                $intervals[] = $interval;
            }
        }

        if (count($intervals) === 0) {
            return null;
        }

        $avgInterval = array_sum($intervals) / count($intervals);
        return (int) round(60 / $avgInterval);
    }
}
