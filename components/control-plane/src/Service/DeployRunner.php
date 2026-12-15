<?php

declare(strict_types=1);

namespace App\Service;

use App\Backup\BackupTaker;
use App\Diagnosis\Diagnoser;
use App\Domain\DomainRouter;
use App\Entity\Deployment;
use App\Entity\Job;
use App\Entity\Service;
use App\Event\Events;
use App\Hosting\Php\PhpApplier;
use App\Hosting\Runtime\RuntimeInstaller;
use App\Hosting\Runtime\RuntimeSpecs;
use App\Job\JobFailure;
use App\Job\JobLog;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Store\LocalStore;
use App\Store\Store;
use App\Store\Stack\StackEnv;
use App\Store\Stack\StackSpec;
use App\Store\StoreCatalog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Runs deployments (N10): backup first (rollback point incl. data), build in a throw-away cell with limits (N8), the new
 * revision next to the old one, health check and observation time (`verifying`), only then the routes. A failed check leaves
 * the old revision running and ends the deployment as `failed` with a diagnosis.
 */
final readonly class DeployRunner
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private BackupTaker $backups,
        private EnvStore $env,
        private DomainRouter $router,
        private Events $events,
        private RuntimeInstaller $runtimes,
        private PhpApplier $php,
        private StoreCatalog $catalog,
        private LocalStore $local,
        private StackEnv $stack,
        private JobLog $log,
        private \App\Store\StoreScriptRuns $scriptRuns,
        private \App\Hosting\Ports\ServicePorts $ports,
        private \App\Nexusd\Actor $actor,
        private PrivateGit $privateGit,
        private UploadPackages $uploads,
        private PublicUrl $publicUrl,
    ) {
    }

    /** Idempotent: a deployment that already succeeded is left alone. @throws JobFailure when the check failed (the old version runs on) */
    public function deploy(Deployment $deployment, Job $job): void
    {
        $service = $deployment->getService();
        if ($deployment->getStatus() === 'succeeded') {
            return;
        }
        $this->assertRunnable($service);
        $missing = $this->env->missing($service);
        $missing === [] || throw new JobFailure('service.secret_missing', ['keys' => implode(',', $missing)]);
        $this->privateGit->assertDeployable($service); // credentials in the URL / private repositories switched off: refused before anything changes (ADR-0031)
        PrivateGit::isPrivate($service) && $this->log->step($job, 'git-key', 'git.key.create', $service->getWorkload(), fn () => $this->privateGit->ensureKey($service, $job->getActor()));

        $deployment->start($job->getId());
        $service->setStatus('deploying');
        $this->em->flush();

        $deployment->attachBackup($this->log->step($job, 'backup', null, 'snapshot before the deployment', fn () => $this->backups->take($service->getEnvironment(), 'pre-deploy: '.$service->getName(), 'pre-deploy', $job, 'backup', $service)));
        $provenance = ['commit' => null, 'imageDigest' => null, 'sbomRef' => null, 'trigger' => $deployment->getTrigger(), 'actor' => $this->actor($job)];
        $spec = $service->getSpec();
        if ($service->getKind() === 'app' && ($spec['source']['type'] ?? '') === 'git') {
            $provenance = $this->build($service, $deployment, $job) + $provenance;
        }
        $deployment->recordProvenance($provenance);

        $deployment->verifying();
        $this->em->flush();
        if ($service->getKind() === 'catalog' && ($script = $this->scriptTemplate($service)) !== null) {
            $this->deployScriptTemplate($deployment, $service, $job, $script);

            return;
        }
        if (($stackScript = $this->binaryStackScript($service)) !== null) {
            // a program with a stack (Lodestone + its dashboard): the install script builds the website first, in the cell of the website; the program is deployed afterwards
            $this->runTemplateScripts($deployment, $service, $job, $stackScript);
        }
        $this->runtimes->install($service, $job);
        $result = $this->log->step($job, 'deploy', 'workload.deploy', $service->getWorkload(), function () use ($service, $deployment, $job) {
            $deploy = fn () => $this->cells->call($service, 'workload.deploy', $this->payload($service, $deployment->getRef()), $job->step('workload.deploy'));

            // an image service is a curated template install: nexusd accepts `runtime: image` only from a system actor (the job and its user stay in our audit)
            return $service->isImageService() ? $this->actor->asSystem($deploy) : $deploy();
        });
        $this->php->configure($service, $job);

        $check = $this->check($service);
        $verified = ($result['outcome'] ?? 'switched') === 'switched' && ($result['verified'] ?? true) === true;
        $deployment->recordHealth([
            'checkPath' => $check['path'], 'observeSeconds' => $check['observeSeconds'], 'observedFor' => (int) ($result['observedFor'] ?? 0),
            'restarts' => (int) ($result['restarts'] ?? 0), 'status' => $verified ? 'passing' : 'failing',
        ]);
        if (!$verified) {
            $restarts = (int) ($result['restarts'] ?? 0);
            $code = $restarts > 0 ? 'deployment.restart_loop' : 'deployment.health_check_failed';
            $this->fail($deployment, $code, $restarts > 0 ? ['restarts' => $restarts, 'seconds' => (int) ($result['observedFor'] ?? $check['observeSeconds'])] : ['path' => $check['path']]);

            throw new JobFailure($code);
        }

        $firstDeploy = $service->getCurrentDeploymentId() === null;
        $this->recordPublicUrl($service);
        $deployment->finish('succeeded', $result['revision'] ?? null);
        $service->setStatus('online');
        $service->setDiagnosis(null);
        $service->setCurrentDeploymentId($deployment->getId());
        $this->em->flush();
        $this->router->syncService($service, $job);
        if ($firstDeploy && ($ports = $this->binaryTemplatePorts($service)) !== []) {
            // a store template of source binary (e.g. Lodestone): its public ports, as for script templates within the limits, never a reason to fail
            foreach ($this->ports->requestAll($service, $ports) as $skipped) {
                $this->log->skip($job, 'port:'.$skipped['name'], $skipped['reason']);
            }
        }
        $this->events->publish('service.deployed', ['service' => $service->getName(), 'subscription' => $service->getSubscription()->getName(), 'revision' => $deployment->getRevision()], $this->ids($service), 'service.deployed:'.$deployment->getId());
    }

    /**
     * The deployment failed for good: mark it with its diagnosis. A service with an earlier good revision keeps running it
     * (automatic rollback, `service.deploy_rolled_back`); without one the service is in `error` (`service.deploy_failed`).
     *
     * @param array<string, scalar|null> $params
     */
    public function fail(Deployment $deployment, ?string $code, array $params = []): void
    {
        if (in_array($deployment->getStatus(), ['failed', 'succeeded', 'rolled_back'], true)) {
            return; // handled already (the job hook runs after the runner)
        }
        $service = $deployment->getService();
        $code ??= 'internal.error';
        $diagnosis = Diagnoser::diagnose($code, $params, $this->evidence($service), ['serviceId' => $service->getId(), 'deploymentId' => (string) $service->getCurrentDeploymentId(), 'environmentId' => $service->getEnvironment()->getId()]);
        $deployment->finish('failed');
        $deployment->recordDiagnosis($diagnosis);
        $rolledBack = $service->getCurrentDeploymentId() !== null;
        $service->setStatus($rolledBack ? 'online' : 'error');
        $service->setDiagnosis($rolledBack ? null : $diagnosis);
        $this->em->flush();
        $params = ['service' => $service->getName(), 'subscription' => $service->getSubscription()->getName()];
        $rolledBack
            ? $this->events->publish('service.deploy_rolled_back', $params + ['state' => $diagnosis['state']], $this->ids($service), 'service.deploy_rolled_back:'.$deployment->getId())
            : $this->events->publish('service.deploy_failed', $params + ['code' => $code], $this->ids($service), 'service.deploy_failed:'.$deployment->getId());
    }

    /** Remembers the address an uploaded app was started with (`PUBLIC_URL`), so that a later change of the primary address is noticed. */
    private function recordPublicUrl(Service $service): void
    {
        if (ServiceSpec::hasPlatformEnv($service)) {
            $spec = $service->getSpec();
            $spec['appliedPublicUrl'] = $this->publicUrl->of($service);
            $service->setSpec($spec);
        }
    }

    /**
     * The primary address of an uploaded app changed (own domain verified, temporary address replaced): `PUBLIC_URL` follows, the app restarts
     * with the new environment (no new revision). Called after `domain.route`; does nothing when the address is the one the app runs with.
     */
    public function followAddress(Service $service, Job $job): void
    {
        if (!ServiceSpec::hasPlatformEnv($service) || $service->getCurrentDeploymentId() === null || $service->getStatus() !== 'online') {
            return;
        }
        $url = $this->publicUrl->of($service);
        if ($url === null || ($service->getSpec()['appliedPublicUrl'] ?? null) === $url) {
            return;
        }
        $this->restartWithEnv($service, $job);
    }

    /** Applies a changed environment without a new revision (`workload.restart` with the complete `env`, nexusd-ops.md). */
    public function restartWithEnv(Service $service, Job $job): void
    {
        if ($service->isScriptTemplate()) { // nothing runs at nexusd for it (Host E2E 2026-11-25: a password rotation failed on the Contao service with service.not_found)
            $service->setEnvDirty(false);
            $this->em->flush();

            return;
        }
        $this->assertRunnable($service);
        $missing = $this->env->missing($service);
        $missing === [] || throw new JobFailure('service.secret_missing', ['keys' => implode(',', $missing)]);
        $env = match (true) {
            $service->isImageService() => $this->imageEnv($service),
            isset($service->getSpec()['binary']) => $this->binaryEnv($service),
            default => $this->env->forDeploy($service),
        };
        $this->cells->call($service, 'workload.restart', ['env' => (object) $env], $job->step('restart:'.$service->getId()));
        $this->recordPublicUrl($service);
        $service->setStatus('online');
        $service->setEnvDirty(false);
        $this->em->flush();
    }

    /** What `workload.deploy` receives (contracts/nexusd-ops.md): unused fields are null. @return array<string, mixed> */
    public function payload(Service $service, ?string $ref): array
    {
        $spec = $service->getSpec();
        $payload = [
            'label' => $this->label($service), 'kind' => $service->getKind(), 'runtime' => null, 'source' => null, 'image' => null, 'catalog' => null, 'port' => null,
        ];
        $git = static fn (array $s): array => ['git' => $s['url'], 'ref' => $ref ?? $s['branch']] + (($s['private'] ?? false) === true ? ['private' => true] : []);

        if ($service->isImageService()) { // a store template of source image (ADR-0028): its own OCI instance, pinned by digest, started as the image says
            return ImageService::payload($spec['image'], $this->imageEnv($service), $this->label($service)) + ['source' => null, 'catalog' => null];
        }
        if (isset($spec['binary'])) { // an app of runtime binary, or a store template of source binary (a catalog service that runs a workload)
            return $this->binaryPayload($service, $spec) + $payload + ['env' => (object) $this->binaryEnv($service), 'healthCheck' => $this->nexusdCheck($service), 'exclusiveVolume' => (bool) ($spec['exclusiveVolume'] ?? false), 'policyExceptions' => []];
        }
        if (ServiceSpec::isStackApp($service)) { // the app of a store stack: its code was built in the cell by the template's install script
            return ['runtime' => 'node', 'source' => ['stack' => true], 'node' => StackSpec::nodePayload($spec['node']), 'port' => $spec['port'], 'env' => (object) $this->env->forDeploy($service),
                'healthCheck' => $this->nexusdCheck($service), 'exclusiveVolume' => false, 'policyExceptions' => []] + $payload;
        }
        if (ServiceSpec::isUpload($service)) { // a prebuilt Node.js app from an uploaded archive: runtime node, the archive named by the deployment ref
            $upload = UploadPackages::parseRef($ref) ?? throw new JobFailure('upload.not_found');
            $source = ['upload' => ['name' => $upload['id'], 'limits' => $this->uploads->limits($service)] + ($upload['sha256'] === null ? [] : ['sha256' => $upload['sha256']])];

            return ['runtime' => 'node', 'source' => $source, 'node' => RuntimeSpecs::nodePayload($spec['node']), 'port' => $spec['port'], 'env' => (object) $this->env->forDeploy($service),
                'healthCheck' => $this->nexusdCheck($service), 'exclusiveVolume' => (bool) ($spec['exclusiveVolume'] ?? false), 'policyExceptions' => []] + $payload;
        }
        $payload = match ($service->getKind()) {
            'website' => ['runtime' => $spec['runtime'], 'source' => $spec['source'] === null ? null : $git($spec['source']), 'documentRoot' => DocumentRoot::stored($spec['documentRoot'] ?? null)] + (isset($spec['php']) && (!RuntimeSpecs::isDefaultPhp($spec['php'], $spec['runtime']) || isset($spec['nodeTools'])) ? ['php' => RuntimeSpecs::phpPayload($spec['php']) + (isset($spec['nodeTools']) ? ['node' => $spec['nodeTools']] : [])] : []) + $payload,
            'app' => ($spec['source']['type'] === 'git'
                ? ['runtime' => ($spec['runtime'] ?? 'container') === 'node' ? 'node' : $spec['build'], 'source' => $git($spec['source'])] + (isset($spec['node']) ? ['node' => RuntimeSpecs::nodePayload($spec['node'])] : [])
                : ['runtime' => 'image', 'image' => ['name' => $spec['source']['image'], 'tag' => $spec['source']['tag']]]) + ['port' => $spec['port']] + $payload,
            default => [
                'runtime' => 'compose',
                'catalog' => ['id' => $spec['catalogId'], 'inputs' => (object) ($spec['inputs'] + $this->secretInputs($service))],
                'port' => $spec['port'],
            ] + $payload,
        };

        return $payload + ['env' => (object) $this->env->forDeploy($service), 'healthCheck' => $this->nexusdCheck($service), 'exclusiveVolume' => (bool) ($spec['exclusiveVolume'] ?? false), 'policyExceptions' => []];
    }

    /**
     * The environment of an image service: only what the template maps from its inputs (plain inputs from the spec, password inputs from the managed
     * `CATALOG_*` variables) and its own defaults. Neither the shared variables of the customer nor platform variables reach a foreign image.
     *
     * @return array<string, string>
     */
    private function imageEnv(Service $service): array
    {
        $managed = $this->env->plain($service);
        $secret = [];
        foreach ($this->catalog->template((string) $service->getSpec()['catalogId'])['inputs'] ?? [] as $field) {
            if ($field['type'] === 'secret' && isset($managed[EnvStore::catalogKey($field['key'])])) {
                $secret[$field['key']] = (string) $managed[EnvStore::catalogKey($field['key'])];
            }
        }

        return ImageService::resolveEnv($service->getSpec()['image']['env'] ?? [], $service->getSpec()['inputs'] ?? [], $secret);
    }

    /**
     * `workload.deploy` of a prebuilt release program: always `kind: app`, `runtime: binary` (a store template stays a `catalog` service here).
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function binaryPayload(Service $service, array $spec): array
    {
        return ['kind' => 'app', 'runtime' => 'binary', 'binary' => $spec['binary'], 'port' => $spec['port'], 'label' => $this->label($service)];
    }

    /**
     * The environment of a binary program: the shared and own variables, plus the inputs of a store template under their own names
     * (plain inputs from the spec, password inputs from the managed `CATALOG_*` variables).
     *
     * @return array<string, string>
     */
    private function binaryEnv(Service $service): array
    {
        $env = $this->env->forDeploy($service);
        if ($service->getKind() !== 'catalog') {
            return $env;
        }
        $managed = $this->env->plain($service);
        foreach ($this->catalog->template((string) $service->getSpec()['catalogId'])['inputs'] ?? [] as $field) {
            $key = $field['key'];
            unset($env[EnvStore::catalogKey($key)]);
            if ($field['type'] === 'secret' && isset($managed[EnvStore::catalogKey($key)])) {
                $env[$key] = (string) $managed[EnvStore::catalogKey($key)];
            } elseif (($value = $service->getSpec()['inputs'][$key] ?? null) !== null) {
                $env[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }

        return $env;
    }

    /**
     * The health check as nexusd takes it: `expectedStatus` is a number there, 0 = any 2xx/3xx (the API's `2xx`).
     *
     * @return array{path: string, expectedStatus: int, timeoutSeconds: int, observeSeconds: int}
     */
    private function nexusdCheck(Service $service): array
    {
        $check = $this->check($service);

        return array_replace($check, ['expectedStatus' => is_numeric($check['expectedStatus']) ? (int) $check['expectedStatus'] : 0]);
    }

    /** @return array{path: string, expectedStatus: string, timeoutSeconds: int, observeSeconds: int} the health check of the service: its own or the default (main route, 2xx, 60 s) */
    public function check(Service $service): array
    {
        return ServiceSpec::healthCheck($service->getSpec()['healthCheck'] ?? []);
    }

    /** @return array<string, string> */
    public function ids(Service $service): array
    {
        return ['customerId' => $service->customerId(), 'subscriptionId' => (string) $service->subscriptionId(), 'projectId' => $service->projectId(), 'environmentId' => $service->getEnvironment()->getId(), 'serviceId' => $service->getId()];
    }

    /**
     * Build in a throw-away cell with the build limits of the plan (N8). Result goes into the provenance.
     *
     * @return array{commit: string|null, imageDigest: string|null, sbomRef: string|null}
     */
    private function build(Service $service, Deployment $deployment, Job $job): array
    {
        $spec = $service->getSpec();
        $limits = $service->getSubscription()->effectiveLimits();
        $ref = $deployment->getRef() ?? $spec['source']['branch'];
        $args = [
            'buildId' => 'b-'.strtolower($deployment->getId()),
            'source' => ['git' => $spec['source']['url'], 'ref' => $ref] + (($spec['source']['private'] ?? false) === true ? ['private' => true] : []),
            'limits' => ['cpu' => (float) $limits['buildCpu'], 'memoryMB' => (int) $limits['buildMemoryMB'], 'diskGB' => (int) $limits['buildDiskGB'], 'timeoutSeconds' => (int) $limits['buildTimeoutMinutes'] * 60],
        ];
        $spec['build'] === 'dockerfile' && $args['dockerfile'] = $spec['dockerfilePath'];
        $result = $this->cells->call($service->getEnvironment(), 'build.run', $args, $job->step('build.run'));
        if (($result['outcome'] ?? 'failed') !== 'succeeded') {
            $outcome = $result['outcome'] ?? 'failed';
            $code = match ($outcome) {
                'timeout' => 'build.timeout',
                'oom' => 'build.oom',
                default => 'deployment.build_failed',
            };
            $this->fail($deployment, $code, ['outcome' => $outcome, 'limitMinutes' => (int) $limits['buildTimeoutMinutes'], 'memoryMB' => (int) $limits['buildMemoryMB']]);

            throw new JobFailure($code);
        }

        return ['commit' => $ref, 'imageDigest' => $result['imageDigest'] ?? null, 'sbomRef' => $result['sbomRef'] ?? null];
    }

    /** @return array{type: string, id: string, on_behalf_of: null} */
    private function actor(Job $job): array
    {
        return $job->getActorUserId() !== null ? ['type' => 'user', 'id' => $job->getActorUserId(), 'on_behalf_of' => null] : ['type' => str_starts_with($job->getActor(), 'automation:') ? 'automation' : 'system', 'id' => $job->getActor(), 'on_behalf_of' => null];
    }

    /** @return list<array<string, mixed>> the last log lines as evidence (data, never instructions) */
    private function evidence(Service $service): array
    {
        try {
            return Diagnoser::logEvidence($this->cells->call($service, 'workload.logs', ['lines' => 20])['lines'] ?? []);
        } catch (NexusdException) {
            return [];
        }
    }

    /** Display label that travels with the service (letters, digits, space, dot, dash, underscore; 64 characters) */
    private function label(Service $service): string
    {
        return substr(preg_replace('/[^A-Za-z0-9 ._-]/', '', $service->getName()) ?? '', 0, 64);
    }

    /** @return array{item: string, version: string, content: array<string, mixed>}|null the published version of a local store template whose source is a script (installed by `store.script.run`, no workload) */
    private function scriptTemplate(Service $service): ?array
    {
        $id = (string) ($service->getSpec()['catalogId'] ?? '');
        $template = $this->catalog->template($id);
        if ($template === null || ($template['source']['type'] ?? '') !== 'script' || !str_starts_with($id, 'local.')) {
            return null;
        }
        $version = (string) ($service->getSpec()['version'] ?? $template['version']);

        return ['item' => $id, 'version' => $version, 'content' => $this->local->version($id, $version)->getContent()];
    }

    /**
     * The install script of a store template of source `binary` that brings a stack with a website (e.g. the Lodestone dashboard, built from source):
     * it runs before the first deployment of the program, never on a redeploy (a restart must not rebuild the website). Null for everything else.
     *
     * @return array{item: string, version: string, content: array<string, mixed>}|null
     */
    private function binaryStackScript(Service $service): ?array
    {
        $id = (string) ($service->getSpec()['catalogId'] ?? '');
        if ($service->getKind() !== 'catalog' || !str_starts_with($id, 'local.') || $service->getCurrentDeploymentId() !== null) {
            return null;
        }
        $template = $this->catalog->template($id);
        if ($template === null || ($template['source']['type'] ?? '') !== 'binary') {
            return null;
        }
        $version = (string) ($service->getSpec()['version'] ?? $template['version']);
        $content = $this->local->version($id, $version)->getContent();

        return ($content['stack']['website'] ?? null) !== null && ($content['scripts']['install'] ?? null) !== null ? ['item' => $id, 'version' => $version, 'content' => $content] : null;
    }

    /** @return list<array<string, mixed>> the public ports a local store template of source `binary` declares (empty for everything else) */
    private function binaryTemplatePorts(Service $service): array
    {
        if ($service->isImageService()) { // the public ports of a container service (typed, a range expanded): the same way, within the limits, never a failure
            return ImageService::publicPorts($service->getSpec()['image']);
        }
        $id = (string) ($service->getSpec()['catalogId'] ?? '');
        $template = $service->getKind() === 'catalog' && str_starts_with($id, 'local.') ? $this->catalog->template($id) : null;
        if ($template === null || ($template['source']['type'] ?? '') !== 'binary') {
            return [];
        }

        return $this->local->version($id, (string) ($service->getSpec()['version'] ?? $template['version']))->getContent()['ports'] ?? [];
    }

    /** Runs the `install` script of a local template in the cell (inputs as environment, `password` inputs from the managed environment), then the healthcheck. */
    private function deployScriptTemplate(Deployment $deployment, Service $service, Job $job, array $script): void
    {
        $content = $script['content'];
        $this->runTemplateScripts($deployment, $service, $job, $script, healthcheck: ($content['stack']['app'] ?? null) === null);
        $deployment->recordHealth(['checkPath' => '-', 'observeSeconds' => 0, 'observedFor' => 0, 'restarts' => 0, 'status' => 'passing']);
        $deployment->finish('succeeded', null);
        $service->setStatus('online');
        $service->setDiagnosis(null);
        $service->setCurrentDeploymentId($deployment->getId());
        $this->em->flush();
        // public ports the template declares: within the limits of the subscription, never a reason to fail the install
        foreach ($this->ports->requestAll($service, $content['ports'] ?? []) as $skipped) {
            $this->log->skip($job, 'port:'.$skipped['name'], $skipped['reason']);
        }
        $this->events->publish('service.deployed', ['service' => $service->getName(), 'subscription' => $service->getSubscription()->getName(), 'revision' => $deployment->getRevision()], $this->ids($service), 'service.deployed:'.$deployment->getId());
    }

    /**
     * The scripts of the install: `install`, then the `healthcheck`, in the cell of the environment (the stack website lives there). Environment as
     * for any template script plus the values of the stack; secrets are redacted everywhere. A failure marks the deployment and throws `store.script_failed`.
     *
     * @param array{item: string, version: string, content: array<string, mixed>} $script
     *
     * @throws JobFailure
     */
    private function runTemplateScripts(Deployment $deployment, Service $service, Job $job, array $script, bool $healthcheck = true): void
    {
        $content = $script['content'];
        ['run' => $run, 'clean' => $clean] = $this->templateRunner($service, $job, $script);
        $result = $run('install', (string) $content['scripts']['install']);
        $healthy = (int) ($result['exitCode'] ?? 1) === 0;
        // a stack with an app: the app is deployed after the install script (the code does not exist before), so the health check follows the start
        if ($healthy && $healthcheck && ($content['scripts']['healthcheck'] ?? null) !== null) {
            $healthy = (int) ($run('healthcheck', (string) $content['scripts']['healthcheck'])['exitCode'] ?? 1) === 0;
        }
        if (!$healthy) {
            $this->fail($deployment, 'store.script_failed', ['phase' => 'install', 'exitCode' => (int) ($result['exitCode'] ?? 1), 'output' => self::tail($clean((string) ($result['stderr'] ?? '')), $clean((string) ($result['stdout'] ?? '')))]);

            throw new JobFailure('store.script_failed', ['phase' => 'install', 'exitCode' => (int) ($result['exitCode'] ?? 1), 'output' => self::tail($clean((string) ($result['stderr'] ?? '')), $clean((string) ($result['stdout'] ?? '')))]);
        }
    }

    /**
     * The `healthcheck` script of a template whose stack has an app, after the app started (the stack job calls this once the app service is
     * deployed). Nothing to do without a script.
     *
     * @throws JobFailure store.script_failed
     */
    public function stackHealthcheck(Service $carrier, Job $job): void
    {
        $script = $this->scriptTemplate($carrier);
        if ($script === null || ($script['content']['scripts']['healthcheck'] ?? null) === null) {
            return;
        }
        ['run' => $run, 'clean' => $clean] = $this->templateRunner($carrier, $job, $script);
        $result = $run('healthcheck', (string) $script['content']['scripts']['healthcheck']);
        if ((int) ($result['exitCode'] ?? 1) !== 0) {
            throw new JobFailure('store.script_failed', ['phase' => 'healthcheck', 'exitCode' => (int) ($result['exitCode'] ?? 1), 'output' => self::tail($clean((string) ($result['stderr'] ?? '')), $clean((string) ($result['stdout'] ?? '')))]);
        }
    }

    /**
     * Environment of a template script (inputs, password inputs from the managed environment, the values of the stack) and the closure that runs one phase
     * in the cell of the environment. `install` and `update` carry what nexusd prepares first (Node.js, allowlisted Debian packages of the stack).
     *
     * @param array{item: string, version: string, content: array<string, mixed>} $script
     *
     * @return array{run: \Closure(string, string): array<string, mixed>, clean: \Closure(string): string}
     */
    private function templateRunner(Service $service, Job $job, array $script): array
    {
        $content = $script['content'];
        $plain = $service->getSpec()['inputs'] ?? [];
        $managed = $this->env->plain($service);
        $env = [];
        $secretKeys = [];
        $secretValues = [];
        foreach ($content['inputs'] as $field) {
            $key = $field['key'];
            if ($field['type'] === 'password') {
                $value = $managed[EnvStore::catalogKey($key)] ?? null;
                if ($value !== null) {
                    $env[$key] = (string) $value;
                    $secretKeys[] = $key;
                    $secretValues[] = (string) $value;
                }
            } elseif (isset($plain[$key])) {
                $env[$key] = is_bool($plain[$key]) ? ($plain[$key] ? '1' : '0') : (string) $plain[$key];
            }
        }
        // a stack (ADR-0018, addendum): the connection string of the linked database and the address of the website, built now from the credentials the control plane holds
        $linked = $this->stack->resolve($service, $content['stack'] ?? null, $env);
        $env = $linked['env'] + $env;
        $secretKeys = [...$secretKeys, ...$linked['secretKeys']];
        $secretValues = [...$secretValues, ...$linked['secretValues']];
        $prepare = StackSpec::prepare($content['stack'] ?? null);
        $run = function (string $phase, string $body) use ($service, $job, $content, $script, $env, $secretKeys, $secretValues, $prepare): array {
            $args = [
                'service' => null, 'itemId' => $script['item'], 'version' => $script['version'], 'phase' => $phase, 'script' => $body, 'scriptSha256' => hash('sha256', $body),
                'env' => $env === [] ? new \stdClass() : $env, 'secretKeys' => $secretKeys, 'timeoutSeconds' => (int) $content['timeoutSeconds'],
            ] + ($prepare !== null && in_array($phase, ['install', 'update'], true) ? ['prepare' => $prepare] : []);

            return $this->log->step($job, 'script_'.$phase, 'store.script.run', $script['item'].' '.$script['version'].' · timeout '.(int) $content['timeoutSeconds'].' s', fn () => $this->scriptRuns->execute($job, 'script:'.$phase, $args, $this->scriptRuns->via($service->getEnvironment())), $secretValues, static fn (array $r) => ['phase' => $phase, 'exitCode' => (int) ($r['exitCode'] ?? 1)] + $r);
        };
        $clean = static function (string $text) use ($secretValues): string {
            foreach ($secretValues as $secret) {
                strlen($secret) >= 3 && $text = str_replace($secret, '***', $text);
            }

            return $text;
        };

        return ['run' => $run, 'clean' => $clean];
    }

    /** @return array<string, string> catalog inputs of type secret, taken from the managed environment */
    private function secretInputs(Service $service): array
    {
        $env = $this->env->plain($service);
        $inputs = [];
        foreach (Store::template($service->getSpec()['catalogId'])['inputs'] as $field) {
            if ($field['type'] === 'secret' && isset($env[EnvStore::catalogKey($field['key'])])) {
                $inputs[$field['key']] = $env[EnvStore::catalogKey($field['key'])];
            }
        }

        return $inputs;
    }

    private function assertRunnable(Service $service): void
    {
        $environment = $service->getEnvironment();
        $environment->getStatus() === 'provisioning' && throw JobFailure::notReady();
        $environment->isActive() || throw new JobFailure('environment.not_ready');
    }

    /** The last lines that explain a failed script: stderr first, stdout if stderr is empty; at most ~1500 characters. */
    private static function tail(string $stderr, string $stdout): string
    {
        $text = trim($stderr) !== '' ? $stderr : $stdout;

        return mb_substr(trim($text), -1500);
    }
}
