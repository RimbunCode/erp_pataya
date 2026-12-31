<?php

namespace App\Services\Core\PrintTemplate;

/**
 * HTML komentar: hanya atribut yang ditulis editor komentar. `class` dibatasi pada kelas mention dan tautan, `style`
 * pada perataan teks, tanpa `id`. Aturan yang sama ada di `sanitizeCommentHTML` (`resources/js/lib/htmlSanitizer.js`).
 */
class CommentHtmlSanitizer extends HTMLSanitizerService {
    private const array CLASSES = ['mention', 'tiptap-link'];

    public function __construct() {
        parent::__construct(allowedAttributesOverride: ['class', 'style', 'href', 'src', 'alt', 'title']);
    }

    protected function processNode(?\DOMNode $node, array &$removedTags, array &$removedAttributes): void {
        if ($node instanceof \DOMElement) {
            $this->restrict($node, 'class', implode(' ', array_intersect(preg_split('/\s+/', $node->getAttribute('class')) ?: [], self::CLASSES)), $removedAttributes);
            $align = preg_match('/^\s*text-align:\s*(left|center|right|justify)\s*;?\s*$/i', $node->getAttribute('style'), $match) === 1
                ? 'text-align: ' . strtolower($match[1])
                : '';
            $this->restrict($node, 'style', $align, $removedAttributes);
        }

        parent::processNode($node, $removedTags, $removedAttributes);
    }

    /** @param  array<string>  $removedAttributes */
    private function restrict(\DOMElement $node, string $attribute, string $value, array &$removedAttributes): void {
        if (! $node->hasAttribute($attribute)) {
            return;
        }
        if ($value === '') {
            $node->removeAttribute($attribute);
            $removedAttributes[] = $attribute;

            return;
        }
        $node->setAttribute($attribute, $value);
    }
}
