<?php

namespace App\Services\Core\PrintTemplate;

/**
 * HTML komentar dan isi tiket: hanya tag dan atribut yang ditulis editor teks. `class` dibatasi pada kelas mention dan
 * tautan, `style` pada perataan teks, tanpa `id`. Aturan yang sama ada di `sanitizeCommentHTML`
 * (`resources/js/lib/htmlSanitizer.js`).
 */
class CommentHtmlSanitizer extends HTMLSanitizerService {
    private const array CLASSES = ['mention', 'tiptap-link'];

    public function __construct() {
        parent::__construct(
            extraAllowedTags: ['blockquote', 'pre', 'code', 's', 'u', 'hr'],
            allowedAttributesOverride: ['class', 'style', 'href', 'src', 'alt', 'title', 'start'],
        );
    }

    /** Aturan yang sama untuk JSON editor; induk memanggil method ini lagi untuk tiap tingkat. */
    public function sanitizeEditorJson(array $document): array {
        $document = parent::sanitizeEditorJson($document);

        if (isset($document['class'])) {
            $document['class'] = \is_string($document['class']) ? ($this->allowedClasses($document['class']) ?: null) : null;
        }
        if (isset($document['style'])) {
            $document['style'] = null;
        }
        if (isset($document['textAlign']) && ! \in_array($document['textAlign'], ['left', 'center', 'right', 'justify'], true)) {
            $document['textAlign'] = null;
        }
        // Ditulis editor menjadi `class="language-…"` pada blok kode.
        if (isset($document['language']) && (! \is_string($document['language']) || preg_match('/^[\w+#-]+$/', $document['language']) !== 1)) {
            $document['language'] = null;
        }

        return $document;
    }

    protected function processNode(?\DOMNode $node, array &$removedTags, array &$removedAttributes): void {
        if ($node instanceof \DOMElement) {
            $this->restrict($node, 'class', $this->allowedClasses($node->getAttribute('class')), $removedAttributes);
            $align = preg_match('/^\s*text-align:\s*(left|center|right|justify)\s*;?\s*$/i', $node->getAttribute('style'), $match) === 1
                ? 'text-align: ' . strtolower($match[1])
                : '';
            $this->restrict($node, 'style', $align, $removedAttributes);
        }

        parent::processNode($node, $removedTags, $removedAttributes);
    }

    private function allowedClasses(string $classes): string {
        return implode(' ', array_intersect(preg_split('/\s+/', $classes) ?: [], self::CLASSES));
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
