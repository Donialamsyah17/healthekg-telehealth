@extends('layouts.app')
@section('title', 'Riwayat EKG')
@section('content')
<div class="page-head">
    <div>
        <h1>Riwayat EKG</h1>
    </div>
    <div class="page-actions">
        <a class="btn btn-accent" href="{{ route('doctor.history.export', array_filter(request()->only(['q', 'from', 'to']))) }}"
           title="Unduh laporan Excel sesuai filter yang sedang dipilih">
            <x-icon name="download"/> Download Excel
        </a>
    </div>
</div>

<div class="card">
    <form method="GET" class="toolbar">
        <div class="field" style="flex:1;max-width:240px">
            <label>Cari</label>
            <input type="text" name="q" value="{{ request('q') }}" placeholder="Nama pasien atau session ID">
        </div>
        <div class="field">
            <label>Dari</label>
            <input type="date" name="from" value="{{ request('from') }}">
        </div>
        <div class="field">
            <label>Sampai</label>
            <input type="date" name="to" value="{{ request('to') }}">
        </div>
        <button type="submit" class="btn btn-primary"><x-icon name="search"/> Filter</button>
        <a href="{{ route('doctor.history.index') }}" class="btn btn-outline">Reset</a>
    </form>

    @if($sessions->isEmpty())
        <x-empty-state title="Belum ada riwayat pemeriksaan" message="Sesi yang tercatat akan muncul di sini beserta metadata pemeriksaannya." icon="clock"/>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Session ID</th><th>Pasien</th><th>Waktu</th><th>Durasi</th>
                    <th>Device</th><th>Sampel</th><th>Status</th><th>Aksi</th>
                </tr>
                </thead>
                <tbody>
                @foreach($sessions as $s)
                    {{-- Baris sesi: diklik untuk membuka rekap per menit + kotak pasien
                         di baris di bawahnya (perilaku sama dengan Riwayat EKG pasien).
                         data-aktif menandai sesi yang masih berjalan — panelnya ikut
                         diperbarui otomatis (polling 5 detik). --}}
                    <tr class="session-row" data-rekap-url="{{ route('doctor.history.rekap', $s) }}"
                        @if($s->status === 'aktif') data-aktif="1" @endif
                        tabindex="0" aria-expanded="false"
                        title="Klik untuk membuka Rekap Pengukuran per Menit">
                        <td class="mono small">
                            <span class="row-chev" aria-hidden="true">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                     stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="6 9 12 15 18 9"/>
                                </svg>
                            </span>
                            {{ \Illuminate\Support\Str::limit($s->session_code, 16) }}
                        </td>
                        <td>{{ $s->patient?->name }} <span class="small" style="color:#8a94a6;">({{ $s->patient?->code }})</span></td>
                        <td class="small">{{ $s->started_at?->locale('id')->translatedFormat('d M Y H:i') }}</td>
                        <td class="small">{{ \App\Support\EkgRecap::durasiRingkas($s->durationSeconds()) }}</td>
                        <td class="mono small">{{ $s->device?->device_uid }}</td>
                        <td>{{ number_format($s->sample_count, 0, ',', '.') }}</td>
                        <td><x-badge :status="$s->status"/></td>
                        <td><a class="btn btn-accent btn-sm" href="{{ route('doctor.monitoring.show', $s) }}"
                               onclick="event.stopPropagation()">Buka Waveform</a></td>
                    </tr>
                    {{-- Panel rekap + kotak pasien: diisi lewat AJAX saat baris sesi diklik --}}
                    <tr class="recap-row" hidden>
                        <td colspan="8">
                            <div class="recap-panel"></div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
(function () {
    // Perilaku sama persis dengan halaman Riwayat EKG pasien: baris diklik
    // (atau Enter/spasi saat fokus) untuk membuka panel "Rekap Pengukuran per
    // Menit" + kotak identitas pasien. Rekap diambil lewat AJAX (lazy load).
    // Sesi yang MASIH BERJALAN (data-aktif="1") di-refresh tiap 5 detik;
    // polling berhenti saat sesi berakhir / panel ditutup.
    document.querySelectorAll('tr.session-row').forEach(function (row) {
        row.addEventListener('click', function () { toggle(row); });
        row.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                toggle(row);
            }
        });
    });

    var pollTimer = null;

    function ambilRekap(url) {
        return fetch(url, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            credentials: 'same-origin'
        })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (d) {
                if (!d || !d.html) throw new Error('empty');
                return d.html;
            });
    }

    function berhentiPolling() {
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
    }

    function mulaiPolling(row, panel) {
        berhentiPolling();
        if (row.dataset.aktif !== '1') return;
        pollTimer = setInterval(function () {
            var recapRow = row.nextElementSibling;
            if (!recapRow || recapRow.hidden) { berhentiPolling(); return; }
            ambilRekap(row.dataset.rekapUrl)
                .then(function (html) {
                    if (recapRow.hidden) { berhentiPolling(); return; }
                    panel.innerHTML = html;
                    if (html.indexOf('recap-status-live') === -1) berhentiPolling();
                })
                .catch(function () { /* diamkan — dicoba lagi pada tick berikutnya */ });
        }, 5000);
    }

    function toggle(row) {
        var panel = row.nextElementSibling && row.nextElementSibling.querySelector('.recap-panel');
        var recapRow = row.nextElementSibling;
        if (!recapRow || !recapRow.classList.contains('recap-row')) return;

        var isOpen = !recapRow.hidden;
        if (isOpen) {
            recapRow.hidden = true;
            row.classList.remove('open');
            row.setAttribute('aria-expanded', 'false');
            berhentiPolling();
            return;
        }

        recapRow.hidden = false;
        row.classList.add('open');
        row.setAttribute('aria-expanded', 'true');

        if (panel.dataset.loaded === '1') { mulaiPolling(row, panel); return; }

        panel.innerHTML = '<div class="recap-loading">Memuat rekap pengukuran…</div>';
        ambilRekap(row.dataset.rekapUrl)
            .then(function (html) {
                panel.innerHTML = html;
                panel.dataset.loaded = '1';
                mulaiPolling(row, panel);
            })
            .catch(function () {
                panel.innerHTML = '<div class="recap-error">Gagal memuat rekap. Tutup lalu klik baris lagi untuk mencoba ulang.</div>';
                panel.dataset.loaded = '';
            });
    }
})();
</script>
@endpush
