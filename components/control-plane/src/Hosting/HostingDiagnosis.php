<?php

declare(strict_types=1);

namespace App\Hosting;

use App\Diagnosis\Diagnoser;

/**
 * Error states of the hosting area (contracts/error-states.md: certificates, DNS, mail, ingress, packages) as `ErrorDiagnosis`.
 * Same shape as `Diagnoser`; codes that are not listed here fall through to it (`unknown`: ask for help).
 */
final class HostingDiagnosis
{
    /** error state => [action id, operation id, method, path template]; `{x}` is filled from the context */
    private const NEXT = [
        'certificate.dns_not_pointing' => ['domain.dns_change', null, null, null],
        'certificate.rate_limited' => ['certificate.wait', null, null, null],
        'certificate.caa_forbids' => ['dns.record.create', 'createDnsRecord', 'POST', '/dns/zones/{zoneId}/records'],
        'certificate.dns01_failed' => ['dns.provider.test', 'testDnsProvider', 'POST', '/dns/providers/{dnsProviderId}/test'],
        'certificate.expiring' => ['certificate.renew', 'renewCertificate', 'POST', '/certificates/{certificateId}/renew'],
        'certificate.expired' => ['certificate.renew', 'renewCertificate', 'POST', '/certificates/{certificateId}/renew'],
        'dns.delegation_mismatch' => ['dns.zone.check', 'checkDnsZone', 'POST', '/dns/zones/{zoneId}/check'],
        'dns.dnssec_ds_missing' => ['dns.zone.check', 'checkDnsZone', 'POST', '/dns/zones/{zoneId}/check'],
        'dns.sync_lag' => ['dns.zone.sync', 'syncDnsZone', 'POST', '/dns/zones/{zoneId}/sync'],
        'dns.provider_auth_failed' => ['dns.provider.test', 'testDnsProvider', 'POST', '/dns/providers/{dnsProviderId}/test'],
        'dns.record_conflict' => ['dns.record.update', 'updateDnsRecord', 'PATCH', '/dns/zones/{zoneId}/records/{recordId}'],
        'mail.rdns_missing' => ['mail.server.check', 'checkMailServer', 'POST', '/mail/servers/{mailServerId}/check'],
        'mail.spf_invalid' => ['mail.dns.publish', 'publishMailDomainDns', 'POST', '/mail/domains/{mailDomainId}/dns'],
        'mail.dkim_missing' => ['mail.dns.publish', 'publishMailDomainDns', 'POST', '/mail/domains/{mailDomainId}/dns'],
        'mail.dmarc_missing' => ['mail.dns.publish', 'publishMailDomainDns', 'POST', '/mail/domains/{mailDomainId}/dns'],
        'mail.incoming_unreachable' => ['mail.public_address', null, null, null],
        'mail.port25_blocked' => ['mail.server.update', 'updateMailServer', 'PATCH', '/mail/servers/{mailServerId}'],
        'mail.server_offline' => ['mail.server.check', 'checkMailServer', 'POST', '/mail/servers/{mailServerId}/check'],
        'ingress.tunnel_down' => ['ingress.test', 'testIngress', 'POST', '/system/ingress/test'],
        'ingress.token_invalid' => ['ingress.update', 'updateIngress', 'PUT', '/system/ingress'],
        'package.integrity_mismatch' => ['package.install', 'installProjectPackage', 'POST', '/projects/{projectId}/packages'],
        'package.source_unreachable' => ['store.source.sync', 'syncStoreSource', 'POST', '/system/store/sources/{storeSourceId}/sync'],
    ];

    /** @return list<string> */
    public static function states(): array
    {
        return array_keys(self::NEXT);
    }

    /**
     * @param array<string, scalar|null> $params
     * @param array<string, string>      $context ids for the path of the next step
     * @param list<array<string, mixed>> $evidence
     *
     * @return array<string, mixed>
     */
    public static function of(string $code, array $params = [], array $context = [], array $evidence = []): array
    {
        if (!isset(self::NEXT[$code])) {
            return Diagnoser::diagnose($code, $params, $evidence, $context);
        }
        [$action, $operationId, $method, $path] = self::NEXT[$code];
        // a path whose ids are not known (e.g. a zone that is not managed here) is never offered as a call: `/dns/zones//sync` would only fail
        $resolved = $path === null ? null : preg_replace_callback('/\{(\w+)\}/', static fn (array $m) => ($context[$m[1]] ?? '') !== '' ? $context[$m[1]] : $m[0], $path);
        $callable = $operationId !== null && $resolved !== null && !str_contains($resolved, '{');

        return [
            'state' => $code,
            'causeKey' => "error_state.{$code}.cause",
            'params' => $params === [] ? new \stdClass() : $params,
            'evidence' => array_values($evidence),
            'nextStep' => [
                'actionId' => $action,
                'key' => "error_state.{$code}.next",
                'params' => new \stdClass(),
                'call' => !$callable ? null : ['operationId' => $operationId, 'method' => $method, 'body' => new \stdClass(), 'path' => $resolved],
            ],
        ];
    }
}
