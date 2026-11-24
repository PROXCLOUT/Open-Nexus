<?php

declare(strict_types=1);

namespace App\Automation;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\Automation;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Trigger `webhook` (contracts/webhooks.md): the public endpoint of an automation. HMAC-SHA256 over `timestamp "\n" raw body` with the webhook secret,
 * at most 300 s apart from now, at most 256 KiB; the same signature a second time within 10 minutes is dropped. An unknown token and a switched-off
 * automation look the same (404), so nobody can probe which automations exist.
 */
final class HookController extends ApiController
{
    public const MAX_BYTES = 262144;
    private const HEADERS = ['content-type', 'user-agent', 'x-request-id', 'x-github-event', 'x-gitlab-event'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Engine $engine,
        private readonly Secrets $secrets,
        private readonly RateLimiterFactoryInterface $hooksLimiter,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    #[Op('POST', '/hooks/{token}', 'receiveHook', 'public')]
    public function receive(string $token, Request $request): JsonResponse
    {
        $this->hooksLimiter->create(hash('sha256', $token.'|'.$request->getClientIp()))->consume()->isAccepted() || throw new ProblemException(429, 'hook.rate_limited');
        $automation = preg_match('/^[a-f0-9]{32}$/', $token) === 1 ? $this->em->getRepository(Automation::class)->findOneBy(['webhookToken' => $token]) : null;
        if ($automation === null || !$automation->isEnabled() || $automation->getWebhookSecret() === null) {
            throw ProblemException::notFound('hook.not_found');
        }
        $raw = $request->getContent();
        strlen($raw) <= self::MAX_BYTES || throw new ProblemException(413, 'hook.payload_too_large');

        $timestamp = $request->headers->get('X-Nexus-Timestamp', '');
        ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300 || throw new ProblemException(401, 'hook.timestamp_stale');
        $given = (string) $request->headers->get('X-Nexus-Signature', '');
        $expected = 'sha256='.hash_hmac('sha256', $timestamp."\n".$raw, $this->secrets->decrypt($automation->getWebhookSecret()));
        hash_equals($expected, $given) || throw new ProblemException(401, 'hook.signature_invalid');

        $body = json_decode($raw, true);
        is_array($body) || throw ProblemException::invalid('body', 'JSON object');

        $key = 'hook_'.hash('sha256', $token.$given);
        $seen = $this->cache->getItem($key);
        if ($seen->isHit()) {
            return $this->json(['accepted' => true, 'runId' => $seen->get(), 'duplicate' => true], 202);
        }
        $headers = [];
        foreach (self::HEADERS as $name) {
            $request->headers->has($name) && $headers[$name] = mb_substr((string) $request->headers->get($name), 0, 200);
        }
        $run = $this->engine->start($automation, 'webhook', null, ['body' => $body, 'headers' => $headers], 'hook:'.substr($key, 5));
        $this->cache->save($seen->set($run?->getId())->expiresAfter(600));

        return $this->json(['accepted' => true, 'runId' => $run?->getId()], 202);
    }
}
