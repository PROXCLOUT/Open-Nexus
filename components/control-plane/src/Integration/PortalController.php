<?php

declare(strict_types=1);

namespace App\Integration;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Customer;
use App\Entity\ExternalRef;
use App\Entity\Integration;
use App\Entity\IntegrationCard;
use App\Entity\Project;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Integration\Net\Outbound;
use App\Integration\Net\OutboundFailure;
use App\Integration\Sso\SsoKeys;
use App\Security\Access;
use App\Security\Scoped;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * What customers and operators see of an integration: data cards in their context (`GET /cards`) and the signed link into the portal (`sso-link`).
 * A card never breaks a page: an unreachable system gives `state: unavailable` (or the cached value as `stale`), always `200`.
 */
final class PortalController extends ApiController
{
    private const PLACEMENTS = ['customer_overview' => ['customer', Customer::class, 'customer.read'], 'subscription_detail' => ['subscription', Subscription::class, 'subscription.read'], 'project_detail' => ['project', Project::class, 'project.read']];
    private const MAX_ITEMS = 20;
    private const CARD_TIMEOUT = 3;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Integrations $integrations,
        private readonly ActionRunner $runner,
        private readonly Access $access,
        private readonly SsoKeys $keys,
        private readonly Audit $audit,
        private readonly CacheItemPoolInterface $cache,
        private readonly RateLimiterFactoryInterface $hooksLimiter,
        #[Autowire('%env(DEFAULT_URI)%')]
        private readonly string $panelUrl,
    ) {
    }

    #[Op('GET', '/cards', 'listCards', 'authenticated')]
    public function cards(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $placement = (string) $request->query->get('placement', '');
        isset(self::PLACEMENTS[$placement]) || throw ProblemException::invalid('placement', 'customer_overview, subscription_detail or project_detail');
        [$type, $class, $defaultCapability] = self::PLACEMENTS[$placement];
        $resourceId = (string) $request->query->get('resourceId', '');
        $resource = $resourceId === '' ? null : $this->em->find($class, $resourceId);
        $resource instanceof Scoped && $this->access->grants()->canSee($resource) || throw ProblemException::notFound($type.'.not_found');

        $out = [];
        foreach ($this->em->getRepository(Integration::class)->findBy(['enabled' => true], ['name' => 'ASC']) as $integration) {
            $ref = $this->em->getRepository(ExternalRef::class)->findOneBy(['integrationId' => $integration->id, 'resourceType' => $type, 'resourceId' => $resourceId]);
            if ($ref === null) {
                continue; // no link to this integration: no card
            }
            foreach ($this->em->getRepository(IntegrationCard::class)->findBy(['integrationId' => $integration->id, 'enabled' => true], ['key' => 'ASC']) as $card) {
                if (($card->def['placement'] ?? '') !== $placement || !$this->access->grants()->has((string) ($card->def['visibilityCapability'] ?? $defaultCapability), $resource)) {
                    continue;
                }
                $out[] = $this->renderCard($integration, $card, $ref, $resource, $user);
            }
        }

        return $this->json(Page::from($request)->slice($out, static fn (array $c) => $c['integrationName'].' '.$c['title']));
    }

    #[Op('POST', '/integrations/{integrationId}/sso-link', 'createIntegrationSsoLink', 'authenticated')]
    public function ssoLink(string $integrationId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $integration = $this->em->find(Integration::class, $integrationId) ?? $this->integrations->byKey($integrationId);
        $sso = $integration?->sso ?? [];
        if ($integration === null || !$integration->enabled || ($sso['enabled'] ?? false) !== true) {
            throw ProblemException::notFound('integration.not_found');
        }
        $b = Body::from($request);
        $path = $b->string('path', 1, 500);
        preg_match('#^/[^\s?\#\\\\]*$#', $path) === 1 && !str_contains($path, '//') && !str_contains($path, '/../') || throw ProblemException::invalid('path', 'path starting with /');
        $allowed = false;
        foreach ((array) $sso['allowedPaths'] as $pattern) {
            $allowed = $allowed || (str_ends_with($pattern, '*') ? str_starts_with($path, substr($pattern, 0, -1)) : $path === $pattern);
        }
        $allowed || throw new ProblemException(422, 'integration.sso_path_not_allowed');
        $scopes = $b->optionalList('scopes', 0, 10) ?? [];
        array_filter($scopes, static fn ($s) => !is_string($s) || !in_array($s, (array) $sso['allowedScopes'], true)) === [] || throw new ProblemException(403, 'integration.sso_scope_not_allowed');

        $claims = [];
        $type = $b->optionalString('resourceType', 1, 20);
        $resourceId = $b->optionalString('resourceId', 1, 26);
        if ($type !== null || $resourceId !== null) {
            $class = ['customer' => Customer::class, 'subscription' => Subscription::class, 'project' => Project::class][$type ?? ''] ?? throw ProblemException::invalid('resourceType', 'customer, subscription or project');
            $resource = $this->em->find($class, (string) $resourceId);
            $resource instanceof Scoped && $this->access->grants()->canSee($resource) || throw ProblemException::notFound($type.'.not_found');
            $ref = $this->em->getRepository(ExternalRef::class)->findOneBy(['integrationId' => $integration->id, 'resourceType' => $type, 'resourceId' => $resourceId]);
            $claims = array_filter(['customerId' => $resource->customerId() ?: null, 'subscriptionId' => $resource->subscriptionId(), 'ext' => $ref?->externalId], static fn ($v) => $v !== null);
        }
        $now = time();
        $ttl = (int) ($sso['ttlSeconds'] ?? 60);
        $jti = bin2hex(random_bytes(16));
        $claims = ['iss' => rtrim($this->panelUrl, '/'), 'aud' => 'integration:'.$integration->key, 'sub' => $user->getId(), 'iat' => $now, 'exp' => $now + min($ttl, 60), 'jti' => $jti, 'scope' => array_values($scopes)] + $claims;
        in_array('profile', $scopes, true) && $claims += ['email' => $user->getEmail(), 'name' => $user->getName(), 'locale' => $user->getLocale()];
        $url = $integration->baseUrl.$path.'?nx_sso='.$this->keys->jwt($claims);
        $this->audit->log('integration.sso.issued', ['actor' => $user->getEmail(), 'category' => 'authentication', 'resource' => ['type' => 'integration', 'id' => $integration->id], 'metadata' => ['integration' => $integration->key, 'path_prefix' => '/'.explode('/', ltrim($path, '/'))[0], 'scopes' => $scopes, 'jti' => $jti]]);

        return $this->json(['url' => $url, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $now + min($ttl, 60))]);
    }

    #[Op('GET', '/integrations/sso/jwks', 'getIntegrationSsoJwks', 'public')]
    public function jwks(Request $request): JsonResponse
    {
        $this->hooksLimiter->create('jwks|'.$request->getClientIp())->consume()->isAccepted() || throw new ProblemException(429, 'rate_limit.exceeded');

        return $this->json($this->keys->jwks(), 200, ['Cache-Control' => 'public, max-age=300']);
    }

    /** @return array<string, mixed> */
    private function renderCard(Integration $integration, IntegrationCard $card, ExternalRef $ref, Scoped $resource, User $user): array
    {
        $def = $card->def;
        $base = ['integrationId' => $integration->id, 'integrationName' => $integration->name, 'cardKey' => $card->key, 'title' => $this->title((array) $def['title'], $user->getLocale()), 'type' => $def['type'], 'items' => [], 'fetchedAt' => null,
            'deepLink' => ($integration->sso['enabled'] ?? false) ? '/api/v1/integrations/'.$integration->id.'/sso-link' : null];
        $cached = $this->cache->getItem('integration_card_'.$card->id.'_'.$ref->resourceId);
        $stored = $cached->isHit() ? (array) $cached->get() : null;
        $ttl = (int) $def['cacheTtlSeconds'];
        if ($stored !== null && $ttl > 0 && time() - (int) $stored['at'] < $ttl) {
            return ['state' => 'ok', 'items' => $stored['items'], 'fetchedAt' => gmdate('Y-m-d\TH:i:s\Z', (int) $stored['at'])] + $base;
        }
        try {
            $action = $this->integrations->action($integration, (string) $def['actionKey']);
            ($action->def['sideEffects'] ?? 'write') === 'read' && $action->enabled || throw new OutboundFailure('integrationcard.action_not_read');
            $input = (array) Render::value($def['actionInput'] ?? [], ['resource' => ['id' => $ref->resourceId, 'externalId' => $ref->externalId, 'name' => $resource instanceof Customer ? $resource->getName() : ''], 'input' => []]);
            $r = $this->runner->run($integration, $action, $input, ['run' => 'card', 'step' => $card->key], false, 'extension:int_'.$integration->key, false, self::CARD_TIMEOUT);
            $items = $this->items($def, $r['response']['json'], $integration);
            $this->cache->save($cached->set(['at' => time(), 'items' => $items])->expiresAfter(86400));

            return ['state' => 'ok', 'items' => $items, 'fetchedAt' => gmdate('Y-m-d\TH:i:s\Z')] + $base;
        } catch (\Throwable) { // a card never breaks the page: stale value if there is one, else "unavailable"
            return $stored !== null
                ? ['state' => 'stale', 'items' => $stored['items'], 'fetchedAt' => gmdate('Y-m-d\TH:i:s\Z', (int) $stored['at'])] + $base
                : ['state' => 'unavailable'] + $base;
        }
    }

    /**
     * @param array<string, mixed> $def
     *
     * @return list<array<string, mixed>>
     */
    private function items(array $def, mixed $json, Integration $integration): array
    {
        $nodes = $def['type'] === 'list' && is_string($def['itemsPath'] ?? null) ? array_slice(JsonPath::all($def['itemsPath'], $json)[0] ?? [], 0, self::MAX_ITEMS) : [$json];
        $hosts = Outbound::allowedHosts($integration);
        $out = [];
        foreach (is_array($nodes) ? array_values($nodes) : [] as $node) {
            $field = static fn (string $name): mixed => isset($def['fields'][$name]) ? JsonPath::first($def['fields'][$name], $node) : null;
            $text = static fn (mixed $v): ?string => is_scalar($v) ? mb_substr((string) $v, 0, 300) : null;
            $link = $text($field('link'));
            $linkOk = $link !== null && str_starts_with($link, 'https://') && in_array(strtolower((string) parse_url($link, PHP_URL_HOST)), $hosts, true);
            $raw = $text($field('status'));
            $out[] = ['title' => $text($field('title')) ?? '', 'value' => $text($field('value')), 'status' => ($def['statusMap'][$raw ?? ''] ?? 'neutral'), 'link' => $linkOk ? $link : null];
        }

        return $out;
    }

    /** @param array<string, string> $title */
    private function title(array $title, string $locale): string
    {
        return (string) ($title[$locale] ?? $title['en'] ?? $title['de'] ?? reset($title));
    }
}
