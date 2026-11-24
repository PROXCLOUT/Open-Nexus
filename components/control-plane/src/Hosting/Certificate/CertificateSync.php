<?php

declare(strict_types=1);

namespace App\Hosting\Certificate;

use App\Entity\Certificate;
use App\Event\Events;
use App\Hosting\HostingDiagnosis;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use Doctrine\ORM\EntityManagerInterface;

/** Brings the status of a certificate in line with what the edge reports (`edge.cert.status`) and raises the events. */
final readonly class CertificateSync
{
    private const REASONS = ['dns_not_pointing', 'rate_limited', 'caa_forbids', 'dns01_failed', 'unreachable', 'other'];

    public function __construct(private EntityManagerInterface $em, private Cells $cells, private Events $events)
    {
    }

    /** Reads the status from the edge of the certificate's node; a certificate without environment (node unknown) is left alone. @return bool whether the edge knew it */
    public function refresh(Certificate $certificate, bool $renewal = false): bool
    {
        $environment = $certificate->getEnvironment();
        if ($environment === null) {
            return false;
        }
        $certs = $this->cells->client($environment)->call('edge.cert.status', ['host' => $certificate->getHostname()])['certs'] ?? [];
        $entry = $certs[0] ?? null;
        if ($entry === null) {
            return false;
        }
        $this->apply($certificate, $entry, $renewal);

        return true;
    }

    /** @param array<string, mixed> $entry one element of `certs` */
    public function apply(Certificate $certificate, array $entry, bool $renewal = false): void
    {
        $before = $certificate->getStatus();
        $status = in_array($entry['status'] ?? '', ['pending', 'issued', 'renewing', 'failed', 'expired'], true) ? $entry['status'] : 'pending';
        $error = $entry['lastError'] ?? null;
        $code = is_array($error) ? preg_replace('/^acme\./', '', (string) ($error['code'] ?? 'other')) : null;
        $diagnosis = $code === null ? null : HostingDiagnosis::of('certificate.'.$code, ['hostname' => $certificate->getHostname(), 'detail' => (string) ($error['detail'] ?? '')], ['certificateId' => $certificate->getId()]);
        $next = $code === 'rate_limited' ? new \DateTimeImmutable('+1 hour') : null;
        $certificate->record($status, $this->time($entry['notBefore'] ?? null), $this->time($entry['notAfter'] ?? null), $diagnosis, $code, $next);
        $this->em->flush();

        $ids = ['customerId' => $certificate->customerId(), 'subscriptionId' => (string) $certificate->subscriptionId()];
        $host = $certificate->getHostname();
        if ($status === 'issued' && $before !== 'issued') {
            $notAfter = $certificate->toArray(null, [])['notAfter'];
            $renewal
                ? $this->events->publish('certificate.renewed', ['hostname' => $host, 'notAfter' => $notAfter], $ids, 'certificate.renewed:'.$certificate->getId().':'.$notAfter)
                : $this->events->publish('certificate.issued', ['hostname' => $host, 'issuer' => $certificate->getIssuer()], $ids, 'certificate.issued:'.$certificate->getId());
        } elseif ($status === 'failed') {
            $reason = in_array($code, self::REASONS, true) ? $code : 'other';
            $this->events->publish('certificate.issue_failed', ['hostname' => $host, 'issuer' => $certificate->getIssuer(), 'reason' => $reason], $ids, 'certificate.issue_failed:'.$certificate->getId().':'.date('Ymd'));
        } elseif ($status === 'expired' && $before !== 'expired') {
            $this->events->publish('certificate.expired', ['hostname' => $host], $ids, 'certificate.expired:'.$certificate->getId().':'.date('Ymd'));
        }
    }

    /** @return bool true when refresh worked, false when the edge is not reachable (the stored status stays) */
    public function tryRefresh(Certificate $certificate): bool
    {
        try {
            return $this->refresh($certificate);
        } catch (NexusdException) {
            return false;
        }
    }

    private function time(mixed $value): ?\DateTimeImmutable
    {
        try {
            return is_string($value) && $value !== '' ? new \DateTimeImmutable($value) : null;
        } catch (\Exception) {
            return null;
        }
    }
}
