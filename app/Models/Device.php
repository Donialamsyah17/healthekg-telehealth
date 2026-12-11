<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Device extends Model
{
    protected $fillable = [
        'device_uid', 'name', 'type', 'patient_id', 'firmware_version',
        'is_registered', 'notes', 'last_message_at', 'last_packet_number',
    ];

    protected $casts = [
        'is_registered' => 'boolean',
        'last_message_at' => 'datetime',
    ];

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function sessions()
    {
        return $this->hasMany(EkgSession::class);
    }

    public function transmissionLogs()
    {
        return $this->hasMany(TransmissionLog::class, 'device_uid', 'device_uid');
    }

    /**
     * Status data perangkat dihitung dari pesan terakhir yang benar-benar diterima.
     * Jika admin menonaktifkan perangkat (toggle Manajemen Perangkat), statusnya
     * 'nonaktif' di SEMUA role (admin, dokter, pasien) — sumber status tunggal.
     * Tanpa nonaktif, hasilnya:
     * - 'aktif'  : pesan terakhir < heartbeat timeout
     * - 'idle'   : pernah mengirim, tetapi sudah lama tidak ada data
     * - 'unknown': belum pernah mengirim pesan / status tidak dapat ditentukan
     */
    public function dataStatus(): array
    {
        // Admin mematikan perangkat → grafik & data realtime dihentikan di
        // sisi pasien dan dokter juga (satu saklar untuk semua).
        if (! $this->is_registered) {
            return ['nonaktif', 'Dinonaktifkan oleh Admin'];
        }

        $timeout = (int) config('healthekg.device.heartbeat_timeout', 300);

        if (! $this->last_message_at) {
            // Terdaftar tetapi belum pernah mengirim apa pun → bukan ulah admin;
            // pesannya "tidak terhubung", bukan "dinonaktifkan".
            return ['unknown', 'Perangkat tidak terhubung (belum pernah mengirim data)'];
        }

        $idleSeconds = (int) abs($this->last_message_at->diffInSeconds(now()));

        if ($idleSeconds <= $timeout) {
            return ['aktif', 'Data diterima '.$idleSeconds.' detik lalu'];
        }

        // Perangkat berhenti mengirim (ESP32 mati / koneksi putus) — pesan
        // dibedakan dari "Dinonaktifkan oleh Admin" supaya pasien tidak salah
        // paham bahwa admin mematikan perangkatnya.
        return ['idle', 'Perangkat tidak terhubung (terakhir kirim '.$this->last_message_at->locale('id')->diffForHumans().')'];
    }

    /**
     * Akhiri SEMUA sesi berstatus 'aktif' milik perangkat ini.
     * Dipanggil saat admin menonaktifkan perangkat supaya dashboard pasien,
     * dokter, dan admin menampilkan status yang sama (sesi berakhir),
     * dan polling grafik berhenti secara alami.
     * Mengembalikan jumlah sesi yang diakhiri.
     */
    public function endActiveSessions(): int
    {
        $now = now();

        return $this->sessions()
            ->where('status', 'aktif')
            ->update([
                'status' => 'dihentikan',
                'ended_at' => $now,
                'updated_at' => $now,
            ]);
    }
}
