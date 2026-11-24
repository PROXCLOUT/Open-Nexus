<?php

declare(strict_types=1);

namespace App\Hosting\DefaultPages;

/**
 * Reduces an uploaded SVG to a safe subset: allow-listed shapes and presentation attributes only. Scripts, `foreignObject`,
 * images, links, `use`, styles, animation, gradients and every reference or URL are dropped (an allow list, not a block list).
 * The result is serialised by hand (no namespace declaration, no entities) and also satisfies nexusd's own check.
 */
final class LogoSanitizer
{
    public const MAX_BYTES = 16384;

    private const ELEMENTS = ['svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'title'];
    private const ATTRIBUTES = ['viewBox', 'width', 'height', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-opacity', 'fill-opacity', 'opacity', 'fill-rule', 'clip-rule',
        'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'points', 'transform'];

    /** @throws \InvalidArgumentException with a short reason: `empty`, `too_large`, `not_svg`, `unsafe` */
    public function sanitize(string $svg): string
    {
        $svg = trim($svg);
        if ($svg === '') {
            throw new \InvalidArgumentException('empty');
        }
        if (strlen($svg) > 32768) {
            throw new \InvalidArgumentException('too_large');
        }
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $svg)) {
            throw new \InvalidArgumentException('unsafe');
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($svg, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->documentElement;
        if (!$ok || $root === null || $root->localName !== 'svg') {
            throw new \InvalidArgumentException('not_svg');
        }
        $out = $this->element($root);
        if (strlen($out) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('too_large');
        }
        if (!preg_match('/<(path|circle|ellipse|rect|line|polyline|polygon)\b/', $out)) {
            throw new \InvalidArgumentException('empty');
        }

        return $out;
    }

    private function element(\DOMElement $e): string
    {
        $name = $e->localName;
        if (!in_array($name, self::ELEMENTS, true)) {
            return '';
        }
        $attrs = '';
        foreach ($e->attributes as $a) {
            if ($a->namespaceURI !== null || !in_array($a->name, self::ATTRIBUTES, true)) {
                continue;
            }
            $value = trim($a->value);
            if (preg_match('/url\s*\(|javascript|data:|&|[<>"\\\\]|\/\/|https?:/i', $value) || strlen($value) > 4000) {
                continue;
            }
            $attrs .= ' '.$a->name.'="'.$value.'"';
        }
        if ($name === 'svg') {
            $attrs .= ' focusable="false"';
        }
        $inner = '';
        foreach ($e->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $inner .= $this->element($child);
            } elseif ($child instanceof \DOMText && $name === 'title') {
                $inner .= htmlspecialchars($child->wholeText, ENT_COMPAT | ENT_XML1, 'UTF-8');
            }
        }

        return $inner === '' ? '<'.$name.$attrs.'/>' : '<'.$name.$attrs.'>'.$inner.'</'.$name.'>';
    }
}
