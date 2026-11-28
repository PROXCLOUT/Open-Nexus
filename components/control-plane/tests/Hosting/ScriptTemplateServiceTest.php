<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Service;

/** Host E2E 2026-11-28: a service of a local store template has no workload; files, terminal, logs and controls must not answer service.not_found. */
final class ScriptTemplateServiceTest extends HostingTestCase
{
    private function scriptService(): Service
    {
        $service = new Service($this->managed($this->environment), 'kiwi', 'catalog', ['catalogId' => 'local.kiwi', 'version' => '1.0.0', 'inputs' => []]);
        $service->setStatus('online');
        $this->em->persist($service);
        $this->em->flush();

        return $service;
    }

    public function testFilesAndTerminalFallBackToTheEnvironmentRoot(): void
    {
        $service = $this->scriptService();
        $env = '/environments/'.$this->environment->getId();
        $this->nexusd->hosting->put($this->environment->cellId(), null, '/index.html', '<h1>kiwi</h1>');

        $list = $this->api('GET', $env.'/files?path=/&serviceId='.$service->getId(), $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($list));
        self::assertSame(['index.html'], array_column($list['entries'], 'name'));

        $this->api('POST', $env.'/terminal-sessions', $this->owner, ['serviceId' => $service->getId(), 'cols' => 80, 'rows' => 24]);
        self::assertSame(201, $this->statusCode());
    }

    public function testLogsAndControlsNameTheMissingWorkload(): void
    {
        $service = $this->scriptService();
        $logs = $this->api('GET', '/services/'.$service->getId().'/logs', $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($logs));
        self::assertSame('system', $logs['items'][0]['stream']);
        self::assertSame([], $this->nexusd->callsOf('workload.logs'));

        foreach (['start', 'stop', 'restart'] as $action) {
            $this->api('POST', '/services/'.$service->getId().'/'.$action, $this->owner);
            self::assertSame(409, $this->statusCode(), $action);
            self::assertSame('service.no_workload', $this->problemCode());
        }
    }
}
