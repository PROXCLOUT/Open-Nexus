<?php

declare(strict_types=1);

namespace App\Hosting\DefaultPages;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The built default pages (`components/default-pages/dist`) and their rendering. The rules are the same as in
 * `components/default-pages/render.mjs` and nexusd (`internal/defaultpages`): only passed values are replaced,
 * everything is HTML-escaped, a `null` panel URL drops the "to the panel" block.
 */
final class DefaultPagesCatalog
{
    public const LANGS = ['de', 'en', 'fr', 'es'];

    /** @var array<string, mixed>|null */
    private ?array $manifest = null;

    public function __construct(#[Autowire('%kernel.project_dir%/../default-pages/dist')] private readonly string $dir)
    {
    }

    /** @return list<array{name: string, status: int, retryAfter: int|null}> */
    public function pages(): array
    {
        $this->manifest ??= json_decode((string) file_get_contents($this->dir.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_map(static fn (array $p) => ['name' => $p['name'], 'status' => $p['status'], 'retryAfter' => $p['retryAfter']], $this->manifest['pages']);
    }

    public function has(string $name): bool
    {
        return in_array($name, array_column($this->pages(), 'name'), true);
    }

    public function template(string $name, string $lang): string
    {
        $this->has($name) || throw new \InvalidArgumentException('unknown page');
        in_array($lang, self::LANGS, true) || $lang = self::LANGS[0];

        return (string) file_get_contents($this->dir.'/'.$name.'.'.$lang.'.html');
    }

    /** @return array{productName: string, logoSvg: string} */
    public function brand(): array
    {
        return json_decode((string) file_get_contents($this->dir.'/brand.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{hostname?: string|null, panelUrl?: string|null, productName?: string|null, accent?: string|null, logoSvg?: string|null, customText?: string|null, theme?: string|null} $v
     */
    public function render(string $html, array $v): string
    {
        $brand = $this->brand();
        if (array_key_exists('panelUrl', $v)) {
            $html = ($v['panelUrl'] ?? '') === ''
                ? (string) preg_replace('/<!--panel-->.*?<!--\/panel-->/s', '', $html, 1)
                : str_replace('{{panelUrl}}', self::esc($v['panelUrl']), $html);
        }
        if (isset($v['hostname'])) {
            $html = str_replace('{{hostname}}', self::esc($v['hostname']), $html);
        }
        $html = str_replace('{{brandCss}}', self::brandCss($v['accent'] ?? null), $html);
        $html = str_replace('{{logo}}', ($v['logoSvg'] ?? '') !== '' ? $v['logoSvg'] : $brand['logoSvg'], $html);
        $html = str_replace('{{customText}}', self::customHtml($v['customText'] ?? null), $html);
        $html = str_replace('{{productName}}', self::esc(($v['productName'] ?? '') !== '' ? $v['productName'] : $brand['productName']), $html);
        if (in_array($v['theme'] ?? null, ['light', 'dark'], true)) {
            $html = preg_replace('/<html /', '<html data-theme="'.$v['theme'].'" ', $html, 1);
        }

        return $html;
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function customHtml(?string $text): string
    {
        $t = trim($text ?? '');

        return $t === '' ? '' : '<p class="custom">'.str_replace(["\r\n", "\n"], '<br>', self::esc($t)).'</p>';
    }

    public static function brandCss(?string $accent): string
    {
        if ($accent === null || !preg_match('/^#[0-9a-fA-F]{6}$/', $accent)) {
            return '';
        }
        [$r, $g, $b] = [hexdec(substr($accent, 1, 2)), hexdec(substr($accent, 3, 2)), hexdec(substr($accent, 5, 2))];
        $l = self::luminance($r, $g, $b);
        $on = self::ratio($l, 1.0) >= self::ratio($l, 0.0) ? '#ffffff' : '#000000';

        return sprintf(':root:root{--accent:%s;--on-accent:%s;--ring:rgba(%d,%d,%d,.16)}', strtolower($accent), $on, $r, $g, $b);
    }

    private static function luminance(int $r, int $g, int $b): float
    {
        $f = static fn (int $v): float => ($v / 255) <= 0.03928 ? ($v / 255) / 12.92 : ((($v / 255) + 0.055) / 1.055) ** 2.4;

        return 0.2126 * $f($r) + 0.7152 * $f($g) + 0.0722 * $f($b);
    }

    private static function ratio(float $a, float $b): float
    {
        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }
}
