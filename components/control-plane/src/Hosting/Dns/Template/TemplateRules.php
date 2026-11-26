<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Template;

use App\Api\ProblemException;
use App\Hosting\Dns\RecordData;

/**
 * Validation and normal form of the record rules of a template, and the built-in templates (ADR-0025 §4).
 * A rule: `type`, `name` (relative to the target host: `@`, `www`, `*`), `content` (with variables), `ttl`, `priority`, `weight`, `port`, `proxied`, `comment`, `scope`, `hosts`.
 */
final class TemplateRules
{
    public const SCOPES = ['apex', 'all_subdomains', 'selected_subdomains', 'specific_hostname'];
    public const VARIABLES = ['DOMAIN', 'HOSTNAME', 'ROOT_DOMAIN', 'SERVER_IPV4', 'SERVER_IPV6', 'MAIL_HOST', 'TUNNEL_TARGET'];
    /** Types that need an explicit target: never blindly inherited by every subdomain (MX, SPF/DKIM/DMARC/verification TXT, CAA, delegation, services) */
    private const EXPLICIT_ONLY = ['MX', 'TXT', 'CAA', 'NS', 'SRV'];

    /**
     * @param array<mixed> $rules the rules of the request
     *
     * @return list<array<string, mixed>>
     */
    public static function normalize(array $rules): array
    {
        $out = [];
        foreach (array_values($rules) as $i => $rule) {
            is_array($rule) || throw self::invalid("records.{$i}", 'object');
            $type = $rule['type'] ?? null;
            in_array($type, RecordData::TYPES, true) || throw self::invalid("records.{$i}.type", 'one of: '.implode(', ', RecordData::TYPES));
            $name = strtolower(trim((string) ($rule['name'] ?? '')));
            preg_match('/^(@|\*|[a-z0-9_*]([a-z0-9_.*-]{0,251}[a-z0-9_])?)$/', $name) === 1 || throw self::invalid("records.{$i}.name", 'relative name, @ or *');
            $content = (string) ($rule['content'] ?? '');
            ($content !== '' && strlen($content) <= 2048) || throw self::invalid("records.{$i}.content", 'required');
            $scope = $rule['scope'] ?? null;
            in_array($scope, self::SCOPES, true) || throw self::invalid("records.{$i}.scope", 'one of: '.implode(', ', self::SCOPES));
            if ($scope === 'all_subdomains' && in_array($type, self::EXPLICIT_ONLY, true)) {
                throw new ProblemException(422, 'dns.template_scope_forbidden', ['field' => "records.{$i}.scope", 'type' => $type]);
            }
            $type === 'NS' && $name === '@' && throw self::invalid("records.{$i}.name", 'no NS at the host itself');
            $hosts = [];
            foreach ((array) ($rule['hosts'] ?? []) as $h) {
                $h = strtolower(trim((string) $h));
                preg_match('/^[a-z0-9_]([a-z0-9_.-]{0,251}[a-z0-9_])?$/', $h) === 1 || throw self::invalid("records.{$i}.hosts", 'hostnames');
                $hosts[] = $h;
            }
            in_array($scope, ['selected_subdomains', 'specific_hostname'], true) && $hosts === [] && throw self::invalid("records.{$i}.hosts", 'required');
            in_array($scope, ['apex', 'all_subdomains'], true) && $hosts = [];
            foreach (['content', 'name', 'comment'] as $field) {
                preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', (string) ($rule[$field] ?? ''), $m);
                foreach ($m[1] as $variable) {
                    in_array($variable, self::VARIABLES, true) || throw self::invalid("records.{$i}.{$field}", 'unknown variable '.$variable);
                }
            }
            $int = static fn (string $k, int $min, int $max): ?int => isset($rule[$k]) ? (is_int($rule[$k]) && $rule[$k] >= $min && $rule[$k] <= $max ? $rule[$k] : throw self::invalid("records.{$i}.{$k}", "integer {$min}-{$max}")) : null;
            $priority = $int('priority', 0, 65535);
            $weight = $int('weight', 0, 65535);
            $port = $int('port', 1, 65535);
            $type === 'MX' && $priority === null && throw self::invalid("records.{$i}.priority", 'required');
            $type === 'SRV' && ($priority === null || $weight === null || $port === null) && throw self::invalid("records.{$i}.priority", 'priority, weight and port required');
            $proxied = $rule['proxied'] ?? null;
            ($proxied === null || is_bool($proxied)) || throw self::invalid("records.{$i}.proxied", 'boolean');
            $proxied !== null && !in_array($type, ['A', 'AAAA', 'CNAME'], true) && throw self::invalid("records.{$i}.proxied", 'A, AAAA or CNAME only');
            $comment = isset($rule['comment']) && $rule['comment'] !== '' ? mb_substr((string) $rule['comment'], 0, 200) : null;
            $out[] = [
                'type' => $type, 'name' => $name, 'content' => $content, 'ttl' => $int('ttl', 30, 86400), 'priority' => in_array($type, ['MX', 'SRV'], true) ? $priority : null,
                'weight' => $type === 'SRV' ? $weight : null, 'port' => $type === 'SRV' ? $port : null, 'proxied' => $proxied, 'comment' => $comment, 'scope' => $scope, 'hosts' => $hosts,
            ];
        }

        return $out;
    }

    public static function invalid(string $field, string $reason): ProblemException
    {
        return new ProblemException(422, 'dns.template_invalid', ['field' => $field, 'reason' => $reason]);
    }

    /**
     * The built-in templates (global, unchangeable, copyable). Mail administration keeps SPF, DKIM and DMARC (protected records): the mail template
     * therefore only adds MX and the client auto-configuration hosts.
     *
     * @return array<string, array{name: string, description: string, records: list<array<string, mixed>>}> kind => template
     */
    public static function builtins(): array
    {
        $rule = static fn (string $type, string $name, string $content, string $scope = 'apex', array $more = []): array => ['type' => $type, 'name' => $name, 'content' => $content, 'scope' => $scope] + $more;
        $web = [
            $rule('A', '@', '{{SERVER_IPV4}}'),
            $rule('CNAME', 'www', '{{DOMAIN}}'),
        ];

        return [
            'standard' => ['name' => 'Standard-Hosting', 'description' => 'Domain und www zeigen auf diesen Server (A-Eintrag und www-CNAME).', 'records' => $web],
            'wordpress' => ['name' => 'WordPress', 'description' => 'Wie Standard-Hosting für eine WordPress-Website; www leitet auf die Hauptdomain.', 'records' => $web],
            'mail' => ['name' => 'Mail', 'description' => 'MX auf den Standard-Mailserver und Auto-Konfiguration für Mail-Programme. SPF, DKIM und DMARC setzt die Mail-Verwaltung selbst.', 'records' => [
                $rule('MX', '@', '{{MAIL_HOST}}', 'apex', ['priority' => 10]),
                $rule('CNAME', 'autoconfig', '{{MAIL_HOST}}'),
                $rule('CNAME', 'autodiscover', '{{MAIL_HOST}}'),
            ]],
            'static' => ['name' => 'Statische Website', 'description' => 'Wie Standard-Hosting, zusätzlich darf nur Let\'s Encrypt Zertifikate ausstellen (CAA).', 'records' => [...$web, $rule('CAA', '@', '0 issue "letsencrypt.org"')]],
            'tunnel' => ['name' => 'Cloudflare-Tunnel', 'description' => 'Domain und www zeigen auf den Cloudflare Tunnel (CNAME, über Cloudflare geleitet).', 'records' => [
                $rule('CNAME', '@', '{{TUNNEL_TARGET}}', 'apex', ['proxied' => true]),
                $rule('CNAME', 'www', '{{TUNNEL_TARGET}}', 'apex', ['proxied' => true]),
            ]],
        ];
    }
}
