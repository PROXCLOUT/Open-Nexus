<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** The Store catalog: templates (one-click services) and extensions. Read-only for every signed-in user. */
final class StoreController extends ApiController
{
    #[Op('GET', '/store', 'listStore', 'authenticated')]
    public function list(Request $request): JsonResponse
    {
        $filters = ['kind' => 'kind', 'category' => 'category', 'trust' => 'trust', 'channel' => 'channel'];
        $items = array_filter(Store::all(), static function (array $item) use ($request, $filters): bool {
            foreach ($filters as $param => $field) {
                $value = $request->query->get($param);
                if (is_string($value) && $item[$field] !== $value) {
                    return false;
                }
            }
            $class = $request->query->get('class');

            return !is_string($class) || ($item['manifest']['class'] ?? null) === $class;
        });
        $page = Page::from($request);
        $sort = $page->sortField(['name', 'category'], 'name');
        $field = ltrim($sort, '-');
        $items = array_values($items);
        usort($items, static fn (array $a, array $b) => ($sort[0] === '-' ? -1 : 1) * strcmp($a[$field], $b[$field]));

        return $this->json($page->slice(array_map(Store::view(...), $items), static fn (array $i) => $i['name'].' '.$i['id']));
    }

    #[Op('GET', '/store/{storeItemId}', 'getStoreItem', 'authenticated')]
    public function show(string $storeItemId): JsonResponse
    {
        $item = Store::find($storeItemId) ?? throw ProblemException::notFound('storeitem.not_found');

        return $this->json(Store::view($item));
    }
}
