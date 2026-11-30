<?php

declare(strict_types=1);

namespace App\Ai\Docs;

/**
 * The knowledge base of the assistant: the handbook (`docs/handbuch/**`) plus a few contract summaries, cut into chunks by heading
 * (about 400 to 800 tokens each). Every chunk carries its audience (`kunden` | `admin` | `betrieb` | `entwickler`), the page id (the path of
 * the docs route, `/docs/<id>`), the heading and the anchor (the same slug the docs build gives the heading, so the link lands on the section).
 *
 * The index is a JSON file in the cache directory (built by `nexus:ai:docs-index` and on cache warmup); if it is missing it is built in memory once.
 * Without a docs directory (a deployment without the repository) the index is empty and the assistant simply has no documentation.
 */
final class DocsIndex
{
    public const MAX_CHARS = 3200;
    public const MIN_CHARS = 700;
    /** Contract pages that are summaries worth citing (operators only) */
    private const CONTRACTS = ['error-states', 'security-rules', 'events', 'audit-events'];
    /** @var array<string, array{mtime: int, chunks: list<array<string, string>>}> */
    private static array $memory = [];

    private readonly string $docsDir;
    private readonly string $file;

    /** @param string $docsDir the repository's `docs` directory; empty: `<project>/../../docs` */
    public function __construct(string $docsDir, string $projectDir, string $cacheDir)
    {
        $this->docsDir = rtrim($docsDir !== '' ? $docsDir : $projectDir.'/../../docs', '/');
        $this->file = $cacheDir.'/nexus-docs-index.json';
    }

    /** @return list<array<string, string>> `id`, `page`, `audience`, `title`, `heading`, `anchor`, `text` */
    public function chunks(): array
    {
        $mtime = is_file($this->file) ? (int) filemtime($this->file) : 0;
        $cached = self::$memory[$this->file] ?? null;
        if ($cached !== null && $cached['mtime'] === $mtime) {
            return $cached['chunks'];
        }
        $chunks = null;
        if ($mtime > 0) {
            $data = json_decode((string) file_get_contents($this->file), true);
            is_array($data) && is_array($data['chunks'] ?? null) && $chunks = $data['chunks'];
        }
        if ($chunks === null) {
            $chunks = $this->build();
            try {
                $this->write($chunks);
                $mtime = (int) filemtime($this->file);
            } catch (\Throwable) {
                $mtime = 0;
            }
        }
        self::$memory[$this->file] = ['mtime' => $mtime, 'chunks' => $chunks];

        return $chunks;
    }

    /**
     * Rebuilds from the docs directory and writes the file
     *
     * @return list<array<string, string>>
     */
    public function rebuild(): array
    {
        $chunks = $this->build();
        $this->write($chunks);
        unset(self::$memory[$this->file]);

        return $chunks;
    }

    /** @param list<array<string, string>> $chunks */
    private function write(array $chunks): void
    {
        @mkdir(dirname($this->file), 0775, true);
        $tmp = $this->file.'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($tmp, json_encode(['version' => 1, 'chunks' => $chunks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        rename($tmp, $this->file);
    }

    /** @return list<array<string, string>> */
    public function build(): array
    {
        $out = [];
        foreach ($this->sources() as [$page, $audience, $path]) {
            foreach ($this->chunk($page, $audience, (string) file_get_contents($path)) as $chunk) {
                $out[] = $chunk;
            }
        }

        return $out;
    }

    /** @return list<array{string, string, string}> page id, audience, file */
    private function sources(): array
    {
        $out = [];
        $handbook = $this->docsDir.'/handbuch';
        if (is_dir($handbook)) {
            $paths = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($handbook, \FilesystemIterator::SKIP_DOTS)) as $f) {
                $f->isFile() && str_ends_with($f->getFilename(), '.md') && $paths[] = $f->getPathname();
            }
            sort($paths);
            foreach ($paths as $path) {
                $rel = substr(substr($path, strlen($handbook) + 1), 0, -3);
                [$dir] = explode('/', $rel);
                if (str_contains($rel, '/') && in_array($dir, ['kunden', 'admin', 'betrieb', 'entwickler'], true)) {
                    $out[] = [$rel, $dir, $path];
                } elseif ($rel === 'README') {
                    $out[] = ['start', 'kunden', $path];
                } elseif (in_array($rel, ['glossar', 'faq'], true)) {
                    $out[] = [$rel, 'kunden', $path];
                } // `index` is the generated overview: no knowledge of its own
            }
        }
        $contracts = dirname($this->docsDir).'/contracts';
        foreach (self::CONTRACTS as $name) {
            is_file($file = $contracts.'/'.$name.'.md') && $out[] = ['contracts/'.$name, 'admin', $file];
        }

        return $out;
    }

    /** @return list<array<string, string>> */
    public function chunk(string $page, string $audience, string $source): array
    {
        $source = preg_replace('/<!--.*?-->/s', '', $source) ?? $source;
        $title = $page;
        $titleSeen = false;
        /** @var list<array{heading: string, anchor: string, body: string}> $sections */
        $sections = [];
        $cur = ['heading' => '', 'anchor' => '', 'lines' => []];
        $used = [];
        $fence = false;
        foreach (preg_split('/\R/', $source) ?: [] as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                $fence = !$fence;
            }
            if (!$fence && preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
                $text = self::plain($m[2]);
                $slug = self::slug($text);
                $n = $used[$slug] ?? 0;
                $used[$slug] = $n + 1;
                $n > 0 && $slug .= '-'.$n;
                if (strlen($m[1]) === 1 && !$titleSeen) {
                    [$title, $titleSeen] = [$text, true];
                    continue;
                }
                if (strlen($m[1]) <= 3) {
                    $sections[] = ['heading' => $cur['heading'], 'anchor' => $cur['anchor'], 'body' => trim(implode("\n", $cur['lines']))];
                    $cur = ['heading' => $text, 'anchor' => $slug, 'lines' => []];
                    continue;
                } // h4 and deeper stay inside their section
            }
            $cur['lines'][] = $line;
        }
        $sections[] = ['heading' => $cur['heading'], 'anchor' => $cur['anchor'], 'body' => trim(implode("\n", $cur['lines']))];

        // tiny sections are merged into the following ones (the first heading and anchor stay: the link lands on the start of the text)
        $merged = [];
        $buffer = null;
        foreach ($sections as $s) {
            if ($s['body'] === '' && $buffer === null) {
                continue;
            }
            if ($buffer !== null && mb_strlen($buffer['body']) + mb_strlen($s['body']) > self::MAX_CHARS) {
                $merged[] = $buffer; // would grow too big: the tiny one stays alone
                $buffer = null;
            }
            if ($buffer === null) {
                $buffer = $s;
            } else {
                $buffer['body'] = trim($buffer['body']."\n\n".($s['heading'] !== '' ? '### '.$s['heading']."\n" : '').$s['body']);
            }
            if (mb_strlen($buffer['body']) >= self::MIN_CHARS) {
                $merged[] = $buffer;
                $buffer = null;
            }
        }
        $buffer !== null && $buffer['body'] !== '' && $merged[] = $buffer;

        $out = [];
        foreach ($merged as $s) {
            foreach (self::split($s['body']) as $i => $part) {
                $out[] = [
                    'id' => $page.'#'.$s['anchor'].($i > 0 ? '~'.$i : ''),
                    'page' => $page,
                    'audience' => $audience,
                    'title' => $title,
                    'heading' => $s['heading'],
                    'anchor' => $s['anchor'],
                    'text' => $part,
                ];
            }
        }

        return $out;
    }

    /** @return list<string> pieces of at most MAX_CHARS, cut at blank lines */
    private static function split(string $body): array
    {
        if (mb_strlen($body) <= self::MAX_CHARS) {
            return [$body];
        }
        $parts = [];
        $current = '';
        foreach (preg_split('/\n{2,}/', $body) ?: [] as $block) {
            while (mb_strlen($block) > self::MAX_CHARS) {
                if ($current !== '') {
                    $parts[] = $current;
                    $current = '';
                }
                $parts[] = mb_substr($block, 0, self::MAX_CHARS);
                $block = mb_substr($block, self::MAX_CHARS);
            }
            if ($current !== '' && mb_strlen($current) + mb_strlen($block) + 2 > self::MAX_CHARS) {
                $parts[] = $current;
                $current = '';
            }
            $current = $current === '' ? $block : $current."\n\n".$block;
        }
        $current !== '' && $parts[] = $current;

        return $parts;
    }

    private static function plain(string $heading): string
    {
        $heading = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $heading) ?? $heading;

        return trim(str_replace(['`', '*'], '', strip_tags($heading)));
    }

    /** The same slug as `slugify` in scripts/build-docs.mjs */
    public static function slug(string $text): string
    {
        $s = mb_strtolower(strip_tags($text));
        $s = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $s) ?? $s;
        $s = preg_replace('/\s+/u', '-', trim($s)) ?? $s;

        return $s === '' ? 'abschnitt' : $s;
    }
}
