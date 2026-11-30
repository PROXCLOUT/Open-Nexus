<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Customer;
use App\Entity\User;
use App\Security\Role;

/**
 * The scope matrix of the assistant (ADR-0009 addendum): per role, what lands in the prompt (read from the request the fake provider got) and
 * that foreign ids in `mentions` and `context` never leak. The names `alpha`, `alphazwei` and `geheim` are the markers.
 */
final class AiAssistantScopeTest extends AiTestCase
{
    private const DOCS_QUESTION = 'Wie lege ich einen Freigabe-Passkey an?';

    /** @var array<string, User> */
    private array $who = [];
    private string $alphaProject;
    private string $geheimProject;
    private string $geheimService;
    private string $alphaService;
    private User $ownerB;
    private string $geheimEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $ownerA = $this->user('owner-a@example.test');
        $ownerB = $this->user('owner-b@example.test');
        $a = $this->customer('Firma A', $ownerA);
        $b = $this->customer('Firma B', $ownerB);
        $envAlpha = $this->environment($a, 'alpha');
        $envAlpha2 = $this->environment($a, 'alphazwei');
        $envGeheim = $this->environment($b, 'geheim');
        $this->ownerB = $ownerB;
        $this->geheimEnvironment = $envGeheim->getId();
        $this->alphaProject = $envAlpha->getProject()->getId();
        $this->geheimProject = $envGeheim->getProject()->getId();
        $this->alphaService = $this->api('POST', "/environments/{$envAlpha->getId()}/services", $ownerA, ['name' => 'web-a', 'kind' => 'website', 'website' => ['runtime' => 'php']])['resource']['id'];
        $this->geheimService = $this->api('POST', "/environments/{$envGeheim->getId()}/services", $ownerB, ['name' => 'dienst-b', 'kind' => 'website', 'website' => ['runtime' => 'php']])['resource']['id'];

        $model = $this->model($this->provider('ollama')['id'], 'llama3', ['displayName' => 'Llama 3']);
        $this->assign($a, null, [$model['id']]);

        $developer = $this->user('dev@example.test');
        $this->member($developer, $envAlpha->getProject()->getSubscription(), Role::Developer);
        $readonly = $this->user('ro@example.test');
        $this->member($readonly, $envAlpha->getProject()->getSubscription(), Role::Readonly);
        $this->who = [
            'owner' => $this->operator,
            'administrator' => $this->operator,
            'support' => $this->user('support@example.test', true, 'de', 'support'),
            'technician' => $this->user('tech@example.test', true, 'de', 'technician'),
            'operator-readonly' => $this->user('oro@example.test', true, 'de', 'readonly'),
            'customer-owner' => $ownerA,
            'customer-developer' => $developer,
            'customer-readonly' => $readonly,
            'stranger' => $this->user('fremd@example.test'),
        ];
        unset($this->who['owner']);
        $this->http->reset();
    }

    /** @return array{int, string} status and the whole prompt the provider got ('' if it got none) */
    private function ask(string $who, string $question, array $extra = []): array
    {
        $this->http->reset();
        $this->openAiAnswer('{"answer":"ok","findings":[],"evidence":[],"suggestion":"none"}');
        $this->api('POST', '/assistant/ask', $this->who[$who], ['question' => $question] + $extra);
        $status = $this->statusCode();
        $prompt = $this->http->requests === [] ? '' : implode("\n", array_column($this->http->body(count($this->http->requests) - 1)['messages'], 'content'));
        $status === 200 || self::assertSame([], $this->http->requests, "$who: a refused question never reaches the provider");

        return [$status, $prompt];
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> role, names in the overview, names that must not be there */
    public static function overview(): iterable
    {
        yield 'administrator' => ['administrator', ['alpha', 'alphazwei', 'geheim'], []];
        yield 'support' => ['support', ['alpha', 'alphazwei', 'geheim'], []];
        yield 'technician' => ['technician', ['alpha', 'alphazwei', 'geheim'], []];
        yield 'customer owner' => ['customer-owner', ['alpha', 'alphazwei'], ['geheim', 'dienst-b']];
        yield 'customer developer (one subscription)' => ['customer-developer', ['alpha'], ['alphazwei', 'geheim']];
    }

    /** @param list<string> $present @param list<string> $absent */
    #[\PHPUnit\Framework\Attributes\DataProvider('overview')]
    public function testTheOverviewHoldsOnlyWhatTheRoleMayRead(string $who, array $present, array $absent): void
    {
        [$status, $prompt] = $this->ask($who, 'Wie viele Projekte habe ich?');
        self::assertSame(200, $status, $who);
        $facts = substr($prompt, (int) strpos($prompt, 'FACTS:'));
        foreach ($present as $name) {
            self::assertMatchesRegularExpression('/\b'.$name.'\b/', $facts, "$who sees $name");
        }
        foreach ($absent as $name) {
            self::assertStringNotContainsString($name, $prompt, "$who must not see $name");
        }
        // never operator or system data for anyone below the operator: no node, no capacity, no security centre
        if (!str_starts_with($who, 'customer')) {
            return;
        }
        foreach (['Open findings', 'capacity', 'Capacity', 'node'] as $system) {
            self::assertStringNotContainsString($system, $prompt, "$who: no system data ($system)");
        }
    }

    /** @return iterable<string, array{string}> */
    public static function nobodyCanAsk(): iterable
    {
        yield 'operator readonly (no ai.use)' => ['operator-readonly'];
        yield 'customer readonly member (no ai.use)' => ['customer-readonly'];
        yield 'customer without any access' => ['stranger'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nobodyCanAsk')]
    public function testRolesWithoutRightsGetNothingAndTheProviderIsNeverCalled(string $who): void
    {
        [$status] = $this->ask($who, 'Wie viele Projekte habe ich?');
        self::assertGreaterThanOrEqual(400, $status);
        [$status] = $this->ask($who, 'Was ist das?', ['mentions' => [['type' => 'project', 'id' => $this->alphaProject]]]);
        self::assertGreaterThanOrEqual(400, $status);
    }

    public function testForeignMentionsAreIgnoredForCustomersAndReadForOperators(): void
    {
        foreach (['customer-owner', 'customer-developer'] as $who) {
            [$status, $prompt] = $this->ask($who, 'Was ist das?', ['mentions' => [['type' => 'project', 'id' => $this->geheimProject], ['type' => 'service', 'id' => $this->geheimService]]]);
            self::assertSame(200, $status, $who);
            self::assertStringNotContainsString('geheim', $prompt, "$who: a foreign id is skipped, not answered");
            self::assertStringNotContainsString('dienst-b', $prompt);
        }
        // the developer's own subscription is fine, the other subscription of the same customer is not
        [, $prompt] = $this->ask('customer-developer', 'Was ist das?', ['mentions' => [['type' => 'project', 'id' => $this->alphaProject]]]);
        self::assertStringContainsString('Project alpha', $prompt);
        foreach (['administrator', 'support', 'technician'] as $who) {
            [$status, $prompt] = $this->ask($who, 'Was ist das?', ['mentions' => [['type' => 'service', 'id' => $this->geheimService]]]);
            self::assertSame(200, $status, $who);
            self::assertStringContainsString('dienst-b', $prompt, "$who may read every service's status");
            self::assertStringNotContainsString('FATAL', $prompt, 'a mention never carries logs');
        }
    }

    public function testForeignServiceScopeIs404ForCustomersAndLogsNeedContentAccessForOperators(): void
    {
        $this->nexusd->logLines = [['time' => '2026-01-01T00:00:00Z', 'stream' => 'stdout', 'text' => 'KUNDENLOG-B zeile', ]];
        foreach (['customer-owner', 'customer-developer'] as $who) {
            [$status] = $this->ask($who, 'Was ist los?', ['context' => ['serviceId' => $this->geheimService]]);
            self::assertSame(404, $status, $who);
        }
        [$status, $prompt] = $this->ask('administrator', 'Was ist los?', ['context' => ['serviceId' => $this->geheimService]]);
        self::assertSame(200, $status);
        self::assertStringContainsString('KUNDENLOG-B', $prompt, 'content.access: the administrator reads customer logs (recorded)');
        foreach (['support', 'technician'] as $who) {
            [$status] = $this->ask($who, 'Was ist los?', ['context' => ['serviceId' => $this->geheimService]]);
            self::assertSame(403, $status, "$who: no content.access, no support grant");
            $this->assertProblem(403, 'support.access_required');
        }
        // the own service is fine for the developer
        [$status, $prompt] = $this->ask('customer-developer', 'Was ist los?', ['context' => ['serviceId' => $this->alphaService]]);
        self::assertSame(200, $status);
        self::assertStringContainsString('web-a', $prompt);
    }

    public function testTheSecurityCentreViewIsOperatorsOnly(): void
    {
        foreach (['customer-owner', 'customer-developer'] as $who) {
            [$status] = $this->ask($who, 'Was ist offen?', ['context' => ['view' => 'world']]);
            self::assertSame(403, $status, "$who holds security.read for their own resources, but the world view is platform-wide");
        }
        foreach (['administrator', 'support', 'technician'] as $who) {
            [$status, $prompt] = $this->ask($who, 'Was ist offen?', ['context' => ['view' => 'world']]);
            self::assertSame(200, $status, $who);
            self::assertStringContainsString('Open findings', $prompt);
        }
    }

    public function testDocumentationFollowsTheAudience(): void
    {
        foreach (['customer-owner', 'customer-developer'] as $who) {
            [, $prompt] = $this->ask($who, self::DOCS_QUESTION);
            self::assertStringNotContainsString('Freigaben einrichten', $prompt, "$who: no operator page");
            self::assertStringNotContainsString('System-Terminal', $prompt);
        }
        foreach (['administrator', 'support', 'technician'] as $who) {
            [, $prompt] = $this->ask($who, self::DOCS_QUESTION);
            self::assertStringContainsString('Freigaben einrichten', $prompt, "$who gets the operator handbook");
        }
    }

    public function testAForeignJobIsNotReadable(): void
    {
        $job = $this->api('POST', "/environments/{$this->geheimEnvironment}/services", $this->ownerB, ['name' => 'zwei', 'kind' => 'website', 'website' => ['runtime' => 'php']])['id'];
        [$status] = $this->ask('customer-owner', 'Was macht der Job?', ['context' => ['jobId' => $job]]);
        self::assertSame(404, $status);
        [$status, $prompt] = $this->ask('administrator', 'Was macht der Job?', ['context' => ['jobId' => $job]]);
        self::assertSame(200, $status);
        self::assertStringContainsString('Job service.create', $prompt);
    }
}
