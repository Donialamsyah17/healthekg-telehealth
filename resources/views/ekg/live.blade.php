@extends('layouts.app')
@section('title', 'EKG Realtime (API ESP32)')

@section('content')
<div class="page-head">
    <div>
        <h1>EKG Realtime — Jalur API ESP32</h1>
        <div class="page-desc">
            Grafik langsung dari payload terbaru yang dikirim ESP32 ke API
            (POST /api/ekg/ingest). Frontend membaca lewat GET /api/ekg/latest
            (cache 60 detik — bukan database). Jalur MQTT worker untuk riwayat/rekap tidak berubah.
        </div>
    </div>
</div>

<div class="card"
     id="ekgLiveRoot"
     data-poll-url="{{ route('api.ekg.latest') }}"
     data-poll-ms="100"
     data-max-points="750">
    {{-- Muncul otomatis (dari JS) ketika perangkat pemilik data terakhir dinonaktifkan admin --}}
    <div class="alert alert-danger" id="ekgLiveInactive" style="display:none;margin:0 0 12px">
        <strong>Perangkat dinonaktifkan oleh Admin.</strong>
        Grafik realtime dihentikan di semua halaman (Admin, Dokter, Pasien) sampai perangkat
        diaktifkan kembali di menu Manajemen Perangkat.
    </div>
    <div class="card-head">
        <div>
            <h2 class="card-title"><x-icon name="activity"/> Grafik EKG Realtime</h2>
            <p class="card-sub">
                Format baru: paket tiap ±100 ms berisi array ±25 sampel (250 Hz).
                Jendela tampilan 750 titik terakhir (≈ 3 detik); update tanpa animasi agar mulus.
            </p>
        </div>
        <span id="ekgLiveLead"
              style="padding:.35rem .8rem;border-radius:999px;font-size:.85rem;font-weight:600;white-space:nowrap;">Elektroda: -</span>
    </div>

    <div class="ecg-meta">
        <div class="meta-item">
            <div class="meta-label">Detak Jantung (BPM)</div>
            <div class="meta-value"><span id="ekgLiveBpm">—</span></div>
            {{-- Chip kategori BPM: warna mengikuti rentang (4 kategori medis),
                 diisi ulang oleh ekg-realtime.js tiap kali BPM diperbarui. --}}
            <div id="ekgLiveBpmKategori"
                 style="margin-top:2px;font-size:.78rem;font-weight:700;padding:.15rem .6rem;border-radius:999px;background:#EEF2F7;color:#8A94A6;display:inline-block;">
                Menunggu data…
            </div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Sampling Rate</div>
            <div class="meta-value"><span id="ekgLiveRate">—</span></div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Paket Digambar</div>
            <div class="meta-value" id="ekgLivePackets">0</div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Update Terakhir</div>
            <div class="meta-value"><span id="ekgLiveUpdated">-</span></div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Status Polling</div>
            <div class="meta-value"><span class="live-dot" id="ekgLiveDot"></span><span id="ekgLiveStatus">Memuat…</span></div>
        </div>
    </div>

    {{-- Keterangan 4 rentang warna BPM (sama di semua role) --}}
    @include('partials.bpm-legend')

    <div class="chart-box tall">
        <canvas id="ekgLiveCanvas"></canvas>
    </div>

    <div class="method-note">
        <strong>Keterangan:</strong> sumbu-X menampilkan waktu relatif jendela (detik);
        sumbu-Y amplitudo (mV) sesuai angka dari perangkat. Angka BPM dan status Lead-Off
        dibaca langsung dari field <code>bpm</code> dan <code>lead_off</code> pada payload perangkat.
        Paket didedupe memakai <code>packet_id</code> sehingga batch yang sama tidak digambar dua kali,
        dan nilai NaN dibuang otomatis.
    </div>
</div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/js/ekg-realtime.js') }}?v={{ filemtime(public_path('assets/js/ekg-realtime.js')) }}"></script>
@endpush
