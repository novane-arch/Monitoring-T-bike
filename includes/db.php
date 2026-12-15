<?php
/**
 * ============================================================================
 *  LAPISAN DATABASE — includes/db.php
 * ============================================================================
 *  Tugas berkas ini:
 *  1. Membuka (sekali saja) koneksi PDO ke database SQLite di folder data/.
 *  2. Membuat struktur tabel otomatis bila database masih kosong.
 *  3. Melakukan migrasi kolom untuk database versi lama.
 *  4. Mengisi data contoh (4 unit + riwayat telemetri) saat pertama kali
 *     dijalankan, agar dasbor langsung terlihat seperti halaman referensi.
 *
 *  Cara pakai:  $rows = db()->query('SELECT ...')->fetchAll();
 *  Fungsi db() bersifat singleton — koneksi PDO sama dipakai di seluruh
 *  siklus hidup request, jadi tidak ada koneksi berulang yang boros.
 * ============================================================================
 */

// battery_health() dipakai saat mengisi data contoh -> pastikan sudah termuat.
require_once __DIR__ . '/battery.php';

/**
 * Mengembalikan objek PDO ke database SQLite (dibuat pada pemanggilan pertama).
 *
 * @return PDO
 */
function db(): PDO {
    static $pdo = null;              // cache koneksi (singleton)
    if ($pdo) return $pdo;

    // ----- 1. Siapkan folder data/ (harus dapat ditulis oleh PHP) ----------
    $dir = __DIR__ . '/../data';
    if (!is_dir($dir)) mkdir($dir, 0775, true);

    $pdo = new PDO('sqlite:' . $dir . '/ebike.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);   // lempar exception saat SQL gagal
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // WAL membuat pembacaan/penulisan bersamaan lebih aman untuk telemetri IoT
    $pdo->exec('PRAGMA journal_mode = WAL');

    // ----- 2. Skema tabel utama: satu baris = satu sepeda listrik ----------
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

    // ----- 3. Migrasi untuk database lama -----------------------------------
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

    // ----- 4. Tabel riwayat telemetri (diisi setiap laporan ESP32) ----------
    $pdo->exec("CREATE TABLE IF NOT EXISTS history (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        unit_id INTEGER NOT NULL,
        ts INTEGER NOT NULL,                -- waktu laporan (epoch detik)
        voltage REAL, amps REAL, temperature REAL, soc REAL, health REAL
    )");
    // Indeks mempercepat kueri "riwayat per unit, urut waktu"
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_hist ON history(unit_id, ts)');

    // ----- 5. Data contoh saat pertama kali dijalankan ----------------------
    if ((int)$pdo->query('SELECT COUNT(*) c FROM units')->fetch()['c'] === 0) {
        seed_demo_data($pdo);
    }

    return $pdo;
}

/**
 * Mengisi 4 unit contoh + riwayat telemetri EB-04.
 * Nilainya sengaja dibuat identik dengan mockup referensi:
 *   EB-01, EB-02 → NORMAL   (hijau)
 *   EB-03        → WASPADA  (kuning)
 *   EB-04        → BAHAYA   (merah: 12,4 V & 68,5 °C, 980 siklus)
 */
function seed_demo_data(PDO $pdo): void {
    $now = time();

    // [nama, plat, lat, lng, soh, soc, tegangan, arus, suhu, siklus,
    //  arus_maks, kapasitas_Ah, Ah_terpakai, pemakaian_menit, last_seen]
    // last_seen = 0  -> data manual (belum/ tidak terhubung ESP32)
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

    // ---- Riwayat telemetri 16 titik untuk EB-04 (satu-satunya unit online) -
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
        $bhi = battery_health([
            'soh' => 31, 'soc' => $socs[$i], 'current' => $amps[$i],
            'max_current' => 20, 'temp' => $temps[$i], 'cycles' => 980,
        ]);
        $st->execute([$ts, $volts[$i], $amps[$i], $temps[$i], $socs[$i], $bhi['health']]);
    }
}
