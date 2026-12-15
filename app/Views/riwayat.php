<?php
/**
 * ============================================================================
 *  HALAMAN RIWAYAT & LAPORAN — app/Views/riwayat.php
 * ============================================================================
 *  Halaman kedua aplikasi sekaligus CONTOH nyata menambah halaman pada
 *  framework (dokumentasi langkah demi langkah: README bagian 7).
 *
 *  PEMBAGIAN KERJA server vs browser:
 *    - PHP merender KERANGKA: header (partial topbar), form filter dengan
 *      daftar unit + tanggal bawaan (7 hari terakhir), dan tabel kosong;
 *    - assets/js/riwayat.js mengambil isi dari /api/riwayat setiap filter
 *      berubah, lalu mengisi kartu statistik, baris tabel, dan navigasi
 *      halaman;
 *    - tombol "Unduh laporan" hanyalah tautan ke /riwayat/export dengan
 *      query string filter yang sama — berkas dibuat sepenuhnya di server.
 *
 *  Variabel yang diharapkan (dari RiwayatController@index):
 *    $appName   nama aplikasi        $units   daftar unit (dropdown)
 *    $filters   filter bawaan (from_s, to_s)
 *  Otomatis dari View::render(): $base, $layout
 * ==========================================================================*/

$layout = 'layout';   // bungkus konten ini dengan app/Views/layout.php

/* Header bersama (navigasi + tombol tema). Lihat partial untuk penjelasan. */
$active    = 'riwayat';
$showStats = false;
require \Core\App::path('app/Views/partials/topbar.php');
?>

<!-- Tautan lompat untuk pengguna pembaca layar / navigasi keyboard. -->
<a class="skip" href="#tabel-riwayat">Langsung ke tabel riwayat</a>

<main class="report">

  <!-- ======================================================================
       BAGIAN 1 — FILTER + TOMBOL UNDUH LAPORAN
       ====================================================================== -->
  <section class="panel filters" aria-label="Filter riwayat dan unduh laporan">

    <!-- Form tidak dikirim ke server: JavaScript yang membaca isinya,
         memanggil /api/riwayat, lalu memperbarui tabel (tanpa muat ulang). -->
    <form id="filterForm" autocomplete="off">

      <div class="f-fields">
        <label class="field">Unit
          <select id="fUnit" name="unit">
            <option value="0">Semua unit</option>
            <?php foreach ($units as $u): ?>
              <option value="<?= (int)$u['id'] ?>"
                <?= (int)($filters['unit'] ?? 0) === (int)$u['id'] ? 'selected' : '' ?>>
                <?= e($u['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </label>

        <label class="field">Dari tanggal
          <input type="date" id="fFrom" name="from" value="<?= e($filters['from_s'] ?? '') ?>">
        </label>

        <label class="field">Sampai tanggal
          <input type="date" id="fTo" name="to" value="<?= e($filters['to_s'] ?? '') ?>">
        </label>

        <div class="f-actions">
          <button class="btn" type="submit">
            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.8-3.8"/></svg>
            Terapkan
          </button>
          <button class="btn ghost" type="button" id="btnReset">Reset</button>
        </div>
      </div>

      <div class="f-row2">
        <!-- Pintasan rentang: mengisi kedua input tanggal lalu memuat ulang. -->
        <div class="presets" id="presets">
          <span class="hint">Pintasan:</span>
          <button type="button" class="chip-btn" data-days="0">Hari ini</button>
          <button type="button" class="chip-btn" data-days="6">7 hari</button>
          <button type="button" class="chip-btn" data-days="29">30 hari</button>
          <button type="button" class="chip-btn" data-days="">Semua waktu</button>
        </div>

        <!-- Tombol unduh: tautan biasa; href diperbarui riwayat.js agar
             selalu membawa filter yang sedang aktif. -->
        <div class="exports">
          <span class="hint">Unduh laporan:</span>
          <a class="btn excel" id="exXlsx" href="#">
            <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6Zm0 2.5L18.5 9H14V4.5ZM7.5 12h9v2h-9v-2Zm0 4h9v2h-9v-2Z"/></svg>
            Excel (.xlsx)
          </a>
          <a class="btn csv" id="exCsv" href="#">
            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M8 2h8M4 6h16M6 6l1.2 14a2 2 0 0 0 2 1.8h5.6a2 2 0 0 0 2-1.8L18 6"/></svg>
            CSV
          </a>
          <a class="btn pdf" id="exPdf" href="#">
            <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true"><path d="M6 2h8l6 6v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Zm7 1.5V9h5.5L13 3.5ZM7.5 12h4.2c.9 0 1.6.2 2.1.7.5.4.7 1 .7 1.8 0 .6-.1 1.1-.4 1.5-.3.4-.7.7-1.2.8l1.7 3.2h-1.6l-1.5-3h-1.5v3H7.5v-8Zm1.4 1.3v2.4h1.5c.4 0 .8-.1 1-.3.2-.2.4-.5.4-.9s-.1-.7-.4-.9c-.2-.2-.6-.3-1-.3H8.9Z"/></svg>
            PDF
          </a>
        </div>
      </div>
    </form>
  </section>

  <!-- ======================================================================
       BAGIAN 2 — KARTU RINGKASAN STATISTIK (diisi JavaScript)
       ====================================================================== -->
  <section class="report-stats" id="reportStats" aria-label="Ringkasan statistik rentang"></section>

  <!-- ======================================================================
       BAGIAN 3 — TABEL RIWAYAT + NAVIGASI HALAMAN
       ====================================================================== -->
  <section class="panel table-card" id="tabel-riwayat" aria-label="Tabel riwayat telemetri">

    <div class="table-head">
      <h2>Riwayat telemetri</h2>
      <p class="hint" id="tableInfo">Memuat data…</p>
    </div>

    <!-- Pembungkus bergulir: tabel tetap rapi di layar sempit. -->
    <div class="table-wrap">
      <table class="data" id="histTable">
        <thead>
          <tr>
            <th scope="col" class="ta-l">Waktu</th>
            <th scope="col" class="ta-l">Unit</th>
            <th scope="col">Tegangan (V)</th>
            <th scope="col">Arus (A)</th>
            <th scope="col">Daya (W)</th>
            <th scope="col">SoC (%)</th>
            <th scope="col">Suhu (°C)</th>
            <th scope="col">Indeks Kesehatan</th>
          </tr>
        </thead>
        <!-- Baris data ditanam riwayat.js (selalu lewat textContent). -->
        <tbody id="histBody"></tbody>
      </table>
    </div>

    <div class="table-foot">
      <label class="per-field">Baris/halaman
        <select id="perPage">
          <option value="25" selected>25</option>
          <option value="50">50</option>
          <option value="100">100</option>
        </select>
      </label>

      <nav class="pager" aria-label="Navigasi halaman tabel">
        <button class="btn ghost sm" id="pgPrev" type="button">Sebelumnya</button>
        <span class="hint" id="pgInfo" aria-live="polite"></span>
        <button class="btn ghost sm" id="pgNext" type="button">Berikutnya</button>
      </nav>
    </div>
  </section>
</main>

<!-- Pengelola tema terang/gelap (tombol ada di partial topbar). -->
<script src="<?= e($base) ?>/assets/js/theme.js"></script>
<!-- Logika halaman riwayat: filter, tabel, kartu statistik, tombol unduh. -->
<script src="<?= e($base) ?>/assets/js/riwayat.js"></script>
