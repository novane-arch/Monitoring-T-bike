Folder ini menampung database SQLite aplikasi (ebike.sqlite).

Database dan seluruh tabel dibuat OTOMATIS pada saat halaman pertama kali
dibuka. Bila file belum ada, 4 unit contoh + riwayat telemetri EB-04 juga
diisi otomatis agar dasbor langsung dapat dicoba.

Pastikan folder ini DAPAT DITULIS oleh PHP:
  - Linux/macOS : chmod 775 data/  (pemilik proses web server)
  - Windows/XAMPP: biasanya sudah bisa ditulis tanpa pengaturan tambahan

Menghapus ebike.sqlite akan mengembalikan seluruh data ke kondisi contoh.
