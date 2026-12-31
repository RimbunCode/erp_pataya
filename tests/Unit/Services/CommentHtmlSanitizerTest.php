<?php

namespace Tests\Unit\Services;

use App\Services\Core\PrintTemplate\CommentHtmlSanitizer;
use PHPUnit\Framework\TestCase;

class CommentHtmlSanitizerTest extends TestCase {
    private function clean(string $html): string {
        return (new CommentHtmlSanitizer)->sanitize($html)->sanitizedHTML;
    }

    public function test_keeps_only_attributes_of_the_comment_editor(): void {
        $clean = $this->clean('<p id="a" style="position:fixed">x</p><a href="/y" class="tiptap-link fixed" style="width:100vw">z</a>');

        $this->assertSame('<p>x</p><a href="/y" class="tiptap-link">z</a>', $clean);
    }

    public function test_keeps_mention_and_text_alignment(): void {
        $html = '<p style="text-align: center"><span class="mention">@a</span></p>';

        $this->assertSame($html, $this->clean($html));
    }
}
