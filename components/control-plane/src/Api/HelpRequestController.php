<?php

declare(strict_types=1);

namespace App\Api;

use App\Audit\Audit;
use App\Entity\HelpRequest;
use App\Entity\Project;
use App\Entity\Site;
use App\Entity\User;
use App\Help\HelpContextCollector;
use App\Notification\Notifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class HelpRequestController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly EntityManagerInterface $em,
        private readonly HelpContextCollector $context,
        private readonly Notifier $notifier,
        private readonly Audit $audit,
        private readonly LocaleResolver $locales,
    ) {
    }

    #[Route('/projects/{projectId}/help-requests', methods: 'GET')]
    public function list(string $projectId): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'project.read');
        $requests = $this->em->getRepository(HelpRequest::class)->findBy(['project' => $project], ['createdAt' => 'DESC', 'id' => 'DESC']);

        return $this->json(array_map(static fn (HelpRequest $r) => $r->toArray(), $requests));
    }

    #[Route('/projects/{projectId}/help-requests', methods: 'POST')]
    public function create(string $projectId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $project = $this->access->load(Project::class, $projectId, 'help.request');
        $body = Body::from($request);
        $subject = $body->string('subject', 1, 120);
        $message = $body->string('message', 1, 5000);
        $site = null;
        if (($siteId = $body->optionalString('siteId', 1, 26)) !== null) {
            $site = $this->em->find(Site::class, $siteId);
            if ($site === null || $site->getProject() !== $project) {
                throw ProblemException::invalid('siteId', 'unknown site');
            }
        }

        $help = new HelpRequest($project, $site?->getId(), $user->getEmail(), $subject, $message,
            $this->context->collect($project, $site, $request->headers->get('User-Agent'), $this->locales->resolve($request)));
        $this->em->persist($help);
        $this->em->flush();
        $this->notifier->notify('help.request_created', ['subject' => $subject, 'project' => $project->getName()], 'info', 'operator', $project->getId(), '/operator/requests', 'help.request_created:'.$help->getId());

        return $this->json($help->toArray(), 201);
    }

    #[Route('/system/help-requests', methods: 'GET')]
    public function listAll(): JsonResponse
    {
        $this->access->require('system.read');
        $requests = $this->em->getRepository(HelpRequest::class)->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], 200);

        return $this->json(array_map(static fn (HelpRequest $r) => $r->toOperatorArray(), $requests));
    }

    #[Route('/system/help-requests/{id}', methods: 'PATCH')]
    public function update(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->access->require('system.read');
        $help = $this->em->find(HelpRequest::class, $id) ?? throw ProblemException::notFound('helprequest.not_found');
        $body = Body::from($request);
        $status = $body->string('status');
        in_array($status, HelpRequest::STATUSES, true) || throw ProblemException::invalid('status', 'one of: '.implode(', ', HelpRequest::STATUSES));

        if ($help->update($status, $body->optionalString('reply', 1, 5000))) {
            $this->audit->record($user->getEmail(), 'help.update', $help->getId(), ['status' => $status]);
            $this->em->flush();
            $this->notifier->notify('help.request_updated', ['subject' => $help->getSubject(), 'status' => $status], 'info', 'customer', $help->getProject()->getId(), '/studio/help');
        }

        return $this->json($help->toOperatorArray());
    }
}
