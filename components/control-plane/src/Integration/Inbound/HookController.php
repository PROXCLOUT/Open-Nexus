<?php

declare(strict_types=1);

namespace App\Integration\Inbound;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Automation\Redact;
use App\Entity\Integration;
use App\Entity\IntegrationDelivery;
use App\Entity\IntegrationRoute;
use App\Entity\Wire;
use App\Event\Events;
use App\Integration\Integrations;
use App\Integration\JsonPath;
use App\Integration\Render;
use App\Integration\Schema;
use App\Integration\Vault;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * `POST /hooks/i/{integrationKey}/{routeKey}` (contracts/integrations.md, section 3): the public entry of an integration route, without a bearer.
 * Fixed order: unknown or switched-off route (404, the same for both), rate limit per route, size, IP allowlist, signature or token (constant time),
 * JSON and schema, deduplication, answer, then the mapping runs through the queue. Every request of a known route is recorded, rejected ones too
 * (reason only, no payload). The body is data: it is never run, never used as a template and never handed on as an instruction.
 */
final class HookController extends ApiController
{
    public const PAYLOAD_KEEP = 16384;
    private const HEADERS = ['content-type', 'user-agent', 'x-request-id'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Integrations $integrations,
        private readonly Vault $vault,
        private readonly Secrets $secrets,
        private readonly Audit $audit,
        private readonly Events $events,
        private readonly MessageBusInterface $bus,
        private readonly CacheItemPoolInterface $cache,
        private readonly RateLimiterFactoryInterface $hooksLimiter,
    ) {
    }

    #[Op('POST', '/hooks/i/{integrationKey}/{routeKey}', 'receiveIntegrationHook', 'public')]
    public function receive(string $integrationKey, string $routeKey, Request $request): Response
    {
        $started = hrtime(true);
        $this->hooksLimiter->create('i|'.$request->getClientIp())->consume()->isAccepted() || throw new ProblemException(429, 'integration.hook_rate_limited'); // before the route is looked up: unknown keys are only counted
        $integration = preg_match('/^[a-z][a-z0-9_]{1,30}$/', $integrationKey) === 1 ? $this->integrations->byKey($integrationKey) : null;
        $route = $integration === null || preg_match('/^[a-z][a-z0-9_]{1,30}$/', $routeKey) !== 1 ? null : $this->em->getRepository(IntegrationRoute::class)->findOneBy(['integrationId' => $integration->id, 'key' => $routeKey]);
        if ($integration === null || $route === null) {
            throw ProblemException::notFound('integration.hook_not_found');
        }
        $def = $route->def;
        $raw = $request->getContent();
        $delivery = new IntegrationDelivery($integration->id, $route->key);
        $delivery->sourceIp = $request->getClientIp();
        $delivery->requestId = 'req_'.bin2hex(random_bytes(8));
        $delivery->sizeBytes = strlen($raw);
        $this->em->persist($delivery);
        $route->lastDeliveryAt = new \DateTimeImmutable();

        if (!$integration->enabled || !$route->enabled) {
            $this->reject($delivery, $integration, $route, 'disabled', 404, 'integration.hook_not_found', $started);
        }
        $limit = (int) ($def['rateLimitPerMinute'] ?? $integration->rateLimit['inboundPerMinute'] ?? 60);
        $this->routeRate($route, $limit) || $this->reject($delivery, $integration, $route, 'rate_limited', 429, 'integration.hook_rate_limited', $started);
        strlen($raw) <= (int) $def['maxBodyBytes'] || $this->reject($delivery, $integration, $route, 'payload_too_large', 413, 'integration.hook_payload_too_large', $started);
        $allow = (array) ($def['ipAllowlist'] ?? []);
        $allow === [] || ($delivery->sourceIp !== null && IpUtils::checkIp($delivery->sourceIp, $allow)) || $this->reject($delivery, $integration, $route, 'ip_not_allowed', 403, 'integration.hook_ip_not_allowed', $started);

        $verification = $this->verify($def['verification'], $integration, $request, $raw);
        if ($verification['result'] === 'timestamp_stale') {
            $this->reject($delivery, $integration, $route, 'timestamp_stale', 401, 'integration.hook_timestamp_stale', $started, $verification);
        }
        $verification['result'] === 'signature_invalid' && $this->reject($delivery, $integration, $route, 'signature_invalid', 401, 'integration.hook_signature_invalid', $started, $verification);
        $delivery->verification = $verification;

        $body = json_decode($raw, true);
        $invalid = !is_array($body) ? ['/'] : (is_array($def['payloadSchema'] ?? null) ? Schema::violations($def['payloadSchema'], $body) : []);
        $invalid === [] || $this->reject($delivery, $integration, $route, 'payload_invalid', 422, 'integration.hook_payload_invalid', $started, $verification, ['path' => $invalid[0]]);

        $delivery->payload = $this->payload($request, $raw, $body);
        $delivery->rawEnc = strlen($raw) <= self::PAYLOAD_KEEP ? $this->secrets->encrypt($raw) : null;
        $dedupe = $this->dedupeKey($def, $body, $raw, (string) $request->headers->get($def['verification']['signatureHeader'] ?? 'x-none', ''));
        $delivery->dedupeKey = mb_substr($dedupe, 0, 200);
        $original = $this->original($integration, $route, $delivery->dedupeKey, (int) $def['dedupeWindowMinutes'], $delivery->id);
        if ($original !== null) {
            $delivery->status = 'duplicate';
            $delivery->duplicateOf = $original->id;
            $delivery->durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $this->em->flush();
            $this->audit->log('integration.delivery.received', ['actor' => 'extension:int_'.$integration->key, 'category' => 'extension', 'resource' => ['type' => 'integration', 'id' => $integration->id], 'metadata' => ['route' => $route->key, 'status' => 'duplicate', 'duplicate' => true, 'size_bytes' => $delivery->sizeBytes]]);

            return $this->json(['accepted' => true, 'deliveryId' => $delivery->id, 'duplicate' => true], 202);
        }
        $this->em->flush();
        $this->audit->log('integration.delivery.received', ['actor' => 'extension:int_'.$integration->key, 'category' => 'extension', 'resource' => ['type' => 'integration', 'id' => $integration->id], 'metadata' => ['route' => $route->key, 'status' => 'received', 'duplicate' => false, 'size_bytes' => $delivery->sizeBytes]]);
        $this->bus->dispatch(new ProcessDelivery($delivery->id));
        $delivery->durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
        $this->em->flush();

        return $this->answer($def, $delivery, $route, is_array($body) ? $body : []);
    }

    /** @param array<string, mixed> $def @param array<string, mixed> $body */
    private function answer(array $def, IntegrationDelivery $delivery, IntegrationRoute $route, array $body): Response
    {
        $status = (int) ($def['response']['status'] ?? 202);
        if (!array_key_exists('body', $def['response'] ?? [])) {
            return $this->json(['accepted' => true, 'deliveryId' => $delivery->id, 'duplicate' => false], $status);
        }
        $rendered = Render::value($def['response']['body'], ['body' => $body, 'delivery' => ['id' => $delivery->id], 'route' => ['key' => $route->key]]);

        return is_array($rendered) ? new JsonResponse($rendered, $status) : new Response((string) $rendered, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * @param array<string, mixed> $v
     *
     * @return array<string, mixed> `{result, type, timestampSkewSeconds}` (result: ok, none_ip_allowlisted, signature_invalid, timestamp_stale)
     */
    private function verify(array $v, Integration $integration, Request $request, string $raw): array
    {
        $type = (string) $v['type'];
        if ($type === 'none') {
            return ['result' => 'none_ip_allowlisted', 'type' => 'none'];
        }
        $secret = $this->vault->get($integration, (string) $v['secretRef']);
        $given = trim((string) $request->headers->get((string) $v['signatureHeader'], ''));
        $bad = ['result' => 'signature_invalid', 'type' => $type];
        if ($secret === null || $given === '') {
            return $bad;
        }
        if ($type === 'shared_token') {
            return hash_equals($secret, $given) ? ['result' => 'ok', 'type' => $type] : $bad;
        }
        $timestamp = null;
        if (($v['timestampHeader'] ?? null) !== null) {
            $ts = trim((string) $request->headers->get((string) $v['timestampHeader'], ''));
            if (!ctype_digit($ts)) {
                return $bad; // a signature that needs a timestamp cannot be checked without one
            }
            $timestamp = $ts;
        }
        $message = match ($v['signedPayload']) {
            'timestamp_dot_body' => $timestamp.'.'.$raw,
            'timestamp_newline_body' => $timestamp."\n".$raw,
            default => $raw,
        };
        $algorithm = $v['algorithm'] === 'hmac-sha512' ? 'sha512' : 'sha256';
        $digest = hash_hmac($algorithm, $message, $secret, true);
        $expected = match ($v['signatureFormat']) {
            'base64' => base64_encode($digest),
            'prefixed_hex' => (string) $v['signaturePrefix'].bin2hex($digest),
            default => bin2hex($digest),
        };
        if (!($v['signatureFormat'] === 'base64' ? hash_equals($expected, $given) : hash_equals(strtolower($expected), strtolower($given)))) {
            return $bad;
        }
        $skew = null;
        if ($timestamp !== null) {
            $seconds = strlen($timestamp) > 11 ? intdiv((int) $timestamp, 1000) : (int) $timestamp;
            $skew = time() - $seconds;
            if (abs($skew) > (int) $v['toleranceSeconds']) {
                return ['result' => 'timestamp_stale', 'type' => $type, 'timestampSkewSeconds' => $skew];
            }
        }

        return ['result' => 'ok', 'type' => $type, 'timestampSkewSeconds' => $skew];
    }

    private function routeRate(IntegrationRoute $route, int $limit): bool
    {
        $item = $this->cache->getItem('integration_in_'.$route->id.'_'.intdiv(time(), 60));
        $count = $item->isHit() ? (int) $item->get() : 0;
        if ($count >= $limit) {
            return false;
        }
        $this->cache->save($item->set($count + 1)->expiresAfter(120));

        return true;
    }

    /** @param array<string, mixed> $def @param array<mixed>|mixed $body */
    private function dedupeKey(array $def, mixed $body, string $raw, string $signature): string
    {
        if (is_string($def['dedupeKeyPath'] ?? null)) {
            $v = JsonPath::first($def['dedupeKeyPath'], $body, $found);
            if ($found && is_scalar($v) && (string) $v !== '') {
                return 'id:'.(string) $v;
            }
        }

        return 'sha:'.hash('sha256', $raw."\n".$signature);
    }

    private function original(Integration $integration, IntegrationRoute $route, string $key, int $minutes, string $self): ?IntegrationDelivery
    {
        $found = $this->em->createQuery('SELECT d FROM '.IntegrationDelivery::class.' d WHERE d.integrationId = :i AND d.routeKey = :r AND d.dedupeKey = :k AND d.status IN (:s) AND d.receivedAt >= :since AND d.id != :self ORDER BY d.receivedAt ASC')
            ->setParameters(['i' => $integration->id, 'r' => $route->key, 'k' => $key, 's' => ['received', 'processed', 'failed'], 'since' => new \DateTimeImmutable("-{$minutes} minutes"), 'self' => $self])->setMaxResults(1)->getResult();

        return $found[0] ?? null;
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, string $raw, mixed $body): array
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $n = strtolower((string) $name);
            if ((in_array($n, self::HEADERS, true) || preg_match('/^x-[a-z-]*(event|delivery)$/', $n) === 1) && !str_contains($n, 'signature') && !str_contains($n, 'token')) {
                $headers[$n] = mb_substr((string) ($values[0] ?? ''), 0, 200);
            }
        }
        $redacted = is_array($body) ? Redact::data($body) : [];
        $cut = strlen((string) json_encode($redacted)) > self::PAYLOAD_KEEP || strlen($raw) > self::PAYLOAD_KEEP;
        if ($cut) {
            $redacted = ['preview' => mb_substr((string) json_encode($redacted, JSON_UNESCAPED_UNICODE), 0, 2000)];
        }

        return ['truncated' => $cut, 'sha256' => hash('sha256', $raw), 'headers' => Wire::object($headers), 'body' => $redacted];
    }

    /**
     * Records the rejected request (reason only, no payload) and answers.
     *
     * @param array<string, mixed>|null $verification
     * @param array<string, scalar|null> $params
     */
    private function reject(IntegrationDelivery $delivery, Integration $integration, IntegrationRoute $route, string $reason, int $status, string $code, int|float $started, ?array $verification = null, array $params = []): never
    {
        $delivery->status = 'rejected';
        $delivery->verification = ['result' => $reason, 'type' => $verification['type'] ?? $route->def['verification']['type'] ?? 'none'] + (isset($verification['timestampSkewSeconds']) ? ['timestampSkewSeconds' => $verification['timestampSkewSeconds']] : []);
        $delivery->error = ['code' => $code, 'params' => Wire::object($params)];
        $delivery->durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
        $this->em->flush();
        $this->audit->log('integration.delivery.rejected', ['actor' => 'extension:int_'.$integration->key, 'category' => 'extension', 'resource' => ['type' => 'integration', 'id' => $integration->id], 'metadata' => ['route' => $route->key, 'reason' => $reason], 'result' => 'denied']);
        $reason === 'disabled' || $this->events->publish('integration.delivery_rejected', ['integration' => $integration->name, 'route' => $route->key, 'reason' => $reason], ['integrationId' => $integration->id], 'integration.delivery_rejected:'.$integration->id.':'.$route->key.':'.$reason.':'.date('YmdH'));

        throw new ProblemException($status, $code, $params);
    }
}
