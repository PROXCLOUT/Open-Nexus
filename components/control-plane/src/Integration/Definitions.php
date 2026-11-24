<?php

declare(strict_types=1);

namespace App\Integration;

use App\Api\ProblemException;
use App\Integration\Net\EgressGuard;
use App\Integration\Net\Outbound;
use App\Integration\Net\UnsafeEgress;
use App\SecurityOps\Cidr;

/**
 * Checks and normalizes the definitions of an integration (contracts/openapi.yaml: IntegrationInput, IntegrationRouteInput, IntegrationActionInput,
 * IntegrationSubscriptionInput, IntegrationCardInput). Unknown fields are dropped, so a stored definition holds exactly what the code reads.
 * Nothing here talks to the network except the SSRF check of a base URL (name resolution through the shared resolver).
 */
final readonly class Definitions
{
    public const KEY = '/^[a-z][a-z0-9_]{1,30}$/';
    public const ACTION_ROOTS = ['input', 'run', 'step'];
    public const SUBSCRIPTION_ROOTS = ['event'];
    public const CARD_ROOTS = ['resource', 'input'];
    public const RESPONSE_ROOTS = ['body', 'delivery', 'route'];
    private const AUTH_TYPES = ['none', 'api_key', 'bearer', 'basic', 'oauth2_client_credentials', 'hmac'];

    public function __construct(private EgressGuard $guard)
    {
    }

    /**
     * @param array<string, mixed> $b
     *
     * @return array<string, mixed> columns of `Integration`
     */
    public function integration(array $b): array
    {
        $baseUrl = self::text($b, 'baseUrl', 1, 2048);
        $parts = parse_url($baseUrl);
        if ($parts === false || isset($parts['query']) || isset($parts['fragment'])) {
            throw ProblemException::invalid('baseUrl', 'URL without query and fragment');
        }
        $this->url($baseUrl, 'baseUrl');
        $health = self::optText($b, 'healthPath', 500);
        $health === null || ($health !== '' && $health[0] === '/' && !str_starts_with($health, '//')) || throw ProblemException::invalid('healthPath', 'path starting with /');
        $egress = self::list($b, 'egressAllowlist', 20);
        foreach ($egress as $host) {
            is_string($host) && preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/i', $host) === 1 || throw ProblemException::invalid('egressAllowlist', 'host names');
        }
        $headers = is_array($b['defaultHeaders'] ?? null) ? $b['defaultHeaders'] : [];
        count($headers) <= 20 || throw ProblemException::invalid('defaultHeaders', 'at most 20');
        foreach ($headers as $name => $value) {
            is_string($name) && preg_match('/^[A-Za-z0-9-]{1,60}$/', $name) === 1 && !in_array(strtolower($name), Outbound::FORBIDDEN_HEADERS, true) && is_string($value) && strlen($value) <= 1000 && preg_match('/[\r\n\0]/', $value) !== 1 || throw ProblemException::invalid('defaultHeaders', 'header names and values; never Authorization, Cookie, Host');
            Render::problems($value, [], true) === [] || throw ProblemException::invalid('defaultHeaders', 'only {{secret:NAME}}');
        }
        $rate = is_array($b['rateLimit'] ?? null) ? $b['rateLimit'] : [];
        $sso = is_array($b['sso'] ?? null) ? $b['sso'] : [];
        $paths = self::list($sso, 'allowedPaths', 20);
        foreach ($paths as $p) {
            is_string($p) && preg_match('#^/[^\s?\#]*$#', $p) === 1 && !str_contains(rtrim($p, '*'), '*') || throw ProblemException::invalid('sso.allowedPaths', 'paths starting with /, `*` only at the end');
        }
        $scopes = self::list($sso, 'allowedScopes', 20);
        foreach ($scopes as $s) {
            is_string($s) && preg_match('/^[a-z][a-z0-9_:.-]{0,40}$/', $s) === 1 || throw ProblemException::invalid('sso.allowedScopes', 'scope names');
        }
        $auth = $this->auth($b['auth'] ?? null, $baseUrl, array_values($egress));

        return [
            'name' => self::text($b, 'name', 2, 80),
            'description' => self::optText($b, 'description', 1000),
            'templateId' => self::optText($b, 'templateId', 60),
            'baseUrl' => rtrim($baseUrl, '/'),
            'healthPath' => $health,
            'egress' => array_values(array_map('strtolower', $egress)),
            'auth' => $auth,
            'defaultHeaders' => $headers,
            'timeoutSeconds' => self::num($b, 'timeoutSeconds', 1, 30, 10),
            'rateLimit' => ['outboundPerMinute' => self::num($rate, 'outboundPerMinute', 1, 600, 60), 'inboundPerMinute' => self::num($rate, 'inboundPerMinute', 1, 600, 60)],
            'retentionDays' => self::num($b, 'deliveryRetentionDays', 1, 90, 14),
            'sso' => ['enabled' => ($sso['enabled'] ?? false) === true, 'allowedPaths' => array_values($paths), 'allowedScopes' => array_values($scopes), 'ttlSeconds' => self::num($sso, 'ttlSeconds', 10, 60, 60)],
            'enabled' => ($b['enabled'] ?? false) === true,
        ];
    }

    /**
     * @param list<string> $egress
     *
     * @return array<string, mixed>
     */
    public function auth(mixed $a, string $baseUrl, array $egress): array
    {
        is_array($a) && in_array($a['type'] ?? null, self::AUTH_TYPES, true) || throw new ProblemException(422, 'integration.auth_invalid', ['field' => 'type']);
        $type = $a['type'];
        $need = function (string $field, int $max = 200) use ($a): string {
            is_string($a[$field] ?? null) && $a[$field] !== '' && strlen($a[$field]) <= $max || throw new ProblemException(422, 'integration.auth_invalid', ['field' => $field]);

            return $a[$field];
        };
        $secret = static fn (): string => preg_match('/^[a-z][a-z0-9_]{0,31}$/', (string) ($a['secretRef'] ?? '')) === 1 ? (string) $a['secretRef'] : throw new ProblemException(422, 'integration.auth_invalid', ['field' => 'secretRef']);
        switch ($type) {
            case 'none':
                return ['type' => 'none'];
            case 'api_key':
                in_array($a['in'] ?? null, ['header', 'query'], true) || throw new ProblemException(422, 'integration.auth_invalid', ['field' => 'in']);
                $name = $need('name', 80);
                preg_match('/^[A-Za-z0-9._-]{1,80}$/', $name) === 1 && !in_array(strtolower($name), Outbound::FORBIDDEN_HEADERS, true) || throw new ProblemException(422, 'integration.auth_invalid', ['field' => 'name']);

                return ['type' => $type, 'secretRef' => $secret(), 'in' => $a['in'], 'name' => $name];
            case 'bearer':
                return ['type' => $type, 'secretRef' => $secret()];
            case 'basic':
                return ['type' => $type, 'username' => $need('username'), 'secretRef' => $secret()];
            case 'oauth2_client_credentials':
                $tokenUrl = $need('tokenUrl', 2048);
                $this->url($tokenUrl, 'tokenUrl', [strtolower((string) parse_url($baseUrl, PHP_URL_HOST)), ...array_map('strtolower', $egress)]);
                $scopes = $a['scopes'] ?? [];
                is_array($scopes) && count($scopes) <= 20 && array_filter($scopes, static fn ($s) => !is_string($s) || preg_match('/^[\x21\x23-\x5B\x5D-\x7E]{1,100}$/', $s) !== 1) === [] || throw new ProblemException(422, 'integration.auth_invalid', ['field' => 'scopes']);

                return ['type' => $type, 'tokenUrl' => $tokenUrl, 'clientId' => $need('clientId'), 'secretRef' => $secret(), 'scopes' => array_values($scopes)];
            default:
                in_array($a['algorithm'] ?? null, ['hmac-sha256', 'hmac-sha512'], true) || throw new ProblemException(422, 'integration.auth_invalid', ['field' => 'algorithm']);
                $header = $need('header', 80);
                preg_match('/^[A-Za-z0-9-]{1,80}$/', $header) === 1 && !in_array(strtolower($header), Outbound::FORBIDDEN_HEADERS, true) || throw new ProblemException(422, 'integration.auth_invalid', ['field' => 'header']);
                $parts = $a['signedParts'] ?? null;
                is_array($parts) && $parts !== [] && array_filter($parts, static fn ($p) => !in_array($p, ['method', 'path', 'query', 'timestamp', 'body'], true)) === [] || throw new ProblemException(422, 'integration.auth_invalid', ['field' => 'signedParts']);
                $format = $a['signatureFormat'] ?? 'hex';
                in_array($format, ['hex', 'prefixed_hex', 'base64'], true) || throw new ProblemException(422, 'integration.auth_invalid', ['field' => 'signatureFormat']);

                return ['type' => $type, 'algorithm' => $a['algorithm'], 'header' => $header, 'signedParts' => array_values($parts), 'signatureFormat' => $format, 'secretRef' => $secret()];
        }
    }

    /**
     * @param array<string, mixed> $b
     *
     * @return array<string, mixed>
     */
    public function route(array $b, string $integrationKey): array
    {
        $key = self::key($b);
        $v = is_array($b['verification'] ?? null) ? $b['verification'] : throw ProblemException::invalid('verification', 'required');
        in_array($v['type'] ?? null, ['hmac', 'shared_token', 'none'], true) || throw ProblemException::invalid('verification.type', 'hmac, shared_token or none');
        $allow = self::list($b, 'ipAllowlist', 50);
        foreach ($allow as $cidr) {
            is_string($cidr) && Cidr::normalize($cidr) !== null || throw ProblemException::invalid('ipAllowlist', 'IPv4/IPv6 address or CIDR range');
        }
        if ($v['type'] === 'none') {
            $allow !== [] || throw new ProblemException(422, 'integrationroute.verification_required');
            $verification = ['type' => 'none'];
        } else {
            preg_match('/^[a-z][a-z0-9_]{0,31}$/', (string) ($v['secretRef'] ?? '')) === 1 || throw ProblemException::invalid('verification.secretRef', 'secret name');
            $header = self::text($v, 'signatureHeader', 1, 80);
            preg_match('/^[A-Za-z0-9-]{1,80}$/', $header) === 1 || throw ProblemException::invalid('verification.signatureHeader', 'header name');
            $verification = ['type' => $v['type'], 'secretRef' => $v['secretRef'], 'signatureHeader' => $header];
            if ($v['type'] === 'hmac') {
                $format = $v['signatureFormat'] ?? 'prefixed_hex';
                $payload = $v['signedPayload'] ?? 'body';
                $timestamp = $v['timestampHeader'] ?? null;
                in_array($v['algorithm'] ?? 'hmac-sha256', ['hmac-sha256', 'hmac-sha512'], true) && in_array($format, ['hex', 'prefixed_hex', 'base64'], true) && in_array($payload, ['body', 'timestamp_dot_body', 'timestamp_newline_body'], true) || throw ProblemException::invalid('verification', 'algorithm, signatureFormat or signedPayload');
                $timestamp === null || is_string($timestamp) && preg_match('/^[A-Za-z0-9-]{1,80}$/', $timestamp) === 1 || throw ProblemException::invalid('verification.timestampHeader', 'header name');
                $payload === 'body' || $timestamp !== null || throw ProblemException::invalid('verification.timestampHeader', 'required for a signature over a timestamp');
                $prefix = (string) ($v['signaturePrefix'] ?? 'sha256=');
                strlen($prefix) <= 20 && preg_match('/^[A-Za-z0-9=_:-]*$/', $prefix) === 1 || throw ProblemException::invalid('verification.signaturePrefix', 'at most 20 characters');
                $verification += ['algorithm' => $v['algorithm'] ?? 'hmac-sha256', 'signatureFormat' => $format, 'signaturePrefix' => $prefix, 'signedPayload' => $payload, 'timestampHeader' => $timestamp, 'toleranceSeconds' => self::num($v, 'toleranceSeconds', 30, 3600, 300)];
            }
        }
        $dedupe = $b['dedupeKeyPath'] ?? null;
        $dedupe === null || is_string($dedupe) && JsonPath::valid($dedupe) || throw ProblemException::invalid('dedupeKeyPath', 'JSONPath');
        $schema = $b['payloadSchema'] ?? null;
        $schema === null || is_array($schema) && Schema::supported($schema) && strlen((string) json_encode($schema)) <= 20000 || throw ProblemException::invalid('payloadSchema', 'JSON Schema without $ref');
        $mapping = is_array($b['mapping'] ?? null) ? $b['mapping'] : [];
        $params = is_array($mapping['params'] ?? null) ? $mapping['params'] : [];
        count($params) <= 40 || throw ProblemException::invalid('mapping.params', 'at most 40');
        foreach ($params as $name => $path) {
            is_string($name) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $name) === 1 && is_string($path) && JsonPath::valid($path) || throw ProblemException::invalid('mapping.params', 'name to JSONPath');
        }
        $required = self::list($mapping, 'required', 40);
        foreach ($required as $name) {
            is_string($name) && isset($params[$name]) || throw ProblemException::invalid('mapping.required', 'names of mapped parameters');
        }
        $resolve = [];
        foreach (self::list($mapping, 'resolve', 5) as $r) {
            is_array($r) && isset($params[$r['param'] ?? '']) && in_array($r['resourceType'] ?? null, ExternalRefs::TYPES, true) || throw ProblemException::invalid('mapping.resolve', 'param and resourceType');
            $resolve[] = ['param' => $r['param'], 'resourceType' => $r['resourceType']];
        }
        $severity = $mapping['severity'] ?? 'info';
        in_array($severity, ['info', 'warning', 'critical'], true) || throw ProblemException::invalid('mapping.severity', 'info, warning or critical');
        $response = is_array($b['response'] ?? null) ? $b['response'] : [];
        Render::problems($response['body'] ?? null, self::RESPONSE_ROOTS) === [] || throw ProblemException::invalid('response.body', 'placeholders body.*, delivery.id, route.key');
        $rate = $b['rateLimitPerMinute'] ?? null;
        $rate === null || is_int($rate) && $rate >= 1 && $rate <= 600 || throw ProblemException::invalid('rateLimitPerMinute', '1-600');

        return [
            'key' => $key,
            'description' => self::optText($b, 'description', 500),
            'verification' => $verification,
            'ipAllowlist' => array_values(array_map(static fn ($c) => Cidr::normalize($c), $allow)),
            'dedupeKeyPath' => $dedupe,
            'dedupeWindowMinutes' => self::num($b, 'dedupeWindowMinutes', 1, 10080, 1440),
            'maxBodyBytes' => self::num($b, 'maxBodyBytes', 256, 1048576, 262144),
            'rateLimitPerMinute' => $rate,
            'payloadSchema' => $schema,
            'mapping' => ['params' => $params, 'required' => array_values($required), 'resolve' => $resolve, 'severity' => $severity],
            'response' => ['status' => self::num($response, 'status', 200, 299, 202)] + (array_key_exists('body', $response) ? ['body' => $response['body']] : []),
        ];
    }

    /**
     * @param array<string, mixed> $b
     *
     * @return array<string, mixed>
     */
    public function action(array $b): array
    {
        $key = self::key($b);
        in_array($b['method'] ?? null, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) || throw ProblemException::invalid('method', 'GET, POST, PUT, PATCH or DELETE');
        $path = self::text($b, 'pathTemplate', 1, 500);
        $path[0] === '/' && !str_starts_with($path, '//') && !str_contains($path, '://') && !str_contains($path, '\\') || throw new ProblemException(422, 'integrationaction.template_invalid', ['field' => 'pathTemplate', 'reason' => 'host_in_path']);
        $query = is_array($b['query'] ?? null) ? $b['query'] : [];
        $headers = is_array($b['headers'] ?? null) ? $b['headers'] : [];
        count($query) <= 30 && count($headers) <= 20 || throw ProblemException::invalid('query', 'at most 30 query entries and 20 headers');
        foreach ($query as $name => $value) {
            is_string($name) && preg_match('/^[A-Za-z0-9_.\[\]-]{1,80}$/', $name) === 1 && is_string($value) && strlen($value) <= 1000 || throw ProblemException::invalid('query', 'names and text templates');
        }
        foreach ($headers as $name => $value) {
            is_string($name) && preg_match('/^[A-Za-z0-9-]{1,60}$/', $name) === 1 && !in_array(strtolower($name), Outbound::FORBIDDEN_HEADERS, true) && is_string($value) && strlen($value) <= 1000 || throw ProblemException::invalid('headers', 'never Authorization, Cookie, Host');
        }
        $body = $b['body'] ?? null;
        strlen((string) json_encode($body)) <= 50000 || throw ProblemException::invalid('body', 'at most 50 KB');
        foreach (['pathTemplate' => $path, 'query' => $query, 'headers' => $headers, 'body' => $body, 'idempotencyKeyTemplate' => $b['idempotencyKeyTemplate'] ?? null] as $field => $tpl) {
            if (Render::problems($tpl, self::ACTION_ROOTS, false) !== []) {
                throw new ProblemException(422, 'integrationaction.template_invalid', ['field' => $field, 'reason' => 'placeholder']);
            }
        }
        $contentType = $b['bodyContentType'] ?? 'json';
        in_array($contentType, ['json', 'form'], true) && ($contentType === 'json' || $body === null || is_array($body)) || throw ProblemException::invalid('bodyContentType', 'json or form (form needs an object)');
        $inputSchema = $b['inputSchema'] ?? null;
        $inputSchema === null || is_array($inputSchema) && Schema::supported($inputSchema) || throw ProblemException::invalid('inputSchema', 'JSON Schema without $ref');
        $mapping = is_array($b['responseMapping'] ?? null) ? $b['responseMapping'] : [];
        count($mapping) <= 40 || throw ProblemException::invalid('responseMapping', 'at most 40');
        foreach ($mapping as $name => $p) {
            is_string($name) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $name) === 1 && is_string($p) && JsonPath::valid($p) || throw ProblemException::invalid('responseMapping', 'name to JSONPath');
        }
        $success = $b['successStatus'] ?? [];
        is_array($success) && array_filter($success, static fn ($s) => !is_int($s) || $s < 200 || $s > 299) === [] || throw ProblemException::invalid('successStatus', '2xx codes');
        $sideEffects = $b['sideEffects'] ?? null;
        in_array($sideEffects, ['read', 'write'], true) || throw ProblemException::invalid('sideEffects', 'read or write');
        $idempotency = $b['idempotencyKeyTemplate'] ?? null;
        $idempotency === null || is_string($idempotency) && strlen($idempotency) <= 200 || throw ProblemException::invalid('idempotencyKeyTemplate', 'text template');
        $retries = is_array($b['retries'] ?? null) ? $b['retries'] : [];
        $max = self::num($retries, 'max', 0, 5, 0);
        $on = $retries['on'] ?? ['timeout', 'transport', 'http_5xx', 'http_429'];
        is_array($on) && array_filter($on, static fn ($o) => !in_array($o, ['timeout', 'transport', 'http_5xx', 'http_429'], true)) === [] || throw ProblemException::invalid('retries.on', 'timeout, transport, http_5xx, http_429');
        if ($max > 0 && $sideEffects === 'write' && ($idempotency === null || $idempotency === '')) {
            throw new ProblemException(422, 'integrationaction.retry_unsafe');
        }
        $name = self::optText($b, 'name', 80);

        return [
            'key' => $key,
            'name' => $name ?? $key,
            'description' => self::optText($b, 'description', 500),
            'method' => $b['method'],
            'pathTemplate' => $path,
            'query' => $query,
            'headers' => $headers,
            'bodyContentType' => $contentType,
            'body' => $body,
            'inputSchema' => $inputSchema,
            'responseMapping' => $mapping,
            'successStatus' => array_values($success),
            'idempotencyKeyTemplate' => $idempotency === '' ? null : $idempotency,
            'idempotencyHeader' => self::optText($b, 'idempotencyHeader', 60) ?? 'Idempotency-Key',
            'retries' => ['max' => $max, 'backoffSeconds' => self::num($retries, 'backoffSeconds', 1, 600, 5), 'on' => array_values($on)],
            'timeoutSeconds' => isset($b['timeoutSeconds']) ? self::num($b, 'timeoutSeconds', 1, 30, 10) : null,
            'responseMaxBytes' => self::num($b, 'responseMaxBytes', 1024, 1048576, 1048576),
            'sideEffects' => $sideEffects,
            'safeForAutomations' => $sideEffects === 'write' && ($b['safeForAutomations'] ?? false) === true,
        ];
    }

    /**
     * @param array<string, mixed> $b
     *
     * @return array<string, mixed>
     */
    public function subscription(array $b, string $integrationKey): array
    {
        $name = self::text($b, 'name', 2, 80);
        $pattern = self::text($b, 'eventPattern', 1, 160);
        preg_match('/^(\*|[a-z][a-z0-9_]*(\.[a-z0-9_]+)*(\.\*)?)$/', $pattern) === 1 || throw ProblemException::invalid('eventPattern', 'event key, prefix with .* or *');
        $loop = 'integration.'.$integrationKey.'.';
        // Loop protection: an integration never subscribes to its own events (nor to a pattern that covers them)
        if ($pattern === '*' || str_starts_with($pattern, $loop) || (str_ends_with($pattern, '.*') && str_starts_with($loop, substr($pattern, 0, -1)))) {
            throw new ProblemException(422, 'integrationsubscription.loop', ['pattern' => $pattern]);
        }
        $filter = is_array($b['filter'] ?? null) ? $b['filter'] : [];
        in_array($filter['minSeverity'] ?? 'info', ['info', 'warning', 'critical'], true) || throw ProblemException::invalid('filter.minSeverity', 'info, warning or critical');
        $params = is_array($filter['params'] ?? null) ? $filter['params'] : [];
        count($params) <= 10 && array_filter($params, static fn ($v, $k) => !is_string($k) || !is_scalar($v), ARRAY_FILTER_USE_BOTH) === [] || throw ProblemException::invalid('filter.params', 'at most 10 scalar values');
        $target = is_array($b['target'] ?? null) ? $b['target'] : [];
        $actionKey = $target['actionKey'] ?? null;
        $rawPath = $target['rawPath'] ?? null;
        ($actionKey === null) !== ($rawPath === null) || throw ProblemException::invalid('target', 'exactly one of actionKey or rawPath');
        $actionKey === null || is_string($actionKey) && preg_match(self::KEY, $actionKey) === 1 || throw ProblemException::invalid('target.actionKey', 'key');
        $rawPath === null || is_string($rawPath) && $rawPath !== '' && $rawPath[0] === '/' && !str_starts_with($rawPath, '//') && !str_contains($rawPath, '://') && preg_match('/[\s\\\\]/', $rawPath) !== 1 && strlen($rawPath) <= 500 || throw ProblemException::invalid('target.rawPath', 'path starting with /');
        $transform = $b['transform'] ?? null;
        $transform === null || is_array($transform) && strlen((string) json_encode($transform)) <= 20000 || throw ProblemException::invalid('transform', 'object');
        Render::problems($transform, self::SUBSCRIPTION_ROOTS) === [] || throw new ProblemException(422, 'integrationaction.template_invalid', ['field' => 'transform', 'reason' => 'placeholder']);

        return [
            'name' => $name,
            'eventPattern' => $pattern,
            'filter' => array_filter(['customerId' => $filter['customerId'] ?? null, 'subscriptionId' => $filter['subscriptionId'] ?? null, 'minSeverity' => $filter['minSeverity'] ?? null, 'params' => $params === [] ? null : $params], static fn ($v) => $v !== null),
            'target' => $actionKey === null ? ['rawPath' => $rawPath] : ['actionKey' => $actionKey],
            'transform' => $transform,
        ];
    }

    /**
     * @param array<string, mixed> $b
     *
     * @return array<string, mixed>
     */
    public function card(array $b): array
    {
        $key = self::key($b);
        $title = $b['title'] ?? null;
        is_array($title) && isset($title['en']) || is_array($title) && isset($title['de']) || throw ProblemException::invalid('title', 'localized text');
        foreach ($title as $lang => $text) {
            is_string($lang) && preg_match('/^[a-z]{2}$/', $lang) === 1 && is_string($text) && mb_strlen($text) <= 100 || throw ProblemException::invalid('title', 'localized text');
        }
        $type = $b['type'] ?? 'card';
        in_array($type, ['card', 'list'], true) || throw ProblemException::invalid('type', 'card or list');
        in_array($b['placement'] ?? null, ['customer_overview', 'subscription_detail', 'project_detail'], true) || throw ProblemException::invalid('placement', 'customer_overview, subscription_detail or project_detail');
        $fields = is_array($b['fields'] ?? null) ? $b['fields'] : [];
        isset($fields['title']) || throw ProblemException::invalid('fields.title', 'required');
        $outFields = [];
        foreach (['title', 'value', 'status', 'link'] as $f) {
            if (isset($fields[$f])) {
                is_string($fields[$f]) && JsonPath::valid($fields[$f]) || throw ProblemException::invalid('fields.'.$f, 'JSONPath');
                $outFields[$f] = $fields[$f];
            }
        }
        $items = $b['itemsPath'] ?? null;
        $items === null || is_string($items) && JsonPath::valid($items) || throw ProblemException::invalid('itemsPath', 'JSONPath');
        $statusMap = is_array($b['statusMap'] ?? null) ? $b['statusMap'] : [];
        foreach ($statusMap as $from => $to) {
            in_array($to, ['ok', 'info', 'warning', 'critical', 'neutral'], true) && is_scalar($from) || throw ProblemException::invalid('statusMap', 'ok, info, warning, critical or neutral');
        }
        $input = is_array($b['actionInput'] ?? null) ? $b['actionInput'] : [];
        Render::problems($input, self::CARD_ROOTS) === [] || throw new ProblemException(422, 'integrationaction.template_invalid', ['field' => 'actionInput', 'reason' => 'placeholder']);
        $cap = $b['visibilityCapability'] ?? null;
        $cap === null || is_string($cap) && preg_match('/^[a-z]+\.[a-z_]+$/', $cap) === 1 || throw ProblemException::invalid('visibilityCapability', 'capability');
        $actionKey = self::text($b, 'actionKey', 1, 31);

        return [
            'key' => $key, 'title' => $title, 'type' => $type, 'placement' => $b['placement'], 'actionKey' => $actionKey, 'actionInput' => $input,
            'cacheTtlSeconds' => self::num($b, 'cacheTtlSeconds', 0, 3600, 60), 'itemsPath' => $items, 'fields' => $outFields, 'statusMap' => $statusMap, 'visibilityCapability' => $cap,
        ];
    }

    /** Secret names an integration definition and its routes refer to, with where they are used */
    public static function secretUsage(array $auth, array $defaultHeaders, array $routes): array
    {
        $use = [];
        isset($auth['secretRef']) && $use[$auth['secretRef']][] = 'auth';
        foreach (Render::secretNames($defaultHeaders) as $n) {
            $use[$n][] = 'defaultHeaders';
        }
        foreach ($routes as $key => $def) {
            isset($def['verification']['secretRef']) && $use[$def['verification']['secretRef']][] = 'route:'.$key;
        }

        return $use;
    }

    /** @throws ProblemException `422 integration.url_forbidden` */
    private function url(string $url, string $field, array $hosts = []): void
    {
        try {
            $this->guard->check($url, $hosts);
        } catch (UnsafeEgress $e) {
            throw new ProblemException(422, 'integration.url_forbidden', ['field' => $field, 'reason' => $e->reason]);
        }
    }

    /** @param array<string, mixed> $b */
    private static function key(array $b): string
    {
        $key = $b['key'] ?? null;
        is_string($key) && preg_match(self::KEY, $key) === 1 || throw ProblemException::invalid('key', '^[a-z][a-z0-9_]{1,30}$');

        return $key;
    }

    /** @param array<string, mixed> $b */
    private static function text(array $b, string $field, int $min, int $max): string
    {
        $v = $b[$field] ?? null;
        is_string($v) && mb_strlen(trim($v)) >= $min && mb_strlen($v) <= $max || throw ProblemException::invalid($field, "text of {$min}-{$max} characters");

        return trim($v);
    }

    /** @param array<string, mixed> $b */
    private static function optText(array $b, string $field, int $max): ?string
    {
        $v = $b[$field] ?? null;
        $v === null || is_string($v) && mb_strlen($v) <= $max || throw ProblemException::invalid($field, "at most {$max} characters");

        return $v === null || trim($v) === '' ? null : trim($v);
    }

    /** @param array<string, mixed> $b */
    private static function num(array $b, string $field, int $min, int $max, int $default): int
    {
        $v = $b[$field] ?? $default;
        is_int($v) && $v >= $min && $v <= $max || throw ProblemException::invalid($field, "integer {$min}-{$max}");

        return $v;
    }

    /**
     * @param array<string, mixed> $b
     *
     * @return array<mixed>
     */
    private static function list(array $b, string $field, int $max): array
    {
        $v = $b[$field] ?? [];
        is_array($v) && count($v) <= $max || throw ProblemException::invalid($field, "at most {$max} entries");

        return $v;
    }
}
