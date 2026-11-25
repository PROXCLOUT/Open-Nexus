<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\Service;
use App\Job\JobQueue;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\Project\Environments;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use App\Entity\User;

/** Start directory of a website (static and PHP): plan, then confirm; the job `service.document_root` applies it in the cell without a new deployment. */
final class DocumentRootController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly Cells $cells,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('PUT', '/services/{serviceId}/document-root', 'updateServiceDocumentRoot', 'service.manage')]
    public function update(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $service = $this->access->load(Service::class, $serviceId);
        $service->getKind() === 'website' || throw ProblemException::conflict('service.kind_invalid');
        Environments::assertUsable($service->getEnvironment());
        $body = Body::from($request);
        array_diff(array_keys($body->all()), ['documentRoot', 'confirm']) === [] || throw ProblemException::invalid((string) array_values(array_diff(array_keys($body->all()), ['documentRoot', 'confirm']))[0], 'unknown field');
        $new = DocumentRoot::normalize($body->string('documentRoot', 0, 255));
        $current = DocumentRoot::stored($service->getSpec()['documentRoot'] ?? null);
        $new === $current && throw ProblemException::conflict('document_root.no_change');
        $service->getStatus() === 'online' || throw ProblemException::conflict('service.not_running');

        if (!$body->confirmed()) {
            $steps = [['plan.document_root_apply', ['name' => $service->getName(), 'from' => $current, 'to' => $new]], 'plan.document_root_reload', 'plan.document_root_health_check_rollback'];
            $warnings = [];
            if (!$this->exists($service, $new)) {
                $warnings[] = ['key' => 'document_root.warning.missing', 'params' => ['path' => 'www/'.($new === '.' ? '' : $new)]];
                $steps[] = ['document_root.warning.missing', ['path' => 'www/'.($new === '.' ? '' : $new)]];
            }

            return $this->json((new Plan('service.document_root', $steps))->toArray() + ['current' => $current, 'documentRoot' => $new, 'warnings' => array_map(static fn (array $w) => ['key' => $w['key'], 'params' => (object) $w['params']], $warnings)]);
        }

        return $this->accepted($this->jobs->enqueue('service.document_root', $user, $service->getEnvironment()->cellId().'/'.$service->getWorkload(), ['serviceId' => $service->getId(), 'documentRoot' => $new], $service, ['type' => 'service', 'id' => $service->getId()]));
    }

    /** Unknown (nexusd does not answer) counts as present: the plan only warns about what it knows. */
    private function exists(Service $service, string $root): bool
    {
        try {
            $stat = $this->cells->call($service->getEnvironment(), 'files.stat', ['service' => null, 'path' => '/www'.($root === '.' ? '' : '/'.$root)]);

            return ($stat['type'] ?? 'dir') === 'dir';
        } catch (NexusdException $e) {
            return !in_array($e->errorCode, ['files.not_found', 'files.path_invalid'], true);
        } catch (\Throwable) {
            return true;
        }
    }
}
