/* ============================================================================
 *  HALAMAN RIWAYAT & LAPORAN — assets/js/riwayat.js
 * ============================================================================
 *  Berkas ini mengatur perilaku halaman /riwayat:
 *
 *    1.  Alat bantu umum (pembuat elemen, format angka/tanggal Indonesia)
 *    2.  Ambang pewarnaan tabel — SALINAN nilai TelemetryService::TH di PHP;
 *         bila ambang di server diubah, nilai di sini ikut disesuaikan.
 *    3.  Status aplikasi (filter aktif, halaman, jumlah baris)
 *    4.  Pengambil data /api/riwayat + render kartu statistik & tabel
 *    5.  Navigasi halaman, jumlah baris per halaman
 *    6.  Pintasan rentang (Hari ini / 7 hari / 30 hari / Semua waktu)
 *    7.  Tombol unduh — href-nya selalu membawa filter yang aktif
 *
 *  Catatan keamanan: seluruh teks dari server ditanam lewat textContent,
 *  bukan innerHTML, sehingga nama unit dll. tidak bisa menyuntik HTML.
 * ========================================================================= */
(() => {
  'use strict';

  /* ==========================================================================
     1. ALAT BANTU UMUM
     ========================================================================== */

  /** Pintasan querySelector. */
  const $ = (s) => document.querySelector(s);

  /** Buat elemen dengan kelas CSS opsional. */
  const el = (t, cls) => {
    const e = document.createElement(t);
    if (cls) e.className = cls;
    return e;
  };

  /** Format angka 2 desimal gaya Indonesia: 6.73 -> "6,73". */
  const fmt1 = (v) => Number(v).toLocaleString('id-ID', {
    minimumFractionDigits: 2, maximumFractionDigits: 2,
  });

  /** Format bilangan bulat gaya Indonesia: 1234 -> "1.234". */
  const fmt0 = (v) => Number(v).toLocaleString('id-ID', {
    maximumFractionDigits: 0,
  });

  /** Tampilkan tanda hubung untuk data kosong (null dari agregat SQL). */
  const fmt1z = (v) => (v === null || v === undefined ? '-' : fmt1(v));

  /** Stempel waktu epoch -> "17/11/2026 10.30" (locale Indonesia). */
  const fmtTanggal = (ts) => new Date(ts * 1000).toLocaleString('id-ID', {
    day: '2-digit', month: '2-digit', year: 'numeric',
    hour: '2-digit', minute: '2-digit',
  });

  /* ==========================================================================
     2. AMBANG PEWARNAAN (salinan TelemetryService::TH — jaga sinkron!)
     ========================================================================== */

  const TH = {
    voltMinBad: 15.0, voltMinWarn: 16.5,   // tegangan pack 5S (V)
    voltMaxWarn: 21.0, voltMaxBad: 21.75,
    tempWarn: 40, tempBad: 55,             // temperatur baterai (°C)
    socWarn: 30, socBad: 20,               // sisa isi baterai (%)
    bhiWarn: 60, bhiBad: 40,               // indeks kesehatan (0-100)
  };

  /** Pemetaan nama status -> kelas pewarna CSS (sama seperti app.js). */
  const ST_CLASS = { normal: 'st-ok', waspada: 'st-warn', bahaya: 'st-bad' };

  const voltStatus = (v) => (v < TH.voltMinBad || v > TH.voltMaxBad) ? 'bahaya'
    : (v < TH.voltMinWarn || v > TH.voltMaxWarn) ? 'waspada' : 'normal';
  const tempStatus = (t) => (t > TH.tempBad) ? 'bahaya' : (t > TH.tempWarn) ? 'waspada' : 'normal';
  const socStatus = (s) => (s < TH.socBad) ? 'bahaya' : (s < TH.socWarn) ? 'waspada' : 'normal';
  const bhiStatus = (h) => (h < TH.bhiBad) ? 'bahaya' : (h < TH.bhiWarn) ? 'waspada' : 'normal';

  /* ==========================================================================
     3. STATUS APLIKASI
     ========================================================================== */

  // Elemen halaman (semua sudah dirender PHP di riwayat.php).
  const fUnit = $('#fUnit'), fFrom = $('#fFrom'), fTo = $('#fTo');
  const tbody = $('#histBody'), statBox = $('#reportStats'), infoEl = $('#tableInfo');
  const pgPrev = $('#pgPrev'), pgNext = $('#pgNext'), pgInfo = $('#pgInfo');
  const perSel = $('#perPage');
  const exXlsx = $('#exXlsx'), exCsv = $('#exCsv'), exPdf = $('#exPdf');

  // Filter aktif — nilai awal dari input yang dirender server (7 hari terakhir).
  const state = {
    unit: parseInt(fUnit.value, 10) || 0,
    from: fFrom.value || '',
    to: fTo.value || '',
    page: 1,
    per: 25,
  };

  let total = 0;        // jumlah baris sesuai filter (dari /api/riwayat)
  let pages = 1;        // jumlah halaman

  /** Query string filter saja (tanpa halaman) — dipakai tombol unduh. */
  const qsFilter = () => `unit=${state.unit}&from=${state.from}&to=${state.to}`;

  /** Query string lengkap untuk meminta data. */
  const qsData = () => `${qsFilter()}&page=${state.page}&per=${state.per}`;

  /* ==========================================================================
     4. PENGAMBIL DATA + RENDER
     ========================================================================== */

  /**
   * Ambil satu halaman data lalu render seluruh bagian halaman.
   * Dipanggil saat filter berubah, halaman berpindah, atau jumlah baris
   * per halaman diganti.
   */
  async function muat() {
    infoEl.textContent = 'Memuat data…';
    tbody.replaceChildren();   // kosongkan tabel lama

    try {
      const res = await fetch((window.APP_BASE || '') + '/api/riwayat?' + qsData());
      const d = await res.json();
      if (!res.ok) throw new Error(d.error || 'Permintaan gagal');

      // Server bisa mengoreksi nomor halaman -> sinkronkan balik.
      state.page = d.page;
      state.per = d.per_page;
      total = d.total;
      pages = d.pages;

      renderStats(d.summary, d.filters);
      renderTabel(d.rows);
      renderPager();
      renderExport();

      infoEl.textContent = (total === 0)
        ? 'Tidak ada data pada rentang ini.'
        : `Menampilkan ${fmt0(d.rows.length)} dari ${fmt0(total)} catatan` +
          (total > d.max_export
            ? ` · export dibatasi ${fmt0(d.max_export)} baris terbaru`
            : '');
    } catch (err) {
      infoEl.textContent = 'Gagal memuat: ' + err.message;
      statBox.replaceChildren();
      pgInfo.textContent = '';
    }
  }

  /** Kartu-kartu ringkasan statistik rentang. */
  function renderStats(s, f) {
    const kartu = [
      ['Total catatan', fmt0(s.cnt), ''],
      ['Unit terlibat', fmt0(s.units), ''],
      ['Tegangan rata-rata', fmt1z(s.volt_avg), ' V'],
      ['SoC rata-rata', fmt1z(s.soc_avg), ' %'],
      ['Suhu maksimum', fmt1z(s.temp_max), ' °C'],
      ['Indeks kesehatan', fmt1z(s.health_avg), ''],
    ];

    statBox.replaceChildren(...kartu.map(([label, nilai, satuan]) => {
      const k = el('div', 'stat-card');
      const p1 = el('p', 'stat-label'); p1.textContent = label;
      const p2 = el('p', 'stat-value'); p2.textContent = nilai;
      if (satuan) {
        const sm = el('small'); sm.textContent = ' ' + satuan;
        p2.appendChild(sm);
      }
      k.append(p1, p2);
      return k;
    }));
  }

  /** Baris-baris tabel riwayat (terbaru dulu — urutan sudah dari server). */
  function renderTabel(rows) {
    if (rows.length === 0) {
      const tr = el('tr');
      const td = el('td', 'plain');
      td.colSpan = 8;
      td.textContent = 'Tidak ada data pada rentang ini. Ubah filter atau rentang tanggal.';
      tr.appendChild(td);
      tbody.replaceChildren(tr);
      return;
    }

    tbody.replaceChildren(...rows.map((r) => {
      const tr = el('tr');

      const tdWaktu = el('td', 'ta-l');
      tdWaktu.textContent = fmtTanggal(r.ts);

      const tdUnit = el('td', 'ta-l');
      tdUnit.textContent = r.unit;

      // Sel bernilai + berwarna sesuai status (kelas st-* memberi warna).
      const sel = (nilai, status) => {
        const td = el('td', ST_CLASS[status]);
        td.textContent = fmt1(nilai);
        return td;
      };

      tr.append(
        tdWaktu,
        tdUnit,
        sel(r.voltage, voltStatus(r.voltage)),
        sel(r.amps, 'normal'),
        sel(r.power, 'normal'),
        sel(r.soc, socStatus(r.soc)),
        sel(r.temperature, tempStatus(r.temperature)),
        sel(r.health, bhiStatus(r.health)),
      );
      return tr;
    }));
  }

  /** Keterangan + tombol prev/next. */
  function renderPager() {
    pgInfo.textContent = `Halaman ${state.page} dari ${pages} · ${fmt0(total)} catatan`;
    pgPrev.disabled = state.page <= 1;
    pgNext.disabled = state.page >= pages;
  }

  /** Perbarui tautan tombol unduh agar membawa filter yang aktif. */
  function renderExport() {
    const base = (window.APP_BASE || '') + '/riwayat/export?';
    exXlsx.href = base + 'format=xlsx&' + qsFilter();
    exCsv.href = base + 'format=csv&' + qsFilter();
    exPdf.href = base + 'format=pdf&' + qsFilter();
  }

  /* ==========================================================================
     5. NAVIGASI HALAMAN & JUMLAH BARIS
     ========================================================================== */

  pgPrev.addEventListener('click', () => { if (state.page > 1) { state.page--; muat(); } });
  pgNext.addEventListener('click', () => { if (state.page < pages) { state.page++; muat(); } });

  perSel.addEventListener('change', () => {
    state.per = parseInt(perSel.value, 10) || 25;
    state.page = 1;
    muat();
  });

  /* ==========================================================================
     6. FORM FILTER & PINTASAN RENTANG
     ========================================================================== */

  // Terapkan filter: baca input -> reset ke halaman 1 -> muat.
  $('#filterForm').addEventListener('submit', (ev) => {
    ev.preventDefault();                       // jangan kirim form ke server
    state.unit = parseInt(fUnit.value, 10) || 0;
    state.from = fFrom.value;
    state.to = fTo.value;
    state.page = 1;
    muat();
  });

  // Reset: kembali ke bawaan (semua unit, 7 hari terakhir).
  $('#btnReset').addEventListener('click', () => {
    fUnit.value = '0';
    setRentang(6);
    state.page = 1;
    // Muat ulang setelah input tanggal diperbarui.
    state.unit = 0; state.from = fFrom.value; state.to = fTo.value;
    muat();
  });

  /** Isi kedua input tanggal sesuai jumlah hari ke belakang (null = semua). */
  function setRentang(hari) {
    if (hari === null) { fFrom.value = ''; fTo.value = ''; return; }
    const akhir = new Date();
    const awal = new Date();
    awal.setDate(akhir.getDate() - hari);
    fFrom.value = awal.toISOString().slice(0, 10);
    fTo.value = akhir.toISOString().slice(0, 10);
  }

  // Pintasan: data-days="" (kosong) berarti SEMUA WAKTU.
  $('#presets').addEventListener('click', (ev) => {
    const btn = ev.target.closest('.chip-btn');
    if (!btn) return;
    const hari = btn.dataset.days === '' ? null : parseInt(btn.dataset.days, 10);
    setRentang(hari);
    state.from = fFrom.value;
    state.to = fTo.value;
    state.page = 1;
    muat();
  });

  /* ==========================================================================
     7. MULAI
     ========================================================================== */

  muat();   // muatan pertama: filter bawaan dari server
})();
