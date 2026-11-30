<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

use App\Api\ProblemException;
use App\Entity\Job;
use App\Entity\User;

/**
 * The ONE place that decides what the assistant may know for one person (ADR-0009 addendum, scope matrix). It is built from the caller's grants and
 * capabilities; every context provider (overview, mentions, service/job/subscription context, world view, documentation) is asked here first and
 * `ContextBuilder` only loads what was allowed. The assistant never knows more than the person could read through the API:
 *
 *  - Owner/Administrator (operator role `administrator`): everything, including operator and system data (security centre, platform documentation).
 *  - Other operator roles (`support`, `technician`, `readonly`, custom): only what their capabilities allow; customer content (logs) only with
 *    `content.access` or a support grant (`ContentAccess`, checked in `Assistant::prepare`).
 *  - Customers and members: only their own customers/subscriptions/projects/environments/services they have rights on, customer documentation only;
 *    never operator or system data (nodes, other customers, capacity, security centre, operator documentation).
 */
final readonly class AssistantScope
{
    public bool $operator;
    public bool $administrator;

    public function __construct(private User $user)
    {
        $grants = $user->grants();
        $this->operator = $grants->operator;
        $this->administrator = $grants->isAdministrator();
    }

    /** Which handbook chunks may be offered: customers get the customer handbook only */
    public function docsAudience(): string
    {
        return $this->operator ? 'all' : 'kunden';
    }

    /** The overview (counts and names of the person's own projects, environments and services; already restricted by `Visibility`) */
    public function mayOverview(): bool
    {
        return $this->user->grants()->has('project.read');
    }

    /** The security-centre view: platform-wide findings, so operators only (a customer's `security.read` never reaches the platform data) */
    public function requireWorld(): void
    {
        ($this->operator && $this->user->grants()->has('security.read')) || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'security.read']);
    }

    /** The job (its type, status and error code): the person's own customer or subscription; operators any job */
    public function mayJob(Job $job): bool
    {
        $grants = $this->user->grants();

        return $this->operator
            || $job->getCustomerId() !== null && isset($grants->customers[$job->getCustomerId()])
            || $job->getSubscriptionId() !== null && isset($grants->subscriptions[$job->getSubscriptionId()]);
    }
}
