<?php

declare(strict_types=1);

namespace App\Automation;

use App\Entity\Environment;
use App\Entity\Service;

/**
 * What the steps of an automation may do: the fixed catalog (ADR-0008). An `api` step names one of the operations below, never a free path.
 * Every operation runs through the real API with the rights of the owner, so every check of the API applies; the catalog only limits the choice
 * to operations that are safe to automate (no re-authentication, no second signature, no secrets). `scope` names the path parameters that point
 * at a resource: a subscription automation may only touch resources of its own subscription.
 */
final class Catalog
{
    public const STEP_TYPES = ['api', 'http', 'notify', 'ai', 'approval', 'condition', 'wait', 'integration_action', 'lookup_ref'];
    public const MAX_STEPS = 30;

    /**
     * operationId => path parameters (name => entity class), allowed body fields, whether the operation may answer with a plan (then an approval must come first)
     *
     * @var array<string, array{path: array<string, class-string|null>, body: list<string>, plan: bool}>
     */
    public const API_OPERATIONS = [
        'restartService' => ['path' => ['serviceId' => Service::class], 'body' => [], 'plan' => false],
        'startService' => ['path' => ['serviceId' => Service::class], 'body' => [], 'plan' => false],
        'stopService' => ['path' => ['serviceId' => Service::class], 'body' => [], 'plan' => false],
        'createDeployment' => ['path' => ['serviceId' => Service::class], 'body' => ['ref'], 'plan' => false],
        'rollbackService' => ['path' => ['serviceId' => Service::class], 'body' => ['deploymentId'], 'plan' => true],
        'createBackup' => ['path' => ['environmentId' => Environment::class], 'body' => ['label'], 'plan' => false],
        'runCronJob' => ['path' => ['environmentId' => Environment::class, 'cronJobId' => null], 'body' => [], 'plan' => false],
    ];

    /** Header names a step may not set */
    public const FORBIDDEN_HEADERS = ['host', 'content-length', 'transfer-encoding', 'connection', 'upgrade', 'te', 'trailer'];

    /** Capability the owner needs to create a step type at all: the operation itself decides at run time, this is the early check when saving */
    public static function isApiOperation(string $operationId): bool
    {
        return isset(self::API_OPERATIONS[$operationId]);
    }

    /** Operations that may only run after an approved `approval` step */
    public static function needsApproval(string $operationId): bool
    {
        return self::API_OPERATIONS[$operationId]['plan'] ?? false;
    }
}
