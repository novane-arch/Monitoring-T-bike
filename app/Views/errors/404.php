<?php
/**
 * ============================================================================
 *  HALAMAN 404 — app/Views/errors/404.php
 * ============================================================================
 *  Ditampilkan bila URL tidak cocok dengan rute mana pun (untuk permintaan
 *  non-API; permintaan /api/... dijawab JSON oleh Router).
 *  Halaman ini berdiri sendiri (tidak memakai layout utama).
 *
 *  Variabel yang diharapkan: $path (path yang diminta).
 *  Variabel otomatis: $base (path dasar URL).
 * ============================================================================
 */

/** @var string $path */
/** @var string $base */
$pageTitle = 'Halaman tidak ditemukan';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?></title>
<style>
  /* Gaya ringan mengikuti nuansa aplikasi (fon membulat + aksen teal). */
  body { margin: 0; min-height: 100vh; display: grid; place-items: center;
         font-family: 'Nunito', system-ui, sans-serif; background: #f1f5f4; color: #24352f; }
  .box { text-align: center; padding: 2rem; }
  .kode { font-size: 4.5rem; font-weight: 900; color: #0d9488; margin: 0; }
  .jalur { background: #ffffff; border: 1px solid #d7e2de; border-radius: .5rem;
           padding: .3rem .7rem; font-family: monospace; }
  a { color: #0d9488; font-weight: 700; }
  @media (prefers-color-scheme: dark) {
    body { background: #0f1512; color: #d7e2de; }
    .jalur { background: #17211d; border-color: #24352f; }
  }
</style>
</head>
<body>
  <main class="box">
    <p class="kode">404</p>
    <h1>Halaman tidak ditemukan</h1>
    <p>Alamat <span class="jalur"><?= e($path) ?></span> tidak cocok dengan rute mana pun.</p>
    <p><a href="<?= e($base) ?>/">Kembali ke dasbor</a></p>
  </main>
</body>
</html>
