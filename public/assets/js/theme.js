/* ============================================================================
 *  PENGELOLA TEMA TERANG/GELAP — assets/js/theme.js
 * ============================================================================
 *  Tugas berkas ini:
 *  1. Membaca tema tersimpan di localStorage (kunci: "tema").
 *     Bila pengguna belum pernah memilih, dipakai preferensi sistem
 *     (prefers-color-scheme) sebagai tema awal.
 *  2. Memasang atribut data-theme="light|dark" pada <html> — CSS lalu
 *     mengganti seluruh warna lewat CSS variables (lihat style.css).
 *  3. Mengurus tombol pengalih di header: memperbarui label, ikon, dan
 *     status aria-pressed.
 *  4. Menyiarkan event "themechange" agar komponen lain (mis. grafik kanvas
 *     di chart.js) bisa menggambar ulang dengan warna tema yang baru.
 *
 *  Catatan: tema awal sudah diterapkan oleh skrip kecil di <head> index.php
 *  sebelum stylesheet dimuat, sehingga halaman tidak pernah berkedip.
 * ========================================================================= */
(() => {
  'use strict';

  const KEY = 'tema';                       // kunci penyimpanan di localStorage
  const root = document.documentElement;    // tag <html> pemegang data-theme

  /** Tema yang sedang aktif: 'light' atau 'dark'. */
  const current = () => (root.dataset.theme === 'dark' ? 'dark' : 'light');

  /** Terapkan tema, simpan pilihan, lalu beri tahu seluruh halaman. */
  function apply(theme, simpan = true) {
    root.dataset.theme = theme;
    // color-scheme membuat scrollbar & kontrol bawaan browser ikut tema.
    root.style.colorScheme = theme;
    if (simpan) localStorage.setItem(KEY, theme);
    syncTombol();
    // Grafik kanvas tidak bisa ikut CSS variables otomatis -> dengarkan event ini.
    window.dispatchEvent(new CustomEvent('themechange', { detail: theme }));
  }

  /** Balik tema saat ini (terang <-> gelap). */
  const toggle = () => apply(current() === 'dark' ? 'light' : 'dark');

  /**
   * Sinkronkan tampilan tombol pengalih dengan tema aktif:
   * saat terang -> tombol menawarkan "Mode gelap" (ikon bulan),
   * saat gelap  -> tombol menawarkan "Mode terang" (ikon matahari).
   */
  function syncTombol() {
    const btn = document.getElementById('themeToggle');
    if (!btn) return;
    const gelap = current() === 'dark';
    btn.setAttribute('aria-pressed', String(gelap));
    const label = document.getElementById('themeLabel');
    if (label) label.textContent = gelap ? 'Mode terang' : 'Mode gelap';
  }

  /* ---- Inisialisasi setelah DOM siap ------------------------------------ */
  document.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('themeToggle');
    if (btn) btn.addEventListener('click', toggle);
    syncTombol();

    // Ikuti perubahan tema SISTEM hanya bila pengguna belum pernah
    // memilih tema sendiri (tidak menimpa pilihan manual).
    window.matchMedia('(prefers-color-scheme: dark)')
      .addEventListener('change', (e) => {
        if (!localStorage.getItem(KEY)) apply(e.matches ? 'dark' : 'light', false);
      });
  });

  /* ---- Bocorkan fungsi untuk dipakai berkas lain (opsional) -------------- */
  window.Tema = { current, apply, toggle };
})();
