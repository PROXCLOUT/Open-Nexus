<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Bulk actions: plan, confirm, progress, retry of failed items, cancel (contracts/software-and-bulk.md section 2). */
final class BulkController extends ApiController
{
    public function __construct(private readonly BulkOperations $bulk)
    {
    }

    #[Op('POST', '/bulk/subscriptions', 'bulkSubscriptions', 'authenticated')]
    public function subscriptions(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->planOrStart('subscriptions', $request, $user);
    }

    #[Op('POST', '/bulk/services', 'bulkServices', 'authenticated')]
    public function services(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->planOrStart('services', $request, $user);
    }

    #[Op('POST', '/bulk/domains', 'bulkDomains', 'authenticated')]
    public function domains(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->planOrStart('domains', $request, $user);
    }

    #[Op('POST', '/bulk/customers', 'bulkCustomers', 'authenticated')]
    public function customers(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->planOrStart('customers', $request, $user);
    }

    #[Op('GET', '/bulk/operations', 'listBulkOperations', 'authenticated')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $page = Page::from($request);
        $sort = $page->sortField(['createdAt', 'status'], '-createdAt');
        $resource = $request->query->get('resource');
        $status = $request->query->get('status');
        $rows = array_map(static fn (array $r) => $r[1], $this->bulk->visible($user, is_string($resource) ? $resource : null, is_string($status) ? $status : null));
        $field = ltrim($sort, '-');
        usort($rows, static fn (array $a, array $b) => str_starts_with($sort, '-') ? $b[$field] <=> $a[$field] : $a[$field] <=> $b[$field]);

        return $this->json($page->slice($rows, static fn (array $o) => $o['resource'].' '.$o['action']));
    }

    #[Op('GET', '/bulk/operations/{bulkId}', 'getBulkOperation', 'authenticated')]
    public function show(string $bulkId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->bulk->operation($this->bulk->find($user, $bulkId), true));
    }

    #[Op('POST', '/bulk/operations/{bulkId}/retry-failed', 'retryBulkOperation', 'authenticated')]
    public function retry(string $bulkId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->accepted($this->bulk->retryFailed($user, $request, $this->bulk->find($user, $bulkId)));
    }

    #[Op('POST', '/bulk/operations/{bulkId}/cancel', 'cancelBulkOperation', 'authenticated')]
    public function cancel(string $bulkId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->bulk->operation($this->bulk->cancel($user, $this->bulk->find($user, $bulkId)), true));
    }

    private function planOrStart(string $resource, Request $request, User $user): JsonResponse
    {
        $confirmed = Body::from($request)->confirmed();

        return $confirmed ? $this->accepted($this->bulk->start($user, $resource, $request)) : $this->json($this->bulk->plan($user, $resource, $request));
    }
}
