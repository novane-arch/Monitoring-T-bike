<?php
/**
 * ============================================================================
 *  CONTROLLER DASBOR — app/Controllers/DashboardController.php
 * ============================================================================
 *  Menangani halaman web (HTML). Saat ini hanya satu halaman: dasbor utama.
 *
 *  Peran controller: terima permintaan -> minta data ke Model/Service ->
 *  serahkan ke View -> kembalikan HTML. Controller TIDAK berisi query SQL
 *  dan TIDAK berisi rumus bisnis (semuanya ada di Model/Service).
 * ============================================================================
 */

namespace App\Controllers;

use App\Services\TelemetryService;
use Core\App;
use Core\Controller;
use Core\Request;

class DashboardController extends Controller
{
    /**
     * GET / — halaman dasbor utama.
     *
     * Alur:
     *  1. Ambil seluruh armada dari database (sudah diperkaya evaluasi
     *     telemetri + indeks kesehatan oleh TelemetryService).
     *  2. Tanam sebagai JSON ke halaman (boot-data) supaya dasbor tampil
     *     SEKETIKA tanpa menunggu permintaan AJAX pertama.
     *  3. Render template app/Views/dashboard.php (dibungkus layout.php).
     */
    public function index(Request $request): string
    {
        // Data awal seluruh armada untuk render pertama.
        $units = TelemetryService::fleet();

        // Enkode ke JSON dengan flag HEX agar karakter <, >, &, ' , " di nama
        // unit tidak bisa "kabur" keluar tag <script> (proteksi XSS).
        $bootJson = json_encode(
            $units,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
        ) ?: '[]';

        // Variabel ini otomatis tersedia di dalam template dashboard.php.
        return $this->view('dashboard', [
            'appName'        => App::config('name', 'Aplikasi'),
            'pageTitle'      => App::config('name', 'Aplikasi'),
            'refreshSeconds' => (int)App::config('refresh_seconds', 10),
            'liveMs'         => (int)App::config('live_ms', 1000),
            'bootJson'       => $bootJson,
        ]);
    }
}
