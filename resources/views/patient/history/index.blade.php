@extends('layouts.app')
@section('title', 'Riwayat EKG')
@section('content')
<div class="page-head">
    <div>
        <h1>Riwayat EKG Saya</h1>
    </div>
</div>

<div class="card">
    @if(!$patient)
        <x-empty-state title="Profil pasien belum ditautkan" message="Hubungi petugas Puskesmas." icon="users"/>
    @else
        <form method="GET" class="toolbar">
            <div class="field">
                <label>Dari</label>
                <input type="date" name="from" value="{{ request('from') }}">
            </div>
            <div class="field">
                <label>Sampai</label>
                <input type="date" name="to" value="{{ request('to') }}">
            </div>
            <button type="submit" class="btn btn-primary"><x-icon name="search"/> Filter</button>
            <a href="{{ route('patient.history.index') }}" class="btn btn-outline">Reset</a>
        </form>

        @if($sessions->isEmpty())
            <x-empty-state title="Belum ada riwayat pemeriksaan" message="Riwayat Anda akan muncul setelah ada pemeriksaan yang dilakukan." icon="clock"/>
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr><th>Session ID</th><th>Tanggal Pemeriksaan</th><th>Durasi</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                    @foreach($sessions as $s)
                        {{-- Baris sesi: diklik untuk membuka rekap per menit di baris di bawahnya.
                             data-aktif menandai sesi yang masih berjalan — panelnya ikut
                             diperbarui otomatis (polling) supaya hitungannya realtime. --}}
                        <tr class="session-row" data-rekap-url="{{ route('patient.history.rekap', $s) }}"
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
                                {{ \Illuminate\Support\Str::limit($s->session_code, 12) }}
                            </td>
                            <td class="small">{{ $s->started_at?->locale('id')->translatedFormat('d M Y H:i') }}</td>
                            <td class="small">{{ \App\Support\EkgRecap::durasiRingkas($s->durationSeconds()) }}</td>
                            <td><x-badge :status="$s->status"/></td>
                        </tr>
                        {{-- Panel rekap: diisi lewat AJAX saat baris sesi diklik --}}
                        <tr class="recap-row" hidden>
                            <td colspan="4">
                                <div class="recap-panel"></div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
@endsection

@push('scripts')
<script>
(function () {
    // Baris riwayat bisa diklik (atau Enter/spasi saat fokus keyboard) untuk
    // membuka / menutup panel "Rekap Pengukuran per Menit" di bawah barisnya.
    // Rekap diambil lewat AJAX (lazy load) supaya halaman riwayat ringan.
    // Untuk sesi yang MASIH BERJALAN (data-aktif="1"), panel di-refresh tiap
    // 5 detik sehingga hitungan BPM-nya realtime mengikuti grafik monitor;
    // polling berhenti otomatis begitu sesi berakhir atau panel ditutup.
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

    // Polling rekap untuk satu baris sesi aktif. Berhenti bila: panel ditutup,
    // baris lain dibuka, atau server melaporkan sesi sudah tidak aktif.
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
                    // Chip "recap-status-live" hilang = sesi sudah berakhir.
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
                panel.dataset.loaded = ''; // biarkan bisa dicoba ulang
            });
    }
})();
</script>
@endpush
