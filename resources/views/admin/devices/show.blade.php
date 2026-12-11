@extends('layouts.app')
@section('title', 'Detail Perangkat')
@section('content')
<div class="page-head">
    <div>
        <h1>Perangkat <span class="mono">{{ $device->device_uid }}</span></h1>
        <div class="page-desc">{{ $device->name }} · {{ $device->type ?? 'Tipe belum diisi' }}</div>
    </div>
    <div class="page-actions">
        <a href="{{ route('admin.devices.index') }}" class="btn btn-outline">Kembali</a>
        <a href="{{ route('admin.devices.edit', $device) }}" class="btn btn-primary"><x-icon name="edit"/> Edit</a>
        <form method="POST" action="{{ route('admin.devices.toggle', $device) }}"
              data-confirm="{{ $device->is_registered
                  ? 'Nonaktifkan perangkat ini? Grafik realtime di sisi Pasien & Dokter langsung berhenti dan sesi pemeriksaan berjalan ikut diakhiri.'
                  : 'Aktifkan kembali registrasi perangkat?' }}">
            @csrf
            <button type="submit" class="btn {{ $device->is_registered ? 'btn-danger' : 'btn-accent' }}">
                {{ $device->is_registered ? 'Nonaktifkan Registrasi' : 'Aktifkan Registrasi' }}
            </button>
        </form>
    </div>
</div>

{{-- WIDGET LIVE MONITORING EKG DARI ESP32 --}}
<div class="card" style="margin-bottom: 20px; border-left: 4px solid #007bff;">
    <h2 class="card-title" style="display: flex; align-items: center; justify-content: space-between;">
        <span>Monitoring Real-time ESP32</span>
        <span id="live-status-badge" class="badge" style="background: #6c757d; color: #fff;">MENUNGGU DATA</span>
    </h2>
    @if(!$device->is_registered)
    <div class="alert alert-danger" style="margin:12px 0;display:flex;align-items:flex-start;gap:8px">
        <span style="font-size:1.1rem">&#9888;</span>
        <div>
            <strong>Perangkat sedang DINONAKTIFKAN.</strong>
            Data realtime tidak diterima dan tidak ditampilkan — di sini maupun di dashboard Pasien &amp; Dokter.
            Tekan tombol <strong>Aktifkan Registrasi</strong> untuk mengizinkan kembali.
        </div>
    </div>
    @endif
    <div class="grid grid-2" style="margin-top: 10px;">
        <div style="background: #f8f9fa; padding: 15px; border-radius: 8px; text-align: center;">
            <small class="muted" style="display: block; font-weight: 600;">DETAK JANTUNG (BPM)</small>
            <span id="live-bpm-value" class="mono" style="font-size: 2.5rem; font-weight: bold; color: #007bff;">--</span>
            <span style="font-size: 0.9rem; color: #6c757d;">BPM</span>
        </div>
        <div style="background: #f8f9fa; padding: 15px; border-radius: 8px; text-align: center;">
            <small class="muted" style="display: block; font-weight: 600;">SINYAL RAW EKG</small>
            <span id="live-raw-value" class="mono" style="font-size: 2.5rem; font-weight: bold; color: #28a745;">--</span>
            <span style="font-size: 0.9rem; color: #6c757d;">mV / ADC</span>
        </div>
    </div>
</div>

<div class="grid grid-2">
    <div class="card">
        <h2 class="card-title">Informasi Perangkat</h2>
        <dl class="detail-list">
            <dt>Device ID</dt><dd class="mono">{{ $device->device_uid }}</dd>
            <dt>Nama</dt><dd>{{ $device->name }}</dd>
            <dt>Tipe</dt><dd>{{ $device->type ?? '-' }}</dd>
            <dt>Pasien Terkait</dt><dd>{{ $device->patient?->name ?? 'Belum dihubungkan' }}</dd>
            <dt>Firmware</dt><dd class="mono">{{ $device->firmware_version ?? '-' }}</dd>
            <dt>Terdaftar Pada</dt><dd>{{ $device->created_at?->format('d-m-Y H:i') }}</dd>
            <dt>Status Registrasi</dt><dd><x-badge :status="$device->is_registered ? 'aktif' : 'nonaktif'"/></dd>
            <dt>Catatan Teknis</dt><dd>{{ $device->notes ?? '-' }}</dd>
        </dl>
    </div>

    <div class="card">
        <h2 class="card-title">Konektivitas</h2>
        <dl class="detail-list">
            <dt>Pesan Terakhir</dt><dd id="live-last-message">{{ $device->last_message_at?->locale('id')->translatedFormat('d M Y H:i:s') ?? 'Belum pernah menerima pesan' }}</dd>
            <dt>Nomor Paket Terakhir</dt><dd class="mono">{{ $device->last_packet_number ? '#'.$device->last_packet_number : '-' }}</dd>
        </dl>
        <div style="margin-top:8px">
            <x-badge :status="$statusKey">{{ $statusText }}</x-badge>
        </div>
        <div class="method-note">
            Status dihitung dari pesan terakhir yang diproses worker dengan ambang
            {{ config('healthekg.device.heartbeat_timeout') }} detik. Ketika perangkat dinonaktifkan,
            grafik realtime di sisi Pasien &amp; Dokter ikut berhenti otomatis.
        </div>

        <h2 class="card-title" style="margin-top:16px">Event Konektivitas</h2>
        @if($events->isEmpty())
            <p class="muted small">Belum ada event konektivitas tercatat.</p>
        @else
            <ul class="small" style="margin:4px 0 0;padding-left:18px">
                @foreach($events as $e)
                    <li>{{ $e->occurred_at?->locale('id')->translatedFormat('d M H:i') }} — {{ $e->event_type }} ({{ $e->status }})</li>
                @endforeach
            </ul>
        @endif
    </div>
</div>

<div class="card">
    <h2 class="card-title">Riwayat Sesi Perangkat</h2>
    @if($sessions->isEmpty())
        <x-empty-state title="Belum ada sesi" message="Sesi pemeriksaan dari perangkat ini akan muncul setelah perangkat mengirim data." icon="activity"/>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Session ID</th><th>Pasien</th><th>Mulai</th><th>Sampel</th><th>Status</th><th></th></tr></thead>
                <tbody>
                @foreach($sessions as $s)
                    <tr>
                        <td class="mono small">{{ \Illuminate\Support\Str::limit($s->session_code, 16) }}</td>
                        <td>{{ $s->patient?->name }}</td>
                        <td class="small">{{ $s->started_at?->locale('id')->translatedFormat('d M Y H:i') }}</td>
                        <td>{{ number_format($s->sample_count, 0, ',', '.') }}</td>
                        <td><x-badge :status="$s->status"/></td>
                        <td></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card">
    <h2 class="card-title">Log Komunikasi Terakhir</h2>
    @if($logs->isEmpty())
        <x-empty-state title="Belum ada log" message="Log transmisi perangkat ini akan muncul setelah ada pertukaran data." icon="list"/>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Waktu</th><th>Paket</th><th>Tipe</th><th>Status</th><th>Error</th></tr></thead>
                <tbody>
                @foreach($logs as $l)
                    <tr>
                        <td class="small">{{ $l->received_at?->locale('id')->translatedFormat('d M H:i:s') }}</td>
                        <td class="mono small">{{ $l->packet_number ? '#'.$l->packet_number : '-' }}</td>
                        <td class="small">{{ $l->message_type }}</td>
                        <td><x-badge :status="$l->status"/></td>
                        <td class="mono small">{{ $l->error_code ?? '-' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

{{-- SCRIPT REAL-TIME SYNC ESP32 --}}
<script>
    document.addEventListener("DOMContentLoaded", function () {
        const deviceUid = "{{ $device->device_uid }}";

        function fetchEkgData() {
            fetch('/api/v1/ekg/latest?device_code=' + encodeURIComponent(deviceUid))
                .then(r => r.json())
                .then(data => {
                    // Perangkat dinonaktifkan admin → widget ikut berhenti (sinkron
                    // dengan dashboard Pasien & Dokter).
                    if (data.device_active === false) {
                        const badge = document.getElementById('live-status-badge');
                        if (badge) {
                            badge.innerText = 'DINONAKTIF (ADMIN)';
                            badge.style.background = '#dc3545';
                        }
                        const bpmOff = document.getElementById('live-bpm-value');
                        const rawOff = document.getElementById('live-raw-value');
                        if (bpmOff) bpmOff.innerText = '--';
                        if (rawOff) rawOff.innerText = '--';
                        const statusEl = document.getElementById('device-status-text');
                        if (statusEl) {
                            statusEl.innerText = 'DINONAKTIFKAN OLEH ADMIN';
                            statusEl.className = 'status-offline';
                        }
                        return; // hentikan siklus fetch widget ini
                    }

                    // Update angka BPM (prioritas: bpm_server > sample.bpm)
                    const bpmValue = data.bpm_server ?? data.sample?.bpm ?? '--';
                    const bpmEl = document.getElementById('live-bpm-value');
                    if (bpmEl) bpmEl.innerText = (bpmValue === '--' ? '--' : bpmValue + ' BPM');

                    // Update Raw EKG value
                    if (data.sample && data.sample.voltage_mv) {
                        const rawEl = document.getElementById('live-raw-value');
                        if (rawEl) rawEl.innerText = data.sample.voltage_mv;
                    }

                    // Update status dot/indicator (kalau ada elemen status)
                    const statusEl = document.getElementById('device-status-text');
                    if (statusEl) {
                        if (data.is_online) {
                            statusEl.innerText = 'ONLINE / STREAMING';
                            statusEl.className = 'status-online';
                        } else {
                            statusEl.innerText = 'OFFLINE / IDLE';
                            statusEl.className = 'status-offline';
                        }
                    }
                })
                .catch(err => console.error('Fetch error:', err));
        }

        // Ambil data terbaru dari ESP32 setiap 1 detik
        setInterval(fetchEkgData, 1000);
    });
</script>
@endsection
