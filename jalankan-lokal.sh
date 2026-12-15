#!/usr/bin/env bash
# Menjalankan aplikasi di localhost (Linux/macOS). Ctrl+C untuk berhenti.
#   ./jalankan-lokal.sh       -> hanya komputer ini (localhost:8000)
#   ./jalankan-lokal.sh lan   -> bisa diakses ESP32/HP di jaringan yang sama
cd "$(dirname "$0")"
command -v php >/dev/null || { echo "PHP belum terpasang (butuh PHP >= 8.0 + pdo_sqlite)"; exit 1; }
HOST=localhost; [ "$1" = "lan" ] && HOST=0.0.0.0
echo "Berjalan di http://localhost:8000"
PHP_CLI_SERVER_WORKERS=4 php -S "$HOST:8000" -t public public/index.php
