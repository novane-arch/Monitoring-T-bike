<?php
/**
 * ============================================================================
 *  LAYANAN TELEMETRI — app/Services/TelemetryService.php
 * ============================================================================
 *  "Otak" tampilan dasbor. Tugasnya menilai setiap besaran telemetri
 *  (tegangan, arus, temperatur, daya, kapasitas, siklus) terhadap ambang
 *  batas keselamatan, lalu menghasilkan model tampilan yang langsung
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

namespace App\Services;

use App\Models\Unit;
use Core\App;

class TelemetryService
{
    /* ---------------------------------------------------------------------------
     *  AMBANG BATAS (silakan disesuaikan dengan spesifikasi pack baterai Anda)
     *  Nilai di bawah mengacu pada pack Li-ion 5 sel seri (5S).
     * ------------------------------------------------------------------------- */
    public const TH = [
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

        // Sisa isi baterai (SoC) — dipakai pewarnaan tabel Riwayat & Laporan
        'soc_warn'      => 30,      // di bawah 30%               -> WASPADA
        'soc_bad'       => 20,      // di bawah 20%               -> BAHAYA

        'cells'         => 5,       // jumlah sel seri (untuk keterangan "(5 sel)")
    ];

    /* ---------------------------------------------------------------------------
     *  FORMAT ANGKA GAYA INDONESIA (koma sebagai desimal, titik sebagai ribuan)
     * ------------------------------------------------------------------------- */

    /** Format 2 desimal TANPA pembulatan ke bulat: 6.73 -> "6,73". Dipakai tegangan, arus, suhu, daya. */
    public static function f1(float $v): string { return number_format($v, 2, ',', ''); }

    /** Format 2 angka desimal: 0.744 -> "0,74". */
    public static function f2(float $v): string { return number_format($v, 2, ',', ''); }

    /** Format bilangan bulat: 980 -> "980", 1234 -> "1.234". */
    public static function f0(float $v): string { return number_format($v, 0, ',', '.'); }

    /** Format cerdas: 15.0 -> "15", 16.5 -> "16,5", 21.75 -> "21,75". */
    public static function fnum(float $v): string
    {
        if (floor($v) == $v)    return (string)(int)$v;                 // bilangan bulat
        if (round($v, 1) == $v) return number_format($v, 1, ',', '');   // satu desimal
        return number_format($v, 2, ',', '');                           // dua desimal
    }

    /** Format ambang siklus TANPA pemisah ribuan: 1000 -> "1000" (bukan "1.000"). */
    public static function fcyc(int $v): string { return (string)$v; }

    /* ---------------------------------------------------------------------------
     *  STATUS CEPAT SATU NILAI (dipakai halaman Riwayat & Laporan)
     *  -------------------------------------------------------------------------
     *  Mengembalikan 'normal' | 'waspada' | 'bahaya' untuk satu besaran.
     *  Dipakai PHP (pewarnaan sel PDF/XLSX saat export) dan ditiru di
     *  assets/js/riwayat.js untuk pewarnaan tabel di web — keduanya membaca
     *  ambang yang sama dari TH agar tidak pernah beda pendapat.
     * ------------------------------------------------------------------------- */

    /** Status tegangan pack (cek sisi rendah lalu sisi tinggi/overcharge). */
    public static function voltStatus(float $v): string
    {
        $th = self::TH;
        if ($v < $th['volt_min_bad'] || $v > $th['volt_max_bad']) return 'bahaya';
        if ($v < $th['volt_min_warn'] || $v > $th['volt_max_warn']) return 'waspada';
        return 'normal';
    }

    /** Status temperatur baterai. */
    public static function tempStatus(float $t): string
    {
        $th = self::TH;
        if ($t > $th['temp_bad'])  return 'bahaya';
        if ($t > $th['temp_warn']) return 'waspada';
        return 'normal';
    }

    /** Status sisa isi baterai (SoC). */
    public static function socStatus(float $soc): string
    {
        $th = self::TH;
        if ($soc < $th['soc_bad'])  return 'bahaya';
        if ($soc < $th['soc_warn']) return 'waspada';
        return 'normal';
    }

    /**
     * Status indeks kesehatan baterai (BHI).
     * Ambang 40/60 mengikuti label BatteryService:
     * < 40 "Butuh perawatan", < 60 "Perlu dipantau", selebihnya sehat.
     */
    public static function bhiStatus(float $bhi): string
    {
        if ($bhi < 40) return 'bahaya';
        if ($bhi < 60) return 'waspada';
        return 'normal';
    }

    /* ---------------------------------------------------------------------------
     *  EVALUASI UTAMA
     * ------------------------------------------------------------------------- */

    /**
     * Evaluasi seluruh metrik satu unit dan susun model tampilannya.
     *
     * @param array $u baris tabel units (dengan kolom updated_at untuk stempel waktu)
     * @return array berisi: status, label, metrics[6], banner, warnings
     */
    public static function eval(array $u): array
    {
        $th = self::TH;   // ambang batas (dipendekkan agar ringkas)

        // ---- Ambil nilai mentah dari data unit --------------------------------
        $v     = (float)($u['voltage'] ?? 0);                 // tegangan (V)
        $cur   = abs((float)($u['current'] ?? 0));            // arus beban (A)
        $temp  = (float)($u['temp'] ?? 25);                   // temperatur (°C)
        $cyc   = max(0, (float)($u['cycles'] ?? 0));          // siklus setara
        $dah   = max(0, (float)($u['discharged_ah'] ?? 0));   // Ah terpakai jendela ini
        $imax  = max(1.0, (float)($u['max_current'] ?? 20));  // arus maksimum (A)
        $nom   = max(0.1, (float)($u['capacity_ah'] ?? 10));  // kapasitas nominal (Ah)
        $pwr   = $v * $cur;                                   // daya sesaat (W)
        $pmax  = 21.0 * $imax;                                // batas daya pack (W)
        $cells = $th['cells'];

        // Stempel waktu "HH:MM" dari updated_at (format "YYYY-MM-DD HH:MM:SS")
        $jam = substr((string)($u['updated_at'] ?? ''), 11, 5);

        /* == 1. STATUS PER METRIK ============================================= */

        // Tegangan: cek sisi rendah (lebih umum) lalu sisi tinggi (overcharge).
        if ($v < $th['volt_min_bad'] || $v > $th['volt_max_bad'])       $stV = 'bahaya';
        elseif ($v < $th['volt_min_warn'] || $v > $th['volt_max_warn']) $stV = 'waspada';
        else                                                            $stV = 'normal';
        $vUnder = $v < $th['volt_min_warn'];                 // true = tegangan rendah

        // Arus: proporsional terhadap arus maksimum unit.
        $stC = $cur >= $imax ? 'bahaya'
             : ($cur > $imax * $th['cur_warn_frac'] ? 'waspada' : 'normal');

        // Temperatur: tiga pita — normal / waspada / bahaya.
        if      ($temp > $th['temp_bad'])  $stT = 'bahaya';
        elseif  ($temp > $th['temp_warn']) $stT = 'waspada';
        else                               $stT = 'normal';

        // Daya: proporsional terhadap batas daya pack.
        $stP = $pwr > $pmax * $th['pwr_bad_frac'] ? 'bahaya'
             : ($pwr > $pmax * $th['pwr_warn_frac'] ? 'waspada' : 'normal');

        // Kapasitas terpakai: proporsional terhadap kapasitas nominal.
        $stK = $dah > $nom * $th['cap_bad_frac'] ? 'bahaya'
             : ($dah > $nom * $th['cap_warn_frac'] ? 'waspada' : 'normal');

        // Siklus: mendekati / melewati umur pakai.
        if      ($cyc >= $th['cyc_bad'])  $stY = 'bahaya';
        elseif  ($cyc >= $th['cyc_warn']) $stY = 'waspada';
        else                              $stY = 'normal';

        /* == 2. KARTU METRIK =================================================== */
        // Setiap kartu berisi semua teks yang dibutuhkan tampilan, sehingga
        // JavaScript cukup menempelkannya tanpa menghitung apa pun.
        $metrics = [
            [
                'key' => 'tegangan', 'label' => 'Tegangan',
                'value' => $v, 'formatted' => self::f1($v), 'unit' => 'V',
                'status' => $stV,
                'pct' => BatteryService::clampv($v / $th['volt_scale'] * 100),
                'note' => $stV === 'normal' ? null : ($vUnder
                    ? ($stV === 'bahaya' ? 'Di bawah batas minimum ' . self::fnum($th['volt_min_bad']) . ' V'
                                         : 'Di bawah batas normal ' . self::fnum($th['volt_min_warn']) . ' V')
                    : ($stV === 'bahaya' ? 'Di atas batas maksimum ' . self::fnum($th['volt_max_bad']) . ' V'
                                         : 'Di atas batas normal ' . self::fnum($th['volt_max_warn']) . ' V')),
                'range' => 'Normal ' . self::fnum($th['volt_min_warn']) . '–' . self::fnum($th['volt_max_warn'])
                         . ' V · Waspada < ' . self::fnum($th['volt_min_warn'])
                         . ' V · Bahaya < ' . self::fnum($th['volt_min_bad']) . " V (pack $cells sel)",
            ],
            [
                'key' => 'arus', 'label' => 'Arus',
                'value' => $cur, 'formatted' => self::f1($cur), 'unit' => 'A',
                'status' => $stC,
                'pct' => BatteryService::clampv($cur / $imax * 100),
                'note' => $stC === 'normal' ? null : ($stC === 'bahaya'
                    ? 'Melebihi arus maksimum ' . self::f0($imax) . ' A'
                    : 'Di atas batas aman ' . self::f0($imax * $th['cur_warn_frac']) . ' A'),
                'range' => 'Normal ≤ ' . self::f0($imax * $th['cur_warn_frac']) . ' A · Waspada '
                         . self::f0($imax * $th['cur_warn_frac']) . '–' . self::f0($imax)
                         . ' A · Bahaya ≥ ' . self::f0($imax) . ' A (arus maks)',
            ],
            [
                'key' => 'temperatur', 'label' => 'Temperatur',
                'value' => $temp, 'formatted' => self::f1($temp), 'unit' => '°C',
                'status' => $stT,
                'pct' => BatteryService::clampv($temp / $th['temp_scale'] * 100),
                'note' => $stT === 'normal' ? null : ($stT === 'bahaya'
                    ? 'Melebihi batas bahaya ' . self::f0($th['temp_bad']) . ' °C'
                    : 'Di atas batas normal ' . self::f0($th['temp_warn']) . ' °C'),
                'range' => 'Normal ≤ ' . self::f0($th['temp_warn']) . ' °C · Waspada '
                         . self::f0($th['temp_warn']) . '–' . self::f0($th['temp_bad'])
                         . ' °C · Bahaya > ' . self::f0($th['temp_bad']) . ' °C',
            ],
            [
                'key' => 'daya', 'label' => 'Daya',
                'value' => $pwr, 'formatted' => self::f1($pwr), 'unit' => 'W',
                'status' => $stP,
                'pct' => BatteryService::clampv($pwr / $pmax * 100),
                'note' => $stP === 'normal' ? null : ($stP === 'bahaya'
                    ? 'Melebihi batas daya pack ' . self::f0($pmax) . ' W'
                    : 'Di atas 50% batas daya ' . self::f0($pmax * $th['pwr_warn_frac']) . ' W'),
                'range' => 'Tegangan × arus · batas pack ' . self::f0($pmax) . ' W',
            ],
            [
                'key' => 'kapasitas', 'label' => 'Kapasitas terpakai',
                'value' => $dah, 'formatted' => self::f2($dah), 'unit' => 'Ah',
                'status' => $stK,
                'pct' => BatteryService::clampv($dah / $nom * 100),
                'note' => $stK === 'normal' ? null : ($stK === 'bahaya'
                    ? 'Melebihi 90% kapasitas nominal'
                    : 'Mendekati kapasitas nominal'),
                'range' => 'Ah keluar sejak laporan ESP32 terakhir · nominal ' . self::f0($nom) . ' Ah',
            ],
            [
                'key' => 'siklus', 'label' => 'Siklus',
                'value' => $cyc, 'formatted' => self::f0($cyc), 'unit' => 'siklus',
                'status' => $stY,
                'pct' => BatteryService::clampv($cyc / $th['cyc_bad'] * 100),
                'note' => $stY === 'normal' ? null : ($stY === 'bahaya'
                    ? 'Melebihi umur pakai ' . self::fcyc($th['cyc_bad']) . ' siklus'
                    : 'Mendekati batas umur pakai'),
                'range' => 'Normal < ' . self::fcyc($th['cyc_warn']) . ' · Waspada ≥ ' . self::fcyc($th['cyc_warn'])
                         . ' · Bahaya ≥ ' . self::fcyc($th['cyc_bad']) . ' siklus',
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
                    ? 'tegangan ' . self::f1($v) . ' V di bawah minimum ' . self::fnum($th['volt_min_bad']) . ' V'
                    : 'tegangan ' . self::f1($v) . ' V di bawah batas normal ' . self::fnum($th['volt_min_warn']) . ' V')
                : ($stV === 'bahaya'
                    ? 'tegangan ' . self::f1($v) . ' V di atas maksimum ' . self::fnum($th['volt_max_bad']) . ' V'
                    : 'tegangan ' . self::f1($v) . ' V di atas batas normal ' . self::fnum($th['volt_max_warn']) . ' V'),
            'arus' => $stC === 'bahaya'
                ? 'arus ' . self::f1($cur) . ' A melebihi arus maksimum ' . self::f0($imax) . ' A'
                : 'arus ' . self::f1($cur) . ' A di atas batas aman ' . self::f0($imax * $th['cur_warn_frac']) . ' A',
            'temperatur' => $stT === 'bahaya'
                ? 'temperatur ' . self::f1($temp) . ' °C melebihi batas ' . self::f0($th['temp_bad']) . ' °C'
                : 'temperatur ' . self::f1($temp) . ' °C di atas normal ' . self::f0($th['temp_warn']) . ' °C',
            'daya' => $stP === 'bahaya'
                ? 'daya ' . self::f1($pwr) . ' W melebihi batas pack ' . self::f0($pmax) . ' W'
                : 'daya ' . self::f1($pwr) . ' W di atas 50% batas pack ' . self::f0($pmax) . ' W',
            'kapasitas' => $stK === 'bahaya'
                ? 'kapasitas terpakai ' . self::f2($dah) . ' Ah melebihi kapasitas nominal ' . self::f0($nom) . ' Ah'
                : 'kapasitas terpakai ' . self::f2($dah) . ' Ah mendekati kapasitas nominal ' . self::f0($nom) . ' Ah',
            'siklus' => $stY === 'bahaya'
                ? 'siklus ' . self::f0($cyc) . ' melebihi umur pakai ' . self::fcyc($th['cyc_bad']) . ' siklus'
                : 'siklus ' . self::f0($cyc) . ' mendekati umur pakai ' . self::fcyc($th['cyc_bad']) . ' siklus',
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
                ? ($vUnder ? 'Di bawah minimum ' . self::fnum($th['volt_min_bad']) . " V ($cells sel)"
                           : 'Di atas maksimum ' . self::fnum($th['volt_max_bad']) . " V ($cells sel)")
                : ($vUnder ? 'Di bawah batas normal ' . self::fnum($th['volt_min_warn']) . " V ($cells sel)"
                           : 'Di atas batas normal ' . self::fnum($th['volt_max_warn']) . " V ($cells sel)"),
            'arus' => $stC === 'bahaya'
                ? 'Melebihi arus maksimum ' . self::f0($imax) . ' A'
                : 'Di atas batas aman ' . self::f0($imax * $th['cur_warn_frac']) . ' A',
            'temperatur' => $stT === 'bahaya'
                ? 'Melebihi batas bahaya ' . self::f0($th['temp_bad']) . ' °C'
                : 'Di atas batas normal ' . self::f0($th['temp_warn']) . ' °C',
            'daya' => $stP === 'bahaya'
                ? 'Melebihi batas daya pack ' . self::f0($pmax) . ' W'
                : 'Di atas 50% batas daya ' . self::f0($pmax * $th['pwr_warn_frac']) . ' W',
            'kapasitas' => $stK === 'bahaya'
                ? 'Melebihi 90% kapasitas nominal ' . self::f0($nom) . ' Ah'
                : 'Mendekati kapasitas nominal ' . self::f0($nom) . ' Ah',
            'siklus' => $stY === 'bahaya'
                ? 'Melebihi umur pakai ' . self::fcyc($th['cyc_bad']) . ' siklus'
                : 'Mendekati umur pakai ' . self::fcyc($th['cyc_bad']) . ' siklus',
        ];
        // Judul baris peringatan, mis. "Temperatur 68,5 °C".
        $judul = [
            'tegangan'  => 'Tegangan ' . self::f1($v) . ' V',
            'arus'      => 'Arus ' . self::f1($cur) . ' A',
            'temperatur'=> 'Temperatur ' . self::f1($temp) . ' °C',
            'daya'      => 'Daya ' . self::f1($pwr) . ' W',
            'kapasitas' => 'Kapasitas terpakai ' . self::f2($dah) . ' Ah',
            'siklus'    => 'Siklus ' . self::f0($cyc),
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
                'detail' => 'Dalam batas aman (≤ ' . self::f0($imax * $th['cur_warn_frac']) . ' A)',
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
     *  DATA ARMADA — dipakai bersama oleh halaman dasbor dan /api/list
     * ------------------------------------------------------------------------- */

    /**
     * Ambil seluruh unit lengkap dengan indeks kesehatan, evaluasi telemetri,
     * status online/offline, dan ringkasan singkat untuk kartu di panel kiri.
     *
     * @return array baris-baris units yang sudah diperkaya
     */
    public static function fleet(): array
    {
        $rows = Unit::all();
        foreach ($rows as &$r) {
            // Evaluasi telemetri (status metrik, banner, peringatan).
            $r['tlm'] = self::eval($r);

            // Indeks kesehatan baterai (BHI) — dipakai untuk chip kecil di judul.
            $r['bhi'] = BatteryService::health($r);

            // Status koneksi ESP32.
            $r['linked'] = (int)$r['last_seen'] > 0;                          // pernah terhubung
            $r['online'] = $r['linked']
                && (time() - (int)$r['last_seen']) < (int)App::config('online_window', 30);

            // Ringkasan satu baris pada kartu unit, mis. "12,4 V · 6,0 A · 68,5 °C · online".
            // Temperatur memakai format cerdas (34 -> "34", 47,5 -> "47,5") agar
            // persis seperti tampilan referensi.
            $r['summary'] = self::f1((float)$r['voltage']) . ' V · '
                          . self::f1((float)$r['current']) . ' A · '
                          . self::f1((float)$r['temp']) . ' °C'
                          . ($r['linked'] ? ($r['online'] ? ' · online' : ' · offline') : '');
        }
        return $rows;
    }
}
