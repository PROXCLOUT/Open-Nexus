<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\ProblemException;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * `POST /billing/webhooks/stripe`: public, protected by the signature over the RAW body (HMAC-SHA256, 5 minute tolerance, constant time).
 * The body is never logged or stored. Without an active connector the endpoint does not exist (404).
 */
final class WebhookController extends ApiController
{
    private const MAX_BYTES = 256 * 1024;

    public function __construct(
        private readonly BillingConfig $config,
        private readonly WebhookProcessor $processor,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.billing_webhook')]
        private readonly RateLimiterFactory $requestLimiter,
        #[Autowire(service: 'limiter.billing_webhook_bad')]
        private readonly RateLimiterFactory $badSignatureLimiter,
    ) {
    }

    #[Op('POST', '/billing/webhooks/stripe', 'receiveStripeWebhook', 'public')]
    public function receive(Request $request): JsonResponse
    {
        $this->config->isEnabled() || throw ProblemException::notFound('billing.not_enabled');
        $ip = $request->getClientIp() ?? 'unknown';
        $this->requestLimiter->create($ip)->consume()->isAccepted() || throw new ProblemException(429, 'billing.webhook_rate_limited');
        $bad = $this->badSignatureLimiter->create($ip);
        $bad->consume(0)->getRemainingTokens() > 0 || throw new ProblemException(429, 'billing.webhook_rate_limited');
        $payload = $request->getContent();
        strlen($payload) <= self::MAX_BYTES || throw new ProblemException(413, 'billing.webhook_payload_too_large');

        try {
            StripeSignature::verify($payload, (string) $request->headers->get('Stripe-Signature', ''), $this->config->webhookSecrets(), $this->clock->now()->getTimestamp());
        } catch (ProblemException $e) {
            $bad->consume();
            throw $e;
        }
        $event = json_decode($payload, true);
        is_array($event) || throw new ProblemException(400, 'billing.webhook_invalid');
        try {
            $status = $this->processor->handle($event);
        } catch (BillingException) {
            throw new ProblemException(503, 'billing.provider_error'); // the provider repeats the delivery; the event stays `failed` until then
        }

        return $this->json(['received' => true, 'status' => $status]);
    }
}
