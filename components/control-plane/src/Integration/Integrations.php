<?php

declare(strict_types=1);

namespace App\Integration;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\ExternalRef;
use App\Entity\Integration;
use App\Entity\IntegrationAction;
use App\Entity\IntegrationCard;
use App\Entity\IntegrationPart;
use App\Entity\IntegrationRoute;
use App\Entity\IntegrationSubscription;
use App\Entity\Wire;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Loading, rendering and bookkeeping of integrations: the wire views, the status of the connection and the emergency switch after repeated failures. */
final readonly class Integrations
{
    public const MAX_FAILURES = 20;

    public function __construct(
        private EntityManagerInterface $em,
        private Vault $vault,
        private Events $events,
        private Audit $audit,
        #[Autowire('%env(DEFAULT_URI)%')]
        private string $panelUrl,
    ) {
    }

    /** `$idOrKey`: the ULID or the key */
    public function find(string $idOrKey): Integration
    {
        $found = $this->em->find(Integration::class, $idOrKey) ?? $this->em->getRepository(Integration::class)->findOneBy(['key' => $idOrKey]);

        return $found ?? throw ProblemException::notFound('integration.not_found');
    }

    public function byKey(string $key): ?Integration
    {
        return $this->em->getRepository(Integration::class)->findOneBy(['key' => $key]);
    }

    /** @return list<IntegrationRoute> */
    public function routes(Integration $i): array
    {
        return $this->em->getRepository(IntegrationRoute::class)->findBy(['integrationId' => $i->id], ['key' => 'ASC']);
    }

    public function route(Integration $i, string $key): IntegrationRoute
    {
        return $this->em->getRepository(IntegrationRoute::class)->findOneBy(['integrationId' => $i->id, 'key' => $key]) ?? throw ProblemException::notFound('integrationroute.not_found');
    }

    public function action(Integration $i, string $key): IntegrationAction
    {
        return $this->em->getRepository(IntegrationAction::class)->findOneBy(['integrationId' => $i->id, 'key' => $key]) ?? throw ProblemException::notFound('integrationaction.not_found');
    }

    public function card(Integration $i, string $key): IntegrationCard
    {
        return $this->em->getRepository(IntegrationCard::class)->findOneBy(['integrationId' => $i->id, 'key' => $key]) ?? throw ProblemException::notFound('integrationcard.not_found');
    }

    /** @return array<string, array<string, mixed>> route key => definition */
    private function routeDefs(Integration $i): array
    {
        $out = [];
        foreach ($this->routes($i) as $r) {
            $out[$r->key] = $r->def;
        }

        return $out;
    }

    /** Secret names the integration refers to that are not set yet */
    public function missingSecrets(Integration $i): array
    {
        $have = $this->vault->all($i);

        return array_values(array_filter(array_keys(Definitions::secretUsage($i->auth, $i->defaultHeaders, $this->routeDefs($i))), static fn (string $n) => !isset($have[$n])));
    }

    /** @return list<array<string, mixed>> */
    public function secrets(Integration $i): array
    {
        $have = $this->vault->all($i);
        $usage = Definitions::secretUsage($i->auth, $i->defaultHeaders, $this->routeDefs($i));
        $names = array_values(array_unique([...array_keys($usage), ...array_keys($have)]));
        sort($names);

        return array_map(static fn (string $n) => [
            'name' => $n,
            'set' => isset($have[$n]),
            'updatedAt' => Wire::iso(($have[$n] ?? null)?->updatedAt),
            'lastUsedAt' => Wire::iso(($have[$n] ?? null)?->lastUsedAt),
            'usedBy' => array_values(array_unique($usage[$n] ?? [])),
        ], $names);
    }

    /** @return array<string, mixed> */
    public function view(Integration $i): array
    {
        $count = fn (string $class): int => $this->em->getRepository($class)->count(['integrationId' => $i->id]);

        return [
            'id' => $i->id,
            'key' => $i->key,
            'name' => $i->name,
            'description' => $i->description,
            'templateId' => $i->templateId,
            'baseUrl' => $i->baseUrl,
            'healthPath' => $i->healthPath,
            'egressAllowlist' => $i->egress,
            'auth' => $i->auth,
            'defaultHeaders' => Wire::object($i->defaultHeaders),
            'timeoutSeconds' => $i->timeoutSeconds,
            'rateLimit' => $i->rateLimit,
            'deliveryRetentionDays' => $i->retentionDays,
            'sso' => $i->sso + ['audience' => 'integration:'.$i->key],
            'enabled' => $i->enabled,
            'version' => $i->version,
            'status' => $this->status($i),
            'secrets' => $this->secrets($i),
            'counts' => ['routes' => $count(IntegrationRoute::class), 'actions' => $count(IntegrationAction::class), 'subscriptions' => $count(IntegrationSubscription::class), 'cards' => $count(IntegrationCard::class)],
            'createdBy' => $i->createdBy,
            'createdAt' => Wire::iso($i->createdAt),
            'updatedAt' => Wire::iso($i->updatedAt),
            'permissions' => ['integration.read', 'integration.manage'],
        ];
    }

    /** @return array<string, mixed> */
    public function status(Integration $i): array
    {
        $d = $i->statusData;

        return [
            'state' => $i->enabled ? $i->state : 'disabled',
            'lastCheckAt' => $d['lastCheckAt'] ?? null,
            'lastSuccessAt' => $d['lastSuccessAt'] ?? null,
            'lastError' => $d['lastError'] ?? null,
            'consecutiveFailures' => (int) ($d['consecutiveFailures'] ?? 0),
            'diagnosis' => null,
        ];
    }

    /** @return array<string, mixed> */
    public function routeView(Integration $i, IntegrationRoute $r): array
    {
        return ['integrationId' => $i->id, 'eventKey' => 'integration.'.$i->key.'.'.$r->key, 'url' => rtrim($this->panelUrl, '/').'/api/v1/hooks/i/'.$i->key.'/'.$r->key, 'enabled' => $r->enabled,
            'lastDeliveryAt' => Wire::iso($r->lastDeliveryAt), 'createdAt' => Wire::iso($r->createdAt), 'updatedAt' => Wire::iso($r->updatedAt)] + $r->def;
    }

    /** @return array<string, mixed> */
    public function actionView(IntegrationAction $a): array
    {
        return ['integrationId' => $a->integrationId, 'enabled' => $a->enabled, 'lastCallAt' => Wire::iso($a->lastCallAt), 'lastStatus' => $a->lastStatus, 'createdAt' => Wire::iso($a->createdAt), 'updatedAt' => Wire::iso($a->updatedAt)] + $a->def;
    }

    /** @return array<string, mixed> */
    public function partView(IntegrationPart $p, string $idField = 'integrationId'): array
    {
        return [$idField => $p->integrationId, 'enabled' => $p->enabled] + $p->def;
    }

    /** @return array<string, mixed> */
    public function subscriptionView(IntegrationSubscription $s): array
    {
        return ['id' => $s->id, 'integrationId' => $s->integrationId, 'enabled' => $s->enabled, 'lastDelivery' => $s->lastDelivery, 'createdAt' => Wire::iso($s->createdAt)] + $s->def;
    }

    /** The result of a call to the external system: keeps the status, and switches the integration off after 20 failures in a row */
    public function outcome(Integration $i, bool $ok, ?string $code = null, array $params = []): void
    {
        $d = $i->statusData;
        $now = Wire::iso(new \DateTimeImmutable());
        $d['lastCheckAt'] = $now;
        if ($ok) {
            $d['lastSuccessAt'] = $now;
            $d['consecutiveFailures'] = 0;
            $d['lastError'] = null;
            $i->state = 'ok';
        } else {
            $d['consecutiveFailures'] = (int) ($d['consecutiveFailures'] ?? 0) + 1;
            $d['lastError'] = ['code' => $code ?? 'integration.unreachable', 'params' => Wire::object($params), 'at' => $now];
            $i->state = 'error';
        }
        $i->statusData = $d;
        if (!$ok && $d['consecutiveFailures'] >= self::MAX_FAILURES && $i->enabled) {
            $i->enabled = false;
            $i->state = 'error';
            $this->audit->log('integration.disabled_after_failures', ['actor' => 'system', 'resource' => ['type' => 'integration', 'id' => $i->id], 'metadata' => ['key' => $i->key, 'failures' => $d['consecutiveFailures']], 'result' => 'failure']);
            $this->events->publish('integration.disabled_after_failures', ['integration' => $i->name, 'key' => $i->key, 'failures' => $d['consecutiveFailures']], ['integrationId' => $i->id], 'integration.disabled_after_failures:'.$i->id.':'.date('YmdH'));
        }
        $this->em->flush();
    }

    /** @return list<ExternalRef> */
    public function refsOf(string $resourceType, string $resourceId): array
    {
        return $this->em->getRepository(ExternalRef::class)->findBy(['resourceType' => $resourceType, 'resourceId' => $resourceId]);
    }
}
