<?php

declare(strict_types=1);

namespace App\Hosting\Runtime;

use App\Api\ApiController;
use App\Api\Op;
use Symfony\Component\HttpFoundation\JsonResponse;

final class RuntimeController extends ApiController
{
    #[Op('GET', '/runtimes', 'listRuntimes', 'authenticated')]
    public function list(): JsonResponse
    {
        return $this->json(RuntimeCatalog::toArray());
    }
}
