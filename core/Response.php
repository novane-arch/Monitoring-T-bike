<?php
/**
 * ============================================================================
 *  OBJEK JAWABAN — core/Response.php
 * ============================================================================
 *  Mewakili jawaban HTTP yang akan dikirim ke browser/perangkat.
 *  Controller membuat objek ini lewat pabrik statis, lalu framework yang
 *  mengirimkannya setelah seluruh logika selesai:
 *
 *      return Response::json($data);            // 200 + JSON
 *      return Response::json(['error' => ...], 404);
 *      return Response::html($stringHtml);
 *
 *  Pola "buat dulu, kirim belakangan" membuat handler bebas dari echo/header
 *  sehingga urutan header selalu benar dan mudah diuji.
 * ============================================================================
 */

namespace Core;

final class Response
{
    /** Konstruktor privat — gunakan pabrik json()/html()/text(). */
    private function __construct(
        private string $body,           // isi jawaban
        private int $status = 200,      // kode status HTTP
        private array $headers = [],    // header tambahan
    ) {
    }

    /* ---- Pabrik jawaban --------------------------------------------------- */

    /** Jawaban JSON (dipakai seluruh endpoint /api/...). */
    public static function json(mixed $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE) ?: 'null';
        return new self($body, $status, ['Content-Type: application/json; charset=utf-8']);
    }

    /** Jawaban HTML (dipakai halaman web). */
    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type: text/html; charset=utf-8']);
    }

    /** Jawaban teks polos. */
    public static function text(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type: text/plain; charset=utf-8']);
    }

    /**
     * Jawaban BERKAS UNDUHAN — dipakai fitur export laporan (XLSX/CSV/PDF).
     *
     * Seluruh isi berkas sudah lengkap di memori (string, bisa biner) sehingga
     * panjangnya diketahui pasti dan dikirim lewat Content-Length — browser
     * pun bisa menampilkan progres unduhan dengan benar.
     *
     * @param string $body        isi berkas (biner) hasil pembangkit pustaka export
     * @param string $filename    nama berkas yang diterima browser (gunakan ASCII)
     * @param string $contentType tipe MIME, mis. 'application/pdf'
     */
    public static function download(string $body, string $filename, string $contentType, int $status = 200): self
    {
        return new self($body, $status, [
            'Content-Type: ' . $contentType,
            // attachment = wajib disimpan sebagai berkas, bukan dirender browser.
            // Karakter kutip dibuang agar header tidak bisa disuntik (header injection).
            'Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"',
            'Content-Length: ' . strlen($body),
            'Cache-Control: no-cache',
            'X-Content-Type-Options: nosniff',
        ]);
    }

    /* ---- Pengiriman -------------------------------------------------------- */

    /** Kirim jawaban ke browser: kode status, header, lalu isi. */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $header) {
            header($header);
        }
        echo $this->body;
    }
}
