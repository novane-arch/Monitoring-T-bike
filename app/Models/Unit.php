<?php
/**
 * ============================================================================
 *  MODEL UNIT — app/Models/Unit.php
 * ============================================================================
 *  Satu "unit" = satu sepeda listrik di armada. Model ini mengelola seluruh
 *  akses database untuk unit dan riwayatnya:
 *
 *    - boot()          : membuat tabel + data contoh saat pertama kali dipakai
 *    - all() / find()  : membaca data unit
 *    - history()       : riwayat telemetri untuk grafik
 *    - saveFromForm()  : tambah / ubah unit dari form dasbor
 *    - unlinkEsp32()   : lepas tautan perangkat dari unit
 *    - delete()        : hapus unit beserta riwayatnya
 *    - applyTelemetry(): terapkan laporan ESP32 (sensor + estimasi SoH)
 *
 *  Inilah satu-satunya tempat yang menulis query SQL untuk tabel
 *  "units" dan "history".
 * ============================================================================
 */

namespace App\Models;

use App\Services\BatteryService;
use Core\Model;
use PDO;

class Unit extends Model
{
    /** Penanda agar skema + data contoh hanya disiapkan sekali per request. */
    private static bool $ready = false;

    /* ======================================================================
     *  PENYIAPAN SKEMA & DATA CONTOH
     * ==================================================================== */

    /**
     * Pastikan skema database siap dipakai (pintasan publik ke boot()).
     * Dipakai model lain — mis. Telemetry — yang membaca tabel history dan
     * perlu memastikan tabelnya sudah dibuat pada database yang masih kosong.
     */
    public static function ensureSchema(): void
    {
        self::boot();
    }

    /**
     * Siapkan tabel + data contoh (idempoten: aman dipanggil berkali-kali).
     * Dipanggil otomatis oleh semua method publik di bawah.
     */
    private static function boot(): void
    {
        if (self::$ready) return;
        self::$ready = true;

        $pdo = self::db();

        // ----- 1. Skema tabel utama: satu baris = satu sepeda listrik ------
        $pdo->exec("CREATE TABLE IF NOT EXISTS units (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,                 -- nama unit, mis. EB-04 Cadangan Gudang
            plate TEXT DEFAULT '',              -- nomor plat / kode armada
            lat REAL DEFAULT -7.4478,           -- koordinat GPS terakhir (opsional)
            lng REAL DEFAULT 112.7183,
            soh REAL DEFAULT 100,               -- State of Health kapasitas baterai (%)
            soc REAL DEFAULT 80,                -- State of Charge / sisa isi baterai (%)
            voltage REAL DEFAULT 0,             -- tegangan pack (V) hasil pembacaan sensor
            current REAL DEFAULT 0,             -- arus beban (A)
            temp REAL DEFAULT 28,               -- temperatur baterai (derajat Celsius)
            cycles INTEGER DEFAULT 0,           -- perkiraan jumlah siklus setara penuh
            max_current REAL DEFAULT 20,        -- batas arus maksimum yang diizinkan (A)
            capacity_ah REAL DEFAULT 10,        -- kapasitas nominal pack (Ah)
            discharged_ah REAL DEFAULT 0,        -- Ah yang keluar sejak laporan ESP32 terakhir
            usage_minutes INTEGER DEFAULT 0,    -- total pemakaian (menit)
            last_seen INTEGER DEFAULT 0,        -- waktu laporan ESP32 terakhir (epoch); 0 = data manual
            cap_est_ah REAL DEFAULT 0,          -- kapasitas terukur (Ah) hasil estimasi coulomb counting
            win_ah REAL DEFAULT 0,              -- akumulator Ah dalam jendela pengukuran SoH
            win_soc REAL DEFAULT -1,            -- SoC awal jendela pengukuran (-1 = belum dimulai)
            soh_samples INTEGER DEFAULT 0,      -- jumlah estimasi kapasitas yang sudah valid
            updated_at TEXT                     -- waktu baris terakhir diperbarui (waktu lokal)
        )");

        // ----- 2. Migrasi untuk database versi lama -------------------------
        // Bandingkan kolom yang ada dengan daftar kolom baru; tambahkan yang kurang.
        $cols = array_column($pdo->query('PRAGMA table_info(units)')->fetchAll(), 'name');
        foreach ([
            'voltage REAL DEFAULT 0',
            'capacity_ah REAL DEFAULT 10',
            'discharged_ah REAL DEFAULT 0',
            'last_seen INTEGER DEFAULT 0',
            'cap_est_ah REAL DEFAULT 0',
            'win_ah REAL DEFAULT 0',
            'win_soc REAL DEFAULT -1',
            'soh_samples INTEGER DEFAULT 0',
        ] as $def) {
            if (!in_array(explode(' ', $def)[0], $cols, true)) {
                $pdo->exec("ALTER TABLE units ADD COLUMN $def");
            }
        }

        // ----- 3. Tabel riwayat telemetri (diisi setiap laporan ESP32) ------
        $pdo->exec("CREATE TABLE IF NOT EXISTS history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            unit_id INTEGER NOT NULL,
            ts INTEGER NOT NULL,                -- waktu laporan (epoch detik)
            voltage REAL, amps REAL, temperature REAL, soc REAL, health REAL
        )");
        // Indeks mempercepat kueri "riwayat per unit, urut waktu".
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_hist ON history(unit_id, ts)');
        // Indeks kedua: mempercepat filter rentang tanggal LINTAS unit,
        // dipakai halaman Riwayat & Laporan (mode "Semua unit").
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_hist_ts ON history(ts)');

        // ----- 4. Data contoh saat pertama kali dijalankan ------------------
        if ((int)$pdo->query('SELECT COUNT(*) c FROM units')->fetch()['c'] === 0) {
            self::seedDemoData($pdo);
        }
    }

    /**
     * Mengisi 4 unit contoh + riwayat telemetri EB-04.
     * Nilainya sengaja dibuat identik dengan mockup referensi:
     *   EB-01, EB-02 -> NORMAL (hijau), EB-03 -> WASPADA (kuning),
     *   EB-04 -> BAHAYA (merah: 12,4 V & 68,5 °C, 980 siklus).
     */
    private static function seedDemoData(PDO $pdo): void
    {
        $now = time();

        // [nama, plat, lat, lng, soh, soc, tegangan, arus, suhu, siklus,
        //  arus_maks, kapasitas_Ah, Ah_terpakai, pemakaian_menit, last_seen]
        // last_seen = 0  -> data manual (belum/tidak terhubung ESP32)
        // last_seen > 0  -> unit terhubung ESP32 (data sensor terkunci di form)
        $seed = [
            ['EB-01 Kurir Sidoarjo',   'W 1001 AA', -7.4478, 112.7183, 96, 82, 19.8,  8.5, 34.0, 120, 20, 10, 0.42,  5400, 0],
            ['EB-02 Kampus Timur',     'W 1002 AB', -7.4601, 112.7012, 78, 55, 18.6,  4.2, 31.0, 410, 20, 10, 0.31, 12800, 0],
            ['EB-03 Rental Taman',     'W 1003 AC', -7.4352, 112.7290, 52, 34, 17.1, 12.0, 47.5, 760, 20, 10, 1.90, 26100, 0],
            ['EB-04 Cadangan Gudang',  'W 1004 AD', -7.4515, 112.7360, 31, 18, 12.4,  6.0, 68.5, 980, 20, 10, 0.74, 41000, $now - 12],
        ];

        $st = $pdo->prepare(
            'INSERT INTO units (name,plate,lat,lng,soh,soc,voltage,current,temp,cycles,
                                max_current,capacity_ah,discharged_ah,usage_minutes,last_seen,updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,datetime(\'now\',\'localtime\'))'
        );
        foreach ($seed as $s) $st->execute($s);

        // ---- Riwayat telemetri 16 titik untuk EB-04 (satu-satunya unit online)
        // Kurva temperatur naik stabil 36,2 -> 68,5 °C sehingga grafik memotong
        // garis waspada 40 °C di awal-tengah grafik dan garis bahaya 55 °C
        // menjelang akhir, persis seperti tampilan referensi. Tegangan turun 15,8 -> 12,4 V.
        $temps = [36.2, 37.4, 38.6, 39.8, 41.2, 42.8, 44.6, 46.6,
                  48.8, 51.2, 53.7, 56.2, 58.9, 61.8, 65.0, 68.5];
        $volts = [15.8, 15.7, 15.6, 15.5, 15.4, 15.2, 15.0, 14.8,
                  14.6, 14.3, 14.0, 13.6, 13.2, 12.9, 12.6, 12.4];
        $amps  = [5.6, 5.8, 5.7, 5.9, 6.0, 6.1, 6.0, 6.2,
                  6.1, 6.3, 6.2, 6.4, 6.3, 6.5, 6.4, 6.0];
        $socs  = [21.5, 21.2, 20.9, 20.6, 20.4, 20.1, 19.8, 19.5,
                  19.2, 18.9, 18.7, 18.4, 18.2, 18.1, 18.0, 18.0];

        $st = $pdo->prepare(
            'INSERT INTO history (unit_id,ts,voltage,amps,temperature,soc,health)
             VALUES (4,?,?,?,?,?,?)'
        );
        $n = count($temps);
        for ($i = 0; $i < $n; $i++) {
            // Titik tertua diberi stempel waktu 5 jam lalu, jarak antar titik 20 menit.
            $ts = $now - ($n - 1 - $i) * 1200;
            // Indeks kesehatan dihitung ulang per titik agar tetap konsisten.
            $bhi = BatteryService::health([
                'soh' => 31, 'soc' => $socs[$i], 'current' => $amps[$i],
                'max_current' => 20, 'temp' => $temps[$i], 'cycles' => 980,
            ]);
            $st->execute([$ts, $volts[$i], $amps[$i], $temps[$i], $socs[$i], $bhi['health']]);
        }

        // ---- Riwayat untuk tiga unit manual (EB-01..EB-03) --------------------
        // Agar halaman Riwayat & Laporan langsung berisi data sejak pertama kali
        // dijalankan, unit manual juga diberi riwayat pengukuran: 18 titik per
        // unit, membentang kurang lebih 27 jam ke belakang (jarak 90 menit) dan
        // berakhir tepat di nilai terkini unit yang bersangkutan — sehingga
        // rata-rata pada ringkasan laporan konsisten dengan kartu di dasbor.
        //
        // Struktur per unit: [id, soh, soc_akhir, teg_akhir, arus_berulang,
        //                     suhu_akhir, siklus]
        $manual = [
            [1, 96, 82, 19.8, [7.6, 8.1, 8.5, 9.0], 34.0, 120],
            [2, 78, 55, 18.6, [3.8, 4.0, 4.2, 4.5], 31.0, 410],
            [3, 52, 34, 17.1, [11.2, 11.6, 12.0, 12.4], 47.5, 760],
        ];
        $st = $pdo->prepare(
            'INSERT INTO history (unit_id,ts,voltage,amps,temperature,soc,health)
             VALUES (?,?,?,?,?,?,?)'
        );
        foreach ($manual as [$uid, $soh, $socAkhir, $tegAkhir, $arusSet, $suhuAkhir, $siklus]) {
            $titik = 18;
            for ($i = 0; $i < $titik; $i++) {
                // $p = 0 pada titik TERLAMA, 1 pada titik TERBARU.
                $p    = $i / ($titik - 1);
                $ts   = $now - (int)round(($titik - 1 - $i) * 5400);   // jarak 90 menit
                // Nilai bergerak linear mendekati nilai terkini unit,
                // ditambah variasi arus berulang agar grafik terlihat hidup.
                $teg  = round($tegAkhir + (1 - $p) * 0.6, 1);
                $soc  = round($socAkhir + (1 - $p) * 6.0, 1);
                $suhu = round($suhuAkhir - (1 - $p) * 3.0, 1);
                $arus = $arusSet[$i % count($arusSet)];
                $bhi  = BatteryService::health([
                    'soh' => $soh, 'soc' => $soc, 'current' => $arus,
                    'max_current' => 20, 'temp' => $suhu, 'cycles' => $siklus,
                ]);
                $st->execute([$uid, $ts, $teg, $arus, $suhu, $soc, $bhi['health']]);
            }
        }
    }

    /* ======================================================================
     *  PEMBACAAN DATA
     * ==================================================================== */

    /** Seluruh unit, urut id. */
    public static function all(): array
    {
        self::boot();
        return self::db()->query('SELECT * FROM units ORDER BY id')->fetchAll();
    }

    /** Satu unit berdasarkan id (null bila tidak ada). */
    public static function find(int $id): ?array
    {
        self::boot();
        $st = self::db()->prepare('SELECT * FROM units WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /**
     * Riwayat telemetri satu unit (untuk grafik).
     * Diambil N titik terakhir lalu diurut ulang dari terlama ke terbaru
     * supaya mudah digambar sebagai garis waktu.
     */
    public static function history(int $unitId, int $limit = 200): array
    {
        self::boot();
        $limit = max(1, min(1000, $limit));    // batasi agar aman
        $st = self::db()->prepare(
            "SELECT ts,voltage,amps,temperature,soc,health FROM
             (SELECT * FROM history WHERE unit_id = ? ORDER BY ts DESC LIMIT $limit)
             ORDER BY ts"
        );
        $st->execute([$unitId]);
        return $st->fetchAll();
    }

    /**
     * Token perubahan untuk /api/live — "sidik jari" murah dari kondisi armada.
     * Berubah bila: ESP32 melapor (last_seen/updated_at), unit ditambah/diubah/
     * dihapus, titik riwayat baru masuk, atau status online/offline berganti
     * (offline muncul karena WAKTU berlalu, bukan karena ada tulis ke database).
     */
    public static function liveToken(int $onlineWindow): string
    {
        self::boot();
        $pdo  = self::db();
        $rows = $pdo->query('SELECT id,name,plate,last_seen,updated_at FROM units ORDER BY id')->fetchAll();
        $now  = time();
        $flags = '';
        foreach ($rows as $r) {
            $flags .= ((int)$r['last_seen'] > 0 && $now - (int)$r['last_seen'] < $onlineWindow) ? '1' : '0';
        }
        $hist = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM history')->fetchColumn();
        return substr(md5(json_encode($rows) . '|' . $flags . '|' . $hist), 0, 16);
    }

    /** Titik riwayat terbaru tiap unit: [unit_id => ['ts'=>..,'temperature'=>..]]. */
    public static function latestPoints(): array
    {
        self::boot();
        $rows = self::db()->query(
            'SELECT unit_id,ts,temperature FROM history
             WHERE id IN (SELECT MAX(id) FROM history GROUP BY unit_id)'
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['unit_id']] = ['ts' => (int)$r['ts'], 'temperature' => (float)$r['temperature']];
        }
        return $out;
    }

    /* ======================================================================
     *  OPERASI FORM DASBOR
     * ==================================================================== */

    /**
     * Simpan form: tambah unit baru (id kosong/0) atau ubah unit lama.
     * @return int id unit yang tersimpan
     */
    public static function saveFromForm(array $in): int
    {
        self::boot();
        $pdo = self::db();

        // Bersihkan & batasi semua masukan dari form.
        $f = [
            'name'          => trim(substr((string)($in['name'] ?? ''), 0, 60)) ?: 'Unit baru',
            'plate'         => trim(substr((string)($in['plate'] ?? ''), 0, 20)),
            'lat'           => (float)($in['lat'] ?? -7.4478),
            'lng'           => (float)($in['lng'] ?? 112.7183),
            'voltage'       => max(0, (float)($in['voltage'] ?? 18)),
            'soh'           => BatteryService::clampv((float)($in['soh'] ?? 100)),
            'soc'           => BatteryService::clampv((float)($in['soc'] ?? 50)),
            'current'       => (float)($in['current'] ?? 0),
            'temp'          => (float)($in['temp'] ?? 25),
            'cycles'        => max(0, round((float)($in['cycles'] ?? 0), 3)),
            'max_current'   => max(1, (float)($in['max_current'] ?? 20)),
            'capacity_ah'   => max(0.1, (float)($in['capacity_ah'] ?? 10)),
            'discharged_ah' => max(0, (float)($in['discharged_ah'] ?? 0)),
            'usage_minutes' => max(0, (int)($in['usage_minutes'] ?? 0)),
        ];
        $id = (int)($in['id'] ?? 0);

        if ($id > 0) {
            // ---- Ubah unit yang sudah ada -----------------------------------
            $old = self::find($id);

            if ($old && (int)$old['last_seen'] > 0) {
                // Unit TERHUBUNG ESP32: kolom sensor dikunci, hanya data statis
                // (nama, plat, koordinat, arus maks, kapasitas) yang boleh diubah.
                foreach (['voltage', 'soh', 'soc', 'current', 'temp', 'cycles',
                          'discharged_ah', 'usage_minutes'] as $k) {
                    $f[$k] = $old[$k];
                }
                // Kapasitas nominal berubah -> hitung ulang SoH dari kapasitas terukur.
                if ((float)$old['cap_est_ah'] > 0) {
                    $f['soh'] = round(BatteryService::clampv(
                        (float)$old['cap_est_ah'] / $f['capacity_ah'] * 100
                    ), 1);
                }
            }

            // Bentuk query UPDATE dinamis dari kolom yang tersedia di $f.
            $set = implode(',', array_map(fn($k) => "$k=:$k", array_keys($f)));
            $pdo->prepare("UPDATE units SET $set, updated_at=datetime('now','localtime') WHERE id=:id")
                ->execute($f + ['id' => $id]);
        } else {
            // ---- Tambah unit baru --------------------------------------------
            $cols = implode(',', array_keys($f));
            $ph   = implode(',', array_map(fn($k) => ":$k", array_keys($f)));
            $pdo->prepare("INSERT INTO units ($cols, updated_at)
                           VALUES ($ph, datetime('now','localtime'))")->execute($f);
            $id = (int)$pdo->lastInsertId();
        }
        return $id;
    }

    /**
     * Lepas tautan ESP32 dari unit: data sensor kembali bisa diisi manual
     * sampai perangkat mengirim laporan berikutnya.
     */
    public static function unlinkEsp32(int $id): void
    {
        self::boot();
        self::db()->prepare('UPDATE units SET last_seen=0, win_ah=0, win_soc=-1 WHERE id=?')
            ->execute([$id]);
    }

    /** Hapus unit beserta seluruh riwayat telemetrinya. */
    public static function delete(int $id): void
    {
        self::boot();
        self::db()->prepare('DELETE FROM units WHERE id=?')->execute([$id]);
        self::db()->prepare('DELETE FROM history WHERE unit_id=?')->execute([$id]);
    }

    /* ======================================================================
     *  LAPORAN TELEMETRI ESP32
     * ==================================================================== */

    /**
     * Terapkan laporan telemetri dari perangkat.
     *
     * @param array $unit baris unit LAMA dari database (sebelum diperbarui)
     * @param array $in   body JSON dari ESP32 (voltage, current, temp, ...)
     * @return array jawaban untuk perangkat: indeks kesehatan terbaru
     */
    public static function applyTelemetry(array $unit, array $in): array
    {
        self::boot();
        $pdo = self::db();
        $id  = (int)$unit['id'];

        $dah = max(0, (float)($in['discharged_ah'] ?? 0));   // Ah keluar sejak laporan lalu

        // Nilai yang diperbarui langsung dari sensor.
        $set = [
            'voltage'       => (float)($in['voltage'] ?? $unit['voltage']),
            'current'       => abs((float)($in['current'] ?? 0)),
            'temp'          => isset($in['temp']) ? (float)$in['temp'] : (float)$unit['temp'],
            'soc'           => BatteryService::clampv((float)($in['soc'] ?? $unit['soc'])),
            // Siklus ekuivalen = total Ah yang keluar dibagi kapasitas nominal.
            'cycles'        => round((float)$unit['cycles'] + $dah / max(0.1, (float)$unit['capacity_ah']), 3),
            // Ah jendela ini disimpan agar kartu "Kapasitas terpakai" terisi.
            'discharged_ah' => $dah,
            'usage_minutes' => (int)$unit['usage_minutes'] + max(0, (int)($in['usage_add_minutes'] ?? 0)),
            'last_seen'     => time(),
        ];
        // SoH kapasitas diestimasi dari data sensor (coulomb counting).
        $set += BatteryService::estimateSoh($unit, $dah, $set['soc'], $set['current']);
        // Lokasi GPS opsional.
        if (isset($in['lat'], $in['lng'])) {
            $set['lat'] = (float)$in['lat'];
            $set['lng'] = (float)$in['lng'];
        }

        // Bentuk query UPDATE dinamis dari kolom yang tersedia di $set.
        $sql = implode(',', array_map(fn($k) => "$k=:$k", array_keys($set)));
        $pdo->prepare("UPDATE units SET $sql, updated_at=datetime('now','localtime') WHERE id=:id")
            ->execute($set + ['id' => $id]);

        // Simpan satu titik riwayat untuk grafik.
        // ESP32 boleh melapor tiap ~1 detik agar kartu dasbor terasa live,
        // tetapi titik riwayat dibatasi (config 'history_seconds') supaya
        // tabel tidak membengkak dan grafik tetap memuat rentang waktu lama.
        $bhi = BatteryService::health(array_merge($unit, $set));
        $gap = max(0, (int)\Core\App::config('history_seconds', 5));
        $st  = $pdo->prepare('SELECT MAX(ts) FROM history WHERE unit_id = ?');
        $st->execute([$id]);
        if (time() - (int)$st->fetchColumn() >= $gap) {
            $pdo->prepare('INSERT INTO history (unit_id,ts,voltage,amps,temperature,soc,health) VALUES (?,?,?,?,?,?,?)')
                ->execute([$id, time(), $set['voltage'], $set['current'], $set['temp'], $set['soc'], $bhi['health']]);
        }

        // Sekali-sekali bersihkan riwayat yang lebih tua dari 30 hari (1% peluang).
        if (mt_rand(1, 100) === 1) {
            $pdo->prepare('DELETE FROM history WHERE ts < ?')->execute([time() - 30 * 86400]);
        }

        return ['ok' => true, 'health' => $bhi['health'], 'label' => $bhi['label'],
                'soh' => $set['soh'] ?? (float)$unit['soh']];
    }
}
