/* ============================================================================
 *  GRAFIK GARIS KANVAS — assets/js/chart.js
 * ============================================================================
 *  Grafik "Riwayat temperatur" digambar manual di elemen <canvas>, tanpa
 *  library eksternal (Chart.js dsb.) supaya aplikasi tetap ringan dan bisa
 *  berjalan luring. Fitur yang disediakan class LineChart:
 *
 *    - garis kurva halus ( smoothing kurva kuadratik per titik tengah )
 *    - garis ambang batas putus-putus + label (mis. "Batas bahaya 55 °C")
 *    - garis kisi horizontal halus sebagai panduan mata
 *    - tooltip saat kursor menyentuh titik data ( nilai + jam )
 *    - tajam di layar retina ( skala devicePixelRatio )
 *    - responsif ( digambar ulang saat ukuran berubah )
 *    - sadar-tema: warna dibaca dari CSS variables, dan digambar ulang
 *      setiap kali tema terang/gelap diganti ( event "themechange" ).
 *
 *  Pemakaian:
 *    const ch = new LineChart(document.querySelector('#chart'), {
 *        thresholds: [
 *            { value: 55, label: 'Batas bahaya 55 °C', colorVar: '--bad'  },
 *            { value: 40, label: 'Waspada 40 °C',      colorVar: '--warn' },
 *        ],
 *    });
 *    ch.setData([{ t: 1731861600, v: 38.2 }, ...]);   // t = epoch detik
 *    ch.setSeriesColorVar('--bad');                   // warna kurva (var CSS)
 * ========================================================================= */
(() => {
  'use strict';

  class LineChart {
    /**
     * @param {HTMLCanvasElement} canvas elemen kanvas tujuan
     * @param {Object} opts
     * @param {Array}  opts.thresholds daftar garis ambang {value,label,colorVar}
     * @param {string} [opts.unit]      satuan nilai untuk tooltip ("°C")
     */
    constructor(canvas, opts = {}) {
      this.cv = canvas;
      this.ctx = canvas.getContext('2d');
      this.thresholds = opts.thresholds || [];
      this.unit = opts.unit || '';
      this.points = [];                 // data: [{t, v}]
      this.seriesVar = '--bad';        // nama var CSS warna kurva
      this.hoverIdx = -1;               // indeks titik yang disentuh kursor

      // Ruang kosong di sekeliling area gambar (piksel CSS).
      this.pad = { top: 34, right: 16, bottom: 10, left: 16 };

      // Gambar ulang saat kanvas berubah ukuran (panel diperlebar/dipersempit).
      this.ro = new ResizeObserver(() => this.redraw());
      this.ro.observe(canvas.parentElement);

      // Gambar ulang dengan palet baru saat tema terang/gelap diganti.
      window.addEventListener('themechange', () => this.redraw());

      // Interaksi kursor: cari titik terdekat lalu tampilkan tooltip.
      canvas.addEventListener('mousemove', (e) => {
        const rect = canvas.getBoundingClientRect();
        this.mx = e.clientX - rect.left;
        this.my = e.clientY - rect.top;
        if (this.hitTest()) this.redraw();
      });
      canvas.addEventListener('mouseleave', () => {
        if (this.hoverIdx !== -1) { this.hoverIdx = -1; this.redraw(); }
      });
    }

    /* ---- Data & tampilan -------------------------------------------------- */

    /** Simpan data baru (mengganti yang lama) lalu gambar ulang. */
    setData(points) {
      this.points = points || [];
      this.hoverIdx = -1;
      this.redraw();
    }

    /** Tambah satu titik di ujung kanan (data LIVE), buang yang tertua bila melebihi max. */
    addPoint(point, max = 200) {
      this.points.push(point);
      if (this.points.length > max) this.points.shift();
      this.hoverIdx = -1;
      this.redraw();
    }

    /** Ganti warna kurva, mis. setSeriesColorVar('--ok'). */
    setSeriesColorVar(name) {
      this.seriesVar = name;
      this.redraw();
    }

    /* ---- Utilitas kecil ---------------------------------------------------- */

    /** Baca nilai CSS variable dari :root (mendukung pergantian tema). */
    cssVar(name) {
      return getComputedStyle(document.documentElement)
        .getPropertyValue(name).trim() || '#888';
    }

    /** Skala vertikal: [min, maks] dari data + garis ambang. */
    scale() {
      const vals = this.points.map((p) => p.v);
      const thv = this.thresholds.map((t) => t.value);
      let lo = Math.min(35, ...vals, ...thv) - 2;
      let hi = Math.max(60, ...vals, ...thv) + 4;
      if (hi - lo < 10) hi = lo + 10;               // hindari skala terlalu pipih
      return { lo, hi };
    }

    /** Konversi indeks data -> posisi X piksel. */
    xAt(i) {
      const n = this.points.length;
      const w = this.cv.clientWidth  - this.pad.left - this.pad.right;
      return this.pad.left + (n <= 1 ? w / 2 : (i / (n - 1)) * w);
    }

    /** Konversi nilai -> posisi Y piksel. */
    yAt(v) {
      const { lo, hi } = this.scale();
      const h = this.cv.clientHeight - this.pad.top - this.pad.bottom;
      return this.pad.top + (1 - (v - lo) / (hi - lo)) * h;
    }

    /** Uji posisi kursor: dekat titik mana? Simpan di hoverIdx. */
    hitTest() {
      if (this.points.length < 2) return false;
      let best = -1, bestD = 28;                     // radius jangkauan 28 px
      this.points.forEach((p, i) => {
        const d = Math.abs(this.xAt(i) - this.mx);
        if (d < bestD) { bestD = d; best = i; }
      });
      if (best !== this.hoverIdx) { this.hoverIdx = best; return true; }
      return false;
    }

    /** Jam "HH.MM" (format Indonesia) dari epoch detik. */
    jam(t) {
      return new Date(t * 1000).toLocaleTimeString('id-ID', {
        hour: '2-digit', minute: '2-digit',
      }).replace(':', '.');
    }

    /* ---- Penggambaran ------------------------------------------------------- */

    /** Gambar ulang seluruh grafik (dipanggil otomatis oleh metode lain). */
    redraw() {
      const cv = this.cv;
      if (!cv.clientWidth) return;                   // panel belum terukur

      // 1. Siapkan kanvas tajam di layar retina.
      const dpr = window.devicePixelRatio || 1;
      cv.width  = Math.round(cv.clientWidth  * dpr);
      cv.height = Math.round(cv.clientHeight * dpr);
      const c = this.ctx;
      c.setTransform(dpr, 0, 0, dpr, 0, 0);          // gambar memakai px CSS
      c.clearRect(0, 0, cv.clientWidth, cv.clientHeight);

      // Palet warna sesuai tema saat ini.
      const col = {
        line:  this.cssVar('--line'),
        ink:   this.cssVar('--ink'),
        panel: this.cssVar('--panel'),
        series: this.cssVar(this.seriesVar),
      };
      const W = cv.clientWidth, H = cv.clientHeight;
      const plotB = H - this.pad.bottom;             // batas bawah area gambar

      // 2. (Referensi tidak memakai garis kisi — area grafik dibiarkan
      //    bersih agar fokus jatuh pada kurva dan garis ambang batas.)

      // 3. Garis ambang batas putus-putus + labelnya di kiri atas garis.
      this.thresholds.forEach((th) => {
        const y = this.yAt(th.value);
        if (y < this.pad.top - 2 || y > plotB + 2) return;   // di luar area
        c.strokeStyle = this.cssVar(th.colorVar);
        c.setLineDash([6, 5]);
        c.lineWidth = 1.5;
        c.beginPath(); c.moveTo(this.pad.left, y); c.lineTo(W - this.pad.right, y); c.stroke();
        c.setLineDash([]);
        // Label kecil di atas garis.
        c.font = '700 11px Nunito, system-ui, sans-serif';
        c.fillStyle = this.cssVar(th.colorVar);
        c.textBaseline = 'bottom';
        c.fillText(th.label, this.pad.left + 2, y - 4);
      });

      if (this.points.length < 2) return;            // belum cukup data

      // 4. Kurva halus: sambung titik lewat titik-titik tengah dengan
      //    kurva kuadratik sehingga bentuknya membulat, tidak patah-patah.
      c.strokeStyle = col.series;
      c.lineWidth = 2.6;
      c.lineJoin = 'round';
      c.lineCap = 'round';
      c.beginPath();
      c.moveTo(this.xAt(0), this.yAt(this.points[0].v));
      for (let i = 1; i < this.points.length; i++) {
        const x0 = this.xAt(i - 1), y0 = this.yAt(this.points[i - 1].v);
        const x1 = this.xAt(i),     y1 = this.yAt(this.points[i].v);
        c.quadraticCurveTo(x0, y0, (x0 + x1) / 2, (y0 + y1) / 2);
      }
      const lastX = this.xAt(this.points.length - 1);
      const lastY = this.yAt(this.points[this.points.length - 1].v);
      c.lineTo(lastX, lastY);
      c.stroke();

      // 5. Tooltip bila kursor menyentuh salah satu titik.
      if (this.hoverIdx >= 0) {
        const p = this.points[this.hoverIdx];
        const x = this.xAt(this.hoverIdx), y = this.yAt(p.v);

        // Garis bantu vertikal.
        c.strokeStyle = col.ink;
        c.globalAlpha = .25;
        c.setLineDash([4, 4]);
        c.beginPath(); c.moveTo(x, this.pad.top); c.lineTo(x, plotB); c.stroke();
        c.setLineDash([]);
        c.globalAlpha = 1;

        // Bulatan titik aktif.
        c.fillStyle = col.series;
        c.beginPath(); c.arc(x, y, 5, 0, Math.PI * 2); c.fill();
        c.strokeStyle = col.panel; c.lineWidth = 2.5; c.stroke();

        // Kotak teks "nilai · jam" (posisinya menjauh dari tepi kanvas).
        const teks = `${p.v.toLocaleString('id-ID', { maximumFractionDigits: 2 })} ${this.unit} · ${this.jam(p.t)}`;
        c.font = '700 12px Nunito, system-ui, sans-serif';
        const tw = c.measureText(teks).width + 18;
        let bx = x - tw / 2;
        bx = Math.max(6, Math.min(bx, W - tw - 6));            // jangan keluar kanvas
        const by = Math.max(6, y - 40);
        c.fillStyle = col.panel;
        c.strokeStyle = this.cssVar('--line-strong');
        c.lineWidth = 1;
        c.beginPath();
        c.roundRect(bx, by, tw, 26, 7);
        c.fill(); c.stroke();
        c.fillStyle = col.ink;
        c.textBaseline = 'middle';
        c.fillText(teks, bx + 9, by + 13);
      }
    }
  }

  // Daftarkan class secara global untuk dipakai app.js.
  window.LineChart = LineChart;
})();
