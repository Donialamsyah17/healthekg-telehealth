<?php

namespace App\Support;

/**
 * Pembuat file Excel (.xlsx) minimalis TANPA dependensi tambahan.
 *
 * Kenapa dibuat sendiri? Paket composer seperti maatwebsite/excel butuh
 * `composer require` di server produksi — rawan gagal di hosting terbatas.
 * Format .xlsx sebenarnya hanyalah ZIP berisi beberapa file XML kecil, jadi
 * cukup dipakai ZipArchive yang sudah bawaan PHP.
 *
 * Batasan yang disengaja (cukup untuk laporan riwayat):
 *  - bisa SATU atau LEBIH sheet, tanpa rumus/gaya rumit (header saja dicetak tebal);
 *  - teks memakai inline string (tanpa sharedStrings) supaya sederhana;
 *  - kalau extension zip tidak tersedia di server, otomatis turun ke CSV
 *   (tetap bisa dibuka Excel) supaya tombol download tidak pernah mati.
 */
class MiniXlsx
{
    /**
     * Susun file SATU sheet dan kembalikan sebagai HTTP response siap download.
     *
     * @param string $filename   nama berkas tanpa ekstensi
     * @param string $sheetTitle nama sheet (maks 31 karakter, tanpa [ ] : * ? / \)
     * @param array  $header     daftar judul kolom (string)
     * @param array  $rows       daftar baris; tiap baris array nilai (angka/teks/null)
     */
    public static function downloadResponse(string $filename, string $sheetTitle, array $header, array $rows)
    {
        return self::downloadMultiSheetResponse($filename, [
            ['title' => $sheetTitle, 'header' => $header, 'rows' => $rows],
        ]);
    }

    /**
     * Susun file LEBIH DARI SATU sheet dan kembalikan sebagai HTTP response.
     *
     * @param array $sheets daftar sheet berupa array: ['title' => string, 'header' => array, 'rows' => array]
     */
    public static function downloadMultiSheetResponse(string $filename, array $sheets)
    {
        if (class_exists(\ZipArchive::class)) {
            $binary = self::buildXlsxMulti($sheets);

            return response($binary, 200, [
                'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.self::safeFilename($filename).'.xlsx"',
                'Content-Length'      => strlen($binary),
                'Cache-Control'       => 'no-store',
                'Pragma'              => 'no-cache',
            ]);
        }

        // Fallback tanpa extension zip: CSV dengan BOM UTF-8 agar Excel
        // langsung mengenali karakter non-ASCII. Semua sheet digabung berurutan
        // dengan judul bagian, supaya tidak ada data yang hilang.
        $csv = self::buildCsvMulti($sheets);

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.self::safeFilename($filename).'.csv"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    /** Rakit binary .xlsx lengkap (satu sheet) — dipertahankan untuk pemakai lama. */
    public static function buildXlsx(string $sheetTitle, array $header, array $rows): string
    {
        return self::buildXlsxMulti([
            ['title' => $sheetTitle, 'header' => $header, 'rows' => $rows],
        ]);
    }

    /** Rakit binary .xlsx lengkap dengan banyak sheet. */
    public static function buildXlsxMulti(array $sheets): string
    {
        // Pastikan minimal satu sheet dan rapikan nama sheetnya.
        $prepared = [];
        foreach ($sheets as $sheet) {
            $name = mb_substr(trim((string) ($sheet['title'] !== '' ? $sheet['title'] : 'Sheet'.(count($prepared) + 1))), 0, 31);
            $name = str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $name);
            if ($name === '') {
                $name = 'Sheet'.(count($prepared) + 1);
            }
            $prepared[] = [
                'name' => $name,
                'header' => $sheet['header'] ?? [],
                'rows' => $sheet['rows'] ?? [],
            ];
        }
        if ($prepared === []) {
            $prepared = [['name' => 'Sheet1', 'header' => [], 'rows' => []]];
        }

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        if (! $path) {
            throw new \RuntimeException('Gagal membuat berkas sementara untuk XLSX.');
        }

        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            throw new \RuntimeException('Gagal membuat arsip XLSX.');
        }

        $zip->addFromString('[Content_Types].xml', self::contentTypesXml(count($prepared)));
        $zip->addFromString('_rels/.rels', self::rootRelsXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml($prepared));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml(count($prepared)));
        $zip->addFromString('xl/styles.xml', self::stylesXml());
        foreach ($prepared as $i => $sheet) {
            $zip->addFromString('xl/worksheets/sheet'.($i + 1).'.xml', self::sheetXml($sheet['header'], $sheet['rows']));
        }
        $zip->close();

        $binary = (string) file_get_contents($path);
        @unlink($path);

        return $binary;
    }

    private static function contentTypesXml(int $sheetCount = 1): string
    {
        $overrides = '';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .$overrides
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';
    }

    private static function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private static function workbookXml(array $sheets): string
    {
        $entries = '';
        foreach (array_values($sheets) as $i => $sheet) {
            $entries .= '<sheet name="'.self::esc($sheet['name']).'" sheetId="'.($i + 1).'" r:id="rId'.($i + 1).'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$entries.'</sheets>'
            .'</workbook>';
    }

    private static function workbookRelsXml(int $sheetCount = 1): string
    {
        $rels = '';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $rels .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'<Relationship Id="rId'.($sheetCount + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    /** Gaya minimal: font #1 = cetak tebal, dipakai baris judul kolom. */
    private static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="2">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'</fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'</cellXfs>'
            .'</styleSheet>';
    }

    private static function sheetXml(array $header, array $rows): string
    {
        $data = $header === [] ? $rows : array_merge([$header], $rows);

        // Lebar kolom kira-kira menyesuaikan isi (min 8, maks 42 karakter).
        $widths = [];
        foreach ($data as $row) {
            foreach (array_values((array) $row) as $c => $val) {
                $len = mb_strlen((string) (is_scalar($val) || $val === null ? $val : json_encode($val)));
                if (! isset($widths[$c]) || $widths[$c] < $len) {
                    $widths[$c] = $len;
                }
            }
        }
        $cols = '';
        foreach ($widths as $c => $w) {
            $width = min(42, max(8, $w + 3));
            $cols .= '<col min="'.($c + 1).'" max="'.($c + 1).'" width="'.$width.'" customWidth="1"/>';
        }

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .($cols !== '' ? '<cols>'.$cols.'</cols>' : '')
            .'<sheetData>';

        foreach ($data as $r => $row) {
            $isHeader = ($r === 0 && $header !== []);
            $xml .= '<row r="'.($r + 1).'">';

            foreach (array_values((array) $row) as $c => $val) {
                $ref = self::cellRef($c, $r + 1);
                $style = $isHeader ? ' s="1"' : '';

                if ($val === null || $val === '') {
                    $xml .= '<c r="'.$ref.'"'.$style.'/>';
                } elseif (is_int($val) || is_float($val)) {
                    $xml .= '<c r="'.$ref.'"'.$style.'><v>'.self::escNum($val).'</v></c>';
                } else {
                    $text = is_scalar($val) ? (string) $val : json_encode($val);
                    $xml .= '<c r="'.$ref.'"'.$style.' t="inlineStr"><is><t xml:space="preserve">'
                        .self::esc($text).'</t></is></c>';
                }
            }

            $xml .= '</row>';
        }

        $xml .= '</sheetData></worksheet>';

        return $xml;
    }

    /** Referensi sel gaya Excel: 0 → A, 1 → B, … 26 → AA. */
    private static function cellRef(int $col, int $row): string
    {
        $ref = '';
        $c = $col;
        while ($c >= 0) {
            $ref = chr(65 + ($c % 26)).$ref;
            $c = intdiv($c, 26) - 1;
        }

        return $ref.$row;
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }

    private static function escNum(int|float $n): string
    {
        return preg_match('/^-?\d+$/', (string) $n) === 1 ? (string) $n : rtrim(rtrim(sprintf('%.10F', $n), '0'), '.');
    }

    private static function safeFilename(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?: 'laporan';
    }

    /** Cadangan bila ZipArchive tidak ada: CSV dengan BOM UTF-8 (satu sheet). */
    public static function buildCsv(array $header, array $rows): string
    {
        return self::buildCsvMulti([
            ['title' => 'Data', 'header' => $header, 'rows' => $rows],
        ]);
    }

    /** Cadangan bila ZipArchive tidak ada: semua sheet digabung dalam satu CSV. */
    public static function buildCsvMulti(array $sheets): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($sheets as $i => $sheet) {
            if ($i > 0) {
                fwrite($out, "\n");
            }
            fwrite($out, '=== '.($sheet['title'] !== '' ? $sheet['title'] : 'Sheet'.($i + 1))." ===\n");
            $all = ($sheet['header'] ?? []) === [] ? ($sheet['rows'] ?? []) : array_merge([$sheet['header']], $sheet['rows']);
            foreach ($all as $row) {
                fputcsv($out, array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v), (array) $row));
            }
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
