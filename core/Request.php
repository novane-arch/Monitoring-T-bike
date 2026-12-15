<?php
/**
 * ============================================================================
 *  OBJEK PERMINTAAN — core/Request.php
 * ============================================================================
 *  Membungkus superglobal PHP ($_GET, $_POST, $_SERVER) menjadi satu objek
 *  rapi yang diterima setiap method controller:
 *
 *      $request->path()                // "/api/history/4"
 *      $request->method()              // "GET" / "POST"
 *      $request->param('id')           // "4"            (dari rute {id})
 *      $request->query('page')         // dari ?page=...
 *      $request->input('voltage')      // dari body JSON / form
 *      $request->body()                // seluruh body sebagai array
 *      $request->header('X-API-Key')   // header permintaan
 *
 *  Keuntungan: controller tidak menyentuh superglobal secara langsung,
 *  sehingga mudah dibaca dan diuji.
 * ============================================================================
 */

namespace Core;

final class Request
{
    /** Parameter path hasil pencocokan rute, mis. ['id' => '4']. */
    private array $params = [];

    /** Cache hasil parsing body — php://input hanya bisa dibaca sekali. */
    private ?array $bodyCache = null;

    /* ---- Baris permintaan -------------------------------------------------- */

    /** Metode HTTP huruf besar; HEAD diperlakukan sebagai GET. */
    public function method(): string
    {
        $m = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        return $m === 'HEAD' ? 'GET' : $m;
    }

    /**
     * Path URL relatif terhadap APLIKASI (bukan server), tanpa query string
     * dan tanpa slash penutup. Contoh:
     *
     *   "/"                          -> "/"
     *   "/api/list?page=2"           -> "/api/list"
     *   "/index.php"                 -> "/"            (akses langsung front controller)
     *   "/ebike-monitor/public/api/list" (sub-folder) -> "/api/list"
     */
    public function path(): string
    {
        $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');

        // ---- 1. Buang prefiks sub-folder bila aplikasi tidak di akar server --
        // Contoh XAMPP: aplikasi di htdocs/ebike-monitor/public/, maka
        // basePath() = "/ebike-monitor/public" dan perlu dibuang dari path
        // agar rute ("/api/list", "/") tetap cocok.
        $base = App::basePath();
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }

        // ---- 2. Normalisasi ------------------------------------------------------
        if ($path === '/index.php' || $path === '') $path = '/';   // /index.php = /
        if ($path !== '/' && str_ends_with($path, '/')) $path = rtrim($path, '/');

        return $path === '' ? '/' : $path;
    }

    /* ---- Data masukan -------------------------------------------------------- */

    /** Satu nilai query string (?kunci=nilai). */
    public function query(string $key, mixed $default = null): mixed
    {
        return $_GET[$key] ?? $default;
    }

    /**
     * Seluruh query string sebagai array asosiatif.
     * Dipakai misalnya untuk meneruskan sekumpulan filter (?unit=&from=&to=)
     * ke lapisan model tanpa harus menyebutkan kuncinya satu per satu.
     */
    public function queryAll(): array
    {
        return $_GET;
    }

    /**
     * Seluruh body permintaan sebagai array.
     * Body JSON (Content-Type: application/json) dipakai oleh JavaScript
     * dasbor dan perangkat ESP32; body form biasa tetap didukung.
     */
    public function body(): array
    {
        if ($this->bodyCache !== null) return $this->bodyCache;

        $contentType = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input') ?: '';
            $this->bodyCache = json_decode($raw, true) ?: [];
        } else {
            $this->bodyCache = $_POST;    // form-encoded (jarang dipakai di sini)
        }
        return $this->bodyCache;
    }

    /** Satu nilai dari body. */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body()[$key] ?? $default;
    }

    /* ---- Header & parameter rute ---------------------------------------------- */

    /**
     * Header permintaan.
     * Contoh: header('X-API-Key') membaca $_SERVER['HTTP_X_API_KEY'].
     */
    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return $_SERVER[$key] ?? null;
    }

    /** Parameter rute: param('id') untuk pola /api/history/{id}. */
    public function param(string $name, ?string $default = null): ?string
    {
        return $this->params[$name] ?? $default;
    }

    /** Dipanggil Router setelah rute cocok (bukan untuk dipakai aplikasi). */
    public function setParams(array $params): void
    {
        $this->params = $params;
    }
}
