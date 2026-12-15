@echo off
chcp 65001 >nul
title Pantau Sepeda Listrik - localhost
cd /d "%~dp0"

set "PHP="
where php >nul 2>nul && set "PHP=php"
if not defined PHP if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not defined PHP if exist "D:\xampp\php\php.exe" set "PHP=D:\xampp\php\php.exe"
if not defined PHP if exist "C:\laragon\bin\php\php.exe" set "PHP=C:\laragon\bin\php\php.exe"

if not defined PHP (
  echo [!] PHP tidak ditemukan.
  echo     Pasang XAMPP ^(https://www.apachefriends.org^) atau PHP 8.x,
  echo     atau edit baris "set PHP=" di berkas ini ke lokasi php.exe Anda.
  pause
  exit /b 1
)

echo Memakai PHP: %PHP%
echo Server berjalan di http://localhost:8000  ^(Ctrl+C untuk berhenti^)
start "" http://localhost:8000
"%PHP%" -S 0.0.0.0:8000 -t public public/index.php
pause
