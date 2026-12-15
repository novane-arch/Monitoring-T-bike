<?php
/**
 * ============================================================================
 *  PETA RUTE — config/routes.php
 * ============================================================================
 *  Menghubungkan URL + metode HTTP dengan method controller:
 *
 *      $router->get('/api/list', 'ApiController@list');
 *                                    ^kelas        ^method
 *
 *  Segmen {nama} menangkap satu bagian path:
 *      /api/history/4  cocok dengan pola /api/history/{id}  ->  param('id') = "4"
 *
 *  Berkas ini dimuat oleh App::run() dan menerima variabel $router
 *  yang sudah siap pakai (lihat @var di bawah).
 * ============================================================================
 */

/** @var Core\Router $router Router yang disiapkan oleh framework. */

/* ---- Halaman web (dijawab HTML) ------------------------------------------ */

$router->get('/',           'DashboardController@index');  // halaman dasbor utama
$router->get('/riwayat',    'RiwayatController@index');    // halaman riwayat & laporan

/* ---- Halaman khusus: unduhan laporan (XLSX / CSV / PDF) ------------------ */
/* Rute ini mengembalikan BERKAS, bukan HTML — filter mengikuti query string  */
/* ?format=xlsx|csv|pdf&unit=&from=&to= (lihat RiwayatController::export).    */

$router->get('/riwayat/export', 'RiwayatController@export');

/* ---- API untuk dasbor (dipanggil JavaScript, dijawab JSON) --------------- */

$router->get('/api/list',          'ApiController@list');     // seluruh armada
$router->get('/api/live',          'ApiController@live');     // pembaruan LIVE (berbasis token)
$router->get('/api/history/{id}',  'ApiController@history');  // riwayat grafik
$router->get('/api/riwayat',       'RiwayatController@data'); // tabel+ringkasan riwayat
$router->post('/api/calc',         'ApiController@calc');     // pratinjau kesehatan
$router->post('/api/save',         'ApiController@save');     // tambah/ubah unit
$router->post('/api/unlink',       'ApiController@unlink');   // lepas tautan ESP32
$router->post('/api/delete',       'ApiController@delete');   // hapus unit

/* ---- API untuk perangkat (dipanggil ESP32, wajib header X-API-Key) ------- */

$router->post('/api/telemetry',    'ApiController@telemetry'); // laporan telemetri
