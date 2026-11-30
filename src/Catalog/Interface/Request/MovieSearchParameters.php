<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Request;

use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use Symfony\Component\HttpFoundation\InputBag;

final class MovieSearchParameters
{
    private const array SORTS = [
        'title_asc', 'title_desc', 'year_asc', 'year_desc', 'rating_desc', 'added_desc',
    ];

    /** @param InputBag<covariant string|int|float|bool|null> $query */
    public static function options(InputBag $query): SearchOptions
    {
        $page = QueryParameters::page($query);
        $options = SearchOptions::create((string) $query->get('q', ''), $page->limit, $page->offset);
        $filters = [];
        $genre = $query->get('genre');
        if ($genre !== null) {
            if (!is_string($genre) || $genre === '') {
                throw new InvalidQueryParameter('genre', 'genre must be a nonempty genre slug.');
            }
            $filters[] = ['field' => 'genre', 'operator' => '=', 'value' => $genre];
        }
        if ($query->has('year')) {
            $filters[] = ['field' => 'year', 'operator' => '=', 'value' => QueryParameters::integer($query, 'year', 1, 1, 9999)];
        }
        $watched = QueryParameters::optionalChoice($query, 'watched', ['all', 'watched', 'unwatched']);
        if ($watched !== null && $watched !== 'all') {
            $filters[] = ['field' => 'watched', 'operator' => '=', 'value' => $watched === 'watched'];
        }
        $options = $options->withFilters($filters);
        $sort = QueryParameters::optionalChoice($query, 'sort', self::SORTS);
        if ($sort !== null) {
            [$field, $direction] = explode('_', $sort, 2);
            $options = $options->withSort($field, $direction);
        }

        return $options;
    }
}
