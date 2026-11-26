<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Template;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Customer;
use App\Entity\DnsTemplate;
use App\Entity\DnsTemplateAssignment;
use App\Entity\DnsZone;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * DNS templates (operators write, customers see and use the ones visible to them) and their assignment to zones and subdomains (ADR-0025 §4).
 * Assigning or changing a template creates no record by itself: the preview and `applyDnsTemplate` do, and never over manual changes.
 */
final class DnsTemplateController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly DnsTemplates $templates,
        private readonly TemplateSync $sync,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/dns/templates', 'listDnsTemplates', 'dns.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->templates->ensureBuiltins();
        $operator = $user->grants()->operator;
        $qb = $this->em->createQueryBuilder()->select('t')->from(DnsTemplate::class, 't');
        if ($operator) {
            if (is_string($a = $request->query->get('archived'))) {
                $qb->andWhere('t.archived = :arch')->setParameter('arch', filter_var($a, FILTER_VALIDATE_BOOLEAN));
            }
        } else {
            [$customers, $plans] = $this->visibleTo($user);
            $qb->andWhere('t.archived = false')->andWhere("t.scope = 'global' OR (t.scope = 'customer' AND t.customerId IN (:cs)) OR (t.scope = 'plan' AND t.planId IN (:ps))")
                ->setParameter('cs', $customers ?: ['']) ->setParameter('ps', $plans ?: ['']);
        }
        Filters::apply($qb, $request, ['kind' => 't.kind', 'scope' => 't.scope']);

        return $this->json(Page::from($request)->query($qb, 't', ['t.name', 't.description'], ['name' => 't.name', 'kind' => 't.kind', 'createdAt' => 't.createdAt'], 'name', fn (DnsTemplate $t) => $t->toArray($operator ? $this->templates->zoneCount($t) : 0)));
    }

    #[Op('POST', '/dns/templates', 'createDnsTemplate', 'dns.template.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $name = $b->string('name', 1, 80);
        $kind = $b->optionalString('kind') ?? 'custom';
        in_array($kind, DnsTemplate::KINDS, true) || throw ProblemException::invalid('kind', 'one of: '.implode(', ', DnsTemplate::KINDS));
        $scope = $b->optionalString('scope') ?? 'global';
        in_array($scope, DnsTemplate::SCOPES, true) || throw ProblemException::invalid('scope', 'one of: '.implode(', ', DnsTemplate::SCOPES));
        $customerId = $scope === 'customer' ? $b->string('customerId', 1, 26) : null;
        $planId = $scope === 'plan' ? $b->string('planId', 1, 26) : null;
        $customerId === null || $this->em->find(Customer::class, $customerId) !== null || throw ProblemException::notFound('customer.not_found');
        $planId === null || $this->em->find(ServicePlan::class, $planId) !== null || throw ProblemException::notFound('plan.not_found');
        $default = $b->optionalBool('isDefault') ?? false;
        $default && $scope !== 'global' && throw ProblemException::invalid('isDefault', 'only global templates can be the default');
        $this->unique($name);
        $records = TemplateRules::normalize($b->optionalList('records', 0, 200) ?? throw ProblemException::invalid('records', 'required'));

        $template = $this->templates->create($name, $kind, $scope, $records, $b->optionalString('description', 0, 500), $customerId, $planId, $default, $user->getEmail());
        $this->audit->record($user->getEmail(), 'dns.template.created', $template->getId(), ['name' => $name, 'scope' => $scope, 'kind' => $kind, 'rules' => count($records)]);

        return $this->json($template->toArray(), 201);
    }

    #[Op('GET', '/dns/templates/{templateId}', 'getDnsTemplate', 'dns.read')]
    public function show(string $templateId, #[CurrentUser] User $user): JsonResponse
    {
        $template = $this->visible($templateId, $user);

        return $this->json($template->toArray($user->grants()->operator ? $this->templates->zoneCount($template) : 0));
    }

    #[Op('PATCH', '/dns/templates/{templateId}', 'updateDnsTemplate', 'dns.template.manage')]
    public function update(string $templateId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $template = $this->find($templateId);
        $template->isBuiltin() && throw ProblemException::conflict('dns.template_builtin');
        $b = Body::from($request);
        if ($b->has('name') || $b->has('description')) {
            $name = $b->has('name') ? $b->string('name', 1, 80) : $template->getName();
            $name === $template->getName() || $this->unique($name);
            $template->rename($name, $b->has('description') ? $b->optionalString('description', 0, 500) : null);
        }
        if ($b->has('isDefault') && $b->optionalBool('isDefault') !== null) {
            $default = (bool) $b->optionalBool('isDefault');
            $default && $template->getScope() !== 'global' && throw ProblemException::invalid('isDefault', 'only global templates can be the default');
            $default && $this->templates->clearDefault();
            $template->setDefault($default);
        }
        if ($b->has('records')) {
            $records = TemplateRules::normalize($b->optionalList('records', 0, 200) ?? []);
            $records === $template->getRecords() || $this->templates->revise($template, $records, $user->getEmail());
        }
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'dns.template.updated', $template->getId(), ['name' => $template->getName(), 'version' => $template->getVersion()]);

        return $this->json($template->toArray($this->templates->zoneCount($template)));
    }

    #[Op('DELETE', '/dns/templates/{templateId}', 'deleteDnsTemplate', 'dns.template.manage')]
    public function archive(string $templateId, Request $request, #[CurrentUser] User $user): JsonResponse|Response
    {
        $template = $this->find($templateId);
        $template->isBuiltin() && throw ProblemException::conflict('dns.template_builtin');
        $plan = new Plan('dns.template.archive', [['plan.dns_template_archive', ['name' => $template->getName(), 'zones' => $this->templates->zoneCount($template)]]]);
        if (!Body::from($request)->confirmed()) {
            return $this->json($plan->toArray());
        }
        $template->archive();
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'dns.template.archived', $template->getId(), ['name' => $template->getName()]);

        return new Response(null, 204);
    }

    #[Op('POST', '/dns/templates/{templateId}/copy', 'copyDnsTemplate', 'dns.template.manage')]
    public function copy(string $templateId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $source = $this->find($templateId);
        $name = Body::from($request)->optionalString('name', 1, 80) ?? mb_substr($source->getName(), 0, 70).' (Kopie)';
        $this->unique($name);
        $copy = $this->templates->create($name, 'custom', $source->getScope(), $source->getRecords(), null, $source->getCustomerId(), $source->getPlanId(), false, $user->getEmail());
        $this->audit->record($user->getEmail(), 'dns.template.created', $copy->getId(), ['name' => $name, 'copyOf' => $source->getId()]);

        return $this->json($copy->toArray(), 201);
    }

    #[Op('GET', '/dns/zones/{zoneId}/templates', 'listDnsZoneTemplates', 'dns.read')]
    public function assignments(string $zoneId): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);

        return $this->json(['items' => array_map(static fn (DnsTemplateAssignment $a) => $a->toArray(), $this->templates->assignments($zone))]);
    }

    #[Op('POST', '/dns/zones/{zoneId}/templates', 'assignDnsZoneTemplate', 'dns.manage')]
    public function assign(string $zoneId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $b = Body::from($request);
        $template = $this->em->find(DnsTemplate::class, $b->string('templateId', 1, 26));
        $template !== null && $this->templates->usable($template, $zone) || throw ProblemException::notFound('dnstemplate.not_found');
        $host = strtolower($b->optionalString('host', 1, 253) ?? $zone->getDomain());
        $host === $zone->getDomain() || str_ends_with($host, '.'.$zone->getDomain()) || throw ProblemException::invalid('host', 'the zone or a subdomain of it');
        preg_match('/^[a-z0-9_*]([a-z0-9_.*-]*[a-z0-9_])?$/', $host) === 1 && !str_contains($host, '*') || throw ProblemException::invalid('host', 'hostname');
        $mode = $b->optionalString('mode') ?? 'inherit';
        in_array($mode, DnsTemplateAssignment::MODES, true) || throw ProblemException::invalid('mode', 'inherit or override');
        $pinned = $b->optionalInt('pinnedVersion', 1, $template->getVersion());
        $this->em->getRepository(DnsTemplateAssignment::class)->findOneBy(['zone' => $zone, 'host' => $host, 'template' => $template]) === null || throw ProblemException::conflict('dns.template_assigned');

        $assignment = new DnsTemplateAssignment($zone, $template, $host, $mode, $pinned);
        $this->em->persist($assignment);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'dns.template.assigned', $zone->getDomain(), ['template' => $template->getName(), 'host' => $host, 'mode' => $mode], $zone->getSubscription());

        return $this->json($assignment->toArray(), 201);
    }

    #[Op('DELETE', '/dns/zones/{zoneId}/templates/{assignmentId}', 'unassignDnsZoneTemplate', 'dns.manage')]
    public function unassign(string $zoneId, string $assignmentId, #[CurrentUser] User $user): Response
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $assignment = $this->em->find(DnsTemplateAssignment::class, $assignmentId);
        $assignment !== null && $assignment->getZone()->getId() === $zone->getId() || throw ProblemException::notFound('dnstemplate.assignment_not_found');
        $this->em->remove($assignment);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'dns.template.unassigned', $zone->getDomain(), ['template' => $assignment->getTemplate()->getName(), 'host' => $assignment->getHost()], $zone->getSubscription());

        return new Response(null, 204);
    }

    #[Op('POST', '/dns/zones/{zoneId}/template-preview', 'previewDnsZoneTemplates', 'dns.manage')]
    public function preview(string $zoneId, Request $request): JsonResponse
    {
        $zone = $this->access->load(DnsZone::class, $zoneId);
        $zone->getStatus() === 'active' || throw ProblemException::conflict('dns.zone_not_ready');

        return $this->json(TemplateSync::present($this->sync->plan($zone, Body::from($request)->optionalBool('removeObsolete') ?? false)));
    }

    private function find(string $id): DnsTemplate
    {
        return $this->em->find(DnsTemplate::class, $id) ?? throw ProblemException::notFound('dnstemplate.not_found');
    }

    /** Operators see every template; customers global ones, those of their customers and those of the plans of their subscriptions (never archived ones) */
    private function visible(string $id, User $user): DnsTemplate
    {
        $template = $this->find($id);
        if ($user->grants()->operator) {
            return $template;
        }
        [$customers, $plans] = $this->visibleTo($user);
        $ok = !$template->isArchived() && match ($template->getScope()) {
            'global' => true,
            'customer' => in_array($template->getCustomerId(), $customers, true),
            default => in_array($template->getPlanId(), $plans, true),
        };

        return $ok ? $template : throw ProblemException::notFound('dnstemplate.not_found');
    }

    /** @return array{list<string>, list<string>} customer ids and plan ids of the subscriptions the user can see */
    private function visibleTo(User $user): array
    {
        $rows = Visibility::subscriptions($this->em->createQueryBuilder()->select('IDENTITY(s.customer) AS c, IDENTITY(s.plan) AS p')->from(Subscription::class, 's'), 's', $user)->getQuery()->getArrayResult();

        return [array_values(array_unique(array_column($rows, 'c'))), array_values(array_unique(array_column($rows, 'p')))];
    }

    private function unique(string $name): void
    {
        $this->em->getRepository(DnsTemplate::class)->findOneBy(['name' => $name, 'archived' => false]) === null || throw ProblemException::conflict('dnstemplate.exists');
    }
}
