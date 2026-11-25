<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\Project;
use App\Entity\User;
use App\Tests\ApiTestCase;

/** Resources of a deleted environment or project (waiting for purge) do not count against the limits; the usage shows them separately. */
final class PendingDeletionLimitsTest extends ApiTestCase
{
    private User $owner;
    private Environment $production;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->production = $this->environment($this->customer('Demo', $this->owner), 'demo', $this->plan('P', limits: ['maxProjects' => 1, 'maxEnvironmentsPerProject' => 1, 'maxServices' => 1, 'maxDatabases' => 1]));
        $this->project = $this->production->getProject();
    }

    /** @return array<string, mixed> */
    private function create(string $environmentId, array $body): array
    {
        return $this->api('POST', "/environments/{$environmentId}/services", $this->owner, $body);
    }

    private function preview(string $name): string
    {
        $job = $this->api('POST', "/projects/{$this->project->getId()}/environments", $this->owner, ['kind' => 'preview', 'name' => $name, 'copyData' => false, 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));

        return $job['resource']['id'];
    }

    public function testServicesDatabasesAndEnvironmentsOfADeletedEnvironmentDoNotBlockNewOnes(): void
    {
        $env = $this->preview('feature');
        $web = ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']];
        $db = ['name' => 'db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16']];
        self::assertSame('succeeded', $this->create($env, $web)['status']);
        self::assertSame('succeeded', $this->create($env, $db)['status']);

        // full: every further resource is refused
        $this->create($this->production->getId(), $web);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame('maxServices', $this->lastProblem()['params']['limit']);
        $this->create($this->production->getId(), $db);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame('maxDatabases', $this->lastProblem()['params']['limit']);
        $this->api('POST', "/projects/{$this->project->getId()}/environments", $this->owner, ['kind' => 'preview', 'name' => 'second', 'copyData' => false, 'confirm' => true]);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame('maxEnvironmentsPerProject', $this->lastProblem()['params']['limit']);
        $before = $this->api('GET', "/projects/{$this->project->getId()}", $this->owner)['usage'];
        self::assertSame([1, 1, 2], [$before['services'], $before['databases'], $before['environments']]);

        $this->api('DELETE', "/environments/{$env}", $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('pending_deletion', $this->api('GET', "/environments/{$env}", $this->owner)['status']);

        // the usage shows them separately
        foreach (["/projects/{$this->project->getId()}", "/subscriptions/{$this->project->getSubscription()->getId()}"] as $path) {
            $usage = $this->api('GET', $path, $this->owner)['usage'];
            self::assertSame([0, 0, 1], [$usage['services'], $usage['databases'], $usage['environments']], $path);
            self::assertSame(['services' => 1, 'domains' => 0, 'databases' => 1, 'temporaryAddresses' => 0, 'environments' => 1], array_diff_key($usage['pendingDeletion'], ['projects' => 1]), $path);
        }
        self::assertSame(1, $this->api('GET', "/environments/{$env}", $this->owner)['usage']['pendingDeletion']['services']);

        // room again
        self::assertSame('succeeded', $this->create($this->production->getId(), $web)['status']);
        self::assertSame('succeeded', $this->create($this->production->getId(), $db)['status']);
        $this->preview('second');
        self::assertSame(202, $this->statusCode());

        // and the limits still hold for live resources
        $this->create($this->production->getId(), ['name' => 'web2'] + $web);
        $this->assertProblem(409, 'limit.exceeded');
    }

    public function testAnUndeletedEnvironmentCountsAgain(): void
    {
        $env = $this->preview('feature');
        $this->create($env, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php']]);
        $this->api('DELETE', "/environments/{$env}", $this->owner, ['confirm' => true]);
        self::assertSame(0, $this->api('GET', "/projects/{$this->project->getId()}", $this->owner)['usage']['services']);
        $this->api('POST', "/environments/{$env}/undelete", $this->owner);
        self::assertSame(200, $this->statusCode());
        self::assertSame(1, $this->api('GET', "/projects/{$this->project->getId()}", $this->owner)['usage']['services']);
    }

    public function testAProjectWaitingForPurgeDoesNotBlockANewProject(): void
    {
        $path = "/subscriptions/{$this->project->getSubscription()->getId()}/projects";
        $this->api('POST', $path, $this->owner, ['name' => 'Second']);
        $this->assertProblem(409, 'limit.exceeded');
        self::assertSame('maxProjects', $this->lastProblem()['params']['limit']);

        $this->api('DELETE', '/projects/'.$this->project->getId(), $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        $usage = $this->api('GET', "/subscriptions/{$this->project->getSubscription()->getId()}", $this->owner)['usage'];
        self::assertSame([0, 0, 1, 1], [$usage['projects'], $usage['environments'], $usage['pendingDeletion']['projects'], $usage['pendingDeletion']['environments']]);

        $job = $this->api('POST', $path, $this->owner, ['name' => 'Second']);
        self::assertSame(202, $this->statusCode(), json_encode($job));
    }
}
