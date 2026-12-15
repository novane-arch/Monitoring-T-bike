<?php
/**
 * ============================================================================
 *  LAYANAN BATERAI — app/Services/BatteryService.php
 * ============================================================================
 *  Berisi dua perhitungan inti aplikasi (tidak menyentuh database sama
 *  sekali — murni rumus, sehingga mudah diuji):
 *
 *  1. health()      -> Indeks Kesehatan Baterai (BHI) 0-100%.
 *     Skor gabungan berbobot dari lima aspek:
 *        SoH kapasitas 50% | siklus 15% | temperatur 15% | arus 10% | SoC 10%
 *
 *  2. estimateSoh() -> estimasi SoH kapasitas dari data ESP32
 *     memakai metode coulomb counting:
 *        Q_terukur = Ah_keluar / (delta SoC / 100)
 *        SoH       = Q_terukur / Q_nominal x 100
 *     Ah_keluar berasal dari integrasi arus sensor INA219, sedangkan
 *     delta SoC dihitung dari perubahan estimasi SoC saat beban ringan.
 * ============================================================================
 */

namespace App\Services;

class BatteryService
{
    /* ---- Parameter estimasi SoH dari data ESP32 --------------------------- */

    /** Penurunan SoC minimum (poin %) agar satu estimasi kapasitas dianggap valid. */
    public const SOH_MIN_DSOC = 15;

    /** Bobot estimasi baru terhadap nilai lama (penghalusan EMA). */
    public const SOH_EMA = 0.3;

    /**
     * Batasi nilai $v agar selalu berada di dalam rentang [$a, $b].
     * Dipakai di banyak tempat agar skor tidak keluar dari 0-100.
     */
    public static function clampv(float $v, float $a = 0, float $b = 100): float
    {
        return max($a, min($b, $v));
    }

    /**
     * Hitung Indeks Kesehatan Baterai (Battery Health Index).
     *
     * @param array $d data unit (minimal: soh, soc, current, max_current, temp, cycles)
     * @return array{health:float,label:string,maintenance:bool,hue:float,scores:array}
     *         hue = 0..120 (derajat HSL) untuk pewarnaan: 0 merah, 120 hijau.
     */
    public static function health(array $d): array
    {
        $soh  = self::clampv((float)($d['soh'] ?? 100));            // SoH kapasitas (%)
        $soc  = self::clampv((float)($d['soc'] ?? 50));             // sisa isi baterai (%)
        $cur  = abs((float)($d['current'] ?? 0));                   // arus beban (A)
        $imax = max(1.0, (float)($d['max_current'] ?? 20));         // arus maksimum (A)
        $temp = (float)($d['temp'] ?? 25);                          // temperatur (°C)
        $cyc  = max(0, (float)($d['cycles'] ?? 0));                 // jumlah siklus

        // --- Skor temperatur: ideal 15-35 °C, turun 4 poin per derajat di luar ---
        if ($temp >= 15 && $temp <= 35) $t = 100;
        elseif ($temp > 35)             $t = self::clampv(100 - ($temp - 35) * 4);
        else                            $t = self::clampv(100 - (15 - $temp) * 4);

        // --- Skor arus: aman sampai 50% arus maksimum, nol saat mencapai 100% ---
        $c = self::clampv(100 - max(0, $cur / $imax - 0.5) * 200);

        // --- Skor SoC: ideal 20-95%; terlalu rendah / terlalu penuh dikenai penalti
        if ($soc < 20)     $s = self::clampv($soc * 5);
        elseif ($soc > 95) $s = self::clampv(100 - ($soc - 95) * 10);
        else               $s = 100;

        // --- Skor siklus: 1000 siklus dianggap habis umur pakai ---
        $cy = self::clampv(100 - $cyc / 10);

        // --- Gabungkan dengan bobot masing-masing aspek ---
        $health = $soh * 0.50 + $cy * 0.15 + $t * 0.15 + $c * 0.10 + $s * 0.10;
        $health = round(self::clampv($health), 1);

        // Terjemahkan skor menjadi label yang mudah dibaca pengguna.
        if ($health < 40)      $label = 'Butuh perawatan';
        elseif ($health < 60)  $label = 'Perlu dipantau';
        elseif ($health < 80)  $label = 'Baik';
        else                   $label = 'Prima';

        return [
            'health'      => $health,
            'label'       => $label,
            'maintenance' => $health < 40,          // true -> muncul banner perawatan
            'hue'         => round($health * 1.2),  // 0 = merah, 120 = hijau
            'scores'      => [                      // rincian skor per aspek
                'SoH kapasitas' => round($soh),
                'Siklus'        => round($cy),
                'Temperatur'    => round($t),
                'Arus'          => round($c),
                'SoC'           => round($s),
            ],
        ];
    }

    /**
     * Perbarui jendela pengukuran & estimasi SoH kapasitas dari laporan ESP32.
     *
     * @param array $u        baris unit LAMA dari database (sebelum diperbarui)
     * @param float $dah      Ah yang keluar sejak laporan sebelumnya
     * @param float $socNew   SoC terbaru (%)
     * @param float $curNow   arus saat ini (A)
     * @return array          kolom-kolom yang harus diperbarui di tabel units
     */
    public static function estimateSoh(array $u, float $dah, float $socNew, float $curNow): array
    {
        $winAh  = (float)$u['win_ah'] + $dah;   // akumulasi Ah dalam jendela ini
        $winSoc = (float)$u['win_soc'];
        $out = ['win_ah' => $winAh, 'win_soc' => $winSoc];

        // Baterai baru saja diisi ulang / jendela belum dimulai -> mulai dari sini.
        if ($winSoc < 0 || $socNew > $winSoc + 5) {
            return ['win_ah' => 0.0, 'win_soc' => $socNew];
        }

        // Estimasi hanya dihitung saat beban ringan dan SoC stabil (tidak sedang sag).
        $settled = $curNow < 1.0 && abs($socNew - (float)$u['soc']) < 0.3;
        $dsoc = $winSoc - $socNew;
        if (!$settled || $dsoc < self::SOH_MIN_DSOC || $winAh <= 0) return $out;

        $nom = max(0.1, (float)$u['capacity_ah']);
        $cap = $winAh / ($dsoc / 100);                    // kapasitas terukur (Ah)
        $out['win_ah'] = 0.0; $out['win_soc'] = $socNew;  // mulai jendela berikutnya
        if ($cap < 0.3 * $nom || $cap > 1.3 * $nom) return $out;   // di luar batas wajar, abaikan

        // Haluskan dengan EMA agar satu pengukuran buruk tidak membuat SoH melompat.
        $n   = (int)$u['soh_samples'];
        $est = $n === 0 ? $cap : (1 - self::SOH_EMA) * (float)$u['cap_est_ah'] + self::SOH_EMA * $cap;
        return $out + [
            'cap_est_ah'  => round($est, 3),
            'soh_samples' => $n + 1,
            'soh'         => round(self::clampv($est / $nom * 100), 1),
        ];
    }
}
