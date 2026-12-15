<?php
/**
 * ============================================================================
 *  PENULIS CSV — app/Lib/CsvWriter.php
 * ============================================================================
 *  Membuat berkas CSV yang RAMAH EXCEL versi Indonesia:
 *
 *    - diawali BOM UTF-8  (EF BB BF)  -> Excel mengenali pengodean teks;
 *    - pemisah kolom ";"              -> locale Excel Indonesia memakai
 *                                        titik-koma (koma dipakai sebagai
 *                                        desimal sehingga tak bisa jadi
 *                                        pemisah);
 *    - desimal koma ("12,4")          -> angka langsung dikenali sebagai
 *                                        ANGKA (bukan teks) oleh Excel id;
 *    - akhir baris CRLF               -> konvensi yang diharapkan Excel.
 *
 *  Untuk pertukaran data antar-mesin, format XLSX memakai angka murni,
 *  atau ubah opsi 'delimiter' menjadi ',' bila diperlukan.
 *
 *  Baris yang dikirim sudah berupa STRING JADI (terformat) — pemformatan
 *  angka/tanggal dilakukan pemanggil (RiwayatController), bukan kelas ini,
 *  agar pustaka tetap generik.
 * ============================================================================
 */

namespace App\Lib;

class CsvWriter
{
    /**
     * Bangun seluruh isi CSV sebagai string.
     *
     * @param array         $headers daftar judul kolom (baris pertama)
     * @param array<array>  $rows    baris data: setiap baris array sel string
     * @param array{delimiter?:string} $opts opsi; 'delimiter' bawaan ';'
     */
    public static function build(array $headers, array $rows, array $opts = []): string
    {
        $delim = ($opts['delimiter'] ?? ';') ?: ';';
        $eol   = "\r\n";   // Excel paling konsisten membaca CRLF

        // BOM UTF-8: tiga byte ini membuat Excel mendeteksi UTF-8 dengan benar
        // (tanpa ini, nama unit dengan karakter non-ASCII bisa tampil kacau).
        $out = "\xEF\xBB\xBF";

        $out .= self::line($headers, $delim) . $eol;
        foreach ($rows as $row) {
            $out .= self::line($row, $delim) . $eol;
        }
        return $out;
    }

    /**
     * Satu baris CSV dengan aturan pengutipan RFC 4180:
     * sel hanya dikutip bila mengandung pemisah, tanda kutip, atau baris baru;
     * tanda kutip di dalam sel digandakan ("..." -> ""..."").
     */
    private static function line(array $cells, string $delim): string
    {
        $parts = [];
        foreach ($cells as $cell) {
            $s = (string)$cell;
            if (strpbrk($s, $delim . "\"\r\n") !== false) {
                $s = '"' . str_replace('"', '""', $s) . '"';
            }
            $parts[] = $s;
        }
        return implode($delim, $parts);
    }
}
