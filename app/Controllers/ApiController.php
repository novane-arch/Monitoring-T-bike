<?php
/**
 * ============================================================================
 *  CONTROLLER API — app/Controllers/ApiController.php
 * ============================================================================
 *  Semua endpoint JSON: untuk dasbor (JavaScript) dan untuk perangkat ESP32.
 *  Setiap method = satu aksi; pemetaan URL -> method ada di config/routes.php.
 *
 *      GET  /api/list          list()       seluruh armada + status
 *      GET  /api/live          live()       data LIVE: hanya dikirim bila ada perubahan
 *      GET  /api/history/{id}  history()    riwayat telemetri (grafik)
 *      POST /api/calc          calc()       pratinjau indeks kesehatan
 *      POST /api/save          save()       tambah / ubah unit
 *      POST /api/unlink        unlink()     lepas tautan ESP32
 *      POST /api/delete        delete()     hapus unit + riwayat
 *      POST /api/telemetry     telemetry()  laporan ESP32 (wajib X-API-Key)
 *
 *  Controller hanya MENGATUR ALUR; query ada di Unit (model), rumus ada di
 *  BatteryService / TelemetryService.
 * ============================================================================
 */

namespace App\Controllers;

use App\Models\Unit;
use App\Services\BatteryService;
use App\Services\TelemetryService;
use Core\App;
use Core\Controller;
use Core\Request;
use Core\Response;

class ApiController extends Controller
{
    /** GET /api/list — seluruh unit + evaluasi telemetri + indeks kesehatan. */
    public function list(Request $request): Response
    {
        return Response::json(TelemetryService::fleet());
    }

    /**
     * GET /api/live?since=TOKEN — pembaruan LIVE untuk dasbor.
     *
     * Browser memanggil ini sekitar tiap 1 detik. Bila token yang dibawa
     * browser (since) masih sama dengan kondisi server, jawabannya cuma
     * {"changed":false} (beberapa byte, tanpa menghitung evaluasi armada).
     * Begitu ESP32 mengirim data baru, token berubah dan jawabannya memuat
     * seluruh armada + titik riwayat terbaru.
     *
     * Sengaja memakai permintaan singkat (bukan SSE/long-polling): server
     * bawaan PHP di Windows hanya satu thread, koneksi yang ditahan akan
     * memblokir POST dari ESP32.
     */
    public function live(Request $request): Response
    {
        $token = Unit::liveToken((int)App::config('online_window', 30));
        if ((string)$request->query('since', '') === $token) {
            return Response::json(['changed' => false, 'token' => $token]);
        }
        return Response::json([
            'changed' => true,
            'token'   => $token,
            'units'   => TelemetryService::fleet(),
            'points'  => (object)Unit::latestPoints(),
        ]);
    }

    /**
     * GET /api/history/{id} — riwayat telemetri satu unit untuk grafik.
     * 200 titik terakhir, diurut ulang dari terlama ke terbaru.
     */
    public function history(Request $request): Response
    {
        return Response::json(Unit::history((int)$request->param('id', '0')));
    }

    /** POST /api/calc — hitung indeks kesehatan dari isian form (pratinjau). */
    public function calc(Request $request): Response
    {
        return Response::json(BatteryService::health($request->body()));
    }

    /**
     * POST /api/telemetry — laporan berkala dari ESP32 (INA219 + DS18B20).
     * Autentikasi perangkat: header X-API-Key dibandingkan secara
     * konstan-waktu (hash_equals) agar aman dari serangan timing.
     */
    public function telemetry(Request $request): Response
    {
        $serverKey = (string)App::config('api_key');
        $sentKey   = (string)$request->header('X-API-Key');

        // Kunci belum diset di server (kosong) atau tidak cocok -> tolak.
        if ($serverKey === '' || !hash_equals($serverKey, $sentKey)) {
            return Response::json(['error' => 'API key salah'], 401);
        }

        // Cari unit tujuan; harus ada sebelum laporan diproses.
        $unit = Unit::find((int)$request->input('id', 0));
        if (!$unit) {
            return Response::json(['error' => 'Unit tidak ditemukan'], 404);
        }

        // Terapkan laporan: perbarui kolom sensor, estimasi SoH, titik riwayat.
        return Response::json(Unit::applyTelemetry($unit, $request->body()));
    }

    /** POST /api/save — tambah unit baru (id kosong/0) atau ubah unit. */
    public function save(Request $request): Response
    {
        return Response::json(['ok' => true, 'id' => Unit::saveFromForm($request->body())]);
    }

    /** POST /api/unlink — lepas tautan ESP32 (data sensor kembali manual). */
    public function unlink(Request $request): Response
    {
        Unit::unlinkEsp32((int)$request->input('id', 0));
        return Response::json(['ok' => true]);
    }

    /** POST /api/delete — hapus unit beserta seluruh riwayatnya. */
    public function delete(Request $request): Response
    {
        Unit::delete((int)$request->input('id', 0));
        return Response::json(['ok' => true]);
    }
}