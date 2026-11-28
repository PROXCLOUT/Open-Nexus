<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\AuditEvent;
use App\Entity\Backup;
use App\Entity\CronJob;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\EnvironmentVar;
use App\Entity\Service;
use App\Entity\SshUser;
use App\Entity\StoreCharge;
use App\Entity\User;
use App\Security\Role;

/**
 * "Umgebung zurücksetzen" and deleting the production environment: plan then confirm, snapshot first, what goes and what stays, store charges,
 * audit for the customer, job log, authorization (404 for strangers, 403 below owner), successor promotion and the refusal for the only environment.
 */
final class EnvironmentResetTest extends HostingTestCase
{
    private function env(): string
    {
        return '/environments/'.$this->environment->getId();
    }

    /** Website, database, a script-template service with a store charge, a cron job, an SSH user, a domain on the website, a shared variable and a file. */
    private function populate(): void
    {
        $site = $this->api('POST', $this->env().'/services', $this->owner, ['name' => 'web', 'kind' => 'website', 'website' => ['runtime' => 'php'], 'confirm' => true]);
        self::assertSame('succeeded', $site['status'], json_encode($site));
        $db = $this->api('POST', $this->env().'/services', $this->owner, ['name' => 'main-db', 'kind' => 'database', 'database' => ['engine' => 'postgres', 'version' => '16'], 'confirm' => true]);
        self::assertSame('succeeded', $db['status'], json_encode($db));
        $kiwi = new Service($this->managed($this->environment), 'kiwi', 'catalog', ['catalogId' => 'local.kiwi', 'version' => '1.0.0', 'inputs' => []]);
        $kiwi->setStatus('online');
        $this->em->persist($kiwi);
        $this->em->persist(new StoreCharge($this->subscription->customerId(), $this->subscription->getId(), 'local.kiwi', 'KIWI', 'service', 1900, 'eur', 'monthly'));
        $this->em->flush();
        $charge = $this->em->getRepository(StoreCharge::class)->findOneBy([]);
        $charge->subjectId = $kiwi->getId();
        $this->em->flush();

        $cron = $this->api('POST', $this->env().'/cron-jobs', $this->owner, ['name' => 'Nightly', 'schedule' => '0 3 * * 1', 'command' => 'true']);
        self::assertSame(201, $this->statusCode(), json_encode($cron));
        $this->em->persist(new SshUser($this->managed($this->environment), 'deploy', [], false));
        $this->em->persist(new EnvironmentVar($this->managed($this->environment), 'APP_ENV', 'prod', false));
        $this->em->flush();
        $login = 'deploy@'.\App\Hosting\Ssh\SshGateway::slug($this->environment);
        $this->nexusd->hosting->sshUsers[$this->environment->cellId().'/'.$login] = ['login' => $login];
        $domain = $this->api('POST', $this->env().'/domains', $this->owner, ['hostname' => 'shop.example.com', 'serviceId' => $site['resource']['id']]);
        self::assertSame(201, $this->statusCode(), json_encode($domain));
        $this->nexusd->hosting->put($this->environment->cellId(), null, '/notes.txt', 'keep me?');
    }

    private function jobOf(array $job): array
    {
        return $this->api('GET', '/jobs/'.$job['id'], $this->owner);
    }

    public function testResetRemovesServicesReleasesChargesTakesASnapshotAndKeepsEnvironmentCellAndDomains(): void
    {
        $this->populate();
        $cell = $this->environment->cellId();
        $plan = $this->api('POST', $this->env().'/reset', $this->owner, []);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.reset_services', 'plan.reset_snapshot_first', 'plan.reset_variables_kept', 'plan.reset_files_kept', 'plan.reset_domains_detached', 'plan.reset_charges_released', 'plan.reset_keeps', 'plan.reset_restore_how'], array_column($plan['steps'], 'key'));
        self::assertTrue($plan['destructive']);
        self::assertSame(['services' => 3, 'databases' => 1, 'cron' => 1, 'sshUsers' => 1], array_intersect_key($plan['steps'][0]['params'], array_flip(['services', 'databases', 'cron', 'sshUsers'])));
        self::assertCount(3, $this->em->getRepository(Service::class)->findBy(['environment' => $this->environment]), 'a plan changes nothing');

        $snapshots = $this->nexusd->count('snapshot.create');
        $job = $this->api('POST', $this->env().'/reset', $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $this->em->clear();

        self::assertSame(0, $this->em->getRepository(Service::class)->count(['environment' => $this->environment->getId()]));
        self::assertSame(0, $this->em->getRepository(CronJob::class)->count(['environment' => $this->environment->getId()]));
        self::assertSame(0, $this->em->getRepository(SshUser::class)->count(['environment' => $this->environment->getId()]));
        self::assertSame([], $this->nexusd->hosting->cron[$cell]);
        self::assertSame([], $this->nexusd->hosting->sshUsers);
        self::assertSame('released', $this->em->getRepository(StoreCharge::class)->findOneBy([])->status);
        self::assertSame($snapshots + 1, $this->nexusd->count('snapshot.create'), 'one snapshot of the cell, taken first');
        self::assertLessThan(array_search('workload.delete', $this->nexusd->log, true), array_search('snapshot.create', array_reverse($this->nexusd->log, true), true) ?: PHP_INT_MAX, 'the snapshot comes before the first deletion');
        $backup = $this->em->getRepository(Backup::class)->findOneBy(['label' => 'reset: production']);
        self::assertNotNull($backup);
        self::assertTrue($backup->isReady());

        // stays: environment, cell, domain record (without a target), shared variable, files, the backup
        $env = $this->api('GET', $this->env(), $this->owner);
        self::assertSame('active', $env['status']);
        self::assertArrayHasKey($cell, $this->nexusd->cells);
        $domain = $this->em->getRepository(Domain::class)->findOneBy(['hostname' => 'shop.example.com']);
        self::assertNotNull($domain);
        self::assertNull($domain->getService());
        self::assertSame(1, $this->em->getRepository(EnvironmentVar::class)->count(['environment' => $this->environment->getId()]));
        self::assertArrayHasKey('/notes.txt', $this->nexusd->hosting->files[$cell]['-']);

        // the job log lists the steps, the customer sees the audit event
        $log = $this->api('GET', '/jobs/'.$job['id'].'/log', $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($log));
        $steps = array_column($log['entries'], 'step');
        self::assertContains('snapshot', $steps);
        self::assertContains('service:main-db', $steps);
        self::assertContains('service:web', $steps);
        self::assertContains('service:kiwi', $steps);
        self::assertSame(['kept'], [array_values(array_filter($log['entries'], static fn (array $e) => $e['step'] === 'files'))[0]['detail']]);
        $seen = array_values(array_filter($this->items("/subscriptions/{$this->subscription->getId()}/audit?action=environment.reset", $this->owner), static fn (array $e) => $e['action'] === 'environment.reset'));
        self::assertCount(1, $seen, 'the customer sees the reset');
        self::assertSame($this->owner->getId(), $seen[0]['actor']['id']);
        self::assertSame(['kiwi', 'web', 'main-db'], array_column($this->api('GET', '/jobs/'.$job['id'], $this->owner)['result']['removed'], 'name'), 'the job result names what was removed, databases last');
    }

    public function testResetCanAlsoDeleteTheSharedVariablesAndTheFiles(): void
    {
        $this->populate();
        $cell = $this->environment->cellId();
        $this->nexusd->hosting->put($cell, null, '/sub', '', 'dir');
        $this->nexusd->hosting->put($cell, null, '/sub/inner.txt', 'x');
        $plan = $this->api('POST', $this->env().'/reset', $this->owner, ['deleteVariables' => true, 'wipeFiles' => true]);
        self::assertContains('plan.reset_variables_deleted', array_column($plan['steps'], 'key'));
        self::assertContains('plan.reset_files_wiped', array_column($plan['steps'], 'key'));

        $job = $this->api('POST', $this->env().'/reset', $this->owner, ['deleteVariables' => true, 'wipeFiles' => true, 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(EnvironmentVar::class)->count(['environment' => $this->environment->getId()]));
        self::assertSame([], $this->nexusd->hosting->files[$cell]['-']);
        self::assertContains('files.delete', $this->nexusd->log);
        self::assertSame('active', $this->api('GET', $this->env(), $this->owner)['status']);
    }

    public function testResetAlsoWorksForTheProductionEnvironmentOfAnEmptyProject(): void
    {
        $job = $this->api('POST', $this->env().'/reset', $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame('production', $this->api('GET', $this->env(), $this->owner)['kind']);
    }

    public function testResetIsOnlyForTheOwnerAndNotForStrangersOrLowerRoles(): void
    {
        $dev = $this->user('dev@example.test');
        $this->member($dev, $this->subscription, Role::Developer);
        $admin = $this->user('admin-member@example.test');
        $this->member($admin, $this->subscription, Role::Admin);

        $this->api('POST', $this->env().'/reset', $this->other, ['confirm' => true]);
        self::assertSame(404, $this->statusCode(), 'a foreign customer cannot even see it');
        $this->api('POST', $this->env().'/reset', $dev, ['confirm' => true]);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', $this->env().'/reset', null, ['confirm' => true]);
        self::assertSame(401, $this->statusCode());
        $this->api('POST', $this->env().'/reset', $admin, []);
        self::assertSame(403, $this->statusCode(), 'same rule as deleting the project: owner and operator administrators only');
        $job = $this->api('POST', $this->env().'/reset', $this->owner, ['confirm' => true]);
        self::assertSame('succeeded', $job['status']);
    }

    public function testResetIsRefusedWhileTheEnvironmentIsNotActive(): void
    {
        $this->api('POST', '/projects/'.$this->environment->projectId().'/environments', $this->owner, ['name' => 'Staging', 'kind' => 'staging', 'confirm' => true]);
        $staging = $this->em->getRepository(Environment::class)->findOneBy(['name' => 'Staging']);
        $this->api('DELETE', '/environments/'.$staging->getId(), $this->owner, ['confirm' => true]);
        $this->api('POST', '/environments/'.$staging->getId().'/reset', $this->owner, ['confirm' => true]);
        $this->assertProblem(409, 'environment.not_ready');
    }

    public function testDeletingProductionPromotesTheChosenSuccessorFirst(): void
    {
        $job = $this->api('POST', '/projects/'.$this->environment->projectId().'/environments', $this->owner, ['name' => 'Staging', 'kind' => 'staging', 'confirm' => true]);
        self::assertSame('succeeded', $this->api('GET', '/jobs/'.$job['id'], $this->owner)['status'], json_encode($job));
        $staging = $this->api('GET', '/environments/'.$job['resource']['id'], $this->owner);

        $this->api('DELETE', $this->env(), $this->owner, ['confirm' => true]);
        $this->assertProblem(422, 'validation.failed'); // the successor is mandatory
        $this->api('DELETE', $this->env(), $this->owner, ['successorId' => $this->environment->getId(), 'confirm' => true]);
        $this->assertProblem(422, 'validation.failed'); // the production itself is no successor
        $this->api('DELETE', $this->env(), $this->other, ['successorId' => $staging['id'], 'confirm' => true]);
        self::assertSame(404, $this->statusCode());
        $dev = $this->user('dev@example.test');
        $this->member($dev, $this->subscription, Role::Developer);
        $this->api('DELETE', $this->env(), $dev, ['successorId' => $staging['id'], 'confirm' => true]);
        self::assertSame(403, $this->statusCode(), 'production needs project.delete');

        $plan = $this->api('DELETE', $this->env(), $this->owner, ['successorId' => $staging['id']]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.promote_successor', 'plan.production_domains_not_moved', 'plan.delete_environment', 'plan.mark_deleted'], array_column($plan['steps'], 'key'));
        self::assertSame('production', $this->api('GET', $this->env(), $this->owner)['kind'], 'a plan changes nothing');

        $done = $this->api('DELETE', $this->env(), $this->owner, ['successorId' => $staging['id'], 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($done));
        self::assertSame('succeeded', $done['status'], json_encode($done));
        $this->em->clear();

        $new = $this->api('GET', '/environments/'.$staging['id'], $this->owner);
        self::assertSame(['production', 'active'], [$new['kind'], $new['status']]);
        $old = $this->api('GET', $this->env(), $this->owner);
        self::assertSame(['staging', 'pending_deletion'], [$old['kind'], $old['status']]);
        self::assertNotNull($old['purgeAfter']);
        self::assertSame('pending_deletion', $this->nexusd->cells[$this->environment->cellId()]['state']);
        self::assertSame('active', $this->api('GET', '/projects/'.$this->environment->projectId(), $this->owner)['status']);
        self::assertContains('environment.production_changed', array_map(static fn (AuditEvent $e) => $e->toArray()['action'] ?? '', $this->em->getRepository(AuditEvent::class)->findAll()));
        $steps = array_column($this->api('GET', '/jobs/'.$done['id'].'/log', $this->owner)['entries'], 'step');
        self::assertSame(['promote', 'mark_deleted', 'limits'], $steps);

        // an administrator may purge the old production right away (it is a normal environment from now on); the owner may bring it back
        $admin = $this->user('admin@example.test', operator: true);
        $body = ['reason' => 'Kunde hat Löschung verlangt', 'confirmName' => 'production', 'confirm' => true];
        $this->api('POST', $this->env().'/purge-now', $admin, $body + $this->approval($admin, 'cell.purge_now', ['type' => 'environment', 'id' => $this->environment->getId()]));
        self::assertSame(202, $this->statusCode(), json_encode($this->lastProblem()));
        self::assertArrayNotHasKey($this->environment->cellId(), $this->nexusd->cells);
        self::assertSame('production', $this->api('GET', '/environments/'.$staging['id'], $this->owner)['kind']);
    }

    public function testDeletingProductionIsRefusedWhenItIsTheOnlyEnvironment(): void
    {
        $this->api('DELETE', $this->env(), $this->owner, ['successorId' => 'x', 'confirm' => true]);
        $this->assertProblem(409, 'environment.production_only');
        $this->api('DELETE', $this->env(), $this->owner);
        $this->assertProblem(409, 'environment.production_only');
        self::assertSame(['production', 'active'], [$this->api('GET', $this->env(), $this->owner)['kind'], $this->api('GET', $this->env(), $this->owner)['status']]);
    }
}
