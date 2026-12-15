<?php
/**
 * ============================================================================
 *  PARTIAL HEADER — app/Views/partials/topbar.php
 * ============================================================================
 *  "Partial" = potongan template yang dipakai ulang beberapa halaman.
 *  Berkas ini TIDAK dirender lewat View::render() — cukup di-require dari
 *  template halaman (dashboard.php / riwayat.php) supaya variabel halaman
 *  tetap bisa diakses di dalamnya:
 *
 *      $active    = 'dasbor';      // tombol nav yang ditonjolkan
 *      $showStats = true;          // tampilkan ringkasan armada (dasbor saja)
 *      require App::path('app/Views/partials/topbar.php');
 *
 *  Variabel opsional (disediakan controller / fallback otomatis):
 *    $appName  nama aplikasi (judul header)
 *    $base     path dasar URL (otomatis dari View::render)
 * ============================================================================
 */

/** @var string $base */

$active    = $active ?? 'dasbor';                       // 'dasbor' | 'riwayat'
$showStats = $showStats ?? false;                       // ringkasan armada
$appName   = $appName ?? \Core\App::config('name', 'Aplikasi');
?>
<header class="topbar">
  <div class="brand">
    <!-- Logo petir di dalam kotak teal membulat. -->
    <span class="logo" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="26" height="26" fill="currentColor">
        <path d="M13 2 4.9 13.4c-.3.4 0 .9.5.9H11l-1.8 7.3c-.1.5.5.9.9.5l8.6-11.5c.3-.4 0-.9-.5-.9H13l1.5-7.2c.1-.5-.5-.9-1.1-.6Z"/>
      </svg>
    </span>
    <div>
      <h1><?= e($appName) ?></h1>
      <p class="tagline">Dasbor telemetri armada &amp; kesehatan baterai</p>
    </div>
  </div>

  <!-- Navigasi antar halaman: halaman aktif ditonjolkan. -->
  <nav class="topnav" aria-label="Navigasi utama">
    <a href="<?= e($base) ?>/"
       class="<?= $active === 'dasbor' ? 'active' : '' ?>"
       <?= $active === 'dasbor' ? 'aria-current="page"' : '' ?>>Dasbor</a>
    <a href="<?= e($base) ?>/riwayat"
       class="<?= $active === 'riwayat' ? 'active' : '' ?>"
       <?= $active === 'riwayat' ? 'aria-current="page"' : '' ?>>Riwayat &amp; Laporan</a>
  </nav>

  <div class="top-actions">
    <?php if ($showStats): ?>
      <!-- Ringkasan armada: jumlah unit, waspada, bahaya (diisi app.js). -->
      <div class="stats" id="stats" aria-live="polite"></div>
      <!-- Indikator koneksi LIVE (kelas & teks diatur app.js: live / lost / pause). -->
      <span class="live" id="live" data-state="pause" title="Status pembaruan data">
        <i aria-hidden="true"></i><b id="liveText">…</b>
      </span>
    <?php endif; ?>

    <!-- Tombol pengalih tema terang/gelap (logika di assets/js/theme.js). -->
    <button class="btn theme-toggle" id="themeToggle" type="button" aria-pressed="false" title="Ganti tema terang/gelap">
      <!-- Ikon bulan (tampil saat tema terang: klik untuk menggelapkan) -->
      <svg class="ico-moon" viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true">
        <path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z"/>
      </svg>
      <!-- Ikon matahari (tampil saat tema gelap: klik untuk mencerahkan) -->
      <svg class="ico-sun" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
        <circle cx="12" cy="12" r="4"/>
        <path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>
      </svg>
      <span id="themeLabel">Mode gelap</span>
    </button>
  </div>
</header>
