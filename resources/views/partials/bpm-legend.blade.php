{{-- KETERANGAN RENTANG BPM (4 kategori standar medis) --}}
{{-- Dipakai bareng di semua halaman yang menampilkan BPM (grafik realtime
     dashboard/monitoring, EKG Live, dan panel Rekap per Menit) supaya
     warna dan arti rentangnya konsisten di seluruh role.
     Definisi kategori ada di App\Support\BpmKategori (server) yang
     disalin juga ke HEKG.bpmKategori di public/assets/js/app.js. --}}
<div class="bpm-legend" style="display:flex;flex-wrap:wrap;gap:6px 16px;align-items:center;margin:8px 0 10px;">
    <span style="font-size:.78rem;font-weight:700;color:#5B6B84;text-transform:uppercase;letter-spacing:.04em;">Rentang BPM:</span>
    @foreach(\App\Support\BpmKategori::daftar() as $k)
        <span title="{{ $k['ket'] }}" style="display:inline-flex;align-items:center;gap:6px;font-size:.8rem;color:#334155;">
            <span aria-hidden="true" style="width:11px;height:11px;border-radius:3px;background:{{ $k['color'] }};display:inline-block;"></span>
            <strong style="font-weight:600;">{{ $k['short'] }}</strong>
            <span class="mono" style="color:#8A94A6;">{{ $k['rentang'] }}</span>
        </span>
    @endforeach
</div>
