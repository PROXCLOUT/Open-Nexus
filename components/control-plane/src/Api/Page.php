<?php

declare(strict_types=1);

namespace App\Api;

use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * The list convention of the API: `page`, `perPage` (<= 100), `q`, `sort` in, `{items, total, page, perPage}` out.
 * Sortable fields are whitelisted per endpoint (`sort` outside the list is a 422).
 */
final readonly class Page
{
    public const DEFAULT_PER_PAGE = 25;
    public const MAX_PER_PAGE = 100;

    public function __construct(
        public int $page,
        public int $perPage,
        public ?string $q,
        public ?string $sort,
    ) {
    }

    public static function from(Request $request): self
    {
        $int = static function (string $name, int $default, int $max) use ($request): int {
            $raw = $request->query->get($name);
            if ($raw === null || $raw === '') {
                return $default;
            }
            if (!is_numeric($raw) || (int) $raw < 1 || (int) $raw > $max) {
                throw ProblemException::invalid($name, "integer 1-{$max}");
            }

            return (int) $raw;
        };
        $q = trim((string) $request->query->get('q', ''));
        $sort = $request->query->get('sort');
        if ($q !== '' && mb_strlen($q) > 100 || $sort !== null && (!is_string($sort) || !preg_match('/^-?[A-Za-z]+$/', $sort))) {
            throw ProblemException::invalid($q !== '' && mb_strlen($q) > 100 ? 'q' : 'sort', 'invalid');
        }

        return new self($int('page', 1, PHP_INT_MAX), $int('perPage', self::DEFAULT_PER_PAGE, self::MAX_PER_PAGE), $q === '' ? null : $q, $sort);
    }

    /**
     * Applies search, order and the page window to a query and returns the envelope.
     *
     * @param list<string>          $searchFields DQL fields matched case-insensitively by `q`
     * @param array<string, string> $sortable     sort name => DQL field
     * @param \Closure(object): mixed $map        entity => wire item
     *
     * @return array{items: list<mixed>, total: int, page: int, perPage: int}
     */
    public function query(QueryBuilder $qb, string $alias, array $searchFields, array $sortable, string $defaultSort, \Closure $map): array
    {
        if ($this->q !== null && $searchFields !== []) {
            $qb->andWhere('('.implode(' OR ', array_map(static fn (string $f) => "LOWER({$f}) LIKE :page_q", $searchFields)).')')
                ->setParameter('page_q', '%'.addcslashes(mb_strtolower($this->q), '%_\\').'%');
        }

        $total = (int) (clone $qb)->select("COUNT(DISTINCT {$alias}.id)")->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();

        $sort = $this->sort ?? $defaultSort;
        $field = $sortable[ltrim($sort, '-')] ?? throw ProblemException::invalid('sort', 'one of: '.implode(', ', array_keys($sortable)));
        $qb->orderBy($field, str_starts_with($sort, '-') ? 'DESC' : 'ASC')->addOrderBy("{$alias}.id", 'DESC')
            ->setFirstResult(($this->page - 1) * $this->perPage)->setMaxResults($this->perPage);

        return $this->envelope(array_map($map, $qb->select($alias)->getQuery()->getResult()), $total);
    }

    /**
     * Paging for lists built in memory; `q` is matched against the given text of each item.
     *
     * @template T
     *
     * @param list<T>                $items
     * @param \Closure(T): string    $text
     *
     * @return array{items: list<T>, total: int, page: int, perPage: int}
     */
    public function slice(array $items, \Closure $text): array
    {
        if ($this->q !== null) {
            $items = array_values(array_filter($items, fn ($i) => str_contains(mb_strtolower($text($i)), mb_strtolower($this->q))));
        }

        return $this->envelope(array_slice($items, ($this->page - 1) * $this->perPage, $this->perPage), count($items));
    }

    /**
     * @param list<mixed> $items
     *
     * @return array{items: list<mixed>, total: int, page: int, perPage: int}
     */
    public function envelope(array $items, int $total): array
    {
        return ['items' => array_values($items), 'total' => $total, 'page' => $this->page, 'perPage' => $this->perPage];
    }

    /** `sort` of in-memory lists: field (optionally `-field`) from a whitelist, default as given. */
    public function sortField(array $allowed, string $default): string
    {
        $sort = $this->sort ?? $default;
        in_array(ltrim($sort, '-'), $allowed, true) || throw ProblemException::invalid('sort', 'one of: '.implode(', ', $allowed));

        return $sort;
    }
}
