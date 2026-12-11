/* ============================================================
   HealthEKG Telehealth — Grafik EKG Realtime via API ESP32
   Polling GET /api/ekg/latest (payload terakhir dari ESP32).

   Penanganan format payload BARU (raw_ecg = ARRAY ±25 sampel
   per 100 ms @250 Hz) tetap kompatibel dengan format LAMA
   (raw_ecg = angka tunggal).

   Poin perbaikan:
   1. Dedupe paket via data.packet_id → batch yang sama tidak
      digambar dua kali ke grafik saat polling.
   2. raw_ecg mendukung ARRAY dengan fallback angka tunggal:
      Array.isArray(d.raw_ecg) ? d.raw_ecg : [d.raw_ecg]
   3. forEach memasukkan SELURUH sampel berurutan, lalu shift()
      data lama agar lebar jendela grafik tetap stabil
      (default 750 titik ≈ 3 detik @250 Hz; 500 ≈ 2 detik).
   4. chart.update('none') → transisi mulus tanpa animasi lag.
   5. BPM (data.bpm) dan status elektroda/Lead-Off (data.lead_off)
      tetap berjalan normal. Nilai NaN dibuang agar grafik tak pecah.
   ============================================================ */

(function () {
    'use strict';

    const root = document.getElementById('ekgLiveRoot');
    if (!root || !window.Chart || !window.HEKG) return;

    const POLL_URL = root.dataset.pollUrl;
    const POLL_MS = Math.max(50, parseInt(root.dataset.pollMs || '100', 10));
    // Jendela grafik (jumlah titik terakhir): 500 ≈ 2 dtk, 750 ≈ 3 dtk @250 Hz.
    const MAX_POINTS = Math.min(3000, Math.max(100, parseInt(root.dataset.maxPoints || '750', 10)));
    const FALLBACK_RATE = 250;

    const elBpm = document.getElementById('ekgLiveBpm');
    const elBpmKat = document.getElementById('ekgLiveBpmKategori');
    const elRate = document.getElementById('ekgLiveRate');
    const elLead = document.getElementById('ekgLiveLead');
    const elStatus = document.getElementById('ekgLiveStatus');
    const elDot = document.getElementById('ekgLiveDot');
    const elPackets = document.getElementById('ekgLivePackets');
    const elUpdated = document.getElementById('ekgLiveUpdated');

    let lastPacketId = null;   // packet_id terakhir yang SUDAH digambar
    let nextX = 0;             // nomor sampel global (sumbu-X berurutan)
    let windowStartX = 0;      // nomor sampel pertama yang sedang tampil di jendela
    let currentRate = FALLBACK_RATE;
    let packetsOk = 0;
    let errStreak = 0;
    let stopped = false;

    const chart = new Chart(document.getElementById('ekgLiveCanvas'), {
        type: 'line',
        data: {
            datasets: [{
                label: 'EKG (mV)',
                data: [],
                borderColor: HEKG.COLORS.green,
                borderWidth: 1.4,
                pointRadius: 0,
                tension: 0,
                spanGaps: false,
            }],
        },
        options: {
            parsing: false,
            normalized: true,
            scales: {
                x: {
                    type: 'linear',
                    grid: { color: HEKG.COLORS.grid },
                    ticks: {
                        maxTicksLimit: 9,
                        callback: (v) => windowSeconds(v),
                    },
                },
                y: {
                    grid: { color: HEKG.COLORS.grid },
                    title: { display: true, text: 'Amplitudo (mV)' },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        title: (items) => 'Sampel ke-' + items[0].parsed.x,
                        label: (item) => item.parsed.y.toFixed(3) + ' mV',
                    },
                },
            },
        },
    });

    // Nomor sampel → detik relatif terhadap awal jendela yang tampil.
    // PENTING: membaca variabel windowStartX, BUKAN objek chart — callback
    // ticks Chart.js dieksekusi saat constructor masih berjalan, sehingga
    // merujuk ke variabel chart belum aman (TDZ) dan mematikan grafik.
    function windowSeconds(v) {
        return ((v - windowStartX) / currentRate).toFixed(2) + ' s';
    }

    function setStatus(text, active) {
        if (elStatus) elStatus.textContent = text;
        if (elDot) elDot.classList.toggle('paused', !active);
    }

    // lead_off === true  → elektroda LEPAS (kondisi lead-off)
    // lead_off === false → elektroda terpasang normal
    // null/undefined     → firmware tidak mengirim field ini
    function setLeadBadge(lead) {
        if (!elLead) return;
        if (lead === null || lead === undefined) {
            elLead.textContent = 'Elektroda: -';
            elLead.style.background = '#EEF2F7';
            elLead.style.color = HEKG.COLORS.text;
        } else if (lead === true || lead === 1) {
            elLead.textContent = 'LEAD-OFF — elektroda lepas!';
            elLead.style.background = '#FEE2E2';
            elLead.style.color = HEKG.COLORS.red;
        } else {
            elLead.textContent = 'Elektroda terpasang OK';
            elLead.style.background = '#DCFCE7';
            elLead.style.color = HEKG.COLORS.green;
        }
    }

    // Warna angka BPM + chip kategori mengikuti 4 rentang medis
    // (HEKG.bpmKategori — definisi sama dengan App\Support\BpmKategori di server).
    function terapkanBpmLive(nilai) {
        const ada = nilai !== null && nilai !== undefined && nilai !== '';
        if (elBpm) {
            elBpm.textContent = ada ? nilai + ' bpm' : '—';
        }
        const k = (window.HEKG && HEKG.bpmKategori) ? HEKG.bpmKategori(ada ? Number(nilai) : 0) : null;
        if (elBpm && k) elBpm.style.color = k.color;
        if (elBpmKat && k) {
            elBpmKat.textContent = k.label;
            elBpmKat.style.color = k.color;
            elBpmKat.style.background = k.bg;
        }
    }

    // Perangkat dinonaktifkan admin: BPM abu-abu "Data berhenti"
    // (bukan merah, supaya tidak disalahartikan sebagai kondisi jantung).
    function setBpmBerhentiLive() {
        if (elBpm) { elBpm.textContent = '—'; elBpm.style.color = '#8A94A6'; }
        if (elBpmKat) {
            elBpmKat.textContent = 'Data berhenti';
            elBpmKat.style.color = '#8A94A6';
            elBpmKat.style.background = '#EEF2F7';
        }
    }

    async function tick() {
        if (stopped) return;

        try {
            const res = await fetch(POLL_URL, {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const d = await res.json();
            errStreak = 0;

            /* --- (0) SINKRON STATUS PERANGKAT ----------------------
               Perangkat pemilik data dinonaktifkan admin (Manajemen
               Perangkat) → polling berhenti total & tampil peringatan. */
            if (d && d.device_active === false) {
                stopped = true;
                setStatus('Perangkat dinonaktifkan oleh Admin', false);
                const elInactive = document.getElementById('ekgLiveInactive');
                if (elInactive) elInactive.style.display = '';
                setBpmBerhentiLive();
                if (elLead) { elLead.textContent = 'Elektroda: -'; elLead.style.background = '#EEF2F7'; elLead.style.color = HEKG.COLORS.text; }
                return; // TIDAK dijadwalkan ulang — polling berhenti permanen
            }

            /* --- (1) DEDUPE PAKET --------------------------------
               packet_id (microtime dari server) harus lebih BARU dari
               yang terakhir digambar. Batch yang sama / paket lama
               dilewati supaya tidak tergambar dua kali. */
            if (d && d.packet_id !== null && d.packet_id !== undefined) {
                if (lastPacketId !== null && d.packet_id <= lastPacketId) {
                    setStatus('Menunggu paket baru…', true);
                    setTimeout(tick, POLL_MS);
                    return;
                }
                lastPacketId = d.packet_id;
            }

            /* --- (2) raw_ecg ARRAY (baru) / ANGKA TUNGGAL (lama) -- */
            const raw = d.raw_ecg;
            const arr = Array.isArray(raw) ? raw
                : (raw === null || raw === undefined) ? []
                : [raw];

            if (d.sampling_rate) {
                currentRate = parseInt(d.sampling_rate, 10) || FALLBACK_RATE;
                if (elRate) elRate.textContent = currentRate + ' Hz';
            }

            const ds = chart.data.datasets[0];
            let pushed = 0;

            /* --- (3) MASUKKAN SELURUH ISI ARRAY SECARA BERURUTAN --
               Nilai NaN/Infinity dibuang agar grafik tidak pecah. */
            arr.forEach((v) => {
                const y = Number(v);
                if (!Number.isFinite(y)) return; // pelindung NaN
                ds.data.push({ x: nextX++, y: y });
                pushed++;
            });

            /* --- (4) GESER DATA LAMA agar jendela tetap stabil ---- */
            while (ds.data.length > MAX_POINTS) ds.data.shift();
            if (ds.data.length) windowStartX = ds.data[0].x;

            if (pushed > 0) {
                packetsOk++;
                if (elPackets) elPackets.textContent = packetsOk.toLocaleString('id-ID');
                /* --- (5) UPDATE TANPA ANIMASI → mulus, tidak lag --- */
                chart.update('none');
            }

            /* --- BPM dari perangkat (data.bpm) + warna kategori ------------- */
            terapkanBpmLive(d.bpm);

            /* --- Status elektroda / Lead-Off ---------------------- */
            setLeadBadge(d.lead_off === undefined ? null : d.lead_off);

            if (elUpdated) elUpdated.textContent = new Date().toLocaleTimeString('id-ID');
            setStatus(pushed > 0 ? 'Data diterima' : 'Menunggu data…', true);
        } catch (e) {
            errStreak++;
            setStatus('Koneksi bermasalah — mencoba ulang…', false);
        }

        if (!stopped) setTimeout(tick, POLL_MS);
    }

    setStatus('Menghubungkan…', false);
    tick();
})();
