<?php
/**
 * ============================================================================
 *  PENULIS EXCEL (XLSX) — app/Lib/XlsxWriter.php
 * ============================================================================
 *  Membangkitkan berkas .xlsx yang rapi dan berwarna TANPA pustaka luar
 *  (tanpa PhpSpreadsheet, tanpa ekstensi ZipArchive) — hanya XML + ZipWriter.
 *
 *  APA ITU BERKAS .XLSX?
 *  XLSX adalah standar "Office Open XML" (OOXML): sebuah arsip ZIP yang
 *  berisi beberapa berkas XML. Minimal harus ada:
 *
 *      [Content_Types].xml          daftar jenis berkas di dalam arsip
 *      _rels/.rels                  relasi akar -> lokasi workbook
 *      xl/workbook.xml              daftar lembar (sheet)
 *      xl/_rels/workbook.xml.rels   relasi workbook -> sheet & styles
 *      xl/styles.xml                font, warna isi, garis, format angka
 *      xl/worksheets/sheetN.xml     isi tiap lembar (sel)
 *
 *  Trik yang dipakai agar tetap sederhana namun hasilnya bagus:
 *    - teks memakai "inline string" (t="inlineStr") sehingga tidak perlu
 *      menyusun tabel sharedStrings terpisah;
 *    - angka & tanggal disimpan sebagai ANGKA ASLI (bukan teks) dengan
 *      format tampilan lewat numFmt — sehingga tetap bisa dihitung di Excel
 *      dan tampil mengikuti locale (desimal koma pada Excel Indonesia);
 *    - tanggal dikirim sebagai "serial date" Excel (hari sejak 30-12-1899).
 *
 *  PEMAKAIAN (lihat RiwayatController::export):
 *
 *      $xls = new XlsxWriter();
 *      $xls->addTable('Riwayat', [
 *          'title'    => 'Riwayat Telemetri Sepeda Listrik',
 *          'subtitle' => 'Rentang: ... · Unit: ... · diekspor ...',
 *          'headers'  => ['Waktu', 'Unit', 'Tegangan (V)', ...],
 *          'types'    => ['datetime', 'text', 'dec1', ...],
 *          'rows'     => [ [1719000000, 'EB-01', 19.8, ...], ... ],
 *      ]);
 *      $berkas = $xls->build();          // string biner .xlsx
 *
 *  Tipe kolom yang dikenali:
 *    'text'     teks rata kiri
 *    'int'      bilangan bulat, pemisah ribuan otomatis
 *    'dec1'     satu angka desimal  (mis. 12,4)
 *    'dec2'     dua angka desimal  (mis. 0,74)
 *    'datetime' tanggal+jam tampil "dd/mm/yyyy hh:mm"
 * ============================================================================
 */

namespace App\Lib;

class XlsxWriter
{
    /* ======================================================================
     *  INDEKS GAYA SEL (cellXfs)
     *  Angka-angka ini HARUS cocok dengan urutan xf di stylesXml() di bawah.
     *  Akhiran _Z = versi "zebra" (baris selang-seling diberi latar lembut).
     * ==================================================================== */
    private const X_DEFAULT = 0;   // gaya bawaan
    private const X_TITLE   = 1;   // judul besar di baris pertama
    private const X_SUB     = 2;   // subjudul abu-abu miring
    private const X_STAT_L  = 3;   // label statistik (tebal, teal tua)
    private const X_STAT_V  = 4;   // nilai statistik (tebal)
    private const X_HEAD    = 5;   // kepala tabel (putih di atas teal)
    private const X_TEXT    = 6;   // sel data teks
    private const X_TEXT_Z  = 7;
    private const X_INT     = 8;   // bilangan bulat rata kanan
    private const X_INT_Z   = 9;
    private const X_DEC1    = 10;  // satu desimal rata kanan
    private const X_DEC1_Z  = 11;
    private const X_DEC2    = 12;  // dua desimal rata kanan
    private const X_DEC2_Z  = 13;
    private const X_DATE    = 14;  // tanggal+jam rata kanan
    private const X_DATE_Z  = 15;

    /** Pemetaan tipe kolom -> pasangan indeks gaya [biasa, zebra]. */
    private const TYPE_XF = [
        'text'     => [self::X_TEXT,   self::X_TEXT_Z],
        'int'      => [self::X_INT,    self::X_INT_Z],
        'dec1'     => [self::X_DEC1,   self::X_DEC1_Z],
        'dec2'     => [self::X_DEC2,   self::X_DEC2_Z],
        'datetime' => [self::X_DATE,   self::X_DATE_Z],
    ];

    /** @var array<int, array{0:string, 1:array}> daftar [namaSheet, spec]. */
    private array $sheets = [];

    /* ======================================================================
     *  API PUBLIK
     * ==================================================================== */

    /**
     * Tambahkan satu lembar berisi satu tabel "laporan" yang sudah rapi:
     * judul + subjudul (digabung selebar tabel), blok statistik opsional,
     * kepala tabel berwarna, data zebra, panel beku, saringan otomatis,
     * lebar kolom otomatis, dan siap cetak landscape.
     *
     * @param string $sheetName nama lembar (maks 31 karakter)
     * @param array  $spec      lihat contoh di docblock kelas
     */
    public function addTable(string $sheetName, array $spec): void
    {
        // Karakter ini dilarang ada di nama lembar Excel.
        $sheetName = preg_replace('#[\[\]\*\?/\\:]#', ' ', $sheetName) ?? 'Sheet';
        if (strlen($sheetName) > 31) $sheetName = substr($sheetName, 0, 31);

        // Pastikan nama lembar unik (Excel menolak nama kembar).
        $used = array_column($this->sheets, 0);
        $base = $sheetName;
        for ($i = 2; in_array($sheetName, $used, true); $i++) {
            $sheetName = substr($base, 0, 28) . " $i";
        }

        $this->sheets[] = [$sheetName, $spec];
    }

    /** Bangun berkas .xlsx lengkap sebagai string biner. */
    public function build(): string
    {
        $zip = new ZipWriter();

        // ---- Berkas "manajemen" OOXML (wajib) ------------------------------
        $zip->add('[Content_Types].xml', self::XML . $this->contentTypesXml());
        $zip->add('_rels/.rels',         self::XML . self::rootRelsXml());

        // ---- Workbook + relasinya -------------------------------------------
        $zip->add('xl/workbook.xml',             self::XML . $this->workbookXml());
        $zip->add('xl/_rels/workbook.xml.rels',  self::XML . $this->workbookRelsXml());

        // ---- Gaya bersama ----------------------------------------------------
        $zip->add('xl/styles.xml', self::XML . self::stylesXml());

        // ---- Satu berkas XML per lembar ---------------------------------------
        $i = 1;
        foreach ($this->sheets as [$name, $spec]) {
            $first = ($i === 1);                 // lembar pertama yang terbuka
            $zip->add("xl/worksheets/sheet$i.xml", self::XML . $this->sheetXml($spec, $first));
            $i++;
        }
        return $zip->build();
    }

    /* ======================================================================
     *  BERKAS KECIL OOXML
     * ==================================================================== */

    /** Deklarasi XML standar untuk semua berkas di dalam arsip. */
    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";

    /** [Content_Types].xml — jenis berkas apa saja yang ada di arsip. */
    private function contentTypesXml(): string
    {
        $s  = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $n = count($this->sheets);
        for ($i = 1; $i <= $n; $i++) {
            $s .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml"'
                . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return $s . '</Types>';
    }

    /** _rels/.rels — arahkan pembaca ke workbook utama. */
    private static function rootRelsXml(): string
    {
        return '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"'
            . ' Target="xl/workbook.xml"/></Relationships>';
    }

    /** xl/workbook.xml — daftar lembar. */
    private function workbookXml(): string
    {
        $sheets = '';
        $i = 1;
        foreach ($this->sheets as [$name]) {
            $sheets .= '<sheet name="' . self::esc($name) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
            $i++;
        }
        return '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheets . '</sheets></workbook>';
    }

    /** xl/_rels/workbook.xml.rels — lembar-lembar + berkas gaya. */
    private function workbookRelsXml(): string
    {
        $n = count($this->sheets);
        $s = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        for ($i = 1; $i <= $n; $i++) {
            $s .= '<Relationship Id="rId' . $i . '"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                . ' Target="worksheets/sheet' . $i . '.xml"/>';
        }
        // Lembar-lembar memakai rId1..rIdN, gaya memakai rId berikutnya.
        $s .= '<Relationship Id="rId' . ($n + 1) . '"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"'
            . ' Target="styles.xml"/></Relationships>';
        return $s;
    }

    /* ======================================================================
     *  GAYA (styles.xml)
     * ==================================================================== */

    /**
     * Seluruh gaya dipusatkan di sini: font, isi (warna latar), garis sel,
     * format angka/tanggal, lalu kombinasi lengkapnya (cellXfs) yang
     * dirujuk sel lewat indeks X_* di atas.
     */
    private static function stylesXml(): string
    {
        // ---- Format angka kustom (id >= 164; id < 164 milik Excel) ----------
        // Excel menampilkan simbol desimal sesuai locale pengguna:
        // kode "0.0" tampil "12,4" pada Excel berbahasa Indonesia.
        $numFmts =
            '<numFmts count="3">'
            . '<numFmt numFmtId="164" formatCode="0.0"/>'
            . '<numFmt numFmtId="165" formatCode="0.00"/>'
            . '<numFmt numFmtId="166" formatCode="dd/mm/yyyy hh:mm"/>'
            . '</numFmts>';

        // ---- Font: 0 normal, 1 judul, 2 subjudul, 3 kepala tabel,
        //            4 label statistik (teal tua), 5 nilai statistik ---------
        $fonts =
            '<fonts count="6">'
            . '<font><sz val="11"/><color rgb="FF1A2230"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="15"/><color rgb="FF1A2230"/><name val="Calibri"/></font>'
            . '<font><i/><sz val="10"/><color rgb="FF64748B"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF0B5C73"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF1A2230"/><name val="Calibri"/></font>'
            . '</fonts>';

        // ---- Isi: 0-1 WAJIB persis begini (aturan Excel), 2 kepala tabel
        //            (teal senada aplikasi), 3 zebra lembut,
        //            4 pita lembut untuk baris judul lembar ---------------
        $fills =
            '<fills count="5">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0E7490"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEFF6F9"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDFF0F7"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>';

        // ---- Garis: 0 tanpa garis, 1 tipis abu di semua sisi ---------------
        $b =
            '<border><left style="thin"><color rgb="FFCBD5E1"/></left>'
            . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
            . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
            . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
            . '<diagonal/></border>';
        $borders = '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>' . $b . '</borders>';

        // ---- Kombinasi gaya (cellXfs) — urutan = indeks X_* ----------------
        // xfDasar: pembantu agar tiap baris tetap pendek dan mudah dibaca.
        $xf = fn (array $o) => '<xf numFmtId="' . ($o['n'] ?? 0) . '" fontId="' . ($o['f'] ?? 0)
            . '" fillId="' . ($o['fl'] ?? 0) . '" borderId="' . ($o['b'] ?? 0) . '"'
            . ' applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1" applyNumberFormat="1"'
            . '><alignment horizontal="' . ($o['h'] ?? 'left') . '" vertical="center" wrapText="0"/></xf>';

        $cellXfs =
            '<cellXfs count="16">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>'                                    // 0 bawaan
            . $xf(['f' => 1, 'fl' => 4])                                                                  // 1 judul (pita lembut)
            . $xf(['f' => 2])                                                                             // 2 subjudul
            . $xf(['f' => 4])                                                                             // 3 label statistik
            . $xf(['f' => 5])                                                                             // 4 nilai statistik
            . $xf(['f' => 3, 'fl' => 2, 'b' => 1, 'h' => 'center'])                                       // 5 kepala tabel
            . $xf(['b' => 1])                                                                             // 6 teks
            . $xf(['fl' => 3, 'b' => 1])                                                                  // 7 teks zebra
            . $xf(['n' => 1,  'b' => 1, 'h' => 'right'])                                                  // 8 bulatan
            . $xf(['n' => 1,  'fl' => 3, 'b' => 1, 'h' => 'right'])                                       // 9 bulatan zebra
            . $xf(['n' => 164, 'b' => 1, 'h' => 'right'])                                                 // 10 desimal-1
            . $xf(['n' => 164, 'fl' => 3, 'b' => 1, 'h' => 'right'])                                      // 11 desimal-1 zebra
            . $xf(['n' => 165, 'b' => 1, 'h' => 'right'])                                                 // 12 desimal-2
            . $xf(['n' => 165, 'fl' => 3, 'b' => 1, 'h' => 'right'])                                      // 13 desimal-2 zebra
            . $xf(['n' => 166, 'b' => 1, 'h' => 'right'])                                                 // 14 tanggal
            . $xf(['n' => 166, 'fl' => 3, 'b' => 1, 'h' => 'right'])                                      // 15 tanggal zebra
            . '</cellXfs>';

        return '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $numFmts . $fonts . $fills . $borders
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . $cellXfs
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    /* ======================================================================
     *  ISI LEMBAR (sheetN.xml)
     * ==================================================================== */

    /**
     * Susun XML satu lembar dari spec addTable().
     *
     * Tata letak baris:
     *   1  judul (digabung selebar tabel, huruf besar tebal)
     *   2  subjudul (abu miring, digabung juga)
     *   3  baris kosong pemisah tipis
     *   4+ blok statistik opsional [label | nilai] lalu baris kosong
     *   H  kepala tabel (teal, putih tebal)
     *   H+1.. baris data zebra
     */
    private function sheetXml(array $spec, bool $firstSheet): string
    {
        $headers = array_values($spec['headers'] ?? []);
        $types   = array_values($spec['types'] ?? []);
        $rows    = $spec['rows'] ?? [];
        $stats   = $spec['stats'] ?? [];
        $nCols   = max(1, count($headers));
        $lastCol = self::colLetter($nCols - 1);

        $sheetData = '';   // isi <sheetData>
        $merges    = [];  // daftar rentang penggabungan sel
        $widths    = array_fill(0, $nCols, 0);   // lebar kolom otomatis

        // ---- 1. Judul + subjudul --------------------------------------------
        $r = 1;
        if (!empty($spec['title'])) {
            $sheetData .= '<row r="1" ht="26" customHeight="1">'
                . self::cell(0, 1, self::X_TITLE, (string)$spec['title']) . '</row>';
            if ($nCols > 1) $merges[] = "A1:{$lastCol}1";
            $r = 2;
        }
        if (!empty($spec['subtitle'])) {
            $sheetData .= '<row r="' . $r . '" ht="15" customHeight="1">'
                . self::cell(0, $r, self::X_SUB, (string)$spec['subtitle']) . '</row>';
            if ($nCols > 1) $merges[] = "A{$r}:{$lastCol}{$r}";
            $r++;
        }
        // Baris kosong pemisah tipis.
        $sheetData .= '<row r="' . $r . '" ht="7" customHeight="1"/>';
        $r++;

        // ---- 2. Blok statistik opsional (label | nilai) -----------------------
        foreach ($stats as $stat) {
            [$label, $nilai] = [ (string)($stat[0] ?? ''), (string)($stat[1] ?? '') ];
            $sheetData .= '<row r="' . $r . '" ht="17" customHeight="1">'
                . self::cell(0, $r, self::X_STAT_L, $label)
                . self::cell(1, $r, self::X_STAT_V, $nilai)
                . '</row>';
            // Lebar kolom A ikut memperhitungkan label terpanjang.
            $widths[0] = max($widths[0], self::dispLen($label));
            $r++;
        }
        if ($stats) {
            $sheetData .= '<row r="' . $r . '" ht="7" customHeight="1"/>';
            $r++;
        }

        // ---- 3. Kepala tabel ---------------------------------------------------
        $headerRow = $r;
        $head = '';
        foreach ($headers as $c => $h) {
            $head .= self::cell($c, $headerRow, self::X_HEAD, (string)$h);
            $widths[$c] = max($widths[$c], self::dispLen((string)$h));
        }
        $sheetData .= '<row r="' . $headerRow . '" ht="21" customHeight="1">' . $head . '</row>';
        $r++;

        // ---- 4. Baris data (zebra + tipe kolom) -------------------------------
        $lastDataRow = $headerRow;
        foreach ($rows as $idx => $row) {
            $zebra = ($idx % 2 === 1);                  // selang-seling
            $cells = '';
            foreach ($headers as $c => $_) {
                $type = $types[$c] ?? 'text';
                $val  = $row[$c] ?? null;
                [$xfNormal, $xfZebra] = self::TYPE_XF[$type] ?? self::TYPE_XF['text'];
                $cells .= self::typedCell($c, $r, $zebra ? $xfZebra : $xfNormal, $type, $val);
                // Perkiraan lebar tampilan untuk pengaturan lebar kolom.
                $widths[$c] = max($widths[$c], self::dispLen($val, $type));
            }
            $sheetData .= '<row r="' . $r . '">' . $cells . '</row>';
            $lastDataRow = $r;
            $r++;
        }

        // ---- 5. Elemen lembar (urutan sesuai skema OOXML!) --------------------
        $dim  = 'A1:' . $lastCol . max($r - 1, 1);

        // Panel beku: baris di atas data tetap terlihat saat menggulir.
        $views = '<sheetViews><sheetView workbookViewId="0"'
            . ($firstSheet ? ' tabSelected="1"' : '')
            . '><pane ySplit="' . $headerRow . '" topLeftCell="A' . ($headerRow + 1)
            . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';

        // Lebar kolom: panjang teks terpanjang + jarak napas, dibatasi 9..46.
        $cols = '<cols>';
        foreach ($widths as $c => $w) {
            $width = min(46, max(9, $w + 3));
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $width . '" customWidth="1"/>';
        }
        $cols .= '</cols>';

        // Saringan otomatis pada rentang kepala tabel.
        $autoFilter = '<autoFilter ref="A' . $headerRow . ':' . $lastCol . $lastDataRow . '"/>';

        // Penggabungan judul/subjudul.
        $mergeXml = $merges
            ? '<mergeCells count="' . count($merges) . '">'
                . implode('', array_map(fn ($m) => '<mergeCell ref="' . $m . '"/>', $merges))
                . '</mergeCells>'
            : '';

        // Siap cetak: A4 landscape, dipaksa muat selebar satu halaman.
        $print = '<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
            . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>';

        return '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<dimension ref="' . $dim . '"/>'
            . $views
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . $cols
            . '<sheetData>' . $sheetData . '</sheetData>'
            . $autoFilter
            . $mergeXml
            . $print
            . '</worksheet>';
    }

    /* ======================================================================
     *  ALAT BANTU SEL
     * ==================================================================== */

    /** Satu sel teks (inline string). */
    private static function cell(int $col, int $row, int $style, string $text): string
    {
        return '<c r="' . self::colLetter($col) . $row . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
            . self::esc($text) . '</t></is></c>';
    }

    /**
     * Satu sel sesuai tipe kolom: angka murni, serial tanggal, atau teks.
     * Nilai null tetap menghasilkan sel bergaya (agar garis/zebra rapi).
     */
    private static function typedCell(int $col, int $row, int $style, string $type, mixed $val): string
    {
        $ref = self::colLetter($col) . $row;

        if ($val === null || $val === '') {
            return '<c r="' . $ref . '" s="' . $style . '"/>';
        }
        if ($type === 'datetime') {
            return '<c r="' . $ref . '" s="' . $style . '"><v>'
                . self::numXml(self::excelDate((int)$val)) . '</v></c>';
        }
        if ($type === 'int') {
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . (int)$val . '</v></c>';
        }
        if ($type === 'dec1' || $type === 'dec2') {
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . self::numXml((float)$val) . '</v></c>';
        }
        return self::cell($col, $row, $style, (string)$val);
    }

    /**
     * Serial tanggal Excel (hari sejak 30-12-1899).
     * Offset date('Z') menyesuaikan ke waktu dinding zona aplikasi
     * (Asia/Jakarta) sehingga jam yang tampil di Excel = jam setempat.
     */
    public static function excelDate(int $ts): float
    {
        return round(($ts + (int)date('Z', $ts)) / 86400 + 25569, 6);
    }

    /** Angka ke teks XML tanpa nol buntut: 12.40 -> "12.4", 8 -> "8". */
    private static function numXml(float $v): string
    {
        $s = sprintf('%.4F', $v);
        $s = rtrim(rtrim($s, '0'), '.');
        return $s === '-0' ? '0' : $s;
    }

    /**
     * Perkiraan panjang TAMPILAN satu nilai (untuk lebar kolom otomatis).
     * Tanggal selalu 16 karakter ("dd/mm/yyyy hh:mm").
     */
    private static function dispLen(mixed $val, string $type = 'text'): int
    {
        if ($val === null || $val === '') return 0;
        if ($type === 'datetime') return 16;
        return strlen((string)$val);
    }

    /** Escape teks untuk XML + buang karakter kontrol yang tidak sah. */
    private static function esc(string $s): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? $s;
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Nomor kolom (0,1,2...) jadi huruf Excel (A,B,...,Z,AA,AB,...). */
    private static function colLetter(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }
}
