<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Auth\ApprovalTicket;
use App\Nexusd\Signer;
use App\Tests\ApiTestCase;

/** The access ticket of the approval page (ADR-0017 addendum 2026-11-28): only capable operators get one, it is bound to the request and signed for nexusd. */
final class ApprovalTicketTest extends ApiTestCase
{
    private const PAGE = 'https://approve.example.test:8443/';

    /** @return array<string, mixed> claims, signature verified with the public key nexusd trusts */
    private function claims(string $ticket): array
    {
        [$payload, $sig] = explode('.', $ticket, 2);
        $signature = base64_decode(strtr($sig, '-_', '+/'), true);
        $key = static::getContainer()->get(Signer::class)->publicKey();
        self::assertSame(1, openssl_verify(ApprovalTicket::DOMAIN.$payload, $signature, $key, 0), 'signed with the key nexusd trusts, over the domain-separated payload');
        self::assertSame(0, openssl_verify($payload, $signature, $key, 0), 'a request signature (no domain) must not verify as a ticket and vice versa');

        return json_decode(base64_decode(strtr($payload, '-_', '+/'), true), true);
    }

    private function withPage(callable $run): void
    {
        $_ENV['NEXUSD_APPROVAL_URL'] = $_SERVER['NEXUSD_APPROVAL_URL'] = self::PAGE;
        putenv('NEXUSD_APPROVAL_URL='.self::PAGE);
        try {
            static::ensureKernelShutdown();
            $this->setUp();
            $run();
        } finally {
            unset($_ENV['NEXUSD_APPROVAL_URL'], $_SERVER['NEXUSD_APPROVAL_URL']);
            putenv('NEXUSD_APPROVAL_URL');
        }
    }

    public function testTheApprovalLinkCarriesATicketBoundToTheChallenge(): void
    {
        $this->withPage(function (): void {
            $owner = $this->user('owner@example.test');
            $environment = $this->environment($this->customer('Node GmbH', $owner), 'one');
            $this->authenticator($owner);
            $challenge = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);

            parse_str(parse_url($challenge['approvalUrl'], PHP_URL_FRAGMENT), $fragment);
            self::assertArrayNotHasKey('query', parse_url($challenge['approvalUrl']), 'the ticket never goes into a query');
            $claims = $this->claims($fragment['ticket']);
            self::assertSame('approve', $claims['p']);
            self::assertSame('https://approve.example.test:8443', $claims['aud']);
            self::assertSame($owner->getId(), $claims['u']);
            self::assertSame('owner@example.test', $claims['e']);
            self::assertSame(['cell.purge', $environment->cellId(), $challenge['nonce'], $challenge['expiresAt']], [$claims['op'], $claims['t'], $claims['n'], $claims['na']]);
            self::assertLessThanOrEqual(300, $claims['x'] - $claims['iat'], 'at most five minutes');
            self::assertGreaterThan(time(), $claims['x']);
        });
    }

    public function testTicketsAreBoundToABatchAndUnique(): void
    {
        $this->withPage(function (): void {
            $owner = $this->user('owner@example.test');
            $customer = $this->customer('Node GmbH', $owner);
            $one = $this->environment($customer, 'one');
            $two = $this->environment($customer, 'two');
            $this->authenticator($owner);
            $batch = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'targets' => [['type' => 'environment', 'id' => $one->getId()], ['type' => 'environment', 'id' => $two->getId()]]]);
            $other = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $one->getId()]]);
            parse_str(parse_url($batch['approvalUrl'], PHP_URL_FRAGMENT), $a);
            parse_str(parse_url($other['approvalUrl'], PHP_URL_FRAGMENT), $b);
            $claims = $this->claims($a['ticket']);
            self::assertSame('batch:'.implode(',', $batch['targets']), $claims['t']);
            self::assertNotSame($claims['j'], $this->claims($b['ticket'])['j'], 'every ticket has its own id (single use at nexusd)');
        });
    }

    public function testNoTicketWithoutTheCapabilityForTheOperation(): void
    {
        $this->withPage(function (): void {
            $owner = $this->user('owner@example.test');
            $stranger = $this->user('stranger@example.test');
            $environment = $this->environment($this->customer('Node GmbH', $owner), 'one');
            $this->authenticator($stranger);
            $denied = $this->api('POST', '/auth/approval-challenge', $stranger, ['op' => 'cell.purge', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);
            self::assertContains($this->statusCode(), [403, 404]);
            self::assertArrayNotHasKey('approvalUrl', $denied);
            // a customer may not ask for the operator-only operation either
            $this->authenticator($owner);
            $now = $this->api('POST', '/auth/approval-challenge', $owner, ['op' => 'cell.purge_now', 'target' => ['type' => 'environment', 'id' => $environment->getId()]]);
            self::assertContains($this->statusCode(), [403, 404]);
            self::assertArrayNotHasKey('approvalUrl', $now);
        });
    }

    public function testAdministratorGetsARegistrationLinkWithAReauthAndATicket(): void
    {
        $this->withPage(function (): void {
            $admin = $this->user('admin@example.test', operator: true);
            $result = $this->api('POST', '/auth/approver-registration', $admin);
            self::assertSame(200, $this->statusCode(), json_encode($result));
            self::assertSame('https://approve.example.test:8443', $result['origin']);
            self::assertStringStartsWith('https://approve.example.test:8443/approve#register&ticket=', $result['url']);
            $claims = $this->claims(substr(parse_url($result['url'], PHP_URL_FRAGMENT), strlen('register&ticket=')));
            self::assertSame('register', $claims['p']);
            self::assertSame('admin@example.test', $claims['e']);
            self::assertArrayNotHasKey('op', $claims);
        });
    }

    public function testRegistrationNeedsTheReauth(): void
    {
        $this->withPage(function (): void {
            $admin = $this->user('admin@example.test', operator: true);
            $this->autoReauth = false;
            $this->api('POST', '/auth/approver-registration', $admin);
            self::assertSame(403, $this->statusCode());
        });
    }

    public function testCustomersAndLowerOperatorRolesGetNoRegistrationLink(): void
    {
        $this->withPage(function (): void {
            $owner = $this->user('owner@example.test');
            $this->customer('Node GmbH', $owner);
            $support = $this->user('support@example.test', operator: true, operatorRole: 'support');
            $technician = $this->user('tech@example.test', operator: true, operatorRole: 'technician');
            foreach ([$owner, $support, $technician] as $who) {
                $result = $this->api('POST', '/auth/approver-registration', $who);
                self::assertSame(403, $this->statusCode(), $who->getEmail());
                self::assertArrayNotHasKey('url', $result);
            }
        });
    }

    public function testNoRegistrationLinkWithoutAPage(): void
    {
        $admin = $this->user('admin@example.test', operator: true);
        $this->api('POST', '/auth/approver-registration', $admin);
        self::assertSame(409, $this->statusCode());
    }
}
