<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The Store catalog: templates (one-click services) and extensions. Read-only for every signed-in user. */
final class StoreController extends ApiController
{
    public function __construct(private readonly StoreCatalog $catalog)
    {
    }

    #[Op('GET', '/store', 'listStore', 'authenticated')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $filters = ['kind' => 'kind', 'category' => 'category', 'trust' => 'trust', 'channel' => 'channel'];
        $items = array_filter($this->catalog->all($user), static function (array $item) use ($request, $filters): bool {
            foreach ($filters as $param => $field) {
                $value = $request->query->get($param);
                if (is_string($value) && $item[$field] !== $value) {
                    return false;
                }
            }
            $class = $request->query->get('class');
            $sourceType = $request->query->get('sourceType');

            return (!is_string($class) || ($item['manifest']['class'] ?? null) === $class) && (!is_string($sourceType) || ($item['source']['type'] ?? null) === $sourceType);
        });
        $page = Page::from($request);
        $sort = $page->sortField(['name', 'category'], 'name');
        $field = ltrim($sort, '-');
        $items = array_values($items);
        usort($items, static fn (array $a, array $b) => ($sort[0] === '-' ? -1 : 1) * strcmp($a[$field], $b[$field]));

        return $this->json($page->slice(array_map(StoreCatalog::view(...), $items), static fn (array $i) => $i['name'].' '.$i['id']));
    }

    #[Op('GET', '/store/{storeItemId}', 'getStoreItem', 'authenticated')]
    public function show(string $storeItemId, #[CurrentUser] User $user): JsonResponse
    {
        $item = $this->catalog->findVisible($storeItemId, $user) ?? throw ProblemException::notFound('storeitem.not_found');

        return $this->json(StoreCatalog::view($item));
    }
}
