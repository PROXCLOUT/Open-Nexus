<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Environment;
use App\Entity\User;
use App\Security\Role;

/** AI assignments and consent, project and environment egress, compose check: foreign customer 404, missing capability 403, happy path. */
final class AiAndEgressAuthzTest extends AiTestCase
{
    private User $owner;
    private User $other;
    private User $dev;
    private Environment $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->other = $this->user('other@example.test');
        $this->dev = $this->user('dev@example.test');
        $this->environment = $this->environment($this->customer('Alpha', $this->owner), 'alpha');
        $this->customer('Beta', $this->other);
        $this->member($this->dev, $this->em->find(\App\Entity\Subscription::class, $this->environment->subscriptionId()), Role::Developer);
    }

    public function testAssignmentsAreCreatedByOperatorsAndReadableByTheirCustomerOnly(): void
    {
        $customerId = $this->environment->customerId();
        $model = $this->model($this->provider('ollama')['id'], 'llama3');
        $body = ['modelIds' => [$model['id']], 'defaultModelId' => $model['id'], 'purposes' => ['assistant']];
        $path = '/customers/'.$customerId.'/ai-assignments';

        foreach ([$this->owner, $this->other, $this->dev] as $who) {
            $this->api('POST', $path, $who, $body);
            self::assertSame(403, $this->statusCode(), $who->getEmail());
        }
        $tech = $this->user('tech@example.test', operator: true, operatorRole: 'technician');
        $this->api('POST', $path, $tech, $body);
        self::assertSame(201, $this->statusCode(), 'ai.assign is part of the Techniker role');
        $reader = $this->user('ro-op@example.test', operator: true, operatorRole: 'readonly');
        $this->api('DELETE', $path.'/x', $reader, ['confirm' => true]);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', $path, $reader, $body);
        self::assertSame(403, $this->statusCode(), 'a read-only operator cannot assign models');

        $id = $this->api('GET', $path, $this->owner)['items'][0]['id'];
        $this->api('GET', $path.'/'.$id, $this->owner);
        self::assertSame(200, $this->statusCode());
        $this->api('GET', $path.'/'.$id, $this->other);
        self::assertSame(404, $this->statusCode());
        $this->api('GET', $path.'/'.$id, $this->operator);
        self::assertSame(200, $this->statusCode());
    }

    public function testConsentIsGivenByOwnersAndAdminsOfTheSubscriptionOnly(): void
    {
        $customer = $this->em->find(\App\Entity\Customer::class, $this->environment->customerId());
        $subscription = $this->em->find(\App\Entity\Subscription::class, $this->environment->subscriptionId());
        $provider = $this->provider('anthropic');
        $model = $this->model($provider['id'], 'claude-x');
        $this->assign($customer, $subscription, [$model['id']]);
        $path = '/subscriptions/'.$subscription->getId().'/ai/consent';

        $this->api('POST', $path, $this->dev, ['providerIds' => [$provider['id']]]);
        self::assertSame(403, $this->statusCode(), 'developers cannot consent for the customer');
        $this->api('POST', $path, $this->other, ['providerIds' => [$provider['id']]]);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', $path, $this->owner, ['providerIds' => ['wrong']]);
        self::assertSame(422, $this->statusCode(), 'the owner must name the providers that were shown');
        $consent = $this->api('POST', $path, $this->owner, ['providerIds' => [$provider['id']]]);
        self::assertContains($this->statusCode(), [200, 201], json_encode($consent));
        self::assertFalse($consent['onBehalf']);
        self::assertSame($this->owner->getEmail(), $consent['acceptedBy']['email']);
    }

    public function testEgressOfProjectAndEnvironment(): void
    {
        $project = '/projects/'.$this->environment->projectId().'/egress';
        $env = '/environments/'.$this->environment->getId().'/egress';
        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->em->find(\App\Entity\Subscription::class, $this->environment->subscriptionId()), Role::Readonly);

        foreach ([$project, $env] as $path) {
            $this->api('GET', $path, $this->owner);
            self::assertSame(200, $this->statusCode(), $path);
            $this->api('GET', $path, $reader);
            self::assertSame(200, $this->statusCode(), 'read-only members may read '.$path);
            $this->api('GET', $path, $this->other);
            self::assertSame(404, $this->statusCode(), $path);
            $this->api('PUT', $path, $this->other, ['mode' => 'default']);
            self::assertSame(404, $this->statusCode(), $path);
            $this->api('PUT', $path, $reader, ['mode' => 'strict', 'confirm' => true]);
            self::assertSame(403, $this->statusCode(), 'read-only members may not change '.$path);
        }
        $set = $this->api('PUT', $project, $this->owner, ['mode' => 'strict', 'allow' => ['api.example.com:443'], 'confirm' => true]);
        self::assertContains($this->statusCode(), [200, 202], json_encode($set));
        $this->api('PUT', $project, $this->owner, ['mode' => 'strict', 'allow' => ['mail.example.com:25'], 'confirm' => true]);
        $this->assertProblem(422, 'egress.port25_forbidden');
        $this->api('PUT', $env, $this->owner, ['inherit' => true, 'confirm' => true]);
        self::assertContains($this->statusCode(), [200, 202]);
    }

    public function testComposeCheckNeedsServiceManage(): void
    {
        $path = '/environments/'.$this->environment->getId().'/compose-check';
        $compose = "services:\n  web:\n    image: nginx:1.27\n";
        $reader = $this->user('reader@example.test');
        $this->member($reader, $this->em->find(\App\Entity\Subscription::class, $this->environment->subscriptionId()), Role::Readonly);
        $this->api('POST', $path, $this->other, ['compose' => $compose]);
        self::assertSame(404, $this->statusCode());
        $this->api('POST', $path, $reader, ['compose' => $compose]);
        self::assertSame(403, $this->statusCode());
        $this->api('POST', $path, $this->owner, ['compose' => '']);
        self::assertSame(422, $this->statusCode());
        $result = $this->api('POST', $path, $this->owner, ['compose' => $compose]);
        self::assertSame(200, $this->statusCode(), json_encode($result));
    }
}
