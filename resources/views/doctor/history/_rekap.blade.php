{{-- Isi panel "Rekap Pengukuran per Menit" untuk DOKTER — dimuat via AJAX
     saat baris riwayat diklik (doctor.history.rekap).
     Isinya sama dengan panel milik pasien (patient/history/_rekap.blade.php),
     DITAMBAH satu kotak identitas PASIEN di atas tabel supaya dokter selalu
     tahu riwayat ini milik pasien siapa.
     Sesi aktif: konten ini di-refresh tiap 5 detik oleh halaman pemanggil. --}}
<div class="card-head">
    <div>
        <h2 class="card-title"><x-icon name="clock"/> Rekap Pengukuran per Menit</h2>
        <p class="card-sub">
            Hitungan ulang detak jantung (BPM) per menit dari sampel asli perangkat pada sesi
            <span class="mono">{{ \Illuminate\Support\Str::limit($session->session_code, 14) }}</span>
            — sumber datanya sama dengan sinyal yang tampil di grafik monitor.
        </p>
    </div>
    <div>
        @if($isActive)
            <span class="recap-status recap-status-live"><x-icon name="activity"/> Sesi masih berjalan — 15 menit terakhir · diperbarui otomatis tiap 5 detik</span>
            <div class="small" style="color:#8a94a6; margin-top:4px;" id="recap-diperbarui">
                Terakhir diperbarui: {{ now()->format('H:i:s') }}
            </div>
        @else
            <span class="recap-status"><x-icon name="clock"/> 15 menit pertama rekaman</span>
        @endif
    </div>
</div>

{{-- KOTAK PASIEN: identitas pemilik riwayat EKG ini --}}
<div class="alert alert-info" style="margin:0 0 12px;">
    <strong><x-icon name="user"/> Pasien: {{ $session->patient?->name ?? '-' }}</strong>
    <span class="mono">({{ $session->patient?->code ?? '-' }})</span>
    &nbsp;·&nbsp; Perangkat: <span class="mono">{{ $session->device?->device_uid ?? '-' }}</span>
    &nbsp;·&nbsp; Sesi mulai: {{ $session->started_at?->locale('id')->translatedFormat('d M Y H:i:s') ?? '-' }}
</div>

{{-- Keterangan 4 rentang warna BPM (sama di semua role) --}}
@include('partials.bpm-legend')

@if($recap->isEmpty())
    <x-empty-state title="Belum ada data pengukuran"
        message="Rekap per menit akan muncul setelah perangkat mengirim data pada sesi ini. Tidak ada data simulasi yang ditampilkan."
        icon="activity"/>
@else
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr><th>No</th><th>Waktu</th><th>Panjang Menit</th><th>Jarak Antar Detak</th><th>BPM</th></tr>
            </thead>
            <tbody>
            @foreach($recap as $i => $r)
                @php
                    // Menit TERAKHIR pada sesi aktif = menit yang sedang berjalan
                    // (datanya masih bertambah) — diberi badge supaya terlihat
                    // mana angka yang masih hidup/berubah tiap 5 detik.
                    $sedangBerjalan = $isActive && $loop->last;
                @endphp
                <tr {{ $sedangBerjalan ? 'style="background:#f0f9ff;"' : '' }}>
                    <td class="small">{{ $i + 1 }}</td>
                    <td class="mono small">
                        {{ $r['waktu'] }}
                        @if($sedangBerjalan)
                            <span class="recap-status recap-status-live" style="margin-left:6px;"><x-icon name="activity"/> berjalan</span>
                        @endif
                    </td>
                    {{-- Panjang satu menit dalam milidetik — bahan pertama rumus medis BPM. --}}
                    <td class="mono small">60000 ms</td>
                    {{-- Median interval R-R menit itu (jarak antar detak) — bahan kedua. --}}
                    <td class="mono small">{{ ($r['rr_ms'] ?? null) !== null ? number_format($r['rr_ms'], 0, ',', '.').' ms' : '-' }}</td>
                    {{-- BPM = 60000 ÷ jarak antar detak. "-" berarti data menit itu tidak --}}
                    {{-- cukup yakin untuk dihitung; alasannya ditulis kecil di bawahnya. --}}
                    @php
                        // Warna angka BPM mengikuti 4 kategori medis (satu definisi
                        // dengan grafik realtime & Excel) — App\Support\BpmKategori.
                        $bpmKat = ($r['bpm'] ?? null) !== null && (int) $r['bpm'] > 0
                            ? \App\Support\BpmKategori::of((int) $r['bpm'])
                            : null;
                    @endphp
                    <td>
                        <strong @if($bpmKat) style="color:{{ $bpmKat['color'] }};" @endif>{{ ($r['bpm'] ?? null) !== null ? $r['bpm'] : '-' }}</strong>
                        @if($bpmKat)
                            <div class="small" style="color:{{ $bpmKat['color'] }};font-weight:600;">{{ $bpmKat['short'] }}</div>
                        @endif
                        @if($r['gagal'] ?? null)
                            <div class="small" style="color:#8a94a6;">{{ $r['gagal'] }}</div>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="method-note">
        @if($totalMenit > $recap->count())
            Menampilkan {{ $isActive ? '15 menit terakhir' : '15 menit pertama' }} dari total {{ $totalMenit }} menit data pada sesi ini.
        @else
            Total {{ $totalMenit }} menit data pada sesi ini.
        @endif
        Hitungan memakai rumus medis detak jantung: BPM = 60000 ms ÷ jarak antar detak (median interval R-R dari menit itu).
        Untuk sesi yang masih berjalan, tabel ini menyegarkan diri setiap 5 detik sehingga hitungannya ikut berjalan
        sesuai grafik di monitor.
        Tanda "-" berarti data menit itu tidak cukup yakin untuk dihitung (alasannya tertulis di bawahnya) — biasanya
        kontak elektroda kurang baik atau banyak gerakan pada menit tersebut; menit tetap direkap supaya bisa dibandingkan
        dengan menit lain, tetapi tidak menampilkan angka keliru.
    </div>
@endif
