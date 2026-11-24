<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\AiAssignment;

/**
 * Who a KI call is for: a customer scope (with its effective assignment) or the operator's own use (`customerId` null, no assignment, no quota).
 * `$actor` is what the audit shows (a user's e-mail or `agent:<id>` for a gateway key).
 */
final readonly class AiCaller
{
    public const PLATFORM = 'platform';

    public function __construct(
        public ?string $customerId,
        public ?string $subscriptionId,
        public ?AiAssignment $assignment,
        public string $actor,
    ) {
    }

    public function isPlatform(): bool
    {
        return $this->assignment === null;
    }
}
