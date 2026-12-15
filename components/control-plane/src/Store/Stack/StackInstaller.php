<?php

declare(strict_types=1);

namespace App\Store\Stack;

use App\Api\Body;
use App\Api\ProblemException;
use App\Domain\TemporaryAddresses;
use App\Entity\Environment;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Hosting\Php\PhpPolicy;
use App\Job\JobQueue;
use App\Service\EnvStore;
use App\Service\ServiceSpec;
use App\Subscription\Usage;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Installing a template with a `stack` (ADR-0018, addendum): one "plan, then confirm" step that creates the database service and the
 * website next to the template's own service, links them and starts one job chain (`stack.install`, see {@see StackJobs}).
 *
 * `prepare` does everything that can fail on the customer's side (names, limits of the subscription, a chosen existing database) and creates
 * nothing; `start` creates the rows and the job.
 */
final readonly class StackInstaller
{
    public function __construct(
        private EntityManagerInterface $em,
        private Usage $usage,
        private EnvStore $env,
        private TemporaryAddresses $addresses,
        private PhpPolicy $phpPolicy,
        private JobQueue $jobs,
    ) {
    }

    /**
     * @param array<string, mixed>                                                           $stack  `stack` of the version
     * @param array{kind: string, spec: array<string, mixed>, secrets: array<string, string>} $parsed the template service as `ServiceSpec::parse` made it
     *
     * @return array{plan: list<array{string, array<string, scalar|null>}>, database: array<string, mixed>|null, website: array<string, mixed>|null, app: array<string, mixed>|null, parsed: array<string, mixed>, carrier: string}
     *
     * @throws ProblemException 409 limit.exceeded|service.exists, 422 stack.database_incompatible
     */
    public function prepare(Environment $environment, string $name, array $parsed, array $stack, ?string $reuseDatabaseId): array
    {
        $require = $stack['requires'][0] ?? null; // one database per stack for now (the shape allows more later)
        $reuse = $require === null || $reuseDatabaseId === null ? null : $this->reusable($environment, $require, $reuseDatabaseId);
        $reuseDatabaseId !== null && $require === null && throw ProblemException::invalid('catalog.stack.reuseDatabaseId', 'not offered by this entry');

        $taken = $this->names($environment) + [$name => true];
        $steps = [];
        $database = null;
        if ($require !== null) {
            if ($reuse !== null) {
                $steps[] = ['plan.stack_database_reuse', ['name' => $reuse->getName(), 'key' => $require['as']]];
            } else {
                $dbName = $this->free($taken, $name, '-db');
                $version = StackSpec::databaseVersion($require);
                $database = ['name' => $dbName, 'engine' => $require['engine'], 'version' => $version, 'requireIndex' => 0];
                $steps[] = ['plan.stack_database_create', ['name' => $dbName, 'engine' => $require['engine'], 'version' => $version, 'key' => $require['as']]];
            }
        }
        $website = null;
        if (($stack['website'] ?? null) !== null) {
            $webName = $this->free($taken, $name, '-web');
            $website = ['name' => $webName, 'config' => $stack['website']];
            $steps[] = ['plan.stack_website_create', ['name' => $webName, 'documentRoot' => $stack['website']['documentRoot'], 'php' => $stack['website']['php']['version'], 'extensions' => implode(', ', $stack['website']['php']['extensions'])]];
            $steps[] = ['plan.stack_address', ['name' => $webName]];
        }
        $app = null;
        if (($stack['app'] ?? null) !== null) {
            $appName = $this->free($taken, $name, '-app');
            $app = ['name' => $appName, 'config' => $stack['app']];
            $steps[] = ['plan.stack_app_create', ['name' => $appName, 'node' => $stack['app']['node'], 'port' => $stack['app']['port']]];
            $steps[] = ['plan.stack_address', ['name' => $appName]];
        }
        ($stack['systemPackages'] ?? []) === [] || $steps[] = ['plan.stack_system_packages', ['packages' => implode(', ', $stack['systemPackages'])]];
        $steps[] = ['plan.stack_script', ['name' => $name]];
        isset($parsed['spec']['binary']) && $steps[] = ['plan.stack_binary', ['name' => $name]]; // a program: deployed as a workload after the script
        isset($parsed['spec']['port']) && $steps[] = ['plan.stack_program_address', ['name' => $name]]; // see start(): a service with its own port gets its own address
        $steps[] = ['plan.stack_rollback', []];

        // limits first: nothing is created, the customer reads a clear error in the plan (the carrier and the website are services, a new database counts on `maxDatabases`)
        $this->usage->assertRoom($environment, 'maxServices', 1 + ($website === null ? 0 : 1) + ($app === null ? 0 : 1));
        $database === null || $this->usage->assertRoom($environment, 'maxDatabases', 1);
        // the website's PHP settings go through the same rules as any new website (enabled version, extension allowlist)
        $website === null || $website['parsed'] = $this->websiteSpec($environment, $website['name'], $website['config']);

        return ['plan' => $steps, 'database' => $database, 'website' => $website, 'app' => $app, 'parsed' => $parsed, 'carrier' => $name, 'reuse' => $reuse, 'require' => $require];
    }

    /**
     * Creates the services and enqueues the job chain.
     *
     * @param array<string, mixed> $prepared result of `prepare`
     */
    public function start(Environment $environment, array $prepared, User|string $actor): Job
    {
        $created = [];
        $databaseId = null;
        if ($prepared['reuse'] instanceof Service) {
            $databaseId = $prepared['reuse']->getId();
        } elseif ($prepared['database'] !== null) {
            $d = $prepared['database'];
            $spec = ServiceSpec::parse(Body::of(['kind' => 'database', 'database' => ['engine' => $d['engine'], 'version' => $d['version']]]), $d['name'])['spec'];
            $this->em->persist($db = new Service($environment, $d['name'], 'database', $spec));
            $databaseId = $db->getId();
            $created[] = $databaseId;
        }
        $websiteId = null;
        if ($prepared['website'] !== null) {
            $this->em->persist($web = new Service($environment, $prepared['website']['name'], 'website', $prepared['website']['parsed']['spec']));
            $this->em->persist($this->addresses->automatic($web)); // the temporary address by the existing rules
            $websiteId = $web->getId();
            $created[] = $websiteId;
        }
        $appId = null;
        if (($prepared['app'] ?? null) !== null) { // the Node.js app of the stack: it is the web member (routing, address, members list), deployed after the install script
            $this->em->persist($node = new Service($environment, $prepared['app']['name'], 'app', $this->appSpec($prepared['app']['config'])));
            $this->em->persist($this->addresses->automatic($node));
            $appId = $websiteId = $node->getId();
            $created[] = $appId;
        }
        $parsed = $prepared['parsed'];
        $this->em->persist($carrier = new Service($environment, $prepared['carrier'], $parsed['kind'], $parsed['spec']));
        foreach ($parsed['secrets'] as $input => $value) {
            $this->env->setManaged($carrier, EnvStore::catalogKey($input), $value, true);
        }
        $created[] = $carrier->getId();
        foreach ([$db ?? null, $web ?? null, $node ?? null] as $member) { // members created here (a reused database stays independent) point at the template service
            $member?->setStackParentId($carrier->getId());
        }
        $carrier->setSpec(['stack' => ['databaseId' => $databaseId, 'websiteId' => $websiteId, 'createdIds' => $created] + ($appId === null ? [] : ['appId' => $appId])] + $parsed['spec']);
        $this->em->flush(); // the website's address is stored first: the next automatic address must not pick the same label
        if ($carrier->routePort() !== null) { // a program with its own port (e.g. the Lodestone core API) is reached at an address of its own
            $this->em->persist($this->addresses->automatic($carrier));
            $this->em->flush();
        }

        return $this->jobs->enqueue(
            'stack.install', $actor, $environment->cellId().'/'.$carrier->getWorkload(),
            ['serviceId' => $carrier->getId(), 'databaseId' => $databaseId, 'websiteId' => $appId === null ? $websiteId : null, 'appId' => $appId, 'createdIds' => $created], $environment, ['type' => 'service', 'id' => $carrier->getId()],
        );
    }

    /**
     * Spec of the stack app: runtime node, no source of its own (the template script builds the code in the cell), start command and port from the stack.
     * Port, public address and TRUST_PROXY are the platform's, like for an uploaded app.
     *
     * @param array<string, mixed> $config `stack.app`
     *
     * @return array<string, mixed>
     */
    private function appSpec(array $config): array
    {
        return [
            'runtime' => 'node', 'source' => ['type' => 'stack'], 'build' => 'auto', 'dockerfilePath' => 'Dockerfile', 'composeFile' => 'compose.yaml', 'port' => $config['port'],
            'healthCheck' => ServiceSpec::healthCheck(['path' => $config['healthPath'], 'observeSeconds' => 15]), 'exclusiveVolume' => false,
            'node' => ['version' => $config['node'], 'packageManager' => 'npm', 'installCommand' => null, 'buildCommand' => null, 'startCommand' => $config['startCommand'], 'requireLockfile' => false, 'workingDirectory' => '.', 'nodeEnv' => 'production'],
        ];
    }

    /** @param array<string, mixed> $require */
    private function reusable(Environment $environment, array $require, string $id): Service
    {
        $db = $this->em->find(Service::class, $id);
        $ok = $db !== null && $db->getEnvironment()->getId() === $environment->getId() && $db->isDatabase() && ($db->getSpec()['engine'] ?? null) === $require['engine']
            && $db->getStatus() === 'online' && $db->getSecret() !== null && isset($db->getSpec()['connection'])
            && ($require['minVersion'] === null || version_compare((string) ($db->getSpec()['version'] ?? '0'), $require['minVersion'], '>='));
        $ok || throw new ProblemException(422, 'stack.database_incompatible', ['engine' => $require['engine'], 'minVersion' => (string) $require['minVersion']]);

        return $db;
    }

    /** @param array<string, mixed> $config @return array{kind: string, spec: array<string, mixed>, secrets: array<string, string>} */
    private function websiteSpec(Environment $environment, string $name, array $config): array
    {
        $php = ['version' => $config['php']['version'], 'extensions' => $config['php']['extensions']];
        $parsed = ServiceSpec::parse(Body::of(['kind' => 'website', 'website' => ['runtime' => 'php', 'documentRoot' => $config['documentRoot'], 'php' => $php]]), $name);
        $parsed = $this->phpPolicy->onCreate($environment, $parsed, ['php' => $php]);
        isset($config['node']) && $parsed['spec']['nodeTools'] = $config['node']; // Node.js for the build scripts of the template (nexusd: `php.node`)
        // The website of a stack is checked at the web server's own liveness path, not at "/": before the template's install
        // script ran, "/" can be anything (found on the real host: leftovers of an older install answered 500 and the stack
        // rolled back). Whether the APPLICATION works is the template's healthcheck phase.
        $parsed['spec']['healthCheck'] = ServiceSpec::healthCheck(['path' => ServiceSpec::LIVENESS_PATH]);

        return $parsed;
    }

    /** @return array<string, true> service names taken in the environment */
    private function names(Environment $environment): array
    {
        $taken = [];
        foreach ($this->em->getRepository(Service::class)->findBy(['environment' => $environment]) as $service) {
            $taken[$service->getName()] = true;
        }

        return $taken;
    }

    /** A free service name `<base><suffix>` (`-2`, `-3` … when taken); the name is reserved in `$taken`. @param array<string, true> $taken */
    private function free(array &$taken, string $base, string $suffix): string
    {
        for ($n = 1; $n < 100; ++$n) {
            $tail = $suffix.($n > 1 ? '-'.$n : '');
            $candidate = rtrim(substr($base, 0, 41 - strlen($tail)), '-').$tail;
            if (!isset($taken[$candidate]) && preg_match(ServiceSpec::NAME_PATTERN, $candidate) === 1) {
                $taken[$candidate] = true;

                return $candidate;
            }
        }

        throw ProblemException::conflict('service.exists');
    }
}
