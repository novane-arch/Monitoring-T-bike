<?php
/**
 * ============================================================================
 *  TATA LETAK UTAMA — app/Views/layout.php
 * ============================================================================
 *  Kerangka HTML yang membingkai semua halaman: <head> (meta, tema, fon,
 *  stylesheet) dan pembuka/penutup <body>. Template halaman menandai bahwa
 *  ia ingin dibungkus layout ini dengan menulis variabel
 *      $layout = 'layout';
 *  (di dalam tag PHP pembuka template).
 *
 *  Hasil render halaman otomatis tersedia di sini sebagai $content.
 *
 *  Variabel yang diharapkan (dikirim controller):
 *    $pageTitle      judul tab browser
 *    $refreshSeconds (opsional) interval polling dasbor -> data-refresh
 *    $liveMs         (opsional) interval LIVE dasbor (ms)  -> data-live
 *  Variabel otomatis (disediakan View::render):
 *    $content        hasil render template halaman
 *    $base           path dasar URL (aman untuk sub-folder)
 * ============================================================================
 */

/** @var string $content */
/** @var string $base */
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle ?? 'Aplikasi') ?></title>

<!-- Skrip kecil SEBELUM stylesheet: terapkan tema tersimpan agar halaman
     tidak berkedip dengan tema yang salah saat dimuat (anti-FOUC). -->
<script>
(function () {
  var t = localStorage.getItem('tema');                 // pilihan pengguna
  if (t !== 'light' && t !== 'dark') {                  // belum pernah memilih?
    t = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }
  document.documentElement.dataset.theme = t;           // terapkan ke <html>
})();
</script>

<!-- Fon utama: Nunito (gaya membulat seperti desain referensi).
     Bila tidak ada koneksi internet, otomatis jatuh ke fon sistem. -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800;900&display=swap" rel="stylesheet">

<!-- Gaya utama (tema terang & gelap dikelola lewat CSS variables).
     $base memastikan path tetap benar walau aplikasi berada di sub-folder. -->
<link rel="stylesheet" href="<?= e($base) ?>/assets/css/style.css">

<!-- Path dasar untuk JavaScript (dipakai app.js saat memanggil /api/...). -->
<script>window.APP_BASE = <?= json_encode($base) ?>;</script>
</head>
<body<?= isset($refreshSeconds) ? ' data-refresh="' . (int)$refreshSeconds . '"' : '' ?><?= isset($liveMs) ? ' data-live="' . (int)$liveMs . '"' : '' ?>>

<!-- Semua halaman ditempel di sini. -->
<?= $content ?>

</body>
</html>
