<?php
/**
 * ============================================================================
 *  KONFIGURASI APLIKASI — config/app.php
 * ============================================================================
 *  Seluruh pengaturan global aplikasi dikumpulkan di sini sebagai array.
 *  Nilainya bisa dibaca dari mana saja dengan:
 *
 *      \Core\App::config('nama_kunci')        // mis. 'name'
 *      \Core\App::config('db.path')           // kunci bertitik untuk sub-array
 *
 *  Catatan keamanan:
 *  - api_key dipakai perangkat ESP32 untuk mengirim telemetri. Saat di-hosting
 *    (mis. Railway), nilainya bisa diberikan lewat variable lingkungan API_KEY
 *    di dashboard -> Variables, sehingga kunci rahasia tidak tertulis di kode.
 * ============================================================================
 */

return [
    /** Nama aplikasi — tampil di judul tab dan header dasbor. */
    'name'            => 'Pantau Sepeda Listrik',

    /**
     * Kunci rahasia API telemetri.
     * ESP32 harus mengirim header "X-API-Key" dengan nilai yang SAMA persis
     * agar laporannya diterima oleh rute POST /api/telemetry.
     * Contoh nilai aman: php -r "echo bin2hex(random_bytes(24));"
     */
    'api_key'         => getenv('API_KEY') ?: '23126264dc9aabffde7979e3218fa31140ddb776ad3b7c1e',

    /** Interval pembaruan otomatis dasbor (detik) — dipakai polling JavaScript. */
    'refresh_seconds' => 10,

    /**
     * Interval LIVE dasbor (milidetik): seberapa sering browser menanyakan
     * "ada data baru?" ke /api/live. 1000 = 1 detik. Permintaannya sangat
     * ringan bila belum ada data baru.
     */
    'live_ms'         => 1000,

    /**
     * Jarak minimal antar titik RIWAYAT per unit (detik). ESP32 boleh melapor
     * tiap 1 detik (kartu dasbor ikut live), tapi riwayat/grafik/laporan
     * hanya menyimpan satu titik tiap 5 detik agar database tetap ramping.
     */
    'history_seconds' => 5,

    /** Sebuah unit dianggap "online" bila ESP32 mengirim data dalam rentang ini (detik). */
    'online_window'   => 30,

    /**
     * Zona waktu aplikasi — dipakai oleh fungsi tanggal PHP di halaman
     * Riwayat & Laporan (filter rentang tanggal, format waktu di export).
     * Daftar zona yang valid: https://www.php.net/manual/id/timezones.php
     */
    'timezone'        => 'Asia/Jakarta',

    /** Lokasi berkas database SQLite (folder-nya dibuat otomatis bila belum ada). */
    'db'              => [
        'path' => dirname(__DIR__) . '/data/ebike.sqlite',
    ],
];
