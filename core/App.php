<?php
/**
 * ============================================================================
 *  INTI FRAMEWORK — core/App.php
 * ============================================================================
 *  App adalah "jantung" framework mini ini (sebut saja NanoPHP).
 *  Tugasnya:
 *
 *    1. Memuat seluruh berkas konfigurasi dari folder config/.
 *    2. Mendaftarkan autoloader kelas sederhana (tanpa Composer):
 *         App\Controllers\X  ->  app/Controllers/X.php
 *         Core\Y             ->  core/Y.php
 *    3. Membuat Router, memuat peta rute, lalu menjalankan request.
 *
 *  SIKLUS HIDUP SATU REQUEST (dari browser sampai jawaban):
 *
 *      browser
 *        -> public/index.php        (front controller)
 *        -> App::boot()             (config + autoloader)
 *        -> App::run()              (Router memilih rute)
 *        -> Controller              (menerima Request)
 *           -> Model / Service      (data + logika bisnis)
 *           -> View                 (template HTML)
 *        -> Response                (dikirim kembali ke browser)
 *
 *  Folder core/ TIDAK bergantung pada aplikasi apa pun — salin folder ini
 *  bersama public/index.php untuk memulai proyek baru dengan framework yang
 *  sama, lalu isi app/ dan config/ sesuai kebutuhan proyek tersebut.
 * ============================================================================
 */

namespace Core;

final class App
{
    /** Seluruh konfigurasi hasil gabungan berkas config/*.php. */
    private static array $config = [];

    /** Path absolut akar proyek (folder yang memuat core/, app/, config/). */
    private static string $root = '';

    /** Router milik instance App yang sedang berjalan. */
    private Router $router;

    /* ======================================================================
     *  BOOTSTRAP
     * ==================================================================== */

    /**
     * Menyiapkan framework: autoloader + konfigurasi.
     * Dipanggil sekali oleh public/index.php.
     *
     * @param string $root path absolut akar proyek
     */
    public static function boot(string $root): self
    {
        self::$root = rtrim($root, '/');

        // ---- Autoloader PSR-4 sederhana -----------------------------------
        // Mengubah nama kelas menjadi lokasi berkas tanpa perlu Composer.
        spl_autoload_register(function (string $class): void {
            $parts = explode('\\', ltrim($class, '\\'));
            $base  = strtolower($parts[0] ?? '');                 // 'app' atau 'core'
            if ($base !== 'app' && $base !== 'core') return;      // bukan kelas proyek ini
            $file = self::$root . '/' . $base . '/'
                  . implode('/', array_slice($parts, 1)) . '.php';
            if (is_file($file)) require $file;
        });

        // ---- Muat konfigurasi ---------------------------------------------
        // Semua berkas config/*.php yang mengembalikan array digabungkan.
        // config/routes.php dilewati karena berkas itu PETA RUTE (dibutuhkan
        // variabel $router yang belum ada saat boot), bukan konfigurasi.
        foreach (glob(self::$root . '/config/*.php') ?: [] as $file) {
            if (basename($file) === 'routes.php') continue;
            /** @var mixed $cfg */
            $cfg = require $file;
            if (is_array($cfg)) self::$config = array_merge(self::$config, $cfg);
        }

        // ---- Zona waktu aplikasi --------------------------------------------
        // Dipakai seluruh fungsi tanggal PHP (date(), strtotime(), date('Z')).
        // Penting untuk halaman Riwayat & Laporan: rentang tanggal yang dipilih
        // pengguna Indonesia harus dimaknai sesuai jam setempat, bukan UTC.
        // Nilai diatur di config/app.php (kunci 'timezone').
        date_default_timezone_set(
            is_string(self::$config['timezone'] ?? null)
                ? (string)self::$config['timezone']
                : 'UTC'
        );

        return new self();
    }

    /** Konstruktor privat — satu-satunya pintu masuk adalah App::boot(). */
    private function __construct()
    {
        $this->router = new Router();
    }

    /* ======================================================================
     *  AKSESOR GLOBAL
     * ==================================================================== */

    /**
     * Ambil nilai konfigurasi dengan kunci bertitik.
     * Contoh: App::config('db.path')  ->  $config['db']['path']
     *
     * @param mixed $default nilai pengganti bila kunci tidak ada
     */
    public static function config(string $key, mixed $default = null): mixed
    {
        $value = self::$config;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) return $default;
            $value = $value[$part];
        }
        return $value;
    }

    /** Path absolut di dalam proyek. Contoh: App::path('app/Views'). */
    public static function path(string $relative = ''): string
    {
        return self::$root . '/' . ltrim($relative, '/');
    }

    /**
     * Path dasar URL aplikasi (untuk aset & tautan agar tetap benar walau
     * aplikasi dipasang di sub-folder, mis. http://localhost/ebike-monitor/public).
     *
     * Contoh: SCRIPT_NAME "/ebike-monitor/public/index.php" -> "/ebike-monitor/public"
     *         SCRIPT_NAME "/index.php"                        -> ""
     */
    public static function basePath(): string
    {
        $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
        return rtrim($dir, '/');
    }

    /* ======================================================================
     *  JALANKAN APLIKASI
     * ==================================================================== */

    /** Proses permintaan HTTP yang sedang berjalan hingga jawaban terkirim. */
    public function run(): void
    {
        $request = new Request();

        try {
            // Muat peta rute: berkas routes.php bekerja dengan $router yang
            // sudah disiapkan di sini (pola "script closure" sederhana).
            $router = $this->router;
            require App::path('config/routes.php');

            // Cocokkan URL dengan rute lalu panggil handler-nya.
            $result = $this->router->dispatch($request);

            // Handler boleh mengembalikan string (HTML) atau objek Response.
            if ($result instanceof Response) $result->send();
            elseif (is_string($result) && $result !== '') echo $result;

        } catch (\Throwable $e) {
            // Kesalahan tak terduga (mis. folder data/ tidak dapat ditulis).
            // Buang buffer output parsial agar jawaban error tetap bersih.
            while (ob_get_level() > 0) ob_end_clean();

            $msg = 'Kesalahan server: ' . $e->getMessage();
            if (str_starts_with($request->path(), '/api')) {
                Response::json(['error' => $msg], 500)->send();      // API -> JSON
            } else {
                Response::html(                                        // halaman -> HTML
                    '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8">'
                    . '<title>Kesalahan server</title></head><body style="font-family:sans-serif;'
                    . 'padding:2rem;color:#b91c1c"><h1>500 — Kesalahan server</h1>'
                    . '<p>' . htmlspecialchars($msg) . '</p>'
                    . '<p><a href="' . htmlspecialchars(self::basePath() . '/') . '">Kembali ke dasbor</a></p>'
                    . '</body></html>', 500)->send();
            }
        }
    }
}

/*
 * Catatan: fungsi bantu global e() tidak didefinisikan di sini. Karena berkas
 * ini berada dalam namespace Core, fungsi apa pun yang dideklarasikan di
 * dalamnya otomatis menjadi Core\namaFungsi, bukan fungsi global. Fungsi e()
 * yang dipakai template berada di core/helpers.php (tanpa namespace) yang
 * dimuat oleh public/index.php.
 */
