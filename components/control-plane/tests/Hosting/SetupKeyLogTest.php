<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Security\Role;
use App\Service\SetupKeys;

/**
 * Security review 2026-12-03 (M1): Lodestone prints a one-time "First time setup key" to its log; whoever reads it first claims the
 * owner account. Roles that may read logs but not manage the service (editor) get it masked; the AI assistant never sees it.
 */
final class SetupKeyLogTest extends HostingTestCase
{
    private const LINE = "\e[32m INFO\e[0m First time setup key: \e[32mQh07FoUxSbZkvlbv\e[0m";

    public function testOnlyRolesThatManageTheServiceSeeTheSetupKey(): void
    {
        $service = $this->service($this->environment, 'lodestone');
        $this->nexusd->logLines = [['time' => '2026-12-03T16:10:03Z', 'stream' => 'stdout', 'text' => self::LINE], ['time' => '2026-12-03T16:10:04Z', 'stream' => 'stdout', 'text' => 'setup: done']];
        $editor = $this->user('editor@example.test');
        $this->member($editor, $this->subscription, Role::Editor);
        $this->em->flush();

        $owner = $this->api('GET', '/services/'.$service->getId().'/logs', $this->owner);
        self::assertSame(200, $this->statusCode(), json_encode($owner));
        self::assertStringContainsString('Qh07FoUxSbZkvlbv', $owner['items'][0]['text'], 'the owner sets Lodestone up');

        $read = $this->api('GET', '/services/'.$service->getId().'/logs', $editor);
        self::assertSame(200, $this->statusCode(), json_encode($read));
        self::assertStringNotContainsString('Qh07FoUxSbZkvlbv', $read['items'][0]['text']);
        self::assertStringContainsString('First time setup key:', $read['items'][0]['text'], 'the line stays, only the key is masked');
        self::assertSame('setup: done', $read['items'][1]['text'], 'ordinary lines are untouched');
    }

    public function testTheAssistantScrubberMasksSetupKeys(): void
    {
        self::assertStringNotContainsString('Qh07FoUxSbZkvlbv', \App\Ai\Assistant\LogScrubber::scrub(self::LINE, false));
        self::assertSame('Bootstrap token: '.\App\Audit\Redactor::MASK, SetupKeys::mask('Bootstrap token: abc'));
    }
}
