<?php

namespace App\Notifications\Concerns;

use App\Models\Core\Todo;
use Illuminate\Support\Str;

trait FormatsNotificationText {
    /** Kode/nama dokumen rujukan; tanpa rujukan, isi ToDo sebagai teks polos. */
    private function todoLabel(Todo $todo): string {
        $reference = $todo->reference;

        return (string) ($reference?->code ?? $reference?->name
            ?? Str::limit(Str::squish(html_entity_decode(strip_tags(str_replace('<', ' <', (string) $todo->description)), ENT_QUOTES | ENT_HTML5)), 120));
    }

    /**
     * Nilai dari pengguna (nama, kode dokumen) disisipkan ke teks email Markdown.
     * Tanpa escape, `[teks](url)` atau HTML di sana menjadi tautan atau markup di email.
     */
    private function escapeMarkdown(string $value): string {
        return strtr(e($value), [
            '\\' => '\\\\',
            '*'  => '\\*',
            '_'  => '\\_',
            '`'  => '\\`',
            '['  => '\\[',
            ']'  => '\\]',
            '#'  => '\\#',
            '|'  => '\\|',
            '~'  => '\\~',
        ]);
    }
}
