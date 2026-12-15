<?php
/**
 * ============================================================================
 *  MESIN EVALUASI TELEMETRI — includes/telemetry.php
 * ============================================================================
 *  Berkas ini adalah "otak" tampilan dasbor. Tugasnya menilai setiap besaran
 *  telemetri (tegangan, arus, temperatur, daya, kapasitas, siklus) terhadap
 *  ambang batas keselamatan, lalu menghasilkan model tampilan yang langsung
 *  dipakai oleh JavaScript:
 *
 *    - status tiap metrik : normal | waspada | bahaya
 *    - teks kartu metrik  : nilai, satuan, catatan, rentang ambang
 *    - banner peringatan  : judul + kalimat saran tindakan
 *    - daftar peringatan  : panel "Peringatan & status"
 *
 *  Semua ambang batas dikumpulkan pada konstanta TH agar mudah diubah.
 * ============================================================================
 */

/* ---------------------------------------------------------------------------
 *  AMBANG BATAS (silakan disesuaikan dengan spesifikasi pack baterai Anda)
 *  Nilai di bawah mengacu pada pack Li-ion 5 sel seri (5S).
 * ------------------------------------------------------------------------- */
const TH = [
    // Tegangan pack — 5S: penuh 21,0 V (4,2 V/sel), kosong 15,0 V (3,0 V/sel)
    'volt_min_bad'  => 15.0,    // di bawah 15,0 V            -> BAHAYA
    'volt_min_warn' => 16.5,    // di bawah 16,5 V            -> WASPADA
    'volt_max_warn' => 21.0,    // di atas 21,0 V             -> WASPADA
    'volt_max_bad'  => 21.75,   // di atas 21,75 V            -> BAHAYA
    'volt_scale'    => 22.5,    // skala maksimum bar tegangan (4,5 V/sel)

    // Arus — dibandingkan terhadap arus maksimum yang diizinkan (max_current)
    'cur_warn_frac' => 0.5,     // di atas 50% arus maks      -> WASPADA
    'cur_bad_frac'  => 1.0,     // di atas 100% arus maks     -> BAHAYA

    // Temperatur baterai
    'temp_warn'     => 40.0,    // di atas 40 °C              -> WASPADA
    'temp_bad'      => 55.0,    // di atas 55 °C              -> BAHAYA
    'temp_scale'    => 72.0,    // skala maksimum bar temperatur

    // Daya — dibandingkan batas pack = 21 V x arus maksimum
    'pwr_warn_frac' => 0.5,     // di atas 50% batas pack     -> WASPADA
    'pwr_bad_frac'  => 0.9,     // di atas 90% batas pack     -> BAHAYA

    // Kapasitas terpakai (Ah sejak laporan ESP32 terakhir) vs kapasitas nominal
    'cap_warn_frac' => 0.6,     // di atas 60% nominal        -> WASPADA
    'cap_bad_frac'  => 0.9,     // di atas 90% nominal        -> BAHAYA

    // Siklus setara penuh
    'cyc_warn'      => 800,     // mulai 800 siklus           -> WASPADA
    'cyc_bad'       => 1000,    // 1000 siklus = habis umur   -> BAHAYA

    'cells'         => 5,       // jumlah sel seri (untuk keterangan "(5 sel)")
];

/* ---------------------------------------------------------------------------
 *  FORMAT ANGKA GAYA INDONESIA (koma sebagai desimal, titik sebagai ribuan)
 * ------------------------------------------------------------------------- */

/** Format 1 angka desimal: 12.4 -> "12,4" */
function f1(float $v): string { return number_format($v, 1, ',', ''); }

/** Format 2 angka desimal: 0.744 -> "0,74" */
function f2(float $v): string { return number_format($v, 2, ',', ''); }

/** Format bilangan bulat: 980 -> "980", 1234 -> "1.234" */
function f0(float $v): string { return number_format($v, 0, ',', '.'); }

/** Format ambang batas secara cerdas: 15.0 -> "15", 16.5 -> "16,5", 21.75 -> "21,75" */
function fnum(float $v): string {
    if (floor($v) == $v)  return (string)(int)$v;                    // bilangan bulat
    if (round($v, 1) == $v) return number_format($v, 1, ',', '');    // satu desimal
    return number_format($v, 2, ',', '');                            // dua desimal
}

/** Format ambang siklus TANPA pemisah ribuan: 1000 -> "1000" (bukan "1.000"). */
function fcyc(int $v): string { return (string)$v; }

/* ---------------------------------------------------------------------------
 *  EVALUASI UTAMA
 * ------------------------------------------------------------------------- */

/**
 * Evaluasi seluruh metrik satu unit dan susun model tampilannya.
 *
 * @param array $u baris tabel units (dengan kolom updated_at untuk stempel waktu)
 * @return array berisi: status, label, metrics[6], banner, warnings
 */
function telemetry_eval(array $u): array {
    // ---- Ambil nilai mentah dari data unit --------------------------------
    $v    = (float)($u['voltage'] ?? 0);                 // tegangan (V)
    $cur  = abs((float)($u['current'] ?? 0));            // arus beban (A)
    $temp = (float)($u['temp'] ?? 25);                   // temperatur (°C)
    $cyc  = max(0, (float)($u['cycles'] ?? 0));          // siklus setara
    $dah  = max(0, (float)($u['discharged_ah'] ?? 0));   // Ah terpakai jendela ini
    $imax = max(1.0, (float)($u['max_current'] ?? 20));  // arus maksimum (A)
    $nom  = max(0.1, (float)($u['capacity_ah'] ?? 10));  // kapasitas nominal (Ah)
    $pwr  = $v * $cur;                                   // daya sesaat (W)
    $pmax = 21.0 * $imax;                                // batas daya pack (W)
    $cells = TH['cells'];

    // Stempel waktu "HH:MM" dari updated_at (format "YYYY-MM-DD HH:MM:SS")
    $jam = substr((string)($u['updated_at'] ?? ''), 11, 5);

    /* == 1. STATUS PER METRIK ============================================= */

    // Tegangan: cek sisi rendah (lebih umum) lalu sisi tinggi (overcharge).
    if ($v < TH['volt_min_bad'] || $v > TH['volt_max_bad'])       $stV = 'bahaya';
    elseif ($v < TH['volt_min_warn'] || $v > TH['volt_max_warn']) $stV = 'waspada';
    else                                                          $stV = 'normal';
    $vUnder = $v < TH['volt_min_warn'];                 // true = tegangan rendah

    // Arus: proporsional terhadap arus maksimum unit.
    $stC = $cur >= $imax ? 'bahaya'
         : ($cur > $imax * TH['cur_warn_frac'] ? 'waspada' : 'normal');

    // Temperatur: tiga pita — normal / waspada / bahaya.
    if   ($temp > TH['temp_bad'])  $stT = 'bahaya';
    elseif ($temp > TH['temp_warn']) $stT = 'waspada';
    else                          $stT = 'normal';

    // Daya: proporsional terhadap batas daya pack.
    $stP = $pwr > $pmax * TH['pwr_bad_frac'] ? 'bahaya'
         : ($pwr > $pmax * TH['pwr_warn_frac'] ? 'waspada' : 'normal');

    // Kapasitas terpakai: proporsional terhadap kapasitas nominal.
    $stK = $dah > $nom * TH['cap_bad_frac'] ? 'bahaya'
         : ($dah > $nom * TH['cap_warn_frac'] ? 'waspada' : 'normal');

    // Siklus: mendekati / melewati umur pakai.
    if   ($cyc >= TH['cyc_bad'])  $stY = 'bahaya';
    elseif ($cyc >= TH['cyc_warn']) $stY = 'waspada';
    else                          $stY = 'normal';

    /* == 2. KARTU METRIK =================================================== */
    // Setiap kartu berisi semua teks yang dibutuhkan tampilan, sehingga
    // JavaScript cukup menempelkannya tanpa menghitung apa pun.
    $metrics = [
        [
            'key' => 'tegangan', 'label' => 'Tegangan',
            'value' => $v, 'formatted' => f1($v), 'unit' => 'V',
            'status' => $stV,
            'pct' => clampv($v / TH['volt_scale'] * 100),
            'note' => $stV === 'normal' ? null : ($vUnder
                ? ($stV === 'bahaya' ? 'Di bawah batas minimum ' . fnum(TH['volt_min_bad']) . ' V'
                                     : 'Di bawah batas normal ' . fnum(TH['volt_min_warn']) . ' V')
                : ($stV === 'bahaya' ? 'Di atas batas maksimum ' . fnum(TH['volt_max_bad']) . ' V'
                                     : 'Di atas batas normal ' . fnum(TH['volt_max_warn']) . ' V')),
            'range' => 'Normal ' . fnum(TH['volt_min_warn']) . '–' . fnum(TH['volt_max_warn'])
                     . ' V · Waspada < ' . fnum(TH['volt_min_warn'])
                     . ' V · Bahaya < ' . fnum(TH['volt_min_bad']) . " V (pack $cells sel)",
        ],
        [
            'key' => 'arus', 'label' => 'Arus',
            'value' => $cur, 'formatted' => f1($cur), 'unit' => 'A',
            'status' => $stC,
            'pct' => clampv($cur / $imax * 100),
            'note' => $stC === 'normal' ? null : ($stC === 'bahaya'
                ? 'Melebihi arus maksimum ' . f0($imax) . ' A'
                : 'Di atas batas aman ' . f0($imax * TH['cur_warn_frac']) . ' A'),
            'range' => 'Normal ≤ ' . f0($imax * TH['cur_warn_frac']) . ' A · Waspada '
                     . f0($imax * TH['cur_warn_frac']) . '–' . f0($imax)
                     . ' A · Bahaya ≥ ' . f0($imax) . ' A (arus maks)',
        ],
        [
            'key' => 'temperatur', 'label' => 'Temperatur',
            'value' => $temp, 'formatted' => fnum($temp), 'unit' => '°C',
            'status' => $stT,
            'pct' => clampv($temp / TH['temp_scale'] * 100),
            'note' => $stT === 'normal' ? null : ($stT === 'bahaya'
                ? 'Melebihi batas bahaya ' . f0(TH['temp_bad']) . ' °C'
                : 'Di atas batas normal ' . f0(TH['temp_warn']) . ' °C'),
            'range' => 'Normal ≤ ' . f0(TH['temp_warn']) . ' °C · Waspada '
                     . f0(TH['temp_warn']) . '–' . f0(TH['temp_bad'])
                     . ' °C · Bahaya > ' . f0(TH['temp_bad']) . ' °C',
        ],
        [
            'key' => 'daya', 'label' => 'Daya',
            'value' => $pwr, 'formatted' => f0($pwr), 'unit' => 'W',
            'status' => $stP,
            'pct' => clampv($pwr / $pmax * 100),
            'note' => $stP === 'normal' ? null : ($stP === 'bahaya'
                ? 'Melebihi batas daya pack ' . f0($pmax) . ' W'
                : 'Di atas 50% batas daya ' . f0($pmax * TH['pwr_warn_frac']) . ' W'),
            'range' => 'Tegangan × arus · batas pack ' . f0($pmax) . ' W',
        ],
        [
            'key' => 'kapasitas', 'label' => 'Kapasitas terpakai',
            'value' => $dah, 'formatted' => f2($dah), 'unit' => 'Ah',
            'status' => $stK,
            'pct' => clampv($dah / $nom * 100),
            'note' => $stK === 'normal' ? null : ($stK === 'bahaya'
                ? 'Melebihi 90% kapasitas nominal'
                : 'Mendekati kapasitas nominal'),
            'range' => 'Ah keluar sejak laporan ESP32 terakhir · nominal ' . f0($nom) . ' Ah',
        ],
        [
            'key' => 'siklus', 'label' => 'Siklus',
            'value' => $cyc, 'formatted' => f0($cyc), 'unit' => 'siklus',
            'status' => $stY,
            'pct' => clampv($cyc / TH['cyc_bad'] * 100),
            'note' => $stY === 'normal' ? null : ($stY === 'bahaya'
                ? 'Melebihi umur pakai ' . fcyc(TH['cyc_bad']) . ' siklus'
                : 'Mendekati batas umur pakai'),
            'range' => 'Normal < ' . fcyc(TH['cyc_warn']) . ' · Waspada ≥ ' . fcyc(TH['cyc_warn'])
                     . ' · Bahaya ≥ ' . fcyc(TH['cyc_bad']) . ' siklus',
        ],
    ];

    /* == 3. STATUS UMUM UNIT =============================================== */
    $statuses = [$stV, $stC, $stT, $stP, $stK, $stY];
    $status = in_array('bahaya', $statuses, true) ? 'bahaya'
            : (in_array('waspada', $statuses, true) ? 'waspada' : 'normal');
    $labels = ['normal' => 'Normal', 'waspada' => 'Waspada', 'bahaya' => 'Bahaya'];

    /* == 4. BANNER PERINGATAN ============================================== */
    // Urutan penyebutan masalah: masalah paling kritis dulu.
    $order = ['temperatur' => $stT, 'tegangan' => $stV, 'arus' => $stC,
              'daya' => $stP, 'kapasitas' => $stK, 'siklus' => $stY];

    // Kalimat masalah per metrik (huruf kecil, nanti digabung menjadi paragraf).
    $masalah = [
        'tegangan' => $vUnder
            ? ($stV === 'bahaya'
                ? 'tegangan ' . f1($v) . ' V di bawah minimum ' . fnum(TH['volt_min_bad']) . ' V'
                : 'tegangan ' . f1($v) . ' V di bawah batas normal ' . fnum(TH['volt_min_warn']) . ' V')
            : ($stV === 'bahaya'
                ? 'tegangan ' . f1($v) . ' V di atas maksimum ' . fnum(TH['volt_max_bad']) . ' V'
                : 'tegangan ' . f1($v) . ' V di atas batas normal ' . fnum(TH['volt_max_warn']) . ' V'),
        'arus' => $stC === 'bahaya'
            ? 'arus ' . f1($cur) . ' A melebihi arus maksimum ' . f0($imax) . ' A'
            : 'arus ' . f1($cur) . ' A di atas batas aman ' . f0($imax * TH['cur_warn_frac']) . ' A',
        'temperatur' => $stT === 'bahaya'
            ? 'temperatur ' . fnum($temp) . ' °C melebihi batas ' . f0(TH['temp_bad']) . ' °C'
            : 'temperatur ' . fnum($temp) . ' °C di atas normal ' . f0(TH['temp_warn']) . ' °C',
        'daya' => $stP === 'bahaya'
            ? 'daya ' . f0($pwr) . ' W melebihi batas pack ' . f0($pmax) . ' W'
            : 'daya ' . f0($pwr) . ' W di atas 50% batas pack ' . f0($pmax) . ' W',
        'kapasitas' => $stK === 'bahaya'
            ? 'kapasitas terpakai ' . f2($dah) . ' Ah melebihi kapasitas nominal ' . f0($nom) . ' Ah'
            : 'kapasitas terpakai ' . f2($dah) . ' Ah mendekati kapasitas nominal ' . f0($nom) . ' Ah',
        'siklus' => $stY === 'bahaya'
            ? 'siklus ' . f0($cyc) . ' melebihi umur pakai ' . fcyc(TH['cyc_bad']) . ' siklus'
            : 'siklus ' . f0($cyc) . ' mendekati umur pakai ' . fcyc(TH['cyc_bad']) . ' siklus',
    ];

    // Gabungkan kalimat masalah: "A", "A dan B", atau "A, B, dan C".
    // Hanya masalah pada TINGKAT status unit yang disebut di banner agar
    // pesannya tetap singkat (masalah ringan tetap tampil di panel peringatan).
    $banner = null;
    if ($status !== 'normal') {
        $daftar = [];
        foreach ($order as $k => $st) if ($st === $status) $daftar[] = $masalah[$k];
        $n = count($daftar);
        $kalimat = $n === 1 ? $daftar[0]
                 : implode(', ', array_slice($daftar, 0, -1)) . ' dan ' . end($daftar);
        // Huruf pertama dikapitalisasi agar menjadi kalimat yang benar.
        $kalimat = ucfirst($kalimat);
        $saran = $status === 'bahaya'
            ? 'Hentikan pemakaian, lalu periksa sel, BMS, dan konektor.'
            : 'Kurangi beban dan pantau unit secara berkala.';
        $banner = [
            'level'   => $status,
            'title'   => strtoupper($status) . ' · ' . $u['name'],
            'message' => $kalimat . '. ' . $saran,
        ];
    }

    /* == 5. DAFTAR "PERINGATAN & STATUS" =================================== */
    // Baris rincian singkat untuk panel kanan (tanpa stempel waktu; nanti
    // ditambahkan " · HH:MM" oleh JavaScript dari kolom updated_at).
    $ringkas = [
        'tegangan' => $stV === 'bahaya'
            ? ($vUnder ? 'Di bawah minimum ' . fnum(TH['volt_min_bad']) . " V ($cells sel)"
                       : 'Di atas maksimum ' . fnum(TH['volt_max_bad']) . " V ($cells sel)")
            : ($vUnder ? 'Di bawah batas normal ' . fnum(TH['volt_min_warn']) . " V ($cells sel)"
                       : 'Di atas batas normal ' . fnum(TH['volt_max_warn']) . " V ($cells sel)"),
        'arus' => $stC === 'bahaya'
            ? 'Melebihi arus maksimum ' . f0($imax) . ' A'
            : 'Di atas batas aman ' . f0($imax * TH['cur_warn_frac']) . ' A',
        'temperatur' => $stT === 'bahaya'
            ? 'Melebihi batas bahaya ' . f0(TH['temp_bad']) . ' °C'
            : 'Di atas batas normal ' . f0(TH['temp_warn']) . ' °C',
        'daya' => $stP === 'bahaya'
            ? 'Melebihi batas daya pack ' . f0($pmax) . ' W'
            : 'Di atas 50% batas daya ' . f0($pmax * TH['pwr_warn_frac']) . ' W',
        'kapasitas' => $stK === 'bahaya'
            ? 'Melebihi 90% kapasitas nominal ' . f0($nom) . ' Ah'
            : 'Mendekati kapasitas nominal ' . f0($nom) . ' Ah',
        'siklus' => $stY === 'bahaya'
            ? 'Melebihi umur pakai ' . fcyc(TH['cyc_bad']) . ' siklus'
            : 'Mendekati umur pakai ' . fcyc(TH['cyc_bad']) . ' siklus',
    ];
    // Judul baris peringatan, mis. "Temperatur 68,5 °C".
    $judul = [
        'tegangan'  => 'Tegangan ' . f1($v) . ' V',
        'arus'      => 'Arus ' . f1($cur) . ' A',
        'temperatur'=> 'Temperatur ' . fnum($temp) . ' °C',
        'daya'      => 'Daya ' . f0($pwr) . ' W',
        'kapasitas' => 'Kapasitas terpakai ' . f2($dah) . ' Ah',
        'siklus'    => 'Siklus ' . f0($cyc),
    ];

    $warnings = [];
    foreach ($order as $k => $st) {
        if ($st === 'normal') continue;
        $warnings[] = [
            'status' => $st,
            'title'  => $judul[$k],
            'detail' => $ringkas[$k],
            'time'   => $jam,
        ];
    }

    // Bila ada masalah tapi arus masih aman, tambahkan baris hijau sebagai
    // pemberitahuan positif (sama seperti tampilan referensi).
    if ($warnings && $stC === 'normal') {
        $warnings[] = [
            'status' => 'normal',
            'title'  => $judul['arus'],
            'detail' => 'Dalam batas aman (≤ ' . f0($imax * TH['cur_warn_frac']) . ' A)',
            'time'   => $jam,
        ];
    }
    // Bila semua metrik sehat, tampilkan satu baris "semua aman".
    if (!$warnings) {
        $warnings[] = [
            'status' => 'normal',
            'title'  => 'Semua metrik aman',
            'detail' => 'Tidak ada peringatan untuk unit ini',
            'time'   => $jam,
        ];
    }

    /* == 6. RANGKAIAN HASIL ================================================ */
    return [
        'status'   => $status,                    // status umum unit
        'label'    => $labels[$status],           // label pil: Normal/Waspada/Bahaya
        'metrics'  => $metrics,                   // 6 kartu metrik
        'banner'   => $banner,                    // null bila sehat
        'warnings' => $warnings,                  // daftar peringatan & status
    ];
}

/* ---------------------------------------------------------------------------
 *  DATA ARMADA — dipakai bersama oleh index.php dan api.php?action=list
 * ------------------------------------------------------------------------- */

/**
 * Ambil seluruh unit lengkap dengan indeks kesehatan, evaluasi telemetri,
 * status online/offline, dan ringkasan singkat untuk kartu di panel kiri.
 *
 * @return array baris-baris units yang sudah diperkaya
 */
function fleet_data(PDO $db): array {
    $rows = $db->query('SELECT * FROM units ORDER BY id')->fetchAll();
    foreach ($rows as &$r) {
        // Evaluasi telemetri (status metrik, banner, peringatan).
        $r['tlm'] = telemetry_eval($r);

        // Indeks kesehatan baterai (BHI) — dipakai untuk chip kecil di judul.
        $r['bhi'] = battery_health($r);

        // Status koneksi ESP32.
        $r['linked'] = (int)$r['last_seen'] > 0;                          // pernah terhubung
        $r['online'] = $r['linked'] && (time() - (int)$r['last_seen']) < ONLINE_WINDOW;

        // Ringkasan satu baris pada kartu unit, mis. "12,4 V · 6,0 A · 68,5 °C · online".
        // Temperatur memakai format cerdas (34 -> "34", 47,5 -> "47,5") agar
        // persis seperti tampilan referensi.
        $r['summary'] = f1((float)$r['voltage']) . ' V · '
                      . f1((float)$r['current']) . ' A · '
                      . fnum((float)$r['temp']) . ' °C'
                      . ($r['linked'] ? ($r['online'] ? ' · online' : ' · offline') : '');
    }
    return $rows;
}
