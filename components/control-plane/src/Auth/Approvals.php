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
use App\Entity\Project;
use App\Entity\User;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The second signature (N5, contracts/nexusd-ops.md "Zweite Signatur"). The control plane only mediates: `challenge()` stores what the human is about to
 * sign (operation, target, nonce, `notAfter`) and hands out the WebAuthn options; `envelope()` turns the browser's assertion plus the stored values into the
 * `approval` envelope of nexusd. nexusd verifies everything itself (registered approver, origin, challenge, signature, counter, nonce) and trusts nothing the control plane says.
 *
 * Challenge = Base64url(SHA-256(op "\n" target "\n" nonce "\n" notAfter)). Targets as nexusd expects them: `cell.purge` the cell name,
 * `snapshot.delete` `<cell>/<snapshot id>`, `node.decommission` the literal `node`. One challenge covers exactly one cell: a project with several cells
 * needs one challenge (and one assertion) per environment.
 */
final class Approvals
{
    public const LIFETIME_MINUTES = 9;
    /** op => capability the person needs on the target */
    private const OPS = ['cell.purge' => 'project.delete', 'snapshot.delete' => 'backup.manage', 'node.decommission' => 'node.manage', 'mail.purge' => 'mail.manage'];
    private const MIN_REMAINING_SECONDS = 30;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Authentication $auth,
        private readonly WebAuthn $webauthn,
        private readonly Access $access,
        private readonly Audit $audit,
    ) {
    }

    /**
     * @param array{type: string, id: string} $target
     *
     * @return array<string, mixed> `ApprovalChallenge`
     *
     * @throws ProblemException 403 approval.no_approver, 404, 422 approval.op_unsupported|approval.target_invalid|approval.one_per_cell
     */
    public function challenge(User $user, string $op, array $target): array
    {
        isset(self::OPS[$op]) || throw new ProblemException(422, 'approval.op_unsupported', ['op' => $op]);
        $passkeys = $this->auth->passkeys($user);
        $passkeys === [] && throw new ProblemException(403, 'approval.no_approver');
        $name = $this->targetName($op, $target['type'], $target['id']);

        $nonce = WebAuthn::b64(random_bytes(18));
        $notAfter = gmdate('Y-m-d\TH:i:s\Z', time() + self::LIFETIME_MINUTES * 60);
        $challenge = WebAuthn::b64(hash('sha256', $op."\n".$name."\n".$nonce."\n".$notAfter, true));
        $session = $this->auth->currentSession();
        $stored = $this->auth->challenge(Challenge::APPROVAL, $user, ['challenge' => $challenge, 'nonce' => $nonce, 'notAfter' => $notAfter, 'op' => $op, 'target' => $name], self::LIFETIME_MINUTES, $session?->getId());

        return [
            'optionsId' => $stored->getId(),
            'publicKey' => $this->webauthn->requestOptions($challenge, array_map(static fn ($p) => $p->getCredentialId(), $passkeys)),
            'expiresAt' => $notAfter,
            'digest' => $challenge,
            'nonce' => $nonce,
        ];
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
    public function forCells(Body $body, User $user, array $cells): array
    {
        $assertions = $body->all()['approvals'] ?? (isset($body->all()['approval']) ? [$body->all()['approval']] : null);
        is_array($assertions) && array_is_list($assertions) && $assertions !== [] || throw new ProblemException(403, 'approval.required');
        $byCell = [];
        foreach ($assertions as $assertion) {
            $stored = is_array($assertion) && is_string($assertion['optionsId'] ?? null) ? $this->em->find(Challenge::class, $assertion['optionsId']) : null;
            $target = $stored?->getData()['target'] ?? null;
            is_string($target) || throw new ProblemException(403, 'approval.invalid');
            $byCell[$target] = $assertion;
        }
        $envelopes = [];
        foreach ($cells as $cell) {
            isset($byCell[$cell]) || throw new ProblemException(403, 'approval.required', ['cell' => $cell]);
            $envelopes[$cell] = $this->fromAssertion($byCell[$cell], $user, 'cell.purge', $cell);
        }

        return $envelopes;
    }

    /**
     * @param array<string, mixed> $approval
     *
     * @return array<string, string>
     */
    public function fromAssertion(array $approval, User $user, string $op, string $target): array
    {
        $credential = $approval['credential'] ?? null;
        $response = is_array($credential) ? ($credential['response'] ?? null) : null;
        if (!is_string($approval['optionsId'] ?? null) || !is_array($credential) || !is_string($credential['id'] ?? null) || !is_array($response)) {
            throw new ProblemException(403, 'approval.invalid');
        }
        foreach (['clientDataJSON', 'authenticatorData', 'signature'] as $field) {
            is_string($response[$field] ?? null) || throw new ProblemException(403, 'approval.invalid');
        }
        $stored = $this->em->find(Challenge::class, $approval['optionsId']);
        $data = $stored?->getData() ?? [];
        if ($stored === null || $stored->getPurpose() !== Challenge::APPROVAL || !$stored->isUsable() || $stored->getUserId() !== $user->getId()
            || ($data['op'] ?? null) !== $op || ($data['target'] ?? null) !== $target
            || isset($approval['nonce']) && $approval['nonce'] !== $data['nonce'] || isset($approval['notAfter']) && $approval['notAfter'] !== $data['notAfter']
            || strtotime((string) $data['notAfter']) - time() < self::MIN_REMAINING_SECONDS) {
            $this->audit->log('approval.rejected', ['result' => 'denied', 'severity' => 'warning', 'category' => 'security', 'metadata' => ['op' => $op, 'target' => $target], 'resource' => ['type' => 'approval', 'id' => (string) $approval['optionsId']]]);
            throw new ProblemException(403, 'approval.invalid');
        }
        $stored->consume();
        $this->em->flush();
        $this->audit->log('approval.relayed', ['category' => 'security', 'metadata' => ['op' => $op, 'target' => $target, 'credential_id' => $credential['id']], 'resource' => ['type' => 'approval', 'id' => $stored->getId()]]);

        return [
            'type' => 'webauthn',
            'credentialId' => $credential['id'],
            'clientDataJSON' => $response['clientDataJSON'],
            'authenticatorData' => $response['authenticatorData'],
            'signature' => $response['signature'],
            'nonce' => $data['nonce'],
            'notAfter' => $data['notAfter'],
        ];
    }

    /** The target string nexusd binds the signature to; checks the person may act on it */
    private function targetName(string $op, string $type, string $id): string
    {
        $capability = self::OPS[$op];
        $match = [
            'cell.purge' => ['environment', 'project'],
            'snapshot.delete' => ['backup'],
            'node.decommission' => ['node'],
            'mail.purge' => ['mailDomain', 'mailbox'], // `p-mail/<domain>` or `p-mail/<domain>/<localPart>`
        ][$op];
        in_array($type, $match, true) || throw new ProblemException(422, 'approval.target_invalid', ['op' => $op, 'type' => $type]);

        return match ($type) {
            'environment' => $this->access->load(Environment::class, $id, $capability)->cellId(),
            'project' => $this->singleCell($this->access->load(Project::class, $id, $capability)),
            'backup' => $this->backupTarget($this->access->load(Backup::class, $id, $capability)),
            'node' => $this->nodeTarget($id, $capability),
            'mailDomain' => 'p-mail/'.$this->access->load(\App\Entity\MailDomain::class, $id, $capability)->getDomain(),
            'mailbox' => $this->mailboxTarget($this->access->load(\App\Entity\Mailbox::class, $id, $capability)),
        };
    }

    private function mailboxTarget(\App\Entity\Mailbox $mailbox): string
    {
        return 'p-mail/'.$mailbox->getDomain()->getDomain().'/'.$mailbox->getLocalPart();
    }

    private function nodeTarget(string $id, string $capability): string
    {
        $this->access->load(Node::class, $id, $capability); // exists and may be acted on; nexusd names it just `node`

        return 'node';
    }

    private function singleCell(Project $project): string
    {
        $cells = $this->em->getRepository(Environment::class)->findBy(['project' => $project]);
        count($cells) === 1 || throw new ProblemException(422, 'approval.one_per_cell', ['cells' => count($cells)]);

        return $cells[0]->cellId();
    }

    private function backupTarget(Backup $backup): string
    {
        $backup->getNexusdId() !== null || throw new ProblemException(422, 'approval.target_invalid', ['op' => 'snapshot.delete', 'type' => 'backup']);

        return $backup->getEnvironment()->cellId().'/'.$backup->getNexusdId();
    }
}
