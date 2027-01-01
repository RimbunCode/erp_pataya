<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Menolak berkas unggahan kosong dan berkas yang bisa dieksekusi server, browser, atau komputer pengunduh.
 * Ekstensi nama asli DAN tipe isi diperiksa (keputusan pemilik produk 21 Desember 2026, temuan SEC5).
 */
class SafeUpload implements ValidationRule {
    private const BLOCKED_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'htaccess',
        'asp', 'aspx', 'jsp', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash',
        'html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'js', 'mjs',
        'xht', 'hta', 'wsf', 'vbe', 'jse', 'lnk', 'reg', 'cpl', 'psm1',
        'exe', 'dll', 'bat', 'cmd', 'com', 'msi', 'scr', 'ps1', 'vbs', 'jar', 'apk',
    ];
    private const BLOCKED_MIME_TYPES = [
        'text/x-php', 'application/x-httpd-php', 'text/html', 'application/xhtml+xml', 'image/svg+xml',
        'text/javascript', 'application/javascript', 'text/x-shellscript', 'text/x-python', 'text/x-perl',
        'application/x-dosexec', 'application/x-msdownload', 'application/x-executable', 'application/x-pie-executable',
        'application/x-sharedlib', 'application/vnd.microsoft.portable-executable', 'application/hta', 'text/x-msdos-batch',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void {
        if (! $value instanceof UploadedFile) {
            return;
        }

        // Bukan aturan `min`: untuk berkas satuannya kilobyte, sehingga berkas kecil yang sah ikut ditolak.
        if ($value->getSize() === 0) {
            $fail('validation.upload_empty')->translate();

            return;
        }

        // Titik dan spasi di ujung nama dibuang Windows saat diunduh, jadi "a.php." tetap dianggap php.
        $extension = strtolower(pathinfo(rtrim($value->getClientOriginalName(), '. '), PATHINFO_EXTENSION));

        // Kolom `files.extension` 255 karakter.
        if (mb_strlen($value->getClientOriginalExtension()) > 255) {
            $fail('validation.upload_dangerous')->translate();

            return;
        }

        if (\in_array($extension, self::BLOCKED_EXTENSIONS, true) || \in_array($value->getMimeType(), self::BLOCKED_MIME_TYPES, true)) {
            $fail('validation.upload_dangerous')->translate();
        }
    }
}
