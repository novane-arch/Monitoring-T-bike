<?php
/**
 * ============================================================================
 *  MESIN TAMPILAN — core/View.php
 * ============================================================================
 *  Merender berkas template PHP dari folder app/Views/ menjadi string HTML.
 *
 *  Pemakaian dari controller:
 *
 *      return $this->view('dashboard', ['bootJson' => $json]);
 *
 *  Dua fitur praktis:
 *
 *  1. VARIABEL — kunci array $data otomatis menjadi variabel di dalam
 *     template. Sebagai tambahan, View selalu menyediakan:
 *        $base   path dasar URL (App::basePath()) untuk aset & tautan
 *                agar benar walau aplikasi terpasang di sub-folder.
 *
 *  2. TATA LETAK (layout) — bila template menulis variabel
 *        $layout = 'layout';
 *     (di dalam tag PHP pembuka template) maka hasil render template
 *     ($content) otomatis dibungkus ulang oleh app/Views/layout.php.
 *     Di dalam layout, cukup tempel isi $content di posisi yang diinginkan.
 *
 *  Keamanan: template bertanggung jawab meng-escape data dengan e($nilai).
 * ============================================================================
 */

namespace Core;

final class View
{
    /**
     * Render satu template (dengan layout bila diminta template-nya).
     *
     * @param string $template nama template tanpa ".php", mis. 'dashboard'
     * @param array  $data     variabel yang tersedia di dalam template
     */
    public static function render(string $template, array $data = []): string
    {
        $file = App::path('app/Views/' . $template . '.php');
        if (!is_file($file)) {
            throw new \RuntimeException('Tampilan tidak ditemukan: ' . $template);
        }

        // $base tersedia di SEMUA template (pintasan App::basePath()).
        $data['base'] = App::basePath();

        // Ubah kunci array menjadi variabel lokal: $data['units'] -> $units.
        // EXTR_SKIP = jangan menimpa variabel yang sudah ada.
        extract($data, EXTR_SKIP);

        // ---- 1. Render isi halaman -----------------------------------------
        ob_start();
        require $file;
        $content = (string)ob_get_clean();

        // ---- 2. Bungkus ke layout bila template mengaturnya ----------------
        // Template menandainya dengan variabel $layout = 'layout'; di baris
        // atas template (di dalam tag PHP pembukanya).
        if (!empty($layout)) {
            ob_start();
            require App::path('app/Views/' . $layout . '.php');
            return (string)ob_get_clean();
        }

        return $content;
    }
}
