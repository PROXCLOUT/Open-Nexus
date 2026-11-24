<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Scoped;
use Doctrine\ORM\Mapping as ORM;

/** Mail for a domain of a subscription: server, DKIM, policy, spam settings, deliverability. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_domains')]
#[ORM\Index(columns: ['subscription_id'])]
class MailDomain implements Scoped
{
    /** provisioning, active, degraded, disabled, pending_deletion, error */
    #[ORM\Column(length: 20)]
    private string $status = 'provisioning';

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $diagnosis = null;

    #[ORM\Column]
    private bool $dnsManaged = false;

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: 'json')]
    private array $requiredDnsRecords = [];

    /** @var array{selector: string, publicKey: string, dnsName: string, dnsValue: string, status: string, rotatedAt: string|null, previousSelector: string|null, previousValidUntil: string|null} */
    #[ORM\Column(type: 'json')]
    private array $dkim;

    #[ORM\Column(length: 12)]
    private string $dmarcPolicy = 'none';

    #[ORM\Column(nullable: true)]
    private ?string $catchAll = null;

    #[ORM\Column(nullable: true)]
    private ?int $maxMailboxes = null;

    #[ORM\Column]
    private int $defaultQuotaMB = 1024;

    #[ORM\Column(nullable: true)]
    private ?int $sendLimitPerHour = null;

    #[ORM\Column]
    private bool $allowExternalForwarding = false;

    /** @var array{level: string, score?: float|null, action: string, allowList: list<string>, blockList: list<string>, virusScan?: bool} */
    #[ORM\Column(type: 'json')]
    private array $spam = ['level' => 'balanced', 'score' => null, 'action' => 'junk_folder', 'allowList' => [], 'blockList' => [], 'virusScan' => true];

    /** @var array{status: string, checks: list<array<string, mixed>>, checkedAt: string|null} */
    #[ORM\Column(type: 'json')]
    private array $deliverability = ['status' => 'unknown', 'checks' => [], 'checkedAt' => null];

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $purgeAfter = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCheckAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?MailServer $standbyServer = null;

    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Subscription $subscription,
        #[ORM\Column(length: 253, unique: true)]
        private string $domain,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private MailServer $server,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->dkim = ['selector' => 'nx1', 'publicKey' => '', 'dnsName' => 'nx1._domainkey.'.$domain, 'dnsValue' => '', 'status' => 'pending_dns', 'rotatedAt' => null, 'previousSelector' => null, 'previousValidUntil' => null];
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function customerId(): string
    {
        return $this->subscription->customerId();
    }

    public function subscriptionId(): ?string
    {
        return $this->subscription->getId();
    }

    public function getSubscription(): Subscription
    {
        return $this->subscription;
    }

    public function getDomain(): string
    {
        return $this->domain;
    }

    public function getServer(): MailServer
    {
        return $this->server;
    }

    public function getStandbyServer(): ?MailServer
    {
        return $this->standbyServer;
    }

    public function setStandbyServer(?MailServer $server): void
    {
        $this->standbyServer = $server;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    /** @param array<string, mixed>|null $diagnosis */
    public function setDiagnosis(?array $diagnosis): void
    {
        $this->diagnosis = $diagnosis;
    }

    public function isDnsManaged(): bool
    {
        return $this->dnsManaged;
    }

    /** @param list<array<string, mixed>> $records */
    public function setDns(bool $managed, array $records): void
    {
        $this->dnsManaged = $managed;
        $this->requiredDnsRecords = $records;
    }

    /** @return array<string, mixed> */
    public function getDkim(): array
    {
        return $this->dkim;
    }

    /** @param array<string, mixed> $dkim */
    public function setDkim(array $dkim): void
    {
        $this->dkim = $dkim + $this->dkim;
    }

    public function getDmarcPolicy(): string
    {
        return $this->dmarcPolicy;
    }

    public function getCatchAll(): ?string
    {
        return $this->catchAll;
    }

    public function getMaxMailboxes(): ?int
    {
        return $this->maxMailboxes;
    }

    public function getDefaultQuotaMB(): int
    {
        return $this->defaultQuotaMB;
    }

    public function getSendLimitPerHour(): ?int
    {
        return $this->sendLimitPerHour;
    }

    public function allowsExternalForwarding(): bool
    {
        return $this->allowExternalForwarding;
    }

    /** @param array<string, mixed> $c keys: catchAll, maxMailboxes, defaultQuotaMB, sendLimitPerHour, dmarcPolicy, allowExternalForwarding (only the present ones change) */
    public function change(array $c): void
    {
        foreach (['catchAll', 'maxMailboxes', 'defaultQuotaMB', 'sendLimitPerHour', 'dmarcPolicy', 'allowExternalForwarding'] as $k) {
            array_key_exists($k, $c) && $this->$k = $c[$k];
        }
    }

    /** @return array{level: string, score?: float|null, action: string, allowList: list<string>, blockList: list<string>, virusScan?: bool} */
    public function getSpam(): array
    {
        return $this->spam;
    }

    /** @param array{level: string, score?: float|null, action: string, allowList: list<string>, blockList: list<string>, virusScan?: bool} $spam */
    public function setSpam(array $spam): void
    {
        $this->spam = $spam;
    }

    /** @return array{status: string, checks: list<array<string, mixed>>, checkedAt: string|null} */
    public function getDeliverability(): array
    {
        return $this->deliverability;
    }

    /** @param list<array<string, mixed>> $checks */
    public function setDeliverability(string $status, array $checks): void
    {
        $this->deliverability = ['status' => $status, 'checks' => $checks, 'checkedAt' => Wire::iso(new \DateTimeImmutable())];
        $this->lastCheckAt = new \DateTimeImmutable();
    }

    public function getLastCheckAt(): ?\DateTimeImmutable
    {
        return $this->lastCheckAt;
    }

    public function markDeleted(\DateTimeImmutable $purgeAfter): void
    {
        $this->status = 'pending_deletion';
        $this->purgeAfter = $purgeAfter;
    }

    public function getPurgeAfter(): ?\DateTimeImmutable
    {
        return $this->purgeAfter;
    }

    /** @param list<string> $permissions @return array<string, mixed> */
    public function toArray(int $mailboxCount, int $usedMB, array $permissions): array
    {
        return [
            'id' => $this->id, 'domain' => $this->domain, 'subscriptionId' => $this->subscription->getId(), 'customerId' => $this->subscription->customerId(), 'serverId' => $this->server->getId(),
            'standbyServerId' => $this->standbyServer?->getId(), 'status' => $this->status, 'diagnosis' => $this->diagnosis, 'dnsManaged' => $this->dnsManaged,
            'requiredDnsRecords' => $this->requiredDnsRecords, 'dkim' => $this->dkim, 'dmarcPolicy' => $this->dmarcPolicy, 'catchAll' => $this->catchAll, 'maxMailboxes' => $this->maxMailboxes,
            'defaultQuotaMB' => $this->defaultQuotaMB, 'sendLimitPerHour' => $this->sendLimitPerHour, 'allowExternalForwarding' => $this->allowExternalForwarding, 'mailboxCount' => $mailboxCount,
            'usedMB' => $usedMB, 'webmailUrl' => null, 'deliverability' => $this->deliverability['status'], 'purgeAfter' => Wire::iso($this->purgeAfter), 'permissions' => $permissions,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
