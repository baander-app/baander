<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use App\Books\Application\Service\BookTextSearch;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use Symfony\Component\HttpFoundation\Request;

final readonly class SearchQuery
{
    /** @throws InvalidQueryParameter when `q` is too long, or `page` or `limit` is out of range */
    public static function options(Request $request, int $defaultLimit = 50, int $maximumLimit = 100): SearchOptions
    {
        $query = $request->query->getString('q');
        if (mb_strlen($query) > BookTextSearch::MAX_QUERY_LENGTH) {
            throw new InvalidQueryParameter('q', sprintf('q must have at most %d characters.', BookTextSearch::MAX_QUERY_LENGTH));
        }
        $page = QueryParameters::page($request->query, $defaultLimit, $maximumLimit);

        return SearchOptions::create($query, $page->limit, $page->offset);
    }
}
