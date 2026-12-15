<?php
/**
 * ============================================================================
 *  PANTAU SEPEDA LISTRIK — BERKAS KONFIGURASI UTAMA
 * ============================================================================
 *  Berkas ini berisi pengaturan global aplikasi.
 *  Ubah nilai di bawah ini sesuai kebutuhan Anda, tidak perlu menyentuh
 *  berkas lain.
 *
 *  Catatan keamanan:
 *  - API_KEY dipakai oleh perangkat ESP32 untuk mengirim telemetri.
 *  - Ganti nilainya dengan string acak yang panjang, lalu samakan dengan
 *    konstanta API_KEY di sketch ESP32 (esp32/esp32_ebike/esp32_ebike.ino).
 * ============================================================================
 */

/** Nama aplikasi — tampil di judul halaman dan header dasbor. */
const APP_NAME = 'Pantau Sepeda Listrik';

/**
 * Kunci rahasia API telemetri.
 * ESP32 harus mengirim header "X-API-Key" dengan nilai yang SAMA persis
 * agar laporan telemetrinya diterima oleh api.php?action=telemetry.
 * Contoh nilai aman: bin2hex(random_bytes(24))
 */
const API_KEY = 'ganti-dengan-kunci-rahasia';

/**
 * Interval pembaruan otomatis dasbor (detik).
 * Dipakai JavaScript untuk mempoll api.php?action=list secara berkala.
 */
const REFRESH_SECONDS = 10;

/**
 * Sebuah unit dianggap "online" bila ESP32-nya mengirim data
 * dalam rentang waktu ini (detik) sejak laporan terakhir.
 */
const ONLINE_WINDOW = 30;
