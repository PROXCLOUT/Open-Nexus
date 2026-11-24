<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\MailAlias;
use App\Entity\MailDomain;
use App\Entity\Mailbox;
use App\Hosting\HostingErrors;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class MailAliasController extends ApiController
{
    private const LOCAL = '/^([a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?|\*)$/';

    public function __construct(private readonly EntityManagerInterface $em, private readonly Access $access, private readonly MailDomains $domains, private readonly \App\Hosting\Platform $platform)
    {
    }

    #[Op('GET', '/mail/domains/{mailDomainId}/aliases', 'listMailAliases', 'mail.read')]
    public function list(string $mailDomainId, Request $request): JsonResponse
    {
        $domain = $this->access->load(MailDomain::class, $mailDomainId);
        $qb = $this->em->createQueryBuilder()->select('a')->from(MailAlias::class, 'a')->where('a.domain = :d')->setParameter('d', $domain);

        return $this->json(Page::from($request)->query($qb, 'a', ['a.source'], ['source' => 'a.source', 'createdAt' => 'a.createdAt'], 'source', static fn (MailAlias $a) => $a->toArray()));
    }

    #[Op('POST', '/mail/domains/{mailDomainId}/aliases', 'createMailAlias', 'mail.manage')]
    public function create(string $mailDomainId, Request $request): JsonResponse
    {
        $domain = $this->usable($this->access->load(MailDomain::class, $mailDomainId));
        $b = Body::from($request);
        $source = strtolower($b->string('source', 1, 64));
        preg_match(self::LOCAL, $source) === 1 || throw ProblemException::invalid('source', 'local part or *');
        $this->em->getRepository(MailAlias::class)->findOneBy(['domain' => $domain, 'source' => $source]) === null || throw ProblemException::conflict('mail.alias_exists');
        $this->em->getRepository(Mailbox::class)->findOneBy(['domain' => $domain, 'localPart' => $source]) === null || throw ProblemException::conflict('mail.alias_conflict');
        $destinations = $this->destinations($domain, $source, $b->optionalList('destinations', 1, 20) ?? throw ProblemException::invalid('destinations', 'required'));

        $alias = new MailAlias($domain, $source, $destinations, $b->optionalBool('keepCopy') ?? false);
        $this->push($alias);
        $this->em->persist($alias);
        $this->em->flush();

        return $this->json($alias->toArray(), 201);
    }

    #[Op('PATCH', '/mail/domains/{mailDomainId}/aliases/{aliasId}', 'updateMailAlias', 'mail.manage')]
    public function update(string $mailDomainId, string $aliasId, Request $request): JsonResponse
    {
        $alias = $this->find($mailDomainId, $aliasId);
        $this->usable($alias->getDomain());
        $b = Body::from($request);
        $alias->change($b->has('destinations') ? $this->destinations($alias->getDomain(), $alias->getSource(), $b->optionalList('destinations', 1, 20) ?? []) : null, $b->optionalBool('keepCopy'), $b->optionalBool('enabled'));
        $this->push($alias);
        $this->em->flush();

        return $this->json($alias->toArray());
    }

    #[Op('DELETE', '/mail/domains/{mailDomainId}/aliases/{aliasId}', 'deleteMailAlias', 'mail.manage')]
    public function delete(string $mailDomainId, string $aliasId): Response
    {
        $alias = $this->find($mailDomainId, $aliasId);
        $domain = $alias->getDomain();
        $domain->getServer()->isExternal() || HostingErrors::guard(fn () => $this->platform->call($this->domains->node($domain->getServer()), 'mail.alias.delete', ['domain' => $domain->getDomain(), 'source' => $alias->getSource()]));
        $this->em->remove($alias);
        $this->em->flush();

        return new Response(status: 204);
    }

    /** `mail.alias.set` (a disabled alias is removed at the server) */
    private function push(MailAlias $alias): void
    {
        $domain = $alias->getDomain();
        if ($domain->getServer()->isExternal()) {
            return;
        }
        $node = $this->domains->node($domain->getServer());
        HostingErrors::guard(fn () => $alias->isEnabled()
            ? $this->platform->call($node, 'mail.alias.set', ['domain' => $domain->getDomain(), 'source' => $alias->getSource(), 'destinations' => $alias->getDestinations(), 'keepCopy' => $alias->keepsCopy()])
            : $this->platform->call($node, 'mail.alias.delete', ['domain' => $domain->getDomain(), 'source' => $alias->getSource()]));
    }

    /**
     * @param list<mixed> $list
     *
     * @return list<string>
     */
    private function destinations(MailDomain $domain, string $source, array $list): array
    {
        $own = $source.'@'.$domain->getDomain();
        $out = [];
        foreach ($list as $d) {
            is_string($d) && filter_var($d, FILTER_VALIDATE_EMAIL) !== false || throw ProblemException::invalid('destinations', 'e-mail addresses');
            $d = strtolower($d);
            $d === $own && throw new ProblemException(422, 'mail.alias_loop');
            $host = substr($d, (int) strrpos($d, '@') + 1);
            $host === $domain->getDomain() || $domain->allowsExternalForwarding() || throw new ProblemException(422, 'mail.forwarding_external_forbidden');
            if ($host === $domain->getDomain()) {
                $target = $this->em->getRepository(MailAlias::class)->findOneBy(['domain' => $domain, 'source' => substr($d, 0, (int) strrpos($d, '@'))]);
                $target !== null && in_array($own, $target->getDestinations(), true) && throw new ProblemException(422, 'mail.alias_loop');
            }
            $out[$d] = $d;
        }

        return array_values($out);
    }

    private function usable(MailDomain $domain): MailDomain
    {
        in_array($domain->getStatus(), ['active', 'degraded'], true) || throw ProblemException::conflict('mail.domain_not_active');

        return $domain;
    }

    private function find(string $domainId, string $id): MailAlias
    {
        $domain = $this->access->load(MailDomain::class, $domainId);
        $alias = $this->em->find(MailAlias::class, $id);

        return $alias !== null && $alias->getDomain()->getId() === $domain->getId() ? $alias : throw ProblemException::notFound('mailalias.not_found');
    }
}
