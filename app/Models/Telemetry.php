<?php
/**
 * ============================================================================
 *  MODEL TELEMETRI — app/Models/Telemetry.php
 * ============================================================================
 *  Model kedua dalam proyek (contoh nyata bahwa satu tabel = satu model).
 *  Semua query untuk HALAMAN RIWAYAT & LAPORAN dikumpulkan di sini:
 *
 *    - filters()    : membaca + memvalidasi filter dari query string
 *                     (?unit= &from= &to=) menjadi struktur yang siap pakai
 *    - search()     : baris riwayat per halaman (tabel di web)
 *    - exportRows() : seluruh baris sesuai filter (untuk XLSX/CSV/PDF)
 *    - summary()    : agregat seluruh rentang (kartu statistik & kotak PDF)
 *    - perUnit()    : agregat per unit (lembar "Ringkasan" di XLSX/PDF)
 *
 *  Tabel yang dibaca: history (dibuat oleh Unit::boot — karena itu setiap
 *  method di sini memulai dengan Unit::ensureSchema()).
 * ============================================================================
 */

namespace App\Models;

use Core\Model;

class Telemetry extends Model
{
    /**
     * Batas jumlah baris per berkas export (proteksi memori server).
     * Bila hasil filter melebihi angka ini, hanya N baris TERBARU yang
     * dimasukkan ke berkas — jumlah ini juga ditampilkan sebagai catatan
     * di halaman Riwayat & Laporan.
     */
    public const MAX_EXPORT = 10000;

    /* ======================================================================
     *  FILTER
     * ==================================================================== */

    /**
     * Baca dan validasi filter dari query string.
     *
     * @param array $q biasanya $_GET / hasil Request::queryAll()
     * @return array{unit:int, from:?int, to:?int, from_s:string, to_s:string}
     *         unit  : id unit, 0 = semua unit
     *         from  : epoch AWAL hari (00:00:00), null = tanpa batas bawah
     *         to    : epoch AKHIR hari (23:59:59), null = tanpa batas atas
     *         *_s   : tanggal bentuk "YYYY-MM-DD" (untuk input form & nama file)
     */
    public static function filters(array $q): array
    {
        $fromS = self::validDate((string)($q['from'] ?? ''));
        $toS   = self::validDate((string)($q['to'] ?? ''));

        // strtotime dipakai agar "awal hari"/"akhir hari" mengikuti zona waktu
        // aplikasi (Asia/Jakarta — lihat config/app.php & core/App.php).
        $from = $fromS !== '' ? strtotime("$fromS 00:00:00") : null;
        $to   = $toS   !== '' ? strtotime("$toS 23:59:59")   : null;

        return [
            'unit'   => max(0, (int)($q['unit'] ?? 0)),
            'from'   => $from !== false ? $from : null,
            'to'     => $to   !== false ? $to   : null,
            'from_s' => $fromS,
            'to_s'   => $toS,
        ];
    }

    /** Validasi satu tanggal bentuk "YYYY-MM-DD" (kosong bila tidak sah). */
    private static function validDate(string $s): string
    {
        if (!preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $s, $m)) return '';
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $s : '';
    }

    /**
     * Susun klausa WHERE + parameter mengikat untuk filter aktif.
     * $alias = prefiks tabel (history selalu diberi alias "h" agar kolom
     * unit.name tidak tertukar saat di-JOIN).
     *
     * @return array{0:string, 1:list<mixed>} [sql_where, parameter]
     */
    private static function where(array $f): array
    {
        $w = [];
        $p = [];
        if ($f['unit'] > 0)      { $w[] = 'h.unit_id = ?'; $p[] = $f['unit']; }
        if ($f['from'] !== null) { $w[] = 'h.ts >= ?';      $p[] = $f['from']; }
        if ($f['to']   !== null) { $w[] = 'h.ts <= ?';      $p[] = $f['to']; }
        return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p];
    }

    /** SELECT dasar yang dipakai search() dan exportRows() (nama ikut di-JOIN). */
    private static function selectSql(): string
    {
        return 'SELECT h.ts, u.name AS unit, h.voltage, h.amps,
                       h.temperature, h.soc, h.health,
                       h.voltage * h.amps AS power
                FROM history h JOIN units u ON u.id = h.unit_id';
    }

    /* ======================================================================
     *  PEMBACAAN DATA
     * ==================================================================== */

    /**
     * Baris riwayat per halaman, terbaru dulu.
     *
     * @param array $f      hasil filters()
     * @param int   $page   nomor halaman (mulai 1)
     * @param int   $perPage baris per halaman (dipaksa 10..100)
     * @return array{rows:array, total:int, page:int, pages:int, per_page:int}
     */
    public static function search(array $f, int $page = 1, int $perPage = 25): array
    {
        Unit::ensureSchema();
        [$where, $params] = self::where($f);

        // Jumlah total baris untuk menghitung jumlah halaman.
        $st = self::db()->prepare("SELECT COUNT(*) FROM history h $where");
        $st->execute($params);
        $total = (int)$st->fetchColumn();

        $perPage = max(10, min(100, $perPage));
        $pages   = max(1, (int)ceil($total / $perPage));
        $page    = min(max(1, $page), $pages);          // halaman tak boleh lewat batas
        $offset  = ($page - 1) * $perPage;

        // $perPage/$offset sudah dipastikan bilangan bulat aman sehingga
        // boleh ditempel langsung ke SQL (tanpa placeholder).
        $st = self::db()->prepare(
            self::selectSql() . " $where ORDER BY h.ts DESC LIMIT $perPage OFFSET $offset"
        );
        $st->execute($params);

        return [
            'rows'     => $st->fetchAll(),
            'total'    => $total,
            'page'     => $page,
            'pages'    => $pages,
            'per_page' => $perPage,
        ];
    }

    /**
     * Seluruh baris sesuai filter untuk keperluan EXPORT (XLSX/CSV/PDF),
     * terbaru dulu, maksimal MAX_EXPORT baris.
     */
    public static function exportRows(array $f): array
    {
        Unit::ensureSchema();
        [$where, $params] = self::where($f);
        $st = self::db()->prepare(
            self::selectSql() . " $where ORDER BY h.ts DESC LIMIT " . self::MAX_EXPORT
        );
        $st->execute($params);
        return $st->fetchAll();
    }

    /**
     * Agregat seluruh rentang filter — mengisi kartu statistik halaman,
     * kotak statistik PDF, dan blok statistik lembar "Ringkasan" XLSX.
     * Bila rentang kosong, semua agregat NULL dan dipetakan jadi 0/null.
     */
    public static function summary(array $f): array
    {
        Unit::ensureSchema();
        [$where, $params] = self::where($f);

        $st = self::db()->prepare(
            "SELECT COUNT(*)            AS cnt,
                    COUNT(DISTINCT h.unit_id) AS units,
                    AVG(h.voltage)       AS volt_avg,
                    MIN(h.voltage)       AS volt_min,
                    MAX(h.voltage)       AS volt_max,
                    AVG(h.soc)           AS soc_avg,
                    AVG(h.temperature)   AS temp_avg,
                    MAX(h.temperature)   AS temp_max,
                    AVG(h.voltage*h.amps) AS power_avg,
                    AVG(h.health)        AS health_avg,
                    MIN(h.ts)            AS first_ts,
                    MAX(h.ts)            AS last_ts
             FROM history h $where"
        );
        $st->execute($params);
        $s = $st->fetch() ?: [];

        return [
            'cnt'        => (int)($s['cnt'] ?? 0),
            'units'      => (int)($s['units'] ?? 0),
            'volt_avg'   => $s['volt_avg']   !== null ? (float)$s['volt_avg']   : null,
            'volt_min'   => $s['volt_min']   !== null ? (float)$s['volt_min']   : null,
            'volt_max'   => $s['volt_max']   !== null ? (float)$s['volt_max']   : null,
            'soc_avg'    => $s['soc_avg']    !== null ? (float)$s['soc_avg']    : null,
            'temp_avg'   => $s['temp_avg']   !== null ? (float)$s['temp_avg']   : null,
            'temp_max'   => $s['temp_max']   !== null ? (float)$s['temp_max']   : null,
            'power_avg'  => $s['power_avg']  !== null ? (float)$s['power_avg']  : null,
            'health_avg' => $s['health_avg'] !== null ? (float)$s['health_avg'] : null,
            'first_ts'   => $s['first_ts']   !== null ? (int)$s['first_ts']     : null,
            'last_ts'    => $s['last_ts']    !== null ? (int)$s['last_ts']      : null,
        ];
    }

    /**
     * Agregat PER UNIT untuk lembar "Ringkasan" (XLSX) dan tabel kedua (PDF).
     * Unit tanpa data pada rentang tidak muncul (JOIN biasa, bukan LEFT JOIN).
     */
    public static function perUnit(array $f): array
    {
        Unit::ensureSchema();
        [$where, $params] = self::where($f);

        // SQLite memperbolehkan u.name/u.plate dipilih bersama GROUP BY u.id
        // karena id adalah kunci primer (kolom lain bergantung padanya).
        $st = self::db()->prepare(
            "SELECT u.id, u.name, u.plate,
                    COUNT(*)             AS cnt,
                    AVG(h.voltage)       AS volt_avg,
                    MAX(h.amps)          AS amps_max,
                    AVG(h.voltage*h.amps) AS power_avg,
                    AVG(h.soc)           AS soc_avg,
                    AVG(h.temperature)   AS temp_avg,
                    MAX(h.temperature)   AS temp_max,
                    AVG(h.health)        AS health_avg,
                    MAX(h.ts)            AS last_ts
             FROM history h JOIN units u ON u.id = h.unit_id
             $where
             GROUP BY u.id
             ORDER BY u.name"
        );
        $st->execute($params);
        return $st->fetchAll();
    }
}
