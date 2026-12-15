<?php
/**
 * ============================================================================
 *  FRONT CONTROLLER — public/index.php
 * ============================================================================
 *  Ini SATU-SATUNYA berkas PHP yang boleh diakses langsung oleh browser.
 *  Pola ini disebut "front controller": semua permintaan masuk lewat satu
 *  pintu, lalu Router yang memutuskan controller mana yang berjalan.
 *
 *  Keuntungan dibanding struktur lama (satu berkas PHP per halaman):
 *   - seluruh kode aplikasi berada DI LUAR document root (lebih aman);
 *   - satu tempat untuk bootstrapping (config, autoloader);
 *   - URL bersih: /api/list alih-alih /api.php?action=list.
 *
 *  Cara menjalankan:
 *   - Server bawaan PHP : php -S localhost:8000 -t public public/index.php
 *   - Apache (XAMPP)     : arahkan document root ke folder public/,
 *                          atau letakkan folder proyek di htdocs dan
 *                          akses http://localhost/ebike-monitor/public/
 *                          (berkas .htaccess di sini mengurus URL bersih).
 *   - Railway            : startCommand sudah diatur di railway.json.
 * ============================================================================
 */

// ---- 1. Berkas statis: biarkan server yang menyajikannya ------------------
// Baris ini hanya berpengaruh saat memakai server bawaan PHP (`php -S`):
// bila yang diminta adalah berkas nyata (CSS/JS/gambar), kembalikan false
// agar server menyajikan berkas itu tanpa menjalankan framework.
$uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');
if ($uri === '/index.php') $uri = '/';          // akses /index.php = akses /
if ($uri !== '/' && is_file(__DIR__ . $uri)) {
    return false;
}

// ---- 2. Nyalakan framework lalu tangani permintaan -------------------------
// App.php = inti framework (config + autoloader + router).
require dirname(__DIR__) . '/core/App.php';
// helpers.php = fungsi bantu global, mis. e() untuk escape HTML di template.
// Dimuat terpisah karena fungsi di berkas ber-namespace tidak menjadi global.
require dirname(__DIR__) . '/core/helpers.php';

\Core\App::boot(dirname(__DIR__))->run();
