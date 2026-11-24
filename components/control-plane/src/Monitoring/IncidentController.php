<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Incident;
use App\Entity\User;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Tag `Monitoring`: incidents of monitors (`monitor.down`) and alert rules (`alert.fired`). */
final class IncidentController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Visible $visible,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/incidents', 'listIncidents', 'monitor.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = $this->visible->restrict($this->em->createQueryBuilder()->select('i')->from(Incident::class, 'i'), 'i', $user, false);
        Filters::apply($qb, $request, ['subscriptionId' => 'i.subscriptionId', 'environmentId' => 'i.environmentId', 'state' => 'i.state', 'sourceType' => 'i.sourceType']);
        if (is_string($from = $request->query->get('from')) && $from !== '') {
            $time = \DateTimeImmutable::createFromFormat(DATE_ATOM, $from) ?: throw ProblemException::invalid('from', 'date-time');
            $qb->andWhere('i.startedAt >= :from')->setParameter('from', $time);
        }

        return $this->json(Page::from($request)->query($qb, 'i', ['i.sourceName'], ['startedAt' => 'i.startedAt', 'resolvedAt' => 'i.resolvedAt'], '-startedAt', static fn (Incident $i) => $i->toArray()));
    }

    #[Op('GET', '/incidents/{incidentId}', 'getIncident', 'monitor.read')]
    public function show(string $incidentId): JsonResponse
    {
        return $this->json($this->access->load(Incident::class, $incidentId, 'monitor.read')->toArray());
    }

    #[Op('POST', '/incidents/{incidentId}/acknowledge', 'acknowledgeIncident', 'monitor.manage')]
    public function acknowledge(string $incidentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $incident = $this->access->load(Incident::class, $incidentId, 'monitor.manage');
        $incident->isResolved() && throw ProblemException::conflict('incident.already_resolved');
        $incident->isAcknowledged() && throw ProblemException::conflict('incident.already_acknowledged');
        $note = Body::from($request)->optionalString('note', 1, 500);
        $incident->acknowledge($user->getId(), $note, new \DateTimeImmutable());
        $this->em->flush();
        $this->audit->recordIds($user->getEmail(), 'incident.acknowledged', $incident->getId(), ['sourceType' => $incident->getSourceType(), 'sourceId' => $incident->getSourceId()], $incident->customerId() ?: null, $incident->subscriptionId());

        return $this->json($incident->toArray());
    }
}
