<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\User;
use App\System\Settings\SettingsEngine;

/**
 * The deletion policy of the operator (Einstellungen → „Löschen & Bestätigung“, `settings.deletion`): whether operators must give a reason for
 * destructive actions and whether the re-authentication has to be a passkey. It applies to operators only (customers stay as they are) and is
 * enforced by {@see SecurityGate} on the server, never only in the dialog.
 *
 * What it does not touch: the second signature of nexusd (passkey on the approval page) for irreversible operations (ADR-0017). That check lives in
 * nexusd, which verifies it itself; the panel has no switch for it, because a switch in the panel could be turned off by whoever is to be stopped.
 */
final readonly class DeletionPolicy
{
    /** Destructive operator actions: delete, reset, purge, purge-now (operationIds of the contract, all `x-reauth`). */
    public const OPERATIONS = [
        'deleteCustomer', 'deleteSubscription', 'deleteProject', 'deleteEnvironment', 'resetEnvironment', 'deleteService', 'deleteMailDomain', 'deleteMailbox', 'deleteBackup',
        'purgeExtension', 'purgeProject', 'purgeEnvironment', 'purgeSubscriptionNow', 'purgeProjectNow', 'purgeEnvironmentNow', 'purgeMailDomainNow', 'purgeMailboxNow', 'bulkDeleteItems',
    ];

    public const METHODS = ['password', 'passkey'];

    public function __construct(private SettingsEngine $settings)
    {
    }

    public function requireReason(): bool
    {
        return $this->settings->value('deletion', 'requireReason') !== false;
    }

    /** `password` (password or passkey) | `passkey` */
    public function confirmMethod(): string
    {
        return $this->settings->value('deletion', 'confirmMethod') === 'passkey' ? 'passkey' : 'password';
    }

    public function applies(string $operationId, User $user): bool
    {
        return in_array($operationId, self::OPERATIONS, true) && $user->isOperator();
    }

    /** @return array{requireReason: bool, confirmMethod: string, operator: bool} what the dialogs show */
    public function forUser(User $user): array
    {
        return $user->isOperator()
            ? ['requireReason' => $this->requireReason(), 'confirmMethod' => $this->confirmMethod(), 'operator' => true]
            : ['requireReason' => false, 'confirmMethod' => 'password', 'operator' => false];
    }

    /**
     * The reason of a destructive action, validated against the policy: given (3-500 characters) it is always taken; missing it is an error only
     * when the policy asks for one and the user is an operator.
     *
     * @throws ProblemException 422 validation.failed (reason)
     */
    public function reason(Body $body, User $user): ?string
    {
        $given = $body->optionalString('reason', 3, 500);
        $given = $given === null ? null : trim($given);
        if (($given === null || mb_strlen($given) < 3) && $user->isOperator() && $this->requireReason()) {
            throw ProblemException::invalid('reason', 'a reason of 3 to 500 characters');
        }

        return $given === '' ? null : $given;
    }
}
