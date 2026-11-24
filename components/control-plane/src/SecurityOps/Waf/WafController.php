<?php

declare(strict_types=1);

namespace App\SecurityOps\Waf;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\Domain;
use App\Entity\User;
use App\Entity\WafExclusion;
use App\Hosting\ConditionalReauth;
use App\Job\JobQueue;
use App\Security\Access;
use App\SecurityOps\SecAudit;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Tag `WAF` for websites: mode, exceptions, rule catalog, hits and summary. Customers only reach their own domains (foreign: 404). */
final class WafController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly WafSites $sites,
        private readonly WafExclusions $exclusions,
        private readonly WafEvents $events,
        private readonly WafSettings $settings,
        private readonly SecAudit $audit,
        private readonly JobQueue $jobs,
        private readonly ConditionalReauth $reauth,
    ) {
    }

    #[Op('GET', '/sites/{domainId}/waf', 'getSiteWaf', 'waf.read')]
    public function show(string $domainId): JsonResponse
    {
        return $this->json($this->sites->view($this->access->load(Domain::class, $domainId, 'waf.read')));
    }

    #[Op('PATCH', '/sites/{domainId}/waf', 'updateSiteWaf', 'waf.manage')]
    public function update(string $domainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(Domain::class, $domainId, 'waf.manage');
        $body = Body::from($request);
        [$site, $before, $after] = $this->sites->update($domain, $body);
        $security = ($before['mode'] === 'off') !== ($after['mode'] === 'off');
        $this->audit->log($user, 'waf.site.updated', $domain->getId(), [
            'hostname' => $domain->getHostname(),
            'mode' => $before['mode'].'->'.$after['mode'], 'paranoia' => $before['paranoia'].'->'.$after['paranoia'], 'crsVersion' => $before['crsVersion'].'->'.$after['crsVersion'],
        ], $domain, $security ? 'security' : 'configuration');
        if ($before['mode'] === $after['mode'] && $before['paranoia'] === $after['paranoia'] && $before['crsVersion'] === $after['crsVersion']) {
            return $this->json($this->sites->view($domain));
        }

        return $this->accepted($this->jobs->enqueue('waf.apply', $user, $domain->getHostname(), [], $domain, ['type' => 'domain', 'id' => $domain->getId()]));
    }

    #[Op('GET', '/sites/{domainId}/waf/exclusions', 'listWafExclusions', 'waf.read')]
    public function listExclusions(string $domainId, Request $request): JsonResponse
    {
        $domain = $this->access->load(Domain::class, $domainId, 'waf.read');
        $now = new \DateTimeImmutable();
        $items = array_map(fn (WafExclusion $x) => $this->exclusions->view($x, $now), $this->em->getRepository(WafExclusion::class)->findBy(['domainId' => $domain->getId()]));
        if (is_string($status = $request->query->get('status')) && $status !== '') {
            in_array($status, ['active', 'expired', 'disabled'], true) || throw ProblemException::invalid('status', 'active, expired or disabled');
            $items = array_values(array_filter($items, static fn (array $x) => $x['status'] === $status));
        }
        $page = Page::from($request);
        $sort = $page->sortField(['createdAt', 'expiresAt'], '-createdAt');
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => strcmp($a[$field], $b[$field]));
        str_starts_with($sort, '-') && $items = array_reverse($items);

        return $this->json($page->slice($items, static fn (array $x) => $x['reason'].' '.($x['ruleId'] ?? '').' '.($x['ruleTag'] ?? '')));
    }

    #[Op('POST', '/sites/{domainId}/waf/exclusions', 'createWafExclusion', 'waf.manage')]
    public function createExclusion(string $domainId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $domain = $this->access->load(Domain::class, $domainId, 'waf.manage');
        $exclusion = $this->exclusions->create($domain, Body::from($request), $user);
        $this->jobs->enqueue('waf.apply', $user, $domain->getHostname(), [], $domain, ['type' => 'domain', 'id' => $domain->getId()]);
        $this->auditExclusion($user, 'created', $exclusion, $domain);

        return $this->json($this->exclusions->view($exclusion), 201);
    }

    #[Op('PATCH', '/sites/{domainId}/waf/exclusions/{exclusionId}', 'updateWafExclusion', 'waf.manage')]
    public function updateExclusion(string $domainId, string $exclusionId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        [$domain, $exclusion] = $this->exclusion($domainId, $exclusionId);
        $this->exclusions->update($exclusion, Body::from($request));
        $this->jobs->enqueue('waf.apply', $user, $domain->getHostname(), [], $domain, ['type' => 'domain', 'id' => $domain->getId()]);
        $this->auditExclusion($user, 'updated', $exclusion, $domain);

        return $this->json($this->exclusions->view($exclusion));
    }

    #[Op('DELETE', '/sites/{domainId}/waf/exclusions/{exclusionId}', 'deleteWafExclusion', 'waf.manage')]
    public function deleteExclusion(string $domainId, string $exclusionId, #[CurrentUser] User $user): JsonResponse
    {
        [$domain, $exclusion] = $this->exclusion($domainId, $exclusionId);
        $this->auditExclusion($user, 'deleted', $exclusion, $domain);
        $this->em->remove($exclusion);
        $this->em->flush();
        $this->jobs->enqueue('waf.apply', $user, $domain->getHostname(), [], $domain, ['type' => 'domain', 'id' => $domain->getId()]);

        return new JsonResponse(null, 204);
    }

    #[Op('GET', '/waf/rule-catalog', 'listWafRuleCatalog', 'waf.read')]
    public function catalog(Request $request): JsonResponse
    {
        $paranoia = $request->query->get('paranoia');
        $paranoia === null || is_numeric($paranoia) && $paranoia >= 1 && $paranoia <= 4 || throw ProblemException::invalid('paranoia', 'integer 1-4');
        $category = $request->query->get('category');

        return $this->json(RuleCatalog::list(Page::from($request), is_string($category) && $category !== '' ? $category : null, $paranoia === null ? null : (int) $paranoia, $this->settings->disabledRuleIds()));
    }

    #[Op('GET', '/waf/events', 'listWafEvents', 'waf.read')]
    public function listEvents(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $unmask = in_array($request->query->get('unmask'), ['true', '1'], true);
        if ($unmask) {
            $user->grants()->operator || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'waf.event.unmask']);
            $this->reauth->require($request, $user);
        }
        $result = $this->events->list($request, $user, $unmask);
        $unmask && $this->audit->log($user, 'waf.event.unmasked', 'waf_events', [
            'from' => (string) $request->query->get('from', ''), 'to' => (string) $request->query->get('to', ''), 'count' => count($result['items']),
        ], null, 'data_export');

        return $this->json($result);
    }

    #[Op('GET', '/waf/events/summary', 'getWafSummary', 'waf.read')]
    public function summary(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->events->summary($request, $user, $this->access->can('waf.manage') || $user->grants()->operator));
    }

    /** @return array{Domain, WafExclusion} */
    private function exclusion(string $domainId, string $exclusionId): array
    {
        $domain = $this->access->load(Domain::class, $domainId, 'waf.manage');
        $exclusion = $this->em->find(WafExclusion::class, $exclusionId);
        $exclusion !== null && $exclusion->domainId === $domain->getId() || throw ProblemException::notFound('waf_exclusion.not_found');

        return [$domain, $exclusion];
    }

    private function auditExclusion(User $user, string $what, WafExclusion $x, Domain $domain): void
    {
        $this->audit->log($user, 'waf.exclusion.'.$what, $x->id, [
            'hostname' => $domain->getHostname(), 'ruleId' => $x->ruleId, 'ruleTag' => $x->ruleTag, 'pathPrefix' => $x->pathPrefix,
            'expiresAt' => $x->expiresAt->format('Y-m-d\TH:i:s\Z'), 'reason' => $x->reason,
        ], $domain);
    }
}
