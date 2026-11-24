<?php

declare(strict_types=1);

namespace App\Hosting\DefaultPages;

use App\Api\ProblemException;
use App\Entity\User;
use App\Job\JobQueue;
use App\System\Settings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Operator customisation of the default pages (`system_settings` key `default_pages`) and the push of the finished pages to all nodes. */
final class DefaultPagesService
{
    private const KEY = 'default_pages';
    public const MAX_TEXT = 500;

    public function __construct(
        private readonly Settings $settings,
        private readonly DefaultPagesCatalog $catalog,
        private readonly LogoSanitizer $logos,
        private readonly JobQueue $jobs,
        #[Autowire('%env(DEFAULT_URI)%')] private readonly string $panelUrl,
    ) {
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        return ($this->settings->getJson(self::KEY) ?? []) + [
            'version' => 1, 'mode' => 'opennexus', 'productName' => $this->catalog->brand()['productName'], 'accentColor' => null,
            'logoSvg' => null, 'texts' => [], 'appliedAt' => null, 'jobId' => null,
        ];
    }

    /** @return array<string, mixed> */
    public function get(): array
    {
        return $this->stored() + ['pages' => $this->catalog->pages()];
    }

    /**
     * @param array<string, mixed> $in the validated body
     *
     * @return array{settings: array<string, mixed>, changed: list<string>}
     */
    public function update(array $in, User $actor): array
    {
        $cur = $this->stored();
        if (($in['version'] ?? null) !== $cur['version']) {
            throw ProblemException::conflict('default_pages.version_conflict');
        }
        $next = $cur;
        if (($in['reset'] ?? false) === true) {
            $next = ['mode' => 'opennexus', 'productName' => $this->catalog->brand()['productName'], 'accentColor' => null, 'logoSvg' => null, 'texts' => []] + $cur;
        } else {
            foreach (['mode', 'productName', 'accentColor', 'texts'] as $k) {
                if (array_key_exists($k, $in)) {
                    $next[$k] = $in[$k];
                }
            }
            if (array_key_exists('logoSvg', $in)) {
                try {
                    $next['logoSvg'] = $in['logoSvg'] === null || trim((string) $in['logoSvg']) === '' ? null : $this->logos->sanitize((string) $in['logoSvg']);
                } catch (\InvalidArgumentException $e) {
                    throw new ProblemException(422, 'default_pages.invalid', ['field' => 'logoSvg', 'reason' => $e->getMessage()]);
                }
            }
        }
        $changed = array_keys(array_filter($next, static fn ($v, $k) => !in_array($k, ['version', 'appliedAt', 'jobId'], true) && $v !== $cur[$k], ARRAY_FILTER_USE_BOTH));
        $next['version'] = $cur['version'] + 1;
        $next['appliedAt'] = null;
        $this->settings->setJson(self::KEY, $next); // saved first: the job (maybe run at once) reads it
        $job = $this->jobs->enqueue('default_pages.apply', $actor, 'default-pages', ['version' => $next['version']]);
        $this->settings->setJson(self::KEY, ['jobId' => $job->getId()] + $this->stored());

        return ['settings' => $this->get(), 'changed' => $changed];
    }

    public function markApplied(): void
    {
        $this->settings->setJson(self::KEY, ['appliedAt' => (new \DateTimeImmutable())->format(DATE_ATOM)] + $this->stored());
    }

    /** @return array{productName: string|null, accent: string|null, logoSvg: string|null} */
    private function brand(array $s): array
    {
        return $s['mode'] === 'custom'
            ? ['productName' => $s['productName'], 'accent' => $s['accentColor'], 'logoSvg' => $s['logoSvg']]
            : ['productName' => null, 'accent' => null, 'logoSvg' => null];
    }

    private function text(array $s, string $name, string $lang): ?string
    {
        return $s['mode'] === 'custom' ? ($s['texts'][$name][$lang] ?? null) : null;
    }

    /** One page rendered with the stored customisation; `$hostname` null keeps the placeholder for the edge. */
    public function render(string $name, string $lang, ?string $hostname, ?string $theme = null, bool $raw = false): string
    {
        $s = $this->stored();
        $tpl = $this->catalog->template($name, $lang);
        if ($raw) {
            return $tpl;
        }

        return $this->catalog->render($tpl, ['hostname' => $hostname, 'panelUrl' => rtrim($this->panelUrl, '/').'/', 'customText' => $this->text($s, $name, $lang), 'theme' => $theme] + $this->brand($s));
    }

    /**
     * The arguments of `edge.pages.set`: every page in every language, finished except for `{{hostname}}`.
     *
     * @return array<string, mixed>
     */
    public function edgeArgs(): array
    {
        $s = $this->stored();
        $b = $this->brand($s);
        $pages = [];
        foreach ($this->catalog->pages() as $p) {
            foreach (DefaultPagesCatalog::LANGS as $lang) {
                $html = $this->render($p['name'], $lang, null);
                $pages[$p['name'].'.'.$lang] = ['html' => $html, 'sha256' => hash('sha256', $html)];
            }
        }

        return [
            'pages' => $pages,
            'branding' => ['productName' => $b['productName'] ?? $this->catalog->brand()['productName'], 'accent' => $b['accent'], 'logoSvg' => $b['logoSvg']],
            'panelUrl' => str_starts_with($this->panelUrl, 'https://') ? rtrim($this->panelUrl, '/').'/' : null,
        ];
    }
}
