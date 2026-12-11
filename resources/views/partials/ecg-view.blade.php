@php
    $device = $session->device;
    $hideMetaCards = $hideMetaCards ?? true;
    $hideNote = $hideNote ?? false;
    // Sinkron status perangkat dengan Manajemen Perangkat (admin).
    // Dua kondisi BEDA yang dulu tercampur jadi satu pesan:
    //   $adminDisabled  → admin mematikan perangkat (Manajemen Perangkat)
    //                     → polling berhenti total, pesan "dinonaktifkan".
    //   $deviceOffline  → perangkat terdaftar tetapi sedang tidak mengirim
    //                     data (ESP32 mati/koneksi putus)
    //                     → pesan "tidak terhubung", polling tetap jalan
    //                     supaya begitu perangkat menyala grafik lanjut sendiri.
    $hasDevice = (bool) $device;
    $adminDisabled = $hasDevice && ! (bool) $device->is_registered;
    $hbTimeout = (int) config('healthekg.device.heartbeat_timeout', 300);
    $deviceOffline = $hasDevice && ! $adminDisabled
        && (! $device->last_message_at || abs($device->last_message_at->diffInSeconds(now())) > $hbTimeout);
    $deviceActive = ($deviceActive ?? true) && $hasDevice && ! $adminDisabled;
    $deviceState = ! $hasDevice ? 'none' : ($adminDisabled ? 'nonaktif' : ($deviceOffline ? 'offline' : 'aktif'));
@endphp
<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title"><x-icon name="activity"/> Grafik EKG — Sesi {{ $session->session_code }}</h2>
            <p class="card-sub">
                Sinyal EKG real-time dari perangkat (via MQTT/WSS).
                BPM langsung dari ESP32 (sama dengan OLED).
            </p>
        </div>
        @if($canEnd ?? false)
            <form method="POST" action="{{ $endUrl }}" data-confirm="Akhir sesi pemeriksaan ini? Tindakan akan dicatat pada audit log.">
                @csrf
                <button type="submit" class="btn btn-danger btn-sm"><x-icon name="stop"/> Akhiri Sesi</button>
            </form>
        @endif
    </div>
 
    @if(!$deviceActive)
        <div class="alert alert-danger" style="margin:12px 0;display:flex;align-items:flex-start;gap:8px">
            <span style="font-size:1.1rem">&#9888;</span>
            <div>
                <strong>@if($adminDisabled)Perangkat dinonaktifkan oleh Admin@else Perangkat tidak terhubung ke sesi ini @endif.</strong>
                @if($adminDisabled)
                Grafik realtime dihentikan di sisi Pasien, Dokter, dan Admin sampai perangkat
                diaktifkan kembali di menu <strong>Manajemen Perangkat</strong>.
                @else
                Data realtime tidak dapat ditampilkan karena sesi tidak memiliki perangkat terkait.
                @endif
                Sampel yang sudah tersimpan tetap tampil sebagai rekaman.
            </div>
        </div>
    @endif
 
    <div class="ecg-meta">
        <div class="meta-item">
            <div class="meta-label">Pasien</div>
            <div class="meta-value">{{ $session->patient?->name }} ({{ $session->patient?->code }})</div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Session ID</div>
            <div class="meta-value mono small">{{ $session->session_code }}</div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Device ID</div>
            <div class="meta-value mono">{{ $device?->device_uid ?? '-' }}</div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Waktu Mulai</div>
            <div class="meta-value">{{ $session->started_at?->locale('id')->translatedFormat('d M Y H:i:s') ?? '-' }}</div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Detak Jantung (BPM)</div>
            <div class="meta-value" style="font-size: 1.8rem; font-weight: bold; color: #8A94A6;">
                <span id="ecgBpm">—</span>
            </div>
            {{-- Chip kategori BPM: warna mengikuti rentang (4 kategori medis),
                 diisi ulang oleh JS tiap kali angka BPM diperbarui. --}}
            <div id="ecgBpmKategori"
                 style="margin-top:2px;font-size:.78rem;font-weight:700;padding:.15rem .6rem;border-radius:999px;background:#EEF2F7;color:#8A94A6;display:inline-block;">
                Menunggu data…
            </div>
        </div>
        @if(!$hideMetaCards)
        <div class="meta-item">
            <div class="meta-label">Sampling Rate</div>
            <div class="meta-value">{{ $session->sampling_rate ? $session->sampling_rate.' Hz' : '250 Hz' }}</div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Sampel Diterima</div>
            <div class="meta-value" id="ecgSampleCount">{{ number_format($session->sample_count, 0, ',', '.') }}</div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Paket Diterima</div>
            <div class="meta-value" id="ecgPacketCount">{{ number_format($session->packet_count, 0, ',', '.') }}</div>
        </div>
        <div class="meta-item">
            <div class="meta-label">Paket Terakhir</div>
            <div class="meta-value" id="ecgLastPacket">{{ $session->packet_count > 0 ? '#'.($device?->last_packet_number ?? '-') : '-' }}</div>
        </div>
        @endif
        <div class="meta-item">
            <div class="meta-label">Status Transmisi</div>
            <div class="meta-value">
                <span class="live-dot" id="ecgLiveDot"></span>
                <span id="ecgStatus">Memuat…</span>
            </div>
        </div>
    </div>
 
    {{-- Keterangan 4 rentang warna BPM (sama di semua role) --}}
    @include('partials.bpm-legend')
 
    <div class="chart-box tall" style="height: 450px; min-height: 450px; background: #000;">
        <canvas id="ecgChart" style="display:block; width:100% !important; height:100% !important;"></canvas>
    </div>
 
    @if(!$hideNote)
    <div class="method-note">
        <strong>Keterangan:</strong> grafik bergerak real-time mengikuti data ESP32.
        Saat koneksi terputus atau elektroda belum terpasang, grafik menjadi garis datar.
        BPM dihitung di ESP32 dengan algoritma R-peak detection (sesuai proposal poin 5.b.4).
    </div>
    @endif
</div>
 
@once
    @push('scripts')
    <script>
        (function () {
            const initial = @json($initialSamples);
            const deviceCode = '{{ $device?->device_uid ?? "" }}';
            const hasInitial = initial.length > 0;
            const deviceActive = {{ $deviceActive ? 'true' : 'false' }};
            // 'aktif' | 'offline' (terdaftar, sedang tidak kirim data) | 'nonaktif' (admin) | 'none'
            const deviceState = '{{ $deviceState }}';
            const MSG_NONAKTIF = 'Perangkat dinonaktifkan oleh Admin';
            const MSG_OFFLINE = 'Perangkat tidak terhubung';
 
            // === KONVERSI ADC → mV (permintaan dokter: amplitudo milivolt) ===
            // Firmware mengirim nilai mentah ADC 10-bit (0–1023) dengan garis
            // tengah ±512. FIX: yang membaca A0 adalah ARDUINO UNO (referensi
            // ADC 5 V), bukan ADC ESP32 3,3 V → 1 unit = 5000/1023/G mV.
            // G = penguatan total Olimex SHIELD-EKG-EMG — WAJIB dicek ulang
            // di skematik/manual Olimex (angka 205 belum terverifikasi).
            // CATATAN: ini KONVERSI TAMPILAN saja — data mentah di database
            // tidak berubah. Kalibrasi ulang dengan alat lab? Ganti HANYA
            // angka di bawah ini (modul AD8232 penguatan 100× → tulis 100).
            const HEKG_ADC_VREF_MV = 5000;   // Arduino Uno, AREF default = 5 V
            const HEKG_GAIN = {{ (float) config('healthekg.ecg_gain', 205) }}; // config/healthekg.php → HEALTHEKG_ECG_GAIN
            const HEKG_MV_PER_UNIT = HEKG_ADC_VREF_MV / 1023 / HEKG_GAIN;
            // CATATAN: saringan monitoring di bawah SUDAH membuang garis dasar
            // (garis tengah 512), jadi hasil saringan cukup dikalikan faktor
            // mV per unit — tidak perlu mengurangi 512 sekali lagi.
 
            // === SARINGAN SINYAL MODE MONITORING (hanya untuk TAMPILAN) ===
            // Alat EKG rumah sakit menampilkan sinyal lewat saringan 0,5–40 Hz
            // + peredam dengung listrik 50 Hz (PLN). Kita tiru tiga tingkat:
            //   1) biquad "notch" 50 Hz → meredam dengung PLN tajam di 50 Hz
            //      pada pace berapa pun (jendela rata-rata butuh bulat pas,
            //      biquad tidak — makanya dipilih biquad);
            //   2) rata-rata bergeser 0,4 dtk → membuang garis dasar yang
            //      merayap (napas/gerak pasien), garis 0 mV tetap stabil;
            //   3) low-pass Butterworth orde-2 40 Hz → buang derau frekuensi tinggi
            //      tanpa menumpulkan QRS (energi QRS sebagian besar < 40 Hz).
            // Koefisien dihitung dari sampling_rate LABEL perangkat (firmware
            // tahu sendiri jadwal sampling-nya) — BUKAN dari jitter kecepatan
            // kiriman, supaya nok 50 Hz tidak melenceng saat WiFi bulat-bulet.
            // PENTING: penyaringan hanya di layar — data mentah di database
            // tidak pernah diubah.
            const HEKG_FILTER = (function () {
                let stepMs = 4;                // ms per sampel (awal: label 250 Hz)
                let q2 = [];                   // buffer tingkat 2
                let j2 = 0;                    // jumlah berjalan (hemat CPU)
                let n2 = 100;                  // ukuran jendela @ 250 Hz
                // koefisien low-pass 40 Hz (RBJ, Q = 0,707) — tingkat 3
                let l0 = 1, l1 = 0, l2 = 0, m1 = 0, m2 = 0;
                let lx1 = 0, lx2 = 0, ly1 = 0, ly2 = 0;
                let lpSiap = false;
                // koefisien biquad notch (rumus standar RBJ, Q=6 → lebar ±8 Hz)
                let c0 = 1, c1 = 0, c2 = 0, d1 = 0, d2 = 0;
                let x1 = 0, x2 = 0, y1 = 0, y2 = 0; // riwayat sinyal tingkat 1
                function ukuran() {
                    n2 = Math.max(8, Math.round(400 / stepMs)); // 0,4 dtk → rayap
                    const fs = 1000 / stepMs;
                    const wl = 2 * Math.PI * Math.min(40, fs * 0.45) / fs;
                    const cl = Math.cos(wl), al = Math.sin(wl) / (2 * 0.7071);
                    const nl = 1 + al;
                    l0 = (1 - cl) / 2 / nl; l1 = (1 - cl) / nl; l2 = l0;
                    m1 = -2 * cl / nl; m2 = (1 - al) / nl;
                    const w0 = 2 * Math.PI * 50 / fs;
                    const cosw = Math.cos(w0);
                    const alpha = Math.sin(w0) / 12; // Q = 6
                    const norm = 1 + alpha;
                    c0 = 1 / norm;
                    c1 = -2 * cosw / norm;
                    c2 = c0;
                    d1 = c1;
                    d2 = (1 - alpha) / norm;
                }
                ukuran();
                function push(x) {
                    const xn = Number(x);
                    if (!Number.isFinite(xn)) return 0; // nilai rusak → di garis nol
                    // tingkat 1: peredam dengung 50 Hz (biquad)
                    const r1 = c0 * xn + c1 * x1 + c2 * x2 - d1 * y1 - d2 * y2;
                    x2 = x1; x1 = xn; y2 = y1; y1 = r1;
                    // tingkat 2: garis dasar dibuang, gelombangnya tetap
                    q2.push(r1); j2 += r1;
                    while (q2.length > n2) j2 -= q2.shift();
                    const hp = r1 - j2 / q2.length;
                    // tingkat 3: low-pass 40 Hz (state diisi nilai awal → tanpa lonjakan)
                    if (!lpSiap) { lx1 = lx2 = ly1 = ly2 = hp; lpSiap = true; }
                    const lp = l0 * hp + l1 * lx1 + l2 * lx2 - m1 * ly1 - m2 * ly2;
                    lx2 = lx1; lx1 = hp; ly2 = ly1; ly1 = lp;
                    return lp;
                }
                function reset() {
                    q2 = []; j2 = 0; lpSiap = false;
                    x1 = 0; x2 = 0; y1 = 0; y2 = 0;
                }
                function setStep(ms) {
                    stepMs = Math.min(40, Math.max(1, ms));
                    ukuran(); // jendela & koefisien ikut pace terbaru
                }
                return { push: push, reset: reset, setStep: setStep };
            })();
 
            // === JAM SAMPEL + JITTER BUFFER (FIX v2) ===
            // Setiap sampel diberi waktu tepat 1000/sampling_rate ms (4 ms
            // @250 Hz), dilanjutkan dari sampel sebelumnya. Sampel TIDAK
            // langsung digambar: masuk antrean lalu "diputar" dengan tunda
            // HEKG_DELAY_MS, sehingga paket yang datang berdempetan/terlambat
            // (jitter jaringan ±200–300 ms) tetap tergambar mulus dan kertas
            // bergulir rata — tidak ada lagi potongan datar 0 mV palsu.
            // Bila jam melenceng > 2 dtk dari jam dinding (perangkat sempat
            // putus), jam di-reset dan disisipkan celah (null).
            const HEKG_DELAY_MS = 700;
            const HEKG_WINDOW_MS = 6000;  // lebar kertas: 6 detik
            const antrean = [];           // sampel {x, y} menunggu giliran digambar
            const HEKG_JADWAL = (function () {
                const MAX_DRIFT_MS = 2000;
                let berikut = 0;
                let putus = false;
                function mulai(jumlah, stepMs) {
                    const anchor = Date.now() - (jumlah - 1) * stepMs;
                    let start;
                    if (berikut > 0 && Math.abs(berikut - anchor) <= MAX_DRIFT_MS) {
                        start = berikut;
                        if (putus) sisipkanCelah(start - stepMs / 2);
                    } else {
                        if (berikut > 0) sisipkanCelah(Math.max(berikut, anchor - stepMs));
                        start = Math.max(anchor, berikut + stepMs);
                    }
                    putus = false;
                    berikut = start + jumlah * stepMs;
                    return start;
                }
                return {
                    mulai: mulai,
                    tandaiPutus: function () { putus = true; },
                    majukan: function (x) { if (x > berikut) berikut = x; },
                };
            })();
 
            // Celah pada garis: Chart.js memutus garis di titik y=null
            // (spanGaps:false) — data hilang/lead-off tidak disambung garis.
            function sisipkanCelah(x) {
                const ds = chart && chart.data ? chart.data.datasets[0] : null;
                const last = antrean.length ? antrean[antrean.length - 1]
                    : (ds && ds.data.length ? ds.data[ds.data.length - 1] : null);
                if (last && last.y === null) return;
                antrean.push({ x: x, y: null });
                HEKG_FILTER.reset();
            }
 
            const chartBox = document.querySelector('.chart-box');
            const chart = HEKG.initEcgChart('ecgChart', initial);
 
            // Riwayat awal dari database masih unit ADC → dilewati saringan yang
            // SAMA dengan data live lalu dikonversi ke mV, supaya saat data live
            // menyambung bentuk & baseline-nya nyambung mulus.
            if (hasInitial && chart && chart.data && chart.data.datasets[0]) {
                const dsAwal = chart.data.datasets[0];
                for (let i = 0; i < dsAwal.data.length; i++) {
                    const v = Number(dsAwal.data[i].y);
                    if (!Number.isFinite(v) || v <= 0) { // 0 = lead-off → celah, bukan -8 mV
                        dsAwal.data[i].y = null;
                        HEKG_FILTER.reset();
                        continue;
                    }
                    dsAwal.data[i].y = HEKG_FILTER.push(v) * HEKG_MV_PER_UNIT;
                }
            }
 
            // SINKRON GARIS WAKTU RIWAYAT DENGAN ALIRAN REALTIME.
            // Sampel awal dari database bisa mengandung celah menit (perangkat
            // sempat mati). Tanpa ini, sumbu waktu meregang sampai menit,
            // kertas EKG meluap dan kalibrasi kotak hancur. Solusinya sama
            // dengan cara paket live diberi stempel waktu: jendela terakhir
            // (±6 detik pada 250 Hz) diakhiri SAAT INI sehingga riwayat dan
            // data live menyambung mulus di satu kertas yang sama.
            (function () {
                if (!hasInitial) return;
                const ds = chart.data && chart.data.datasets ? chart.data.datasets[0] : null;
                if (!ds || !ds.data.length) return;
                const stepMs = 1000 / 250; // 250 Hz — sama dengan mesin flatline
                const nowMs = Date.now();
                const n = ds.data.length;
                for (let i = 0; i < n; i++) {
                    ds.data[i].x = nowMs - ((n - i) * stepMs);
                }
                HEKG_JADWAL.majukan(nowMs);
            })();
 
            // Override chart config
            if (chart.options) {
                chart.options.maintainAspectRatio = false;
                chart.options.responsive = true;
                chart.options.animation = false;
 
                // Y-axis: skala STABIL gaya alat EKG — rentang dihitung dari data
                // lalu dibekukan oleh segarkanSkalaY() (lihat bawah) supaya tidak
                // melompat tiap frame, sehingga dokter bisa membandingkan tinggi
                // gelombang antar detak & mengukur interval dengan tenang.
                // Grid bawaan dimatikan; digantikan kertas EKG dari plugin.
                if (chart.options.scales && chart.options.scales.y) {
                    chart.options.scales.y.beginAtZero = false;
                    delete chart.options.scales.y.min;
                    delete chart.options.scales.y.max;
                    chart.options.scales.y.title = {
                        display: true,
                        text: 'Amplitudo (mV)',
                        color: '#4aa96c'
                    };
                    chart.options.scales.y.ticks = {
                        color: '#4aa96c',
                        font: { size: 10 },
                        // Label menempel pada garis kotak BESAR kertas EKG (mV)
                        callback: function (v) {
                            const angka = Math.abs(v) >= 1
                                ? Math.round(v * 10) / 10
                                : Math.round(v * 100) / 100;
                            return String(angka);
                        }
                    };
                    chart.options.scales.y.grid = { color: 'transparent' };
                    chart.options.scales.y.border = { color: 'rgba(120,220,160,0.35)' };
                    // Tick Y diletakkan tepat di garis tebal kertas EKG agar
                    // angka amplitudo sejajar dengan kotak yang dihitung dokter.
                    chart.options.scales.y.afterBuildTicks = function (scale) {
                        const st = chart.HEKG_yMajor;
                        if (!st || st <= 0) return;
                        const ticks = [];
                        const mulai = Math.ceil(scale.min / st) * st;
                        for (let v = mulai; v <= scale.max + st * 1e-6; v += st) {
                            ticks.push({ value: v });
                        }
                        if (ticks.length >= 2) scale.ticks = ticks;
                    };
                }
 
                // X-axis: format HH:MM:SS
                if (chart.options.scales && chart.options.scales.x) {
                    chart.options.scales.x.ticks = {
                        color: '#28a745',
                        maxRotation: 0,
                        autoSkip: true,
                        maxTicksLimit: 6,
                        callback: function(value) {
                            if (typeof value === 'number' && value > 1000000000) {
                                const date = new Date(value);
                                return date.toLocaleTimeString('id-ID', {
                                    hour: '2-digit',
                                    minute: '2-digit',
                                    second: '2-digit',
                                    hour12: false
                                });
                            }
                            return value;
                        }
                    };
                    chart.options.scales.x.grid = { color: 'transparent' };
                    chart.options.scales.x.border = { color: 'rgba(120,220,160,0.35)' };
                }
 
                // Dataset style: garis TAJAM hijau monitor. Tension 0 = garis
                // lurus antar sampel — bentuk gelombang P-Q-R-S-T kelihatan
                // persis seperti keluaran alat EKG asli (dulu 0.25 membuat
                // spike R membulat jadi gundukan sehingga sulit diukur dokter).
                if (chart.data.datasets && chart.data.datasets[0]) {
                    chart.data.datasets[0].borderColor = '#00ff7f';
                    chart.data.datasets[0].borderWidth = 1.6;
                    chart.data.datasets[0].pointRadius = 0;
                    chart.data.datasets[0].tension = 0;
                    chart.data.datasets[0].fill = false;
                }
 
                // === KERTAS EKG TERKALIBRASI (permintaan dokter poliklinik) ===
                // Grid digambar manual supaya geometrinya presisi seperti kertas
                // EKG klinis: kotak kecil 0,04 s (40 ms) & kotak besar 0,2 s
                // (200 ms) pada sumbu waktu = setara kertas 25 mm/s; sumbu
                // amplitudo dibagi 5 kotak kecil per kotak besar. Plugin
                // terdaftar global tetapi HANYA menggambar untuk canvas
                // #ecgChart — grafik lain di dashboard tidak terpengaruh.
                function gambarGarisWaktu(ctx, xs, area, stepMs, warna) {
                    const tMulai = Math.ceil(xs.min / stepMs) * stepMs;
                    ctx.beginPath();
                    for (let t = tMulai; t <= xs.max; t += stepMs) {
                        const px = Math.round(xs.getPixelForValue(t)) + 0.5;
                        if (px < area.left || px > area.right) continue;
                        ctx.moveTo(px, area.top);
                        ctx.lineTo(px, area.bottom);
                    }
                    ctx.strokeStyle = warna;
                    ctx.lineWidth = 1;
                    ctx.stroke();
                }
                function gambarGarisNilai(ctx, ys, area, step, warna) {
                    const vMulai = Math.ceil(ys.min / step) * step;
                    ctx.beginPath();
                    for (let v = vMulai; v <= ys.max; v += step) {
                        const py = Math.round(ys.getPixelForValue(v)) + 0.5;
                        if (py < area.top || py > area.bottom) continue;
                        ctx.moveTo(area.left, py);
                        ctx.lineTo(area.right, py);
                    }
                    ctx.strokeStyle = warna;
                    ctx.lineWidth = 1;
                    ctx.stroke();
                }
                const kertasEkgPlugin = {
                    id: 'kertasEkg',
                    beforeDatasetsDraw: function (c) {
                        if (c.canvas.id !== 'ecgChart') return; // hanya grafik EKG realtime
                        if (!c.chartArea || !c.scales || !c.scales.x || !c.scales.y) return;
                        const ctx = c.ctx, area = c.chartArea;
                        const spanMs = c.scales.x.max - c.scales.x.min;
                        if (spanMs > 60000) return;          // jendela menyimpang jauh → jangan banjiri kanvas
                        ctx.save();
                        ctx.beginPath();
                        ctx.rect(area.left, area.top, area.right - area.left, area.bottom - area.top);
                        ctx.clip();
                        // sumbu waktu: kotak kecil 40 ms, kotak besar 200 ms
                        if (spanMs <= 15000) {
                            gambarGarisWaktu(ctx, c.scales.x, area, 40, 'rgba(255,80,90,0.10)');
                        }
                        gambarGarisWaktu(ctx, c.scales.x, area, 200, 'rgba(255,80,90,0.26)');
                        // sumbu amplitudo: 1 kotak besar = 5 kotak kecil
                        const besar = c.HEKG_yMajor || ((c.scales.y.max - c.scales.y.min) / 8);
                        gambarGarisNilai(ctx, c.scales.y, area, besar / 5, 'rgba(255,80,90,0.10)');
                        gambarGarisNilai(ctx, c.scales.y, area, besar, 'rgba(255,80,90,0.26)');
 
                        // SKALA KALIBRASI 1 mV ala alat EKG asli — penggaris
                        // vertikal setinggi PASTI 1 mV (10 kotak kecil) di tepi
                        // kiri atas, jadi dokter langsung bisa mengukur amplitudo.
                        const tinggiPx1Mv = Math.abs(
                            c.scales.y.getPixelForValue(0) - c.scales.y.getPixelForValue(1)
                        );
                        if (tinggiPx1Mv >= 40 && tinggiPx1Mv <= area.bottom - area.top) {
                            const pAtas = c.scales.y.getPixelForValue(c.scales.y.max - 0.15);
                            const pBawah = pAtas + tinggiPx1Mv;
                            if (pBawah <= area.bottom - 6) {
                                const xk = area.left + 16;
                                ctx.strokeStyle = 'rgba(0,255,127,0.85)';
                                ctx.fillStyle = 'rgba(0,255,127,0.85)';
                                ctx.lineWidth = 1.2;
                                ctx.beginPath();
                                ctx.moveTo(xk, pAtas); ctx.lineTo(xk, pBawah);
                                ctx.moveTo(xk - 5, pAtas); ctx.lineTo(xk + 5, pAtas);
                                ctx.moveTo(xk - 5, pBawah); ctx.lineTo(xk + 5, pBawah);
                                ctx.stroke();
                                ctx.font = '10px sans-serif';
                                ctx.textAlign = 'left';
                                ctx.textBaseline = 'middle';
                                ctx.fillText('1 mV', xk + 8, (pAtas + pBawah) / 2);
                            }
                        }
                        ctx.restore();
                    }
                };
                if (window.Chart && !window.Chart.HEKG_kertasPasang) {
                    window.Chart.register(kertasEkgPlugin);
                    window.Chart.HEKG_kertasPasang = true;
                }
 
                // Tooltip: amplitudo dalam milivolt (hasil konversi ADC)
                chart.options.plugins.tooltip = {
                    callbacks: {
                        title: function (items) {
                            if (!items.length) return '';
                            return new Date(items[0].parsed.x).toLocaleTimeString('id-ID', { hour12: false });
                        },
                        label: function (item) {
                            return 'Amplitudo: ' + (Math.round(item.parsed.y * 1000) / 1000) + ' mV';
                        }
                    }
                };
 
                chart.update('none');
            }
 
            const statusEl = document.getElementById('ecgStatus');
            const dotEl = document.getElementById('ecgLiveDot');
            const sampleEl = document.getElementById('ecgSampleCount');
            const packetEl = document.getElementById('ecgPacketCount');
            const lastPacketEl = document.getElementById('ecgLastPacket');
            const bpmEl = document.getElementById('ecgBpm');
            const bpmKatEl = document.getElementById('ecgBpmKategori');
 
            // Warna angka BPM + chip kategori mengikuti 4 rentang medis
            // (HEKG.bpmKategori — definisi sama dengan App\Support\BpmKategori
            // di server, jadi warna di layar = warna di rekap = warna di Excel).
            function terapkanWarnaBpm(bpm) {
                const k = (window.HEKG && HEKG.bpmKategori) ? HEKG.bpmKategori(bpm) : null;
                if (!k) return;
                if (bpmEl) {
                    bpmEl.textContent = bpm > 0 ? bpm + ' BPM' : '-- BPM';
                    bpmEl.style.color = k.color;
                }
                if (bpmKatEl) {
                    bpmKatEl.textContent = k.label;
                    bpmKatEl.style.color = k.color;
                    bpmKatEl.style.background = k.bg;
                }
            }
 
            // Data berhenti / perangkat nonaktif: BPM dibuat abu-abu (bukan merah)
            // supaya tidak disalahartikan sebagai kondisi jantung.
            function setBpmBerhenti() {
                if (bpmEl) { bpmEl.textContent = '-- BPM'; bpmEl.style.color = '#8A94A6'; }
                if (bpmKatEl) {
                    bpmKatEl.textContent = 'Data berhenti';
                    bpmKatEl.style.color = '#8A94A6';
                    bpmKatEl.style.background = '#EEF2F7';
                }
            }
 
            const MAX_POINTS = 1500; // Jendela 6 detik pada 250 Hz (seperti layar monitor pasien)
            let lastPacketId = null;
            let lastSeq = 0;        // seq paket terakhir yang sudah digambar (ring buffer server)
            let totalSamples = 0;
            let totalPackets = 0;
            let revealed = hasInitial;
            let busy = false;
            let stopped = !deviceActive; // true bila perangkat sudah dinonaktifkan admin → polling tak pernah jalan
            // Waktu (epoch ms) terakhir data segar masuk ke grafik.
            // Dipakai mesin flatline di bawah untuk mendeteksi "perangkat
            // tidak terhubung" (sudah lama tidak ada paket baru).
            let lastDataAt = hasInitial ? Date.now() : 0;
 
            function setStatus(text, online) {
                if (statusEl) statusEl.textContent = text;
                if (dotEl) {
                    dotEl.classList.remove('paused', 'offline');
                    if (!online) dotEl.classList.add('offline');
                }
            }
 
            // === SKALA Y TETAP GAYA ALAT EKG ASLI ===
            // Mesin EKG punya "gain" TETAP: kertasnya TIDAK mengembang-mengecil
            // mengikuti sinyal. Jendela dikunci 10 kotak besar = 5 mV (dari
            // -2 s/d +3 mV, 0,5 mV per kotak besar), garis 0 mV selalu pas di
            // garis kotak. Sinyal yang melebihi jendela terpotong di tepi —
            // persis perilaku alat rumah sakit — sehingga tinggi gelombang
            // antar detak selalu bisa dibandingkan dan hitungan kotak dokter
            // tidak berubah-ubah.
            // === SKALA Y OTOMATIS, TETAP STABIL (FIX v2) ===
            // Dulu dikunci −2…+3 mV sehingga R-peak terpotong. Sekarang rentang
            // mengikuti persentil 0,5–99,5 % sinyal 6 detik terakhir, dibulatkan
            // ke kelipatan kotak besar (0,5/1/2/5/10 mV). Melebar SEKETIKA bila
            // sinyal membesar, menyempit hanya bila 5 detik berturut-turut jauh
            // lebih kecil — kertas tidak "bernapas" tiap frame.
            const HEKG_SKALA = { min: -2, max: 3, step: 0.5, kecil: 0, terakhir: 0 };
            function segarkanSkalaY() {
                if (!chart || !chart.options || !chart.options.scales || !chart.options.scales.y) return;
                const cur = HEKG_SKALA;
                const nowMs = Date.now();
                if (nowMs - cur.terakhir >= 1000) {
                    cur.terakhir = nowMs;
                    const ds = chart.data.datasets[0];
                    const batas = nowMs - HEKG_DELAY_MS - HEKG_WINDOW_MS;
                    const ys = [];
                    for (const p of ds.data) if (p.y !== null && p.x >= batas) ys.push(p.y);
                    if (ys.length >= 50) {
                        ys.sort((a, b) => a - b);
                        const lo = Math.min(ys[Math.floor(ys.length * 0.005)], -0.5);
                        const hi = Math.max(ys[Math.ceil(ys.length * 0.995) - 1], 0.5);
                        const step = [0.5, 1, 2, 5, 10, 20].find((st) => (hi - lo) / st <= 10) || 20;
                        const min = Math.floor(lo / step) * step;
                        const max = Math.ceil(hi / step) * step;
                        const melebar = min < cur.min || max > cur.max;
                        const menyempit = (max - min) < 0.6 * (cur.max - cur.min);
                        let baruMin = null, baruMax = null;
                        if (melebar) {
                            baruMin = Math.min(cur.min, min); baruMax = Math.max(cur.max, max);
                            cur.kecil = 0;
                        } else if (menyempit) {
                            if (++cur.kecil >= 5) { baruMin = min; baruMax = max; cur.kecil = 0; }
                        } else {
                            cur.kecil = 0;
                        }
                        if (baruMin !== null) {
                            cur.step = [0.5, 1, 2, 5, 10, 20].find((st) => (baruMax - baruMin) / st <= 10) || 20;
                            cur.min = Math.floor(baruMin / cur.step) * cur.step;
                            cur.max = Math.ceil(baruMax / cur.step) * cur.step;
                        }
                    }
                }
                chart.options.scales.y.min = cur.min;
                chart.options.scales.y.max = cur.max;
                chart.HEKG_yMajor = cur.step;
            }
 
            // Buang titik yang sudah keluar dari jendela kertas.
            function trimChart() {
                if (!chart || !chart.data || !chart.data.datasets || !chart.data.datasets[0]) return;
                const ds = chart.data.datasets[0];
                const batas = Date.now() - HEKG_DELAY_MS - HEKG_WINDOW_MS - 1000;
                let buang = 0;
                while (buang < ds.data.length && ds.data[buang].x < batas) buang++;
                if (buang) ds.data.splice(0, buang);
                while (ds.data.length > MAX_POINTS * 2) ds.data.shift(); // pengaman
                segarkanSkalaY();
            }
            trimChart();
            chart.update('none');
 
            // === PEMUTAR KERTAS (25 fps) ===
            // Memindahkan sampel dari antrean ke grafik sesuai jam putar
            // (sekarang − HEKG_DELAY_MS) dan menggeser sumbu-X dengan rata.
            // FLATLINE: bila > 1,5 dtk tanpa paket segar (perangkat terdaftar
            // tapi tidak mengirim), kertas tetap berjalan dengan garis datar
            // 0 mV — sekarang terpisah celah dari sinyal asli, dan tidak pernah
            // muncul hanya karena paket sedikit terlambat.
            function putarKertas() {
                if (stopped || !chart || !chart.data || !chart.data.datasets[0]) return;
                const ds = chart.data.datasets[0];
                const tPutar = Date.now() - HEKG_DELAY_MS;
 
                while (antrean.length && antrean[0].x <= tPutar) ds.data.push(antrean.shift());
 
                if (!antrean.length && lastDataAt && Date.now() - lastDataAt > 1500) {
                    const last = ds.data.length ? ds.data[ds.data.length - 1] : null;
                    let x = last ? last.x + 4 : tPutar - 100;
                    if (last && last.y !== null && last.y !== 0) {
                        ds.data.push({ x: x, y: null });
                        x += 4;
                    }
                    for (; x <= tPutar; x += 4) ds.data.push({ x: x, y: 0 });
                    HEKG_JADWAL.majukan(x);
                    HEKG_FILTER.reset();
                }
 
                if (chart.options && chart.options.scales && chart.options.scales.x) {
                    chart.options.scales.x.min = tPutar - HEKG_WINDOW_MS;
                    chart.options.scales.x.max = tPutar;
                }
                trimChart();
                chart.update('none');
            }
            if (deviceActive && deviceCode) {
                setInterval(putarKertas, 40);
            }
 
            if (!deviceActive) {
                setStatus(deviceState === 'nonaktif' ? MSG_NONAKTIF : MSG_OFFLINE, false);
            } else if (deviceState === 'offline') {
                // Perangkat terdaftar tapi belum mengirim data → bukan ulah admin.
                setStatus(MSG_OFFLINE, false);
            } else if (!hasInitial) {
                setStatus('Menunggu data perangkat…', false);
            }
 
            // Matikan polling realtime secara permanen — HANYA saat payload
            // memberi tahu device_active=false dengan device_state='nonaktif'
            // (admin benar-benar mematikan perangkat). Perangkat yang sekadar
            // mati/offline tetap dipolling agar grafik lanjut sendiri saat
            // perangkat menyala kembali.
            function stopRealtimePolling(message) {
                if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
                stopped = true;
                setBpmBerhenti();
                setStatus(message || MSG_OFFLINE, false);
            }
 
            async function pollRealtimeEcg() {
                if (!deviceCode || busy || stopped) return;
                busy = true;
                try {
                    const res = await fetch('/api/v1/ekg/latest?device_code=' + encodeURIComponent(deviceCode)
                        + '&after_seq=' + lastSeq, {
                        cache: 'no-store'
                    });
                    const data = await res.json();
 
                    // Sinkron Manajemen Perangkat (admin): polling berhenti total
                    // HANYA bila perangkat memang dinonaktifkan admin. Selain itu
                    // (perangkat sekadar tidak mengirim data) polling lanjut dan
                    // statusnya "Perangkat tidak terhubung".
                    if (data.device_active === false) {
                        stopRealtimePolling(data.device_state === 'nonaktif' ? MSG_NONAKTIF : MSG_OFFLINE);
                        return;
                    }
 
                    // 1. Update angka BPM + warna kategorinya (4 rentang medis)
                    const bpm = data.bpm ?? data.sample?.bpm ?? 0;
                    if (bpm > 0 && data.lead_off !== true) {
                        terapkanWarnaBpm(bpm);
                    } else {
                        // Elektroda lepas / belum ada detak: tampilkan kosong abu-abu.
                        terapkanWarnaBpm(0);
                    }
 
                    // 2. Update Status Koneksi & Elektroda
                    if (data.is_online === true) {
                        setStatus('Data diterima (250 Hz Live)', true);
                    } else if (data.lead_off === true && Array.isArray(data.raw_ecg) && data.raw_ecg.length > 0) {
                        // Perangkat MASIH mengirim data tetapi elektroda lepas.
                        setStatus('Elektroda belum terpasang', false);
                    } else {
                        // Tidak ada data segar → bukan dinonaktifkan admin.
                        setStatus(MSG_OFFLINE, false);
                    }
 
                    // 3. Render SEMUA paket baru (FIX: dulu hanya paket terakhir
                    //    di cache → paket yang tertimpa hilang). Server lama yang
                    //    belum mengirim "packets" tetap didukung (fallback).
                    let paketBaru = [];
                    if (Array.isArray(data.packets)) {
                        paketBaru = data.packets;
                    } else if (data.packet_id && data.packet_id !== lastPacketId) {
                        paketBaru = [{ seq: 0, raw_ecg: data.raw_ecg, lead_off: data.lead_off,
                                       sampling_rate: data.sampling_rate }];
                    }
                    lastPacketId = data.packet_id ?? lastPacketId;
 
                    if (paketBaru.length > 0 && chart && chart.data && chart.data.datasets[0]) {
                        if (!revealed && chartBox) {
                            revealed = true;
                            chartBox.style.display = '';
                        }
                        const ds = chart.data.datasets[0];
                        let digambar = 0;
 
                        paketBaru.forEach((p) => {
                            const batch = Array.isArray(p.raw_ecg)
                                ? p.raw_ecg
                                : (p.raw_ecg !== undefined && p.raw_ecg !== null ? [p.raw_ecg] : []);
                            if (!batch.length) return;
 
                            // Paket hilang (seq meloncat) → putus garis, jangan disambung.
                            if (p.seq && lastSeq && p.seq !== lastSeq + 1) {
                                HEKG_JADWAL.tandaiPutus();
                            }
                            if (p.seq) lastSeq = p.seq;
 
                            const rate = Number(p.sampling_rate) || 250;
                            const stepMs = 1000 / rate;
                            HEKG_FILTER.setStep(stepMs);
                            const startMs = HEKG_JADWAL.mulai(batch.length, stepMs);
 
                            batch.forEach((val, idx) => {
                                const x = startMs + idx * stepMs;
                                const angka = Number(val);
                                // Lead-off: firmware mengirim 0 → tampil sebagai CELAH.
                                // Dulu 0 ikut disaring & dikali faktor → loncat
                                // (0 − 512) × 0,0157 ≈ −8 mV.
                                if (p.lead_off === true || !Number.isFinite(angka) || angka <= 0) {
                                    sisipkanCelah(x);
                                    return;
                                }
                                antrean.push({ x: x, y: HEKG_FILTER.push(angka) * HEKG_MV_PER_UNIT });
                            });
                            digambar += batch.length;
                            totalPackets++;
                        });
 
                        if (digambar > 0) {
                            // Penggambaran dilakukan oleh putarKertas() (jitter buffer).
                            lastDataAt = Date.now(); // data segar → flatline otomatis berhenti
 
                            totalSamples += digambar;
                            if (sampleEl) sampleEl.textContent = totalSamples.toLocaleString('id-ID');
                            if (packetEl) packetEl.textContent = totalPackets.toLocaleString('id-ID');
                            if (lastPacketEl) lastPacketEl.textContent = '#' + (lastSeq || totalPackets);
                        }
                    }
                } catch (err) {
                    if (bpmEl) bpmEl.textContent = '—';
                    setStatus('Gagal memuat', false);
                } finally {
                    busy = false;
                }
            }
 
            // Polling tiap 100 ms selaras dengan batching ESP32.
            // Tidak berjalan sama sekali bila perangkat sudah dinonaktifkan admin;
            // berhenti otomatis saat admin menonaktifkan selagi halaman terbuka.
            // Perangkat yang sekadar mati tetap dipolling (status "tidak terhubung").
            let pollTimer = null;
            if (deviceActive && deviceCode) {
                pollRealtimeEcg();
                pollTimer = setInterval(pollRealtimeEcg, 200); // 5x/dtk cukup: paket tertahan di ring buffer server
            }
        })();
    </script>
    @endpush
@endonce