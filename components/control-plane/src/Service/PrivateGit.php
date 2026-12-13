<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Environment;
use App\Entity\Service;
use App\Hosting\AccessGate;
use App\Job\JobFailure;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Private GitHub repositories of services (ADR-0031): one read-only deploy key per service, generated on the node, never leaving it. The
 * fetch runs in a throw-away instance outside the cell (nexusd `git.*`). Two gates: the admin setting `security.privateGit.enabled`
 * (nobody passes it) and the access switch `privateGit` of the subscription (operators pass it, see {@see AccessGate}).
 */
final readonly class PrivateGit
{
    /** nexusd codes of a failed read that the check button shows as a result instead of an error. */
    private const CHECK_CODES = ['git.auth_failed', 'git.ref_not_found', 'git.host_key_mismatch', 'git.too_large', 'git.timeout', 'git.fetch_failed'];

    public function __construct(
        private AccessGate $gate,
        private Cells $cells,
        private Audit $audit,
        private EntityManagerInterface $em,
    ) {
    }

    /** @return array<string, mixed>|null the git source of a website or app, null for every other service */
    public static function source(Service $service): ?array
    {
        $source = $service->getSpec()['source'] ?? null;

        return is_array($source) && ($source['type'] ?? '') === 'git' ? $source : null;
    }

    public static function isPrivate(Service $service): bool
    {
        return (self::source($service)['private'] ?? false) === true;
    }

    /**
     * Turning a source private (create, update): admin setting and switch. A source that stays private is not asked again, so that an
     * operator who switches the setting off does not lock customers out of editing other fields (a deploy asks again).
     *
     * @param array<string, mixed>      $spec the spec to store
     * @param array<string, mixed>|null $old  the spec stored so far
     *
     * @throws ProblemException 403 private_git.disabled | feature.disabled_for_subscription
     */
    public function assertConfigurable(Environment $environment, array $spec, ?array $old = null): void
    {
        if (($spec['source']['private'] ?? false) !== true || ($old['source']['private'] ?? false) === true) {
            return;
        }
        $this->gate->requirePrivateGit($environment);
    }

    /**
     * Before every deploy (job): no credentials in a stored URL (ADR-0031: refuse, never strip silently), and a private source only
     * while the admin setting and the switch of the subscription allow it.
     *
     * @throws JobFailure
     */
    public function assertDeployable(Service $service): void
    {
        $source = self::source($service);
        if ($source === null) {
            return;
        }
        if (GitUrl::hasCredentials((string) ($source['url'] ?? ''))) {
            throw new JobFailure('service.git_url_credentials');
        }
        if (self::isPrivate($service)) {
            $this->gate->privateGitEnabled() || throw new JobFailure('private_git.disabled');
            ($service->getSubscription()->effectiveAccess()['privateGit'] ?? false) === true || throw new JobFailure('private_git.disabled');
        }
    }

    /** The key exists before the first fetch (idempotent); the creation is audited. @return array{publicKey: string, fingerprint: string} */
    public function ensureKey(Service $service, string $actor): array
    {
        $r = $this->cells->call($service, 'git.key.create');
        ($r['created'] ?? false) === true && $this->audit->record($actor, 'git_key.created', $service->getName(), ['fingerprint' => $r['fingerprint'] ?? ''], $service->getSubscription());

        return ['publicKey' => (string) $r['publicKey'], 'fingerprint' => (string) $r['fingerprint']];
    }

    /** @return array<string, mixed> `GitKey` */
    public function show(Service $service, string $actor): array
    {
        $this->assertPrivate($service);
        $this->gate->requirePrivateGit($service->getEnvironment());

        return $this->view($service, $this->ensureKey($service, $actor));
    }

    /** The old key stops working at once; the new public key must be added in GitHub. @return array<string, mixed> `GitKey` */
    public function rotate(Service $service, string $actor): array
    {
        $this->assertPrivate($service);
        $this->gate->requirePrivateGit($service->getEnvironment());
        $this->ensureKey($service, $actor);
        $r = $this->cells->call($service, 'git.key.rotate');
        $this->audit->record($actor, 'git_key.rotated', $service->getName(), ['fingerprint' => $r['fingerprint'] ?? ''], $service->getSubscription());

        return $this->view($service, ['publicKey' => (string) $r['publicKey'], 'fingerprint' => (string) $r['fingerprint']]);
    }

    /** Deletes the key and ends the private mode of the source (the next deploy needs a public repository or a new key). */
    public function delete(Service $service, string $actor): void
    {
        $this->assertPrivate($service);
        $this->cells->idempotent($service, 'git.key.delete');
        $spec = $service->getSpec();
        unset($spec['source']['private']);
        $service->setSpec($spec);
        $service->markPendingRedeploy();
        $this->em->flush();
        $this->audit->record($actor, 'git_key.deleted', $service->getName(), [], $service->getSubscription());
    }

    /** @return array{ok: bool, code: string|null, commit: string|null, checkedAt: string} */
    public function check(Service $service, string $actor): array
    {
        $this->assertPrivate($service);
        $this->gate->requirePrivateGit($service->getEnvironment());
        $source = self::source($service) ?? [];
        GitUrl::hasCredentials((string) $source['url']) && throw new ProblemException(422, 'git.url_credentials', ['field' => 'source.url']);
        $this->ensureKey($service, $actor);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        try {
            $r = $this->cells->call($service, 'git.check', ['git' => $source['url'], 'ref' => $source['branch']]);
            $out = ['ok' => true, 'code' => null, 'commit' => isset($r['commit']) ? (string) $r['commit'] : null, 'checkedAt' => $now];
        } catch (NexusdException $e) {
            in_array($e->errorCode, self::CHECK_CODES, true) || throw $e;
            $out = ['ok' => false, 'code' => $e->errorCode, 'commit' => null, 'checkedAt' => $now];
        }
        $this->audit->record($actor, 'git_key.checked', $service->getName(), ['ok' => $out['ok'], 'code' => $out['code']], $service->getSubscription());

        return $out;
    }

    /** What the create form needs: is the toggle offered for this environment? @return array{enabled: bool, allowed: bool} */
    public function availability(Environment $environment): array
    {
        return ['enabled' => $this->gate->privateGitEnabled(), 'allowed' => $this->gate->allowsPrivateGit($environment)];
    }

    private function assertPrivate(Service $service): void
    {
        self::isPrivate($service) || throw ProblemException::conflict('git_key.not_private');
    }

    /**
     * @param array{publicKey: string, fingerprint: string} $key
     *
     * @return array<string, mixed>
     */
    private function view(Service $service, array $key): array
    {
        $source = self::source($service) ?? [];

        return $key + ['repository' => (string) ($source['url'] ?? ''), 'branch' => (string) ($source['branch'] ?? ''), 'hostKeyFingerprint' => 'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU'];
    }
}
