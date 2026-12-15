<?php
/**
 * ============================================================================
 *  PENULIS PDF — app/Lib/PdfWriter.php
 * ============================================================================
 *  Membangkitkan dokumen PDF SIAP CETAK dari PHP MURNI — tanpa pustaka
 *  luar (tanpa dompdf/TCPDF) dan tanpa ekstensi khusus.
 *
 *  APA ITU BERKAS PDF?
 *  PDF adalah daftar OBJEK berbentuk teks yang saling merujuk:
 *
 *      1 0 obj  << /Type /Catalog >>     katalog dokumen
 *      2 0 obj  << /Type /Pages >>      pohon halaman
 *      3 0 obj  << /Type /Font ... >>   fon Helvetica (fon inti — tidak
 *      4 0 obj  ...                      perlu disematkan ke berkas)
 *      5..     halaman + isi (stream)   perintah gambar per halaman
 *      xref                            tabel offset tiap objek
 *      trailer + startxref + %%EOF     penutup
 *
 *  Isi halaman ("content stream") memakai operator PDF:
 *      rg/RG  set warna isian/garis   |  re   kotak persegi
 *      f/S    isi / garis saja        |  BT..ET  blok teks
 *      /F1 9 Tf  pilih fon & ukuran   |  x y Td  posisi   |  (teks) Tj  cetak
 *
 *  Fon inti Helvetica memakai pengodean WinAnsi (CP1252) — cukup untuk
 *  bahasa Indonesia; teks di-escape dan dikonversi dari UTF-8 lebih dulu.
 *
 *  FITUR TAMPILAN yang disediakan (dipakai laporan riwayat):
 *    - pita judul berwarna di setiap halaman + subjudul filter,
 *    - baris kotak statistik (label kecil + angka besar),
 *    - tabel dengan kepala berwarna, zebra, garis, perataan kolom,
 *      PEWARNAAN NILAI sesuai status (hijau/kuning/merah),
 *    - pindah halaman otomatis + kepala tabel digambar ulang,
 *    - footer: garis, keterangan, dan "Halaman X dari N".
 * ============================================================================
 */

namespace App\Lib;

class PdfWriter
{
    /* ---- Ukuran kertas & margin (poin; 1 pt = 1/72 inci) ------------------ */

    /** A4 diputar mendatar (landscape) — tabel telemetri berkolom banyak. */
    public const PAGE_W = 841.89;
    public const PAGE_H = 595.28;

    /** Margin kiri/kanan dan ruang minimum bawah (sebelum footer). */
    private const M = 40;

    /** Tinggi pita judul di bagian atas setiap halaman. */
    private const BAND_H = 62;

    /** Palet warna RGB 0-255 — meniru token style.css agar seragam. */
    private array $col = [
        'accent' => [14, 116, 144],    // teal utama (--accent)
        'ink'    => [26, 34, 48],      // teks utama (--ink)
        'muted'  => [100, 116, 139],   // teks sekunder (--muted)
        'line'   => [203, 213, 225],   // garis tabel (--line-strong)
        'zebra'  => [241, 247, 250],   // latar baris selang-seling
        'white'  => [255, 255, 255],
        'ok'     => [23, 138, 67],     // hijau status normal
        'warn'   => [180, 83, 9],      // kuning status waspada
        'bad'    => [192, 57, 43],     // merah status bahaya
    ];

    /** @var string[] satu elemen = kumpulan operator PDF satu halaman. */
    private array $pages = [];

    /** Judul besar di pita atas (setiap halaman). */
    private string $title;

    /** Subjudul di bawah judul (mis. rentang filter laporan). */
    private string $subtitle;

    /** Teks kaki halaman kiri (mis. nama aplikasi). */
    private string $footer;

    /* ======================================================================
     *  KONSTRUKSI HALAMAN
     * ==================================================================== */

    public function __construct(string $title, string $subtitle = '', string $footer = 'Pantau Sepeda Listrik')
    {
        $this->title    = $title;
        $this->subtitle = $subtitle;
        $this->footer   = $footer;
        $this->startPage();
    }

    /** Mulai halaman baru: alokasikan slot + gambar pita judul. */
    private function startPage(): void
    {
        $this->pages[] = '';
        $top = self::PAGE_H;

        // Pita teal selebar halaman.
        $this->rect(0, $top - self::BAND_H, self::PAGE_W, self::BAND_H, 'accent');

        // Judul putih tebal di kiri pita.
        $this->text($this->title, self::M, $top - 27, ['font' => 'B', 'size' => 15, 'color' => 'white']);

        // Subjudul (konteks filter) di kiri bawah pita.
        if ($this->subtitle !== '') {
            $this->text($this->subtitle, self::M, $top - 46, ['size' => 8.5, 'color' => 'white']);
        }

        // Kursor isi mulai di bawah pita.
        $this->y = $top - self::BAND_H - 24;
    }

    /** Tambahkan operator ke halaman aktif. */
    private function op(string $s): void
    {
        $this->pages[count($this->pages) - 1] .= $s . "\n";
    }

    /** Pindah halaman bila ruang tersisa < $butuh (dipakai sebelum menggambar blok). */
    private function ensureSpace(float $butuh): void
    {
        if ($this->y - $butuh < self::M + 34) $this->startPage();
    }

    /* ======================================================================
     *  BLOK LAPORAN
     * ==================================================================== */

    /** Satu baris keterangan kecil abu-abu. */
    public function info(string $s): void
    {
        $this->ensureSpace(16);
        $this->text($s, self::M, $this->y - 9, ['size' => 8.5, 'color' => 'muted']);
        $this->y -= 15;
    }

    /** Judul bagian (mis. "Ringkasan per Unit"). */
    public function heading(string $s): void
    {
        // Cadangkan ruang untuk judul + kepala tabel + beberapa baris:
        // mencegah judul "yatim" sendirian di dasar halaman sementara
        // tabelnya pindah ke halaman berikutnya.
        $this->ensureSpace(96);
        $this->text($s, self::M, $this->y - 11, ['font' => 'B', 'size' => 11.5]);
        $this->y -= 22;
    }

    /**
     * Baris KOTAK STATISTIK: satu kotak per pasangan [label, nilai].
     * Semua kotak sejajar dalam satu baris selebar halaman.
     *
     * @param array<array{0:string,1:string}> $boxes mis. [['Total catatan','3512'], ...]
     */
    public function stats(array $boxes): void
    {
        $n = count($boxes);
        if ($n === 0) return;
        $this->ensureSpace(52);

        $gap = 8;
        $h   = 44;
        $bw  = (self::PAGE_W - 2 * self::M - ($n - 1) * $gap) / $n;
        $x   = self::M;
        foreach ($boxes as [$label, $nilai]) {
            // Kartu putih dengan garis tipis.
            $this->rect($x, $this->y - $h, $bw, $h, 'white', true, 'line');
            $this->text($this->fitText($label, $bw - 14, 'R', 7), $x + 8, $this->y - 15,
                ['size' => 7, 'color' => 'muted']);
            $this->text($this->fitText($nilai, $bw - 14, 'B', 12.5), $x + 8, $this->y - 35,
                ['font' => 'B', 'size' => 12.5]);
            $x += $bw + $gap;
        }
        $this->y -= $h + 8;
    }

    /**
     * TABEL dengan kepala berwarna, zebra, dan perataan kolom.
     *
     * Lebar kolom dihitung dari ISI DATA (bukan dari label kepala) lalu
     * diskalakan memenuhi lebar halaman — dengan begitu nama unit yang
     * panjang tidak terpotong. Label kepala yang lebih lebar dari kolomnya
     * otomatis dilipat menjadi dua baris (mis. "Tegangan" / "rata-rata (V)").
     *
     * @param array        $headers judul kolom
     * @param array<array> $rows    baris data; satu sel boleh berupa string
     *                              atau ['t' => teks, 'c' => 'ok'|'warn'|'bad']
     *                              untuk memberi warna status pada nilai.
     * @param array{aligns?:list<string>} $opts 'aligns': 'L' atau 'R' per kolom
     */
    public function table(array $headers, array $rows, array $opts = []): void
    {
        $n = count($headers);
        if ($n === 0) return;
        $aligns = array_pad($opts['aligns'] ?? [], $n, 'L');

        $fs    = 8.4;    // ukuran fon isi & kepala
        $rowH  = 15.5;   // tinggi satu baris data
        $cw    = self::PAGE_W - 2 * self::M;

        // ---- Lebar kolom dari ISI DATA (+ jarak napas) ---------------------
        $w = [];
        for ($c = 0; $c < $n; $c++) {
            $m = 40;   // lebar minimum kolom
            foreach ($rows as $row) {
                $m = max($m, $this->textWidth(self::cellText($row, $c), 'R', $fs) + 12);
            }
            $w[] = $m;
        }
        // Skalakan proporsional agar TEPAT memenuhi lebar halaman
        // (diperkecil bila sempit, diperbesar bika longgar).
        $scale = $cw / array_sum($w);
        $w = array_map(fn ($x) => $x * $scale, $w);

        // Tepi kiri setiap kolom (kumulatif).
        $x = array_fill(0, $n, self::M);
        for ($c = 1; $c < $n; $c++) $x[$c] = $x[$c - 1] + $w[$c - 1];

        // ---- Kepala tabel: lipat dua baris bila label terlalu panjang -------
        $lines = [];
        $wrap  = false;
        foreach ($headers as $c => $h) {
            $l = $this->splitHeader((string)$h, $w[$c] - 8, $fs);
            if (count($l) > 1) $wrap = true;
            $lines[] = $l;
        }
        $headH = $wrap ? 27 : 20;   // baris kepala lebih tinggi bila ada yang lipat

        // ---- Penggambar kepala tabel (dipanggil ulang setiap pindah halaman) --
        $drawHead = function () use ($lines, $aligns, $w, $x, $n, $fs, $headH): void {
            $top = $this->y;
            $this->rect(self::M, $top - $headH, self::PAGE_W - 2 * self::M, $headH, 'accent');
            foreach ($lines as $c => $ls) {
                $kanan = $aligns[$c] === 'R';
                $tx = $kanan ? $x[$c] + $w[$c] - 6 : $x[$c] + 6;
                foreach ($ls as $i => $teks) {
                    // Posisi vertikal: satu baris = tengah; dua baris = berurutan ke bawah.
                    $dy = count($ls) === 1 ? $headH / 2 - 3 : 9.5 + $i * 9.6;
                    $this->text($teks, $tx, $top - $dy,
                        ['font' => 'B', 'size' => $fs, 'color' => 'white', 'align' => $kanan ? 'R' : 'L']);
                }
            }
            $this->y = $top - $headH;
        };

        $this->ensureSpace($headH + 3 * $rowH);
        $drawHead();
        $segTop = $this->y + $headH;   // tepi atas segmen tabel di halaman ini

        // ---- Baris data -------------------------------------------------------
        $i = 0;
        foreach ($rows as $row) {
            // Pindah halaman? Tutup segmen lama dulu, lalu kepala baru.
            if ($this->y - $rowH < self::M + 34) {
                $this->closeTableSegment($segTop, $x, $w, $n);
                $this->startPage();
                $drawHead();
                $segTop = $this->y + $headH;
            }
            // Zebra: baris ganjil diberi latar lembut.
            if ($i % 2 === 1) {
                $this->rect(self::M, $this->y - $rowH, self::PAGE_W - 2 * self::M, $rowH, 'zebra');
            }
            foreach ($headers as $c => $_) {
                $t   = self::cellText($row, $c);
                $col = self::cellColor($row, $c);   // null = warna teks biasa
                $kanan = $aligns[$c] === 'R';
                $tx  = $kanan ? $x[$c] + $w[$c] - 6 : $x[$c] + 6;
                $fit = $this->fitText($t, $w[$c] - 12, 'R', $fs);
                $this->drawText($fit, $tx, $this->y - 11,
                    ['size' => $fs, 'color' => $col, 'align' => $kanan ? 'R' : 'L']);
            }
            $this->y -= $rowH;
            $i++;
        }

        // Tabel kosong -> satu baris pesan di tengah.
        if (!$rows) {
            $this->rect(self::M, $this->y - $rowH, self::PAGE_W - 2 * self::M, $rowH, 'zebra');
            $this->text('Tidak ada data pada rentang ini', self::PAGE_W / 2, $this->y - 11,
                ['size' => $fs, 'color' => 'muted', 'align' => 'C']);
            $this->y -= $rowH;
        }

        $this->closeTableSegment($segTop, $x, $w, $n);
        $this->y -= 10;   // jarak setelah tabel
    }

    /** Garis penutup + pemisah kolom + bingkai luar satu segmen tabel. */
    private function closeTableSegment(float $top, array $x, array $w, int $n): void
    {
        $bottom = $this->y;
        $this->line(self::M, $bottom, self::PAGE_W - self::M, $bottom);
        for ($c = 0; $c <= $n; $c++) {
            $vx = $c < $n ? $x[$c] : $x[$n - 1] + $w[$n - 1];
            $this->line($vx, $top, $vx, $bottom);
        }
    }

    /**
     * Bagi satu label kepala kolom menjadi maksimal DUA baris yang sama-sama
     * muat di lebar kolom: pilih titik potong kata yang membuat kedua baris
     * paling seimbang. Bila tidak ada potongan yang muat, kembalikan satu
     * baris yang dipotong elipsis.
     *
     * @return list<string> satu atau dua baris label
     */
    private function splitHeader(string $h, float $maxW, float $fs): array
    {
        if ($this->textWidth($h, 'B', $fs) <= $maxW) return [$h];

        $words = explode(' ', $h);
        $best  = null;
        $bestM = PHP_FLOAT_MAX;
        for ($k = 1; $k < count($words); $k++) {
            $a = implode(' ', array_slice($words, 0, $k));
            $b = implode(' ', array_slice($words, $k));
            $wa = $this->textWidth($a, 'B', $fs);
            $wb = $this->textWidth($b, 'B', $fs);
            if ($wa <= $maxW && $wb <= $maxW && max($wa, $wb) < $bestM) {
                $bestM = max($wa, $wb);
                $best  = [$a, $b];
            }
        }
        return $best ?? [$this->fitText($h, $maxW, 'B', $fs)];
    }

    /* ======================================================================
     *  PRIMITIF GAMBAR
     * ==================================================================== */

    /** Posisi vertikal kursor gambar berjalan (dari atas ke bawah). */
    private float $y = 0;

    /**
     * Cetak teks UTF-8. Opsi: font 'R'|'B', size, color (kunci palet atau
     * array [r,g,b]), align 'L'|'R'|'C'.
     */
    private function text(string $s, float $x, float $y, array $o = []): void
    {
        $this->drawText(self::toCp1252($s), $x, $y, $o);
    }

    /** Cetak teks yang SUDAH ber-CP1252 (dipakai jalur cepat tabel). */
    private function drawText(string $cp, float $x, float $y, array $o = []): void
    {
        $font = ($o['font'] ?? 'R') === 'B' ? '/F2' : '/F1';
        $size = $o['size'] ?? 9;
        $col  = $this->rgb($o['color'] ?? 'ink');
        $esc  = self::pdfEscape($cp);

        // Perataan: geser titik awal sesuai lebar teks (perkiraan lebar byte).
        $align = $o['align'] ?? 'L';
        if ($align !== 'L') {
            $wd = $this->textWidth($cp, $o['font'] ?? 'R', $size);
            $x  = $align === 'R' ? $x - $wd : $x - $wd / 2;
        }

        $this->op(sprintf(
            '%.3F %.3F %.3F rg BT %s %.2F Tf %.2F %.2F Td (%s) Tj ET',
            $col[0], $col[1], $col[2], $font, $size, $x, $y, $esc
        ));
    }

    /** Kotak persegi: isi warna solid dan/atau garis tepi. */
    private function rect(float $x, float $y, float $w, float $h, string|array $fill,
                          bool $stroke = false, string $strokeColor = 'line'): void
    {
        $ops = '';
        $mode = '';
        if ($fill !== '') {
            $c = $this->rgb($fill);
            $ops .= sprintf('%.3F %.3F %.3F rg ', $c[0], $c[1], $c[2]);
            $mode = 'f';
        }
        if ($stroke) {
            $c = $this->rgb($strokeColor);
            $ops .= sprintf('0.6 w %.3F %.3F %.3F RG ', $c[0], $c[1], $c[2]);
            $mode = $fill !== '' ? 'B' : 'S';   // B = isi + garis sekaligus
        }
        $this->op($ops . sprintf('%.2F %.2F %.2F %.2F re %s', $x, $y, $w, $h, $mode));
    }

    /** Garis lurus tipis. */
    private function line(float $x1, float $y1, float $x2, float $y2, string $color = 'line', float $lw = 0.6): void
    {
        $c = $this->rgb($color);
        $this->op(sprintf('%.2F w %.3F %.3F %.3F RG %.2F %.2F m %.2F %.2F l S',
            $lw, $c[0], $c[1], $c[2], $x1, $y1, $x2, $y2));
    }

    /** Normalisasi input warna -> [r,g,b] 0-1 (kunci palet atau array mentah). */
    private function rgb(string|array|null $c): array
    {
        $v = is_string($c) ? ($this->col[$c] ?? $this->col['ink']) : ($c ?? $this->col['ink']);
        return [$v[0] / 255, $v[1] / 255, $v[2] / 255];
    }

    /* ======================================================================
     *  PENGUKURAN & TEKS
     * ==================================================================== */

    /**
     * Perkiraan lebar teks (poin). Fon inti Helvetica tidak punya tabel
     * lebar yang dijamin seragam di semua pembaca PDF, jadi dipakai kelas
     * lebar per karakter (sempit/normal/lebar) — cukup akurat untuk
     * mengatur lebar kolom dan memotong teks yang kepanjangan.
     * Berbasis BYTE sehingga aman untuk teks CP1252.
     */
    public function textWidth(string $s, string $font = 'R', float $size = 9): float
    {
        $w = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) $w += self::charW($s[$i]);
        return $w / 1000 * $size * ($font === 'B' ? 1.08 : 1.0);
    }

    /** Lebar satu karakter dalam satuan 1/1000 em. */
    private static function charW(string $ch): int
    {
        if (str_contains(" .,:;'`iljt|!()[]{}/", $ch)) return 300;   // sempit
        if (str_contains('mwMW@', $ch))            return 900;   // lebar
        if (ctype_digit($ch) || ($ch >= 'A' && $ch <= 'Z')) return 650;
        return 520;                                                 // sisanya
    }

    /**
     * Potong teks (sudah CP1252) agar muat lebar maksimum, berakhiran elipsis.
     * Dilakukan SEBELUM escape karena karakter escape memanjangkan teks.
     */
    public function fitText(string $s, float $maxW, string $font = 'R', float $size = 9): string
    {
        $s   = self::toCp1252($s);
        $ell = "\x85";   // tanda elipsis pada pengodean CP1252
        if ($this->textWidth($s, $font, $size) <= $maxW) return $s;
        while ($s !== '' && $this->textWidth($s . $ell, $font, $size) > $maxW) {
            $s = substr($s, 0, -1);
        }
        return $s . $ell;
    }

    /** Escape karakter khusus PDF: kurung dan backslash. */
    private static function pdfEscape(string $cp): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $cp);
    }

    /**
     * UTF-8 -> CP1252 (pengodean fon inti PDF).
     *
     * IDEMPOTEN: bila string sudah bukan UTF-8 yang sah (mis. sudah CP1252
     * hasil fitText()), ia dikembalikan apa adanya. Ini mencegah konversi
     * ganda yang membuat karakter seperti ° hilang ketika hasil fitText()
     * dicetak ulang lewat text().
     */
    private static function toCp1252(string $s): string
    {
        // Bukan UTF-8 yang sah -> anggap sudah CP1252; jangan disentuh.
        if (!preg_match('//u', $s)) return $s;

        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'CP1252//TRANSLIT', $s);
            if ($t !== false) return $t;
            $t = @iconv('UTF-8', 'CP1252//IGNORE', $s);
            if ($t !== false) return $t;
        }
        $s = strtr($s, [
            '–' => '-', '—' => '-', '‘' => "'", '’' => "'",
            '“' => '"', '”' => '"', '…' => '...', '±' => "\xB1",
            '×' => "\xD7", '·' => "\xB7", '°' => "\xB0",
        ]);
        return preg_replace('/[^\x20-\x7E\xA0-\xFF]/', '?', $s) ?? $s;
    }

    /** Ambil teks sel tabel (sel boleh string atau array ['t'=>..,'c'=>..]). */
    private static function cellText(array $row, int $c): string
    {
        $v = $row[$c] ?? '';
        return is_array($v) ? (string)($v['t'] ?? '') : (string)$v;
    }

    /** Ambil kunci warna sel tabel (null bila sel tidak berwarna). */
    private static function cellColor(array $row, int $c): ?string
    {
        $v = $row[$c] ?? '';
        return is_array($v) ? ($v['c'] ?? null) : null;
    }

    /* ======================================================================
     *  PERAKITAN BERKAS
     * ==================================================================== */

    /** Bangun seluruh dokumen PDF sebagai string biner. */
    public function build(): string
    {
        $n = count($this->pages);

        // ---- Footer tiap halaman (baru diketahui totalnya di sini) ----------
        $kiri = self::pdfEscape(self::toCp1252(
            $this->footer . ' · dicetak ' . date('d/m/Y H:i')
        ));
        foreach ($this->pages as $i => $ops) {
            $hal = 'Halaman ' . ($i + 1) . ' dari ' . $n;
            // Teks kanan harus BERAKHIR tepat di margin kanan: geser titik
            // awal ke kiri sebesar lebar teksnya (perataan kanan manual).
            $halX = self::PAGE_W - self::M
                  - $this->textWidth(self::toCp1252($hal), 'R', 7.5);
            $muted = $this->rgb('muted');
            $this->pages[$i] .= sprintf(
                "0.6 w %.3F %.3F %.3F RG %.2F %.2F m %.2F %.2F l S\n" .
                '%.3F %.3F %.3F rg BT /F1 7.5 Tf %.2F %.2F Td (%s) Tj ET' . "\n" .
                '%.3F %.3F %.3F rg BT /F1 7.5 Tf %.2F %.2F Td (%s) Tj ET' . "\n",
                $muted[0], $muted[1], $muted[2],
                self::M, 27, self::PAGE_W - self::M, 27,
                $muted[0], $muted[1], $muted[2], self::M, 15.5, $kiri,
                $muted[0], $muted[1], $muted[2], $halX, 15.5, $hal
            );
        }

        // ---- Penomoran objek -------------------------------------------------
        // 1 katalog, 2 pohon halaman, 3-4 fon, lalu per halaman: objek halaman
        // (ganjil) + objek isi (genap). Contoh halaman ke-1 -> objek 5 & 6.
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        for ($i = 0; $i < $n; $i++) $kids[] = (5 + 2 * $i) . ' 0 R';
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        for ($i = 0; $i < $n; $i++) {
            $objs[5 + 2 * $i] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '
                . self::PAGE_W . ' ' . self::PAGE_H . ']'
                . ' /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >>'
                . ' /Contents ' . (6 + 2 * $i) . ' 0 R >>';
            $stream = $this->pages[$i];
            $objs[6 + 2 * $i] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }

        // ---- Rakit berkas + tabel xref ----------------------------------------
        $pdf  = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";   // baris biner penanda isi byte >127
        $xref = [];
        foreach ($objs as $id => $body) {
            $xref[$id] = strlen($pdf);              // posisi byte objek ini
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        $start = strlen($pdf);
        $size  = count($objs) + 1;
        $pdf  .= "xref\n0 $size\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $xref[$i]);
        }
        $pdf .= "trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$start\n%%EOF";
        return $pdf;
    }
}
