<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Customer;
use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\Isolation;
use App\Entity\Membership;
use App\Entity\Node;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Node\Nodes;
use App\Security\Role;
use App\Security\UserFactory;
use App\Tests\Support\FakeFleet;
use App\Tests\Support\FakeNexusd;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

abstract class ApiTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected EntityManagerInterface $em;
    protected FakeFleet $fleet;
    /** The nexusd of the local node */
    protected FakeNexusd $nexusd;
    protected Node $local;
    protected string $feedDir;
    /** `api()` sends a fresh `X-Nexus-Reauth` with every change; tests of the re-authentication itself switch it off */
    protected bool $autoReauth = true;
    /** `api()` gives every confirmed change of an operator a `reason` (policy `settings.deletion.requireReason`, default on); tests of that policy switch it off */
    protected bool $autoReason = true;
    private \OpenSSLAsymmetricKey $feedKey;

    protected function setUp(): void
    {
        $this->useSignedFeed();
        $this->client = static::createClient();
        $this->client->disableReboot(); // keep the in-memory fakes and the entity manager across requests
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->fleet = $container->get(FakeFleet::class);
        $container->get('cache.rate_limiter')->clear(); // filesystem pool: do not leak attempts between tests

        $tool = new SchemaTool($this->em);
        $tool->dropSchema($metadata = $this->em->getMetadataFactory()->getAllMetadata());
        $tool->createSchema($metadata);

        $this->local = $container->get(Nodes::class)->local();
        $this->nexusd = $this->fleet->at($this->local->getEndpoint());
    }

    /** Points the update checker at a fresh feed signed with a throw-away key (the dev fixtures age out). */
    private function useSignedFeed(): void
    {
        $this->feedKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
        $this->feedDir = sys_get_temp_dir().'/nexus-feed-'.bin2hex(random_bytes(4));
        mkdir($this->feedDir);
        foreach (['stable', 'candidate', 'edge'] as $channel) {
            $this->writeFeed($channel);
        }
        $this->writeVulnerabilityFeed();
        // The control plane's own signing identity (handed to joining nodes)
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]), $pem);
        file_put_contents($this->feedDir.'/nexusd.key', $pem);
        foreach (['NEXUS_UPDATE_FEED' => $this->feedDir, 'NEXUS_UPDATE_PUBKEY' => openssl_pkey_get_details($this->feedKey)['key'], 'NEXUSD_KEY' => $this->feedDir.'/nexusd.key'] as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv($name.'='.$value);
        }
    }

    /** @param array<string, mixed> $override fields replacing those of the dev fixture, e.g. generatedAt */
    protected function writeFeed(string $channel, array $override = []): void
    {
        $feed = json_decode(file_get_contents(dirname(__DIR__)."/fixtures/update-feed/{$channel}.json"), true);
        $json = json_encode($override + ['generatedAt' => gmdate('Y-m-d\TH:i:s\Z')] + $feed);
        openssl_sign($json, $signature, $this->feedKey, 0);
        file_put_contents("{$this->feedDir}/{$channel}.json", $json);
        file_put_contents("{$this->feedDir}/{$channel}.json.sig", base64_encode($signature));
    }

    /** The signed vulnerability feed (fixture, OSV format); `$override` replaces top-level fields, e.g. `vulnerabilities` */
    protected function writeVulnerabilityFeed(array $override = []): void
    {
        $feed = json_decode(file_get_contents(dirname(__DIR__).'/fixtures/vulnerability-feed/vulnerabilities.json'), true);
        $json = json_encode($override + ['generatedAt' => gmdate('Y-m-d\TH:i:s\Z')] + $feed);
        openssl_sign($json, $signature, $this->feedKey, 0);
        file_put_contents($this->feedDir.'/vulnerabilities.json', $json);
        file_put_contents($this->feedDir.'/vulnerabilities.json.sig', base64_encode($signature));
    }

    /** `$operatorRole`: a built-in operator role (ADR-0021); `support` keeps customer content behind a support grant */
    protected function user(string $email, bool $operator = false, string $locale = 'de', string $operatorRole = 'administrator'): User
    {
        $user = static::getContainer()->get(UserFactory::class)->create($email, $email, 'pw', $locale, $operator);
        if ($operator && $operatorRole !== 'administrator') {
            foreach ($user->getMemberships() as $m) {
                $m->setOperatorRole($operatorRole);
            }
            $this->em->flush();
        }

        return $user;
    }

    /** An operator on a custom role of an earlier version (custom roles cannot be created through the API any more; HP-10): frozen legacy data */
    protected function legacyOperator(string $email, array $capabilities, string $roleName = 'Legacy'): User
    {
        $user = $this->user($email, operator: true);
        $role = new \App\Entity\OperatorRole($roleName.' '.$email, null, $capabilities);
        $this->em->persist($role);
        foreach ($user->getMemberships() as $m) {
            $m->setOperatorRole('custom', $role);
        }
        $this->em->flush();

        return $user;
    }

    /** The operator keeps customer content behind a support grant (role `support`, ADR-0021) */
    protected function asSupport(User $operator): void
    {
        foreach ($operator->getMemberships() as $m) {
            $m->setOperatorRole('support');
        }
        $this->em->flush();
    }

    protected function plan(string $name = 'Starter', bool $selfService = false, array $limits = []): ServicePlan
    {
        $plan = new ServicePlan($name, $limits + ['cpu' => 1.0, 'memoryMB' => 1024, 'diskGB' => 10, 'maxServices' => 3, 'maxDomains' => 3, 'maxDatabases' => 1, 'backupRetentionDays' => 14, 'maxProjects' => 3, 'maxEnvironmentsPerProject' => 2, 'buildCpu' => 1.0, 'buildMemoryMB' => 1024, 'buildDiskGB' => 5, 'buildTimeoutMinutes' => 10], Isolation::Standard, $selfService);
        $this->em->persist($plan);
        $this->em->flush();

        return $plan;
    }

    protected function customer(string $name, ?User $owner = null, Role $role = Role::Owner): Customer
    {
        $customer = new Customer($name, 'company', strtolower(str_replace(' ', '', $name)).'@example.test');
        $this->em->persist($customer);
        $owner === null || $this->em->persist(new Membership($this->managed($owner), $role, $customer));
        $this->em->flush();

        return $customer;
    }

    /** An active subscription (a subscription has no cell) */
    protected function subscription(Customer $customer, string $name, ?ServicePlan $plan = null): Subscription
    {
        $subscription = new Subscription($this->managed($customer), $this->managed($plan ?? $this->plan('Plan '.$name)), $name);
        $subscription->setStatus('active');
        $this->em->persist($subscription);
        $this->em->flush();

        return $subscription;
    }

    /** An active project on the node whose production environment is active and has its cell */
    protected function project(Subscription $subscription, string $slug, ?Node $node = null): Project
    {
        $project = new Project($this->managed($subscription), $this->managed($node ?? $this->local), $slug, $slug);
        $project->setStatus('active');
        $this->em->persist($project);
        $this->em->persist($production = new Environment($project, 'production', 'production'));
        $production->setStatus('active');
        $this->em->flush();
        $this->createCell($production);

        return $project;
    }

    /** The production environment of a project */
    protected function production(Project $project): Environment
    {
        return $this->em->getRepository(Environment::class)->findOneBy(['project' => $this->managed($project), 'kind' => 'production']);
    }

    /** Subscription, project and production environment (cell present) in one go: the usual start of a test */
    protected function environment(Customer $customer, string $slug, ?ServicePlan $plan = null, ?Node $node = null): Environment
    {
        return $this->production($this->project($this->subscription($customer, $slug, $plan), $slug, $node));
    }

    protected function createCell(Environment $environment): void
    {
        $this->fleet->for($environment->getProject()->getNode())->call('cell.create', ['name' => $environment->cellId(), 'isolation' => 'standard', 'limits' => $environment->cellLimits()]);
    }

    /** Requests clear the entity manager: re-attach an entity a test still holds. */
    protected function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }

    protected function member(User $user, Subscription $subscription, Role $role): void
    {
        $this->em->persist(new Membership($this->managed($user), $role, null, $this->managed($subscription)));
        $this->em->flush();
    }

    /**
     * The `approval` of a confirmed `x-approval` operation, as the browser sends it: the assertion of a registered passkey over the challenge of
     * `POST /auth/approval-challenge` for exactly this operation and target. The fake nexusd only wants it present; the real one verifies it.
     *
     * @param string $op     nexusd operation (`cell.purge`, `snapshot.delete`, `node.decommission`)
     * @param array{type: string, id: string} $target
     */
    protected function approval(User $as, string $op, array $target): array
    {
        return ['approval' => $this->authenticator($as)->approve($this, $as, $op, $target)];
    }

    /** One software passkey per user (a test authenticator): registered on first use */
    protected function authenticator(User $user, int $alg = \App\Auth\WebAuthn::ES256): Support\TestAuthenticator
    {
        return $this->authenticators[$user->getEmail()] ??= Support\TestAuthenticator::register($this, $user, $alg);
    }

    /** @var array<string, Support\TestAuthenticator> */
    private array $authenticators = [];

    /** Sends a request with a given bearer token (impersonation, personal tokens, sessions) @return array<string, mixed> */
    public function apiWithToken(string $method, string $path, string $token, array $body = [], array $headers = []): array
    {
        return $this->rawApi($method, $path, $body, $headers + ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    public function webauthn(): \App\Auth\WebAuthn
    {
        return static::getContainer()->get(\App\Auth\WebAuthn::class);
    }

    /** Signs in and returns the bearer token */
    public function login(User $user, string $password = 'pw'): string
    {
        $login = $this->rawApi('POST', '/auth/login', ['email' => $user->getEmail(), 'password' => $password]);
        if (($login['mfaRequired'] ?? false) === true) { // a user with a registered test passkey answers the second step with it
            $key = $this->authenticators[$user->getEmail()] ?? null;
            $key !== null && isset($login['passkeyOptions']) || throw new \LogicException('MFA required, but the user has no test passkey: use the token of the MFA step');
            $login = $this->rawApi('POST', '/auth/mfa/verify', ['challengeId' => $login['challengeId'], 'method' => 'passkey', 'optionsId' => $login['passkeyOptions']['optionsId'], 'credential' => $key->assertion($login['passkeyOptions']['publicKey']['challenge'])]);
        }

        return $login['token'] ?? '';
    }

    /** `X-Nexus-Reauth` for a session token */
    public function reauthHeader(string $token, string $password = 'pw'): array
    {
        return ['HTTP_X_NEXUS_REAUTH' => $this->apiWithToken('POST', '/auth/reauth', $token, ['method' => 'password', 'password' => $password])['reauthToken'] ?? ''];
    }

    /** @return array<string, mixed> decoded JSON */
    public function api(string $method, string $path, ?User $as = null, array $body = [], array $headers = []): array
    {
        $server = $headers;
        // only destructive operator confirmations carry a reason (deletion policy); other strict bodies refuse unknown fields
        $destructive = $method === 'DELETE' || preg_match('#/(purge|purge-now|reset|delete)(\?|$)#', $path) === 1;
        if ($as !== null && $this->autoReason && $destructive && $as->isOperator() && ($body['confirm'] ?? false) === true && !isset($body['reason'])) {
            $body['reason'] = 'Test run';
        }
        if ($as === null) {
            // anonymous means no credentials at all: the session cookie an earlier login() left in the client's jar would
            // turn an anonymous write into 403 auth.csrf_failed (HP-04) instead of 401; SessionCookieTest tests cookies itself
            $this->client->getCookieJar()->clear();
        } else {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$this->login($as);
            if ($this->autoReauth && $method !== 'GET' && !isset($headers['HTTP_X_NEXUS_REAUTH'])) { // changes of consequence need a fresh proof of the person (x-reauth)
                $server += $this->reauthHeader(substr($server['HTTP_AUTHORIZATION'], 7));
            }
        }

        return $this->rawApi($method, $path, $body, $server);
    }

    public function rawApi(string $method, string $path, array $body = [], array $server = []): array
    {
        $this->client->request($method, (str_starts_with($path, '/ai/v1/') ? '' : '/api/v1').$path, server: $server + ['CONTENT_TYPE' => 'application/json'], content: $body === [] ? '' : json_encode($body));

        return json_decode($this->client->getResponse()->getContent() ?: '[]', true);
    }

    /** @return list<array<string, mixed>> the `items` of a list endpoint */
    protected function items(string $path, ?User $as = null): array
    {
        return $this->api('GET', $path, $as)['items'] ?? [];
    }

    /** @return array<string, mixed> problem+json of the last response */
    protected function lastProblem(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true);
    }

    protected function statusCode(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    /** Asserts the status code and, for errors, the problem code of the last response. */
    protected function assertProblem(int $status, string $code, string $message = ''): void
    {
        $data = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame($status, $this->statusCode(), $message.' '.json_encode($data));
        self::assertSame($code, $data['code'] ?? null, $message);
    }
}
