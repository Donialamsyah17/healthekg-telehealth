namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Device;    // Model Perangkat kamu
use App\Models\EkgRecord; // Model simpan data EKG

class EkgController extends Controller
{
    public function store(Request $request)
    {
        // 1. Validasi data JSON dari ESP32
        $request->validate([
            'device_code' => 'required|string',
            'raw_ecg'     => 'required|numeric',
            'bpm'         => 'required|integer',
        ]);

        // 2. Cek / Otomatis daftarkan perangkat di menu Manajemen Perangkat
        $device = Device::firstOrCreate(
            ['device_code' => $request->device_code],
            [
                'name'        => 'ESP32 Device ' . $request->device_code,
                'status'      => 'online',
                'last_active' => now()
            ]
        );

        // Update status perangkat agar selalu online
        $device->update([
            'status'      => 'online',
            'last_active' => now()
        ]);

        // 3. Simpan log data EKG ke database
        $record = EkgRecord::create([
            'device_id' => $device->id,
            'raw_ecg'   => $request->raw_ecg,
            'bpm'       => $request->bpm,
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Data EKG berhasil disinkronkan',
            'data'    => $record
        ], 200);
    }

    // API untuk dipakai Frontend (Grafik Real-time)
    public function getLatestData(Request $request)
    {
        $deviceCode = $request->query('device_code');
        $device = Device::where('device_code', $deviceCode)->first();

        if (!$device) {
            return response()->json(['error' => 'Device tidak ditemukan'], 404);
        }

        $latestRecord = EkgRecord::where('device_id', $device->id)
            ->latest()
            ->first();

        return response()->json($latestRecord);
    }
}
