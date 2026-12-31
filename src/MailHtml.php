<?php
declare(strict_types=1);

namespace QslMail;

/** Allows only the HTML that is safe in outgoing QSL mail. */
final class MailHtml
{
    private const ALLOWED = [
        'p' => true, 'br' => true, 'div' => true, 'span' => true,
        'strong' => true, 'b' => true, 'em' => true, 'i' => true, 'u' => true,
        'ul' => true, 'ol' => true, 'li' => true,
        'h2' => true, 'h3' => true, 'blockquote' => true,
        'a' => true, 'img' => true,
    ];

    public static function looksLikeHtml(string $text): bool
    {
        return preg_match('/<(?:p|div|br|strong|b|em|i|u|ul|ol|li|h[1-3]|a|img|span|blockquote)\b/i', $text) === 1;
    }

    public static function sanitize(string $html): string
    {
        $html = MailTemplates::normalizeLineEndings($html);
        if (trim($html) === '') {
            return '';
        }
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="qsl-mail-root">'
            . $html
            . '</div></body></html>';
        $dom->loadHTML($wrapped, LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $dom->getElementById('qsl-mail-root');
        if ($root === null) {
            return '';
        }
        self::cleanChildren($root);
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        // DOMDocument percent-encodes braces in attribute values such as img src.
        return MailTemplates::canonicalizePlaceholders(trim($out));
    }

    public static function toEditorHtml(string $body): string
    {
        $body = MailTemplates::canonicalizePlaceholders(MailTemplates::normalizeLineEndings($body));
        if (self::looksLikeHtml($body)) {
            return self::sanitize($body);
        }
        $escaped = htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $blocks = preg_split("/\n{2,}/", $escaped) ?: [$escaped];
        $html = '';
        foreach ($blocks as $block) {
            $html .= '<p>' . nl2br($block, false) . '</p>';
        }
        return $html;
    }

    public static function plainText(string $html): string
    {
        $text = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $html) ?? $html;
        $text = preg_replace('/<\/(?:p|div|h[1-3]|li|blockquote|tr)>/i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }

    public static function isEmpty(string $body): bool
    {
        $plain = self::looksLikeHtml($body) ? self::plainText($body) : trim($body);
        return $plain === '';
    }

    private static function cleanChildren(\DOMNode $node): void
    {
        $remove = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $tag = strtolower($child->tagName);
                if (!isset(self::ALLOWED[$tag])) {
                    if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'link', 'meta', 'svg', 'math'], true)) {
                        $remove[] = $child;
                        continue;
                    }
                    self::cleanChildren($child);
                    while ($child->firstChild !== null) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $remove[] = $child;
                    continue;
                }
                self::cleanAttributes($child, $tag);
                self::cleanChildren($child);
                if ($tag === 'img' && !$child->hasAttribute('src')) {
                    $remove[] = $child;
                }
                if ($tag === 'a' && !$child->hasAttribute('href')) {
                    self::cleanChildren($child);
                    while ($child->firstChild !== null) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $remove[] = $child;
                }
            } elseif ($child instanceof \DOMComment) {
                $remove[] = $child;
            }
        }
        foreach ($remove as $child) {
            if ($child->parentNode === $node) {
                $node->removeChild($child);
            }
        }
    }

    private static function cleanAttributes(\DOMElement $element, string $tag): void
    {
        $keep = [];
        if ($tag === 'a') {
            $href = self::safeHref($element->getAttribute('href'));
            if ($href !== null) {
                $keep['href'] = $href;
            }
        }
        if ($tag === 'img') {
            $src = self::safeImgSrc($element->getAttribute('src'));
            if ($src !== null) {
                $keep['src'] = $src;
                $alt = trim($element->getAttribute('alt'));
                $keep['alt'] = $alt !== '' ? $alt : 'QSL-Mail';
            }
        }
        while ($element->attributes !== null && $element->attributes->length > 0) {
            $element->removeAttribute($element->attributes->item(0)?->name ?? '');
        }
        foreach ($keep as $name => $value) {
            $element->setAttribute($name, $value);
        }
    }

    private static function safeHref(string $href): ?string
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($href === '') {
            return null;
        }
        if (preg_match('/^\{\{(?:confirm_link|bestaetigungslink)\}\}$/', $href) === 1) {
            return $href;
        }
        if (preg_match('#^(https?:|mailto:)#i', $href) === 1 && !preg_match('/[\r\n]/', $href)) {
            return $href;
        }
        return null;
    }

    private static function safeImgSrc(string $src): ?string
    {
        $src = trim(html_entity_decode(rawurldecode($src), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $allowed = [
            '{{logo}}',
            '{{qsl_card}}',
            '{{qsl_karte}}',
            'cid:' . MailTemplates::INLINE_LOGO_CID,
            'cid:' . MailTemplates::INLINE_CARD_CID,
        ];
        if ($src === '{{qsl_karte}}') {
            $src = '{{qsl_card}}';
        }
        if ($src === 'cid:' . MailTemplates::INLINE_LOGO_CID) {
            $src = '{{logo}}';
        }
        if ($src === 'cid:' . MailTemplates::INLINE_CARD_CID) {
            $src = '{{qsl_card}}';
        }
        return in_array($src, ['{{logo}}', '{{qsl_card}}'], true) ? $src : null;
    }
}
