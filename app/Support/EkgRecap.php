<?php

namespace App\Support;

use App\Models\EkgSample;
use App\Models\EkgSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Logika "Rekap Pengukuran per Menit" untuk sesi EKG.
 *
 * Dipakai bersama oleh:
 *  - Patient\EcgController@show      (halaman Hasil Pengukuran EKG)
 *  - Patient\HistoryController@rekap (panel rekap di halaman Riwayat EKG)
 *
 * Dibuat sebagai satu tempat tunggal supaya aturan perhitungan tidak
 * berbeda antar halaman (kalau ada perubahan, cukup ubah di sini).
 */
class EkgRecap
{
    /**
     * Rekap pengukuran per menit untuk satu sesi EKG.
     *
     * Setiap baris berisi: waktu (mulai–akhir), jumlah sampel,
     * min / rata-rata / maks (mV), jarak antar detak (median R-R, ms),
     * estimasi BPM menit tersebut, dan alasan gagal bila BPM tidak dapat
     * dihitung dengan yakin.
     *
     * Sesi aktif  : 15 menit terakhir (data terbaru).
     * Sesi berakhir: 15 menit pertama rekaman.
     *
     * @return array{rows: \Illuminate\Support\Collection, totalMenit: int}
     */
    public static function forSession(EkgSession $session, bool $isActive): array
    {
        // Rekap pengukuran per menit: data pengukuran dikelompokkan berdasarkan
        // waktu sampling perangkat (sesuai proposal — data per pasien dan waktu).
        //
        // Ekspresi SQL "ambil menit dari timestamp" berbeda antar database:
        //  - SQLite  (sandbox / pengujian) : strftime('%Y-%m-%d %H:%M', ...)
        //  - MySQL   (server produksi)     : DATE_FORMAT(..., '%Y-%m-%d %H:%i')
        // Dibuat otomatis mengikuti driver koneksi supaya kode yang sama
        // bisa jalan di sandbox (SQLite) dan di server (MySQL) tanpa diubah.
        $minuteExpr = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m-%d %H:%M', sampled_at)"
            : "DATE_FORMAT(sampled_at, '%Y-%m-%d %H:%i')";
        $base = EkgSample::where('ekg_session_id', $session->id)
            ->selectRaw("{$minuteExpr} as menit")
            ->selectRaw('COUNT(*) as jml')
            ->selectRaw('MIN(value_mv) as vmin')
            ->selectRaw('ROUND(AVG(value_mv), 3) as vavg')
            ->selectRaw('MAX(value_mv) as vmax')
            ->selectRaw('MIN(sampled_at) as mulai')
            ->selectRaw('MAX(sampled_at) as akhir')
            ->groupByRaw($minuteExpr);

        $totalMenit = (int) EkgSample::where('ekg_session_id', $session->id)
            ->selectRaw("COUNT(DISTINCT {$minuteExpr}) as total")
            ->value('total');

        // Sesi aktif: 15 menit terbaru; sesi berakhir: 15 menit pertama rekaman.
        $recapRows = $isActive
            ? (clone $base)->orderByRaw("{$minuteExpr} desc")->limit(15)->get()->sortBy('mulai')->values()
            : (clone $base)->orderByRaw($minuteExpr)->limit(15)->get();

        // Estimasi BPM per menit: sampel setiap menit direkap diambil per menit
        // (bukan sekaligus) dan dihitung dengan algoritma yang sama dengan
        // estimasi BPM di grafik (Pan-Tompkins ringan, HEKG.estimateBpm).
        //
        // CATATAN MEMORI: pada 250 Hz penuh, 15 menit = ±225 ribu sampel — kalau
        // dimuat sekaligus (apalagi lewat model Eloquent + Carbon per baris),
        // memory_limit PHP 128M bisa terlampaui. Karena itu tiap menit diproses
        // sendiri-sendiri sebagai stdClass, lalu memori dibebaskan lagi.
        //
        // CATATAN REALTIME: panel rekap menyegarkan diri tiap 5 detik. Menit yang
        // SUDAH SELESAI datanya tidak pernah berubah isi, jadi hasilnya disimpan
        // di cache (kunci memuat jumlah sampel — kalau ada sampel telat masuk,
        // kunci berubah dan menit itu dihitung ulang otomatis). Dengan begitu tiap
        // refresh hanya menghitung MENIT BERJALAN saja — server tidak dibebani.
        $bpmPerMenit = [];
        foreach ($recapRows as $r) {
            $key = substr((string) $r->mulai, 0, 16);
            $menitSelesai = \Carbon\Carbon::parse($r->akhir)->endOfMinute()->isPast();

            if ($menitSelesai) {
                try {
                    $bpmPerMenit[$key] = Cache::remember(
                        "ekg-rekap:{$session->id}:{$key}:{$r->jml}",
                        12 * 3600,
                        fn () => self::hitungMenit($session, $r),
                    );
                } catch (\Throwable $e) {
                    // Cache store bermasalah (mis. konfigurasi .env) — jangan
                    // sampai panel rekap error: hitung langsung saja.
                    $bpmPerMenit[$key] = self::hitungMenit($session, $r);
                }
            } else {
                // Menit yang masih berjalan dihitung langsung tiap refresh
                // supaya angkanya ikut bergerak realtime.
                $bpmPerMenit[$key] = self::hitungMenit($session, $r);
            }
        }

        $rows = $recapRows->map(function ($r) use ($bpmPerMenit) {
            $key = \Carbon\Carbon::parse($r->mulai)->format('Y-m-d H:i');
            $bpm = $bpmPerMenit[$key] ?? null;

            return [
                'waktu' => \Carbon\Carbon::parse($r->mulai)->format('H:i:s').' – '.\Carbon\Carbon::parse($r->akhir)->format('H:i:s'),
                'jml' => (int) $r->jml,
                'vmin' => (float) $r->vmin,
                'vavg' => (float) $r->vavg,
                'vmax' => (float) $r->vmax,
                'bpm' => $bpm['bpm'] ?? null,
                // Median interval R-R (jarak antar detak, ms) — bahan kedua
                // rumus medis BPM = 60000 ÷ jarak antar detak.
                'rr_ms' => $bpm['rr'] ?? null,
                'gagal' => $bpm['gagal'] ?? null,
            ];
        });

        return ['rows' => $rows, 'totalMenit' => $totalMenit];
    }

    /**
     * Memuat sampel satu menit lalu menghitung BPM menit itu.
     * Dipisah dari forSession supaya bisa dibungkus Cache::remember.
     */
    private static function hitungMenit(EkgSession $session, object $r): array
    {
        $pts = DB::table('ekg_samples')
            ->where('ekg_session_id', $session->id)
            ->whereBetween('sampled_at', [$r->mulai, $r->akhir])
            ->orderBy('sampled_at')
            ->get(['sampled_at', 'value_mv'])
            ->map(fn ($s) => [
                't' => self::keEpochMs((string) $s->sampled_at),
                'v' => (float) $s->value_mv,
            ])
            ->all();

        return self::estimateBpmWindow($pts);
    }

    /**
     * Durasi ringkas untuk ditampilkan di antarmuka:
     * "4 j 12 mnt" / "7 mnt 32 dtk" / "45 dtk" / "-" bila kosong.
     */
    public static function durasiRingkas(?int $detik): string
    {
        return match (true) {
            $detik === null => '-',
            $detik >= 3600 => floor($detik / 3600).' j '.floor(($detik % 3600) / 60).' mnt',
            $detik >= 60 => floor($detik / 60).' mnt '.(($detik % 60) ? ($detik % 60).' dtk' : ''),
            default => $detik.' dtk',
        };
    }

    /**
     * Estimasi BPM dari satu jendela sampel — versi PHP dari algoritma
     * Pan-Tompkins ringan yang sama dengan HEKG.estimateBpm (public/assets/js/app.js).
     *
     * Pipeline: lowpass (~25 ms) -> derivatif -> kuadrat -> integrasi (~150 ms)
     * -> puncak-R (ambang adaptif 0,35 x maksimum, refraktori 300 ms)
     * -> interval R-R (validasi 300-2000 ms) -> median -> BPM = 60000 / median.
     *
     * Input : daftar ['t' => epoch ms, 'v' => mV] terurut naik.
     * Output: array dengan tiga kunci:
     *   - 'bpm'   : BPM bulat, atau null bila detak tidak terdeteksi dengan
     *               yakin (data terlalu sedikit / derau dominan / tidak konsisten).
     *   - 'rr'    : median interval R-R dalam ms (jarak antar detak) — bahan
     *               rumus medis BPM = 60000 ÷ jarak antar detak. Null bila gagal.
     *   - 'gagal' : alasan singkat kenapa BPM tidak bisa dihitung (null bila sukses).
     */
    private static function estimateBpmWindow(array $pts): array
    {
        $n = count($pts);

        // ---- Prasyarat data ----
        if ($n < 50) {
            return ['bpm' => null, 'rr' => null,
                'gagal' => "Data terlalu sedikit: {$n} sampel (< 50)"];
        }
        $spanMs = $pts[$n - 1]['t'] - $pts[0]['t'];
        if ($spanMs < 4000) {
            return ['bpm' => null, 'rr' => null,
                'gagal' => 'Rentang data kurang dari 4 detik ('.round($spanMs / 1000, 1).' dtk)'];
        }

        $rate = $n / ($spanMs / 1000); // sampel per detik efektif dari timestamp asli
        $v = array_column($pts, 'v');

        // 1) Lowpass: moving average ~25 ms.
        $lp = self::movingAvg($v, max(2, (int) round($rate * 0.025)));

        // 2) Derivatif: membuang baseline lambat, menandai kemiringan curam (QRS).
        $d = [0.0];
        for ($i = 1; $i < $n; $i++) {
            $d[$i] = $lp[$i] - $lp[$i - 1];
        }

        // 3) Kuadrat: semua positif, gugus tinggi makin menonjol.
        $sq = array_map(fn ($x) => $x * $x, $d);

        // 4) Integrasi: moving average ~150 ms total (±75 ms), satu gugus QRS = satu bukit.
        $integ = self::movingAvg($sq, max(2, (int) round($rate * 0.075)));

        $ymax = max($integ);
        if ($ymax <= 0) {
            return ['bpm' => null, 'rr' => null,
                'gagal' => 'Sinyal datar — tidak ada gelombang yang bisa diukur'];
        }

        // Tolak sinyal datar/derau dominan: derau murni menghasilkan gugus yang
        // tidak menonjol jauh di atas latar belakangnya (persentil-25).
        $sorted = $integ;
        sort($sorted);
        $p25 = $sorted[(int) floor($n * 0.25)];
        if ($p25 > 0 && $ymax < 3 * $p25) {
            return ['bpm' => null, 'rr' => null,
                'gagal' => 'Derau dominan — puncak tidak menonjol di atas latar belakang'];
        }

        // 5) Puncak-R: ambang adaptif 0,32 x maksimum + refraktori 300 ms (batas ~200 bpm).
        //    0,32 (dulu 0,35): kasus nyata di server produksi menunjukkan menit dengan
        //    detak jelas (median R-R stabil) bisa gagal terdeteksi karena satu-dua
        //    artefak menaikkan maksimum terintegrasi; 0,32 memberi ruang sedikit lebih
        //    lebar, pemeriksaan konsistensi & seragam di bawah tetap menyaring derau.
        $thr = 0.32 * $ymax;
        $peaks = [];
        $lastX = -INF;
        for ($i = 1; $i < $n - 1; $i++) {
            if ($integ[$i] >= $thr && $pts[$i]['t'] - $lastX >= 300) {
                $bi = $i;
                $bv = $integ[$i];
                $j = $i + 1;
                while ($j < $n && $integ[$j] > $thr) {
                    if ($integ[$j] > $bv) {
                        $bv = $integ[$j];
                        $bi = $j;
                    }
                    $j++;
                }
                $peaks[] = ['x' => $pts[$bi]['t'], 'a' => $bv];
                $lastX = $pts[$bi]['t'];
                $i = $j - 1; // lanjut setelah gugus (loop akan ++$i)
            }
        }

        // 6) Interval R-R -> BPM (median lebih tahan puncak yang terlewat).
        $rr = [];
        $count = count($peaks);
        for ($k = 1; $k < $count; $k++) {
            $rrV = $peaks[$k]['x'] - $peaks[$k - 1]['x'];
            if ($rrV >= 300 && $rrV <= 2000) {
                $rr[] = $rrV;
            }
        }
        if (count($rr) < 2) {
            return ['bpm' => null, 'rr' => null,
                'gagal' => count($peaks) < 2
                    ? 'Puncak R kurang dari 2 — jarak detak tidak dapat diukur'
                    : 'Semua jarak antar puncak di luar rentang 300–2000 ms — tidak ada interval valid'];
        }

        sort($rr);
        $med = $rr[(int) floor(count($rr) / 2)];
        $good = array_values(array_filter($rr, fn ($r) => abs($r - $med) <= 0.4 * $med));
        $use = count($good) >= 2 ? $good : $rr;

        // Keteraturan: detak jantung asli menghasilkan R-R yang konsisten;
        // pola acak (derau dominan, elektroda lepas) ditolak.
        $tight = array_values(array_filter($use, fn ($r) => abs($r - $med) <= 0.25 * $med));
        if (count($tight) < 2 || count($tight) < 0.6 * count($use)) {
            return ['bpm' => null, 'rr' => $med,
                'gagal' => "Median {$med} ms, tetapi detak tidak konsisten (".count($tight).' dari '.count($use).' interval dekat median)'];
        }

        // Konsistensi amplitudo puncak: kompleks R asli seragam tingginya.
        // Referensi tinggi memakai PERSENTIL-90, bukan maksimum mentah: satu-dua
        // spike gerakan/geser elektroda tidak lagi membuat seluruh menit ditolak
        // (kasus nyata di server produksi: median R-R stabil 1.000 ms namun menit
        // ditolak "tinggi puncak tidak menonjol" hanya karena satu puncak artefak
        // yang jauh lebih tinggi dari detak lain).
        $amps = array_column($peaks, 'a');
        sort($amps);
        $medA = $amps[(int) floor(count($amps) / 2)];
        $p90A = $amps[(int) floor(0.9 * (count($amps) - 1))];
        if ($medA < 0.35 * $p90A) {
            return ['bpm' => null, 'rr' => $med,
                'gagal' => "Median {$med} ms, tetapi tinggi puncak bervariasi terlalu jauh — kemungkinan derau/gerakan"];
        }
        $ampTight = count(array_filter($amps, fn ($a) => abs($a - $medA) <= 0.4 * $medA));
        if ($ampTight < 0.6 * count($amps)) {
            return ['bpm' => null, 'rr' => $med,
                'gagal' => "Median {$med} ms, tetapi tinggi puncak tidak seragam — kemungkinan besar derau"];
        }

        $useSorted = $use;
        sort($useSorted);
        $medUse = $useSorted[(int) floor(count($useSorted) / 2)];
        $bpm = (int) round(60000 / $medUse);

        return ['bpm' => $bpm, 'rr' => $medUse, 'gagal' => null];
    }

    /**
     * Konversi string waktu database 'Y-m-d H:i:s.v' menjadi epoch milidetik.
     * Dipakai alih-alih objek Carbon per baris supaya hemat memori saat
     * jendela rekap berisi ratusan ribu sampel (250 Hz penuh).
     */
    private static function keEpochMs(string $waktu): int
    {
        $detik = strtotime(substr($waktu, 0, 19));
        if ($detik === false) {
            return 0;
        }
        $ms = 0;
        if (($dot = strpos($waktu, '.')) !== false) {
            $ms = (int) substr($waktu, $dot + 1, 3);
        }

        return $detik * 1000 + $ms;
    }

    /**
     * Moving average dengan prefix-sum (O(n)), padanan movingAvg() di app.js.
     */
    private static function movingAvg(array $src, int $w): array
    {
        $n = count($src);
        $pre = [0.0];
        for ($i = 0; $i < $n; $i++) {
            $pre[$i + 1] = $pre[$i] + $src[$i];
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $a = max(0, $i - $w);
            $b = min($n, $i + $w + 1);
            $out[$i] = ($pre[$b] - $pre[$a]) / ($b - $a);
        }

        return $out;
    }
}
