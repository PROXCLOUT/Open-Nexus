<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\User;
use App\Security\Role;
use App\Service\DocumentRoot;
use App\Tests\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DocumentRootTest extends ApiTestCase
{
    private User $owner;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->environment = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxServices' => 3, 'maxDatabases' => 2]));
    }

    /** @return array<string, mixed> */
    private function site(string $runtime = 'static', ?string $root = null, string $name = 'web'): array
    {
        $website = ['runtime' => $runtime] + ($root === null ? [] : ['documentRoot' => $root]);
        $job = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => $name, 'kind' => 'website', 'website' => $website]);
        self::assertSame('succeeded', $job['status'], json_encode($job));

        return $this->api('GET', '/services/'.$job['resource']['id'], $this->owner);
    }

    /** @return array<string, list<string>> */
    public static function validRoots(): array
    {
        return ['empty' => ['', '.'], 'slash' => ['/', '.'], 'dot' => ['.', '.'], 'dot slash' => ['./', '.'], 'simple' => ['public', 'public'], 'trailing slash' => ['public/', 'public'], 'leading dot slash' => ['./web', 'web'], 'nested' => ['sites/my-site_1/public', 'sites/my-site_1/public'], 'ten levels' => ['a/b/c/d/e/f/g/h/i/j', 'a/b/c/d/e/f/g/h/i/j']];
    }

    #[DataProvider('validRoots')]
    public function testNormalization(string $raw, string $expected): void
    {
        self::assertSame($expected, DocumentRoot::normalize($raw));
    }

    /** @return array<string, list<string>> */
    public static function invalidRoots(): array
    {
        return ['absolute' => ['/public'], 'parent' => ['../x'], 'inner parent' => ['a/../b'], 'dot level' => ['a/./b'], 'double slash' => ['a//b'], 'blank' => ['a b'], 'backslash' => ['a\\b'], 'shell' => ['a;b'], 'placeholder' => ['{path}'], 'tilde' => ['~/x'], 'hidden' => ['.git'], 'eleven levels' => ['a/b/c/d/e/f/g/h/i/j/k'], 'too long' => [str_repeat('a', 256)]];
    }

    #[DataProvider('invalidRoots')]
    public function testInvalidRootsAreRefused(string $raw): void
    {
        $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'static', 'documentRoot' => $raw]]);
        self::assertSame(422, $this->statusCode(), $raw);
    }

    public function testCreationStoresTheNormalizedRootAndNexusdLearnsIt(): void
    {
        $service = $this->site('php', 'public/');
        self::assertSame('public', $service['website']['documentRoot']);
        self::assertSame('public', $this->nexusd->callsOf('workload.deploy')[0]['documentRoot']);

        $default = $this->site('static', '/', 'web2');
        self::assertSame('.', $default['website']['documentRoot']);
    }

    public function testPlanThenConfirmChangesTheRootWithoutRedeploy(): void
    {
        $service = $this->site('php');
        $deploys = count($this->nexusd->callsOf('workload.deploy'));

        $plan = $this->api('PUT', "/services/{$service['id']}/document-root", $this->owner, ['documentRoot' => 'public']);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['service.document_root', '.', 'public'], [$plan['action'], $plan['current'], $plan['documentRoot']]);
        self::assertContains('plan.document_root_apply', array_column($plan['steps'], 'key'));
        self::assertSame('.', $this->api('GET', "/services/{$service['id']}", $this->owner)['website']['documentRoot'], 'the plan changes nothing');
        self::assertSame([], $this->nexusd->callsOf('workload.restart'));

        $job = $this->api('PUT', "/services/{$service['id']}/document-root", $this->owner, ['documentRoot' => 'public', 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('service.document_root', $job['type']);
        self::assertSame('public', $this->api('GET', "/services/{$service['id']}", $this->owner)['website']['documentRoot']);
        $restart = $this->nexusd->callsOf('workload.restart');
        self::assertCount(1, $restart);
        self::assertSame('public', $restart[0]['documentRoot']);
        self::assertCount($deploys, $this->nexusd->callsOf('workload.deploy'), 'no new deployment');

        // the same value again, and back to www
        $this->api('PUT', "/services/{$service['id']}/document-root", $this->owner, ['documentRoot' => 'public/']);
        $this->assertProblem(409, 'document_root.no_change');
        $job = $this->api('PUT', "/services/{$service['id']}/document-root", $this->owner, ['documentRoot' => '.', 'confirm' => true]);
        self::assertSame('succeeded', $job['status']);
        self::assertSame('.', $this->api('GET', "/services/{$service['id']}", $this->owner)['website']['documentRoot']);
    }

    public function testInvalidValuesAreRefusedByTheEndpointAndPatchCannotChangeIt(): void
    {
        $service = $this->site('static');
        foreach (['../x', '/etc', 'a//b'] as $bad) {
            $this->api('PUT', "/services/{$service['id']}/document-root", $this->owner, ['documentRoot' => $bad, 'confirm' => true]);
            self::assertSame(422, $this->statusCode(), $bad);
        }
        $this->api('PUT', "/services/{$service['id']}/document-root", $this->owner, ['documentRoot' => 'public', 'other' => 1]);
        self::assertSame(422, $this->statusCode());
        self::assertSame([], $this->nexusd->callsOf('workload.restart'));

        $this->api('PATCH', "/services/{$service['id']}", $this->owner, ['website' => ['runtime' => 'static', 'documentRoot' => 'public']]);
        self::assertSame(422, $this->statusCode());
        $this->api('PATCH', "/services/{$service['id']}", $this->owner, ['website' => ['runtime' => 'static', 'documentRoot' => '/']]);
        self::assertSame(200, $this->statusCode(), 'the unchanged value (legacy "/") is fine');
    }

    public function testOnlyWebsitesAndOnlyWhoManagesTheService(): void
    {
        $db = $this->api('POST', "/environments/{$this->environment->getId()}/services", $this->owner, ['name' => 'main-db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']]);
        $this->api('PUT', '/services/'.$db['resource']['id'].'/document-root', $this->owner, ['documentRoot' => 'public']);
        $this->assertProblem(409, 'service.kind_invalid');

        $service = $this->site('static');
        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->environment->getSubscription(), Role::Readonly);
        $this->api('PUT', "/services/{$service['id']}/document-root", $reader, ['documentRoot' => 'public', 'confirm' => true]);
        self::assertSame(403, $this->statusCode());
        $stranger = $this->user('stranger@example.test');
        $this->api('PUT', "/services/{$service['id']}/document-root", $stranger, ['documentRoot' => 'public', 'confirm' => true]);
        self::assertContains($this->statusCode(), [403, 404]);
        self::assertSame([], $this->nexusd->callsOf('workload.restart'));
    }
}
