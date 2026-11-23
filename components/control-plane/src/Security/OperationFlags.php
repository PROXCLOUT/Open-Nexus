<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * The security flags of the operations, derived from `contracts/openapi.yaml` (the single source): `x-reauth` (fresh re-authentication),
 * `x-content` (customer content, an operator needs a support grant), `x-approval` (second signature). No second list is kept in code:
 * the flags are read from the contract when the cache is built (cache warmer) and cached next to the container; a changed contract rebuilds them.
 */
final class OperationFlags implements CacheWarmerInterface
{
    /** @var array{reauth: array<string, true>, content: array<string, true>, approval: array<string, true>}|null */
    private ?array $flags = null;

    public function __construct(
        #[Autowire('%kernel.cache_dir%')] private readonly string $cacheDir,
        #[Autowire('%env(NEXUS_OPENAPI)%')] private readonly string $specPath,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    public function reauth(string $operationId): bool
    {
        return isset($this->flags()['reauth'][$operationId]);
    }

    public function content(string $operationId): bool
    {
        return isset($this->flags()['content'][$operationId]);
    }

    public function approval(string $operationId): bool
    {
        return isset($this->flags()['approval'][$operationId]);
    }

    /** @return list<string> operationIds carrying the flag (`reauth`, `content`, `approval`) */
    public function operations(string $flag): array
    {
        return array_keys($this->flags()[$flag]);
    }

    public function isOptional(): bool
    {
        return false;
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        $this->load($cacheDir.'/nexus-op-flags.php');

        return [];
    }

    /** @return array{reauth: array<string, true>, content: array<string, true>, approval: array<string, true>} */
    private function flags(): array
    {
        return $this->flags ??= $this->load($this->cacheDir.'/nexus-op-flags.php');
    }

    private function load(string $cacheFile): array
    {
        $spec = $this->spec();
        if (is_file($cacheFile) && filemtime($cacheFile) >= filemtime($spec)) {
            $cached = require $cacheFile;
            if (is_array($cached)) {
                return $cached;
            }
        }
        $document = Yaml::parseFile($spec);
        $flags = ['reauth' => [], 'content' => [], 'approval' => []];
        foreach ($document['paths'] ?? [] as $item) {
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                $operation = $item[$method] ?? null;
                if (!is_array($operation) || !isset($operation['operationId'])) {
                    continue;
                }
                foreach (['reauth' => 'x-reauth', 'content' => 'x-content', 'approval' => 'x-approval'] as $flag => $key) {
                    ($operation[$key] ?? false) === true && $flags[$flag][$operation['operationId']] = true;
                }
            }
        }
        is_dir(dirname($cacheFile)) || mkdir(dirname($cacheFile), 0o775, true);
        file_put_contents($cacheFile.'.tmp', '<?php return '.var_export($flags, true).';');
        rename($cacheFile.'.tmp', $cacheFile);

        return $flags;
    }

    private function spec(): string
    {
        $path = $this->specPath !== '' ? $this->specPath : $this->projectDir.'/../../contracts/openapi.yaml';
        is_file($path) || throw new \LogicException("contracts/openapi.yaml not found ({$path}): the security flags of the operations come from the contract; set NEXUS_OPENAPI");

        return $path;
    }
}
