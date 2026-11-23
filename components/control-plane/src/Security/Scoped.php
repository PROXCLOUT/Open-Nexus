<?php

declare(strict_types=1);

namespace App\Security;

/** Something that belongs to a customer and, mostly, to one of its subscriptions: the unit access is decided on. */
interface Scoped
{
    public function customerId(): string;

    /** null for the customer itself */
    public function subscriptionId(): ?string;
}
