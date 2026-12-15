/* ============================================================================
 *  LOGIKA DASBOR UTAMA — assets/js/app.js
 * ============================================================================
 *  Berkas ini mengatur seluruh perilaku halaman:
 *
 *    1.  Alat bantu umum (pembuat elemen, format, ikon SVG)
 *    2.  Klien API kecil ke rute framework (/api/list, /api/save, dst.)
 *    3.  Status aplikasi (daftar unit, unit terpilih, grafik)
 *    4.  Render statistik header ("4 unit · 1 waspada · 1 bahaya")
 *    5.  Render daftar unit di panel kiri
 *    6.  Render detail: banner peringatan, judul, 6 kartu metrik,
 *        daftar "Peringatan & status"
 *    7.  Grafik riwayat temperatur (memakai class LineChart dari chart.js)
 *    8.  Pemilihan unit + pembaruan LIVE (tanya /api/live tiap ~1 detik)
 *    9.  Modal form: tambah / ubah / hapus unit, lepas tautan ESP32
 *    10. Inisialisasi dari data awal yang ditanam PHP (dashboard.php)
 *
 *  Catatan keamanan: semua teks dari server ditanam lewat textContent,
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

  /** Format menit menjadi "683 j 20 m". */
  const fmtMin = (m) => `${Math.floor(m / 60)} j ${m % 60} m`;

  /** Format angka gaya Indonesia: 12.4 -> "12,4". */
  const fmtId = (v, max = 2) =>
    Number(v).toLocaleString('id-ID', { maximumFractionDigits: max });

  /** Pemetaan nama status -> kelas pewarna CSS. */
  const ST_CLASS = { normal: 'st-ok', waspada: 'st-warn', bahaya: 'st-bad' };

  /** Ikon SVG statis (aman disuntik lewat innerHTML karena isinya tetap).
   *  Ikon seru tidak dipakai di sini — peringatan memakai teks "!" di
   *  dalam lingkaran warna, persis seperti tampilan referensi. */
  const ICONS = {
    check: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" '
         + 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
         + '<path d="m4.5 12.5 5 5 10-11"/></svg>',
  };

  /* ==========================================================================
     2. KLIEN API
     ========================================================================== */

  /**
   * Panggil API dasbor. path adalah rute lengkap, mis. '/api/list'.
   * APP_BASE (ditanam layout.php) menjaga rute tetap benar walau
   * aplikasi terpasang di sub-folder (mis. /ebike-monitor/public).
   */
  async function api(path, body) {
    const res = await fetch((window.APP_BASE || '') + path, body ? {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    } : {});
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Permintaan gagal');
    return data;
  }

  /* ==========================================================================
     3. STATUS APLIKASI
     ========================================================================== */

  const form = $('#form');
  const modal = $('#modal');

  let units = [];          // seluruh unit hasil api list / boot-data
  let selected = 0;        // id unit yang sedang ditampilkan
  let chart = null;        // instance LineChart (dibuat saat init)
  let calcTimer = null;    // penunda pratinjau kesehatan saat slider digeser

  // Interval LIVE (ms) dibaca dari atribut body (config/app.php -> live_ms).
  const LIVE_MS = Math.max(300, parseInt(document.body.dataset.live, 10) || 1000);
  let liveToken = '';      // token terakhir dari /api/live (tanda "sudah punya data terbaru")
  let liveTimer = null;    // timer permintaan LIVE berikutnya
  let liveFails = 0;       // jumlah gagal beruntun (untuk jeda mundur)
  let lastPointTs = 0;     // ts titik riwayat terakhir di grafik unit terpilih

  // Kolom yang otomatis diisi ESP32 -> dikunci di form saat unit terhubung.
  const LOCKED = ['voltage', 'soh', 'soc', 'current', 'temp', 'cycles',
                  'discharged_ah', 'usage_minutes'];

  /** Kumpulkan seluruh isian form (termasuk input yang disabled/terkunci). */
  const formData = () => Object.fromEntries(
    [...form.elements].filter((e) => e.name).map((e) => [e.name, e.value])
  );

  /* ==========================================================================
     4. STATISTIK HEADER
     ========================================================================== */

  function renderStats() {
    const waspada = units.filter((u) => u.tlm.status === 'waspada').length;
    const bahaya  = units.filter((u) => u.tlm.status === 'bahaya').length;

    const box = $('#stats');
    box.replaceChildren();
    [['', units.length, 'unit'], ['c-warn', waspada, 'waspada'], ['c-bad', bahaya, 'bahaya']]
      .forEach(([cls, angka, kata]) => {
        const s = el('span', cls);
        const b = el('b');
        b.textContent = angka;
        s.append(b, document.createTextNode(' ' + kata));
        box.append(s);
      });
  }

  /* ==========================================================================
     5. DAFTAR UNIT (PANEL KIRI)
     ========================================================================== */

  function renderList() {
    const ul = $('#unitList');
    // Daftar dibangun ulang tiap data LIVE masuk: ingat tombol yang sedang
    // difokus (navigasi keyboard) supaya fokusnya tidak hilang.
    const fokus = [...ul.querySelectorAll('button')].indexOf(document.activeElement);
    ul.replaceChildren();

    units.forEach((u) => {
      const li = el('li');
      const btn = el('button', 'unit ' + ST_CLASS[u.tlm.status]);
      btn.type = 'button';
      btn.setAttribute('aria-current', u.id === selected);

      // Baris atas: nama unit + pil status.
      const top = el('span', 'u-top');
      const nama = el('span', 'u-name');
      nama.textContent = u.name;
      const pill = el('span', 'pill');
      pill.textContent = u.tlm.label.toUpperCase();
      top.append(nama, pill);

      // Baris bawah: ringkasan telemetri "12,4 V · 6,0 A · 68,5 °C · online".
      const sum = el('span', 'u-sum');
      sum.textContent = u.summary;

      btn.append(top, sum);
      btn.onclick = () => select(u.id);
      li.append(btn);
      ul.append(li);
    });
    if (fokus >= 0) ul.querySelectorAll('button')[fokus]?.focus({ preventScroll: true });
  }

  /* ==========================================================================
     6. DETAIL UNIT (PANEL KANAN)
     ========================================================================== */

  /** Banner merah/kuning besar di atas detail. */
  function renderBanner(b) {
    const box = $('#banner');
    if (!b) { box.hidden = true; box.replaceChildren(); return; }

    box.hidden = false;
    box.className = 'banner ' + ST_CLASS[b.level];
    box.replaceChildren();

    const ico = el('div', 'b-ico');
    ico.textContent = '!';
    const teks = el('div');
    const judul = el('div', 'b-title');
    judul.textContent = b.title;
    const pesan = el('div', 'b-msg');
    pesan.textContent = b.message;
    teks.append(judul, pesan);
    box.append(ico, teks);
  }

  /** Judul unit + chip kesehatan + baris metadata. */
  function renderHead(u) {
    $('#unitName').textContent = u.name;

    // Chip kecil "Kesehatan 31%" diwarnai sesuai skor (hue 0=merah, 120=hijau).
    const chip = $('#healthChip');
    chip.hidden = false;
    chip.textContent = `Kesehatan ${fmtId(u.bhi.health, 1)}% · ${u.bhi.label}`;
    chip.style.setProperty('--c', `hsl(${u.bhi.hue} 62% 40%)`);

    // Baris metadata: plat, status koneksi, waktu update, total pemakaian.
    // (updated_at dipotong ke "YYYY-MM-DD HH:MM:SS" — detik ikut tampil agar terasa live.)
    const koneksi = u.linked ? (u.online ? 'ESP32 online' : 'ESP32 offline') : 'Data manual';
    const waktu = String(u.updated_at || '').slice(0, 19);
    const segmen = [u.plate, koneksi, `update ${waktu}`, `pemakaian ${fmtMin(u.usage_minutes)}`]
      .filter((s) => s && s.trim() !== '');
    $('#unitMeta').textContent = segmen.join(' · ');
  }

  /** Enam kartu metrik (tegangan, arus, temperatur, daya, kapasitas, siklus). */
  function renderMetrics(metrics) {
    const box = $('#metrics');
    box.replaceChildren();

    metrics.forEach((m) => {
      const card = el('article', 'card ' + ST_CLASS[m.status]);

      // Kerangka kartu (statis, lalu diisi textContent agar aman XSS).
      card.innerHTML =
        '<div class="m-head"><span class="m-label"></span><span class="pill"></span></div>' +
        '<div class="m-value"><span class="num"></span><small></small></div>' +
        '<div class="bar"><i></i></div>' +
        '<p class="m-range"></p>';

      card.querySelector('.m-label').textContent = m.label;
      card.querySelector('.pill').textContent = m.status.toUpperCase();
      card.querySelector('.num').textContent = m.formatted;
      card.querySelector('small').textContent = m.unit;
      card.querySelector('.bar i').style.width = m.pct + '%';
      card.querySelector('.m-range').textContent = m.range;

      // Ikon seru di samping nilai + catatan tebal di bawah, hanya bila
      // metrik tidak normal (persis seperti tampilan referensi).
      if (m.note) {
        const ico = el('span', 'm-ico');
        ico.textContent = '!';
        card.querySelector('.m-value').append(ico);
        const note = el('p', 'm-note');
        note.textContent = m.note;
        card.append(note);
      }
      box.append(card);
    });
  }

  /** Daftar "Peringatan & status" di kanan bawah. */
  function renderWarnings(warnings) {
    const ul = $('#warnList');
    ul.replaceChildren();

    warnings.forEach((w) => {
      const li = el('li', 'warn-item ' + ST_CLASS[w.status]);

      // Ikon lingkaran: "!" untuk masalah, centang untuk aman
      // (lingkaran penuh berisi teks, sama seperti referensi).
      const ico = el('span', 'w-ico');
      if (w.status === 'normal') ico.innerHTML = ICONS.check;
      else {
        ico.textContent = '!';
        ico.style.fontWeight = '900';
      }

      const teks = el('div');
      const judul = el('div', 'w-title');
      judul.textContent = w.title;
      const rincian = el('div', 'w-detail');
      rincian.textContent = w.detail + (w.time ? ` · ${w.time}` : '');
      teks.append(judul, rincian);

      li.append(ico, teks);
      ul.append(li);
    });
  }

  /** Render seluruh area detail untuk satu unit. */
  function renderDetail(u) {
    renderBanner(u.tlm.banner);
    renderHead(u);
    renderMetrics(u.tlm.metrics);
    renderWarnings(u.tlm.warnings);
  }

  /** Tampilan ketika armada kosong (semua unit dihapus). */
  function renderKosong() {
    $('#banner').hidden = true;
    $('#unitName').textContent = 'Belum ada unit';
    $('#healthChip').hidden = true;
    $('#unitMeta').textContent = 'Klik "Tambah unit" untuk membuat unit pertama.';
    $('#metrics').replaceChildren();
    $('#warnList').replaceChildren();
    chart.setData([]);
    $('.chart-wrap').hidden = true;
    $('#chartNote').textContent = '';
  }

  /* ==========================================================================
     7. GRAFIK RIWAYAT TEMPERATUR
     ========================================================================== */

  /** Warna kurva mengikuti status temperatur terbaru. */
  const seriesVar = (t) => (t > 55 ? '--bad' : t > 40 ? '--warn' : '--ok');

  async function loadHistory(id) {
    const note = $('#chartNote');
    if (!id) { chart.setData([]); return; }

    const data = await api('/api/history/' + id);
    if (id !== selected) return;               // pengguna sudah pindah unit

    if (data.length < 2) {
      // Unit belum pernah mengirim telemetri (mis. data manual).
      lastPointTs = 0;
      chart.setData([]);
      $('.chart-wrap').hidden = true;
      note.textContent = 'Belum ada data dari ESP32.';
      return;
    }

    $('.chart-wrap').hidden = false;
    const points = data.map((p) => ({ t: +p.ts, v: +p.temperature }));
    chart.setData(points);
    lastPointTs = points[points.length - 1].t;
    chart.setSeriesColorVar(seriesVar(points[points.length - 1].v));
    note.textContent = `${data.length} titik terakhir dari ESP32 · `
                     + 'garis putus-putus menandai batas standar';
  }

  /* ==========================================================================
     8. PEMILIHAN UNIT & PEMBARUAN BERKALA
     ========================================================================== */

  /** Pilih unit terburuk saat awal: bahaya dulu, lalu waspada, lalu pertama. */
  function pilihAwal() {
    const bad = units.find((u) => u.tlm.status === 'bahaya');
    const warn = units.find((u) => u.tlm.status === 'waspada');
    return (bad || warn || units[0] || {}).id || 0;
  }

  function select(id) {
    selected = id;
    lastPointTs = 0;
    const u = units.find((x) => x.id === id);
    if (!u) return;
    renderDetail(u);
    renderList();
    loadHistory(id);
  }

  /**
   * Terapkan data armada terbaru ke seluruh tampilan (dipakai LIVE & muat ulang).
   * points = titik riwayat terakhir tiap unit, supaya grafik cukup menambah
   * satu titik di kanan tanpa mengunduh ulang 200 titik tiap detik.
   */
  function applyFleet(list, points) {
    units = list;
    renderStats();
    renderList();
    if (!units.length) { renderKosong(); return; }

    const u = units.find((x) => x.id === selected) || units.find((x) => x.id === pilihAwal());
    if (u && u.id !== selected) { selected = u.id; lastPointTs = 0; }
    if (!u) return;
    renderDetail(u);

    const p = points && points[u.id];
    if (p && lastPointTs && p.ts > lastPointTs) {
      // Titik baru -> sambung di ujung grafik.
      chart.addPoint({ t: +p.ts, v: +p.temperature });
      chart.setSeriesColorVar(seriesVar(+p.temperature));
      lastPointTs = +p.ts;
    } else if (!lastPointTs) {
      loadHistory(u.id);        // grafik belum terisi -> ambil riwayat penuh
    }
  }

  /** Ambil ulang seluruh data (tanpa menunggu token) lalu tampilkan. */
  async function refresh() {
    applyFleet(await api('/api/list'));
  }

  /** Perbarui lencana LIVE di header: live | lost | pause. */
  function setLive(state) {
    const b = $('#live');
    if (!b) return;
    b.dataset.state = state;
    $('#liveText').textContent = { live: 'LIVE', lost: 'TERPUTUS', pause: 'JEDA' }[state];
  }

  /**
   * Satu putaran LIVE: tanya server "ada yang baru sejak token ini?".
   *  - Tidak ada  -> jawaban beberapa byte, tampilan dibiarkan.
   *  - Ada        -> server kirim armada + titik terbaru, tampilan diperbarui.
   * Dijeda saat tab tersembunyi / modal form terbuka; bila server tak
   * terjangkau jedanya melebar bertahap (maks. 5 detik) lalu pulih sendiri.
   */
  async function liveTick() {
    clearTimeout(liveTimer);
    let delay = LIVE_MS;

    if (document.hidden) {
      setLive('pause');
      return;                    // dilanjutkan oleh visibilitychange
    }
    if (!modal.hidden) {
      setLive('pause');          // jangan menimpa isian pengguna di form
    } else {
      try {
        const r = await api('/api/live?since=' + encodeURIComponent(liveToken));
        liveFails = 0;
        setLive('live');
        liveToken = r.token;
        if (r.changed) applyFleet(r.units, r.points);
      } catch (e) {
        liveFails++;
        setLive('lost');
        delay = Math.min(5000, LIVE_MS * (liveFails + 1));
      }
    }
    liveTimer = setTimeout(liveTick, delay);
  }

  // Kembali ke tab ini -> langsung ambil data terbaru tanpa menunggu timer.
  document.addEventListener('visibilitychange', () => { if (!document.hidden) liveTick(); });

  /* ==========================================================================
     9. MODAL FORM DATA UNIT
     ========================================================================== */

  /** Buka modal untuk unit tertentu (u = null -> unit baru). */
  function openModal(u) {
    $('#msg').textContent = '';
    fill(u || {
      id: 0, name: '', plate: '', voltage: 18, soh: 100, soc: 80, current: 0,
      temp: 28, cycles: 0, max_current: 20, capacity_ah: 10, discharged_ah: 0,
      usage_minutes: 0, lat: -7.4478, lng: 112.7183, linked: false,
      soh_samples: 0, cap_est_ah: 0,
    });
    modal.hidden = false;
    form.elements.name.focus();
  }

  const closeModal = () => { modal.hidden = true; };

  /**
   * Isi seluruh isian form dari data unit.
   */
  function fill(u) {
    for (const input of form.elements) {
      if (!input.name || u[input.name] === undefined) continue;
      input.value = u[input.name];
    }
    sinkronOutput();
    $('#formTitle').textContent = u.id ? 'Data unit' : 'Unit baru';
    $('#btnDelete').hidden = !u.id;
    applyLock(u);
    hitungKesehatan();
  }

  /** Perbarui semua <output> slider dengan nilai + format Indonesia. */
  function sinkronOutput() {
    form.querySelectorAll('output').forEach((o) => {
      const v = form.elements[o.dataset.for].value;
      o.value = fmtId(v, 2);
    });
  }

  /**
   * Kunci / buka kolom sensor sesuai status koneksi ESP32.
   * Unit yang terhubung ESP32 hanya boleh diubah datanya oleh perangkat.
   */
  function applyLock(u) {
    const terkunci = !!u.linked;
    LOCKED.forEach((n) => { form.elements[n].disabled = terkunci; });
    $('#lockNote').hidden = !terkunci;
    $('#btnUnlink').hidden = !(terkunci && u.id);

    const nominal = Number(u.capacity_ah) || 0;
    $('#sohNote').textContent = !terkunci ? '' : (u.soh_samples > 0
      ? `SoH = ${fmtId(u.cap_est_ah, 2)} Ah (terukur) ÷ ${fmtId(nominal, 1)} Ah (nominal) × 100 = ${fmtId(u.soh, 1)}%. Estimasi ke-${u.soh_samples}.`
      : 'SoH masih nilai awal. Menunggu estimasi kapasitas: SoC perlu turun minimal 15% selama pemakaian.');
  }

  /** Pratinjau indeks kesehatan (dipanggil dengan penundaan saat input berubah). */
  async function hitungKesehatan() {
    try {
      const r = await api('/api/calc', formData());
      $('#healthNote').textContent =
        `Pratinjau indeks kesehatan: ${fmtId(r.health, 1)}% — ${r.label}`;
    } catch (e) { /* abaikan: pratinjau tidak kritis */ }
  }

  /* ---- Peristiwa form & tombol modal -------------------------------------- */

  // Slider digeser -> perbarui angka output + hitung ulang pratinjau (debounce).
  form.addEventListener('input', (e) => {
    const o = form.querySelector(`output[data-for="${e.target.name}"]`);
    if (o) o.value = fmtId(e.target.value, 2);
    clearTimeout(calcTimer);
    calcTimer = setTimeout(hitungKesehatan, 150);
  });

  // Simpan (tambah baru bila id=0, ubah bila id>0).
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const r = await api('/api/save', formData());
      $('#msg').textContent = 'Data tersimpan.';
      closeModal();
      await muatUlang(r.id);
    } catch (err) { $('#msg').textContent = err.message; }
  });

  $('#btnDelete').onclick = async () => {
    if (!confirm('Hapus unit ini beserta riwayatnya?')) return;
    await api('/api/delete', { id: selected });
    closeModal();
    await muatUlang(0);
  };

  $('#btnUnlink').onclick = async () => {
    if (!confirm('Lepas tautan ESP32? Data unit kembali bisa diisi manual sampai ESP32 mengirim data lagi.')) return;
    await api('/api/unlink', { id: selected });
    closeModal();
    await muatUlang(selected);
  };

  $('#btnNew').onclick = () => openModal(null);                    // tambah unit
  $('#btnEdit').onclick = () => openModal(units.find((u) => u.id === selected));  // ubah unit

  // Tutup modal: tombol batal, tombol X, klik latar belakang, atau tombol Esc.
  $('#btnCancel').onclick = closeModal;
  $('#btnClose').onclick = closeModal;
  modal.addEventListener('click', (e) => { if (e.target === modal) closeModal(); });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !modal.hidden) closeModal();
  });

  /* ==========================================================================
     10. INISIALISASI
     ========================================================================== */

  /**
   * Muat ulang seluruh data dari server (setelah simpan/hapus/unlink).
   * @param {number} keep id unit yang tetap dipilih bila masih ada.
   */
  async function muatUlang(keep) {
    units = await api('/api/list');
    liveToken = '';              // paksa LIVE berikutnya memuat ulang data penuh
    renderStats();
    renderList();
    if (!units.length) { renderKosong(); return; }
    const target = units.some((u) => u.id === keep) ? keep : pilihAwal();
    select(target);
  }

  function init() {
    // Grafik dibuat sekali dengan dua garis ambang standar.
    chart = new LineChart($('#chart'), {
      thresholds: [
        { value: 55, label: 'Batas bahaya 55 °C', colorVar: '--bad' },
        { value: 40, label: 'Waspada 40 °C', colorVar: '--warn' },
      ],
      unit: '°C',
    });

    // Data awal sudah ditanam PHP — tampilan langsung jadi tanpa menunggu AJAX.
    try {
      units = JSON.parse(document.getElementById('boot-data').textContent) || [];
    } catch (e) { units = []; }

    renderStats();
    renderList();

    if (units.length) select(pilihAwal());
    else renderKosong();

    // Mulai pembaruan LIVE (menanyakan /api/live tiap ~1 detik).
    liveTick();
  }

  document.addEventListener('DOMContentLoaded', init);
})();
