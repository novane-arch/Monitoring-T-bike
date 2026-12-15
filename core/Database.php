<?php
/**
 * ============================================================================
 *  KONEKSI DATABASE — core/Database.php
 * ============================================================================
 *  Menyediakan SATU objek PDO untuk seluruh aplikasi (pola singleton).
 *
 *  Lokasi berkas database diambil dari konfigurasi 'db.path'
 *  (lihat config/app.php). Folder-nya dibuat otomatis bila belum ada,
 *  sehingga aplikasi langsung jalan tanpa persiapan apa pun.
 *
 *  Pemakaian dari model:
 *
 *      $rows = self::db()->query('SELECT ...')->fetchAll();
 *      $st   = self::db()->prepare('SELECT ... WHERE id = ?');
 * ============================================================================
 */

namespace Core;

use PDO;
use RuntimeException;

final class Database
{
    /** Cache objek PDO — dibuka sekali per request. */
    private static ?PDO $pdo = null;

    /** Jangan diinstansiasi; gunakan Database::pdo(). */
    private function __construct()
    {
    }

    /** Kembalikan koneksi PDO (dibuat pada pemanggilan pertama). */
    public static function pdo(): PDO
    {
        if (self::$pdo !== null) return self::$pdo;

        // Lokasi berkas SQLite dari config/app.php.
        $path = App::config('db.path');
        if (!is_string($path) || $path === '') {
            throw new RuntimeException('Konfigurasi "db.path" belum diatur.');
        }

        // Pastikan folder data/ ada dan dapat ditulis.
        $dir = dirname($path);
        if (!is_dir($dir)) mkdir($dir, 0775, true);

        self::$pdo = new PDO('sqlite:' . $path);
        // Lempar exception saat SQL gagal (bukan diam saja) agar mudah ditebak.
        self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Hasil query berupa array asosiatif secara bawaan.
        self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // WAL: pembacaan & penulisan bersamaan lebih aman untuk telemetri IoT.
        self::$pdo->exec('PRAGMA journal_mode = WAL');

        return self::$pdo;
    }
}
