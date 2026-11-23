<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Snapshot;
use App\Nexusd\NexusdException;
use App\Tests\ApiTestCase;

final class ProjectFlowTest extends ApiTestCase
{
    public function testCreateProjectRunsProvisionJob(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->api('POST', '/projects', $user, ['name' => 'Bäckerei Müller']);

        self::assertSame(201, $this->statusCode());
        self::assertSame('p-baeckerei-mueller', $project['slug']);
        self::assertSame('ready', $project['status']); // sync transport ran the job
        self::assertSame('owner', $project['role']);
        self::assertArrayHasKey('p-baeckerei-mueller', $this->nexusd->cells);

        $jobs = $this->api('GET', '/jobs?projectId='.$project['id'], $user);
        self::assertSame('project.provision', $jobs[0]['type']);
        self::assertSame('succeeded', $jobs[0]['status']);
    }

    public function testFailedProvisioningMarksJobAndProject(): void
    {
        $this->nexusd->failures['cell.create'] = new NexusdException('op.invalid', 400);
        $user = $this->user('kunde@example.test');
        $project = $this->api('POST', '/projects', $user, ['name' => 'Broken']);

        self::assertSame('error', $this->api('GET', '/projects/'.$project['id'], $user)['status']);
        $job = $this->api('GET', '/jobs', $user)[0];
        self::assertSame('failed', $job['status']);
        self::assertSame('op.invalid', $job['error']['code']);
    }

    public function testValidationProblem(): void
    {
        $problem = $this->api('POST', '/projects', $this->user('kunde@example.test'), ['name' => 'x']);
        self::assertSame(422, $this->statusCode());
        self::assertSame('validation.failed', $problem['code']);
        self::assertSame('name', $problem['params']['field']);
    }

    public function testDeployCreatesPreDeploySnapshot(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->project('Shop', $user);
        $site = $this->api('POST', '/projects/'.$project->getId().'/sites', $user, ['name' => 'Web', 'runtime' => 'php']);
        self::assertSame(201, $this->statusCode());
        self::assertSame('https://web.shop.nexus.localhost', $site['url']);
        self::assertArrayHasKey('web.shop.nexus.localhost', $this->nexusd->routes);

        $job = $this->api('POST', '/sites/'.$site['id'].'/deployments', $user, ['ref' => 'main']);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status']);

        $deployments = $this->api('GET', '/sites/'.$site['id'].'/deployments', $user);
        self::assertSame('succeeded', $deployments[0]['status']);
        self::assertNotNull($deployments[0]['snapshotId']);
        self::assertSame('pre-deploy', $this->api('GET', '/projects/'.$project->getId().'/snapshots', $user)[0]['kind']);
        self::assertSame('online', $this->api('GET', '/sites/'.$site['id'], $user)['status']);
        self::assertSame('hello', $this->api('GET', '/sites/'.$site['id'].'/logs', $user)[0]['text']);
    }

    public function testRollbackReturnsToStateOfChosenDeployment(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->project('Shop', $user);
        $site = $this->api('POST', '/projects/'.$project->getId().'/sites', $user, ['name' => 'Web', 'runtime' => 'php']);
        $this->api('POST', '/sites/'.$site['id'].'/deployments', $user, ['ref' => 'a']);
        $this->api('POST', '/sites/'.$site['id'].'/deployments', $user, ['ref' => 'b']);
        [$b, $a] = $this->api('GET', '/sites/'.$site['id'].'/deployments', $user);

        $body = ['deploymentId' => $b['id'], 'confirm' => true];
        $this->api('POST', '/sites/'.$site['id'].'/rollback', $user, $body);
        self::assertSame(409, $this->statusCode()); // B is current

        $plan = $this->api('POST', '/sites/'.$site['id'].'/rollback', $user, ['deploymentId' => $a['id']]);
        self::assertSame($a['revision'], $plan['steps'][1]['params']['revision']);
        $this->api('POST', '/sites/'.$site['id'].'/rollback', $user, ['deploymentId' => $a['id'], 'confirm' => true]);
        self::assertSame(202, $this->statusCode());

        self::assertSame($this->em->find(Snapshot::class, $b['snapshotId'])->getNexusdId(), $this->nexusd->restored); // state right after A
        $site = $this->api('GET', '/sites/'.$site['id'], $user);
        self::assertSame($a['id'], $site['currentDeploymentId']);
        $statuses = array_column($this->api('GET', '/sites/'.$site['id'].'/deployments', $user), 'status', 'id');
        self::assertSame(['succeeded', 'rolled_back'], [$statuses[$a['id']], $statuses[$b['id']]]);
    }

    public function testRestoreIsPlannedThenConfirmed(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->project('Shop', $user);
        $this->api('POST', '/projects/'.$project->getId().'/snapshots', $user, ['label' => 'before']);
        self::assertSame(202, $this->statusCode());
        $snapshot = $this->api('GET', '/projects/'.$project->getId().'/snapshots', $user)[0];

        $plan = $this->api('POST', '/snapshots/'.$snapshot['id'].'/restore', $user);
        self::assertSame(200, $this->statusCode());
        self::assertSame('snapshot.restore', $plan['action']);
        self::assertTrue($plan['destructive']);
        self::assertSame(['plan.snapshot_before', 'plan.restore_project'], array_column($plan['steps'], 'key'));
        self::assertNotContains('snapshot.restore', $this->nexusd->log);

        $job = $this->api('POST', '/snapshots/'.$snapshot['id'].'/restore', $user, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status']);
        self::assertContains('snapshot.restore', $this->nexusd->log);
        $kinds = array_column($this->api('GET', '/projects/'.$project->getId().'/snapshots', $user), 'kind');
        self::assertContains('pre-restore', $kinds);
    }

    public function testDeleteProjectNeedsConfirmation(): void
    {
        $user = $this->user('kunde@example.test');
        $project = $this->project('Shop', $user);

        $plan = $this->api('DELETE', '/projects/'.$project->getId(), $user);
        self::assertSame(200, $this->statusCode());
        self::assertSame('plan.delete_project', $plan['steps'][0]['key']);
        self::assertArrayHasKey('p-shop', $this->nexusd->cells);

        $this->api('DELETE', '/projects/'.$project->getId(), $user, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertArrayNotHasKey('p-shop', $this->nexusd->cells);
        self::assertSame([], $this->api('GET', '/projects', $user));
    }
}
