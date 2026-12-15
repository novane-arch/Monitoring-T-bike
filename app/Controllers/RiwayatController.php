<?php
/**
 * ============================================================================
 *  CONTROLLER RIWAYAT & LAPORAN — app/Controllers/RiwayatController.php
 * ============================================================================
 *  CONTOH NYATA "menambah halaman baru" pada framework (panduan lengkap
 *  ada di README bagian 7). Tiga rute dilayani di sini:
 *
 *      GET /riwayat          index()   halaman HTML (filter + tabel + tombol)
 *      GET /api/riwayat      data()    data tabel + ringkasan (untuk JS)
 *      GET /riwayat/export   export()  UNDUHAN laporan: XLSX / CSV / PDF
 *
 *  PEMBAGIAN TUGAS (prinsip framework):
 *    - query SQL         -> App\Models\Telemetry (bukan di sini)
 *    - ambang status     -> App\Services\TelemetryService (satu sumber kebenaran)
 *    - pembentukan berkas-> App\Lib\{XlsxWriter, CsvWriter, PdfWriter}
 *    - controller (sini) -> mengatur alur + memformat angka gaya Indonesia
 *
 *  RENTANG EXPORT: baris mengikuti filter yang sedang aktif di halaman
 *  (?unit=&from=&to=) — tombol unduh di halaman otomatis membawa filter itu.
 * ============================================================================
 */

namespace App\Controllers;

use App\Lib\CsvWriter;
use App\Lib\PdfWriter;
use App\Lib\XlsxWriter;
use App\Models\Telemetry;
use App\Models\Unit;
use App\Services\TelemetryService;
use Core\App;
use Core\Controller;
use Core\Request;
use Core\Response;

class RiwayatController extends Controller
{
    /** Baris per halaman pada tabel web (bawaan). */
    private const PER_PAGE = 25;

    /**
     * Batas baris pada PDF — berkas dengan ribuan baris menjadi ratusan
     * halaman; Excel/CSV lebih tepat untuk data lengkap (ada catatannya
     * otomatis di bagian bawah PDF bila terpotong).
     */
    private const MAX_PDF_ROWS = 1000;

    /**
     * Definisi kolom TABEL RIWAYAT — dipakai bersama CSV, XLSX, dan PDF
     * sehingga ketiga format selalu konsisten.
     * Tiap kolom: [judul, tipe XLSX, perataan PDF ('L' kiri / 'R' kanan)].
     */
    private const COLS = [
        ['Waktu',            'datetime', 'L'],
        ['Unit',             'text',     'L'],
        ['Tegangan (V)',     'dec1',     'R'],
        ['Arus (A)',         'dec1',     'R'],
        ['Daya (W)',         'dec1',     'R'],
        ['SoC (%)',          'dec1',     'R'],
        ['Suhu (°C)',        'dec1',     'R'],
        ['Indeks Kesehatan', 'dec1',     'R'],
    ];

    /** Definisi kolom TABEL RINGKASAN PER UNIT (XLSX lembar 2 + PDF). */
    private const COLS_UNIT = [
        ['Unit',                   'text',     'L'],
        ['Plat',                   'text',     'L'],
        ['Catatan',                'int',      'R'],
        ['Tegangan rata-rata (V)', 'dec1',     'R'],
        ['Arus maks (A)',          'dec1',     'R'],
        ['Daya rata-rata (W)',     'dec1',     'R'],
        ['SoC rata-rata (%)',      'dec1',     'R'],
        ['Suhu rata-rata (°C)',    'dec1',     'R'],
        ['Suhu maks (°C)',         'dec1',     'R'],
        ['Indeks Kesehatan',       'dec1',     'R'],
        ['Titik terakhir',         'datetime', 'L'],
    ];

    /**
     * Label kolom ringkasan versi PDF — lebih ringkas daripada COLS_UNIT
     * agar 11 kolom tetap rapi di halaman landscape (label panjang otomatis
     * dilipat dua baris oleh PdfWriter, label ringkas menghindari lipatan
     * yang terpotong). XLSX & CSV tetap memakai label lengkap.
     */
    private const PDF_HEADS_UNIT = [
        'Unit', 'Plat', 'Catatan', 'Tegangan (V)', 'Arus maks (A)', 'Daya (W)',
        'SoC (%)', 'Suhu rata (°C)', 'Suhu maks (°C)', 'Indeks Kesehatan', 'Titik terakhir',
    ];

    /* ======================================================================
     *  1. HALAMAN WEB — GET /riwayat
     * ==================================================================== */

    /**
     * Server hanya merender KERANGKA halaman: daftar unit untuk dropdown
     * dan filter bawaan (7 hari terakhir). Isi tabel & kartu statistik
     * diambil assets/js/riwayat.js dari /api/riwayat.
     */
    public function index(Request $request): string
    {
        // Filter bawaan saat halaman pertama kali dibuka: 7 hari terakhir.
        $filters = Telemetry::filters([
            'from' => date('Y-m-d', strtotime('-6 days')),
            'to'   => date('Y-m-d'),
        ]);

        return $this->view('riwayat', [
            'appName'   => App::config('name', 'Aplikasi'),
            'pageTitle' => 'Riwayat & Laporan — ' . App::config('name', 'Aplikasi'),
            'units'     => Unit::all(),       // pilihan dropdown filter unit
            'filters'   => $filters,          // nilai awal input tanggal
        ]);
    }

    /* ======================================================================
     *  2. DATA JSON — GET /api/riwayat
     * ==================================================================== */

    /**
     * Satu permintaan = satu halaman tabel + ringkasan lengkap:
     *   ?unit=4&from=2026-11-10&to=2026-11-17&page=2&per=50
     */
    public function data(Request $request): Response
    {
        $filters = Telemetry::filters($request->queryAll());
        $result  = Telemetry::search(
            $filters,
            (int)$request->query('page', 1),
            (int)$request->query('per', self::PER_PAGE)
        );

        return Response::json([
            // Filter yang benar-benar dipakai (setelah validasi) — dikirim
            // balik agar antarmuka selalu tahu kondisi server.
            'filters'    => [
                'unit' => $filters['unit'],
                'from' => $filters['from_s'],
                'to'   => $filters['to_s'],
            ],
            'total'      => $result['total'],      // jumlah baris sesuai filter
            'page'       => $result['page'],       // halaman aktif (sudah dikoreksi)
            'pages'      => $result['pages'],      // jumlah halaman
            'per_page'   => $result['per_page'],
            'rows'       => $result['rows'],       // baris halaman aktif
            'summary'    => Telemetry::summary($filters),   // agregat rentang
            'max_export' => Telemetry::MAX_EXPORT,          // batas baris export
        ]);
    }

    /* ======================================================================
     *  3. UNDUHAN LAPORAN — GET /riwayat/export?format=xlsx|csv|pdf
     * ==================================================================== */

    public function export(Request $request): Response
    {
        $format = strtolower(trim((string)$request->query('format', 'xlsx')));
        if (!in_array($format, ['xlsx', 'csv', 'pdf'], true)) {
            return Response::json(['error' => 'Format tidak didukung. Pilih xlsx, csv, atau pdf.'], 400);
        }

        // Ambil seluruh data sesuai filter (sama dengan yang tampil di web).
        $filters = Telemetry::filters($request->queryAll());
        $rows    = Telemetry::exportRows($filters);
        $summary = Telemetry::summary($filters);
        $perUnit = Telemetry::perUnit($filters);

        // Keterangan yang tertulis di kepala tiap berkas.
        $unitNama = $filters['unit'] > 0
            ? (string)(Unit::find($filters['unit'])['name'] ?? ('Unit #' . $filters['unit']))
            : 'Semua unit';
        $rentang  = self::rentangTeks($filters);
        $namaFile = self::namaFile($filters);

        // Bangun berkas sesuai format lalu bungkus sebagai jawaban unduhan.
        return match ($format) {
            'csv' => Response::download(
                self::buildCsv($rows),
                $namaFile . '.csv',
                'text/csv; charset=utf-8'
            ),
            'pdf' => Response::download(
                self::buildPdf($rentang, $unitNama, $summary, $perUnit, $rows),
                $namaFile . '.pdf',
                'application/pdf'
            ),
            default => Response::download(
                self::buildXlsx($rentang, $unitNama, $summary, $perUnit, $rows),
                $namaFile . '.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            ),
        };
    }

    /* ======================================================================
     *  PEMBANGUN BERKAS (private)
     * ==================================================================== */

    /**
     * CSV — satu tabel rata, desimal koma, pemisah ";" (ramah Excel
     * Indonesia; lihat docblock CsvWriter).
     */
    private static function buildCsv(array $rows): string
    {
        $matrix = [];
        foreach ($rows as $r) {
            $matrix[] = [
                date('d/m/Y H:i', (int)$r['ts']),
                (string)$r['unit'],
                self::f1($r['voltage']),
                self::f1($r['amps']),
                self::f1($r['power']),
                self::f1($r['soc']),
                self::f1($r['temperature']),
                self::f1($r['health']),
            ];
        }
        return CsvWriter::build(array_column(self::COLS, 0), $matrix);
    }

    /**
     * XLSX — dua lembar:
     *   "Riwayat"   : seluruh baris (angka & tanggal ASLI Excel, zebra,
     *                 panel beku, saringan otomatis, lebar kolom otomatis);
     *   "Ringkasan" : blok statistik umum + tabel agregat per unit.
     */
    private static function buildXlsx(string $rentang, string $unitNama, array $summary, array $perUnit, array $rows): string
    {
        $xls = new XlsxWriter();

        // Subjudul yang sama untuk kedua lembar.
        $sub = 'Rentang: ' . $rentang
             . ' · Unit: ' . $unitNama
             . ' · ' . number_format((float)$summary['cnt'], 0, ',', '.') . ' catatan'
             . ' · diekspor ' . date('d/m/Y H:i');

        // ---- Lembar 1: seluruh baris riwayat --------------------------------
        $matrix = [];
        foreach ($rows as $r) {
            // Nilai mentah: XlsxWriter yang mengubahnya menjadi angka /
            // serial tanggal Excel sesuai tipe kolom.
            $matrix[] = [
                (int)$r['ts'],
                (string)$r['unit'],
                (float)$r['voltage'],
                (float)$r['amps'],
                (float)$r['power'],
                (float)$r['soc'],
                (float)$r['temperature'],
                (float)$r['health'],
            ];
        }
        $xls->addTable('Riwayat', [
            'title'    => 'Riwayat Telemetri Sepeda Listrik',
            'subtitle' => $sub,
            'headers'  => array_column(self::COLS, 0),
            'types'    => array_column(self::COLS, 1),
            'rows'     => $matrix,
        ]);

        // ---- Lembar 2: ringkasan + statistik per unit ------------------------
        $pu = [];
        foreach ($perUnit as $p) {
            $pu[] = [
                (string)$p['name'],
                (string)($p['plate'] ?: '-'),
                (int)$p['cnt'],
                (float)$p['volt_avg'],
                (float)$p['amps_max'],
                (float)$p['power_avg'],
                (float)$p['soc_avg'],
                (float)$p['temp_avg'],
                (float)$p['temp_max'],
                (float)$p['health_avg'],
                (int)$p['last_ts'],
            ];
        }
        $xls->addTable('Ringkasan', [
            'title'    => 'Ringkasan Laporan Telemetri',
            'subtitle' => $sub,
            // Blok statistik: label + nilai sudah jadi teks agar bisa memuat
            // satuan ("68,5 °C") dan tanda hubung untuk data kosong.
            'stats'    => [
                ['Total catatan',     number_format((float)$summary['cnt'], 0, ',', '.')],
                ['Unit terlibat',     (string)$summary['units']],
                ['Tegangan rata-rata', self::f1($summary['volt_avg']) . ' V'],
                ['SoC rata-rata',     self::f1($summary['soc_avg']) . ' %'],
                ['Suhu maksimum',     self::f1($summary['temp_max']) . ' °C'],
                ['Indeks kesehatan',  self::f1($summary['health_avg'])],
                ['Titik pertama',     $summary['first_ts'] ? date('d/m/Y H:i', (int)$summary['first_ts']) : '-'],
                ['Titik terakhir',    $summary['last_ts']  ? date('d/m/Y H:i', (int)$summary['last_ts'])  : '-'],
            ],
            'headers'  => array_column(self::COLS_UNIT, 0),
            'types'    => array_column(self::COLS_UNIT, 1),
            'rows'     => $pu,
        ]);

        return $xls->build();
    }

    /**
     * PDF — A4 landscape: pita judul, enam kotak statistik, tabel riwayat
     * dengan nilai BERWARNA sesuai status, lalu ringkasan per unit.
     */
    private static function buildPdf(string $rentang, string $unitNama, array $summary, array $perUnit, array $rows): string
    {
        $pdf = new PdfWriter(
            'Riwayat Telemetri Sepeda Listrik',
            'Rentang: ' . $rentang . '  ·  Unit: ' . $unitNama,
            (string)App::config('name', 'Pantau Sepeda Listrik')
        );

        // ---- Enam kotak statistik --------------------------------------------
        $pdf->stats([
            ['Total catatan',      number_format((float)$summary['cnt'], 0, ',', '.')],
            ['Unit terlibat',      (string)$summary['units']],
            ['Tegangan rata-rata', self::f1($summary['volt_avg']) . ' V'],
            ['SoC rata-rata',      self::f1($summary['soc_avg']) . ' %'],
            ['Suhu maksimum',      self::f1($summary['temp_max']) . ' °C'],
            ['Indeks kesehatan',   self::f1($summary['health_avg'])],
        ]);

        // ---- Tabel riwayat (terbaru dulu, dibatasi MAX_PDF_ROWS) -------------
        $matrix = [];
        foreach (array_slice($rows, 0, self::MAX_PDF_ROWS) as $r) {
            $matrix[] = [
                date('d/m/Y H:i', (int)$r['ts']),
                (string)$r['unit'],
                self::cellStatus($r['voltage'], 'volt'),
                self::f1($r['amps']),
                self::f1($r['power']),
                self::cellStatus($r['soc'], 'soc'),
                self::cellStatus($r['temperature'], 'temp'),
                self::cellStatus($r['health'], 'bhi'),
            ];
        }
        $pdf->heading('Riwayat Telemetri (terbaru dulu)');
        $pdf->table(array_column(self::COLS, 0), $matrix, ['aligns' => array_column(self::COLS, 2)]);
        if (count($rows) > self::MAX_PDF_ROWS) {
            $pdf->info('PDF memuat ' . number_format(self::MAX_PDF_ROWS, 0, ',', '.')
                . ' baris terbaru dari total ' . number_format(count($rows), 0, ',', '.')
                . '. Untuk data lengkap, unduh format Excel atau CSV.');
        }

        // ---- Ringkasan per unit ----------------------------------------------
        $pu = [];
        foreach ($perUnit as $p) {
            $pu[] = [
                (string)$p['name'],
                (string)($p['plate'] ?: '-'),
                number_format((float)$p['cnt'], 0, ',', '.'),
                self::f1($p['volt_avg']),
                self::f1($p['amps_max']),
                self::f1($p['power_avg']),
                self::cellStatus($p['soc_avg'], 'soc'),
                self::f1($p['temp_avg']),
                self::cellStatus($p['temp_max'], 'temp'),
                self::cellStatus($p['health_avg'], 'bhi'),
                date('d/m/Y H:i', (int)$p['last_ts']),
            ];
        }
        $pdf->heading('Ringkasan per Unit');
        $pdf->table(self::PDF_HEADS_UNIT, $pu, ['aligns' => array_column(self::COLS_UNIT, 2)]);

        return $pdf->build();
    }

    /* ======================================================================
     *  ALAT BANTU FORMAT (private)
     * ==================================================================== */

    /** Angka satu desimal gaya Indonesia; null -> "-" (data kosong). */
    private static function f1(mixed $v): string
    {
        return $v === null ? '-' : number_format((float)$v, 2, ',', '');
    }

    /**
     * Sel PDF bernilai + berwarna: nilai dinilai ambangnya lewat
     * TelemetryService (satu sumber kebenaran), lalu dipetakan ke warna.
     * Indeks kesehatan juga diberi HIJAU saat sehat (kabar baik patut
     * ditonjolkan); metrik lain tampil polos saat normal.
     */
    private static function cellStatus(mixed $v, string $jenis): array
    {
        $status = match ($jenis) {
            'volt' => TelemetryService::voltStatus((float)$v),
            'soc'  => TelemetryService::socStatus((float)$v),
            'temp' => TelemetryService::tempStatus((float)$v),
            'bhi'  => TelemetryService::bhiStatus((float)$v),
        };
        $warna = match ($status) {
            'bahaya'  => 'bad',
            'waspada' => 'warn',
            default   => $jenis === 'bhi' ? 'ok' : null,
        };
        return ['t' => self::f1($v), 'c' => $warna];
    }

    /** Teks rentang yang rapi untuk judul: "10/11/2026 - 17/11/2026". */
    private static function rentangTeks(array $f): string
    {
        $dari = $f['from_s'] !== '' ? date('d/m/Y', strtotime($f['from_s'])) : null;
        $ke   = $f['to_s']   !== '' ? date('d/m/Y', strtotime($f['to_s']))   : null;
        if ($dari && $ke) return $dari . ' - ' . $ke;
        if ($dari)        return 'mulai ' . $dari;
        if ($ke)          return 's.d. ' . $ke;
        return 'semua waktu';
    }

    /**
     * Nama berkas unduhan (ASCII aman untuk semua browser):
     *   riwayat-telemetri_20261111-20261117.xlsx
     *   riwayat-telemetri_semua-waktu_unit4.pdf
     */
    private static function namaFile(array $f): string
    {
        $s = 'riwayat-telemetri';
        if ($f['from_s'] !== '' || $f['to_s'] !== '') {
            $s .= '_' . str_replace('-', '', $f['from_s'] ?: 'awal')
                . '-' . str_replace('-', '', $f['to_s'] ?: 'kini');
        } else {
            $s .= '_semua-waktu';
        }
        if ($f['unit'] > 0) $s .= '_unit' . (int)$f['unit'];
        return $s;
    }
}
