<?php

declare(strict_types=1);

namespace App\Ai\Provider;

use App\Ai\Net\AiTargetGuard;
use App\Ai\Net\UnsafeTarget;
use App\Entity\AiProvider;
use App\Security\Secrets;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The adapters of ADR-0009 in one class: `anthropic` (Messages API), `openai`, `openai-compatible` and `ollama` (OpenAI-compatible chat, native model list/pull/delete).
 * Every request goes through `request()`: the SSRF guard vets the target and the call connects to the vetted address, no redirects are followed,
 * time and size are limited and the API key only ever leaves in the request header. Errors are reduced to `ProviderException` codes (no provider text is passed on).
 */
final class ProviderClient
{
    private const ANTHROPIC_URL = 'https://api.anthropic.com';
    private const OPENAI_URL = 'https://api.openai.com/v1';
    private const MAX_BYTES = 4 * 1024 * 1024;
    private const LOCAL_TIMEOUT = 300;
    private const MAX_STREAM_BYTES = 8 * 1024 * 1024;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly AiTargetGuard $guard,
        private readonly Secrets $secrets,
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
    ) {
    }

    /** The URL a provider is reached at (type defaults applied); validated by the guard when used. */
    public function baseUrl(string $type, ?string $baseUrl): ?string
    {
        return match ($type) {
            'anthropic' => $baseUrl ?? self::ANTHROPIC_URL,
            'openai' => $baseUrl ?? self::OPENAI_URL,
            'ollama' => $baseUrl ?? $this->guard->cellUrl(),
            default => $baseUrl,
        };
    }

    /**
     * @return list<string> model ids the provider offers
     *
     * @throws ProviderException
     */
    public function listModels(AiProvider $provider): array
    {
        if ($provider->getType() === 'ollama') {
            $data = $this->json($this->request($provider, 'GET', '/api/tags', [], 10));

            return array_values(array_filter(array_map(static fn ($m) => is_array($m) && is_string($m['name'] ?? null) ? $m['name'] : null, (array) ($data['models'] ?? []))));
        }
        $data = $this->json($this->request($provider, 'GET', $provider->getType() === 'anthropic' ? '/v1/models?limit=100' : '/models', [], 10));

        return array_values(array_filter(array_map(static fn ($m) => is_array($m) && is_string($m['id'] ?? null) ? $m['id'] : null, (array) ($data['data'] ?? []))));
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array{temperature?: float|int, top_p?: float|int, max_tokens?: int, stop?: list<string>|string, json?: bool} $options
     *
     * @return array{content: string, tokensIn: int, tokensOut: int, finish: string}
     *
     * @throws ProviderException
     */
    public function chat(AiProvider $provider, string $model, array $messages, array $options = []): array
    {
        if ($provider->getType() === 'anthropic') {
            $data = $this->json($this->request($provider, 'POST', '/v1/messages', ['json' => $this->anthropicBody($model, $messages, $options, false)], 120));
            $text = '';
            foreach ((array) ($data['content'] ?? []) as $block) {
                is_array($block) && ($block['type'] ?? '') === 'text' && $text .= (string) ($block['text'] ?? '');
            }
            $usage = (array) ($data['usage'] ?? []);

            return ['content' => $text, 'tokensIn' => (int) ($usage['input_tokens'] ?? self::estimate($messages)), 'tokensOut' => (int) ($usage['output_tokens'] ?? self::estimateText($text)), 'finish' => ($data['stop_reason'] ?? '') === 'max_tokens' ? 'length' : 'stop'];
        }
        $data = $this->json($this->request($provider, 'POST', $this->chatPath($provider), ['json' => $this->openAiBody($provider, $model, $messages, $options, false)], 120));
        $choice = (array) (((array) ($data['choices'] ?? []))[0] ?? []);
        $content = (string) ($choice['message']['content'] ?? '');
        $usage = (array) ($data['usage'] ?? []);

        return ['content' => $content, 'tokensIn' => (int) ($usage['prompt_tokens'] ?? self::estimate($messages)), 'tokensOut' => (int) ($usage['completion_tokens'] ?? self::estimateText($content)), 'finish' => ($choice['finish_reason'] ?? '') === 'length' ? 'length' : 'stop'];
    }

    /**
     * Streams the answer: `['delta' => text]` per piece, finally `['finish' => 'stop'|'length', 'tokensIn' => n, 'tokensOut' => n]`.
     *
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     *
     * @return \Generator<int, array<string, mixed>>
     *
     * @throws ProviderException
     */
    public function stream(AiProvider $provider, string $model, array $messages, array $options = []): \Generator
    {
        $anthropic = $provider->getType() === 'anthropic';
        $response = $this->request(
            $provider,
            'POST',
            $anthropic ? '/v1/messages' : $this->chatPath($provider),
            ['json' => $anthropic ? $this->anthropicBody($model, $messages, $options, true) : $this->openAiBody($provider, $model, $messages, $options, true)],
            300,
            self::MAX_STREAM_BYTES,
            true,
        );
        $out = ['tokensIn' => 0, 'tokensOut' => 0, 'finish' => 'stop'];
        $text = '';
        $buffer = '';
        $checked = false;
        try {
            // every 10 s without data a `ping` goes out, so the caller can keep its own connection (Cloudflare cuts after ~100 s) alive
            foreach ($this->http->stream($response, 10) as $chunk) {
                if ($chunk->isTimeout()) {
                    yield ['ping' => true];
                    continue;
                }
                if (!$checked) { // the status is checked lazily: a slow local model sends its headers only with the first token
                    $checked = true;
                    $this->assertStatus($response->getStatusCode(), $response, $provider);
                }
                $buffer .= $chunk->getContent();
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                    if (!str_starts_with($line, 'data:')) {
                        continue;
                    }
                    $payload = trim(substr($line, 5));
                    $event = $payload === '' || $payload === '[DONE]' ? null : json_decode($payload, true);
                    if (!is_array($event)) {
                        continue;
                    }
                    $delta = $anthropic ? $this->anthropicEvent($event, $out) : $this->openAiEvent($event, $out);
                    if ($delta !== '') {
                        $text .= $delta;
                        yield ['delta' => $delta];
                    }
                }
            }
        } catch (HttpException) {
            throw new ProviderException('ai.provider_unreachable');
        }
        $out['tokensIn'] > 0 || $out['tokensIn'] = self::estimate($messages);
        $out['tokensOut'] > 0 || $out['tokensOut'] = self::estimateText($text);

        yield $out;
    }

    /** Ollama: loads a model (blocks until done; runs in a job) */
    public function pull(AiProvider $provider, string $model): void
    {
        $this->request($provider, 'POST', '/api/pull', ['json' => ['model' => $model, 'stream' => false]], 3600)->getContent(false);
    }

    /** Ollama: removes the weights of a model */
    public function delete(AiProvider $provider, string $model): void
    {
        $this->request($provider, 'DELETE', '/api/delete', ['json' => ['model' => $model]], 60)->getContent(false);
    }

    /** @param list<array{role: string, content: string}> $messages */
    public static function estimate(array $messages): int
    {
        return (int) ceil(array_sum(array_map(static fn (array $m) => mb_strlen($m['content']), $messages)) / 4);
    }

    public static function estimateText(string $text): int
    {
        return (int) ceil(mb_strlen($text) / 4);
    }

    private function chatPath(AiProvider $provider): string
    {
        return $provider->getType() === 'ollama' ? '/v1/chat/completions' : '/chat/completions';
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws ProviderException
     */
    private function request(AiProvider $provider, string $method, string $path, array $options, int $timeout, int $maxBytes = self::MAX_BYTES, bool $lazy = false): ResponseInterface
    {
        $base = $this->baseUrl($provider->getType(), $provider->getBaseUrl()) ?? throw new ProviderException('ai.provider_url_forbidden');
        try {
            $target = $this->guard->check($base);
        } catch (UnsafeTarget) {
            throw new ProviderException('ai.provider_url_forbidden');
        }
        $headers = ['Accept' => 'application/json'];
        $key = $provider->getApiKey() === null ? null : $this->secrets->decrypt($provider->getApiKey());
        if ($key !== null) {
            $provider->getType() === 'anthropic' ? $headers += ['x-api-key' => $key] : $headers += ['Authorization' => 'Bearer '.$key];
        }
        $provider->getType() === 'anthropic' && $headers += ['anthropic-version' => '2023-06-01'];

        try {
            $response = $this->http->request($method, $target['url'].$path, $options + [
                'headers' => $headers,
                // A local model on CPU (Ollama in p-ai) sends nothing until the whole answer is ready – 30 s idle cut it off
                // on the first real host. Local providers get the full duration as idle timeout (and up to 300 s).
                'timeout' => $provider->getLocation() === 'local' ? max($timeout, self::LOCAL_TIMEOUT) : min($timeout, 30),
                'max_duration' => $provider->getLocation() === 'local' ? max($timeout, self::LOCAL_TIMEOUT) : $timeout,
                'max_redirects' => 0,
                'resolve' => [$target['host'] => $target['ips'][0]],
                'on_progress' => static function (int $downloaded) use ($maxBytes): void {
                    $downloaded > $maxBytes && throw new \RuntimeException('response too large');
                },
            ]);
            $status = $lazy ? 200 : $response->getStatusCode();
        } catch (\Throwable) {
            throw new ProviderException('ai.provider_unreachable');
        }
        $this->assertStatus($status, $response, $provider);

        return $response;
    }

    /** @throws ProviderException */
    private function assertStatus(int $status, ResponseInterface $response, AiProvider $provider): void
    {
        if ($status === 401 || $status === 403) {
            throw new ProviderException('ai.provider_auth_failed');
        }
        if ($status < 200 || $status >= 300) {
            // the provider's own reason (e.g. Anthropic "invalid_request_error: …") – no secrets in it; found on the real host
            // where every Claude call answered 400 and the panel only knew "unreachable"
            $reason = '';
            try {
                $err = json_decode(mb_substr($response->getContent(false), 0, 4000), true);
                $reason = is_array($err) ? trim(((string) ($err['error']['type'] ?? $err['type'] ?? '')).': '.((string) ($err['error']['message'] ?? $err['message'] ?? '')), ': ') : '';
            } catch (\Throwable) {
            }
            $this->logger?->warning('AI provider refused the request', ['provider' => $provider->getType(), 'status' => $status, 'reason' => mb_substr($reason, 0, 500)]);
            throw new ProviderException($status === 400 || $status === 404 || $status === 422 ? 'ai.provider_rejected' : 'ai.provider_unreachable');
        }
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $response): array
    {
        try {
            $data = json_decode($response->getContent(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new ProviderException('ai.provider_unreachable');
        }

        return is_array($data) ? $data : throw new ProviderException('ai.provider_unreachable');
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function openAiBody(AiProvider $provider, string $model, array $messages, array $options, bool $stream): array
    {
        $body = ['model' => $model, 'messages' => $messages, 'stream' => $stream] + array_intersect_key($options, array_flip(['temperature', 'top_p', 'max_tokens', 'stop']));
        // structured output (the option `json` is ours, the gateway never passes it on): OpenAI and Ollama's OpenAI-compatible endpoint know `response_format`;
        // generic compatible servers may reject it, Anthropic is told in the prompt
        !empty($options['json']) && in_array($provider->getType(), ['openai', 'ollama'], true) && $body['response_format'] = ['type' => 'json_object'];
        $stream && $body['stream_options'] = ['include_usage' => true];

        return $body;
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function anthropicBody(string $model, array $messages, array $options, bool $stream): array
    {
        $system = implode("\n\n", array_column(array_filter($messages, static fn (array $m) => $m['role'] === 'system'), 'content'));
        $body = ['model' => $model, 'max_tokens' => (int) ($options['max_tokens'] ?? 1024), 'stream' => $stream, 'messages' => array_values(array_filter($messages, static fn (array $m) => $m['role'] !== 'system'))];
        $system !== '' && $body['system'] = $system;
        // Current Claude models refuse sampling parameters ("`temperature` is deprecated for this model", found on the real
        // host): they are not sent to Anthropic; the model's defaults apply.
        isset($options['stop']) && $body['stop_sequences'] = array_values((array) $options['stop']);

        return $body;
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $out
     */
    private function openAiEvent(array $event, array &$out): string
    {
        $choice = (array) (((array) ($event['choices'] ?? []))[0] ?? []);
        isset($choice['finish_reason']) && $out['finish'] = $choice['finish_reason'] === 'length' ? 'length' : 'stop';
        if (is_array($event['usage'] ?? null)) {
            $out['tokensIn'] = (int) ($event['usage']['prompt_tokens'] ?? 0);
            $out['tokensOut'] = (int) ($event['usage']['completion_tokens'] ?? 0);
        }

        return (string) ($choice['delta']['content'] ?? '');
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $out
     */
    private function anthropicEvent(array $event, array &$out): string
    {
        switch ($event['type'] ?? '') {
            case 'message_start':
                $out['tokensIn'] = (int) ($event['message']['usage']['input_tokens'] ?? 0);
                break;
            case 'message_delta':
                $out['tokensOut'] = (int) ($event['usage']['output_tokens'] ?? 0);
                isset($event['delta']['stop_reason']) && $out['finish'] = $event['delta']['stop_reason'] === 'max_tokens' ? 'length' : 'stop';
                break;
            case 'content_block_delta':
                return (string) ($event['delta']['text'] ?? '');
        }

        return '';
    }
}
