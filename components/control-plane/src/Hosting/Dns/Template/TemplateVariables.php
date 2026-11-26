<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Template;

use App\Api\ProblemException;
use App\Domain\DnsTarget;
use App\Entity\MailServer;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The variables of template rules, resolved on the server only: `{{DOMAIN}}` (the host the template is assigned to), `{{HOSTNAME}}` (the name of the record),
 * `{{ROOT_DOMAIN}}` (the zone), `{{SERVER_IPV4}}`, `{{SERVER_IPV6}}`, `{{MAIL_HOST}}` (default mail server), `{{TUNNEL_TARGET}}` (Cloudflare Tunnel).
 * A variable without a value is an error (`422 dns.template_variable_unresolved`): nothing is synchronized with a guess.
 */
final readonly class TemplateVariables
{
    public function __construct(private DnsTarget $target, private EntityManagerInterface $em)
    {
    }

    /** @return array<string, string|null> the values that do not depend on the record */
    public function server(): array
    {
        $mail = $this->em->getRepository(MailServer::class)->findOneBy(['isDefault' => true]) ?? $this->em->getRepository(MailServer::class)->findOneBy([]);

        return ['SERVER_IPV4' => $this->target->ipv4(), 'SERVER_IPV6' => $this->target->ipv6(), 'MAIL_HOST' => $mail?->getHostname(), 'TUNNEL_TARGET' => $this->target->tunnelTarget()];
    }

    /**
     * @param array<string, string|null> $server `server()`
     *
     * @throws ProblemException `dns.template_variable_unresolved`
     */
    public function substitute(string $text, array $server, string $domain, string $hostname, string $root): string
    {
        $values = $server + ['DOMAIN' => $domain, 'HOSTNAME' => $hostname, 'ROOT_DOMAIN' => $root];

        return (string) preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', static function (array $m) use ($values): string {
            $value = $values[$m[1]] ?? null;

            return $value !== null && $value !== '' ? $value : throw new ProblemException(422, 'dns.template_variable_unresolved', ['variable' => $m[1]]);
        }, $text);
    }
}
