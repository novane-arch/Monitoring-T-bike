<?php
/**
 * ============================================================================
 *  MODEL DASAR — core/Model.php
 * ============================================================================
 *  Kelas induk semua model (folder app/Models). Hanya menyediakan akses
 *  singkat ke koneksi database:
 *
 *      $rows = self::db()->query('SELECT ...')->fetchAll();
 *      $st   = self::db()->prepare('... WHERE id = ?');
 *
 *  Model = kelas yang tahu CARA membaca/menulis data, bukan cara menampilkannya.
 *  Logika bisnis yang lebih kompleks ditaruh di app/Services.
 * ============================================================================
 */

namespace Core;

use PDO;

abstract class Model
{
    /** Koneksi PDO (dibuka sekali per request, dibagikan semua model). */
    protected static function db(): PDO
    {
        return Database::pdo();
    }
}
