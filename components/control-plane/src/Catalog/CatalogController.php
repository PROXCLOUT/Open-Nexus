<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class CatalogController extends ApiController
{
    private const SORTABLE = ['name', 'category'];

    #[Op('GET', '/catalog', 'listCatalog')]
    public function list(Request $request): JsonResponse
    {
        $page = Page::from($request);
        $sort = $page->sortField(self::SORTABLE, 'name');
        $category = $request->query->get('category');
        $items = array_values(array_filter(Catalog::all(), static fn (array $i) => $category === null || $i['category'] === $category));
        $field = ltrim($sort, '-');
        usort($items, static fn (array $a, array $b) => ($sort[0] === '-' ? -1 : 1) * strcmp($a[$field], $b[$field]));

        return $this->json($page->slice(
            array_map(Catalog::publicView(...), $items),
            static fn (array $i) => $i['name'].' '.$i['id'].' '.$i['category'],
        ));
    }

    #[Op('GET', '/catalog/{catalogId}', 'getCatalogItem')]
    public function show(string $catalogId): JsonResponse
    {
        $item = Catalog::find($catalogId) ?? throw ProblemException::notFound('catalog.not_found');

        return $this->json(Catalog::publicView($item));
    }
}
