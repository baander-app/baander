<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use App\Reading\Application\Service\IssueTextSearch;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use Symfony\Component\HttpFoundation\Request;

final readonly class SearchQuery
{
    /** @throws InvalidQueryParameter when the query parameter `q` is too long */
    public static function of(Request $request): string
    {
        $query = $request->query->getString('q');

        return mb_strlen($query) <= IssueTextSearch::MAX_QUERY_LENGTH
            ? $query
            : throw new InvalidQueryParameter('q', sprintf('q must have at most %d characters.', IssueTextSearch::MAX_QUERY_LENGTH));
    }
}
