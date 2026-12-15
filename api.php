<?php
/**
 * ============================================================================
 *  API JSON — api.php
 * ============================================================================
 *  Satu berkas, banyak "aksi" yang dipilih lewat parameter ?action=...
 *  Semua respons berformat JSON (kecuali gagal total sebelum header terkirim).
 *
 *  AKSI UNTUK DASBOR (dipanggil JavaScript):
 *    list     GET  -> seluruh unit + evaluasi telemetri + indeks kesehatan
 *    history  GET  -> riwayat telemetri satu unit (?unit_id=N)
 *    calc     POST -> hitung indeks kesehatan dari isian form (pratinjau)
 *    save     POST -> tambah / ubah data unit
 *    unlink   POST -> lepas tautan ESP32 (kembali ke mode manual)
 *    delete   POST -> hapus unit beserta riwayatnya
 *
 *  AKSI UNTUK PERANGKAT (dipanggil ESP32):
 *    telemetry POST -> kirim laporan telemetri berkala.
 *    Wajib menyertakan header "X-API-Key" yang sama dengan config.php.
 * ============================================================================
 */

require_once __DIR__ . '/includes/db.php';         // koneksi database + skema
require_once __DIR__ . '/includes/battery.php';    // rumus kesehatan & estimasi SoH
require_once __DIR__ . '/includes/telemetry.php';  // evaluasi ambang batas telemetri
require_once __DIR__ . '/config.php';              // API_KEY, interval, dll.

// Selalu umumkan bahwa keluaran berupa JSON.
header('Content-Type: application/json; charset=utf-8');

// Ambil body JSON (untuk POST) dan nama aksi (untuk GET/POST).
$in  = json_decode(file_get_contents('php://input'), true) ?: [];
$act = $_GET['action'] ?? 'list';

/**
 * Kirim respons kesalahan lalu hentikan eksekusi.
 */
function fail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

try {
    /* ======================================================================
     *  AKSI: list — seluruh armada untuk dasbor
     * ==================================================================== */
    if ($act === 'list') {
        echo json_encode(fleet_data(db()));

    /* ======================================================================
     *  AKSI: history — riwayat telemetri satu unit (untuk grafik)
     *  Diambil 200 titik terakhir lalu diurut ulang dari terlama ke terbaru
     *  supaya mudah digambar sebagai garis waktu.
     * ==================================================================== */
    } elseif ($act === 'history') {
        $st = db()->prepare("SELECT ts,voltage,amps,temperature,soc,health FROM
            (SELECT * FROM history WHERE unit_id=? ORDER BY ts DESC LIMIT 200) ORDER BY ts");
        $st->execute([(int)($_GET['unit_id'] ?? 0)]);
        echo json_encode($st->fetchAll());

    /* ======================================================================
     *  AKSI: calc — pratinjau indeks kesehatan saat form diubah
     * ==================================================================== */
    } elseif ($act === 'calc') {
        echo json_encode(battery_health($in));

    /* ======================================================================
     *  AKSI: telemetry — laporan berkala dari ESP32 (INA219 + DS18B20)
     * ==================================================================== */
    } elseif ($act === 'telemetry') {
        // Autentikasi perangkat: bandingkan kunci secara konstan-waktu.
        if (!hash_equals(API_KEY, $_SERVER['HTTP_X_API_KEY'] ?? '')) fail(401, 'API key salah');

        $id = (int)($in['id'] ?? 0);
        $st = db()->prepare('SELECT * FROM units WHERE id=?');
        $st->execute([$id]);
        $u = $st->fetch();
        if (!$u) fail(404, 'Unit tidak ditemukan');

        $dah = max(0, (float)($in['discharged_ah'] ?? 0));   // Ah keluar sejak laporan lalu

        // Nilai yang diperbarui langsung dari sensor.
        $set = [
            'voltage'       => (float)($in['voltage'] ?? $u['voltage']),
            'current'       => abs((float)($in['current'] ?? 0)),
            'temp'          => isset($in['temp']) ? (float)$in['temp'] : (float)$u['temp'],
            'soc'           => clampv((float)($in['soc'] ?? $u['soc'])),
            // Siklus ekuivalen = total Ah yang keluar dibagi kapasitas nominal.
            'cycles'        => round((float)$u['cycles'] + $dah / max(0.1, (float)$u['capacity_ah']), 3),
            // Ah jendela ini disimpan agar kartu "Kapasitas terpakai" terisi.
            'discharged_ah' => $dah,
            'usage_minutes' => (int)$u['usage_minutes'] + max(0, (int)($in['usage_add_minutes'] ?? 0)),
            'last_seen'     => time(),
        ];
        // SoH kapasitas diestimasi dari data sensor (coulomb counting).
        $set += estimate_soh($u, $dah, $set['soc'], $set['current']);
        // Lokasi GPS opsional.
        if (isset($in['lat'], $in['lng'])) {
            $set['lat'] = (float)$in['lat'];
            $set['lng'] = (float)$in['lng'];
        }

        // Bentuk query UPDATE dinamis dari kolom yang tersedia di $set.
        $sql = implode(',', array_map(fn($k) => "$k=:$k", array_keys($set)));
        db()->prepare("UPDATE units SET $sql, updated_at=datetime('now','localtime') WHERE id=:id")
            ->execute($set + ['id' => $id]);

        // Simpan satu titik riwayat untuk grafik.
        $bhi = battery_health(array_merge($u, $set));
        db()->prepare('INSERT INTO history (unit_id,ts,voltage,amps,temperature,soc,health) VALUES (?,?,?,?,?,?,?)')
            ->execute([$id, time(), $set['voltage'], $set['current'], $set['temp'], $set['soc'], $bhi['health']]);

        // Sekali-sekali bersihkan riwayat yang lebih tua dari 30 hari (1% peluang).
        if (mt_rand(1, 100) === 1) {
            db()->prepare('DELETE FROM history WHERE ts < ?')->execute([time() - 30 * 86400]);
        }

        echo json_encode(['ok' => true, 'health' => $bhi['health'], 'label' => $bhi['label'],
                          'soh' => $set['soh'] ?? (float)$u['soh']]);

    /* ======================================================================
     *  AKSI: save — tambah unit baru atau ubah data unit
     * ==================================================================== */
    } elseif ($act === 'save') {
        // Bersihkan & batasi semua masukan dari form.
        $f = [
            'name'          => trim(substr((string)($in['name'] ?? ''), 0, 60)) ?: 'Unit baru',
            'plate'         => trim(substr((string)($in['plate'] ?? ''), 0, 20)),
            'lat'           => (float)($in['lat'] ?? -7.4478),
            'lng'           => (float)($in['lng'] ?? 112.7183),
            'voltage'       => max(0, (float)($in['voltage'] ?? 18)),
            'soh'           => clampv((float)($in['soh'] ?? 100)),
            'soc'           => clampv((float)($in['soc'] ?? 50)),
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
            // ---- Ubah unit yang sudah ada ---------------------------------
            $st = db()->prepare('SELECT * FROM units WHERE id=?');
            $st->execute([$id]);
            $old = $st->fetch();

            if ($old && (int)$old['last_seen'] > 0) {
                // Unit TERHUBUNG ESP32: kolom sensor dikunci, hanya data statis
                // (nama, plat, koordinat, arus maks, kapasitas) yang boleh diubah.
                foreach (['voltage', 'soh', 'soc', 'current', 'temp', 'cycles',
                          'discharged_ah', 'usage_minutes'] as $k) {
                    $f[$k] = $old[$k];
                }
                // Kapasitas nominal berubah -> hitung ulang SoH dari kapasitas terukur.
                if ((float)$old['cap_est_ah'] > 0) {
                    $f['soh'] = round(clampv((float)$old['cap_est_ah'] / $f['capacity_ah'] * 100), 1);
                }
            }

            $set = implode(',', array_map(fn($k) => "$k=:$k", array_keys($f)));
            db()->prepare("UPDATE units SET $set, updated_at=datetime('now','localtime') WHERE id=:id")
                ->execute($f + ['id' => $id]);
        } else {
            // ---- Tambah unit baru ------------------------------------------
            $cols = implode(',', array_keys($f));
            $ph   = implode(',', array_map(fn($k) => ":$k", array_keys($f)));
            db()->prepare("INSERT INTO units ($cols, updated_at)
                           VALUES ($ph, datetime('now','localtime'))")->execute($f);
            $id = (int)db()->lastInsertId();
        }
        echo json_encode(['ok' => true, 'id' => $id]);

    /* ======================================================================
     *  AKSI: unlink — lepas tautan ESP32 dari unit
     *  Data sensor unit kembali bisa diisi manual sampai ESP32 mengirim lagi.
     * ==================================================================== */
    } elseif ($act === 'unlink') {
        db()->prepare('UPDATE units SET last_seen=0, win_ah=0, win_soc=-1 WHERE id=?')
            ->execute([(int)($in['id'] ?? 0)]);
        echo json_encode(['ok' => true]);

    /* ======================================================================
     *  AKSI: delete — hapus unit beserta seluruh riwayatnya
     * ==================================================================== */
    } elseif ($act === 'delete') {
        $id = (int)($in['id'] ?? 0);
        db()->prepare('DELETE FROM units WHERE id=?')->execute([$id]);
        db()->prepare('DELETE FROM history WHERE unit_id=?')->execute([$id]);
        echo json_encode(['ok' => true]);

    /* ======================================================================
     *  Aksi lain tidak dikenal -> 400
     * ==================================================================== */
    } else {
        fail(400, 'Aksi tidak dikenal');
    }

} catch (Throwable $e) {
    // Kesalahan tak terduga (mis. folder data/ tidak dapat ditulis).
    fail(500, 'Kesalahan server: ' . $e->getMessage());
}
