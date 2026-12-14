<?php

namespace App\Services\Contracts;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Sözleşme/şablon metnindeki HTML'i izinli etiket ve niteliklere indirger.
 * Script, olay nitelikleri, javascript: bağlantıları ve dış kaynaklar silinir.
 */
class HtmlSanitizer
{
    private const TAGS = ['p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'h1', 'h2', 'h3', 'h4', 'ul', 'ol', 'li',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'colgroup', 'col', 'span', 'div', 'blockquote', 'hr', 'sup', 'sub', 'small', 'font'];
    private const ATTRS = ['style', 'colspan', 'rowspan', 'class', 'width', 'align', 'data-var'];
    private const STYLE_PROPS = ['text-align', 'font-weight', 'font-style', 'text-decoration', 'width', 'border', 'border-top', 'border-bottom',
        'border-left', 'border-right', 'border-collapse', 'padding', 'margin', 'margin-top', 'margin-bottom', 'vertical-align', 'background',
        'background-color', 'color', 'font-size', 'height', 'page-break-before', 'page-break-after', 'page-break-inside', 'text-indent', 'line-height'];

    public static function clean(?string $html): string
    {
        $html = (string) $html;
        if (trim($html) === '') return '';
        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="__root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('__root') ?? $doc->documentElement;
        self::walk($root);
        $out = '';
        foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
        return $out;
    }

    private static function walk(DOMNode $node): void
    {
        for ($i = $node->childNodes->length - 1; $i >= 0; $i--) {
            $child = $node->childNodes->item($i);
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) { $node->removeChild($child); continue; }
            if (!$child instanceof DOMElement) continue;
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'link', 'meta', 'form', 'input', 'button', 'textarea', 'select', 'svg', 'math', 'img', 'video', 'audio', 'base'])) {
                $node->removeChild($child);
                continue;
            }
            self::walk($child);
            if (!in_array($tag, self::TAGS)) {
                // İzinsiz etiketi aç: içeriğini koru
                while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                $node->removeChild($child);
                continue;
            }
            for ($a = $child->attributes->length - 1; $a >= 0; $a--) {
                $attr = $child->attributes->item($a);
                $name = strtolower($attr->nodeName);
                if (!in_array($name, self::ATTRS)) { $child->removeAttribute($attr->nodeName); continue; }
                if ($name === 'style') {
                    $clean = self::style($attr->nodeValue);
                    $clean === '' ? $child->removeAttribute('style') : $child->setAttribute('style', $clean);
                }
            }
        }
    }

    private static function style(string $css): string
    {
        $out = [];
        foreach (explode(';', $css) as $decl) {
            [$prop, $val] = array_pad(explode(':', $decl, 2), 2, '');
            $prop = strtolower(trim($prop));
            $val = trim($val);
            if ($prop === '' || $val === '' || !in_array($prop, self::STYLE_PROPS)) continue;
            if (preg_match('/url\s*\(|expression|javascript:|@import|behavior/i', $val)) continue;
            $out[] = "$prop: $val";
        }
        return implode('; ', $out);
    }
}
