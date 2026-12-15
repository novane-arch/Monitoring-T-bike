<?php
/* ============================================================================
 *  HALAMAN UTAMA DASBOR — index.php
 * ============================================================================
 *  Alur kerja halaman ini:
 *  1. PHP memuat seluruh data armada dari SQLite (fleet_data()).
 *  2. Data ditanam ke dalam <script type="application/json" id="boot-data">
 *     supaya dasbor tampil SEKETIKA tanpa menunggu permintaan AJAX pertama.
 *  3. Setelah itu JavaScript (assets/js/app.js) mengambil alih: memperbarui
 *     tampilan setiap beberapa detik dari api.php?action=list.
 *
 *  Struktur HTML sengaja dibuat semantik (header, aside, section, ul)
 *  agar mudah dibaca dan ramah pembaca layar.
 * ==========================================================================*/

require_once __DIR__ . '/includes/db.php';         // koneksi + pembuatan database otomatis
require_once __DIR__ . '/includes/battery.php';    // rumus indeks kesehatan baterai
require_once __DIR__ . '/includes/telemetry.php';  // evaluasi status telemetri
require_once __DIR__ . '/config.php';              // APP_NAME, REFRESH_SECONDS, dll.

// Data awal seluruh armada (dipakai untuk render pertama).
$units = fleet_data(db());

// Enkode ke JSON dengan flag HEX agar karakter <, >, &, ' , " di nama unit
// tidak bisa "kabur" keluar tag <script> (proteksi XSS).
$boot = json_encode(
    $units,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
) ?: '[]';
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars(APP_NAME) ?></title>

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

<!-- Gaya utama (tema terang & gelap dikelola lewat CSS variables). -->
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body data-refresh="<?= (int)REFRESH_SECONDS ?>">

<!-- Tautan lompat untuk pengguna pembaca layar / navigasi keyboard. -->
<a class="skip" href="#detail">Langsung ke detail unit</a>

<!-- ======================================================================
     BAGIAN 1 — HEADER: logo, judul, statistik armada, tombol tema
     ====================================================================== -->
<header class="topbar">
  <div class="brand">
    <!-- Logo petir di dalam kotak teal membulat. -->
    <span class="logo" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="26" height="26" fill="currentColor">
        <path d="M13 2 4.9 13.4c-.3.4 0 .9.5.9H11l-1.8 7.3c-.1.5.5.9.9.5l8.6-11.5c.3-.4 0-.9-.5-.9H13l1.5-7.2c.1-.5-.5-.9-1.1-.6Z"/>
      </svg>
    </span>
    <div>
      <h1><?= htmlspecialchars(APP_NAME) ?></h1>
      <p class="tagline">Dasbor telemetri armada &amp; kesehatan baterai</p>
    </div>
  </div>

  <div class="top-actions">
    <!-- Ringkasan armada: jumlah unit, waspada, bahaya (diisi JavaScript). -->
    <div class="stats" id="stats" aria-live="polite"></div>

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

<!-- ======================================================================
     BAGIAN 2 — TATA LETAK DUA KOLOM: panel unit (kiri) + detail (kanan)
     ====================================================================== -->
<main class="layout">

  <!-- ---------- Panel kiri: daftar seluruh unit armada ------------------- -->
  <aside class="panel fleet" aria-label="Daftar unit">
    <div class="fleet-head">
      <h2>Unit</h2>
      <!-- Tombol tambah unit -> membuka form modal (lihat app.js). -->
      <button class="btn ghost sm" id="btnNew" type="button">
        <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true"><path d="M11 5h2v6h6v2h-6v6h-2v-6H5v-2h6z"/></svg>
        Tambah unit
      </button>
    </div>
    <!-- Kartu unit ditanam JavaScript ke <ul> ini. -->
    <ul id="unitList" class="unit-list"></ul>
  </aside>

  <!-- ---------- Panel kanan: detail unit terpilih ------------------------- -->
  <section class="detail" id="detail">

    <!-- Banner peringatan besar (BAHAYA / WASPADA); disembunyikan bila sehat. -->
    <div id="banner" class="banner" hidden role="alert"></div>

    <!-- Judul unit + tombol ubah + chip indeks kesehatan baterai. -->
    <div class="detail-head">
      <div class="dh-row">
        <h2 id="unitName">Memuat…</h2>
        <span id="healthChip" class="chip" hidden></span>
        <!-- Tombol ubah data unit terpilih (membuka modal yang sama). -->
        <button class="btn ghost sm" id="btnEdit" type="button">Ubah data</button>
      </div>
      <p class="meta" id="unitMeta"></p>
    </div>

    <!-- Enam kartu metrik: tegangan, arus, temperatur, daya, kapasitas, siklus. -->
    <div class="metrics" id="metrics" aria-label="Metrik telemetri"></div>

    <!-- Baris bawah: grafik riwayat temperatur + daftar peringatan. -->
    <div class="bottom">

      <section class="panel chart-card" aria-label="Grafik riwayat temperatur">
        <h3>Riwayat temperatur</h3>
        <!-- Kanvas digambar manual oleh assets/js/chart.js (tanpa library). -->
        <div class="chart-wrap"><canvas id="chart" role="img" aria-label="Grafik temperatur dari waktu ke waktu"></canvas></div>
        <p class="hint" id="chartNote"></p>
      </section>

      <section class="panel warn-card" aria-label="Peringatan dan status">
        <h3>Peringatan &amp; status</h3>
        <ul id="warnList" class="warn-list"></ul>
      </section>

    </div>
  </section>
</main>

<!-- ======================================================================
     BAGIAN 3 — MODAL FORM DATA UNIT (tambah / ubah / hapus)
     ====================================================================== -->
<div class="modal" id="modal" hidden>
  <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="formTitle">

    <form id="form" autocomplete="off">
      <div class="modal-head">
        <h3 id="formTitle">Data unit</h3>
        <button class="icon-btn" id="btnClose" type="button" aria-label="Tutup form">
          <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M6.4 5 12 10.6 17.6 5 19 6.4 13.4 12 19 17.6 17.6 19 12 13.4 6.4 19 5 17.6 10.6 12 5 6.4Z"/></svg>
        </button>
      </div>

      <!-- Catatan yang tampil ketika data sensor terkunci karena unit
           terhubung ESP32 (nilai sensor hanya boleh datang dari perangkat). -->
      <p class="lock" id="lockNote" hidden>
        Terkunci: tegangan, SoH, SoC, arus, temperatur, siklus, kapasitas terpakai,
        dan pemakaian mengikuti data ESP32.
      </p>

      <!-- id=0 berarti unit baru; nilai lain berarti mengubah unit tersebut. -->
      <input type="hidden" name="id" value="0">

      <div class="row2">
        <label>Nama unit<input name="name" type="text" maxlength="60" required></label>
        <label>Plat / kode<input name="plate" type="text" maxlength="20"></label>
      </div>

      <!-- Slider dengan <output> yang menampilkan nilai saat ini. -->
      <label>Tegangan <output data-for="voltage">18,0</output> V
        <input name="voltage" type="range" min="5" max="24" step="0.1" value="18"></label>
      <label>SoH kapasitas <output data-for="soh">100</output>%
        <input name="soh" type="range" min="0" max="100" step="1" value="100"></label>
      <label>SoC saat ini <output data-for="soc">80</output>%
        <input name="soc" type="range" min="0" max="100" step="1" value="80"></label>
      <label>Arus <output data-for="current">0</output> A
        <input name="current" type="range" min="0" max="40" step="0.5" value="0"></label>
      <label>Temperatur <output data-for="temp">28</output> °C
        <input name="temp" type="range" min="-10" max="80" step="0.5" value="28"></label>

      <div class="row3">
        <label>Siklus<input name="cycles" type="number" min="0" step="any" value="0"></label>
        <label>Arus maks (A)<input name="max_current" type="number" min="1" value="20"></label>
        <label>Pemakaian (menit)<input name="usage_minutes" type="number" min="0" value="0"></label>
      </div>
      <div class="row2">
        <label>Kapasitas nominal (Ah)<input name="capacity_ah" type="number" step="any" min="0.1" value="10"></label>
        <label>Kapasitas terpakai (Ah)<input name="discharged_ah" type="number" min="0" step="0.01" value="0"></label>
      </div>
      <div class="row2">
        <label>Latitude<input name="lat" type="number" step="any" value="-7.4478"></label>
        <label>Longitude<input name="lng" type="number" step="any" value="112.7183"></label>
      </div>

      <!-- Keterangan tambahan tentang SoH (diisi app.js). -->
      <p class="hint" id="sohNote"></p>
      <!-- Pratinjau indeks kesehatan baterai, diperbarui saat slider digeser. -->
      <p class="hint" id="healthNote"></p>

      <div class="actions">
        <button class="btn" type="submit">Simpan data</button>
        <button class="btn ghost" id="btnCancel" type="button">Batal</button>
        <button class="btn danger" id="btnUnlink" type="button" hidden>Lepas ESP32</button>
        <button class="btn danger" id="btnDelete" type="button" hidden>Hapus unit</button>
      </div>
      <p class="hint" id="msg" role="status"></p>
    </form>

  </div>
</div>

<!-- ======================================================================
     BAGIAN 4 — DATA AWAL & SKRIP
     ====================================================================== -->

<!-- Data armada hasil render PHP di atas; dibaca sekali oleh app.js. -->
<script id="boot-data" type="application/json"><?= $boot ?></script>

<!-- Pengelola tema terang/gelap (harap dimuat sebelum app.js). -->
<script src="assets/js/theme.js"></script>
<!-- Penggambar grafik kanvas ringan (tanpa library eksternal). -->
<script src="assets/js/chart.js"></script>
<!-- Logika dasbor utama. -->
<script src="assets/js/app.js"></script>
</body>
</html>
