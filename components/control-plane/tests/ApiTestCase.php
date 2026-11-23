<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Membership;
use App\Entity\Project;
use App\Entity\User;
use App\Security\Role;
use App\Security\UserFactory;
use App\Tests\Support\FakeNexusd;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

abstract class ApiTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected EntityManagerInterface $em;
    protected FakeNexusd $nexusd;
    protected string $feedDir;
    private \OpenSSLAsymmetricKey $feedKey;

    protected function setUp(): void
    {
        $this->useSignedFeed();
        $this->client = static::createClient();
        $this->client->disableReboot(); // keep the in-memory fake and the entity manager across requests
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->nexusd = $container->get(FakeNexusd::class);
        $container->get('cache.rate_limiter')->clear(); // filesystem pool: do not leak attempts between tests

        $tool = new SchemaTool($this->em);
        $tool->dropSchema($metadata = $this->em->getMetadataFactory()->getAllMetadata());
        $tool->createSchema($metadata);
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
        foreach (['NEXUS_UPDATE_FEED' => $this->feedDir, 'NEXUS_UPDATE_PUBKEY' => openssl_pkey_get_details($this->feedKey)['key']] as $name => $value) {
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

    protected function user(string $email, bool $operator = false, string $locale = 'de'): User
    {
        return static::getContainer()->get(UserFactory::class)->create($email, $email, 'pw', $locale, $operator);
    }

    protected function project(string $name, User $owner, Role $role = Role::Owner): Project
    {
        $project = new Project($name, 'p-'.strtolower($name));
        $this->em->persist($project);
        $this->em->persist(new Membership($owner, $project, $role));
        $this->em->flush();
        $this->nexusd->call('cell.create', ['name' => $project->getSlug(), 'isolation' => 'standard', 'limits' => []]);
        $project->setStatus('ready');
        $this->em->flush();

        return $project;
    }

    /** @return array<string, mixed> decoded JSON */
    protected function api(string $method, string $path, ?User $as = null, array $body = [], array $headers = []): array
    {
        $server = $headers;
        if ($as !== null) {
            $login = $this->rawApi('POST', '/auth/login', ['email' => $as->getEmail(), 'password' => 'pw']);
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$login['token'];
        }

        return $this->rawApi($method, $path, $body, $server);
    }

    private function rawApi(string $method, string $path, array $body = [], array $server = []): array
    {
        $this->client->request($method, '/api/v1'.$path, server: $server + ['CONTENT_TYPE' => 'application/json'], content: $body === [] ? '' : json_encode($body));

        return json_decode($this->client->getResponse()->getContent() ?: '[]', true);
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
}
