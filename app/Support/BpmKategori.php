<?php

namespace App\Support;

/**
 * Kategori warna BPM (detak jantung per menit) — 4 kategori standar medis.
 *
 * Dipakai SEMUA halaman yang menampilkan angka BPM (grafik realtime, rekap
 * per menit, dan laporan Excel) supaya satu angka BPM selalu berwarna sama
 * di mana pun tampilnya.
 *
 * PENTING: logika yang sama juga tersalin ke JavaScript di
 * public/assets/js/app.js (fungsi HEKG.bpmKategori) untuk kebutuhan realtime
 * di browser. Kalau rentang/.warna diubah di sini, UBAH JUGA di sana.
 */
class BpmKategori
{
    /**
     * Daftar 4 kategori BPM (urut dari lambat ke cepat).
     *
     * @return array<int, array{min:int, max:int|null, short:string, rentang:string, ket:string, color:string, bg:string}>
     */
    public static function daftar(): array
    {
        return [
            [
                'min' => 1, 'max' => 59,
                'short' => 'Bradikardia', 'rentang' => '< 60 BPM',
                'ket' => 'Detak terlalu lambat — konsultasikan bila disertai pusing atau lemas',
                'color' => '#2563EB', 'bg' => '#DBEAFE',
            ],
            [
                'min' => 60, 'max' => 100,
                'short' => 'Normal', 'rentang' => '60 - 100 BPM',
                'ket' => 'Detak jantung dalam rentang sehat saat istirahat',
                'color' => '#16A34A', 'bg' => '#DCFCE7',
            ],
            [
                'min' => 101, 'max' => 120,
                'short' => 'Takikardia Ringan', 'rentang' => '101 - 120 BPM',
                'ket' => 'Detak mulai cepat — waspada, amati kondisi pasien',
                'color' => '#D97706', 'bg' => '#FEF3C7',
            ],
            [
                'min' => 121, 'max' => null,
                'short' => 'Takikardia', 'rentang' => '> 120 BPM',
                'ket' => 'Detak terlalu cepat — segera hubungi tenaga kesehatan bila berlangsung terus',
                'color' => '#DC2626', 'bg' => '#FEE2E2',
            ],
        ];
    }

    /**
     * Kategori untuk satu angka BPM.
     * BPM 0/null (data belum ada) -> kategori abu-abu "Menunggu data".
     *
     * @return array{short:string, rentang:string, ket:string, color:string, bg:string}
     */
    public static function of(?int $bpm): array
    {
        $bpm = (int) $bpm;
        if ($bpm <= 0) {
            return [
                'short' => 'Menunggu data', 'rentang' => '-',
                'ket' => 'Belum ada angka BPM yang terdeteksi',
                'color' => '#8A94A6', 'bg' => '#EEF2F7',
            ];
        }
        foreach (self::daftar() as $k) {
            if ($bpm >= $k['min'] && ($k['max'] === null || $bpm <= $k['max'])) {
                return $k;
            }
        }

        return self::daftar()[0];
    }

    /** Nama kategori singkat ("Normal", "Takikardia", …). */
    public static function label(?int $bpm): string
    {
        return self::of($bpm)['short'];
    }

    /** Warna teks untuk kategori BPM tersebut. */
    public static function warna(?int $bpm): string
    {
        return self::of($bpm)['color'];
    }

    /** Rata-rata dari sekumpulan angka BPM (null bila tidak ada yang valid). */
    public static function rataRata(array $bpms): ?float
    {
        $bpms = array_values(array_filter($bpms, fn ($b) => $b !== null && (int) $b > 0));
        if ($bpms === []) {
            return null;
        }

        return round(array_sum($bpms) / count($bpms), 1);
    }
}
