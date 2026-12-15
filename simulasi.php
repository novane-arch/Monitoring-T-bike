<?php
/**
 * ============================================================================
 *  SIMULASI PERANGKAT ESP32 — simulasi.php (jalankan dari terminal)
 * ============================================================================
 *  Skrip ini meniru laporan berkala sebuah ESP32 sehingga dasbor bisa
 *  diuji TANPA perangkat nyata: unit menjadi "online", nilai metrik berubah
 *  pelan, dan grafik riwayat temperatur terisi titik baru.
 *
 *  Pemakaian:
 *      php simulasi.php                          # bawaan: 10 laporan @5 detik
 *      php simulasi.php 60                       # 60 laporan
 *      php simulasi.php 20 http://localhost:8000 # tentukan URL server
 *
 *  Server harus berjalan dulu, mis.:
 *      php -S localhost:8000 -t public public/index.php
 *
 *  Pastikan API_KEY sama dengan config/app.php (atau variable lingkungan).
 *  Tekan Ctrl+C untuk menghentikan.
 * ============================================================================
 */

// Ambil konfigurasi (api_key) dari framework.
$cfg = require __DIR__ . '/config/app.php';
$apiKey = (string)($cfg['api_key'] ?? '');

$jumlah = max(1, (int)($argv[1] ?? 10));  // jumlah laporan yang dikirim
$base   = rtrim($argv[2] ?? 'http://localhost:8000', '/');
$url    = $base . '/api/telemetry';
$unitId = 4;                              // unit demo yang terhubung ESP32

// Nilai awal (acakakan bergerak sedikit tiap laporan — random walk).
$volt = 14.8; $cur = 5.5; $temp = 47.0; $soc = 22.0; $ah = 0.10;

echo "Simulasi ESP32 unit #$unitId -> $url ($jumlah laporan)\n";

for ($i = 1; $i <= $jumlah; $i++) {
    // --- Gerakkan nilai sedikit agar grafik terlihat hidup ---------------
    $volt = max(11.8, min(21.0, $volt + (mt_rand(-20, 10) / 100)));
    $cur  = max(0.2, min(18.0, $cur + (mt_rand(-15, 15) / 100)));
    $temp = max(28.0, min(70.0, $temp + (mt_rand(-8, 12) / 100)));
    $soc  = max(5.0, $soc - mt_rand(0, 4) / 100);
    $ah  += mt_rand(1, 6) / 100;

    $body = json_encode([
        'id'                => $unitId,
        'voltage'           => round($volt, 2),
        'current'           => round($cur, 2),
        'temp'              => round($temp, 1),
        'soc'               => round($soc, 1),
        'discharged_ah'     => round($ah, 4),
        'usage_add_minutes' => 1,
    ], JSON_UNESCAPED_SLASHES);

    // --- Kirim POST seperti yang dilakukan sketch ESP32 --------------------
    $ctx = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => "Content-Type: application/json\r\nX-API-Key: " . $apiKey . "\r\n",
        'content' => $body,
        'timeout' => 5,
    ]]);
    $res = @file_get_contents($url, false, $ctx);
    $ok  = $res !== false && str_contains((string)$res, '"ok"');

    printf("[%2d/%2d] %s V · %s A · %s °C  -> %s\n",
        $i, $jumlah, number_format($volt, 2, ',', ''),
        number_format($cur, 2, ',', ''), number_format($temp, 1, ',', ''),
        $ok ? 'OK' : 'GAGAL (server jalan? API key sama?)');

    if ($i < $jumlah) sleep(5);           // jeda 5 detik seperti firmware asli
}
echo "Selesai.\n";
