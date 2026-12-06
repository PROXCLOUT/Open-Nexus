<?php

declare(strict_types=1);

namespace App\Auth;

use App\Api\Body;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Backup;
use App\Entity\Challenge;
use App\Entity\Environment;
use App\Entity\Node;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Entity\Project;
use App\Entity\User;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The second signature (N5, contracts/nexusd-ops.md "Zweite Signatur"). The control plane only mediates: `challenge()` stores what the human is about to
 * sign (operation, target, nonce, `notAfter`) and hands out the WebAuthn options; `envelope()` turns the browser's assertion plus the stored values into the
 * `approval` envelope of nexusd. nexusd verifies everything itself (registered approver, origin, challenge, signature, counter, nonce) and trusts nothing the control plane says.
 *
 * Challenge = Base64url(SHA-256(op "\n" nodeId "\n" target "\n" nonce "\n" notAfter)). `nodeId` is the id the nexusd of the node that holds the target
 * reports in `node.info` (ADR-0017 no. 1): an approval is valid on exactly that server. Targets as nexusd expects them: `cell.purge` the cell name,
 * `snapshot.delete` `<cell>/<snapshot id>`, `node.decommission` the literal `node`. One challenge covers exactly one cell: a project with several cells
 * needs one challenge (and one assertion) per environment.
 */
final class Approvals implements \Symfony\Contracts\Service\ResetInterface
{
    public const LIFETIME_MINUTES = 9;
    /** op => capability the person needs on the target */
    private const OPS = ['cell.purge' => 'project.delete', 'snapshot.delete' => 'backup.manage', 'node.decommission' => 'node.manage', 'node.admit' => 'node.manage', 'mail.purge' => 'mail.manage', 'cell.purge_now' => 'system.purge', 'mail.purge_now' => 'system.purge', 'host.shell.open' => 'system.shell'];
    private const MIN_REMAINING_SECONDS = 30;
    /** ops that may be signed once for several cells of one server (ADR-0017 addendum 2026-11-28) */
    private const BATCH_OPS = ['cell.purge', 'cell.purge_now'];
    private const MAX_BATCH = 64;
    public const MAX_PER_BATCH = self::MAX_BATCH;

    /**
     * Batch envelopes already relayed in this request: a bulk deletion runs one single action per item (each asking for its own cells), but the person signed
     * once per server. The first item validates and consumes the challenge; the others (same request, same person, same operation, cells covered by the
     * signed list) get the same envelope, which nexusd accepts once per listed cell. Cleared after every request.
     *
     * @var array<string, array{user: string, op: string, targets: list<string>, envelope: array<string, mixed>}>
     */
    private array $relayed = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Authentication $auth,
        private readonly WebAuthn $webauthn,
        private readonly Access $access,
        private readonly Audit $audit,
        private readonly NexusdClients $clients,
        private readonly ApprovalTicket $tickets,
        /** Base URL of the approval page of nexusd (own origin, B-04); '' = the browser ceremony of the panel (login origin: nexusd refuses it in production) */
        private readonly string $approvalPageUrl = '',
    ) {
    }

    /**
     * @param array{type: string, id: string} $target
     *
     * @return array<string, mixed> `ApprovalChallenge`
     *
     * @throws ProblemException 403 approval.no_approver, 404, 409 approval.node_unknown, 422 approval.op_unsupported|approval.target_invalid|approval.one_per_cell
     */
    public function challenge(User $user, string $op, array $target, ?string $fresh = null): array
    {
        isset(self::OPS[$op]) || throw new ProblemException(422, 'approval.op_unsupported', ['op' => $op]);
        $passkeys = $this->auth->passkeys($user);
        $passkeys === [] && $this->approvalPageUrl === '' && throw new ProblemException(403, 'approval.no_approver');
        [$name, $node] = $this->resolve($op, $target['type'], $target['id']);
        $nodeId = $this->nodeId($node);

        $nonce = WebAuthn::b64(random_bytes(18));
        $notAfter = gmdate('Y-m-d\TH:i:s\Z', time() + self::LIFETIME_MINUTES * 60);
        $challenge = self::digest($op, $nodeId, $name, $nonce, $notAfter);
        $session = $this->auth->currentSession();
        $stored = $this->auth->challenge(Challenge::APPROVAL, $user, ['challenge' => $challenge, 'nonce' => $nonce, 'notAfter' => $notAfter, 'op' => $op, 'target' => $name, 'nodeId' => $nodeId] + self::freshness($fresh), self::LIFETIME_MINUTES, $session?->getId());

        return [
            'optionsId' => $stored->getId(),
            'publicKey' => $this->webauthn->requestOptions($challenge, array_map(static fn ($p) => $p->getCredentialId(), $passkeys)),
            'expiresAt' => $notAfter,
            'digest' => $challenge,
            'nonce' => $nonce,
            'approvalUrl' => $this->approvalUrl($user, $op, $name, $nonce, $notAfter),
            'approvalOrigin' => $this->approvalOrigin(),
        ];
    }

    /**
     * One challenge for several cells of the same server (batch approval): the person signs once, nexusd accepts the assertion once per listed cell.
     * The signed target is `batch:<sorted cell names, comma separated>` (`approval.BatchTarget` in nexusd).
     *
     * @param list<array{type: string, id: string}> $targets environments
     *
     * @return array<string, mixed> `ApprovalChallenge` with `targets`
     *
     * @throws ProblemException 403 approval.no_approver, 404, 409 approval.node_unknown, 422 approval.op_unsupported|approval.target_invalid|approval.batch_unsupported|approval.batch_multi_node
     */
    public function challengeBatch(User $user, string $op, array $targets, ?string $fresh = null): array
    {
        isset(self::OPS[$op]) || throw new ProblemException(422, 'approval.op_unsupported', ['op' => $op]);
        in_array($op, self::BATCH_OPS, true) && count($targets) <= self::MAX_BATCH || throw new ProblemException(422, 'approval.batch_unsupported', ['op' => $op]);
        $passkeys = $this->auth->passkeys($user);
        $passkeys === [] && $this->approvalPageUrl === '' && throw new ProblemException(403, 'approval.no_approver');
        $cells = [];
        $nodeIds = [];
        foreach ($targets as $target) {
            $target['type'] === 'environment' || throw new ProblemException(422, 'approval.target_invalid', ['op' => $op, 'type' => $target['type']]);
            [$name, $node] = $this->resolve($op, 'environment', $target['id']);
            $cells[$name] = true;
            $nodeIds[$node->getId()] = $node;
        }
        count($nodeIds) === 1 || throw new ProblemException(422, 'approval.batch_multi_node');
        $names = array_map('strval', array_keys($cells));
        sort($names, SORT_STRING);
        $nodeId = $this->nodeId(reset($nodeIds));

        $signed = 'batch:'.implode(',', $names);
        $nonce = WebAuthn::b64(random_bytes(18));
        $notAfter = gmdate('Y-m-d\TH:i:s\Z', time() + self::LIFETIME_MINUTES * 60);
        $challenge = self::digest($op, $nodeId, $signed, $nonce, $notAfter);
        $stored = $this->auth->challenge(Challenge::APPROVAL, $user, ['challenge' => $challenge, 'nonce' => $nonce, 'notAfter' => $notAfter, 'op' => $op, 'target' => $signed, 'targets' => $names, 'nodeId' => $nodeId] + self::freshness($fresh), self::LIFETIME_MINUTES, $this->auth->currentSession()?->getId());

        return [
            'optionsId' => $stored->getId(),
            'publicKey' => $this->webauthn->requestOptions($challenge, array_map(static fn ($p) => $p->getCredentialId(), $passkeys)),
            'expiresAt' => $notAfter,
            'digest' => $challenge,
            'nonce' => $nonce,
            'targets' => $names,
            'approvalUrl' => $this->approvalUrl($user, $op, $signed, $nonce, $notAfter, $names),
            'approvalOrigin' => $this->approvalOrigin(),
        ];
    }

    /**
     * `reauth`: the method of the fresh re-authentication (`X-Nexus-Reauth`) the challenge was asked with, if any. Only such a challenge lets an
     * envelope of the approval page stand in for the re-authentication of the executing request ({@see ApprovalReauth}): the control plane cannot verify
     * that envelope, so the proof of the person has to be one it can verify (checkpoint 2, ST-02).
     *
     * @return array{reauth?: string}
     */
    private static function freshness(?string $method): array
    {
        return $method === null ? [] : ['reauth' => $method];
    }

    /**
     * The link to the approval page of nexusd, or null. The data travel in the fragment (never sent to a server); the page shows operation, target, the node
     * (from its own nexusd) and the expiry, and computes the challenge itself. The control plane relays the result (`ApprovalAssertion.envelope`).
     */
    private function approvalUrl(User $user, string $op, string $target, string $nonce, string $notAfter, ?array $batch = null): ?string
    {
        if ($this->approvalPageUrl === '') {
            return null;
        }
        // a batch names its cells: the page shows the list and signs "batch:" + the sorted names itself
        $data = $batch !== null ? ['op' => $op, 'targets' => implode(',', $batch)] : ['op' => $op, 'target' => $target];

        // access ticket: only a signed-in operator who may do this gets a link that opens the page (nexusd checks it, single use, <= 5 minutes)
        $ticket = $this->tickets->issue($user, ApprovalTicket::APPROVE, (string) $this->approvalOrigin(), $op, $target, $nonce, $notAfter)['ticket'];

        return rtrim($this->approvalPageUrl, '/').'/approve#'.http_build_query($data + ['nonce' => $nonce, 'notAfter' => $notAfter, 'ticket' => $ticket], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * "Freigabe-Passkey einrichten": the link to the registration mode of the approval page, with a register ticket. The caller (`ReauthController`) has
     * already checked capability `system.purge` (Administrator) and the fresh re-authentication.
     *
     * @return array{url: string, origin: string, expiresAt: string}
     *
     * @throws ProblemException 409 approval.page_not_configured
     */
    public function registrationLink(User $user): array
    {
        $origin = $this->approvalOrigin() ?? throw new ProblemException(409, 'approval.page_not_configured');
        $issued = $this->tickets->issue($user, ApprovalTicket::REGISTER, $origin);
        $this->audit->log('approval.register_link', ['category' => 'security', 'resource' => ['type' => 'user', 'id' => $user->getId()]]);

        return ['url' => rtrim($this->approvalPageUrl, '/').'/approve#register&ticket='.$issued['ticket'], 'origin' => $origin, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $issued['expiresAt'])];
    }

    /** Origin (scheme, host, port) of the approval page: the only origin from which the panel accepts an approval handed back by `postMessage`; null without a page. */
    private function approvalOrigin(): ?string
    {
        $u = $this->approvalPageUrl === '' ? false : parse_url($this->approvalPageUrl);
        if (!is_array($u) || !isset($u['scheme'], $u['host'])) {
            return null;
        }

        return strtolower($u['scheme']).'://'.strtolower($u['host']).(isset($u['port']) ? ':'.$u['port'] : '');
    }

    /** The challenge nexusd expects (`approval.Challenge` in nexusd): Base64url(SHA-256(op "\n" nodeId "\n" target "\n" nonce "\n" notAfter)) */
    public static function digest(string $op, string $nodeId, string $target, string $nonce, string $notAfter): string
    {
        return WebAuthn::b64(hash('sha256', $op."\n".$nodeId."\n".$target."\n".$nonce."\n".$notAfter, true));
    }

    /**
     * The `approval` of nexusd for one operation on one target, from the `ApprovalAssertion` of the request body.
     * The stored challenge must be this person's, unused, still valid for a while and made for exactly this operation and target.
     *
     * @return array<string, string>
     *
     * @throws ProblemException 403 approval.required|approval.invalid
     */
    public function envelope(Body $body, User $user, string $op, string $target): array
    {
        $approval = $body->all()['approval'] ?? null;
        is_array($approval) || throw new ProblemException(403, 'approval.required');

        return $this->fromAssertion($approval, $user, $op, $target);
    }

    /**
     * `cell.purge` of several cells (a project with more than one environment): one assertion per cell. The body carries `approvals` (a list of
     * `ApprovalAssertion`, any order) or, for a single cell, `approval`; every assertion is matched to its cell by the target of its stored challenge.
     *
     * @param list<string> $cells cell names
     *
     * @return array<string, array<string, string>> cell name => envelope
     *
     * @throws ProblemException 403 approval.required|approval.invalid
     */
    public function forCells(Body $body, User $user, array $cells, string $op = 'cell.purge'): array
    {
        $assertions = $body->all()['approvals'] ?? (isset($body->all()['approval']) ? [$body->all()['approval']] : null);
        is_array($assertions) && array_is_list($assertions) && $assertions !== [] || throw new ProblemException(403, 'approval.required');
        $byCell = [];
        $batches = [];
        foreach ($assertions as $assertion) {
            $stored = is_array($assertion) && is_string($assertion['optionsId'] ?? null) ? $this->em->find(Challenge::class, $assertion['optionsId']) : null;
            $data = $stored?->getData() ?? [];
            if (isset($data['targets']) && is_array($data['targets'])) {
                $batches[] = [$assertion, array_map('strval', $data['targets'])];
                continue;
            }
            $target = $data['target'] ?? null;
            is_string($target) || throw new ProblemException(403, 'approval.invalid');
            $byCell[$target] = $assertion;
        }
        $envelopes = [];
        $batchEnvelopes = [];
        foreach ($cells as $cell) {
            if (isset($byCell[$cell])) {
                $envelopes[$cell] = $this->fromAssertion($byCell[$cell], $user, $op, $cell);
                continue;
            }
            foreach ($batches as $k => [$assertion, $targets]) {
                if (in_array($cell, $targets, true)) {
                    // one signature, relayed once per cell: validated and consumed once, for all cells of this request that it covers
                    $batchEnvelopes[$k] ??= $this->fromAssertion($assertion, $user, $op, array_values(array_intersect($cells, $targets)));
                    $envelopes[$cell] = $batchEnvelopes[$k];
                    continue 2;
                }
            }
            throw new ProblemException(403, 'approval.required', ['cell' => $cell]);
        }

        return $envelopes;
    }

    /**
     * @param array<string, mixed> $approval
     * @param string|list<string>  $target   one cell/target, or the cells a batch approval must cover
     *
     * @return array<string, mixed>
     */
    public function fromAssertion(array $approval, User $user, string $op, string|array $target): array
    {
        $again = is_array($target) && is_string($approval['optionsId'] ?? null) ? ($this->relayed[$approval['optionsId']] ?? null) : null;
        if ($again !== null && $again['user'] === $user->getId() && $again['op'] === $op && array_diff($target, $again['targets']) === []) {
            return $again['envelope'];
        }
        // two forms: the assertion of the panel's own browser ceremony (`credential`) or the envelope the approval page of nexusd produced (`envelope`)
        $envelope = $approval['envelope'] ?? null;
        $credential = $approval['credential'] ?? null;
        $response = is_array($credential) ? ($credential['response'] ?? null) : null;
        if (is_array($envelope)) {
            foreach (['credentialId', 'clientDataJSON', 'authenticatorData', 'signature'] as $field) {
                is_string($envelope[$field] ?? null) && $envelope[$field] !== '' || throw new ProblemException(403, 'approval.invalid');
            }
            if (!is_string($approval['optionsId'] ?? null) || ($envelope['type'] ?? 'webauthn') !== 'webauthn') {
                throw new ProblemException(403, 'approval.invalid');
            }
            $credential = ['id' => $envelope['credentialId']];
            $response = ['clientDataJSON' => $envelope['clientDataJSON'], 'authenticatorData' => $envelope['authenticatorData'], 'signature' => $envelope['signature']];
            $approval['nonce'] = $envelope['nonce'] ?? null; // must be the stored ones, checked below
            $approval['notAfter'] = $envelope['notAfter'] ?? null;
        } elseif (!is_string($approval['optionsId'] ?? null) || !is_array($credential) || !is_string($credential['id'] ?? null) || !is_array($response)) {
            throw new ProblemException(403, 'approval.invalid');
        }
        foreach (['clientDataJSON', 'authenticatorData', 'signature'] as $field) {
            is_string($response[$field] ?? null) || throw new ProblemException(403, 'approval.invalid');
        }
        $stored = $this->em->find(Challenge::class, $approval['optionsId']);
        $data = $stored?->getData() ?? [];
        if ($stored === null || $stored->getPurpose() !== Challenge::APPROVAL || !$stored->isUsable() || $stored->getUserId() !== $user->getId()
            || ($data['op'] ?? null) !== $op || !self::covers($data, $target)
            || isset($approval['nonce']) && $approval['nonce'] !== $data['nonce'] || isset($approval['notAfter']) && $approval['notAfter'] !== $data['notAfter']
            || strtotime((string) $data['notAfter']) - time() < self::MIN_REMAINING_SECONDS) {
            $this->audit->log('approval.rejected', ['result' => 'denied', 'severity' => 'warning', 'category' => 'security', 'metadata' => ['op' => $op, 'target' => is_array($target) ? implode(',', $target) : $target], 'resource' => ['type' => 'approval', 'id' => (string) $approval['optionsId']]]);
            throw new ProblemException(403, 'approval.invalid');
        }
        $stored->consume();
        $this->em->flush();
        $this->audit->log('approval.relayed', ['category' => 'security', 'metadata' => ['op' => $op, 'target' => is_array($target) ? implode(',', $target) : $target, 'batch' => is_array($target), 'credential_id' => $credential['id']], 'resource' => ['type' => 'approval', 'id' => $stored->getId()]]);

        $envelope = [
            'type' => 'webauthn',
            'credentialId' => $credential['id'],
            'clientDataJSON' => $response['clientDataJSON'],
            'authenticatorData' => $response['authenticatorData'],
            'signature' => $response['signature'],
            'nonce' => $data['nonce'],
            'notAfter' => $data['notAfter'],
        ] + (isset($data['targets']) ? ['targets' => array_values($data['targets'])] : []);
        is_array($target) && isset($data['targets']) && $this->relayed[$stored->getId()] = ['user' => $user->getId(), 'op' => $op, 'targets' => array_map('strval', $data['targets']), 'envelope' => $envelope];

        return $envelope;
    }

    public function reset(): void
    {
        $this->relayed = [];
    }

    /**
     * Whether the signatures of the body (`approvals`, unconsumed, not checked yet) name every one of these cells: a bulk deletion asks before it starts, so that a
     * missing signature does not surface as many failing items. Nothing is consumed or verified here; `forCells` does that for every item.
     *
     * @param list<string> $cells cell names
     *
     * @throws ProblemException 403 approval.required (`cell`)
     */
    public function assertCovered(Body $body, array $cells): void
    {
        $assertions = $body->all()['approvals'] ?? (isset($body->all()['approval']) ? [$body->all()['approval']] : null);
        is_array($assertions) && array_is_list($assertions) && $assertions !== [] || throw new ProblemException(403, 'approval.required');
        $covered = [];
        foreach ($assertions as $assertion) {
            $stored = is_array($assertion) && is_string($assertion['optionsId'] ?? null) ? $this->em->find(Challenge::class, $assertion['optionsId']) : null;
            $data = $stored?->getData() ?? [];
            foreach (isset($data['targets']) && is_array($data['targets']) ? $data['targets'] : [$data['target'] ?? null] as $name) {
                is_string($name) && $covered[$name] = true;
            }
        }
        foreach ($cells as $cell) {
            isset($covered[$cell]) || throw new ProblemException(403, 'approval.required', ['cell' => $cell]);
        }
    }

    /** A single target must match a single challenge; a list of cells must all be covered by a batch challenge (a batch is never accepted for one named target) */
    private static function covers(array $data, string|array $target): bool
    {
        if (is_array($target)) {
            return isset($data['targets']) && is_array($data['targets']) && array_diff($target, $data['targets']) === [];
        }

        return !isset($data['targets']) && ($data['target'] ?? null) === $target;
    }

    /**
     * The target string nexusd binds the signature to and the node that holds it; checks the person may act on it.
     *
     * @return array{string, Node}
     */
    private function resolve(string $op, string $type, string $id): array
    {
        $capability = self::OPS[$op];
        $match = [
            'cell.purge' => ['environment', 'project'],
            'cell.purge_now' => ['environment', 'project'], // immediate: own challenge, so the signature of `cell.purge` never skips the grace period
            'snapshot.delete' => ['backup'],
            'node.decommission' => ['node'],
            'node.admit' => ['node'], // the worker named here; the signature is checked by the nexusd of the MAIN server (target below)
            'host.shell.open' => ['node'], // the break-glass system terminal: target is the literal `node`, bound to the node id like every approval (ADR-0027)
            'mail.purge_now' => ['mailDomain', 'mailbox'],
            'mail.purge' => ['mailDomain', 'mailbox'], // `p-mail/<domain>` or `p-mail/<domain>/<localPart>`
        ][$op];
        in_array($type, $match, true) || throw new ProblemException(422, 'approval.target_invalid', ['op' => $op, 'type' => $type]);

        return match ($type) {
            'environment' => $this->cellOf($this->access->load(Environment::class, $id, $capability)),
            'project' => $this->singleCell($this->access->load(Project::class, $id, $capability)),
            'backup' => $this->backupTarget($this->access->load(Backup::class, $id, $capability)),
            'node' => $op === 'node.admit' ? $this->admitTarget($id, $capability) : $this->nodeTarget($id, $capability),
            'mailDomain' => $this->mailDomainTarget($this->access->load(\App\Entity\MailDomain::class, $id, $capability)),
            'mailbox' => $this->mailboxTarget($this->access->load(\App\Entity\Mailbox::class, $id, $capability)),
        };
    }

    /** The id the node's own nexusd gives itself; asked live, never cached (the approval must name the server that really executes it) */
    private function nodeId(Node $node): string
    {
        try {
            $id = $this->clients->for($node)->call('node.info')['nodeId'] ?? null;
        } catch (NexusdException) {
            throw new ProblemException(409, 'approval.node_unknown');
        }

        return is_string($id) && $id !== '' ? $id : throw new ProblemException(409, 'approval.node_unknown');
    }

    /** @return array{string, Node} the mail domain lives in the `p-mail` cell of its mail server's node */
    private function mailDomainTarget(\App\Entity\MailDomain $domain): array
    {
        return ['p-mail/'.$domain->getDomain(), $this->mailNode($domain)];
    }

    /** @return array{string, Node} */
    private function mailboxTarget(\App\Entity\Mailbox $mailbox): array
    {
        return ['p-mail/'.$mailbox->getDomain()->getDomain().'/'.$mailbox->getLocalPart(), $this->mailNode($mailbox->getDomain())];
    }

    private function mailNode(\App\Entity\MailDomain $domain): Node
    {
        $nodeId = $domain->getServer()->getNodeId();
        $node = $nodeId !== null ? $this->em->getRepository(Node::class)->find($nodeId) : null;

        return $node ?? throw new ProblemException(422, 'approval.target_invalid', ['op' => 'mail.purge', 'type' => 'mailServer']);
    }

    /**
     * `node.admit` (ADR-0029): the signature covers this worker, this key set and this address (`node/<nodeId>/<fingerprint>/<address>`) and is valid on the
     * main server, whose nexusd executes the admission: the challenge names the LOCAL node.
     *
     * @return array{string, Node}
     */
    private function admitTarget(string $id, string $capability): array
    {
        $worker = $this->access->load(Node::class, $id, $capability);
        $worker->isLocal() && throw new ProblemException(409, 'node.local');
        $worker->getFingerprint() !== null && $worker->address() !== null || throw new ProblemException(409, 'node.not_pending');
        $local = $this->em->getRepository(Node::class)->findOneBy(['local' => true]) ?? throw new ProblemException(409, 'approval.node_unknown');

        return ['node/'.$worker->getId().'/'.$worker->getFingerprint().'/'.$worker->address(), $local];
    }

    /** @return array{string, Node} */
    private function nodeTarget(string $id, string $capability): array
    {
        $node = $this->access->load(Node::class, $id, $capability); // exists and may be acted on; nexusd names it just `node`

        return ['node', $node];
    }

    /** @return array{string, Node} */
    private function cellOf(Environment $environment): array
    {
        return [$environment->cellId(), $environment->getProject()->getNode()];
    }

    /** @return array{string, Node} */
    private function singleCell(Project $project): array
    {
        $cells = $this->em->getRepository(Environment::class)->findBy(['project' => $project]);
        count($cells) === 1 || throw new ProblemException(422, 'approval.one_per_cell', ['cells' => count($cells)]);

        return $this->cellOf($cells[0]);
    }

    /** @return array{string, Node} */
    private function backupTarget(Backup $backup): array
    {
        $backup->getNexusdId() !== null || throw new ProblemException(422, 'approval.target_invalid', ['op' => 'snapshot.delete', 'type' => 'backup']);

        return [$backup->getEnvironment()->cellId().'/'.$backup->getNexusdId(), $backup->getEnvironment()->getProject()->getNode()];
    }
}
