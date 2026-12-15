<?php
/**
 * ============================================================================
 *  FUNGSI BANTU GLOBAL — core/helpers.php
 * ============================================================================
 *  Kumpulan fungsi serbaguna yang dipakai template (app/Views) dan kode
 *  aplikasi. Berkas ini TIDAK memiliki namespace supaya fungsinya terdaftar
 *  di ruang nama GLOBAL — penting karena:
 *
 *    - berkas dengan "namespace Core;" di atasnya mendefinisikan fungsi
 *      di dalam namespace tersebut (mis. fungsi e() di App.php akan
 *      menjadi Core\e, bukan e), sedangkan template memanggil e() global;
 *    - karena itu helpers.php sengaja dipisahkan dan dimuat langsung oleh
 *      public/index.php setelah core/App.php.
 * ============================================================================
 */

if (!function_exists('e')) {
    /**
     * Escape teks untuk HTML (proteksi XSS).
     * Pintasan htmlspecialchars — SELALU pakai e($nilai) di template saat
     * menempelkan data yang berasal dari database atau input pengguna.
     */
    function e(string|null $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}
