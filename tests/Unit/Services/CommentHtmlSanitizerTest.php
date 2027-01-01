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

    public function test_keeps_the_formats_of_the_editor(): void {
        $html = '<blockquote><p><u>a</u><s>b</s></p></blockquote><pre><code>c</code></pre><hr><ol start="3"><li><p>d</p></li></ol>';

        $this->assertSame($html, $this->clean($html));
    }

    public function test_editor_json_follows_the_same_rules(): void {
        $clean = (new CommentHtmlSanitizer)->sanitizeEditorJson(['content' => [['attrs' => [
            'class' => 'tiptap-link fixed', 'style' => 'position:fixed', 'textAlign' => 'x', 'language' => 'a b',
        ]]]]);

        $this->assertSame(
            ['class' => 'tiptap-link', 'style' => null, 'textAlign' => null, 'language' => null],
            $clean['content'][0]['attrs'],
        );
    }

    public function test_keeps_new_tab_links_without_opener(): void {
        $clean = $this->clean('<a href="/a" target="_blank" rel="opener">a</a><a href="/b" target="top">b</a>');

        $this->assertSame('<a href="/a" target="_blank" rel="noopener noreferrer">a</a><a href="/b">b</a>', $clean);
    }
}
