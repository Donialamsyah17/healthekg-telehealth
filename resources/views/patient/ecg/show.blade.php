@extends('layouts.app')
@section('title', 'Hasil Pengukuran EKG')
@section('content')
<div class="page-head">
    <div>
        <h1>Hasil Pengukuran EKG</h1>
        <div class="page-desc">
            Ini adalah hasil pemeriksaan tersimpan, bukan diagnosis medis — untuk penjelasan hasil,
            hubungi dokter penanggung jawab.
        </div>
    </div>
    <div class="page-actions">
        <a href="{{ route('patient.history.index') }}" class="btn btn-outline"><x-icon name="clock"/> Kembali ke Riwayat</a>
    </div>
</div>

@if($isActive)
    <div class="alert alert-info">
        Sesi pemeriksaan masih berjalan — rekap menit di bawah diperbarui otomatis setiap 5 detik,
        hitungannya mengikuti grafik yang tampil di monitor (dashboard Anda).
    </div>
@else
    <div class="alert alert-info">
        Sesi ini telah berakhir. Rekap di bawah menampilkan rekaman tersimpan (bukan pemantauan langsung).
    </div>
@endif

<div class="grid grid-6">
    <x-stat-card title="Durasi Rekaman" value="{{ $durasiRingkas }}" icon="clock" tone="cyan"/>
    <x-stat-card title="Total Sampel" value="{{ number_format($session->sample_count, 0, ',', '.') }}" icon="activity" tone="navy"/>
    <x-stat-card title="Laju Sampling" value="{{ $session->sampling_rate ? $session->sampling_rate.' Hz' : 'Belum ada data' }}" icon="cpu" tone="cyan"/>
    <x-stat-card title="Dokter Penanggung Jawab" value="{{ \Illuminate\Support\Str::limit($session->doctor?->name ?? 'Belum ditetapkan', 22) }}" icon="heart" tone="navy"/>
</div>

{{-- Rekap per menit: markup yang sama persis dengan panel Riwayat EKG
     (patient.history._rekap) supaya hitungan dan tampilannya tidak bisa beda.
     Untuk sesi aktif, kartu ini di-refresh tiap 5 detik via endpoint rekap.
     Tidak ada grafik di halaman ini — grafik EKG cukup ditampilkan di dashboard. --}}
<div class="card" id="rekap-otomatis"
     data-rekap-url="{{ route('patient.history.rekap', $session) }}"
     data-aktif="{{ $isActive ? '1' : '0' }}">
    @include('patient.history._rekap', [
        'session' => $session,
        'recap' => $recap,
        'totalMenit' => $totalMenit,
        'isActive' => $isActive,
    ])
</div>
@endsection

@push('scripts')
<script>
(function () {
    // Halaman ini tanpa grafik: untuk sesi yang MASIH BERJALAN, isi kartu rekap
    // di-refresh tiap 5 detik dari endpoint rekap yang sama dengan Riwayat EKG,
    // sehingga hitungan BPM-nya realtime mengikuti grafik di monitor (dashboard).
    // Polling berhenti otomatis begitu server melaporkan sesi sudah berakhir.
    var kartu = document.getElementById('rekap-otomatis');
    if (!kartu || kartu.dataset.aktif !== '1') return;

    var timer = setInterval(function () {
        fetch(kartu.dataset.rekapUrl, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            credentials: 'same-origin'
        })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (d) {
                if (!d || !d.html) throw new Error('empty');
                kartu.innerHTML = d.html;
                // Chip "recap-status-live" hilang = sesi sudah berakhir.
                if (d.html.indexOf('recap-status-live') === -1) clearInterval(timer);
            })
            .catch(function () { /* diamkan — dicoba lagi pada tick berikutnya */ });
    }, 5000);
})();
</script>
@endpush
