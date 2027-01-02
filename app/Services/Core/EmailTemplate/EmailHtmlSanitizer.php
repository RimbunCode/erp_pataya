<?php

namespace App\Services\Core\EmailTemplate;

use App\Services\Core\PrintTemplate\HTMLSanitizerService;

/**
 * Badan surel yang sudah dirender, sebelum dikirim: tag dan atribut format surel (tabel, warna, gambar) dipertahankan;
 * skrip, form, handler event, dan URL berskema aktif dibuang. Dijalankan sebelum gambar diganti `cid:`.
 */
class EmailHtmlSanitizer extends HTMLSanitizerService {
    public function __construct() {
        parent::__construct(
            extraAllowedTags: [
                'thead', 'tbody', 'tfoot', 'colgroup', 'col', 'caption', 'blockquote', 'pre', 'code', 'hr', 'b', 'i', 'u', 's',
                'sub', 'sup', 'small', 'mark', 'font', 'center', 'figure', 'figcaption',
            ],
            allowedAttributesOverride: [
                'class', 'id', 'style', 'href', 'src', 'alt', 'title', 'start', 'target', 'rel', 'width', 'height', 'align',
                'valign', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'colspan', 'rowspan', 'color', 'face', 'size',
            ],
        );
    }

    public static function clean(string $html): string {
        return (new self)->sanitize($html)->sanitizedHTML;
    }
}
