<?php

declare(strict_types=1);

namespace App\Integration;

use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Domain;
use App\Entity\ExternalRef;
use App\Entity\Integration;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\Wire;
use App\Security\InProject;
use App\Security\Scoped;
use Doctrine\ORM\EntityManagerInterface;

/** External identifiers (`externalRefs`): which resource of OpenNexus is which entity in an external system. Unique per (integration, resource type, external id). */
final readonly class ExternalRefs
{
    public const TYPES = ['customer', 'subscription', 'project', 'service', 'domain'];
    private const CLASSES = ['customer' => Customer::class, 'subscription' => Subscription::class, 'project' => Project::class, 'service' => Service::class, 'domain' => Domain::class];

    public function __construct(private EntityManagerInterface $em, private Integrations $integrations)
    {
    }

    public function resource(string $type, string $id): Scoped
    {
        isset(self::CLASSES[$type]) || throw ProblemException::notFound('externalref.resource_not_found');

        return $this->em->find(self::CLASSES[$type], $id) ?? throw ProblemException::notFound('externalref.resource_not_found');
    }

    /** @return array{customerId: ?string, subscriptionId: ?string, projectId: ?string} */
    public function ids(Scoped $resource): array
    {
        return ['customerId' => $resource->customerId() ?: null, 'subscriptionId' => $resource->subscriptionId(), 'projectId' => $resource instanceof InProject ? $resource->projectId() : ($resource instanceof Project ? $resource->getId() : null)];
    }

    public function set(Integration $integration, string $type, string $id, string $externalId, ?string $url): ExternalRef
    {
        $this->resource($type, $id);
        $taken = $this->em->getRepository(ExternalRef::class)->findOneBy(['integrationId' => $integration->id, 'resourceType' => $type, 'externalId' => $externalId]);
        $taken === null || $taken->resourceId === $id || throw ProblemException::conflict('externalref.exists');
        if ($url !== null) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            str_starts_with($url, 'https://') && in_array($host, Net\Outbound::allowedHosts($integration), true) || throw ProblemException::invalid('url', 'https URL on a host of the integration');
        }
        $ref = $this->em->getRepository(ExternalRef::class)->findOneBy(['integrationId' => $integration->id, 'resourceType' => $type, 'resourceId' => $id]);
        if ($ref === null) {
            $ref = new ExternalRef($integration->id, $type, $id, $externalId, $url);
            $this->em->persist($ref);
        } else {
            $ref->externalId = $externalId;
            $ref->url = $url;
            $ref->linkedAt = new \DateTimeImmutable();
        }
        $this->em->flush();

        return $ref;
    }

    public function remove(Integration $integration, string $type, string $id): void
    {
        $ref = $this->em->getRepository(ExternalRef::class)->findOneBy(['integrationId' => $integration->id, 'resourceType' => $type, 'resourceId' => $id]) ?? throw ProblemException::notFound('externalref.not_found');
        $this->em->remove($ref);
        $this->em->flush();
    }

    /** @return list<ExternalRef> */
    public function resolve(Integration $integration, string $externalId, ?string $type = null): array
    {
        return $this->em->getRepository(ExternalRef::class)->findBy(['integrationId' => $integration->id, 'externalId' => $externalId] + ($type === null ? [] : ['resourceType' => $type]), ['resourceType' => 'ASC']);
    }

    /** The first match with the ids of its resource (for `lookup_ref` and route mappings) */
    public function lookup(Integration $integration, string $externalId, ?string $type): array
    {
        $matches = $this->resolve($integration, $externalId, $type);
        $first = $matches[0] ?? null;
        $ids = ['customerId' => null, 'subscriptionId' => null, 'projectId' => null];
        if ($first !== null) {
            $class = self::CLASSES[$first->resourceType];
            $resource = $this->em->find($class, $first->resourceId);
            $resource instanceof Scoped && $ids = $this->ids($resource);
        }

        return ['found' => $first !== null, 'resourceType' => $first?->resourceType, 'resourceId' => $first?->resourceId] + $ids
            + ['matches' => array_map(static fn (ExternalRef $m) => ['resourceType' => $m->resourceType, 'resourceId' => $m->resourceId], $matches)];
    }

    /** @return array<string, mixed> */
    public function view(ExternalRef $ref, Integration $integration): array
    {
        return ['integrationId' => $integration->id, 'integrationKey' => $integration->key, 'externalId' => $ref->externalId, 'url' => $ref->url, 'linkedAt' => Wire::iso($ref->linkedAt)];
    }

    /** `externalRefs` of a resource for a user who may read integrations (otherwise an empty list) */
    public function ofResource(string $type, string $id): array
    {
        $out = [];
        foreach ($this->integrations->refsOf($type, $id) as $ref) {
            $integration = $this->em->find(Integration::class, $ref->integrationId);
            $integration !== null && $out[] = $this->view($ref, $integration);
        }

        return $out;
    }
}
