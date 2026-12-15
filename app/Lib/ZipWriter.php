<?php
/**
 * ============================================================================
 *  PENULIS ZIP MINI — app/Lib/ZipWriter.php
 * ============================================================================
 *  Menghasilkan arsip ZIP sepenuhnya dari PHP MURNI — tanpa ekstensi
 *  php_zip (ZipArchive) — sehingga aplikasi tetap berjalan di hosting
 *  mana pun yang punya PHP standar (ekstensi yang dibutuhkan cuma
 *  pdo_sqlite, sama seperti sebelumnya).
 *
 *  Dipakai XlsxWriter: berkas .xlsx pada dasarnya adalah arsip ZIP berisi
 *  beberapa berkas XML (standar OOXML — Open XML Spreadsheet).
 *
 *  CARA KERJA (format ZIP, spesifikasi PKWARE APPNOTE):
 *    berkas = [header lokal + isi] berkas = ... + direktori pusat + penutup
 *
 *    1. LOCAL FILE HEADER (30 byte tetap + nama berkas):
 *       tanda tangan "PK\x03\x04", versi, bendera, metode, waktu, CRC32,
 *       ukuran terkompresi & asli, panjang nama.
 *    2. ISI BERKAS — di sini dipakai metode 0 (STORE / tanpa kompresi):
 *       isi XML berukuran kecil sehingga kompresi tidak banyak menolong,
 *       dan metode ini paling sederhana + tercepat untuk dibangun.
 *    3. CENTRAL DIRECTORY: satu entri ringkas per berkas (dipakai Excel
 *       untuk memetakan seluruh isi arsip), memuat OFFSET header lokal.
 *    4. END OF CENTRAL DIRECTORY (EOCD): penutup 22 byte — jumlah entri,
 *       ukuran direktori pusat, dan offset-nya.
 *
 *  CRC32 dihitung dengan fungsi bawaan PHP crc32() (selalu tersedia).
 * ============================================================================
 */

namespace App\Lib;

class ZipWriter
{
    /** @var array<string,string> nama berkas => isi (belum diarsipkan). */
    private array $files = [];

    /** Tambahkan satu berkas ke dalam arsip (menimpa nama yang sama). */
    public function add(string $name, string $data): void
    {
        $this->files[$name] = $data;
    }

    /** Jumlah berkas yang sudah ditambahkan. */
    public function count(): int
    {
        return count($this->files);
    }

    /**
     * Bangun seluruh arsip ZIP sebagai string biner.
     * Urutan penulisan harus persis: isi -> direktori pusat -> EOCD.
     */
    public function build(): string
    {
        $local   = '';    // kumpulan [header lokal + isi] berkas
        $central = '';    // direktori pusat
        $n       = 0;     // jumlah entri
        $offset  = 0;     // posisi byte awal header lokal berjalan

        // Stempel waktu DOS (16-bit waktu + 16-bit tanggal) untuk seluruh
        // entri — diambil dari waktu server saat arsip dibangun.
        [$dtime, $ddate] = self::dosTime();

        foreach ($this->files as $name => $data) {
            $len     = strlen($data);
            $crc     = crc32($data);                 // checksum isi
            $nameLen = strlen($name);

            // ---- 1. Header lokal + isi --------------------------------------
            // pack format: V=uint32, v=uint16 (little-endian, sesuai spec ZIP).
            // 0x0800 = bendera "nama berkas ber-UTF-8".
            $local .= pack(
                'VvvvvvVVVvv',
                0x04034b50,   // tanda tangan "PK\x03\x04"
                0x0014,       // versi minimum untuk membaca (20 = 2.0)
                0x0800,       // bendera: nama UTF-8
                0,            // metode 0 = STORE (tanpa kompresi)
                $dtime,       // waktu modifikasi (format DOS)
                $ddate,       // tanggal modifikasi (format DOS)
                $crc,         // CRC-32 isi
                $len,         // ukuran terkompresi  (= ukuran asli, STORE)
                $len,         // ukuran asli
                $nameLen,     // panjang nama berkas
                0             // panjang field tambahan (tidak dipakai)
            ) . $name . $data;

            // ---- 2. Entri direktori pusat ------------------------------------
            // Offset menunjuk ke header lokal berkas ini di dalam arsip.
            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,   // tanda tangan "PK\x01\x02"
                0x0014,       // versi pembuat arsip
                0x0014,       // versi minimum untuk membaca
                0x0800,       // bendera: nama UTF-8
                0,            // metode STORE
                $dtime,
                $ddate,
                $crc,
                $len,
                $len,
                $nameLen,
                0,            // panjang field tambahan
                0,            // panjang komentar berkas
                0,            // nomor disk awal
                0,            // atribut internal
                0,            // atribut eksternal (tidak dipakai)
                $offset       // posisi header lokal dalam arsip
            ) . $name;

            // Ukuran header lokal tetap 30 byte + panjang nama + panjang isi.
            $offset += 30 + $nameLen + $len;
            $n++;
        }

        // ---- 3. Penutup (EOCD) ----------------------------------------------
        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,       // tanda tangan "PK\x05\x06"
            0,                // nomor disk ini
            0,                // disk tempat direktori pusat berada
            $n,               // jumlah entri pada disk ini
            $n,               // jumlah entri total
            strlen($central), // ukuran direktori pusat (byte)
            $offset,          // offset direktori pusat
            0                 // panjang komentar arsip
        );

        return $local . $central . $eocd;
    }

    /**
     * Konversi waktu Unix ke pasangan [waktu, tanggal] format DOS
     * (detik dibagi 2 karena field waktu hanya punya resolusi 2 detik).
     *
     * @return array{0:int,1:int}
     */
    private static function dosTime(?int $ts = null): array
    {
        $ts ??= time();
        $time = ((int)date('G', $ts) << 11) | ((int)date('i', $ts) << 5) | ((int)date('s', $ts) >> 1);
        $date = (((int)date('Y', $ts) - 1980) << 9) | ((int)date('n', $ts) << 5) | (int)date('j', $ts);
        return [$time, $date];
    }
}
