<?php
 
namespace App\Http\Controllers;
 
use App\Models\AppNotification;
use App\Models\Device;
use App\Models\EkgSession;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
 
class EkgController extends Controller
{
    /** Kunci cache payload terakhir (frontend polling GET /api/ekg/latest). */
    public const CACHE_KEY = 'latest_ekg_data';
 
    /** Umur payload di cache (detik). */
    public const CACHE_TTL = 60;
 
    /** Awalan kunci cache status aktif perangkat (diikuti md5(device_uid)). */
    public const CACHE_KEY_DEVICE_ACTIVE = 'device_active_';
 
    /** Umur cache status aktif perangkat (detik) — dibuang paksa saat toggle. */
    public const CACHE_TTL_DEVICE_ACTIVE = 5;
 
    /** Kunci cache status aktif untuk sebuah device_uid. */
    public static function activeFlagKey(string $deviceUid): string
    {
        return self::CACHE_KEY_DEVICE_ACTIVE.md5($deviceUid);
    }
 
    /**
     * Endpoint penerimaan data dari ESP32 (firmware format baru).
     *
     * Contoh payload JSON:
     *   {
     *     "device_code": "DEV-VV9ALVAW",
     *     "raw_ecg": [512, 515, 520, 545, 610, ...],   // ±25 sampel per paket
     *     "bpm": 78,
     *     "sampling_rate": 250,
     *     "lead_off": false
     *   }
     *
     * raw_ecg tetap diterima sebagai ANGKA TUNGGAL (firmware lama) —
     * controller menormalisasinya menjadi array sehingga frontend
     * selalu menerima array.
     */
    public function ingest(Request $request): JsonResponse
    {
        $deviceCode = trim((string) ($request->input('device_code')
            ?? $request->input('device_uid')
            ?? ''));
 
        if ($deviceCode === '') {
            return response()->json(['ok' => false, 'error' => 'device_code wajib diisi'], 422);
        }
 
        // Perangkat harus terdaftar (Admin → Manajemen Perangkat) agar payload
        // dari perangkat asing tidak bisa menyusup ke dashboard.
        $device = Device::where('device_uid', $deviceCode)->first();
        if (! $device) {
            return response()->json([
                'ok' => false,
                'error' => 'perangkat tidak terdaftar: '.$deviceCode,
            ], 422);
        }
 
        // Perangkat yang dinonaktifkan admin DITOLAK di pintu ini: cache tidak
        // diisi, heartbeat tidak disegarkan — grafik realtime di sisi pasien,
        // dokter, dan admin otomatis berhenti (sinkron dengan Manajemen Perangkat).
        if (! $device->is_registered) {
            return response()->json([
                'ok' => false,
                'device_active' => false,
                'error' => 'perangkat dinonaktifkan: '.$deviceCode,
            ], 422);
        }
 
        // raw_ecg: array (firmware baru) ATAU angka tunggal (firmware lama).
        // Buang nilai non-numerik lalu konversi ke float.
        $raw = $request->input('raw_ecg');
        $samples = is_array($raw) ? $raw : [$raw];
        $samples = array_values(array_filter($samples, 'is_numeric'));
        $samples = array_map(fn ($v) => (float) $v, $samples);
 
        if (empty($samples)) {
            return response()->json(['ok' => false, 'error' => 'raw_ecg kosong / tidak valid'], 422);
        }
 
        // BPM dari perangkat (boleh kosong).
        $bpmIn = $request->input('bpm');
        $bpm = is_numeric($bpmIn) ? (int) $bpmIn : null;
 
        // Sampling rate (default 250 Hz).
        $samplingRate = (int) $request->input('sampling_rate', 250);
        if ($samplingRate < 1 || $samplingRate > 2000) {
            $samplingRate = 250;
        }
 
        // Status elektroda / Lead-Off — nama field dibuat lentur.
        $leadIn = $request->input('lead_off',
            $request->input('leadoff',
                $request->input('lead_off_status',
                    $request->input('electrode_status'))));
        $leadOff = $leadIn === null ? null : filter_var($leadIn, FILTER_VALIDATE_BOOLEAN);
 
        // PENTING: penanda unik paket — frontend memakai packet_id ini untuk
        // membedakan PAKET BARU vs PAKET LAMA (batch yang sama tidak digambar
        // dua kali saat polling).
        $data = [
            'device_code'   => $deviceCode,
            'device_id'     => $device->id,
            'raw_ecg'       => $samples,
            'sample_count'  => count($samples),
            'bpm'           => $bpm,
            'sampling_rate' => $samplingRate,
            'lead_off'      => $leadOff,
            'packet_id'     => microtime(true),
            'received_at'   => now()->toIso8601String(),
        ];
 
        // FIX grafik: nomor urut paket monoton per perangkat + ring buffer
        // beberapa paket terakhir. Dulu cache hanya menyimpan SATU paket
        // terakhir, sehingga paket yang tiba berdempetan (MQTT/TCP sering
        // menggabungkan 2 publish) tertimpa sebelum sempat dipolling browser
        // → sampel hilang, grafik jadi garis-garis lurus.
        $data['seq'] = $this->pushRing($deviceCode, $data);
 
        Cache::put(self::CACHE_KEY, $data, self::CACHE_TTL);
 
        // Segarkan heartbeat perangkat (maksimal 1x per 5 detik agar tidak
        // menulis ke tabel devices pada setiap paket — 10x/detik).
        if (! $device->last_message_at || $device->last_message_at->diffInSeconds(now()) >= 5) {
            $device->forceFill(['last_message_at' => now()])->save();
        }
 
        // SIMPAN KE DATABASE (sesi + paket + sampel) — inti perbaikan grafik
        // pasien/dokter. Firmware ESP32 mengirim lewat HTTP; tanpa ini tabel
        // ekg_sessions tidak pernah berisi sesi 'aktif' sehingga dashboard
        // Pasien & Dokter menampilkan "tidak ada sesi" walau data mengalir
        // (admin saja yang melihat BPM karena widgetnya membaca cache).
        // Perilaku disamakan dengan worker MQTT: sesi dipakai ulang selama
        // perangkat terus mengirim, ditutup otomatis saat hening > session_gap
        // detik, dan sesi baru dibuat saat data mengalir kembali.
        $sessionCode = null;
        if (config('healthekg.ingest.persist', true)) {
            try {
                $sessionCode = $this->persistPacket($device, $samples, $samplingRate);
            } catch (\Throwable $e) {
                // Penyimpanan DB gagal (mis. MySQL sedang bermasalah) → grafik
                // realtime tetap jalan dari cache; error dicatat untuk diinspeksi.
                report($e);
            }
        }
 
        return response()->json([
            'ok'           => true,
            'packet_id'    => $data['packet_id'],
            'sample_count' => $data['sample_count'],
            'session_code' => $sessionCode,
        ]);
    }
 
    /** Payload terakhir yang dipolling frontend grafik realtime & dashboard. */
    public function latest(Request $request): JsonResponse
    {
        $data = Cache::get(self::CACHE_KEY);
 
        // Kolom "device_state" membedakan dua kondisi yang dulu tercampur:
        //   'nonaktif' → perangkat DIMATIKAN admin (Manajemen Perangkat)
        //   'offline'  → perangkat terdaftar tetapi sedang TIDAK MENGIRIM data
        //   'online'   → data segar mengalir
        //   'unknown'  → device_code tidak dikenal di database
        // Dulu: cache kosong (perangkat mati beberapa saat) langsung dijawab
        // device_active=false sehingga semua halaman menulis "dinonaktifkan
        // oleh Admin" padahal admin tidak melakukan apa-apa. Sekarang status
        // perangkat dicek dulu ke database.
        $filterCode = trim((string) $request->query('device_code', ''));
 
        if (! $data) {
            $state = [
                'packet_id'     => null,
                'device_code'   => $filterCode !== '' ? $filterCode : null,
                'raw_ecg'       => [],
                'sample_count'  => 0,
                'bpm'           => null,
                'bpm_server'    => null,
                'sampling_rate' => null,
                'lead_off'      => true,
                'is_online'     => false,
                'device_active' => false,
                'device_state'  => 'offline',
                'received_at'   => null,
                'sample'        => null,
            ];
 
            if ($filterCode !== '') {
                $device = Device::where('device_uid', $filterCode)->first();
 
                if (! $device) {
                    $state['device_state'] = 'unknown';
                } elseif (! $device->is_registered) {
                    // Benar-benar dipatikan admin → halaman boleh berhenti polling.
                    $state['device_state'] = 'nonaktif';
                } else {
                    // Perangkat terdaftar hanya sedang tidak mengirim → polling
                    // TETAP jalan supaya begitu ESP32 menyala grafik lanjut sendiri.
                    $state['device_active'] = true;
                }
            }
 
            return response()->json($state);
        }
 
        // Pemisahan data antar-perangkat: grafik pasien/dokter mengirim
        // ?device_code= miliknya. Bila cache sedang menampung payload
        // perangkat LAIN, balas kosong supaya sinyal pasien lain tidak
        // tergambar (privasi) — statusnya "tidak terhubung", bukan
        // "dinonaktifkan", agar peringatan tidak muncul salah.
        if ($filterCode !== '' && (string) ($data['device_code'] ?? '') !== $filterCode) {
            $registered = (bool) Cache::remember(self::activeFlagKey($filterCode), self::CACHE_TTL_DEVICE_ACTIVE,
                fn () => (bool) Device::where('device_uid', $filterCode)->value('is_registered'));
 
            return response()->json([
                'packet_id'     => null,
                'device_code'   => $filterCode,
                'raw_ecg'       => [],
                'sample_count'  => 0,
                'bpm'           => null,
                'bpm_server'    => null,
                'sampling_rate' => null,
                'lead_off'      => true,
                'is_online'     => false,
                'device_active' => $registered,
                'device_state'  => $registered ? 'offline' : 'nonaktif',
                'received_at'   => null,
                'sample'        => null,
            ]);
        }
 
        // Sinkron status perangkat: jika admin menonaktifkan perangkat pemilik
        // payload ini, sampel & BPM dikosongkan dan is_online=false sehingga
        // SEMUA halaman realtime (pasien, dokter, admin) berhenti serentak.
        // Status di-cache 5 detik (polling 100 ms tidak menumbuk DB) dan dibuang
        // paksa oleh DeviceController@toggle supaya perubahan langsung terasa.
        $deviceCode = (string) ($data['device_code'] ?? '');
        $deviceActive = $deviceCode !== ''
            ? (bool) Cache::remember(self::activeFlagKey($deviceCode), self::CACHE_TTL_DEVICE_ACTIVE,
                fn () => (bool) Device::where('device_uid', $deviceCode)->value('is_registered'))
            : false;
 
        $samples  = $deviceActive && is_array($data['raw_ecg'] ?? null) ? $data['raw_ecg'] : [];
        $bpm      = $deviceActive ? ($data['bpm'] ?? null) : null;
        $leadOff  = $data['lead_off'] ?? false;
        $lastVal  = ! empty($samples) ? end($samples) : 0;
 
        // Pastikan paket masih segar (masuk dalam 5 detik terakhir) & elektroda terpasang
        $isFresh  = isset($data['received_at'])
            && abs(Carbon::parse($data['received_at'])->diffInSeconds(now())) <= 5;
        $isOnline = $deviceActive && $isFresh && ($leadOff !== true) && ! empty($samples);
 
        // State untuk pesan status: nonaktif (admin mematikan) / online /
        // offline (terdaftar tapi sedang tidak mengirim data segar).
        $deviceState = ! $deviceActive ? 'nonaktif' : ($isOnline ? 'online' : 'offline');
 
        // FIX grafik: kirim SEMUA paket sesudah after_seq (bukan cuma yang
        // terakhir). Browser menyimpan seq terakhir yang sudah digambar.
        $afterSeq = (int) $request->query('after_seq', 0);
        $packets = [];
        if ($deviceActive && $deviceCode !== '') {
            $ring = Cache::get(self::ringKey($deviceCode), []);
            foreach ($ring as $p) {
                if ($afterSeq <= 0 || $p['seq'] > $afterSeq) {
                    $packets[] = $p;
                }
            }
            if ($afterSeq <= 0 && $packets) {
                $packets = [end($packets)]; // muat pertama: cukup paket terbaru
            }
        }
 
        return response()->json(array_merge($data, [
            'packets'       => $packets,
            'raw_ecg'       => $samples,
            'bpm'           => $bpm,
            'is_online'     => $isOnline,
            'device_active' => $deviceActive,
            'device_state'  => $deviceState,
            'bpm_server'    => $bpm,
            'sample'        => $deviceActive ? [
                'bpm'        => $bpm,
                'voltage_mv' => $lastVal,
            ] : null,
        ]));
    }
 
    /** Jumlah paket yang ditahan di ring buffer (50 paket ≈ 5 detik @10 paket/s). */
    public const RING_SIZE = 50;
 
    public static function ringKey(string $deviceUid): string
    {
        return 'ekg_ring_'.md5($deviceUid);
    }
 
    /**
     * Tambahkan paket ke ring buffer perangkat dan kembalikan nomor urutnya.
     * Dikunci per perangkat agar dua ingest yang nyaris bersamaan tidak
     * saling menimpa isi buffer.
     */
    private function pushRing(string $deviceUid, array $data): int
    {
        $key = self::ringKey($deviceUid);
        $lock = null;
        try {
            $lock = Cache::lock($key.'_lock', 5);
            $lock->block(2);
        } catch (\Throwable $e) {
            $lock = null;
        }
 
        try {
            // Tidak memakai Cache::increment: store "database" mengembalikan
            // false untuk kunci yang belum ada.
            $seq = (int) Cache::get($key.'_seq', 0) + 1;
            Cache::forever($key.'_seq', $seq);
            $ring = Cache::get($key, []);
            $ring[] = [
                'seq'           => $seq,
                'raw_ecg'       => $data['raw_ecg'],
                'sampling_rate' => $data['sampling_rate'],
                'lead_off'      => $data['lead_off'],
                'bpm'           => $data['bpm'],
            ];
            if (count($ring) > self::RING_SIZE) {
                $ring = array_slice($ring, -self::RING_SIZE);
            }
            Cache::put($key, $ring, self::CACHE_TTL);
 
            return $seq;
        } finally {
            $lock?->release();
        }
    }
 
    /** Halaman web grafik realtime yang mem-polling /api/ekg/latest. */
    public function live()
    {
        return view('ekg.live');
    }
 
    /**
     * Simpan payload HTTP ESP32 ke database: sesi 'aktif' + paket + sampel.
     *
     * Persis mengikuti aturan worker MQTT versi JSON:
     * - Perangkat belum di-link ke pasien → sesi/paket dilewati (hanya cache),
     *   sama seperti pesan worker "terdaftar tetapi belum di-link ke pasien".
     * - Sesi dipakai ulang selama perangkat terus mengirim; bila hening lebih
     *   lama dari session_gap detik, sesi ditutup ('selesai', ended_at = paket
     *   terakhir) dan sesi baru dibuat otomatis pada paket berikutnya.
     * - Timestamp per sampel dihitung mundur dari waktu diterima sesuai
     *   sampling rate (mirip worker), supaya rekap BPM per menit akurat.
     *
     * Mengembalikan session_code, atau null bila penyimpanan dilewati.
     */
    private function persistPacket(Device $device, array $samples, int $samplingRate): ?string
    {
        if (! $device->patient_id) {
            return null; // Belum di-link ke pasien → hanya cache, tanpa DB.
        }
 
        $gap = max(30, (int) config('healthekg.ingest.session_gap', 120));
        $receivedAt = now();
 
        // Kunci per perangkat supaya dua paket yang datang nyaris bersamaan
        // tidak saling menyerobot (dobel paket / sesi ganda). Bila cache store
        // tidak mendukung lock, lanjut tanpa lock — keunikan (ekg_session_id,
        // packet_number) tetap menjaga data.
        $lock = null;
        try {
            $lock = Cache::lock('ekg-ingest-'.$device->id, 10);
            $lock->block(5);
        } catch (\Throwable $e) {
            $lock = null;
        }
 
        try {
            $result = DB::transaction(function () use ($device, $samples, $samplingRate, $receivedAt, $gap) {
                // 1) Tutup sesi 'aktif' yang terbengkalai (hening > gap detik).
                //    ended_at mengikuti updated_at masing-masing = waktu paket terakhir.
                $staleIds = EkgSession::where('device_id', $device->id)
                    ->where('status', 'aktif')
                    ->where('updated_at', '<', $receivedAt->copy()->subSeconds($gap))
                    ->pluck('id');
 
                if ($staleIds->isNotEmpty()) {
                    EkgSession::whereIn('id', $staleIds)->update([
                        'status'   => 'selesai',
                        'ended_at' => DB::raw('updated_at'),
                    ]);
                }
 
                // 2) Lanjutkan sesi aktif milik perangkat ini, atau buat sesi baru.
                $session = EkgSession::where('device_id', $device->id)
                    ->where('status', 'aktif')
                    ->orderByDesc('started_at')
                    ->lockForUpdate()
                    ->first();
 
                $isNew = false;
                if (! $session) {
                    $session = EkgSession::create([
                        'session_code'  => $this->newSessionCode(),
                        'patient_id'    => $device->patient_id,
                        'doctor_id'     => Patient::where('id', $device->patient_id)->value('doctor_id'),
                        'device_id'     => $device->id,
                        'sampling_rate' => $samplingRate,
                        'started_at'    => $receivedAt,
                        'status'        => 'aktif',
                    ]);
                    $isNew = true;
                }
 
                // 3) Simpan paket + sampel (timestamp mundur per sampel, sama
                //    seperti worker menyimpan payload JSON).
                $count = count($samples);
                $packetNumber = (int) $session->packet_count + 1;
 
                $packetId = DB::table('ekg_packets')->insertGetId([
                    'ekg_session_id' => $session->id,
                    'device_id'      => $device->id,
                    'device_uid'     => $device->device_uid,
                    'packet_number'  => $packetNumber,
                    'sample_count'   => $count,
                    'sampling_rate'  => $samplingRate,
                    'device_time'    => $receivedAt->format('Y-m-d H:i:s.v'),
                    'received_at'    => $receivedAt->format('Y-m-d H:i:s.v'),
                    'payload_size'   => strlen(json_encode($samples)),
                    'created_at'     => $receivedAt,
                    'updated_at'     => $receivedAt,
                ]);
 
                // FIX timestamp: dulu tiap paket dihitung mundur dari waktu
                // TERIMA server. Paket yang tiba berdempetan (selisih ~10 ms)
                // jadi punya rentang waktu yang saling tumpang-tindih → urutan
                // sampled_at kacau (zig-zag) di grafik riwayat. Sekarang jam
                // sampel DILANJUTKAN dari sampel terakhir sesi (+4 ms @250 Hz);
                // hanya di-reset ke waktu terima bila sela/geser > 1 detik
                // (paket hilang / perangkat sempat mati).
                $stepMs = 1000.0 / max(1, $samplingRate);
                $receivedMs = $receivedAt->getPreciseTimestamp(3);
                $anchorMs = $receivedMs - ($count - 1) * $stepMs; // versi lama
                $clockKey = 'ekg_clock_'.$session->id;
                $lastMs = Cache::get($clockKey);
                if ($lastMs !== null) {
                    $nextMs = $lastMs + $stepMs;
                    if (abs($nextMs - $anchorMs) <= 1000) {
                        $anchorMs = $nextMs;
                    }
                }
                Cache::put($clockKey, $anchorMs + ($count - 1) * $stepMs, $gap);
 
                $rows = [];
                foreach ($samples as $i => $mv) {
                    $tMs = (int) round($anchorMs + $i * $stepMs);
                    $rows[] = [
                        'ekg_session_id' => $session->id,
                        'ekg_packet_id'  => $packetId,
                        'seq'            => $i,
                        // Catatan: kolom ini berisi nilai ADC mentah (0–1023),
                        // bukan mV. 0 = lead-off dari firmware.
                        'value_mv'       => round((float) $mv, 3),
                        'sampled_at'     => Carbon::createFromTimestampMs($tMs)
                            ->setTimezone($receivedAt->getTimezone())
                            ->format('Y-m-d H:i:s.v'),
                        'created_at'     => $receivedAt->format('Y-m-d H:i:s.v'),
                    ];
                }
                DB::table('ekg_samples')->insert($rows);
 
                // 4) Perbarui penghitung sesi + nomor paket terakhir perangkat.
                DB::table('ekg_sessions')->where('id', $session->id)->update([
                    'sample_count' => DB::raw('sample_count + '.$count),
                    'packet_count' => DB::raw('packet_count + 1'),
                    'updated_at'   => $receivedAt->format('Y-m-d H:i:s.v'),
                ]);
                DB::table('devices')->where('id', $device->id)->update([
                    'last_packet_number' => $packetNumber,
                ]);
 
                return [
                    'code'     => $session->session_code,
                    'id'       => $session->id,
                    'doctorId' => $session->doctor_id,
                    'deviceId' => $device->id,
                    'isNew'    => $isNew,
                ];
            });
 
            if ($result['isNew']) {
                $this->notifyNewSession($result['id'], $result['code'], $result['doctorId'], $result['deviceId']);
            }
 
            return $result['code'];
        } finally {
            $lock?->release();
        }
    }
 
    /** Kode sesi baru yang mudah dibaca manusia: SESS-tanggal-jam-acak. */
    private function newSessionCode(): string
    {
        return 'SESS-'.now()->format('Ymd-His').'-'.Str::upper(Str::random(6));
    }
 
    /**
     * Notifikasi "sesi baru" ke admin & dokter penanggung jawab — mirip
     * worker MQTT (notify_new_session). Link diarahkan ke halaman yang
     * benar-benar ada: detail perangkat (admin) / monitoring (dokter).
     */
    private function notifyNewSession(int $sessionId, string $code, ?int $doctorId, int $deviceId): void
    {
        try {
            $short = Str::limit($code, 16, '…');
 
            $adminIds = User::where('role', 'admin')->where('is_active', true)->pluck('id');
            foreach ($adminIds as $uid) {
                AppNotification::create([
                    'user_id'    => $uid,
                    'category'   => 'sesi',
                    'title'      => 'Sesi pemeriksaan baru dimulai',
                    'body'       => 'Sesi '.$short.' diterima dari perangkat untuk pasien terdaftar.',
                    'link'       => '/admin/devices/'.$deviceId,
                    'is_read'    => false,
                    'created_at' => now(),
                ]);
            }
 
            if ($doctorId) {
                $docUserIds = DB::table('doctors')->where('id', $doctorId)
                    ->whereNotNull('user_id')->pluck('user_id');
                foreach ($docUserIds as $uid) {
                    AppNotification::create([
                        'user_id'    => $uid,
                        'category'   => 'sesi',
                        'title'      => 'Sesi pemeriksaan baru dimulai',
                        'body'       => 'Sesi '.$short.' untuk pasien Anda sedang berjalan.',
                        'link'       => '/doctor/monitoring/'.$sessionId,
                        'is_read'    => false,
                        'created_at' => now(),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}