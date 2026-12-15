# Pantau Sepeda Listrik

Dasbor telemetri armada sepeda listrik berbasis **PHP + SQLite + JavaScript
murni**, kini dibangun di atas **framework MVC mini buatan sendiri** (folder
`core/`, tanpa dependensi Composer). Aplikasi menerima laporan berkala dari
perangkat **ESP32** (sensor INA219 + DS18B20), menilai setiap metrik terhadap
ambang batas keselamatan, lalu menampilkannya sebagai kartu status berwarna,
banner peringatan, dan grafik riwayat temperatur — lengkap dengan **mode
terang dan mode gelap** serta halaman **Riwayat & Laporan** yang dapat
diunduh sebagai **Excel (XLSX), CSV, dan PDF**.

```
┌─────────────────────────────────────────────────────────────────┐
│  ⚡ Pantau Sepeda Listrik          4 unit · 1 waspada · 1 bahaya │
├──────────────┬──────────────────────────────────────────────────┤
│ Unit         │  ■ BAHAYA · EB-04 Cadangan Gudang                │
│ ┌──────────┐ │  Temperatur 68,5 °C melebihi batas 55 °C dan…   │
│ │EB-01     │ │  ┌────────┐┌────────┐┌────────┐                 │
│ │EB-02     │ │  │Tegangan││  Arus  ││Temperat│  ← 6 kartu      │
│ │EB-03     │ │  └────────┘└────────┘└────────┘                 │
│ │EB-04 ◄───│ │  ┌────────┐┌────────┐┌────────┐                 │
│ └──────────┘ │  │  Daya  ││Kapasita││ Siklus │                 │
│ +Tambah unit │  └────────┘└────────┘└────────┘                 │
│              │  ┌─ Riwayat temperatur ──┐┌─ Peringatan ──┐     │
└──────────────┴──────────────────────────┴────────────────┴─────┘
```

---

## 1. Arsitektur Framework MVC

Proyek ini tidak lagi berupa kumpulan berkas PHP lepas — semua permintaan
HTTP kini mengalir lewat satu pintu (pola *front controller*) lalu dibagi
oleh Router ke Controller, Model, dan View.

### Siklus hidup satu permintaan

```
browser ──> public/index.php (front controller)
                 │
                 ├── core/App.php        boot: konfigurasi + autoloader
                 ├── core/Router.php     cocokkan URL dengan rute
                 │
                 ├── app/Controllers/    atur alur (tanpa SQL, tanpa rumus)
                 │       ├── app/Models/     akses database (SQL)
                 │       └── app/Services/   logika bisnis (rumus baterai,
                 │                            evaluasi ambang batas)
                 │
                 ├── app/Views/          template HTML (+ layout)
                 └── core/Response.php   jawaban JSON/HTML ke browser
```

### Struktur berkas

```
ebike-monitor/
├── public/                   ← SATU-SATUNYA folder yang diakses browser
│   ├── index.php             Front controller (pintu masuk semua request)
│   ├── .htaccess             Rewrite URL bersih untuk Apache/XAMPP
│   └── assets/
│       ├── css/style.css     Seluruh gaya + tema terang/gelap (CSS variables)
│       └── js/
│           ├── theme.js      Pengelola tema terang/gelap (localStorage)
│           ├── chart.js      Grafik garis kanvas ringan (tanpa library)
│           ├── app.js        Logika dasbor: render, polling, modal form
│           └── riwayat.js    Logika halaman Riwayat & Laporan
│
├── core/                     ← FRAMEWORK (tidak bergantung aplikasi — bisa
│   │                            disalin utuh untuk proyek baru)
│   ├── App.php               Bootstrap: konfigurasi, autoloader, dispatch
│   ├── Router.php            Pencocokan URL + parameter {nama}
│   ├── Request.php           Pembungkus rapi $_GET/$_POST/$_SERVER/body JSON
│   ├── Response.php          Pabrik jawaban json()/html()/text()/download()
│   ├── Controller.php        Induk semua controller (pintasan view())
│   ├── Model.php             Induk semua model (pintasan db())
│   ├── Database.php          Koneksi PDO singleton (SQLite)
│   ├── View.php              Mesin render template + layout
│   └── helpers.php           Fungsi bantu global, mis. e() anti-XSS
│
├── app/                      ← KODE APLIKASI (khusus proyek ini)
│   ├── Controllers/
│   │   ├── DashboardController.php   GET /  (halaman dasbor)
│   │   ├── ApiController.php         Seluruh endpoint /api/... dasbor & ESP32
│   │   └── RiwayatController.php     Halaman, data, dan export Riwayat & Laporan
│   ├── Models/
│   │   ├── Unit.php           Tabel units + history: skema, seed, CRUD,
│   │   │                      penerapan laporan telemetri ESP32
│   │   └── Telemetry.php      Kueri laporan: filter, paginasi, agregat
│   ├── Services/
│   │   ├── BatteryService.php       Rumus indeks kesehatan + estimasi SoH
│   │   └── TelemetryService.php     Ambang batas + evaluasi + data armada
│   ├── Lib/                   ← PUSTAKA EXPORT (PHP murni, tanpa dependensi)
│   │   ├── ZipWriter.php      Penulis arsip ZIP mini (dipakai XlsxWriter)
│   │   ├── XlsxWriter.php     Pembangkit berkas Excel .xlsx berformat
│   │   ├── CsvWriter.php      CSV ramah Excel Indonesia (BOM + ";" + koma)
│   │   └── PdfWriter.php      Pembangkit PDF siap cetak (A4 landscape)
│   └── Views/
│       ├── layout.php         Kerangka <html> bersama (head, tema, fon)
│       ├── partials/topbar.php Header + navigasi bersama semua halaman
│       ├── dashboard.php      Halaman dasbor
│       ├── riwayat.php        Halaman Riwayat & Laporan
│       └── errors/404.php     Halaman tidak ditemukan
│
├── config/
│   ├── app.php               Konfigurasi: nama, api_key, timezone, db path
│   └── routes.php            PETA RUTE: URL -> Controller@method
│
├── data/                     Database SQLite (dibuat otomatis, harus bisa ditulis)
├── esp32/esp32_ebike/        Sketch firmware ESP32 (INA219 + DS18B20)
├── simulasi.php              Simulator laporan ESP32 dari terminal
├── composer.json             Penanda proyek PHP untuk Railway (tanpa dependensi)
├── railway.json              Start command untuk deploy ke Railway
└── README.md                 Berkas ini
```

### Komponen inti framework

| Kelas | Tugas |
|---|---|
| `Core\App` | Boot: memuat `config/*.php`, mendaftarkan autoloader kelas (`App\Controllers\X` → `app/Controllers/X.php`, `Core\Y` → `core/Y.php`), lalu menjalankan Router. Juga menyediakan `App::config('db.path')` dan `App::basePath()`. |
| `Core\Router` | Mendaftarkan rute (`$router->get/post`) dan mencocokkan URL. Segmen `{id}` menjadi `$request->param('id')`. Tidak cocok → 404 (JSON untuk `/api/...`, HTML untuk halaman). |
| `Core\Request` | Pembacaan input yang rapi: `path()`, `method()`, `param()`, `query()`, `input()`, `body()` (JSON/form otomatis), `header('X-API-Key')`. |
| `Core\Response` | Membuat jawaban: `Response::json($data)`, `Response::html($html)`; dikirim framework setelah handler selesai. |
| `Core\View` | Merender `app/Views/<template>.php` menjadi string; template dapat memilih layout dengan `$layout = 'layout';`. |
| `Core\Database` | Satu objek PDO SQLite untuk seluruh request (singleton), folder `data/` dibuat otomatis. |
| `Core\Controller` / `Core\Model` | Induk wajib controller/model; menyediakan `$this->view()` dan `self::db()`. |

---

## 2. Daftar Rute

Didefinisikan di `config/routes.php`.

| Metode | Rute | Handler | Keterangan |
|---|---|---|---|
| GET | `/` | `DashboardController@index` | Halaman dasbor |
| GET | `/riwayat` | `RiwayatController@index` | Halaman Riwayat & Laporan |
| GET | `/riwayat/export` | `RiwayatController@export` | Unduh laporan `?format=xlsx\|csv\|pdf` (mengikuti filter `?unit=&from=&to=`) |
| GET | `/api/list` | `ApiController@list` | Seluruh unit + evaluasi telemetri + indeks kesehatan |
| GET | `/api/live?since=TOKEN` | `ApiController@live` | **LIVE.** `{"changed":false}` bila belum ada data baru; bila ada, armada + titik riwayat terbaru |
| GET | `/api/history/{id}` | `ApiController@history` | Riwayat telemetri unit (200 titik terakhir) |
| GET | `/api/riwayat` | `RiwayatController@data` | Tabel riwayat + ringkasan (dipakai halaman /riwayat) |
| POST | `/api/calc` | `ApiController@calc` | Hitung indeks kesehatan dari isian form |
| POST | `/api/save` | `ApiController@save` | Tambah (`id` kosong/0) atau ubah unit |
| POST | `/api/unlink` | `ApiController@unlink` | Lepas tautan ESP32 dari unit |
| POST | `/api/delete` | `ApiController@delete` | Hapus unit + riwayatnya |
| POST | `/api/telemetry` | `ApiController@telemetry` | **Untuk ESP32.** Wajib header `X-API-Key` |

Contoh laporan telemetri (dari sketch ESP32):

```json
{
  "id": 4,
  "voltage": 12.42,
  "current": 6.0,
  "temp": 68.5,
  "soc": 18.0,
  "discharged_ah": 0.74,
  "usage_add_minutes": 5
}
```

---

## 3. Cara Menjalankan

### a) Server bawaan PHP (cara tercepat)

```bash
cd ebike-monitor
php -S localhost:8000 -t public public/index.php
```

lalu buka <http://localhost:8000>. Syarat: PHP 8.0+ dengan ekstensi
`pdo_sqlite` (bawaan di hampir semua instalasi PHP).

### b) XAMPP / Laragon / Apache

1. Salin folder `ebike-monitor` ke folder web server
   (mis. `C:\xampp\htdocs\ebike-monitor`).
2. Buka <http://localhost/ebike-monitor/public/> — berkas `.htaccess`
   di dalam `public/` otomatis mengurus URL bersih.
3. Bila mengelola virtual host, arahkan *document root* langsung ke folder
   `public/` (cara paling aman: seluruh kode aplikasi berada di luar
   document root).

Database SQLite, seluruh tabel, dan **4 unit contoh** dibuat otomatis saat
halaman pertama kali dibuka — tidak perlu impor SQL apa pun.

---

## 4. Fitur Utama

| Fitur | Keterangan |
|---|---|
| **6 kartu metrik** | Tegangan, arus, temperatur, daya, kapasitas terpakai, siklus — masing-masing dengan pil status, bar proporsi, catatan ambang, dan catatan tebal bila tidak normal. |
| **Banner peringatan** | Banner merah (BAHAYA) / kuning (WASPADA) berisi ringkasan masalah + saran tindakan. |
| **Daftar unit berwarna** | Strip warna + pil status per unit; unit terpilih ditonjolkan dengan latar senada statusnya. |
| **Grafik temperatur** | Kurva halus + garis ambang putus-putus (40 °C / 55 °C), tooltip saat disentuh, tajam di layar retina, digambar tanpa library. |
| **Panel peringatan** | Rincian tiap masalah + stempel waktu, plus baris hijau untuk metrik yang masih aman. |
| **Riwayat & Laporan** | Halaman `/riwayat`: filter unit + rentang tanggal (pintasan Hari ini / 7 hari / 30 hari / Semua), 6 kartu statistik ringkasan, tabel berpaginasi dengan nilai berwarna sesuai ambang. |
| **Export laporan** | Tombol unduh **Excel (XLSX)**, **CSV**, dan **PDF** yang mengikuti filter aktif — dibuat oleh pustaka PHP murni di `app/Lib/` (lihat rincian di bawah). |
| **Mode terang & gelap** | Tombol di header; pilihan tersimpan di `localStorage`, mengikuti preferensi sistem saat pertama kali dibuka. |
| **Tersambung ESP32** | Data sensor unit yang online dikunci di form (hanya perangkat yang boleh mengubahnya); tombol "Lepas ESP32" tersedia. |
| **Data LIVE dari ESP32** | ESP32 mengirim tiap 1 detik; dasbor menanyakan `/api/live` tiap 1 detik (`live_ms` di `config/app.php`) dan hanya merender ulang bila ada data baru. Lencana **LIVE / TERPUTUS / JEDA** di header menunjukkan status. Grafik cukup menambah satu titik di kanan. Pembaruan dijeda saat tab tersembunyi dan pulih otomatis bila koneksi putus. |
| **URL bersih** | `/api/list`, `/api/history/4`, `/riwayat` — bukan lagi `api.php?action=...`. |
| **Tahan sub-folder** | Aset & rute tetap benar walau dipasang di `http://localhost/ebike-monitor/public/`. |
| **Tanpa dependensi** | Cukup PHP + SQLite; frontend memakai JS murni, hanya fon Nunito yang dimuat dari Google Fonts (ada fon cadangan bila luring). |

### Halaman Riwayat & Laporan (`/riwayat`)

Halaman ini sekaligus CONTOH NYATA menambah halaman baru pada framework
(langkah demi langkah di bagian 7). Alurnya:

1. PHP merender kerangka: dropdown unit, input tanggal (bawaan 7 hari
   terakhir), dan tabel kosong (`RiwayatController@index`).
2. `assets/js/riwayat.js` memanggil `GET /api/riwayat?unit=&from=&to=&page=&per=`
   lalu mengisi 6 kartu statistik, baris tabel (nilai berwarna sesuai ambang
   `TelemetryService::TH`), dan navigasi halaman.
3. Tombol unduh membuka `GET /riwayat/export?format=...&unit=&from=&to=`
   dengan filter yang sama — berkas dibangun sepenuhnya di server.

**Format export** (semua mengikuti filter aktif, maks. 10.000 baris terbaru
— batas ini konstanta `Telemetry::MAX_EXPORT`):

| Format | Isi | Catatan |
|---|---|---|
| **XLSX** | Lembar *Riwayat* (judul + subjudul + tabel berformat) dan lembar *Ringkasan* (blok statistik + agregat per unit) | Angka & tanggal disimpan sebagai **angka asli Excel** (bisa dihitung/difilter; tampil mengikuti locale). Panel beku, saringan otomatis, zebra, lebar kolom otomatis, siap cetak A4 landscape. Dibangun `XlsxWriter` di atas `ZipWriter` — tanpa ekstensi `php_zip`. |
| **CSV** | Satu tabel rata (header + seluruh baris) | Ramah Excel Indonesia: **BOM UTF-8**, pemisah `;`, desimal koma (`12,4`), CRLF. Untuk pertukaran data antar-mesin, ubah `delimiter` di `CsvWriter::build()`. |
| **PDF** | Pita judul, 6 kotak statistik, tabel riwayat dengan nilai berwarna, ringkasan per unit, nomor halaman | A4 landscape, siap cetak, dibangun `PdfWriter` tanpa pustaka luar. Maks. 1.000 baris terbaru (catatan otomatis bila terpotong — gunakan XLSX/CSV untuk data lengkap). |

Zona waktu format tanggal diatur `timezone` di `config/app.php`
(bawaan `Asia/Jakarta`).

---

## 5. Menghubungkan Perangkat ESP32

1. Rakit rangkaian: **INA219** (SDA=21, SCL=22) seri dengan beban baterai,
   **DS18B20** (pin data GPIO 4 + resistor 4,7 kΩ ke 3,3 V).
2. Buka `esp32/esp32_ebike/esp32_ebike.ino` di Arduino IDE, lalu pasang
   library lewat Library Manager: *Adafruit INA219*, *OneWire*,
   *DallasTemperature*.
3. Ubah konfigurasi di bagian atas sketch: nama WiFi, password,
   `SERVER_URL`, dan `API_KEY`.
   - Server lokal (XAMPP): `http://192.168.1.10/ebike-monitor/public/api/telemetry`
   - Server lokal (server bawaan): `http://192.168.1.10:8000/api/telemetry`
   - Railway: `https://nama-acak.up.railway.app/api/telemetry`
4. Samakan `API_KEY` dengan `config/app.php`, pilih `UNIT_ID` sesuai id unit
   di dasbor, lalu unggah.

ESP32 mengirim laporan setiap 5 detik; dasbor menandainya **online** bila
laporan terakhir diterima dalam 30 detik.

### Menguji tanpa perangkat (simulator)

```bash
# server harus berjalan dulu di terminal lain:
php -S localhost:8000 -t public public/index.php

# lalu jalankan simulator dari terminal kedua:
php simulasi.php              # kirim 10 laporan ke localhost:8000
php simulasi.php 60           # kirim 60 laporan (± 5 menit)
```

Unit demo EB-04 akan kembali **online**, nilai metriknya bergerak pelan,
dan grafik riwayat temperatur bertambah titiknya.

---

## 6. Menyesuaikan Ambang Batas

Semua ambang dikumpulkan pada konstanta `TelemetryService::TH` di
`app/Services/TelemetryService.php`: batas tegangan rendah/tinggi, batas
arus & daya (proporsional arus maks), batas temperatur, kapasitas terpakai,
siklus, dan jumlah sel seri. Ubah nilainya — teks pada kartu, banner, dan
daftar peringatan menyesuaikan otomatis.

---

## 7. Menambah Halaman / Fitur Baru (panduan framework)

Framework ini sengaja dibuat kecil agar mudah dipelajari. Panduan berikut
adalah langkah yang SAMA dengan yang dipakai membangun halaman
**Riwayat & Laporan** — nama berkasnya disebut sebagai contoh nyata yang
bisa langsung dibaca utuh.

1. **Rute** — daftarkan di `config/routes.php`:
   ```php
   $router->get('/riwayat',        'RiwayatController@index');
   $router->get('/api/riwayat',    'RiwayatController@data');   // data JSON
   $router->get('/riwayat/export', 'RiwayatController@export'); // unduhan
   ```
2. **Controller** — buat `app/Controllers/RiwayatController.php` (contoh
   nyata): turunkan `Core\Controller`, satu method publik per aksi, kembalikan
   `$this->view(...)` untuk halaman atau `Response::json(...)` untuk API.
   Untuk unduhan berkas: `Response::download($isi, 'nama.ext', 'tipe/mime')`.
3. **Model baru?** Satu tabel = satu model: turunkan `Core\Model`, panggil
   `self::db()` untuk PDO (lihat `app/Models/Telemetry.php`). Bila tabelnya
   dibuat model lain, pastikan skema lewat `Unit::ensureSchema()` lebih dulu.
   Logika/rumus rumit taruh di `app/Services`.
4. **View** — buat `app/Views/riwayat.php`; tulis `<?php $layout =
   'layout';` di baris atas agar dibungkus kerangka halaman, lalu pakai
   `<?= e($nilai) ?>` untuk setiap data yang di-echo. Potongan yang dipakai
   ulang beberapa halaman (mis. header + navigasi) cukup di-require dari
   `app/Views/partials/` (lihat `partials/topbar.php`).
5. **JavaScript & CSS** — tambahkan `public/assets/js/riwayat.js` (IIFE,
   `window.APP_BASE` sebagai awalan rute) dan kelas-kelas baru di
   `public/assets/css/style.css` memakai CSS variables agar otomatis mengikuti
   tema terang/gelap.
6. **Pustaka khusus?** Taruh di `app/Lib/` (lihat `ZipWriter`, `XlsxWriter`,
   `CsvWriter`, `PdfWriter`) — kelas termuat otomatis lewat autoloader.

Folder `core/` + `public/index.php` juga bisa disalin utuh sebagai kerangka
awal proyek PHP lain — cukup kosongkan `app/` dan `config/` lalu isi ulang.

---

## 8. Deploy ke Railway

Aplikasi sudah **siap deploy** ke [Railway](https://railway.app).
`railway.json` mengatur start command:

```
PHP_CLI_SERVER_WORKERS=4 php -S 0.0.0.0:$PORT -t public public/index.php
```

### Langkah deploy

1. **Upload kode ke GitHub** — buat repository baru, lalu push seluruh isi
   folder `ebike-monitor` (lewat `git`, atau upload manual di web GitHub).
2. **Buat proyek di Railway** — masuk ke <https://railway.app>, login dengan
   akun GitHub, klik **New Project → Deploy from GitHub repo**, lalu pilih
   repository tadi. Railway membangun aplikasi otomatis (terdeteksi sebagai
   PHP lewat `composer.json`).
3. **Buat domain publik** — klik service → tab **Settings → Networking →
   Generate Domain**. Alamat hasilnya berbentuk
   `https://nama-acak.up.railway.app`.
4. **Atur kunci API** — tab **Variables → New Variable**, tambahkan
   `API_KEY` = string acak panjang (buat dengan
   `php -r "echo bin2hex(random_bytes(24));"`). Nilai ini otomatis dipakai
   oleh `config/app.php` menggantikan nilai bawaan.
5. **Pasang Volume (penting!)** — sistem berkas Railway bersifat sementara;
   tanpa volume, database SQLite **ter-reset setiap re-deploy**. Klik
   service → tab **Settings → Volumes → New Volume**, isi *Mount path*
   dengan `/app/data`. Setelah itu data unit dan riwayat telemetri
   tersimpan permanen.

Alternatif tanpa Git: pasang [Railway CLI](https://railway.com/docs/cli)
(`npm i -g @railway/cli`), lalu dari folder proyek jalankan
`railway login` → `railway init` → `railway up`.

### Menghubungkan ESP32 ke server Railway

Ubah `SERVER_URL` di sketch menjadi alamat domain Railway (perhatikan
`https://`):

```cpp
const char* SERVER_URL = "https://nama-acak.up.railway.app/api/telemetry";
```

Jika HTTPS dari ESP32 gagal terhubung, ganti pemanggilan `http.begin()`
menjadi pola berikut agar koneksi TLS diterima tanpa verifikasi sertifikat:

```cpp
WiFiClientSecure secureClient;          // klien TLS khusus HTTPS
secureClient.setInsecure();             // lewati verifikasi sertifikat
HTTPClient http;
http.begin(secureClient, SERVER_URL);   // versi begin() dengan klien aman
```

> Catatan: Railway adalah layanan berbayar (bayar sesuai pemakaian) dengan
> kredit percobaan untuk akun baru. Jika hanya butuh hosting murah untuk
> PHP + SQLite, hosting bersama (cPanel) biasa pun cukup: upload isi folder
> via File Manager, lalu arahkan domain ke folder `public/`.

---

## 9. Catatan Keamanan

- Ganti `api_key` di `config/app.php` (atau variable lingkungan `API_KEY`)
  dengan string acak yang panjang sebelum dipakai di jaringan bersama.
- Hanya folder `public/` yang perlu (dan seharusnya) dapat diakses browser;
  seluruh kode, konfigurasi, dan database berada di luar document root.
- Dasbor dan halaman Riwayat & Laporan (termasuk endpoint export) tidak
  memiliki sistem login; gunakan di jaringan tepercaya atau tambahkan
  autentikasi di level web server bila diperlukan.
- Semua teks dari database ditanam ke halaman lewat `textContent`
  (bukan `innerHTML`) dan template memakai `e()` sehingga tidak rentan XSS
  melalui nama unit.


---

## Catatan: data LIVE

- **Alur:** ESP32 `POST /api/telemetry` tiap 1 detik -> server menyimpan -> browser
  menanyakan `GET /api/live?since=<token>` tiap 1 detik. Token adalah "sidik jari"
  kondisi armada; selama tidak berubah, jawaban server hanya ~44 byte.
- **Kenapa bukan SSE/WebSocket:** server bawaan PHP di Windows
  (`jalankan-lokal.bat`) hanya satu thread, sehingga koneksi yang ditahan akan
  memblokir POST dari ESP32. Permintaan singkat berulang aman di semua setup
  (server bawaan, XAMPP, Railway).
- **Riwayat tidak membengkak:** kartu & ringkasan unit diperbarui tiap laporan,
  tetapi titik riwayat (grafik/laporan/export) disimpan paling cepat tiap
  `history_seconds` (bawaan 5 detik).
- **Mengatur kecepatan:** `live_ms` (browser) di `config/app.php` dan `SEND_MS`
  (ESP32) di sketch. Jangan menurunkan `live_ms` di bawah 500.
