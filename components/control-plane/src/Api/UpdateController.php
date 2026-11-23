<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\User;
use App\Job\JobQueue;
use App\Update\Channel;
use App\Update\UpdateChecker;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class UpdateController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly UpdateChecker $updates,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Route('/system/updates', methods: 'GET')]
    public function status(): JsonResponse
    {
        $this->access->require('system.read');

        return $this->json($this->updates->status());
    }

    #[Route('/system/updates/check', methods: 'POST')]
    public function check(): JsonResponse
    {
        $this->access->require('system.update');
        $this->updates->check();

        return $this->json($this->updates->status());
    }

    #[Route('/system/updates/channel', methods: 'PUT')]
    public function channel(Request $request): JsonResponse
    {
        $this->access->require('system.update');
        $this->updates->switchChannel(Body::from($request)->enum('channel', Channel::class));

        return $this->json($this->updates->status());
    }

    #[Route('/system/updates/apply', methods: 'POST')]
    public function apply(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->require('system.update');
        $available = $this->updates->status()['available'] ?? throw ProblemException::notFound('update.none_available');
        $version = $available['version'];
        $body = Body::from($request);
        if ($body->confirmed() && $body->string('version', 1, 64) !== $version) { // confirm only what the operator saw
            throw new ProblemException(409, 'update.version_changed', ['available' => $version]);
        }

        $plan = new Plan('system.update', [
            ['plan.apply_update', ['version' => $version]],
            'plan.reboot_required',
        ]);

        return $this->planOrJob($request, $plan, fn () => $this->jobs->enqueue(
            'system.update', null, $user->getEmail(), 'host', ['version' => $version],
        ));
    }
}
