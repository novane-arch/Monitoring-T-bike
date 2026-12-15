<?php
/**
 * ============================================================================
 *  CONTROLLER DASAR — core/Controller.php
 * ============================================================================
 *  Semua controller aplikasi (folder app/Controllers) mewarisi kelas ini.
 *  Saat ini menyediakan satu pintasan praktis:
 *
 *      return $this->view('dashboard', $data);
 *
 *  yang merender template app/Views/dashboard.php lalu mengembalikan HTML
 *  sebagai string (framework yang mengirimkannya ke browser).
 * ============================================================================
 */

namespace Core;

abstract class Controller
{
    /** Render template dari app/Views/ dan kembalikan HTML-nya. */
    protected function view(string $template, array $data = []): string
    {
        return View::render($template, $data);
    }
}
