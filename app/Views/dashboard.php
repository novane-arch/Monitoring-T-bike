<?php
/**
 * ============================================================================
 *  HALAMAN DASBOR — app/Views/dashboard.php
 * ============================================================================
 *  Alur kerja halaman ini:
 *  1. Controller sudah menyiapkan $bootJson (seluruh armada, format JSON).
 *  2. Data ditanam ke <script type="application/json" id="boot-data">
 *     supaya dasbor tampil SEKETIKA tanpa menunggu permintaan AJAX pertama.
 *  3. Setelah itu JavaScript (assets/js/app.js) mengambil alih: memperbarui
 *     tampilan setiap beberapa detik dari /api/list.
 *
 *  Struktur HTML sengaja dibuat semantik (header, aside, section, ul)
 *  agar mudah dibaca dan ramah pembaca layar.
 *
 *  Variabel yang diharapkan (dari DashboardController):
 *    $appName        nama aplikasi (header dasbor)
 *    $bootJson       data armada awal (string JSON)
 *  Variabel otomatis dari View::render():
 *    $base           path dasar URL (untuk aset)
 * ==========================================================================*/

$layout = 'layout';   // bungkus konten ini dengan app/Views/layout.php
?>
<!-- Tautan lompat untuk pengguna pembaca layar / navigasi keyboard. -->
<a class="skip" href="#detail">Langsung ke detail unit</a>

<!-- ======================================================================
     BAGIAN 1 — HEADER: logo, judul, navigasi, statistik armada, tombol tema
     Kini memakai PARTIAL bersama (app/Views/partials/topbar.php) supaya
     menu navigasi Dasbor / Riwayat & Laporan tampil seragam di semua
     halaman. $showStats = true -> ringkasan armada diisi app.js.
     ====================================================================== -->
<?php
$active    = 'dasbor';
$showStats = true;
require \Core\App::path('app/Views/partials/topbar.php');
?>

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

<!-- Data armada hasil render PHP; dibaca sekali oleh app.js. -->
<script id="boot-data" type="application/json"><?= $bootJson ?></script>

<!-- Pengelola tema terang/gelap (harap dimuat sebelum app.js). -->
<script src="<?= e($base) ?>/assets/js/theme.js"></script>
<!-- Penggambar grafik kanvas ringan (tanpa library eksternal). -->
<script src="<?= e($base) ?>/assets/js/chart.js"></script>
<!-- Logika dasbor utama. -->
<script src="<?= e($base) ?>/assets/js/app.js"></script>
