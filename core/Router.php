<?php
/**
 * ============================================================================
 *  ROUTER — core/Router.php
 * ============================================================================
 *  Router mencocokkan URL + metode HTTP dengan handler (method controller
 *  atau fungsi anonim), lalu mengeksekusinya.
 *
 *  Cara mendaftarkan rute (dipakai di config/routes.php):
 *
 *      $router->get('/',                 'DashboardController@index');
 *      $router->get('/api/history/{id}', 'ApiController@history');
 *      $router->post('/api/save',        'ApiController@save');
 *
 *  Segmen {nama} menangkap satu bagian path dan tersedia di controller
 *  melalui $request->param('nama'). Contoh: /api/history/4 -> id = "4".
 * ============================================================================
 */

namespace Core;

final class Router
{
    /**
     * Daftar rute terdaftar. Setiap rute berupa:
     * [metode_http, regex_pattern, handler]
     */
    private array $routes = [];

    /* ---- Pendaftaran rute ------------------------------------------------ */

    /** Daftarkan rute untuk metode GET (dan HEAD). */
    public function get(string $pattern, callable|string $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    /** Daftarkan rute untuk metode POST (form / JSON dari JS & ESP32). */
    public function post(string $pattern, callable|string $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    /** Simpan satu rute setelah polanya diubah menjadi regex. */
    private function add(string $method, string $pattern, callable|string $handler): void
    {
        // "/api/history/{id}" -> "#^/api/history/(?<id>[^/]+)$#"
        // (?<id>...) = grup bernama; [^/]+ = segmen apa pun selain garis miring.
        $regex = '#^' . preg_replace(
            '#\{([A-Za-z_][A-Za-z0-9_]*)\}#',
            '(?<$1>[^/]+)',
            $pattern
        ) . '$#';

        $this->routes[] = [$method, $regex, $handler];
    }

    /* ---- Eksekusi --------------------------------------------------------- */

    /**
     * Cocokkan permintaan dengan rute lalu jalankan handler-nya.
     *
     * @return Response|string jawaban siap kirim (objek) atau HTML (string)
     */
    public function dispatch(Request $request): Response|string
    {
        $path   = $request->path();      // mis. "/api/history/4"
        $method = $request->method();    // "GET" atau "POST"

        foreach ($this->routes as [$m, $regex, $handler]) {
            if ($m !== $method) continue;                 // metode tidak cocok
            if (!preg_match($regex, $path, $matches)) continue;   // path tidak cocok

            // Ambil HANYA grup bernama ({id} dst.) sebagai parameter rute.
            $request->setParams(
                array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY)
            );

            return $this->invoke($handler, $request);
        }

        // ---- Tidak ada rute yang cocok -> 404 -------------------------------
        // Permintaan API dijawab JSON, permintaan halaman dijawab HTML.
        if (str_starts_with($path, '/api')) {
            return Response::json(['error' => 'Rute tidak ditemukan'], 404);
        }
        return Response::html(View::render('errors/404', ['path' => $path]), 404);
    }

    /** Panggil handler: bentuk "Controller@method" atau fungsi anonim. */
    private function invoke(callable|string $handler, Request $request): Response|string
    {
        if (is_string($handler)) {
            // "ApiController@list" -> kelas App\Controllers\ApiController
            [$class, $method] = explode('@', $handler);
            $fqcn    = 'App\\Controllers\\' . $class;      // nama kelas lengkap
            $handler = [new $fqcn(), $method];             // [objek, namaMethod]
        }
        return $handler($request);
    }
}
